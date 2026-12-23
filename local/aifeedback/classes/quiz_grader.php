<?php
namespace local_aifeedback;

defined('MOODLE_INTERNAL') || die();

/**
 * Base partagée pour les types de question corrigés par IA dans un quiz
 * (qtype_aiessay, qtype_aishortanswer, …).
 *
 * Contient TOUTE la mécanique commune et sensible aux versions de Moodle :
 *   - handler de la file partagée (build_request / complete / fail), la
 *     génération étant confiée au load balancer (job asynchrone) ;
 *   - découplage appel LLM / application de note : le résultat est persisté
 *     AVANT d'appliquer la note ; si l'application échoue, le nouvel essai
 *     réutilise ce résultat sans rappeler le modèle ;
 *   - notation via \question_engine + \mod_quiz\grade_calculator (Moodle 5.x) ;
 *   - construction des messages OpenAI.
 *
 * Les sous-classes (\qtype_xxx\job_handler) ne fournissent que ce qui diffère
 * réellement entre types de question :
 *   - component_name()        : le frankenstyle du qtype (ex. 'qtype_aiessay') ;
 *   - response_schema()       : le schéma JSON forcé sur la sortie du LLM ;
 *   - default_system_prompt() : le prompt système par défaut du type.
 *
 * Toutes les lignes de travail vivent dans la table partagée
 * {local_aifeedback_qgrading}, discriminées par la colonne `component`.
 */
abstract class quiz_grader implements \local_aifeedback\async_handler, \local_aifeedback\stuck_source {

    /** Tentatives techniques avant abandon. */
    const MAX_ATTEMPTS = 3;

    /** Délai avant un nouvel essai après un échec (secondes). */
    const RETRY_DELAY = 120;

    /** Table partagée de suivi des corrections. */
    const TABLE = 'local_aifeedback_qgrading';

    /** Statut d'une copie notée à la main : l'IA n'y touche plus. */
    const KEPT = 'kept';

    // === Hooks à implémenter par chaque type de question ===================

    /** Frankenstyle du composant, ex. 'qtype_aiessay'. */
    abstract protected static function component_name(): string;

    /** Schéma JSON strict imposé à la sortie du LLM. */
    abstract protected function response_schema(): array;

    /** Prompt système par défaut quand ni la question ni le site n'en fournit. */
    abstract protected function default_system_prompt(): string;

    // === API de la file d'attente =========================================

    /**
     * Met en file la correction de la ligne donnée. Le composant est résolu
     * par late static binding (la sous-classe définit component_name()).
     */
    public static function enqueue($rowid) {
        \local_aifeedback\jobs::enqueue(static::component_name(), (object)array('rowid' => (int)$rowid));
    }

    /**
     * Demande de correction : la réponse de l'élève et la configuration IA de
     * la question. Une question configurée sur une API externe (surcharge
     * d'URL) est corrigée directement par cette API, hors load balancer ; un
     * modèle imposé sans URL désigne un autre modèle du load balancer.
     */
    public function build_request(\stdClass $payload): ?\local_aifeedback\request {
        $row = $this->pending_row($payload);
        if ($row === null) {
            return null;
        }
        list($qarec, $quba, $qa, $question) = $this->load_attempt($row);

        // Résultat déjà obtenu (seule l'application de la note avait échoué) :
        // on l'applique sans rappeler le modèle.
        $cached = !empty($row->aifeedback) ? json_decode($row->aifeedback, true) : null;
        if (is_array($cached) && $row->mark !== null) {
            $this->apply_grade($row, $cached, (float)$row->mark, $qarec, $quba, $qa);
            return null;
        }

        $options = array(
            'response_format' => array(
                'type'        => 'json_schema',
                'json_schema' => array(
                    'name'   => static::component_name() . '_response',
                    'strict' => true,
                    'schema' => $this->response_schema(),
                ),
            ),
            'extra_body' => array('enable_thinking' => false),
        );
        // Surcharges per-question (mêmes noms de propriétés sur tous les qtypes IA).
        $model   = (!empty($question->model_override) && !empty($question->model)) ? (string)$question->model : '';
        $request = new \local_aifeedback\request($this->build_messages($qa, $question), $options,
            ($model !== '') ? $model : \local_aifeedback\models::feedback(), (int)$row->userid);
        if (!empty($question->apiurl_override) && !empty($question->apiurl)) {
            $request->set_direct((string)$question->apiurl,
                (!empty($question->apikey_override) && !empty($question->apikey))
                    ? secret::decrypt((string)$question->apikey) : '',
                $model);
        }
        return $request;
    }

    /**
     * LLM → note → application au quiz → carnet. Le résultat LLM est persisté
     * AVANT l'application de la note.
     */
    public function complete(\stdClass $payload, array $result, ?array $usage): ?\stdClass {
        global $DB;

        $row = $this->pending_row($payload);
        if ($row === null) {
            return null; // ligne supprimée, ou corrigée entre-temps
        }
        list($qarec, $quba, $qa) = $this->load_attempt($row);

        // Cohérence niveau ↔ score (le niveau fait foi ; un score renvoyé
        // en points de barème au lieu d'un pourcentage est ramené dans la bande).
        $result = \local_aifeedback\scoring::reconcile($result);

        $score   = (int)$result['score'];
        $maxmark = (float)$qa->get_max_mark();
        $mark    = \local_aifeedback\math::round_up_quarter(($score / 100.0) * $maxmark);
        if ($mark > $maxmark) {
            $mark = $maxmark;
        }

        // === ÉTAPE A : persistance du résultat AVANT d'appliquer la note ====
        $row->aifeedback   = json_encode($result, JSON_UNESCAPED_UNICODE);
        $row->timemodified = time();
        if (self::teacher_step($row, $qa) !== null) {
            // Notée à la main entre-temps : la proposition est gardée, pas appliquée.
            $row->mark   = $mark;
            $row->status = self::KEPT;
            $DB->update_record(self::TABLE, $row);
            return null;
        }
        $row->mark = $mark;
        $DB->update_record(self::TABLE, $row);

        $this->apply_grade($row, $result, $mark, $qarec, $quba, $qa);
        return null;
    }

    /**
     * Relance une correction depuis zéro : la ligne repasse « pending » sans
     * résultat ni note en cache (le modèle est rappelé), et le job est remis en
     * file par le handler du composant (un job encore en cours au load balancer
     * est remplacé).
     *
     * @param \stdClass $row     ligne de {local_aifeedback_qgrading}
     * @param bool      $replace remplacer aussi une note saisie par l'enseignant
     * @return bool false si cette note est gardée, ou si le composant n'a plus de handler de correction
     */
    public static function requeue(\stdClass $row, bool $replace = false): bool {
        global $DB;
        $qa = self::question_attempt($row);
        if ($qa !== null) {
            if (!$replace && self::teacher_step($row, $qa) !== null) {
                $DB->update_record(self::TABLE, (object)array('id' => (int)$row->id, 'status' => self::KEPT,
                    'timemodified' => time()));
                return false;
            }
            // Ce qui est déjà là pourra être remplacé ; une note posée après, non.
            $row->aistep = $qa->get_num_steps() - 1;
        }
        $row->status        = 'pending';
        $row->attempts      = 0;
        $row->error_message = null;
        $row->aifeedback    = null;
        $row->mark          = null;
        $row->timemodified  = time();
        $DB->update_record(self::TABLE, $row);

        $handlerclass = '\\' . $row->component . '\\job_handler';
        if (!class_exists($handlerclass) || !is_subclass_of($handlerclass, '\\local_aifeedback\\quiz_grader')) {
            return false;
        }
        \local_aifeedback\jobs::restart((string)$row->component, (object)array('rowid' => (int)$row->id));
        return true;
    }

    /** Tentative de question d'une ligne, ou null si elle n'existe plus. */
    private static function question_attempt(\stdClass $row): ?\question_attempt {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/lib/questionlib.php');
        $qarec = $DB->get_record('question_attempts', array('id' => (int)$row->questionattemptid), 'id, questionusageid, slot');
        return $qarec ? \question_engine::load_questions_usage_by_activity((int)$qarec->questionusageid)
            ->get_question_attempt((int)$qarec->slot) : null;
    }

    /** L'enseignant a-t-il noté cette question depuis le dernier passage de l'IA ? */
    public static function graded_by_teacher(\stdClass $row): bool {
        $qa = self::question_attempt($row);
        return $qa !== null && self::teacher_step($row, $qa) !== null;
    }

    /**
     * Étape où l'enseignant a posé la dernière note ou le dernier commentaire,
     * null si l'IA peut écrire.
     *
     * « aistep » retient la dernière étape que l'IA a le droit de remplacer.
     * Sur les lignes plus anciennes, on reconnaît sa carte et sa note.
     */
    public static function teacher_step(\stdClass $row, \question_attempt $qa): ?int {
        foreach ($qa->get_reverse_step_iterator() as $number => $step) {
            if (!$step->has_behaviour_var('comment') && !$step->has_behaviour_var('mark')) {
                continue;
            }
            if (isset($row->aistep)) {
                return ($number > (int)$row->aistep) ? $number : null;
            }
            $mark    = $step->get_behaviour_var('mark');
            $changed = $row->mark !== null && $mark !== null && $mark !== '' && abs((float)$mark - (float)$row->mark) > 0.001;
            return ($changed || strpos((string)$step->get_behaviour_var('comment'), 'local-aifeedback-') === false) ? $number : null;
        }
        return null;
    }

    public function fail(\stdClass $payload, string $error, bool $permanent): ?int {
        global $DB;
        $rowid = isset($payload->rowid) ? (int)$payload->rowid : 0;
        $this->record_failure($rowid, $error, $permanent);
        $row = $DB->get_record(self::TABLE, array('id' => $rowid), 'id, status');
        return ($row && $row->status === 'pending') ? self::RETRY_DELAY : null;
    }

    public function pending_payloads(int $before): array {
        global $DB;
        $ids = $DB->get_fieldset_select(self::TABLE, 'id',
            'component = ? AND status = ? AND timemodified < ?',
            array(static::component_name(), 'pending', $before));
        $out = array();
        foreach (array_slice($ids, 0, 50) as $id) {
            $out[] = (object)array('rowid' => (int)$id);
        }
        return $out;
    }

    // === Page « Corrections IA en échec » (stuck_source) ===================

    public function stuck_rows(int $before, int $courseid = 0): array {
        global $DB;
        // Les aperçus d'enseignant sont ignorés ; les tentatives supprimées
        // disparaissent d'elles-mêmes (jointures).
        $rows = $DB->get_records_sql("
            SELECT g.id, g.userid, g.status, g.error_message, g.timemodified,
                   cm.id AS cmid, cm.course AS courseid, qa.slot, q.name, qza.id AS attemptid, st.state
              FROM {" . self::TABLE . "} g
              JOIN {question_attempts} qa ON qa.id = g.questionattemptid
              JOIN {question_attempt_steps} st ON st.questionattemptid = qa.id
                   AND st.sequencenumber = (SELECT MAX(s2.sequencenumber)
                                              FROM {question_attempt_steps} s2
                                             WHERE s2.questionattemptid = qa.id)
              JOIN {quiz_attempts} qza ON qza.uniqueid = qa.questionusageid AND qza.preview = 0
              JOIN {course_modules} cm ON cm.instance = qza.quiz
              JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
         LEFT JOIN {question} q ON q.id = g.questionid
             WHERE g.component = :component
               AND (g.status = 'failed' OR (g.status = 'pending' AND g.timemodified < :before))"
            . ($courseid ? ' AND cm.course = :courseid' : ''),
            array('component' => static::component_name(), 'before' => $before)
            + ($courseid ? array('courseid' => $courseid) : array()));

        $out = array();
        foreach ($rows as $r) {
            $out[] = (object)array(
                'id'       => (int)$r->id,
                'cmid'     => (int)$r->cmid,
                'courseid' => (int)$r->courseid,
                'userid'   => (int)$r->userid,
                'status'   => $r->status,
                'error'    => (string)$r->error_message,
                'since'    => (int)$r->timemodified,
                'graded'   => strpos((string)$r->state, 'mangr') === 0, // noté à la main (question_state)
                'item'     => get_string('regrade_slot', 'local_aifeedback', (int)$r->slot)
                    . ((string)$r->name !== '' ? ' — ' . $r->name : ''),
                'alias'    => '',
                'url'      => new \moodle_url('/mod/quiz/review.php', array('attempt' => (int)$r->attemptid)),
            );
        }
        return $out;
    }

    public function can_requeue(\context_module $context): bool {
        return has_capability('mod/quiz:grade', $context);
    }

    public function requeue_stuck(int $rowid): bool {
        global $DB;
        $row = $DB->get_record(self::TABLE, array('id' => $rowid, 'component' => static::component_name()));
        return $row && self::requeue($row);
    }

    // === Cœur du traitement ===============================================

    /**
     * Ligne de correction encore à traiter, ou null.
     */
    protected function pending_row(\stdClass $payload) {
        global $DB;
        $rowid = isset($payload->rowid) ? (int)$payload->rowid : 0;
        if ($rowid <= 0) {
            return null;
        }
        $row = $DB->get_record(self::TABLE, array('id' => $rowid));
        return ($row && $row->status === 'pending') ? $row : null;
    }

    /**
     * Charge la tentative de question d'une ligne de correction.
     *
     * @return array [question_attempts record, quba, question_attempt, question]
     */
    protected function load_attempt(\stdClass $row) {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/lib/questionlib.php');

        $qarec = $DB->get_record('question_attempts',
            array('id' => (int)$row->questionattemptid));
        if (!$qarec) {
            throw new \moodle_exception('questionattemptmissing', 'local_aifeedback');
        }
        $quba = \question_engine::load_questions_usage_by_activity((int)$qarec->questionusageid);
        $qa   = $quba->get_question_attempt((int)$qarec->slot);
        return array($qarec, $quba, $qa, $qa->get_question());
    }

    /**
     * ÉTAPE B (idempotente) : application de la note et du commentaire au
     * quiz, recalcul de la note du quiz, puis ÉTAPE C : succès complet.
     */
    protected function apply_grade(\stdClass $row, array $result, $mark, $qarec, $quba, $qa) {
        global $DB;

        $commenthtml = $this->render_feedback_comment($result);
        // Question sur 0 point : un commentaire, pas de note (le noyau diviserait par zéro).
        $quba->manual_grade($qa->get_slot(), $commenthtml, ((float)$qa->get_max_mark() > 0) ? $mark : null, FORMAT_HTML);
        \question_engine::save_questions_usage_by_activity($quba);
        $this->recompute_quiz_grade($qarec, $quba);

        $row->status        = 'generated';
        $row->aistep        = $qa->get_num_steps() - 1;
        $row->error_message = null;
        $row->timemodified  = time();
        $DB->update_record(self::TABLE, $row);
    }

    /**
     * Construit les messages OpenAI à partir de la config IA de la question et
     * de la réponse de l'étudiant. Générique : lit des propriétés présentes sur
     * tous les types de question IA (systemprompt, expectedanswer, competencies).
     */
    protected function build_messages($qa, $question) {
        $defprompt = (string)get_config('local_aifeedback', 'defaultsystemprompt');
        $system    = !empty($question->systemprompt) ? (string)$question->systemprompt
                   : ($defprompt !== '' ? $defprompt : $this->default_system_prompt());
        // Consigne d'accessibilité (tolérance orthographique) selon le réglage global.
        $system   .= \local_aifeedback\prompt::accessibility_suffix();
        // Garde-fous non modifiables par l'enseignant : échelle du score + intégrité.
        $system   .= \local_aifeedback\prompt::score_scale_suffix();
        $system   .= \local_aifeedback\prompt::integrity_suffix(false);
        $system   .= \local_aifeedback\prompt::secrecy_suffix();

        $exercise = trim(html_to_text((string)$question->questiontext, 0, false));

        $response = $qa->get_last_qt_data();
        $answer   = isset($response['answer']) ? (string)$response['answer'] : '';
        $answer   = self::response_to_text($answer,
            isset($response['answerformat']) ? $response['answerformat'] : null);
        if ($answer === '') {
            $answer = get_string('emptyresponse', 'local_aifeedback');
        }

        $parts = array();
        $parts[] = "EXERCICE :\n" . $exercise;
        if (!empty($question->competencies)) {
            $parts[] = "COMPETENCES EVALUEES :\n" . (string)$question->competencies;
        }
        if (!empty($question->expectedanswer)) {
            $parts[] = "ATTENDUS / CORRIGE :\n" . (string)$question->expectedanswer;
        }
        $parts[] = \local_aifeedback\prompt::wrap_student_answer($answer);

        return array(
            array('role' => 'system', 'content' => $system),
            array('role' => 'user',   'content' => implode("\n\n", $parts)),
        );
    }

    /**
     * Texte d'une réponse d'élève, tel qu'il l'a saisi.
     *
     * Seule une réponse venue de l'éditeur HTML est du HTML : l'éditeur y
     * échappe les « < » tapés en &lt;, html_to_text() la convertit sans perte.
     * Une réponse en texte brut (zone de texte simple, police à chasse fixe,
     * réponse courte) n'a pas de format enregistré et reste telle quelle :
     * html_to_text() appelle strip_tags(), qui prend chaque « < » pour le début
     * d'une balise et efface tout ce qui suit (« a <- Lire() » devenait « a »,
     * de même « if a<b », « #include <stdio.h> »…), et il écraserait aussi
     * l'indentation du code.
     *
     * @param string $answer réponse enregistrée (qt var « answer »)
     * @param mixed $format qt var « answerformat », null si absente (texte brut)
     * @return string texte sans espaces de début ni de fin
     */
    public static function response_to_text(string $answer, $format): string {
        if ($format === null || $format === '' || (int)$format === (int)FORMAT_PLAIN) {
            return trim(str_replace(array("\r\n", "\r"), "\n", $answer));
        }
        if ((int)$format === (int)FORMAT_MARKDOWN) {
            $answer = markdown_to_html($answer);
        }
        return trim(html_to_text($answer, 0, false));
    }

    /**
     * Carte HTML complète stockée comme commentaire de notation manuelle :
     * elle s'affiche ainsi partout où Moodle rend le commentaire (review
     * étudiant, vue enseignant, rapport de notation manuelle, export…), sans
     * dépendre de specific_feedback() qui n'est pas appelé sur toutes les
     * pages quand la question est en notation manuelle.
     */
    protected function render_feedback_comment($result) {
        return \local_aifeedback\feedback_card::render((array)$result, static::component_name());
    }

    /**
     * Recalcule la note du quiz après notation IA, via la mécanique moderne
     * \mod_quiz\grade_calculator (les fonctions quiz_save_best_grade() /
     * quiz_set_grade() ont été supprimées en Moodle 5.x).
     */
    protected function recompute_quiz_grade($qarec, \question_usage_by_activity $quba) {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/lib.php');
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');

        $quizattempt = $DB->get_record('quiz_attempts',
            array('uniqueid' => (int)$qarec->questionusageid));
        if (!$quizattempt) {
            return; // pas un quiz_attempt (autre consumer du question engine)
        }

        // Cette tentative seulement : recalculer celles de toute la classe à chaque question coûte cher,
        // et repousse l'avis « tentative notée » de tous les élèves.
        if ($quizattempt->state === \mod_quiz\quiz_attempt::FINISHED) {
            $DB->update_record('quiz_attempts', (object)array('id' => (int)$quizattempt->id,
                'sumgrades' => $quba->get_total_mark(), 'timemodified' => time()));
        }
        $quizobj = \mod_quiz\quiz_settings::create((int)$quizattempt->quiz);
        $quizobj->get_grade_calculator()->recompute_final_grade((int)$quizattempt->userid);
    }

    /**
     * Compte un échec ; au-delà de MAX_ATTEMPTS (ou pour un échec définitif),
     * la ligne passe en « failed » avec un commentaire visible et un lien de
     * relance pour l'enseignant.
     */
    protected function record_failure($rowid, $errmsg, $permanent = false) {
        global $DB;
        $row = $DB->get_record(self::TABLE, array('id' => $rowid));
        if (!$row || $row->status !== 'pending') {
            return;
        }
        $row->attempts      = (int)$row->attempts + 1;
        $row->error_message = (string)$errmsg;
        $row->timemodified  = time();
        $row->status        = ($permanent || (int)$row->attempts >= self::MAX_ATTEMPTS) ? 'failed' : 'pending';
        $DB->update_record(self::TABLE, $row);

        // Définitivement en échec : pose un commentaire de notation manuelle
        // visible à la relecture. Le motif et le lien de relance, réservés à
        // l'enseignant, sont affichés par feedback_card::status(). Best effort —
        // si le quba ne se charge pas, on ignore.
        if ($row->status === 'failed') {
            $this->post_failure_comment($row);
        }
    }

    /**
     * Pose, en best effort, un commentaire sur la question échouée. Une question
     * déjà notée, par l'enseignant ou par l'IA, n'est pas touchée : un
     * commentaire sans note l'effacerait.
     */
    protected function post_failure_comment(\stdClass $row): void {
        global $DB;
        try {
            list(, $quba, $qa) = $this->load_attempt($row);
            if (self::teacher_step($row, $qa) !== null) {
                $DB->set_field(self::TABLE, 'status', self::KEPT, array('id' => (int)$row->id));
                return;
            }
            if ($qa->get_fraction() !== null) {
                return;
            }
            $html = \html_writer::div(\html_writer::tag('strong', get_string('feedback_failed', 'local_aifeedback')),
                'alert alert-warning local-aifeedback-failed');
            $quba->manual_grade($qa->get_slot(), $html, null, FORMAT_HTML);
            \question_engine::save_questions_usage_by_activity($quba);
            $DB->set_field(self::TABLE, 'aistep', $qa->get_num_steps() - 1, array('id' => (int)$row->id));
        } catch (\Throwable $e) {
            // Ne jamais lever depuis le chemin d'échec.
            debugging('local_aifeedback: commentaire d\'échec non posé — ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }
}

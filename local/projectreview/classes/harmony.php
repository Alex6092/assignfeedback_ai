<?php
namespace local_projectreview;

defined('MOODLE_INTERNAL') || die();

use html_writer;
use local_aifeedback\jobs;
use local_aifeedback\request;

/**
 * Harmonisation d'une classe.
 *
 * Les notes de l'agent attendent que toutes les copies soient rendues et
 * corrigées. L'agent range alors les copies par situation, critère par critère,
 * sans voir leurs niveaux ; common_level() donne le niveau de chaque situation.
 * Rien ne change encore : les copies qui n'ont pas ce niveau sont rouvertes, et
 * l'agent vérifie dans le travail qu'elles sont bien équivalentes aux autres
 * (fiche review::HARMONY). Les notes partent ensuite.
 *
 * Une copie dont la note est partie ne change plus : les retardataires sont
 * comparés à elle, jamais l'inverse.
 */
class harmony {

    const TABLE = 'local_projectreview_class';

    /** États d'une classe ('' : rien n'a encore été comparé). */
    const COMPARING = 'comparing';
    const DONE      = 'done';
    const FAILED    = 'failed';

    /** Valeurs de RUN.harmony. */
    const WAITING  = 0;
    const RELEASED = 1;
    const COMPARED = 2;

    /** Volume des constats lus pour un critère (caractères), et par copie. */
    const MAX_CHARS      = 120000;
    const MAX_COPY_CHARS = 1800;
    /** Copies comparables citées à la relecture, et longueur de leur constat. */
    const MAX_REFERENCES = 3;
    const MAX_REFERENCE_CHARS = 900;
    /** Laisse le temps de ramasser les brouillons après la fermeture d'une séance. */
    const REMIND_DELAY = 120;

    /** Le devoir attend-il l'harmonisation avant d'appliquer les notes ? */
    public static function enabled($cfg): bool {
        review::plugin_class();
        return $cfg && !empty($cfg->agentharmony) && \assign_feedback_ai::agent_active($cfg);
    }

    // =====================================================================
    //  DÉPART
    // =====================================================================

    /**
     * Lance la comparaison si toutes les copies sont là et corrigées.
     *
     * @param int  $assignid
     * @param bool $nowait l'enseignant n'attend pas les copies manquantes ou en échec :
     *                     la comparaison part dès la fin des corrections en cours
     */
    public static function check(int $assignid, bool $nowait = false) {
        global $DB;
        $lock = self::lock($assignid);
        if (!$lock) {
            return; // Reprise au prochain passage de pending().
        }
        try {
            $class = self::row($assignid);
            if ($class->status === self::COMPARING) {
                return;
            }
            if ($nowait) {
                $class->nowait = 1;
                $class->status = ($class->status === self::FAILED) ? '' : $class->status;
                self::save($class);
            }
            $runs = $DB->get_records(review::RUN, array('assignment' => $assignid, 'status' => review::DONE,
                'harmony' => self::WAITING), 'id');
            if (!$runs || questions::holds($assignid)) { // Le barème peut encore être précisé.
                return;
            }
            if (!self::enabled(review::config($assignid))) {
                array_map(array(review::class, 'release'), $runs); // Option décochée entre-temps.
                return;
            }
            if ($class->status === self::FAILED) {
                return; // Attend l'enseignant : inutile de compter les copies à chaque passage.
            }
            $count = self::count($assignid);
            if ($count->running
                    || (!$class->nowait && ($count->missing || $count->failed))) {
                return;
            }
            foreach ($runs as $run) {
                $DB->set_field(review::RUN, 'harmony', self::COMPARED, array('id' => $run->id));
            }
            $class->status   = self::COMPARING;
            $class->position = 0;
            $class->attempts = 0;
            $class->error    = null;
            $payload = self::proceed($class);
            if ($payload) {
                jobs::enqueue(review::COMPONENT, $payload);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Où en sont les copies de la classe ?
     *
     * @return \stdClass submitted, corrected, running, failed (ou jamais corrigées),
     *                   missing (pas rendues, mais encore possibles)
     */
    public static function count(int $assignid): \stdClass {
        global $DB;
        $assign  = review::assign((object)array('assignment' => $assignid));
        $users   = get_enrolled_users($assign->get_context(), 'mod/assign:submit', 0, 'u.id', null, 0, 0, true);
        // Devoir réservé à un groupe : les autres élèves ne sont pas attendus.
        $users   = (new \core_availability\info_module($assign->get_course_module()))->filter_user_list($users);
        $team    = !empty($assign->get_instance()->teamsubmission);
        $copies  = $team ? array() : $DB->get_records('assign_submission', array('assignment' => $assignid, 'latest' => 1,
            'status' => 'submitted'), '', 'userid, attemptnumber, status');
        $states  = array();
        foreach ($DB->get_records_sql('SELECT g.id, g.userid, g.attemptnumber, fb.status FROM {assignfeedback_ai_grade} fb
                JOIN {assign_grades} g ON g.id = fb.grade WHERE fb.assignment = ?', array($assignid)) as $row) {
            $states[$row->userid . '/' . $row->attemptnumber] = $row->status;
        }
        $names = array('generated' => 'corrected', 'pending' => 'running');
        $count = (object)array('submitted' => 0, 'corrected' => 0, 'running' => 0, 'failed' => 0, 'missing' => 0);
        foreach (array_keys($users) as $userid) {
            $copy = $team ? $assign->get_group_submission($userid, 0, false) : ($copies[$userid] ?? null);
            if (!$copy || $copy->status !== 'submitted') {
                $count->missing += $assign->submissions_open($userid, true) ? 1 : 0;
                continue;
            }
            $count->submitted++;
            $count->{$names[$states[$userid . '/' . $copy->attemptnumber] ?? ''] ?? 'failed'}++;
        }
        return $count;
    }

    // =====================================================================
    //  COMPARAISON, CRITÈRE PAR CRITÈRE
    // =====================================================================

    /** Passe au prochain critère à comparer, ou termine. La ligne est enregistrée. */
    private static function proceed(\stdClass $class): ?\stdClass {
        global $DB;
        $last = (int)$DB->get_field_sql('SELECT MAX(f.position) FROM {' . review::FINDING . '} f
                JOIN {' . review::RUN . '} r ON r.id = f.runid WHERE r.assignment = ? AND r.harmony = ?',
            array($class->assignment, self::COMPARED));
        for (; $class->position <= $last; $class->position++) {
            $sheets = self::sheets((int)$class->assignment, (int)$class->position);
            // Toutes au même niveau : rien à harmoniser.
            if (count(array_unique(array_column($sheets, 'rank'))) > 1 && in_array(true, array_column($sheets, 'open'), true)) {
                self::save($class);
                return self::payload($class);
            }
        }
        self::save($class);
        self::conclude($class);
        return null;
    }

    private static function payload(\stdClass $class): \stdClass {
        return (object)array('assignment' => (int)$class->assignment, 'position' => (int)$class->position);
    }

    /** Classe dont ce payload est l'étape en cours, ou null s'il est périmé. */
    private static function active(\stdClass $payload): ?\stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, array('assignment' => (int)$payload->assignment, 'status' => self::COMPARING,
            'position' => (int)$payload->position)) ?: null;
    }

    /**
     * Fiches jugées de ce critère, de la plus basse à la plus haute. Les copies
     * notées par l'enseignant sont laissées de côté : son avis n'est pas à revoir.
     * Les anciennes tentatives aussi : seule la dernière fait la note de l'élève.
     *
     * @return array[] numéro de copie => {finding, rank, open : le niveau peut encore changer}
     */
    private static function sheets(int $assignid, int $position): array {
        global $DB;
        $plugin = null;
        $groups = array();
        foreach ($DB->get_records_sql('SELECT r.* FROM {' . review::RUN . '} r
                JOIN {assignfeedback_ai_grade} fb ON fb.id = r.feedbackid
                JOIN {assign_grades} g ON g.id = fb.grade
               WHERE r.assignment = ? AND r.status = ? AND r.harmony <> ? AND NOT EXISTS (SELECT 1 FROM {assign_grades} n
                     WHERE n.assignment = g.assignment AND n.userid = g.userid AND n.attemptnumber > g.attemptnumber)
            ORDER BY r.id', array($assignid, review::DONE, self::WAITING)) as $run) {
            $plugin = $plugin ?: review::plugin($run);
            $sheet  = review::sheets($run)[$position] ?? null;
            if (!$sheet || !$sheet['final'] || $sheet['final']->status !== review::JUDGED
                    || $plugin->decided_by_teacher((int)$run->feedbackid)) {
                continue;
            }
            // Une grille modifiée entre deux copies donne d'autres niveaux : on ne les mélange pas.
            $groups[sha1($sheet['final']->label . $sheet['final']->levels)][(int)$run->id] = array('finding' => $sheet['final'],
                'rank' => agent::rank($sheet['final']), 'open' => (int)$run->harmony === self::COMPARED);
        }
        $sheets = array();
        foreach ($groups as $group) {
            $sheets = (count($group) > count($sheets)) ? $group : $sheets;
        }
        uasort($sheets, function($a, $b) {
            return $a['rank'] <=> $b['rank'] ?: $a['finding']->runid <=> $b['finding']->runid;
        });
        return $sheets;
    }

    /** Demande de comparaison, ou null si elle est périmée. */
    public static function next_request(\stdClass $payload): ?request {
        $class = self::active($payload);
        if (!$class) {
            return null;
        }
        $cfg    = review::config((int)$class->assignment);
        $sheets = self::sheets((int)$class->assignment, (int)$class->position);
        list($messages, $options) = agent::comparison_request($cfg, $sheets,
            min(self::MAX_COPY_CHARS, intdiv(self::MAX_CHARS, max(1, count($sheets)))));
        return \assign_feedback_ai::targeted_request($messages, $options, $cfg, 0);
    }

    /** Applique une comparaison et renvoie l'étape suivante. */
    public static function advance(\stdClass $payload, array $result): ?\stdClass {
        $next = null;
        $lock = self::lock((int)$payload->assignment);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        try {
            $class = self::active($payload);
            if (!$class) {
                return null;
            }
            self::reopen(self::sheets((int)$class->assignment, (int)$class->position), (array)($result['situations'] ?? array()));
            $class->position++;
            $class->attempts = 0;
            $class->error    = null;
            $next = self::proceed($class);
        } finally {
            $lock->release();
        }
        if (!$next) {
            review::dispatch();
            self::check((int)$payload->assignment); // Copies corrigées pendant la comparaison.
        }
        return $next;
    }

    /** Prépare la relecture des copies qui n'ont pas le niveau commun à leur groupe. */
    private static function reopen(array $sheets, array $groups) {
        global $DB;
        foreach ($groups as $group) {
            $copies     = array_intersect_key($sheets, array_flip(array_map('intval', (array)($group['copies'] ?? array()))));
            $rank       = self::common_level($copies);
            $references = array();
            foreach ($copies as $copy) {
                if ($copy['rank'] === $rank && count($references) < self::MAX_REFERENCES) {
                    $references[] = array('constat' => \core_text::substr(agent::facts_only((string)$copy['finding']->observation), 0,
                        self::MAX_REFERENCE_CHARS));
                }
            }
            foreach ($references ? $copies : array() as $copy) {
                $finding = $copy['finding'];
                $key     = array('runid' => $finding->runid, 'position' => $finding->position, 'pass' => review::HARMONY);
                if (!$copy['open'] || $copy['rank'] === $rank || $DB->record_exists(review::FINDING, $key)) {
                    continue;
                }
                $reason = agent::plain_reason(is_string($group['faits'] ?? null) ? trim($group['faits']) : '',
                    (int)$finding->runid, array_keys($sheets));
                $DB->insert_record(review::FINDING, (object)($key + array('criterionid' => $finding->criterionid,
                    'label' => $finding->label, 'levels' => $finding->levels,
                    'brief' => json_encode(array('raison' => \core_text::substr($reason, 0, 600), 'references' => $references,
                        'commun' => $rank, 'actuel' => $copy['rank']), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE))));
            }
        }
    }

    /**
     * Niveau à donner à des copies équivalentes : le plus fréquent, le plus haut
     * en cas d'égalité. Une note déjà partie ne bouge plus : s'il y en a, ce sont
     * elles qui fixent le niveau.
     *
     * @param array[] $copies voir sheets()
     * @return int 0 si ces copies ont déjà le même niveau
     */
    public static function common_level(array $copies): int {
        $ranks = array_column($copies, 'rank');
        if (count(array_unique($ranks)) < 2) {
            return 0;
        }
        $settled = array_column(array_filter($copies, function($copy) {
            return !$copy['open'];
        }), 'rank');
        $votes = array_count_values($settled ?: $ranks);
        return max(array_keys($votes, max($votes)));
    }

    /** Comparaison finie : les copies sans écart reçoivent leur note, les autres sont relues. */
    private static function conclude(\stdClass $class) {
        global $DB;
        foreach ($DB->get_records(review::RUN, array('assignment' => $class->assignment, 'harmony' => self::COMPARED), 'id') as $run) {
            // Seulement les relectures à faire : celles d'une harmonisation précédente sont terminées.
            if ($DB->record_exists(review::FINDING, array('runid' => $run->id, 'pass' => review::HARMONY, 'status' => review::PENDING))) {
                review::reopen($run);
            } else {
                review::release($run);
            }
        }
        $class->status       = self::DONE;
        $class->nowait       = 0;
        $class->timefinished = time();
        self::save($class);
    }

    /** @return int|null délai avant un nouvel essai, null pour abandonner */
    public static function step_failed(\stdClass $payload, string $error, bool $permanent): ?int {
        global $DB;
        $lock = self::lock((int)$payload->assignment);
        if (!$lock) {
            return 60;
        }
        try {
            $class = self::active($payload);
            if (!$class) {
                return null;
            }
            $class->attempts++;
            $class->error = $error;
            $retry = !$permanent && $class->attempts < review::MAX_ATTEMPTS;
            if (!$retry) {
                // Les notes continuent d'attendre : l'enseignant peut relancer.
                $class->status = self::FAILED;
                $runs = $DB->get_records(review::RUN, array('assignment' => $class->assignment, 'harmony' => self::COMPARED));
                foreach ($runs as $run) {
                    review::drop_harmony((int)$run->id);
                    $DB->set_field(review::RUN, 'harmony', self::WAITING, array('id' => $run->id));
                }
            }
            self::save($class);
            return $retry ? 60 * $class->attempts * $class->attempts : null;
        } finally {
            $lock->release();
        }
    }

    // =====================================================================
    //  REPRISE ET RAPPEL
    // =====================================================================

    /**
     * Passage régulier : reprend une comparaison perdue, lance celles que plus
     * rien ne retient (échéance passée, élève désinscrit…), et prévient les
     * enseignants dont la séance surveillée vient de se terminer.
     *
     * @return \stdClass[] payloads
     */
    public static function pending(int $before): array {
        global $DB;
        foreach ($DB->get_fieldset_sql('SELECT DISTINCT assignment FROM {' . review::RUN . '} WHERE status = ? AND harmony = ?',
                array(review::DONE, self::WAITING)) as $assignid) {
            try {
                self::check((int)$assignid);
            } catch (\Throwable $e) {
                debugging('local_projectreview : harmonisation du devoir ' . $assignid . ' — ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
        self::remind();
        return array_map(array(self::class, 'payload'), array_values($DB->get_records_select(self::TABLE,
            'status = ? AND timemodified < ?', array(self::COMPARING, $before))));
    }

    /**
     * Fin d'une séance surveillée (local_classhours, facultatif) : rappelle à
     * l'enseignant qui l'a ouverte où en sont les copies. Une fois par séance,
     * quand plus aucun groupe ni tiers-temps n'est ouvert.
     */
    private static function remind() {
        global $DB;
        if (!class_exists('\\local_classhours\\gate')) {
            return;
        }
        $now = time();
        $gates = $DB->get_records_sql("SELECT g.id, g.courseid, g.cmid, g.openedby, g.timeclosed, cm.instance
              FROM {" . \local_classhours\gate::TABLE . "} g
              JOIN {course_modules} cm ON cm.id = g.cmid
              JOIN {modules} m ON m.id = cm.module AND m.name = 'assign'
              JOIN {assignfeedback_ai} c ON c.assignment = cm.instance AND c.agentmode = 1 AND c.agentharmony = 1
             WHERE g.timeclosed > ? AND g.timeclosed <= ?
          ORDER BY g.timeclosed, g.id", array($now - DAYSECS, $now - self::REMIND_DELAY));
        $sessions = array();
        foreach ($gates as $gate) {
            $sessions[(int)$gate->instance][] = $gate;
        }
        foreach ($sessions as $assignid => $gates) {
            $end   = (int)end($gates)->timeclosed;
            $class = self::row($assignid);
            if ((int)$class->notified >= $end || \local_classhours\gate::active_for_cm((int)$gates[0]->courseid, (int)$gates[0]->cmid)) {
                continue;
            }
            $since = (int)$class->notified;
            $DB->set_field(self::TABLE, 'notified', $end, array('id' => $class->id));
            try {
                self::notify($assignid, array_unique(array_column(array_filter($gates, function($gate) use ($since) {
                    return (int)$gate->timeclosed > $since;
                }), 'openedby')));
            } catch (\Throwable $e) {
                debugging('local_projectreview : rappel du devoir ' . $assignid . ' non envoyé — ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }
    }

    /** @param int[] $teacherids enseignants qui ont ouvert la séance */
    private static function notify(int $assignid, array $teacherids) {
        global $DB;
        if (!self::enabled(review::config($assignid))) {
            return;
        }
        $count = self::count($assignid);
        if (!$count->submitted) {
            return;
        }
        $assign   = review::assign((object)array('assignment' => $assignid));
        $context  = $assign->get_context();
        $teachers = array_filter(array_map(array('core_user', 'get_user'), array_map('intval', $teacherids)), function($user) use ($context) {
            return $user && !$user->deleted && !$user->suspended && has_capability('assignfeedback/ai:generate', $context, $user);
        });
        // Séance ouverte par quelqu'un qui n'enseigne plus ici : tous les correcteurs sont prévenus.
        $teachers = $teachers ?: get_enrolled_users($context, 'assignfeedback/ai:generate', 0, 'u.*', null, 0, 0, true);
        $waiting  = $DB->record_exists_select(review::RUN, 'assignment = ? AND harmony <> ?', array($assignid, self::RELEASED));
        $state    = !$waiting ? 'done' : (($count->missing || $count->failed) ? 'todo' : 'auto');
        $url      = new \moodle_url('/mod/assign/feedback/ai/manage.php', array('id' => $assign->get_course_module()->id), 'harmony');
        foreach ($teachers as $teacher) {
            $string = function($name, $a = null) use ($teacher) {
                return get_string_manager()->get_string($name, 'local_projectreview', $a, $teacher->lang);
            };
            $a = $count;
            $a->activity = format_string($assign->get_instance()->name, true, array('context' => $context));
            $body = $string('msg_harmony_count', $a) . "\n\n" . $string('msg_harmony_' . $state);

            $message = new \core\message\message();
            $message->component         = review::COMPONENT;
            $message->name              = 'harmony';
            $message->userfrom          = \core_user::get_noreply_user();
            $message->userto            = $teacher;
            $message->subject           = $string('msg_harmony_subject', $a);
            $message->fullmessage       = $body;
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml   = nl2br(s($body)) . '<p>' . html_writer::link($url, s($string('msg_harmony_link'))) . '</p>';
            $message->smallmessage      = $message->subject;
            $message->notification      = 1;
            $message->contexturl        = $url->out(false);
            $message->contexturlname    = $string('msg_harmony_link');
            $message->courseid          = (int)$assign->get_course()->id;
            message_send($message);
        }
    }

    // =====================================================================
    //  PAGE DE GESTION
    // =====================================================================

    /**
     * Encart de la page de gestion : état, bouton, changements.
     *
     * @param \assign     $assign
     * @param \moodle_url $action adresse du bouton « lancer sans attendre »
     * @return string HTML
     */
    public static function panel(\assign $assign, \moodle_url $action): string {
        global $DB, $OUTPUT;
        $assignid = (int)$assign->get_instance()->id;
        $questions = questions::panel($assign);
        if (!self::enabled(review::config($assignid))) {
            return $questions;
        }
        $class   = self::row($assignid);
        $count   = self::count($assignid);
        $string  = function($name, $a = null) {
            return get_string($name, 'local_projectreview', $a);
        };
        $waiting = $DB->count_records_select(review::RUN, 'assignment = ? AND harmony = ?', array($assignid, self::WAITING));
        $reading = $DB->count_records_select(review::RUN, 'assignment = ? AND harmony = ? AND status IN (?, ?)',
            array($assignid, self::RELEASED, review::QUEUED, review::RUNNING));
        $html = $questions . html_writer::tag('h3', $string('harmony'), array('id' => 'harmony'))
            . html_writer::tag('p', s($string('msg_harmony_count', $count)));
        $button = '';
        if ($class->status === self::COMPARING) {
            $state = $string('harmony_comparing');
        } else if ($reading) {
            $state = $string('harmony_reading', $reading);
        } else if ($class->status === self::FAILED) {
            $state  = $string('harmony_failed', s((string)$class->error));
            $button = $string('harmony_retry');
        } else if ($waiting && $class->nowait) {
            $state = $string('harmony_soon');
        } else if ($waiting && ($count->missing || $count->failed)) {
            $state  = $string('harmony_waiting');
            $button = $string('harmony_start');
        } else if ($waiting) {
            $state = $string('harmony_auto');
        } else {
            $state = $class->timefinished ? $string('harmony_done', userdate((int)$class->timefinished)) : $string('harmony_none');
        }
        $html .= html_writer::div($state, 'alert alert-' . (($class->status === self::FAILED) ? 'warning' : 'info'));
        if ($button !== '') {
            $html .= html_writer::div($OUTPUT->single_button($action, $button, 'post'), 'mb-3');
        }
        return $html . self::changes($assign);
    }

    /** Tableau des copies relues, avec le niveau avant et après. */
    private static function changes(\assign $assign): string {
        global $DB;
        $table = new \html_table();
        $table->head = array_map(function($name) {
            return get_string('harmony_' . $name, 'local_projectreview');
        }, array('student', 'criterion', 'result', 'reason'));
        $blind = $assign->is_blind_marking();
        $cm    = $assign->get_course_module();
        foreach ($DB->get_records_select(review::RUN, 'assignment = ? AND id IN (SELECT runid FROM {' . review::FINDING . '} WHERE pass = ?)',
                array((int)$assign->get_instance()->id, review::HARMONY), 'id') as $run) {
            if (!groups_user_groups_visible($assign->get_course(), (int)$run->userid, $cm)) {
                continue;
            }
            $name = $blind ? get_string('participant', 'assign') . ' ' . $assign->get_uniqueid_for_user($run->userid)
                : fullname(\core_user::get_user($run->userid, '*', MUST_EXIST));
            $link = html_writer::link(new \moodle_url('/local/projectreview/view.php', array('id' => $run->feedbackid)), s($name));
            foreach (review::sheets($run) as $sheet) {
                if ($sheet['harmony']) {
                    $table->data[] = array($link, s($sheet['label']), s(self::outcome($sheet)), s(self::reason($sheet['harmony'])));
                }
            }
        }
        return empty($table->data) ? '' : html_writer::table($table);
    }

    /** Résultat d'une relecture, en clair. */
    public static function outcome(array $sheet): string {
        if ($sheet['harmony']->status === review::PENDING) {
            return get_string('harmony_pending', 'local_projectreview');
        }
        return $sheet['previous'] ? $sheet['previous']->level . ' → ' . $sheet['final']->level
            : get_string('harmony_confirmed', 'local_projectreview', $sheet['final']->level);
    }

    /** Cette relecture est-elle celle de l'harmonisation en cours ? Une fois la note partie, seul le motif est gardé. */
    public static function fresh(\stdClass $finding): bool {
        return isset(json_decode((string)$finding->brief, true)['commun']);
    }

    /** Écart relevé par la comparaison. */
    public static function reason(\stdClass $finding): string {
        return (string)(json_decode((string)$finding->brief, true)['raison'] ?? '');
    }

    // =====================================================================
    //  DONNÉES
    // =====================================================================

    /** Oublie la classe : devoir supprimé ou réinitialisé. */
    public static function forget(int $assignid) {
        global $DB;
        $DB->delete_records(self::TABLE, array('assignment' => $assignid));
    }

    private static function row(int $assignid): \stdClass {
        global $DB;
        if (!$DB->record_exists(self::TABLE, array('assignment' => $assignid))) {
            try {
                $DB->insert_record(self::TABLE, (object)array('assignment' => $assignid, 'timemodified' => time()));
            } catch (\dml_write_exception $e) {
                unset($e); // Créée entre-temps par un autre processus.
            }
        }
        return $DB->get_record(self::TABLE, array('assignment' => $assignid), '*', MUST_EXIST);
    }

    private static function save(\stdClass $class) {
        global $DB;
        $class->timemodified = time();
        $DB->update_record(self::TABLE, $class);
    }

    /** @return \core\lock\lock|false */
    private static function lock(int $assignid) {
        return review::lock('class_' . $assignid);
    }
}

<?php
namespace local_projectreview;

defined('MOODLE_INTERNAL') || die();

use local_aifeedback\jobs;
use local_aifeedback\request;

/**
 * Déroulement d'une correction : collecte, enquêtes, confrontation, synthèse.
 *
 * Chaque critère est jugé par deux enquêtes qui ne se voient pas. Si elles
 * s'accordent, c'est fini ; sinon une troisième lit les deux avis, vérifie ce
 * qui les sépare et tranche. Les enquêtes d'une copie avancent sur plusieurs
 * lignes (réglage « lanes »), une par serveur d'IA : dès qu'une ligne a rendu
 * sa fiche, elle prend la suivante.
 *
 * Chaque appel au modèle est un job de local_aifeedback. L'état est enregistré
 * après chaque réponse : une correction interrompue reprend au dernier tour.
 * Les copies passent l'une après l'autre (réglage « maxparallel ») : c'est ce
 * qui permet au serveur de garder en cache le dossier de la copie en cours.
 */
class review {

    const COMPONENT = 'local_projectreview';
    const RUN       = 'local_projectreview_run';
    const FINDING   = 'local_projectreview_finding';

    /** États d'une correction. */
    const COLLECTING = 'collecting';
    const QUEUED     = 'queued';
    const RUNNING    = 'running';
    const DONE       = 'done';
    const FAILED     = 'failed';

    /** États d'une fiche. */
    const PENDING = 'pending';
    const JUDGED  = 'judged';
    const UNSURE  = 'unsure';

    /** Fiche qui départage les avis indépendants (pass 1 et 2). */
    const ARBITRATION = 3;
    /** Relecture d'une copie relevée par la comparaison de la classe. */
    const HARMONY = 4;
    /** Vérification des faits de la fiche retenue, voir checker. */
    const CHECK = 5;
    /** Nouvelle enquête, quand la fiche retenue affirme quelque chose de faux. */
    const REVISION = 6;
    /** Vérification des faits de cette nouvelle fiche. */
    const RECHECK = 7;

    /** Échecs d'une même étape avant d'abandonner. */
    const MAX_ATTEMPTS = 3;
    /** Critères au plus, pour un devoir sans grille. */
    const MAX_ITEMS = 8;
    /** Colonnes d'une fiche sans la conversation de l'agent, de loin la plus lourde. */
    const LIGHT = 'id, runid, position, pass, started, attempts, criterionid, label, levels, brief, status, reason, level, certainty,
        observation, remark, proofs, turns, rejections, context, rules, timemodified';

    // =====================================================================
    //  POINTS D'ENTRÉE (assignfeedback_ai)
    // =====================================================================

    /**
     * Commence la correction d'une copie, à la place de celle en cours.
     *
     * @param int  $feedbackid ligne {assignfeedback_ai_grade}
     * @param bool $recollect  relire le dépôt même si la remise n'a pas changé
     * @param int  $delay      secondes d'attente avant de lire le travail : l'élève peut encore le modifier
     */
    public static function start(int $feedbackid, bool $recollect = false, int $delay = 0) {
        global $DB;

        $fb   = $DB->get_record('assignfeedback_ai_grade', array('id' => $feedbackid), '*', MUST_EXIST);
        $old  = $DB->get_record(self::RUN, array('feedbackid' => $feedbackid));
        // Une réponse de l'ancienne correction est peut-être en cours d'enregistrement : elle finit d'abord.
        $lock = $old ? self::lock('run_' . $old->id) : false;
        try {
            $now = time();
            $run = (object)array('feedbackid' => $feedbackid, 'assignment' => $fb->assignment, 'userid' => $fb->userid,
                'status' => self::COLLECTING, 'timecreated' => $now, 'timemodified' => $now);

            $archive = null;
            if ($old) {
                if (!$recollect && $old->stamp !== '') {
                    $archive = self::archive_file($old);
                    foreach (array('stamp', 'url', 'sha', 'ignored', 'people') as $field) {
                        $run->$field = $archive ? $old->$field : ($run->$field ?? '');
                    }
                }
                $DB->delete_records(self::RUN, array('id' => $old->id));
                // Elle a pu rendre son résultat, ou son échec, depuis que la copie est remise en attente.
                $DB->update_record('assignfeedback_ai_grade', (object)array('id' => $feedbackid, 'status' => 'pending',
                    'error_message' => null));
            }
            $run->id = $DB->insert_record(self::RUN, $run);
            if ($archive) {
                get_file_storage()->create_file_from_storedfile(array('itemid' => $run->id), $archive);
            }
            if ($old) {
                self::delete_content($old);
            }
        } finally {
            if ($lock) {
                $lock->release();
            }
        }
        task\collect::queue((int)$run->id, $delay);
    }

    /** Cette copie est-elle corrigée par l'agent ? */
    public static function owns_feedback(int $feedbackid): bool {
        global $DB;
        return $DB->record_exists(self::RUN, array('feedbackid' => $feedbackid));
    }

    /** Abandonne la correction d'une copie : le devoir n'est plus confié à l'agent. */
    public static function forget(int $feedbackid) {
        global $DB;
        self::delete_runs($DB->get_records(self::RUN, array('feedbackid' => $feedbackid)));
    }

    /** Efface les corrections d'un devoir (devoir supprimé ou cours réinitialisé). */
    public static function delete_for_assignment(int $assignid) {
        global $DB;
        self::delete_runs($DB->get_records(self::RUN, array('assignment' => $assignid)));
        harmony::forget($assignid);
        questions::forget($assignid);
    }

    /** @param \stdClass[] $runs lignes de RUN */
    public static function delete_runs(array $runs) {
        global $DB;
        foreach ($runs as $run) {
            $lock = self::lock('run_' . $run->id); // Une réponse en cours d'enregistrement finit d'abord.
            $DB->delete_records(self::RUN, array('id' => $run->id));
            self::delete_content($run);
            if ($lock) {
                $lock->release();
            }
        }
        if ($runs) {
            self::dispatch();
        }
    }

    private static function delete_content(\stdClass $run) {
        global $DB;
        $DB->delete_records(self::FINDING, array('runid' => $run->id));
        // Le contexte a pu disparaître avec le devoir : les fichiers sont alors déjà partis.
        $context = self::context($run);
        if ($context) {
            get_file_storage()->delete_area_files($context->id, self::COMPONENT, 'archive', $run->id);
        }
    }

    /** Lien vers le dossier de la copie, avec l'avancement ('' si l'agent n'intervient pas). */
    public static function teacher_link(int $feedbackid): string {
        global $DB;
        $run = $DB->get_record(self::RUN, array('feedbackid' => $feedbackid));
        if (!$run) {
            return '';
        }
        $link = \html_writer::link(new \moodle_url('/local/projectreview/view.php', array('id' => $feedbackid)),
            get_string('opendossier', 'local_projectreview'), array('target' => '_blank'));
        $over     = $run->status === self::FAILED || ($run->status === self::DONE && (int)$run->harmony === harmony::RELEASED);
        $progress = $over ? '' : ' — ' . s(self::progress($run));
        if (!$over && questions::open((int)$run->assignment)) {
            $cm        = get_coursemodule_from_instance('assign', (int)$run->assignment, 0, false, MUST_EXIST);
            $progress .= ' ' . \html_writer::link(questions::url((int)$cm->id), get_string('msg_questions_link', 'local_projectreview'));
        }
        return \html_writer::div($link . alerts::badge($run) . $progress, 'mb-3');
    }

    /** Avancement en clair. */
    public static function progress(\stdClass $run): string {
        global $DB;
        if (in_array($run->status, array(self::QUEUED, self::DONE), true) && (int)$run->harmony !== harmony::RELEASED
                && questions::busy((int)$run->assignment)) {
            return get_string('progress_questions', 'local_projectreview');
        }
        if ((int)$run->harmony !== harmony::RELEASED && $run->status === self::DONE) {
            return get_string('progress_waiting', 'local_projectreview');
        }
        if ((int)$run->harmony === harmony::RELEASED && in_array($run->status, array(self::QUEUED, self::RUNNING), true)) {
            return get_string('progress_harmony', 'local_projectreview');
        }
        if ($run->status === self::RUNNING) {
            $sheets = self::sheets($run);
            $done   = count(array_filter($sheets, function($sheet) {
                return $sheet['final'] && !$sheet['open'];
            }));
            return ($done < count($sheets)) ? get_string('progress_running', 'local_projectreview',
                (object)array('current' => $done, 'total' => count($sheets))) : get_string('progress_synthesis', 'local_projectreview');
        }
        if ($run->status === self::COLLECTING) {
            $start = (int)$DB->get_field('assignfeedback_ai_grade', 'notbefore', array('id' => $run->feedbackid));
            if ($start > time()) {
                return get_string('progress_editable', 'local_projectreview', userdate($start, get_string('strftimetime', 'langconfig')));
            }
        }
        return get_string('progress_' . $run->status, 'local_projectreview');
    }

    // =====================================================================
    //  COLLECTE
    // =====================================================================

    /**
     * Fige la remise et prépare les enquêtes (tâche collect).
     *
     * @param int $runid
     * @return int secondes avant un nouvel essai, 0 si la tâche est terminée
     */
    public static function collect(int $runid): int {
        global $DB, $CFG;

        $run = $DB->get_record(self::RUN, array('id' => $runid, 'status' => self::COLLECTING));
        if (!$run) {
            return 0; // Remplacée.
        }
        // Lue avant la remise : si l'élève remet à nouveau entre-temps, « revision » aura changé.
        $fb = $DB->get_record('assignfeedback_ai_grade', array('id' => $run->feedbackid), 'id, revision, notbefore');
        if (!$fb) {
            self::delete_runs(array($run)); // Copie supprimée.
            return 0;
        }
        // Une erreur fatale (mémoire) ne passe par aucun catch : « step », sans usage avant les enquêtes, garde
        // le nombre de lectures commencées et jamais finies.
        if ((int)$run->step >= self::MAX_ATTEMPTS) {
            self::fail_run($run, get_string('collectcrashed', 'local_projectreview'));
            return 0;
        }
        self::touch($run, array('step' => (int)$run->step + 1));
        $run->step = 0;
        $tmp = null;
        try {
            $assign    = self::assign($run);
            $collector = new collector($assign, (int)$run->userid, self::attempt($run));
            if ((int)$fb->notbefore && $collector->withdrawn()) {
                self::drop($run, $fb);
                return 0;
            }
            $stamp     = $collector->stamp();
            if ($run->stamp !== $stamp || !self::archive_file($run)
                    // Archive d'avant l'enregistrement des générateurs : refaite, sauf si le dépôt a pu changer depuis.
                    || ($run->sha === '' && self::archive($run)->generators() === null)) {
                $tmp   = tempnam($CFG->tempdir, 'project');
                $built = $collector->build($tmp);
                $run->stamp   = $stamp;
                $run->url     = $built['url'];
                $run->sha     = $built['sha'];
                $run->ignored = implode(', ', $built['ignored']);
                $run->people  = json_encode($built['people'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                $fs = get_file_storage();
                $fs->delete_area_files($assign->get_context()->id, self::COMPONENT, 'archive', $run->id);
                $fs->create_file_from_pathname(array('contextid' => $assign->get_context()->id, 'component' => self::COMPONENT,
                    'filearea' => 'archive', 'itemid' => $run->id, 'filepath' => '/', 'filename' => 'archive.zip'), $tmp);
            }
            $archive    = self::archive($run);
            $generators = $archive->generators(); // La relance a vidé ce champ, même quand l'archive est reprise.
            $DB->set_field('assignfeedback_ai_grade', 'pdfgenerators', $generators ? implode(', ', $generators) : null,
                array('id' => $run->feedbackid));
            $facts      = facts::compute($archive, $collector->dates());
            $run->facts = json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $run->alerts = alerts::encode(alerts::compute($archive));
            $items      = self::items($assign);
        } catch (github_exception $e) {
            $run->attempts++;
            if ($e->kind === 'ratelimit' || ($e->kind === 'unavailable' && $run->attempts < self::MAX_ATTEMPTS)) {
                // Limite de requêtes de GitHub : elle se libère au bout d'une heure au plus.
                $delay = ($e->kind === 'ratelimit') ? max(60, min(HOURSECS + 300, $e->retryat - time() + 30))
                    : 300 * $run->attempts;
                if ($run->attempts <= 24) {
                    self::touch($run, array('attempts' => $run->attempts, 'error' => $e->getMessage(), 'step' => 0));
                    return $delay;
                }
            }
            self::fail_run($run, jobs::describe($e));
            return 0;
        } catch (\Throwable $e) {
            self::fail_run($run, jobs::describe($e));
            return 0;
        } finally {
            if ($tmp !== null) {
                @unlink($tmp);
            }
        }

        $lock = self::lock('run_' . $run->id);
        try {
            if (!self::exists($run)) {
                self::delete_content($run); // Remplacée pendant la lecture : la nouvelle a sa propre archive.
                return 0;
            }
            $DB->delete_records(self::FINDING, array('runid' => $run->id));
            $opinions = agent::setting('opinions', 2, 1, 2);
            foreach ($items as $position => $item) {
                for ($pass = 1; $pass <= $opinions; $pass++) {
                    $DB->insert_record(self::FINDING, (object)array(
                        'runid'       => $run->id,
                        'position'    => $position,
                        'pass'        => $pass,
                        'criterionid' => $item['id'],
                        'label'       => $item['label'],
                        'levels'      => json_encode($item['levels'], JSON_UNESCAPED_UNICODE),
                    ));
                }
            }
            $run->status   = self::QUEUED;
            $run->attempts = 0;
            $run->error    = null;
            self::touch($run);
        } finally {
            if ($lock) {
                $lock->release();
            }
        }
        self::dispatch();
        return 0;
    }

    /**
     * Remise retirée, ou remise à l'état de brouillon pendant l'attente : il n'y
     * a plus rien à corriger. La prochaine remise créera une nouvelle ligne.
     *
     * @param \stdClass $run
     * @param \stdClass $fb ligne {assignfeedback_ai_grade} : id, revision
     */
    private static function drop(\stdClass $run, \stdClass $fb) {
        global $DB;
        $DB->delete_records('assignfeedback_ai_grade', array('id' => $fb->id, 'revision' => $fb->revision));
        if ($DB->record_exists('assignfeedback_ai_grade', array('id' => $fb->id))) {
            return; // Remise à nouveau à l'instant : start() remplace cette correction.
        }
        // Remise de groupe : les autres membres attendaient cette correction.
        $DB->delete_records('assignfeedback_ai_grade', array('leadrow' => $fb->id, 'status' => 'pending'));
        self::delete_runs(array($run));
    }

    /** Tentative corrigée : une ancienne ligne relancée ne doit pas lire le dernier travail. */
    private static function attempt(\stdClass $run): int {
        global $DB;
        $attempt = $DB->get_field_sql('SELECT g.attemptnumber FROM {assign_grades} g
                JOIN {assignfeedback_ai_grade} fb ON fb.grade = g.id WHERE fb.id = ?', array($run->feedbackid));
        return ($attempt === false) ? -1 : (int)$attempt;
    }

    /** La correction est-elle toujours celle de la copie ? Sinon, son résultat ne doit plus rien écrire. */
    private static function exists(\stdClass $run): bool {
        global $DB;
        return $DB->record_exists(self::RUN, array('id' => $run->id));
    }

    /**
     * Ce qu'il faut juger : les critères de la grille, sinon les compétences
     * évaluées, sinon le travail dans son ensemble.
     *
     * @return array[] {id, label, levels[]}
     */
    private static function items(\assign $assign): array {
        $rubric = \assignfeedback_ai\rubric::controller($assign);
        $items  = array();
        if ($rubric) {
            foreach (\assignfeedback_ai\rubric::criteria($rubric) as $id => $criterion) {
                $levels = array();
                foreach ($criterion['levels'] as $label => $level) {
                    $levels[] = array('label' => $label, 'definition' => $level['definition'], 'score' => $level['score']);
                }
                $items[] = array('id' => $id, 'label' => $criterion['description'], 'levels' => $levels);
            }
            return $items;
        }
        $cfg = self::config((int)$assign->get_instance()->id);
        foreach (preg_split('/\R/u', \assignfeedback_ai\competencies::text($cfg)) as $line) {
            $line = trim(preg_replace('/^[\s\-*•–]+/u', '', $line));
            if ($line !== '' && count($items) < self::MAX_ITEMS) {
                $items[] = array('id' => 0, 'label' => $line, 'levels' => agent::standard_levels());
            }
        }
        return $items ?: array(array('id' => 0, 'label' => get_string('wholework', 'local_projectreview'),
            'levels' => agent::standard_levels()));
    }

    // =====================================================================
    //  ENQUÊTES
    // =====================================================================

    /**
     * Lance les copies en attente, dans la limite réglée. Appelée dès qu'une
     * place se libère, et toutes les cinq minutes par sécurité.
     */
    public static function dispatch() {
        global $DB;

        $lock = self::lock('dispatch');
        if (!$lock) {
            return;
        }
        $idle = array();
        try {
            $free = agent::setting('maxparallel', 1, 1, 20) - $DB->count_records(self::RUN, array('status' => self::RUNNING));
            foreach ($DB->get_records(self::RUN, array('status' => self::QUEUED), 'timecreated, id') as $run) {
                // Une question est posée à l'enseignant : sa réponse peut changer les niveaux de toute la classe.
                if ($free > 0 && !questions::busy((int)$run->assignment)) {
                    $free--;
                    $run->status      = self::RUNNING;
                    $run->timestarted = time() - max(0, $run->timefinished - $run->timestarted); // Une relecture s'ajoute.
                    self::touch($run);
                    $payloads = self::open_lanes($run);
                    foreach ($payloads as $payload) {
                        jobs::enqueue(self::COMPONENT, $payload);
                    }
                    if (!$payloads) {
                        $idle[] = (int)$run->id;
                    }
                } else {
                    // Elle attend son tour : la page des corrections en échec ne doit pas la croire bloquée.
                    self::touch($run, array());
                }
            }
        } finally {
            $lock->release();
        }
        array_map(array(self::class, 'resume'), $idle);
    }

    /** Copie lancée sans fiche à remplir : la suite, tout de suite, sinon elle occuperait la place pour rien. */
    private static function resume(int $runid) {
        global $DB;
        $lock = self::lock('run_' . $runid);
        if (!$lock) {
            return; // Reprise par pending().
        }
        try {
            $run = $DB->get_record(self::RUN, array('id' => $runid, 'status' => self::RUNNING));
            if ($run && self::awaited($run) && ($next = self::proceed($run))) {
                jobs::enqueue(self::COMPONENT, $next);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Étape à demander au modèle : le prochain tour d'une fiche, ou la synthèse
     * (finding = 0). « step » augmente à chaque réponse appliquée : une réponse
     * en retard porte un ancien numéro.
     */
    public static function payload(\stdClass $run, ?\stdClass $finding = null): \stdClass {
        return (object)array('runid' => (int)$run->id, 'finding' => $finding ? (int)$finding->id : 0,
            'step' => $finding ? (int)$finding->turns : (int)$run->step);
    }

    /** @return array [correction, fiche ou null pour la synthèse], ou [null, null] si l'étape est périmée */
    private static function active(\stdClass $payload): array {
        global $DB;
        $step = (int)($payload->step ?? -1);
        $run  = $DB->get_record(self::RUN, array('id' => (int)($payload->runid ?? 0), 'status' => self::RUNNING));
        if (!$run || !self::awaited($run)) {
            return array(null, null);
        }
        if (!empty($payload->finding)) {
            $finding = $DB->get_record(self::FINDING, array('id' => (int)$payload->finding, 'runid' => $run->id,
                'status' => self::PENDING, 'turns' => $step));
            return $finding ? array($run, $finding) : array(null, null);
        }
        return ((int)$run->step === $step && !self::unfinished($run)) ? array($run, null) : array(null, null);
    }

    /** Le devoir attend-il encore cette correction ? */
    private static function awaited(\stdClass $run): bool {
        global $DB;
        return $DB->record_exists('assignfeedback_ai_grade', array('id' => $run->feedbackid, 'status' => 'pending'));
    }

    private static function unfinished(\stdClass $run): bool {
        global $DB;
        return $DB->record_exists(self::FINDING, array('runid' => $run->id, 'status' => self::PENDING));
    }

    /**
     * Prend la prochaine fiche à remplir : les arbitrages, les enquêtes dans
     * l'ordre des critères, puis les vérifications et ce qu'elles font refaire.
     * Elles n'ont pas le même début de demande : groupées, elles ne font perdre
     * qu'une fois le dossier gardé en cache par le serveur.
     */
    private static function take(\stdClass $run): ?\stdClass {
        global $DB;
        $free = $DB->get_records(self::FINDING, array('runid' => $run->id, 'status' => self::PENDING, 'started' => 0),
            'position, pass');
        $next  = null;
        $order = array(self::ARBITRATION => 0, self::CHECK => 2, self::REVISION => 3, self::RECHECK => 4);
        foreach ($free as $finding) {
            if ($next === null || ($order[(int)$finding->pass] ?? 1) < ($order[(int)$next->pass] ?? 1)) {
                $next = $finding;
            }
        }
        if ($next) {
            $next->started = 1;
            self::save($next);
        }
        return $next;
    }

    /** @return \stdClass[] une étape par ligne d'enquête */
    private static function open_lanes(\stdClass $run): array {
        $payloads = array();
        for ($i = agent::setting('lanes', 2, 1, 10); $i > 0 && ($finding = self::take($run)); $i--) {
            $payloads[] = self::payload($run, $finding);
        }
        return $payloads;
    }

    private static function save(\stdClass $finding) {
        global $DB;
        $finding->timemodified = time();
        $DB->update_record(self::FINDING, $finding);
    }

    /** Prochaine demande à envoyer au modèle. */
    public static function next_request(\stdClass $payload): ?request {
        global $DB;
        list($run, $finding) = self::active($payload);
        if (!$run) {
            return null;
        }
        $cfg = self::config((int)$run->assignment);
        $check = $finding && self::is_check($finding);
        if ($finding && !$check) {
            // Avant de lire les règles du barème : une réponse changée entre les deux fera au pire refaire le critère.
            $DB->set_field(self::FINDING, 'rules', questions::rule_key((int)$run->assignment, (int)$finding->position),
                array('id' => $finding->id));
        }
        if ($check) {
            list($messages, $options) = checker::request($finding, self::workspace($run),
                (array)json_decode((string)$run->facts, true), $cfg);
        } else if ($finding) {
            $facts     = json_decode((string)$run->facts, true);
            $workspace = self::workspace($run);
            if ((int)$finding->pass === self::HARMONY) {
                $others = array(self::sheet_of($run, $finding)['before']);
            } else {
                $others = ((int)$finding->pass === self::REVISION) ? array(self::sheet_of($run, $finding)['checked'])
                    : self::opinions_on($finding);
            }
            list($messages, $options) = agent::request(
                agent::dossier($cfg, $facts, $workspace, $run->sha !== ''), $finding, $run->sha !== '', $others);
        } else {
            list($messages, $options) = agent::synthesis_request($cfg, self::findings($run), self::verified($run));
        }
        self::plugin_class();
        // Sans élève : son quota, partagé avec le tuteur, arrêterait la correction de toute la classe.
        $request = \assign_feedback_ai::targeted_request($messages, $options, $cfg, 0);
        if ($finding && !$request->is_direct()) {
            // Strata garde le dossier, ou le code à vérifier, en cache d'un critère à l'autre ; les autres serveurs ignorent ce champ.
            $request->options['extra_body']['strata_prefix'] = array('messages' => $check ? 2 : 1);
        }
        return $request;
    }

    /**
     * Applique une réponse du modèle.
     *
     * @return \stdClass|null étape suivante
     */
    public static function advance(\stdClass $payload, array $result, ?array $usage): ?\stdClass {
        // Longue attente : l'autre ligne d'enquête finit d'enregistrer, et la réponse serait perdue.
        $lock = self::lock('run_' . (int)($payload->runid ?? 0), 90);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        try {
            list($run, $finding) = self::active($payload);
            if (!$run) {
                return null;
            }
            if ($usage !== null) {
                $run->prompttokens     += $usage['prompt_tokens'];
                $run->completiontokens += $usage['completion_tokens'];
                $run->cachedtokens     += $usage['cached_tokens'] ?? 0;
            }
            if (!$finding) {
                return self::finish($run, $result);
            }
            if (self::is_check($finding)) {
                checker::apply($finding, $result);
            } else {
                agent::apply($finding, $result, $usage, self::workspace($run));
            }
            $finding->attempts = 0;
            self::save($finding);
            $run->step++;
            $run->error = null;
            self::touch($run);
            if ($finding->status === self::PENDING) {
                return self::payload($run, $finding);
            }
            self::confront($finding);
            self::check_facts($run, $finding);
            return self::proceed($run);
        } finally {
            $lock->release();
        }
    }

    /** Une fiche est terminée : la suivante, la synthèse, ou rien si une autre ligne continue. */
    private static function proceed(\stdClass $run): ?\stdClass {
        $next = self::take($run);
        if ($next) {
            return self::payload($run, $next);
        }
        if (self::unfinished($run)) {
            return null; // Une autre ligne d'enquête termine, et écrira la suite.
        }
        if ($next = self::refresh($run)) {
            return $next;
        }
        if ((int)$run->harmony === harmony::RELEASED && !array_filter(self::sheets($run), function($sheet) {
            return $sheet['previous'] && harmony::fresh($sheet['harmony']);
        })) {
            self::release($run); // Relecture sans changement : le commentaire reste juste.
            self::dispatch();
            return null;
        }
        if (!in_array(self::JUDGED, array_column(self::findings($run), 'status'), true)) {
            self::fail_run($run, get_string('nothingjudged', 'local_projectreview'));
            return null;
        }
        return self::payload($run);
    }

    /**
     * Refait les critères jugés avant qu'une règle du barème ne change : la
     * réponse de l'enseignant a pu arriver pendant la correction de cette copie.
     *
     * @return \stdClass|null étape suivante, null si rien n'est à refaire
     */
    private static function refresh(\stdClass $run): ?\stdClass {
        $positions = questions::outdated($run);
        if (!$positions || self::plugin($run)->decided_by_teacher((int)$run->feedbackid) || !self::reset_sheets($run, $positions)) {
            return null;
        }
        $run->harmony = harmony::WAITING;
        self::touch($run);
        $payloads = self::open_lanes($run);
        foreach (array_slice($payloads, 1) as $payload) {
            jobs::enqueue(self::COMPONENT, $payload);
        }
        return $payloads[0];
    }

    /** Demande un arbitrage si les avis rendus sur ce critère ne s'accordent pas. */
    private static function confront(\stdClass $finding) {
        global $DB;
        $opinions = self::opinions_on($finding);
        if ((int)$finding->pass >= self::ARBITRATION || count($opinions) < 2
                || in_array(self::PENDING, array_column($opinions, 'status'), true) || self::agree($opinions)) {
            return;
        }
        self::add($finding, self::ARBITRATION);
    }

    /** Ajoute une fiche à remplir sur le même critère. */
    private static function add(\stdClass $finding, int $pass, ?array $brief = null) {
        global $DB;
        $DB->insert_record(self::FINDING, (object)array('runid' => $finding->runid, 'position' => $finding->position,
            'pass' => $pass, 'criterionid' => $finding->criterionid, 'label' => $finding->label, 'levels' => $finding->levels,
            'brief' => ($brief === null) ? null : json_encode($brief,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)));
    }

    private static function is_check(\stdClass $finding): bool {
        return in_array((int)$finding->pass, array(self::CHECK, self::RECHECK), true);
    }

    /**
     * Suite d'une fiche terminée : vérifier les faits de la fiche retenue, refaire
     * l'enquête si l'un d'eux est faux, puis vérifier la nouvelle fiche. Contredite
     * elle aussi, elle laisse le critère à l'enseignant, sauf si aucun avis n'a
     * donné un autre niveau : le fait contesté est alors signalé (voir alerts).
     */
    private static function check_facts(\stdClass $run, \stdClass $finding) {
        $pass = (int)$finding->pass;
        $sheet = self::sheets($run)[(int)$finding->position];
        if ($pass === self::HARMONY || !checker::wanted($sheet)) {
            return;
        }
        $wrong = checker::results($finding, checker::WRONG);
        if ($pass === self::CHECK) {
            if ($wrong) {
                self::add($finding, self::REVISION, array('errors' => $wrong));
            }
        } else if ($pass === self::RECHECK) {
            $revision = $sheet['revision'];
            if ($wrong && ($sheet['arbitrated'] || $revision->level !== $sheet['checked']->level)) {
                $revision->status = self::UNSURE;
                $revision->reason = 'contradicted';
                $revision->level  = '';
                self::save($revision);
            }
        } else if ($sheet['final'] && $sheet['final']->status === self::JUDGED && ($brief = checker::brief($sheet['final']))) {
            self::add($finding, ($pass === self::REVISION) ? self::RECHECK : self::CHECK, $brief);
        }
    }

    /** @return array[] faits confirmés ou contredits de chaque fiche retenue : id de la fiche => verdict => textes */
    private static function verified(\stdClass $run): array {
        $out = array();
        foreach (self::sheets($run) as $sheet) {
            $check = $sheet['revision'] ? $sheet['recheck'] : $sheet['check'];
            if ($sheet['final'] && !$sheet['previous']) {
                foreach (array(checker::RIGHT, checker::WRONG) as $verdict) {
                    $out[$sheet['final']->id][$verdict] = array_column(checker::results($check, $verdict), 'texte');
                }
            }
        }
        return $out;
    }

    /** @return \stdClass[] avis indépendants sur le critère de cette fiche */
    private static function opinions_on(\stdClass $finding): array {
        global $DB;
        return array_values($DB->get_records_select(self::FINDING, 'runid = ? AND position = ? AND pass < ?',
            array($finding->runid, $finding->position, self::ARBITRATION), 'pass', self::LIGHT));
    }

    /** Même niveau, ou aucun avis n'a pu juger. */
    private static function agree(array $opinions): bool {
        return count(array_unique(array_map(function($opinion) {
            return ($opinion->status === self::JUDGED) ? $opinion->level : '';
        }, $opinions))) === 1;
    }

    /**
     * Fiches d'une copie, critère par critère.
     *
     * @param \stdClass $run
     * @param bool      $talk lire aussi les conversations de l'agent, pour les montrer
     * @return array[] {label, final: fiche retenue ou null, opinions: avis indépendants, arbitrated: bool,
     *                  before: fiche retenue avant l'harmonisation, harmony: relecture ou null,
     *                  previous: before si la relecture a changé le niveau, sinon null, check et recheck : vérifications
     *                  ou null, revision: enquête refaite ou null, checked: fiche qu'elle remplace, open: reste à faire}
     */
    public static function sheets(\stdClass $run, bool $talk = false): array {
        global $DB;
        $sheets = array();
        foreach ($DB->get_records(self::FINDING, array('runid' => $run->id), 'position, pass', $talk ? '*' : self::LIGHT) as $finding) {
            $sheet = &$sheets[(int)$finding->position];
            if ($sheet === null) {
                $sheet = array('label' => $finding->label, 'final' => null, 'opinions' => array(), 'arbitrated' => false,
                    'before' => null, 'harmony' => null, 'previous' => null, 'check' => null, 'revision' => null,
                    'recheck' => null, 'checked' => null, 'open' => false);
            }
            $sheet['open'] = $sheet['open'] || $finding->status === self::PENDING;
            $extra = array(self::HARMONY => 'harmony', self::CHECK => 'check', self::REVISION => 'revision', self::RECHECK => 'recheck');
            if (isset($extra[(int)$finding->pass])) {
                $sheet[$extra[(int)$finding->pass]] = $finding;
            } else if ((int)$finding->pass === self::ARBITRATION) {
                $sheet['arbitrated'] = true;
                $sheet['final']      = ($finding->status === self::PENDING) ? null : $finding;
            } else {
                $sheet['opinions'][] = $finding;
            }
            unset($sheet);
        }
        foreach ($sheets as &$sheet) {
            if (!$sheet['arbitrated'] && !in_array(self::PENDING, array_column($sheet['opinions'], 'status'), true)
                    && self::agree($sheet['opinions'])) {
                $sheet['final'] = agent::best($sheet['opinions']);
            }
            if ($sheet['revision']) {
                $sheet['checked'] = $sheet['final'];
                $sheet['final']   = ($sheet['revision']->status === self::PENDING) ? null : $sheet['revision'];
            }
            $sheet['before'] = $sheet['final'];
            if ($sheet['harmony'] && $sheet['harmony']->status === self::JUDGED && $sheet['final']
                    && $sheet['harmony']->level !== $sheet['final']->level) {
                $sheet['previous'] = $sheet['final'];
                $sheet['final']    = $sheet['harmony'];
            }
        }
        unset($sheet);
        return array_values($sheets);
    }

    /** Critère auquel appartient cette fiche, voir sheets(). */
    private static function sheet_of(\stdClass $run, \stdClass $finding): array {
        foreach (self::sheets($run) as $sheet) {
            foreach (array('harmony', 'revision') as $kind) {
                if ($sheet[$kind] && $sheet[$kind]->id === $finding->id) {
                    return $sheet;
                }
            }
        }
        throw new \coding_exception('fiche sans critère');
    }

    /** @return \stdClass[] fiches retenues, conversations comprises, dans l'ordre des critères */
    public static function findings(\stdClass $run): array {
        return array_values(array_filter(array_column(self::sheets($run, true), 'final')));
    }

    /**
     * Dernière étape d'une copie : la synthèse est écrite.
     *
     * @return \stdClass|null étape suivante, si une règle a changé entre-temps
     */
    private static function finish(\stdClass $run, array $result): ?\stdClass {
        if ($next = self::refresh($run)) {
            return $next;
        }
        if (self::deliver($run, $result)) {
            // Règle changée pendant l'enregistrement : questions::close() n'a pas vu cette copie terminée.
            if ($positions = questions::outdated($run)) {
                self::redo($run, $positions);
            }
            questions::check((int)$run->assignment);
            self::dispatch();
            harmony::check((int)$run->assignment);
        }
        return null;
    }

    /** Rouvre une copie dont la comparaison a relevé un écart. L'appelant distribue ensuite. */
    public static function reopen(\stdClass $run) {
        global $DB;
        $DB->set_field('assignfeedback_ai_grade', 'status', 'pending', array('id' => $run->feedbackid));
        $run->harmony  = harmony::RELEASED;
        $run->status   = self::QUEUED;
        $run->attempts = 0;
        self::touch($run);
    }

    /**
     * Corrige à nouveau quelques critères d'une copie terminée, le barème ayant été
     * précisé. Les autres gardent leur fiche. L'appelant distribue ensuite. Sans
     * effet si l'enseignant a noté la copie, ou si son archive a été purgée.
     *
     * @param \stdClass $run
     * @param int[]     $positions
     */
    public static function redo(\stdClass $run, array $positions) {
        global $DB;
        if (!$positions || self::plugin($run)->decided_by_teacher((int)$run->feedbackid) || !self::archive_file($run)
                || !self::reset_sheets($run, $positions)) {
            return;
        }
        $DB->set_field('assignfeedback_ai_grade', 'status', 'pending', array('id' => $run->feedbackid));
        $run->harmony  = harmony::WAITING;
        $run->status   = self::QUEUED;
        $run->attempts = 0;
        self::touch($run);
    }

    /**
     * Remplace les fiches de ces critères par de nouvelles enquêtes à mener.
     *
     * @param \stdClass $run
     * @param int[]     $positions
     * @return bool faux si aucun de ces critères n'existe
     */
    private static function reset_sheets(\stdClass $run, array $positions): bool {
        global $DB;
        $opinions = agent::setting('opinions', 2, 1, 2);
        $found    = false;
        foreach ($positions as $position) {
            $key  = array('runid' => $run->id, 'position' => $position);
            $rows = $DB->get_records(self::FINDING, $key, 'pass', self::LIGHT, 0, 1);
            if (!$rows) {
                continue;
            }
            $found = true;
            $DB->delete_records(self::FINDING, $key);
            for ($pass = 1; $pass <= $opinions; $pass++) {
                self::add(reset($rows), $pass);
            }
        }
        return $found;
    }

    /** Oublie la relecture d'harmonisation en cours. Celles d'avant, terminées, ont déjà fait la note. */
    public static function drop_harmony(int $runid) {
        global $DB;
        foreach ($DB->get_records(self::FINDING, array('runid' => $runid, 'pass' => self::HARMONY), '', 'id, brief') as $finding) {
            if (harmony::fresh($finding)) {
                $DB->delete_records(self::FINDING, array('id' => $finding->id));
            }
        }
    }

    /** Libère la note d'une copie déjà corrigée, avec le commentaire déjà écrit. */
    public static function release(\stdClass $run) {
        global $DB;
        $run->harmony = harmony::RELEASED;
        $fb = $DB->get_record('assignfeedback_ai_grade', array('id' => $run->feedbackid));
        if ($fb) {
            // Redevenue « en attente » : une grille modifiée depuis la met en échec, comme à la correction.
            $DB->set_field('assignfeedback_ai_grade', 'status', 'pending', array('id' => $fb->id));
            self::deliver($run, (array)json_decode((string)$fb->aifeedback, true));
        } else {
            self::touch($run, null, false);
        }
    }

    /** Plugin de feedback du devoir de cette copie. */
    public static function plugin(\stdClass $run): \assign_feedback_ai {
        self::plugin_class();
        return new \assign_feedback_ai(self::assign($run), 'ai');
    }

    /**
     * Envoie grille, commentaire et note vers le devoir.
     *
     * @return bool faux si la grille a changé, la copie est alors en échec, ou si la correction a été remplacée
     */
    private static function deliver(\stdClass $run, array $result): bool {
        global $DB;
        if (!self::exists($run)) {
            return false;
        }
        if (!harmony::enabled(self::config((int)$run->assignment)) && !questions::holds((int)$run->assignment)) {
            $run->harmony = harmony::RELEASED;
        }
        $findings = self::findings($run);
        $unsure   = 0;
        $grid     = array();
        $skills   = array();
        $scores   = array();
        foreach ($findings as $finding) {
            $judged  = $finding->status === self::JUDGED;
            $unsure += $judged ? 0 : 1;
            if ($finding->criterionid) {
                // Sans niveau, seul l'enseignant lit la remarque : il y trouve ce que l'agent a constaté.
                $grid['critere_' . $finding->criterionid] = array('niveau' => $finding->level,
                    'remarque' => $judged ? (string)$finding->remark : (string)$finding->observation);
            } else if ($judged) {
                $skills[] = array('competence' => $finding->label, 'niveau' => $finding->level, 'commentaire' => $finding->remark);
                foreach (json_decode($finding->levels, true) as $level) {
                    if ($level['label'] === $finding->level) {
                        $scores[] = $level['score'];
                    }
                }
            }
        }
        $arbitrated = count(array_filter(array_column(self::sheets($run), 'arbitrated')));
        // Doute sur le dépôt lu : un point de plus à vérifier par l'enseignant, ce qui retient la note.
        $source     = alerts::holds($run);
        $feedback   = array('agent' => array('averifier' => $unsure + ($source ? 1 : 0), 'total' => count($findings),
            'departages' => $arbitrated, 'attente' => (int)$run->harmony !== harmony::RELEASED));
        if ($source) {
            $feedback['agent']['source'] = true;
        }
        foreach (array('points_forts', 'points_a_ameliorer') as $list) {
            $feedback[$list] = array_values(array_filter((array)($result[$list] ?? array()), 'is_string'));
        }
        $feedback['feedback'] = isset($result['feedback']) && is_string($result['feedback']) ? $result['feedback'] : '';
        // Un seul avis qui signale suffit à retenir la note, même s'il n'a pas été suivi.
        $feedback['signalement'] = agent::report($result['signalement'] ?? '')
            ?: agent::flag($DB->get_records(self::FINDING, array('runid' => $run->id), 'position, pass', 'id, observation'));
        if ($grid) {
            $feedback['grille'] = $grid;
        } else {
            $feedback['score']  = (int)round(array_sum($scores) / count($scores));
            $feedback['niveau'] = \local_aifeedback\scoring::niveau_for_score($feedback['score']);
            $feedback['competences_evaluees'] = $skills;
        }

        $assign = self::assign($run);
        if ($grid && !\assignfeedback_ai\rubric::controller($assign)) {
            // Grille désactivée depuis : des niveaux sans grille ne donnent aucune note, surtout pas 0.
            self::fail_run($run, get_string('gridchanged', 'local_projectreview'));
            return false;
        }
        try {
            (new \assign_feedback_ai($assign, 'ai'))->complete_feedback_row((int)$run->feedbackid, $feedback);
        } catch (\moodle_exception $e) {
            if ($e->errorcode !== 'gridmismatch') {
                throw $e;
            }
            // Grille modifiée pendant l'enquête : les fiches ne lui correspondent plus.
            self::fail_run($run, get_string('gridchanged', 'local_projectreview'));
            return false;
        }
        // Les constats des autres copies ont servi à la relecture ; seul le motif reste au dossier.
        foreach ($DB->get_records(self::FINDING, array('runid' => $run->id, 'pass' => self::HARMONY), '', 'id, brief') as $finding) {
            $finding->brief = json_encode(array('raison' => harmony::reason($finding)), JSON_UNESCAPED_UNICODE);
            $DB->update_record(self::FINDING, $finding);
        }
        $run->step++;
        if ($run->status !== self::DONE) {
            $run->timefinished = time();
        }
        $run->status       = self::DONE;
        $run->flag         = $feedback['signalement'];
        alerts::update($run, $result['a_voir'] ?? null, self::sheets($run));
        $run->attempts     = 0;
        $run->error        = null;
        self::touch($run, null, false);
        return true;
    }

    /**
     * Échec d'une étape.
     *
     * @return int|null secondes avant un nouvel essai, null pour abandonner
     */
    public static function step_failed(\stdClass $payload, string $error, bool $permanent): ?int {
        global $DB;
        $lock = self::lock('run_' . (int)($payload->runid ?? 0));
        if (!$lock) {
            return 60;
        }
        try {
            list($run, $finding) = self::active($payload);
            if (!$run) {
                return null;
            }
            $attempts = (int)($finding ? $finding->attempts : $run->attempts) + 1;
            if ($permanent || $attempts >= self::MAX_ATTEMPTS) {
                if ((int)$run->harmony === harmony::RELEASED) {
                    // La relecture n'a pas abouti : la première correction, complète, reste valable.
                    self::drop_harmony((int)$run->id);
                    self::release($run);
                    self::dispatch();
                    return null;
                }
                if ($finding && (int)$finding->pass >= self::CHECK) {
                    // La correction est complète sans elle : une vérification manquée ne la fait pas échouer.
                    $finding->status = self::UNSURE;
                    $finding->reason = 'unfinished';
                    self::save($finding);
                    if ($next = self::proceed($run)) {
                        jobs::enqueue(self::COMPONENT, $next);
                    }
                    return null;
                }
                self::fail_run($run, $error);
                return null;
            }
            if ($finding) {
                $finding->attempts = $attempts;
                self::save($finding);
                self::touch($run, array('error' => $error));
            } else {
                self::touch($run, array('attempts' => $attempts, 'error' => $error));
            }
            return 60 * $attempts * $attempts;
        } finally {
            $lock->release();
        }
    }

    /**
     * Corrections sans nouvelles : étapes à remettre en file. Relance aussi les
     * collectes et les copies en attente.
     *
     * @return \stdClass[] payloads
     */
    public static function pending(int $before): array {
        global $DB;
        // Une remise que l'élève peut encore modifier attend volontairement.
        foreach ($DB->get_fieldset_sql('SELECT r.id FROM {' . self::RUN . '} r
                LEFT JOIN {assignfeedback_ai_grade} fb ON fb.id = r.feedbackid
                WHERE r.status = ? AND r.timemodified < ? AND (fb.id IS NULL OR fb.notbefore <= ?)',
                array(self::COLLECTING, $before, $before)) as $runid) {
            task\collect::queue((int)$runid); // Sans effet si la tâche est encore prévue.
        }
        $payloads = array();
        foreach ($DB->get_records(self::RUN, array('status' => self::RUNNING)) as $run) {
            if (self::awaited($run)) {
                $payloads = array_merge($payloads, self::lost_steps($run, $before));
            } else if ($run->timemodified >= $before) {
                continue; // Le résultat est peut-être en cours d'enregistrement.
            } else if ($DB->record_exists('assignfeedback_ai_grade', array('id' => $run->feedbackid, 'status' => 'generated'))) {
                // Arrêt du serveur juste après l'enregistrement du résultat : le dossier est complet.
                $run->status       = self::DONE;
                $run->timefinished = time();
                self::touch($run, null, false);
            } else {
                // La ligne du devoir a disparu ou n'attend plus rien : la place est rendue.
                self::delete_runs(array($run));
            }
        }
        self::dispatch();
        return $payloads;
    }

    /**
     * Étapes d'une correction en cours dont on est sans nouvelles. Une ligne
     * d'enquête peut s'être perdue pendant que l'autre avance.
     *
     * @return \stdClass[] payloads
     */
    private static function lost_steps(\stdClass $run, int $before): array {
        global $DB;
        $pending = $DB->get_records(self::FINDING, array('runid' => $run->id, 'status' => self::PENDING), 'position, pass');
        if (!$pending) {
            return ($run->timemodified < $before) ? array(self::payload($run)) : array();
        }
        $payloads = array();
        $started  = 0;
        foreach ($pending as $finding) {
            $started += (int)$finding->started;
            if ($finding->started && $finding->timemodified < $before) {
                $payloads[] = self::payload($run, $finding);
            }
        }
        // Arrêt du serveur avant l'ouverture des lignes.
        return ($started || $run->timemodified >= $before) ? $payloads : self::open_lanes($run);
    }

    private static function fail_run(\stdClass $run, string $error) {
        global $DB;
        if (!self::exists($run)) {
            return; // La ligne du devoir attend déjà la correction suivante.
        }
        $run->status       = self::FAILED;
        $run->error        = $error;
        $run->timefinished = time();
        self::touch($run, null, false);
        $DB->execute("UPDATE {assignfeedback_ai_grade}
                         SET status = 'failed', error_message = ?, timemodified = ?
                       WHERE id = ? AND status = 'pending'", array($error, time(), $run->feedbackid));
        self::dispatch();
    }

    /**
     * Allège les corrections terminées avant cette date : ni conversations, ni
     * copie figée. Les fiches et leurs preuves restent. Une copie dont la note
     * attend encore la classe n'est pas touchée : elle peut être relue.
     *
     * @return int nombre de corrections allégées
     */
    public static function purge(int $before): int {
        global $DB;
        $count = 0;
        foreach ($DB->get_records_select(self::RUN, 'timefinished > 0 AND timefinished < ? AND (status = ? OR (status = ? AND harmony = ?))',
                array($before, self::FAILED, self::DONE, harmony::RELEASED), 'id') as $run) {
            $archive = self::archive_file($run);
            $talks   = $DB->record_exists_select(self::FINDING, 'runid = ? AND messages IS NOT NULL', array($run->id));
            if ($archive) {
                $archive->delete();
            }
            if ($talks) {
                $DB->set_field(self::FINDING, 'messages', null, array('runid' => $run->id));
            }
            $count += ($archive || $talks) ? 1 : 0;
        }
        return $count;
    }

    // =====================================================================
    //  ACCÈS
    // =====================================================================

    /**
     * Enregistre la correction, et date la ligne du devoir pour qu'elle ne
     * passe pas pour bloquée.
     *
     * @param \stdClass  $run
     * @param array|null $only   seuls champs à enregistrer, null pour tous
     * @param bool       $alive  dater aussi la ligne du devoir
     */
    private static function touch(\stdClass $run, ?array $only = null, bool $alive = true) {
        global $DB;
        $run->timemodified = time();
        $DB->update_record(self::RUN, ($only === null) ? $run
            : (object)($only + array('id' => $run->id, 'timemodified' => $run->timemodified)));
        if ($alive) {
            $DB->set_field('assignfeedback_ai_grade', 'timemodified', $run->timemodified,
                array('id' => $run->feedbackid, 'status' => 'pending'));
        }
    }

    public static function config(int $assignid): \stdClass {
        global $DB;
        return $DB->get_record('assignfeedback_ai', array('assignment' => $assignid), '*', MUST_EXIST);
    }

    private static function workspace(\stdClass $run): workspace {
        return new workspace(self::archive($run), (array)json_decode((string)$run->facts, true),
            (array)json_decode((string)$run->people, true));
    }

    public static function archive_file(\stdClass $run): ?\stored_file {
        $context = self::context($run);
        $file = $context ? get_file_storage()->get_file($context->id, self::COMPONENT, 'archive', $run->id, '/', 'archive.zip') : false;
        return $file ?: null;
    }

    public static function archive(\stdClass $run): archive {
        global $CFG;
        $file = self::archive_file($run);
        if (!$file) {
            throw new \moodle_exception('cannotfreeze', 'local_projectreview');
        }
        $tmp = tempnam($CFG->tempdir, 'project');
        $file->copy_content_to($tmp);
        return new archive($tmp, true);
    }

    private static function context(\stdClass $run): ?\context_module {
        $cm = get_coursemodule_from_instance('assign', $run->assignment);
        return $cm ? (\context_module::instance($cm->id, IGNORE_MISSING) ?: null) : null;
    }

    public static function assign(\stdClass $run): \assign {
        self::plugin_class();
        list($course, $cm) = get_course_and_cm_from_instance($run->assignment, 'assign');
        return new \assign(\context_module::instance($cm->id), $cm, $course);
    }

    /** Les classes du devoir ne sont pas chargées automatiquement. */
    public static function plugin_class() {
        \assignfeedback_ai\job_handler::load_plugin_class();
    }

    /** @param int $wait secondes d'attente au plus */
    public static function lock(string $name, int $wait = 10) {
        return \core\lock\lock_config::get_lock_factory(self::COMPONENT)->get_lock($name, $wait, 600);
    }
}

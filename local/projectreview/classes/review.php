<?php
namespace local_projectreview;

defined('MOODLE_INTERNAL') || die();

use local_aifeedback\jobs;
use local_aifeedback\request;

/**
 * Déroulement d'une correction : collecte, une enquête par critère, synthèse.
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

    /** Échecs d'une même étape avant d'abandonner. */
    const MAX_ATTEMPTS = 3;
    /** Critères au plus, pour un devoir sans grille. */
    const MAX_ITEMS = 8;

    // =====================================================================
    //  POINTS D'ENTRÉE (assignfeedback_ai)
    // =====================================================================

    /**
     * Commence la correction d'une copie, à la place de celle en cours.
     *
     * @param int  $feedbackid ligne {assignfeedback_ai_grade}
     * @param bool $recollect  relire le dépôt même si la remise n'a pas changé
     */
    public static function start(int $feedbackid, bool $recollect = false) {
        global $DB;

        $fb  = $DB->get_record('assignfeedback_ai_grade', array('id' => $feedbackid), '*', MUST_EXIST);
        $old = $DB->get_record(self::RUN, array('feedbackid' => $feedbackid));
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
        }
        $run->id = $DB->insert_record(self::RUN, $run);
        if ($archive) {
            get_file_storage()->create_file_from_storedfile(array('itemid' => $run->id), $archive);
        }
        if ($old) {
            self::delete_content($old);
        }
        task\collect::queue((int)$run->id);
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
    }

    /** @param \stdClass[] $runs lignes de RUN */
    public static function delete_runs(array $runs) {
        global $DB;
        foreach ($runs as $run) {
            $DB->delete_records(self::RUN, array('id' => $run->id));
            self::delete_content($run);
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
        $progress = in_array($run->status, array(self::DONE, self::FAILED), true) ? '' : ' — ' . s(self::progress($run));
        return \html_writer::div($link . $progress, 'mb-3');
    }

    /** Avancement en clair. */
    public static function progress(\stdClass $run): string {
        global $DB;
        if ($run->status === self::RUNNING) {
            $total = $DB->count_records(self::FINDING, array('runid' => $run->id));
            $left  = $DB->count_records(self::FINDING, array('runid' => $run->id, 'status' => self::PENDING));
            return $left ? get_string('progress_running', 'local_projectreview',
                (object)array('current' => $total - $left + 1, 'total' => $total)) : get_string('progress_synthesis', 'local_projectreview');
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
        if (!$run || !$DB->record_exists('assignfeedback_ai_grade', array('id' => $run->feedbackid))) {
            return 0; // Remplacée, ou copie supprimée.
        }
        $tmp = null;
        try {
            $assign    = self::assign($run);
            $collector = new collector($assign, (int)$run->userid);
            $stamp     = $collector->stamp();
            if ($run->stamp !== $stamp || !self::archive_file($run)) {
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
                $generators = $built['pdfchecks']['generators'] ?? array();
                $DB->set_field('assignfeedback_ai_grade', 'pdfgenerators', $generators ? implode(', ', $generators) : null,
                    array('id' => $run->feedbackid));
            }
            $facts      = facts::compute(self::archive($run), $collector->dates());
            $run->facts = json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $items      = self::items($assign);
        } catch (github_exception $e) {
            $run->attempts++;
            if ($e->kind === 'ratelimit' || ($e->kind === 'unavailable' && $run->attempts < self::MAX_ATTEMPTS)) {
                // Limite de requêtes de GitHub : elle se libère au bout d'une heure au plus.
                $delay = ($e->kind === 'ratelimit') ? max(60, min(HOURSECS + 300, $e->retryat - time() + 30))
                    : 300 * $run->attempts;
                if ($run->attempts <= 24) {
                    self::touch($run, array('attempts' => $run->attempts, 'error' => $e->getMessage()));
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

        $DB->delete_records(self::FINDING, array('runid' => $run->id));
        foreach ($items as $position => $item) {
            $DB->insert_record(self::FINDING, (object)array(
                'runid'       => $run->id,
                'position'    => $position,
                'criterionid' => $item['id'],
                'label'       => $item['label'],
                'levels'      => json_encode($item['levels'], JSON_UNESCAPED_UNICODE),
            ));
        }
        $run->status   = self::QUEUED;
        $run->attempts = 0;
        $run->error    = null;
        self::touch($run);
        self::dispatch();
        return 0;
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
        foreach (preg_split('/\R/u', (string)$cfg->competencies) as $line) {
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
        try {
            $free = agent::setting('maxparallel', 1, 1, 20) - $DB->count_records(self::RUN, array('status' => self::RUNNING));
            foreach ($DB->get_records(self::RUN, array('status' => self::QUEUED), 'timecreated, id') as $run) {
                if ($free-- > 0) {
                    $run->status      = self::RUNNING;
                    $run->timestarted = time();
                    self::touch($run);
                    jobs::enqueue(self::COMPONENT, self::payload($run));
                } else {
                    // Elle attend son tour : la page des corrections en échec ne doit pas la croire bloquée.
                    self::touch($run, array());
                }
            }
        } finally {
            $lock->release();
        }
    }

    public static function payload(\stdClass $run): \stdClass {
        return (object)array('runid' => (int)$run->id, 'step' => (int)$run->step);
    }

    /** Correction en cours correspondant à ce payload, ou null s'il est périmé. */
    private static function active(\stdClass $payload): ?\stdClass {
        global $DB;
        $run = $DB->get_record(self::RUN, array('id' => (int)($payload->runid ?? 0), 'status' => self::RUNNING,
            'step' => (int)($payload->step ?? -1)));
        return ($run && $DB->record_exists('assignfeedback_ai_grade', array('id' => $run->feedbackid, 'status' => 'pending')))
            ? $run : null;
    }

    /** Prochaine demande à envoyer au modèle. */
    public static function next_request(\stdClass $payload): ?request {
        $run = self::active($payload);
        if (!$run) {
            return null;
        }
        $cfg     = self::config((int)$run->assignment);
        $finding = self::current($run);
        if ($finding) {
            $facts     = json_decode((string)$run->facts, true);
            $workspace = self::workspace($run);
            list($messages, $options) = agent::request(
                agent::dossier($cfg, $facts, $workspace, $run->sha !== ''), $finding, $run->sha !== '');
        } else {
            list($messages, $options) = agent::synthesis_request($cfg, self::findings($run));
        }
        self::plugin_class();
        $request = \assign_feedback_ai::targeted_request($messages, $options, $cfg, (int)$run->userid);
        if ($finding && !$request->is_direct()) {
            // Strata garde le dossier en cache d'un critère à l'autre ; les autres serveurs ignorent ce champ.
            $request->options['extra_body']['strata_prefix'] = array('messages' => 1);
        }
        return $request;
    }

    /**
     * Applique une réponse du modèle.
     *
     * @return \stdClass|null étape suivante
     */
    public static function advance(\stdClass $payload, array $result, ?array $usage): ?\stdClass {
        global $DB;

        $lock = self::lock('run_' . (int)($payload->runid ?? 0));
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        try {
            $run = self::active($payload);
            if (!$run) {
                return null;
            }
            if ($usage !== null) {
                $run->prompttokens     += $usage['prompt_tokens'];
                $run->completiontokens += $usage['completion_tokens'];
                $run->cachedtokens     += $usage['cached_tokens'] ?? 0;
            }
            $finding = self::current($run);
            if (!$finding) {
                self::finish($run, $result);
                return null;
            }
            agent::apply($finding, $result, $usage, self::workspace($run));
            $DB->update_record(self::FINDING, $finding);
            $run->step++;
            $run->attempts = 0;
            $run->error    = null;
            self::touch($run);
            if (!self::current($run) && !$DB->record_exists(self::FINDING, array('runid' => $run->id, 'status' => self::JUDGED))) {
                self::fail_run($run, get_string('nothingjudged', 'local_projectreview'));
                return null;
            }
            return self::payload($run);
        } finally {
            $lock->release();
        }
    }

    /** Applique la synthèse : la correction devient visible de l'enseignant. */
    private static function finish(\stdClass $run, array $result) {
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
        $feedback = array('agent' => array('averifier' => $unsure, 'total' => count($findings)));
        foreach (array('points_forts', 'points_a_ameliorer') as $list) {
            $feedback[$list] = array_values(array_filter((array)($result[$list] ?? array()), 'is_string'));
        }
        foreach (array('feedback', 'signalement') as $text) {
            $feedback[$text] = isset($result[$text]) && is_string($result[$text]) ? $result[$text] : '';
        }
        if ($grid) {
            $feedback['grille'] = $grid;
        } else {
            $feedback['score']  = (int)round(array_sum($scores) / count($scores));
            $feedback['niveau'] = \local_aifeedback\scoring::niveau_for_score($feedback['score']);
            $feedback['competences_evaluees'] = $skills;
        }

        self::plugin_class();
        $plugin = new \assign_feedback_ai(self::assign($run), 'ai');
        try {
            $plugin->complete_feedback_row((int)$run->feedbackid, $feedback);
        } catch (\moodle_exception $e) {
            if ($e->errorcode !== 'gridmismatch') {
                throw $e;
            }
            // Grille modifiée pendant l'enquête : les fiches ne lui correspondent plus.
            self::fail_run($run, get_string('gridchanged', 'local_projectreview'));
            return;
        }
        $run->step++;
        $run->status       = self::DONE;
        $run->flag         = $feedback['signalement'];
        $run->attempts     = 0;
        $run->error        = null;
        $run->timefinished = time();
        self::touch($run, null, false);
        self::dispatch();
    }

    /**
     * Échec d'une étape.
     *
     * @return int|null secondes avant un nouvel essai, null pour abandonner
     */
    public static function step_failed(\stdClass $payload, string $error, bool $permanent): ?int {
        $lock = self::lock('run_' . (int)($payload->runid ?? 0));
        if (!$lock) {
            return 60;
        }
        try {
            $run = self::active($payload);
            if (!$run) {
                return null;
            }
            $run->attempts++;
            if ($permanent || $run->attempts >= self::MAX_ATTEMPTS) {
                self::fail_run($run, $error);
                return null;
            }
            self::touch($run, array('attempts' => $run->attempts, 'error' => $error));
            return 60 * $run->attempts * $run->attempts;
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
        foreach ($DB->get_records_select(self::RUN, 'status = ? AND timemodified < ?', array(self::COLLECTING, $before)) as $run) {
            task\collect::queue((int)$run->id); // Sans effet si la tâche est encore prévue.
        }
        $payloads = array();
        foreach ($DB->get_records_select(self::RUN, 'status = ? AND timemodified < ?', array(self::RUNNING, $before)) as $run) {
            if (self::active(self::payload($run))) {
                $payloads[] = self::payload($run);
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

    private static function fail_run(\stdClass $run, string $error) {
        global $DB;
        $run->status       = self::FAILED;
        $run->error        = $error;
        $run->timefinished = time();
        self::touch($run, null, false);
        $DB->execute("UPDATE {assignfeedback_ai_grade}
                         SET status = 'failed', error_message = ?, timemodified = ?
                       WHERE id = ? AND status = 'pending'", array($error, time(), $run->feedbackid));
        self::dispatch();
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

    /** @return \stdClass[] fiches dans l'ordre des critères */
    public static function findings(\stdClass $run): array {
        global $DB;
        return array_values($DB->get_records(self::FINDING, array('runid' => $run->id), 'position'));
    }

    /** Fiche en cours, ou null quand toutes sont rendues. */
    private static function current(\stdClass $run): ?\stdClass {
        global $DB;
        $rows = $DB->get_records(self::FINDING, array('runid' => $run->id, 'status' => self::PENDING), 'position', '*', 0, 1);
        return $rows ? reset($rows) : null;
    }

    private static function config(int $assignid): \stdClass {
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
    private static function plugin_class() {
        \assignfeedback_ai\job_handler::load_plugin_class();
    }

    private static function lock(string $name) {
        return \core\lock\lock_config::get_lock_factory(self::COMPONENT)->get_lock($name, 10, 600);
    }
}

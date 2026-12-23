<?php
namespace assignfeedback_ai;

defined('MOODLE_INTERNAL') || die();

/**
 * Handler de la file partagée (\local_aifeedback\jobs) pour les feedbacks de
 * devoirs. Le routage se fait par nom de composant :
 * 'assignfeedback_ai' → \assignfeedback_ai\job_handler.
 *
 * La génération est confiée au load balancer (job asynchrone) ; le résultat
 * revient par callback et est appliqué par complete(). Un devoir configuré
 * sur une API externe est corrigé directement par celle-ci.
 */
class job_handler implements \local_aifeedback\async_handler, \local_aifeedback\stuck_source {

    /** Nombre max de tentatives avant de basculer une ligne en status=failed. */
    const MAX_ATTEMPTS = 3;

    /** Délai avant un nouvel essai après un échec (secondes). */
    const RETRY_DELAY = 120;

    /**
     * Met en file la correction de la ligne $rowid de mdl_assignfeedback_ai_grade.
     *
     * @param int  $rowid
     * @param bool $restart remplacer une correction en cours (copie modifiée, relance)
     * @param int  $delay   secondes d'attente avant de commencer
     */
    public static function enqueue($rowid, $restart = false, $delay = 0) {
        global $DB;
        self::load_plugin_class();
        $fb = $DB->get_record(\assign_feedback_ai::TABLE_GRADE, array('id' => (int)$rowid), 'id, revision');
        if (!$fb) {
            return;
        }
        if ($restart) {
            self::cancel_previous($fb);
            \local_aifeedback\jobs::restart('assignfeedback_ai', self::payload($fb), (int)$delay);
        } else {
            \local_aifeedback\jobs::enqueue('assignfeedback_ai', self::payload($fb), (int)$delay);
        }
    }

    /**
     * Demande de correction d'une ligne, pour la version actuelle de la copie.
     * Sans numéro : version 0, celle d'une copie jamais remise ni relancée
     * depuis que ce numéro existe.
     *
     * @param \stdClass $fb ligne {assignfeedback_ai_grade}
     */
    private static function payload(\stdClass $fb): \stdClass {
        return (object)(array('rowid' => (int)$fb->id)
            + ((int)$fb->revision > 0 ? array('revision' => (int)$fb->revision) : array()));
    }

    /** La demande porte-t-elle sur la version actuelle de la copie ? */
    private static function is_current(\stdClass $fb, \stdClass $payload): bool {
        return (int)($payload->revision ?? 0) === (int)$fb->revision;
    }

    /**
     * La demande pour la version précédente a un autre numéro, donc jobs::restart()
     * ne la connaît pas : si elle attend encore au load balancer, elle est
     * annulée ici. Déjà commencée, son résultat sera ignoré (is_current).
     */
    private static function cancel_previous(\stdClass $fb) {
        if ((int)$fb->revision < 1) {
            return;
        }
        $old = \local_aifeedback\jobs::active_job('assignfeedback_ai',
            self::payload((object)array('id' => $fb->id, 'revision' => (int)$fb->revision - 1)));
        if ($old !== null && $old->status === 'submitted' && (string)$old->lbjobid !== '') {
            \local_aifeedback\lb\client::cancel_if_queued((string)$old->lbjobid);
        }
    }

    public function build_request(\stdClass $payload): ?\local_aifeedback\request {
        $plugin = $this->plugin_for($payload);
        return ($plugin === null) ? null : $plugin->build_feedback_request((int)$payload->rowid);
    }

    public function complete(\stdClass $payload, array $result, ?array $usage): ?\stdClass {
        $plugin = $this->plugin_for($payload);
        if ($plugin !== null) {
            $plugin->complete_feedback_row((int)$payload->rowid, $result);
        }
        return null;
    }

    public function fail(\stdClass $payload, string $error, bool $permanent): ?int {
        global $DB;
        self::load_plugin_class();

        $rowid = isset($payload->rowid) ? (int)$payload->rowid : 0;
        if (self::agent_owns($rowid)
                || (class_exists('\\local_notebook\\grading') && \local_notebook\grading::owns_feedback($rowid))) {
            return null;
        }
        $fb    = $DB->get_record(\assign_feedback_ai::TABLE_GRADE, array('id' => $rowid));
        if (!$fb || $fb->status !== \assign_feedback_ai::STATUS_PENDING || !self::is_current($fb, $payload)) {
            return null;
        }
        $attempts = (int)$fb->attempts + 1;
        $failed   = $permanent || $attempts >= self::MAX_ATTEMPTS;
        $DB->execute('UPDATE {assignfeedback_ai_grade}
                         SET attempts = ?, error_message = ?, timemodified = ?, status = ?
                       WHERE id = ? AND revision = ?',
            array($attempts, (string)$error, time(),
                $failed ? \assign_feedback_ai::STATUS_FAILED : \assign_feedback_ai::STATUS_PENDING,
                $rowid, (int)$fb->revision));
        if ($failed) {
            \assign_feedback_ai::fail_members($rowid, $error);
            return null;
        }
        return self::RETRY_DELAY;
    }

    public function pending_payloads(int $before): array {
        global $DB;
        self::load_plugin_class();

        self::settle_members($before);
        $rows = $DB->get_recordset_select(\assign_feedback_ai::TABLE_GRADE,
            'status = ? AND timemodified < ? AND notbefore < ? AND leadrow = 0',
            array(\assign_feedback_ai::STATUS_PENDING, $before, $before),
            'timemodified', 'id, revision');
        $out = array();
        foreach ($rows as $fb) {
            if (self::agent_owns((int)$fb->id)
                    || (class_exists('\\local_notebook\\grading') && \local_notebook\grading::owns_feedback((int)$fb->id))) {
                continue;
            }
            $out[] = self::payload($fb);
            if (count($out) >= 50) {
                break;
            }
        }
        $rows->close();
        return $out;
    }

    /**
     * Remises de groupe : copies qui attendent une correction déjà terminée.
     * L'échec de l'agent n'est connu que de la ligne qui porte la correction ;
     * les autres cas viennent d'un arrêt du serveur ou d'une copie supprimée.
     */
    private static function settle_members(int $before) {
        global $DB;
        $rows = $DB->get_records_sql('SELECT m.*, l.status AS leadstatus, l.error_message AS leaderror
                FROM {assignfeedback_ai_grade} m LEFT JOIN {assignfeedback_ai_grade} l ON l.id = m.leadrow
               WHERE m.leadrow > 0 AND m.status = ? AND (l.id IS NULL OR l.status = ? OR (l.status = ? AND l.timemodified < ?))',
            array(\assign_feedback_ai::STATUS_PENDING, \assign_feedback_ai::STATUS_FAILED,
                \assign_feedback_ai::STATUS_GENERATED, $before));
        foreach ($rows as $row) {
            if ($row->leadstatus === \assign_feedback_ai::STATUS_FAILED) {
                \assign_feedback_ai::fail_members((int)$row->leadrow, (string)$row->leaderror);
            } else if ($DB->get_field(\assign_feedback_ai::TABLE_GRADE, 'status', array('id' => $row->id))
                    === \assign_feedback_ai::STATUS_PENDING && (int)$row->timemodified < $before) {
                try {
                    \assign_feedback_ai::requeue_row($row);
                } catch (\Throwable $e) {
                    debugging('assignfeedback_ai: ' . $e->getMessage(), DEBUG_DEVELOPER);
                }
            }
        }
    }

    // === Page « Corrections IA en échec » (stuck_source) ===================

    public function stuck_rows(int $before, int $courseid = 0): array {
        global $DB;
        self::load_plugin_class();

        // Seulement la dernière remise de l'élève, dans un devoir où la
        // correction IA est toujours active. Remise de groupe : une ligne pour
        // le groupe, celle qui porte la correction. L'inspection d'une VM de
        // cours a ses propres délais, et une remise encore modifiable attend
        // volontairement : ce ne sont pas des attentes anormales.
        $rows = $DB->get_records_sql("
            SELECT fb.id, fb.userid, fb.status, fb.error_message, fb.timemodified,
                   cm.id AS cmid, cm.course AS courseid, ag.grade, ag.grader,
                   a.id AS assignid, a.blindmarking, a.revealidentities
              FROM {" . \assign_feedback_ai::TABLE_GRADE . "} fb
              JOIN {assign_grades} ag ON ag.id = fb.grade
              JOIN {assign} a ON a.id = fb.assignment
              JOIN {assign_submission} s ON s.assignment = a.id AND s.userid = fb.userid
                   AND s.attemptnumber = ag.attemptnumber AND s.latest = 1 AND s.status = :submitted
              JOIN {course_modules} cm ON cm.instance = a.id
              JOIN {modules} m ON m.id = cm.module AND m.name = 'assign'
             WHERE fb.leadrow = 0
               AND (fb.status = :failed
                    OR (fb.status = :pending AND fb.timemodified < :before AND fb.notbefore < :before2
                        AND (fb.vmstatus IS NULL OR fb.vmstatus <> :collecting)))
               AND EXISTS (SELECT 1
                             FROM {assign_plugin_config} pc
                            WHERE pc.assignment = a.id AND pc.plugin = 'ai' AND pc.subtype = 'assignfeedback'
                              AND pc.name = 'enabled' AND " . $DB->sql_compare_text('pc.value') . " = '1')"
            . ($courseid ? ' AND cm.course = :courseid' : ''),
            array(
                'submitted'  => 'submitted',
                'failed'     => \assign_feedback_ai::STATUS_FAILED,
                'pending'    => \assign_feedback_ai::STATUS_PENDING,
                'before'     => $before,
                'before2'    => $before,
                'collecting' => \assign_feedback_ai::VM_COLLECTING,
            ) + ($courseid ? array('courseid' => $courseid) : array()));

        $out = array();
        foreach ($rows as $r) {
            // Correction anonyme : ni le nom ni le lien ne révèlent l'élève.
            $blind = $r->blindmarking && !$r->revealidentities;
            $out[] = (object)array(
                'id'       => (int)$r->id,
                'cmid'     => (int)$r->cmid,
                'courseid' => (int)$r->courseid,
                'userid'   => (int)$r->userid,
                'status'   => $r->status,
                'error'    => (string)$r->error_message,
                'since'    => (int)$r->timemodified,
                'graded'   => $r->grade !== null && (float)$r->grade >= 0 && (int)$r->grader > 0,
                'item'     => '',
                'alias'    => $blind ? get_string('hiddenuser', 'assign')
                    . \assign::get_uniqueid_for_user_static((int)$r->assignid, (int)$r->userid) : '',
                'url'      => new \moodle_url('/mod/assign/view.php', array('id' => (int)$r->cmid)
                    + ($blind ? array('action' => 'grading')
                        : array('action' => 'grader', 'userid' => (int)$r->userid))),
            );
        }
        return $out;
    }

    public function can_requeue(\context_module $context): bool {
        return has_all_capabilities(array('mod/assign:grade', 'assignfeedback/ai:generate'), $context);
    }

    public function requeue_stuck(int $rowid): bool {
        global $DB;
        self::load_plugin_class();
        $row = $DB->get_record(\assign_feedback_ai::TABLE_GRADE, array('id' => $rowid));
        if (!$row) {
            return false;
        }
        \assign_feedback_ai::requeue_row($row);
        return true;
    }

    /**
     * Charge \assign_feedback_ai, TOUJOURS après sa classe parente
     * (assign_feedback_plugin, dans mod/assign/locallib.php).
     *
     * Charger locallib.php du plugin seul échoue (classe parente inconnue),
     * mais PHP compte quand même le fichier comme inclus : dans le même
     * processus (cron, tâches enchaînées), tout require_once suivant devient
     * sans effet et chaque correction échoue en « Class "assign_feedback_ai"
     * not found », la ligne restant « en cours » côté devoir.
     */
    public static function load_plugin_class() {
        global $CFG;
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        require_once($CFG->dirroot . '/mod/assign/feedback/ai/locallib.php');
    }

    /** La ligne est-elle corrigée par l'agent (local_projectreview) ? */
    private static function agent_owns($rowid) {
        return class_exists('\\local_projectreview\\review') && \local_projectreview\review::owns_feedback((int)$rowid);
    }

    /**
     * Plugin de feedback du devoir de la ligne, si elle est encore à traiter.
     *
     * @param \stdClass $payload {rowid, revision}
     * @return \assign_feedback_ai|null
     */
    private function plugin_for(\stdClass $payload) {
        global $CFG, $DB;

        if (class_exists('\\local_notebook\\grading')
                && \local_notebook\grading::owns_feedback((int)($payload->rowid ?? 0))) {
            return null;
        }

        self::load_plugin_class();

        $rowid = isset($payload->rowid) ? (int)$payload->rowid : 0;
        if ($rowid <= 0) {
            return null;
        }
        $fb = $DB->get_record(\assign_feedback_ai::TABLE_GRADE, array('id' => $rowid));
        if (!$fb || $fb->status !== \assign_feedback_ai::STATUS_PENDING || !self::is_current($fb, $payload)
                || self::agent_owns($rowid)) {
            return null; // ligne supprimée, déjà traitée, remise à nouveau depuis, ou confiée à l'agent
        }

        list($course, $cm) = get_course_and_cm_from_instance($fb->assignment, 'assign');
        $context = \context_module::instance($cm->id);
        $assign  = new \assign($context, $cm, $course);
        return new \assign_feedback_ai($assign, 'ai');
    }
}

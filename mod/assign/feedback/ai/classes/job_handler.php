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
     */
    public static function enqueue($rowid, $restart = false) {
        $payload = (object)array('rowid' => (int)$rowid);
        if ($restart) {
            \local_aifeedback\jobs::restart('assignfeedback_ai', $payload);
        } else {
            \local_aifeedback\jobs::enqueue('assignfeedback_ai', $payload);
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
        if (!$fb || $fb->status !== \assign_feedback_ai::STATUS_PENDING) {
            return null;
        }
        $fb->attempts      = (int)$fb->attempts + 1;
        $fb->error_message = (string)$error;
        $fb->timemodified  = time();
        $fb->status        = ($permanent || (int)$fb->attempts >= self::MAX_ATTEMPTS)
            ? \assign_feedback_ai::STATUS_FAILED
            : \assign_feedback_ai::STATUS_PENDING;
        $DB->update_record(\assign_feedback_ai::TABLE_GRADE, $fb);

        return ($fb->status === \assign_feedback_ai::STATUS_PENDING) ? self::RETRY_DELAY : null;
    }

    public function pending_payloads(int $before): array {
        global $DB;
        self::load_plugin_class();

        $ids = $DB->get_fieldset_select(\assign_feedback_ai::TABLE_GRADE, 'id',
            'status = ? AND timemodified < ?', array(\assign_feedback_ai::STATUS_PENDING, $before));
        $out = array();
        foreach (array_slice($ids, 0, 50) as $id) {
            if (self::agent_owns((int)$id)
                    || (class_exists('\\local_notebook\\grading') && \local_notebook\grading::owns_feedback((int)$id))) {
                continue;
            }
            $out[] = (object)array('rowid' => (int)$id);
        }
        return $out;
    }

    // === Page « Corrections IA en échec » (stuck_source) ===================

    public function stuck_rows(int $before, int $courseid = 0): array {
        global $DB;
        self::load_plugin_class();

        // Seulement la dernière remise de l'élève, dans un devoir où la
        // correction IA est toujours active. L'inspection d'une VM de cours a
        // ses propres délais : elle n'est pas une attente anormale.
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
             WHERE (fb.status = :failed
                    OR (fb.status = :pending AND fb.timemodified < :before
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
        \assign_feedback_ai::enqueue_for_grade((int)$row->assignment, (int)$row->userid, (int)$row->grade, true);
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
     * @param \stdClass $payload {rowid}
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
        if (!$fb || $fb->status !== \assign_feedback_ai::STATUS_PENDING || self::agent_owns($rowid)) {
            return null; // ligne supprimée entre-temps, déjà traitée, ou confiée à l'agent
        }

        list($course, $cm) = get_course_and_cm_from_instance($fb->assignment, 'assign');
        $context = \context_module::instance($cm->id);
        $assign  = new \assign($context, $cm, $course);
        return new \assign_feedback_ai($assign, 'ai');
    }
}

<?php
namespace assignfeedback_ai\task;

defined('MOODLE_INTERNAL') || die();

use assignfeedback_ai\job_handler;
use assignfeedback_ai\vm_bridge;
use assignfeedback_ai\vm_check;
use assignfeedback_ai\vm_checks;

/**
 * Tâche adhoc : inspecte la VM de cours de l'élève à la remise (trace +
 * vérifications d'état du devoir), fige la preuve sur la ligne de feedback,
 * puis lance la correction IA.
 *
 * La VM peut être démarrée pour l'occasion par local_proxmoxvm (sans être
 * ouverte à l'élève) : jamais dans une requête web. Sans créneau de réveil
 * libre (« busy »), la tâche se replanifie chaque minute, deux heures au plus.
 *
 * Compatibilité PHP : 7.2+.
 *
 * @package assignfeedback_ai
 */
class collect_vm_evidence extends \core\task\adhoc_task {

    /** Délai avant un nouvel essai quand aucun créneau de réveil n'est libre. */
    const BUSY_RETRY = 60;

    /** Attente maximale d'un créneau de réveil (secondes). */
    const MAX_WAIT = 7200;

    /** Période inspectée par défaut, sans date d'ouverture du devoir (secondes). */
    const DEFAULT_WINDOW = 604800;

    public function get_name() {
        return get_string('task_collectvm', 'assignfeedback_ai');
    }

    /**
     * Met en file la collecte d'une ligne de feedback.
     *
     * @param int $rowid ligne assignfeedback_ai_grade
     * @param int $stamp timemodified de la ligne (une remise plus récente l'annule)
     * @param int $delay secondes d'attente avant l'inspection (remise encore modifiable)
     */
    public static function queue($rowid, $stamp, $delay = 0) {
        $task  = new self();
        $start = time() + max(0, (int)$delay);
        // L'attente d'un créneau (MAX_WAIT) et la période inspectée partent du moment prévu.
        $task->set_custom_data(array('rowid' => (int)$rowid, 'stamp' => (int)$stamp, 'queued' => $start));
        if ($delay > 0) {
            $task->set_next_run_time($start);
        }
        \core\task\manager::queue_adhoc_task($task);
    }

    public function execute() {
        global $DB;

        $data = $this->get_custom_data();
        $rowid = (int)($data->rowid ?? 0);
        job_handler::load_plugin_class();

        $fb = $DB->get_record(\assign_feedback_ai::TABLE_GRADE, array('id' => $rowid));
        if (!$fb || $fb->vmstatus !== \assign_feedback_ai::VM_COLLECTING
                || (int)$fb->timemodified !== (int)($data->stamp ?? 0)) {
            return; // ligne supprimée, ou remise plus récente : une autre collecte s'en charge
        }

        try {
            list($from, $to, $courseid, $checks) = $this->window($fb, (int)($data->queued ?? time()));
            $result = vm_bridge::inspect($courseid, (int)$fb->userid, $from, $to, $checks,
                'assignfeedback_ai:' . (int)$fb->assignment);
        } catch (\Throwable $e) {
            $from = 0;
            $to = time();
            $result = array('status' => 'error', 'message' => $e->getMessage());
        }
        mtrace('assignfeedback_ai: VM inspection of row ' . $rowid . ': ' . $result['status']);

        if ($result['status'] === 'busy' && time() - (int)($data->queued ?? 0) < self::MAX_WAIT) {
            $task = new self();
            $task->set_custom_data($data);
            $task->set_next_run_time(time() + self::BUSY_RETRY);
            \core\task\manager::queue_adhoc_task($task);
            return;
        }

        $evidence = vm_check::freeze($result, $from, $to);
        $json = json_encode($evidence, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        // Écriture conditionnelle : une remise arrivée pendant l'inspection gagne.
        $DB->execute('UPDATE {assignfeedback_ai_grade}
                         SET vmstatus = :status, vmtrace = :trace
                       WHERE id = :id AND vmstatus = :collecting AND timemodified = :stamp',
            array(
                'status' => \core_text::substr($evidence['status'], 0, 20),
                'trace' => $json,
                'id' => $rowid,
                'collecting' => \assign_feedback_ai::VM_COLLECTING,
                'stamp' => (int)$data->stamp,
            ));
        $fresh = $DB->get_record(\assign_feedback_ai::TABLE_GRADE, array('id' => $rowid), 'id, vmstatus, timemodified');
        if ($fresh && (int)$fresh->timemodified === (int)$data->stamp
                && $fresh->vmstatus !== \assign_feedback_ai::VM_COLLECTING) {
            job_handler::enqueue($rowid, true);
        }
    }

    /**
     * Période inspectée, cours et vérifications du devoir.
     *
     * - vmwindow > 0 : les N heures qui précèdent la remise ;
     * - sinon depuis l'ouverture du devoir, ou 7 jours avant la remise.
     * La fin est l'heure de la remise (ou de la demande de revérification),
     * plus 5 minutes.
     *
     * @param \stdClass $fb
     * @param int       $queued
     * @return array [from, to, courseid, checks]
     */
    protected function window(\stdClass $fb, $queued) {
        global $DB;
        $assign = $DB->get_record('assign', array('id' => $fb->assignment), 'id, course, allowsubmissionsfromdate',
            MUST_EXIST);
        $cfg = $DB->get_record(\assign_feedback_ai::TABLE_CONFIG, array('assignment' => $fb->assignment));

        // La tentative corrigée, qui n'est pas forcément la dernière.
        $submission = $DB->get_record_sql('SELECT s.id, s.timemodified FROM {assign_submission} s
                JOIN {assign_grades} g ON g.assignment = s.assignment AND g.userid = s.userid AND g.attemptnumber = s.attemptnumber
               WHERE g.id = ? AND s.groupid = 0', array((int)$fb->grade));
        $submitted = ($submission && (int)$submission->timemodified > 0)
            ? min((int)$submission->timemodified, time()) : (int)$queued;

        $to = min(time(), max($submitted, (int)$queued) + 300);
        $hours = $cfg ? (int)$cfg->vmwindow : 0;
        $opened = (int)$assign->allowsubmissionsfromdate;
        if ($hours > 0) {
            $from = $submitted - $hours * 3600;
        } else if ($opened > 0 && $opened < $submitted) {
            $from = $opened;
        } else {
            $from = $submitted - self::DEFAULT_WINDOW;
        }

        $checks = array();
        if ($cfg) {
            // Le script d'analyse d'abord : il passe avant les vérifications
            // quand tout ne tient pas dans l'envoi à la VM.
            $script = isset($cfg->vmscript) ? (string)$cfg->vmscript : '';
            $command = vm_checks::script_command($script);
            if ($command !== '' && !vm_checks::script_errors($script)) {
                $checks[] = array('id' => vm_checks::SCRIPT_ID, 'cmd' => $command, 'script' => true);
            }
            $parsed = vm_checks::parse($cfg->vmchecks);
            foreach ($parsed['checks'] as $check) {
                $checks[] = array('id' => $check['id'], 'cmd' => $check['cmd']);
            }
        }
        return array(max(0, $from), $to, (int)$assign->course, $checks);
    }
}

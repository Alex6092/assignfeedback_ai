<?php
namespace local_attemptcheck\task;

defined('MOODLE_INTERNAL') || die();

use local_attemptcheck\notifier;

/**
 * Analyse des travaux d'une activité remis ces dernières minutes, hors de la
 * requête des élèves, et notification des enseignants.
 *
 * Une tâche par activité et par tranche de DELAY secondes, exécutée une fois la
 * tranche finie : en fin de séance, trente remises donnent une analyse de la
 * classe, pas trente, et aucune remise n'arrive après le passage de sa tâche.
 *
 * Données : cmid, slot (numéro de la tranche).
 */
class analyse_activity extends \core\task\adhoc_task {

    /** Durée d'une tranche (secondes). */
    const DELAY = 180;

    public function get_name() {
        return get_string('task_analyse', 'local_attemptcheck');
    }

    public function execute() {
        $data = $this->get_custom_data();
        if (!empty($data->cmid)) {
            notifier::check_activity((int)$data->cmid);
        }
    }

    /** Met en file l'analyse de la tranche en cours, une seule fois. */
    public static function queue(int $cmid): void {
        $slot = intdiv(time(), self::DELAY);
        $task = new self();
        $task->set_component('local_attemptcheck');
        $task->set_custom_data((object)array('cmid' => $cmid, 'slot' => $slot));
        $task->set_next_run_time(($slot + 1) * self::DELAY + 1);
        \core\task\manager::queue_adhoc_task($task, true);
    }
}

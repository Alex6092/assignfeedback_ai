<?php
namespace local_classhours\task;

defined('MOODLE_INTERNAL') || die();

use local_classhours\access;
use local_classhours\gate_collector;
use local_classhours\schedule;

/**
 * Ramassage du travail en cours d'une activité surveillée que l'enseignant
 * vient de fermer, ou reprise d'un ramassage en erreur (données : cmid,
 * closedat). Tourne comme administrateur.
 *
 * Un travail en erreur fait échouer la tâche une fois les autres ramassés :
 * Moodle la relance plus tard, et l'échec se voit dans le suivi des tâches.
 */
class collect_supervised extends \core\task\adhoc_task {

    public function get_name() {
        return get_string('task_collect_supervised', 'local_classhours');
    }

    public function execute() {
        $data = $this->get_custom_data();
        if (empty($data->cmid)) {
            return;
        }
        access::reset_cache();
        schedule::reset_cache();
        $done = gate_collector::collect((int)$data->cmid, (int)($data->closedat ?? time()));
        mtrace('local_classhours : activité ' . (int)$data->cmid . ' — ' . $done['quiz'] . ' tentative(s) envoyée(s), '
            . $done['assign'] . ' brouillon(s) remis, ' . $done['failed'] . ' en erreur.');
        if ($done['failed'] > 0) {
            throw new \moodle_exception('collect_failed', 'local_classhours', '', $done['failed']);
        }
    }
}

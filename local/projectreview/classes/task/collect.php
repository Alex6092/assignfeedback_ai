<?php
namespace local_projectreview\task;

defined('MOODLE_INTERNAL') || die();

use local_projectreview\review;

/**
 * Tâche adhoc : lit le dépôt GitHub ou les fichiers remis, les fige, puis met
 * la copie dans la file des enquêtes.
 */
class collect extends \core\task\adhoc_task {

    public function get_name() {
        return get_string('task_collect', 'local_projectreview');
    }

    public static function queue(int $runid, int $delay = 0) {
        $task = new self();
        $task->set_custom_data((object)array('runid' => $runid));
        if ($delay > 0) {
            $task->set_next_run_time(time() + $delay);
        }
        // En attente d'un nouvel essai, la tâche en cours figure encore dans la file.
        \core\task\manager::queue_adhoc_task($task, $delay === 0);
    }

    public function execute() {
        $runid = (int)($this->get_custom_data()->runid ?? 0);
        $delay = \local_aifeedback\limits::with_memory(function() use ($runid) {
            return review::collect($runid);
        });
        mtrace('local_projectreview: correction ' . $runid . ($delay ? ', nouvel essai dans ' . $delay . ' s' : ' collectée'));
        if ($delay) {
            self::queue($runid, $delay);
        }
    }
}

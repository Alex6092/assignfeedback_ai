<?php
namespace local_projectreview\task;

defined('MOODLE_INTERNAL') || die();

use local_projectreview\review;

/**
 * Tâche quotidienne : efface les conversations de l'agent et les copies figées
 * des corrections anciennes, si le réglage « keepdays » le demande.
 */
class purge extends \core\task\scheduled_task {

    public function get_name() {
        return get_string('task_purge', 'local_projectreview');
    }

    public function execute() {
        $days = (int)get_config(review::COMPONENT, 'keepdays');
        if ($days > 0) {
            mtrace('local_projectreview: ' . review::purge(time() - $days * DAYSECS) . ' correction(s) allégée(s)');
        }
    }
}

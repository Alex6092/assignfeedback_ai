<?php
namespace local_aichat\task;

defined('MOODLE_INTERNAL') || die();

/**
 * Prévient les enseignants des briefs pédagogiques à relire, regroupés par cours.
 */
class notify_briefs extends \core\task\scheduled_task {

    public function get_name() {
        return get_string('task_notifybriefs', 'local_aichat');
    }

    public function execute() {
        \local_aichat\brief::notify_waiting();
    }
}

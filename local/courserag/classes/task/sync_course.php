<?php
namespace local_courserag\task;
defined('MOODLE_INTERNAL') || die();
class sync_course extends \core\task\adhoc_task {
    public function execute() {
        \local_courserag\manager::sync((int)$this->get_custom_data()->courseid);
    }
}

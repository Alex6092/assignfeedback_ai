<?php
namespace local_courserag\task;
defined('MOODLE_INTERNAL') || die();
class reconcile extends \core\task\scheduled_task {
    public function get_name() { return get_string('reconcile', 'local_courserag'); }
    public function execute() {
        global $DB;
        $ids = $DB->get_fieldset_sql('SELECT courseid FROM {local_courserag_course}
            UNION SELECT courseid FROM {local_courserag_source} WHERE deleted = 0');
        foreach ($ids as $id) {
            \local_courserag\manager::schedule((int)$id);
        }
    }
}

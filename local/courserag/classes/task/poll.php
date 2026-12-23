<?php
namespace local_courserag\task;
defined('MOODLE_INTERNAL') || die();
class poll extends \core\task\scheduled_task {
    public function get_name() { return get_string('poll', 'local_courserag'); }
    public function execute() {
        global $DB;
        foreach ($DB->get_fieldset_sql("SELECT DISTINCT courseid FROM {local_courserag_source}
                WHERE status IN ('pending', 'indexing') OR (status = 'error' AND nextretry <= ?)", [time()]) as $id) {
            \local_courserag\manager::schedule((int)$id);
        }
    }
}

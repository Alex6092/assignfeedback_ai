<?php
namespace local_courserag;
defined('MOODLE_INTERNAL') || die();
class observer {
    public static function changed(\core\event\base $event): void {
        global $DB;
        $data = $event->get_data();
        $id = (int)($data['courseid'] ?? 0);
        if ($event instanceof \core\event\course_deleted) {
            $id = (int)$data['objectid'];
        }
        if ($id && ($DB->record_exists('local_courserag_course', ['courseid' => $id])
                || $DB->record_exists('local_courserag_source', ['courseid' => $id]))) {
            manager::schedule($id);
        }
    }
}

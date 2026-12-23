<?php
namespace local_aiquizgen;

defined('MOODLE_INTERNAL') || die();

/**
 * Nettoyage des demandes de génération.
 *
 * @package local_aiquizgen
 */
class observer {

    /**
     * @param \core\event\course_deleted $event
     */
    public static function course_deleted(\core\event\course_deleted $event) {
        global $DB;
        $DB->delete_records(job_handler::TABLE, array('courseid' => (int)$event->objectid));
    }
}

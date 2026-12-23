<?php
defined('MOODLE_INTERNAL') || die();

function xmldb_local_lessonexport_upgrade($oldversion) {
    global $DB;

    if ($oldversion < 2026122700) {
        // Réglages restés après la suppression de leur cours.
        $DB->delete_records_select('local_lessonexport_course', 'courseid NOT IN (SELECT id FROM {course})');
        upgrade_plugin_savepoint(true, 2026122700, 'local', 'lessonexport');
    }

    return true;
}

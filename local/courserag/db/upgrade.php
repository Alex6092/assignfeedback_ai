<?php
defined('MOODLE_INTERNAL') || die();

function xmldb_local_courserag_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026122700) {
        $table = new xmldb_table('local_courserag_source');
        foreach ([new xmldb_field('attempts', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0', 'error'),
                new xmldb_field('nextretry', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'attempts')] as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026122700, 'local', 'courserag');
    }

    return true;
}

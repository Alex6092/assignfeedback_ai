<?php
defined('MOODLE_INTERNAL') || die();

function xmldb_local_notebook_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026122700) {
        $table = new xmldb_table('local_notebook_version');
        $field = new xmldb_field('testsweight', XMLDB_TYPE_INTEGER, '3', null, XMLDB_NOTNULL, null, '70', 'report');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        // Une version à la fois : un dossier avec ses fichiers peut peser 20 Mo.
        foreach ($DB->get_fieldset_select('local_notebook_version', 'id', '1 = 1') as $id) {
            $bundle = $DB->get_field('local_notebook_version', 'bundle', ['id' => $id]);
            $DB->set_field('local_notebook_version', 'testsweight',
                \local_notebook\manager::weight((string)$bundle), ['id' => $id]);
        }
        $table = new xmldb_table('local_notebook_erase');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('server', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL);
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_index('cm-server', XMLDB_INDEX_UNIQUE, ['cmid', 'server']);
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026122700, 'local', 'notebook');
    }

    return true;
}

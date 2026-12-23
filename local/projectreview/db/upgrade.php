<?php
defined('MOODLE_INTERNAL') || die();

function xmldb_local_projectreview_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026122400) {
        // Deux enquêtes indépendantes par critère, puis un arbitrage si elles divergent.
        $table = new xmldb_table('local_projectreview_finding');
        $index = new xmldb_index('order', XMLDB_INDEX_UNIQUE, array('runid', 'position'));
        if ($dbman->index_exists($table, $index)) {
            $dbman->drop_index($table, $index);
        }
        foreach (array(
            new xmldb_field('pass', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '1', 'position'),
            new xmldb_field('started', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'pass'),
            new xmldb_field('attempts', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0', 'started'),
            new xmldb_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'context'),
            new xmldb_field('brief', XMLDB_TYPE_TEXT, null, null, null, null, null, 'levels'),
        ) as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        $index = new xmldb_index('opinion', XMLDB_INDEX_UNIQUE, array('runid', 'position', 'pass'));
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        // Harmonisation de la classe. Les corrections déjà rendues n'ont plus rien à attendre.
        $table = new xmldb_table('local_projectreview_run');
        $field = new xmldb_field('harmony', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'flag');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
            $DB->set_field('local_projectreview_run', 'harmony', 1, array('status' => 'done'));
        }
        if (!$dbman->table_exists('local_projectreview_class')) {
            $dbman->install_one_table_from_xmldb_file(__DIR__ . '/install.xml', 'local_projectreview_class');
        }
        upgrade_plugin_savepoint(true, 2026122400, 'local', 'projectreview');
    }

    if ($oldversion < 2026122601) {
        // Questions à l'enseignant sur le barème.
        foreach (array('local_projectreview_ask', 'local_projectreview_question') as $name) {
            if (!$dbman->table_exists($name)) {
                $dbman->install_one_table_from_xmldb_file(__DIR__ . '/install.xml', $name);
            }
        }
        upgrade_plugin_savepoint(true, 2026122601, 'local', 'projectreview');
    }

    if ($oldversion < 2026122700) {
        // Points à voir par l'enseignant. Ceux des copies déjà corrigées apparaîtront si elles sont relues.
        $table = new xmldb_table('local_projectreview_run');
        $field = new xmldb_field('alerts', XMLDB_TYPE_TEXT, null, null, null, null, null, 'flag');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026122700, 'local', 'projectreview');
    }

    if ($oldversion < 2026122703) {
        // Règle du barème lue pour chaque fiche, et niveau que donne la règle recommandée.
        foreach (array(
            'finding'  => new xmldb_field('rules', XMLDB_TYPE_CHAR, '40', null, null, null, null, 'context'),
            'question' => new xmldb_field('level', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0', 'options'),
        ) as $name => $field) {
            $table = new xmldb_table('local_projectreview_' . $name);
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        // Fiches écrites après le remplacement de leur correction.
        $DB->delete_records_select('local_projectreview_finding', 'runid NOT IN (SELECT id FROM {local_projectreview_run})');
        // La case « Vérifier les faits » devient un choix ; cochée, elle vaut « seulement en cas de doute ».
        if ((string)get_config('local_projectreview', 'factcheck') !== '0') {
            set_config('factcheck', 2, 'local_projectreview');
        }
        upgrade_plugin_savepoint(true, 2026122703, 'local', 'projectreview');
    }

    return true;
}

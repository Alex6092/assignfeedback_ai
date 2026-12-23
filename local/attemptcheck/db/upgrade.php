<?php
defined('MOODLE_INTERNAL') || die();

/**
 * Mises à jour de la base de local_attemptcheck.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_local_attemptcheck_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026122700) {
        // Décision rattachée à la version examinée d'une remise de devoir.
        $table = new xmldb_table('local_attemptcheck_review');
        $field = new xmldb_field('itemtime', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'itemid');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        // Décisions existantes : elles valent pour la remise actuelle, sauf si
        // l'élève l'a remplacée après la décision.
        $rs = $DB->get_recordset_sql("SELECT r.id, r.timemodified, s.timemodified AS submitted
                                        FROM {local_attemptcheck_review} r
                                        JOIN {assign_submission} s ON s.id = r.itemid
                                       WHERE r.itemtype = 'assign' AND r.itemtime = 0");
        foreach ($rs as $row) {
            $DB->set_field('local_attemptcheck_review', 'itemtime',
                min((int)$row->submitted, max(1, (int)$row->timemodified)), array('id' => $row->id));
        }
        $rs->close();

        // Travaux à analyser et indicateurs déjà signalés.
        if (!$dbman->table_exists('local_attemptcheck_notice')) {
            $dbman->install_one_table_from_xmldb_file(__DIR__ . '/install.xml', 'local_attemptcheck_notice');
        }
        upgrade_plugin_savepoint(true, 2026122700, 'local', 'attemptcheck');
    }

    return true;
}

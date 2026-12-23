<?php
defined('MOODLE_INTERNAL') || die();

function xmldb_local_aibridge_upgrade($oldversion) {
    global $DB;

    if ($oldversion < 2026122700) {
        // Journal : masquer aussi, dans les lignes déjà écrites, les mots de passe dont le nom
        // du champ n'était pas reconnu. Les paramètres y sont tronqués : remplacement dans le texte.
        $log = $DB->get_recordset_select('local_aibridge_log', $DB->sql_like('params', '?', false), array('%pass%'), '', 'id, params');
        foreach ($log as $row) {
            $clean = preg_replace('/("(?!usepassword"|gradepass"|\w+_override")\w*(?:password|passwd|pass)":)(?:"(?:[^"\\\\]|\\\\.)+"?|\d+)/i',
                '$1"[masqué]"', $row->params);
            if ($clean !== null && $clean !== $row->params) {
                $DB->set_field('local_aibridge_log', 'params', $clean, array('id' => $row->id));
            }
        }
        $log->close();
        upgrade_plugin_savepoint(true, 2026122700, 'local', 'aibridge');
    }

    return true;
}

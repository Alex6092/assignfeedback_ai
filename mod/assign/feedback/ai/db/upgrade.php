<?php
defined('MOODLE_INTERNAL') || die();

function xmldb_assignfeedback_ai_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026050900) {
        $table = new xmldb_table('assignfeedback_ai');

        $fields = array(
            new xmldb_field('apiurl_override', XMLDB_TYPE_INTEGER, '1', null,
                XMLDB_NOTNULL, null, '0', 'apiurl'),
            new xmldb_field('model_override',  XMLDB_TYPE_INTEGER, '1', null,
                XMLDB_NOTNULL, null, '0', 'model'),
            new xmldb_field('apikey',          XMLDB_TYPE_TEXT,    null, null,
                null,          null, null, 'model_override'),
            new xmldb_field('apikey_override', XMLDB_TYPE_INTEGER, '1', null,
                XMLDB_NOTNULL, null, '0', 'apikey'),
        );

        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        upgrade_plugin_savepoint(true, 2026050900, 'assignfeedback', 'ai');
    }

    if ($oldversion < 2026051000) {
        $table = new xmldb_table('assignfeedback_ai');

        $fields = array(
            new xmldb_field('vision_enabled',          XMLDB_TYPE_INTEGER, '1', null,
                XMLDB_NOTNULL, null, '0', 'apikey_override'),
            new xmldb_field('vision_enabled_override', XMLDB_TYPE_INTEGER, '1', null,
                XMLDB_NOTNULL, null, '0', 'vision_enabled'),
        );

        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        upgrade_plugin_savepoint(true, 2026051000, 'assignfeedback', 'ai');
    }

    if ($oldversion < 2026051100) {
        // Phase 3.A — migration des réglages globaux vers local_aifeedback.
        // L'install de local_aifeedback est garantie par $plugin->dependencies
        // dans version.php, donc on peut écrire dans son namespace de config.
        $tomigrate = array(
            'apiurl', 'model', 'apikey', 'defaultsystemprompt',
            'vision_enabled', 'maximagespersubmission', 'imagemindimension',
            'pdftotextpath', 'pdftoppmpath', 'pdfimagespath',
        );
        foreach ($tomigrate as $key) {
            $oldvalue = get_config('assignfeedback_ai', $key);
            if ($oldvalue === false || $oldvalue === '' || $oldvalue === null) {
                continue; // rien à migrer
            }
            // On ne réécrit pas si une valeur a déjà été posée côté local.
            $existing = get_config('local_aifeedback', $key);
            if ($existing === false || $existing === '' || $existing === null) {
                set_config($key, $oldvalue, 'local_aifeedback');
            }
            // On laisse les anciennes valeurs en base pour permettre un rollback
            // (Moodle se chargera de les ignorer puisque le code ne les lit plus).
        }

        upgrade_plugin_savepoint(true, 2026051100, 'assignfeedback', 'ai');
    }

    // 2026091800 : les réinitialisations de cours passées laissaient les
    // feedbacks IA des élèves en base (delete_instance() n'était pas
    // implémentée). Nettoyage unique des lignes dont la note ou le devoir
    // n'existe plus.
    if ($oldversion < 2026091800) {
        $DB->delete_records_select('assignfeedback_ai_grade',
            'grade NOT IN (SELECT id FROM {assign_grades})');
        $DB->delete_records_select('assignfeedback_ai_grade',
            'assignment NOT IN (SELECT id FROM {assign})');
        $DB->delete_records_select('assignfeedback_ai',
            'assignment NOT IN (SELECT id FROM {assign})');
        upgrade_plugin_savepoint(true, 2026091800, 'assignfeedback', 'ai');
    }

    // 2026092900 : option « Appliquer automatiquement la note proposée par
    // l'IA ». Défaut 1 : les devoirs existants gardent leur comportement.
    if ($oldversion < 2026092900) {
        $table = new xmldb_table('assignfeedback_ai');
        $field = new xmldb_field('autograde', XMLDB_TYPE_INTEGER, '1', null,
            XMLDB_NOTNULL, null, '1', 'vision_enabled_override');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026092900, 'assignfeedback', 'ai');
    }

    if ($oldversion < 2026111300) {
        $table = new xmldb_table('assignfeedback_ai_grade');
        $field = new xmldb_field('pdfgenerators', XMLDB_TYPE_TEXT, null, null, null, null, null, 'aifeedback');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026111300, 'assignfeedback', 'ai');
    }

    // 2026120700 : vérification de la VM de cours (local_proxmoxvm). Réglages
    // par devoir, avec valeurs par défaut en base (local_aimissions et
    // local_aibridge insèrent des lignes brutes), et preuve figée par copie.
    if ($oldversion < 2026120700) {
        $table = new xmldb_table('assignfeedback_ai');
        $fields = array(
            new xmldb_field('vmcheck', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'autograde'),
            new xmldb_field('vmwindow', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'vmcheck'),
            new xmldb_field('vmexpected', XMLDB_TYPE_TEXT, null, null, null, null, null, 'vmwindow'),
            new xmldb_field('vmchecks', XMLDB_TYPE_TEXT, null, null, null, null, null, 'vmexpected'),
        );
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        $table = new xmldb_table('assignfeedback_ai_grade');
        $fields = array(
            new xmldb_field('vmstatus', XMLDB_TYPE_CHAR, '20', null, null, null, null, 'pdfgenerators'),
            new xmldb_field('vmtrace', XMLDB_TYPE_TEXT, null, null, null, null, null, 'vmstatus'),
        );
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026120700, 'assignfeedback', 'ai');
    }

    // 2026120701 : script d'analyse de la VM (bash, fonctions ok / ko / info / check).
    if ($oldversion < 2026120701) {
        $table = new xmldb_table('assignfeedback_ai');
        $field = new xmldb_field('vmscript', XMLDB_TYPE_TEXT, null, null, null, null, null, 'vmchecks');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026120701, 'assignfeedback', 'ai');
    }

    // 2026122301 : devoirs corrigés par l'agent (local_projectreview).
    if ($oldversion < 2026122301) {
        $table = new xmldb_table('assignfeedback_ai');
        $fields = array(
            new xmldb_field('agentmode', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'vmscript'),
            new xmldb_field('agentnotes', XMLDB_TYPE_TEXT, null, null, null, null, null, 'agentmode'),
        );
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026122301, 'assignfeedback', 'ai');
    }

    // 2026122401 : harmonisation de la classe avant d'appliquer les notes de l'agent.
    if ($oldversion < 2026122401) {
        $table = new xmldb_table('assignfeedback_ai');
        $field = new xmldb_field('agentharmony', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1', 'agentnotes');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026122401, 'assignfeedback', 'ai');
    }

    // 2026122700 : numéro de version d'une copie, remises de groupe, fichiers non lus,
    // attente d'une remise définitive, commentaire lisible après la date de remise.
    // Une demande déjà en file ne porte pas de numéro : elle vaut pour le numéro 0,
    // donc tant que la copie n'est ni remise ni relancée.
    if ($oldversion < 2026122700) {
        $table = new xmldb_table('assignfeedback_ai_grade');
        $fields = array(
            new xmldb_field('unreadfiles', XMLDB_TYPE_TEXT, null, null, null, null, null, 'pdfgenerators'),
            new xmldb_field('revision', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'error_message'),
            new xmldb_field('leadrow', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'revision'),
            new xmldb_field('notbefore', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'leadrow'),
        );
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        $index = new xmldb_index('leadrow', XMLDB_INDEX_NOTUNIQUE, array('leadrow'));
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }
        $table = new xmldb_table('assignfeedback_ai');
        $field = new xmldb_field('commentafterdue', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'agentharmony');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026122700, 'assignfeedback', 'ai');
    }

    return true;
}

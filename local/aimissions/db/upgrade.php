<?php
defined('MOODLE_INTERNAL') || die();

/**
 * Migrations de schéma pour local_aimissions.
 *
 * @param int $oldversion version actuellement installée
 * @return bool
 */
function xmldb_local_aimissions_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026060505) {
        // Table d'évaluation de la communication client (compétence EFE).
        $table = new xmldb_table('local_aimissions_commeval');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('projectid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('efecode', XMLDB_TYPE_CHAR, '64', null, null, null, null);
        $table->add_field('colour', XMLDB_TYPE_CHAR, '10', null, null, null, null);
        $table->add_field('score', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('comment', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('status', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'draft');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, array('id'));
        $table->add_index('project_user', XMLDB_INDEX_UNIQUE, array('projectid', 'userid'));
        $table->add_index('projectid', XMLDB_INDEX_NOTUNIQUE, array('projectid'));
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026060505, 'local', 'aimissions');
    }

    if ($oldversion < 2026060506) {
        // Communication asynchrone + dynamique de relation client.

        // ticket.reaction : null|warning|ended (recadrage / rupture).
        $table = new xmldb_table('local_aimissions_ticket');
        $field = new xmldb_field('reaction', XMLDB_TYPE_CHAR, '16', null, null, null, null, 'status');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // project.clientstatus + clientwarnings.
        $table = new xmldb_table('local_aimissions_project');
        $field = new xmldb_field('clientstatus', XMLDB_TYPE_CHAR, '16', null, XMLDB_NOTNULL, null, 'active', 'currentsprint');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $field = new xmldb_field('clientwarnings', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0', 'clientstatus');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // job.notbefore : exécution différée (réponses client).
        $table = new xmldb_table('local_aimissions_job');
        $field = new xmldb_field('notbefore', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'status');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026060506, 'local', 'aimissions');
    }

    if ($oldversion < 2026092200) {
        // Plusieurs compétences EFE, contexte pédagogique, duplication de sprints.
        $table = new xmldb_table('local_aimissions_mission');
        $fields = array(
            new xmldb_field('efe_competences', XMLDB_TYPE_TEXT, null, null, null, null, null,
                'efe_competence_n3'),
            new xmldb_field('pedagogicalcontext', XMLDB_TYPE_TEXT, null, null, null, null, null,
                'efe_competences'),
            new xmldb_field('sourcemissionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0',
                'pedagogicalcontext'),
        );
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026092200, 'local', 'aimissions');
    }

    if ($oldversion < 2026122700) {
        // Corrigés qui contiennent des questions d'élèves : le bloc de précisions est réécrit sans elles.
        foreach ($DB->get_fieldset_select('local_aimissions_mission', 'id', 'assigncmid > 0') as $missionid) {
            \local_aimissions\correction_sync::sync_for_mission((int)$missionid);
        }
        upgrade_plugin_savepoint(true, 2026122700, 'local', 'aimissions');
    }

    if ($oldversion < 2026122701) {
        // Correction des évaluations par l'enseignant, et date de lecture des messages.
        $table = new xmldb_table('local_aimissions_commeval');
        $field = new xmldb_field('edited', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'status');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $field = new xmldb_field('timeevaluated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'edited');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
            $DB->execute('UPDATE {local_aimissions_commeval} SET timeevaluated = timemodified');
        }

        // Réponses données d'un coup à plusieurs étudiants : la réaction du client
        // avait été portée sur tous leurs messages, sans que l'on sache lequel
        // était en cause. Elle reste au compte de l'équipe, et les évaluations
        // qui en ont tenu compte sont à refaire.
        $batches = $DB->get_recordset_sql(
            "SELECT projectid, timeanswered
               FROM {local_aimissions_ticket}
              WHERE timeanswered > 0 AND reaction IN ('warning', 'ended')
           GROUP BY projectid, timeanswered
             HAVING COUNT(DISTINCT userid) > 1");
        foreach ($batches as $batch) {
            foreach ($DB->get_records_select('local_aimissions_ticket',
                    "projectid = ? AND timeanswered = ? AND reaction IN ('warning', 'ended')",
                    array($batch->projectid, $batch->timeanswered), '', 'id, userid, reaction') as $ticket) {
                $DB->set_field('local_aimissions_ticket', 'reaction', $ticket->reaction . '_team',
                    array('id' => $ticket->id));
                $DB->set_field('local_aimissions_commeval', 'timeevaluated', 0,
                    array('projectid' => $batch->projectid, 'userid' => $ticket->userid));
            }
        }
        $batches->close();

        // Deux générations simultanées ont pu donner le même numéro à deux sprints :
        // renumérotés dans l'ordre, comme l'est déjà l'historique du projet.
        foreach ($DB->get_records('local_aimissions_project', null, '', 'id, currentsprint') as $project) {
            $last = 0;
            foreach ($DB->get_records('local_aimissions_mission', array('projectid' => $project->id),
                    'sprint ASC, id ASC', 'id, sprint') as $mission) {
                $sprint = max((int)$mission->sprint, $last + 1);
                if ($sprint !== (int)$mission->sprint) {
                    $DB->set_field('local_aimissions_mission', 'sprint', $sprint, array('id' => $mission->id));
                }
                $last = $sprint;
            }
            if ($last > (int)$project->currentsprint) {
                $DB->set_field('local_aimissions_project', 'currentsprint', $last, array('id' => $project->id));
            }
        }
        upgrade_plugin_savepoint(true, 2026122701, 'local', 'aimissions');
    }

    return true;
}

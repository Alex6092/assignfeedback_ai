<?php
namespace local_aiquizgen\privacy;

defined('MOODLE_INTERNAL') || die();

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_aiquizgen\job_handler;

/**
 * Données personnelles : les demandes de génération d'un enseignant, rangées
 * dans le contexte du cours. Les tests créés n'en font pas partie : ils
 * appartiennent au cours.
 *
 * @package local_aiquizgen
 */
class provider implements
        \core_privacy\local\metadata\provider,
        \core_privacy\local\request\plugin\provider,
        \core_privacy\local\request\core_userlist_provider {

    public static function get_metadata(collection $collection): collection {
        $fields = array();
        foreach (array('userid', 'courseid', 'params', 'sourcetext', 'generated', 'log', 'timecreated') as $field) {
            $fields[$field] = 'privacy:metadata:jobs:' . $field;
        }
        $collection->add_database_table(job_handler::TABLE, $fields, 'privacy:metadata:jobs');
        $collection->add_subsystem_link('core_files', array(), 'privacy:metadata:files');
        $collection->add_external_location_link('ai', array('source' => 'privacy:metadata:ai:source'), 'privacy:metadata:ai');
        return $collection;
    }

    public static function get_contexts_for_userid(int $userid): contextlist {
        $list = new contextlist();
        $list->add_from_sql('SELECT ctx.id FROM {context} ctx
                               JOIN {' . job_handler::TABLE . '} j ON j.courseid = ctx.instanceid
                              WHERE ctx.contextlevel = :level AND j.userid = :userid',
            array('level' => CONTEXT_COURSE, 'userid' => $userid));
        return $list;
    }

    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();
        if ($context instanceof \context_course) {
            $userlist->add_from_sql('userid', 'SELECT userid FROM {' . job_handler::TABLE . '} WHERE courseid = ?',
                array($context->instanceid));
        }
    }

    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof \context_course) {
                continue;
            }
            foreach ($DB->get_records(job_handler::TABLE, array('courseid' => $context->instanceid,
                    'userid' => (int)$contextlist->get_user()->id), 'id') as $job) {
                $path = array(get_string('privacy:path', 'local_aiquizgen'), (string)$job->id);
                writer::with_context($context)
                    ->export_data($path, (object)array(
                        'params'      => json_decode((string)$job->params),
                        'status'      => $job->status,
                        'sourcetext'  => $job->sourcetext,
                        'generated'   => json_decode((string)$job->generated),
                        'log'         => $job->log,
                        'timecreated' => transform::datetime($job->timecreated),
                    ))
                    ->export_area_files($path, 'local_aiquizgen', 'source', (int)$job->id);
            }
        }
    }

    public static function delete_data_for_all_users_in_context(\context $context) {
        if ($context instanceof \context_course) {
            self::delete_jobs($context, 'courseid = :courseid', array());
        }
    }

    public static function delete_data_for_user(approved_contextlist $contextlist) {
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_course) {
                self::delete_jobs($context, 'courseid = :courseid AND userid = :userid',
                    array('userid' => (int)$contextlist->get_user()->id));
            }
        }
    }

    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;
        $context = $userlist->get_context();
        $userids = $userlist->get_userids();
        if ($context instanceof \context_course && $userids) {
            list($in, $params) = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
            self::delete_jobs($context, 'courseid = :courseid AND userid ' . $in, $params);
        }
    }

    /** Efface des demandes et leurs fichiers. */
    private static function delete_jobs(\context_course $context, string $where, array $params) {
        global $DB;
        $params['courseid'] = (int)$context->instanceid;
        foreach ($DB->get_fieldset_select(job_handler::TABLE, 'id', $where, $params) as $id) {
            get_file_storage()->delete_area_files($context->id, 'local_aiquizgen', 'source', (int)$id);
            $DB->delete_records(job_handler::TABLE, array('id' => (int)$id));
        }
    }
}

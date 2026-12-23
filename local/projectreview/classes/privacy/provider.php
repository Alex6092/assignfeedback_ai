<?php
namespace local_projectreview\privacy;

defined('MOODLE_INTERNAL') || die();

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_projectreview\questions;
use local_projectreview\review;

/**
 * Données personnelles : corrections et fiches, rattachées au devoir concerné.
 */
class provider implements
        \core_privacy\local\metadata\provider,
        \core_privacy\local\request\plugin\provider,
        \core_privacy\local\request\core_userlist_provider {

    public static function get_metadata(collection $collection): collection {
        foreach (array('run' => array('userid', 'url', 'people', 'facts', 'alerts'),
                'finding' => array('observation', 'remark', 'brief', 'proofs', 'messages'),
                'question' => array('userid', 'answer', 'thread')) as $table => $fields) {
            $strings = array();
            foreach ($fields as $field) {
                $strings[$field] = 'privacy:metadata:' . $table . ':' . $field;
            }
            $collection->add_database_table('local_projectreview_' . $table, $strings, 'privacy:metadata:' . $table);
        }
        $collection->add_subsystem_link('core_files', array(), 'privacy:metadata:files');
        $collection->add_external_location_link('github', array('url' => 'privacy:metadata:github:url'), 'privacy:metadata:github');
        $collection->add_external_location_link('llm', array('content' => 'privacy:metadata:llm:content'), 'privacy:metadata:llm');
        return $collection;
    }

    public static function get_contexts_for_userid(int $userid): contextlist {
        $list = new contextlist();
        $list->add_from_sql("SELECT ctx.id
                               FROM {local_projectreview_run} r
                               JOIN {course_modules} cm ON cm.instance = r.assignment
                               JOIN {modules} m ON m.id = cm.module AND m.name = 'assign'
                               JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :level
                              WHERE r.userid = :userid", array('level' => CONTEXT_MODULE, 'userid' => $userid));
        // Enseignant qui a précisé le barème.
        $list->add_from_sql("SELECT ctx.id
                               FROM {local_projectreview_question} q
                               JOIN {course_modules} cm ON cm.instance = q.assignment
                               JOIN {modules} m ON m.id = cm.module AND m.name = 'assign'
                               JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = :level
                              WHERE q.userid = :userid", array('level' => CONTEXT_MODULE, 'userid' => $userid));
        return $list;
    }

    public static function get_users_in_context(userlist $userlist) {
        $assignid = self::assignment($userlist->get_context());
        if ($assignid) {
            $userlist->add_from_sql('userid', 'SELECT userid FROM {local_projectreview_run} WHERE assignment = ?', array($assignid));
            $userlist->add_from_sql('userid', 'SELECT userid FROM {local_projectreview_question} WHERE assignment = ? AND userid > 0',
                array($assignid));
        }
    }

    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        foreach ($contextlist->get_contexts() as $context) {
            foreach (self::runs($context, array($contextlist->get_user()->id)) as $run) {
                $sheets = array();
                foreach ($DB->get_records(review::FINDING, array('runid' => $run->id), 'position, pass', review::LIGHT) as $finding) {
                    // Le travail de l'élève est exporté par le devoir ; le déroulement de l'enquête n'en est que l'extrait.
                    $sheets[] = array('criterion' => $finding->label, 'opinion' => (int)$finding->pass, 'level' => $finding->level,
                        'observation' => $finding->observation, 'remark' => $finding->remark,
                        'gap' => \local_projectreview\harmony::reason($finding), // Le motif seul, jamais les constats des autres copies.
                        'proofs' => json_decode((string)$finding->proofs, true));
                }
                writer::with_context($context)->export_data(array(get_string('pluginname', 'local_projectreview')), (object)array(
                    'url' => $run->url, 'commit' => $run->sha, 'status' => $run->status,
                    'people' => json_decode((string)$run->people, true), 'facts' => json_decode((string)$run->facts, true),
                    'alerts' => \local_projectreview\alerts::of($run),
                    'sheets' => $sheets, 'timecreated' => transform::datetime($run->timecreated)));
            }
            $answers = array();
            foreach ($DB->get_records(questions::QUESTION, array('assignment' => self::assignment($context),
                    'userid' => $contextlist->get_user()->id), 'id') as $question) {
                $answers[] = array('question' => $question->question, 'answer' => $question->answer,
                    'discussion' => json_decode((string)$question->thread, true), 'timeanswered' => transform::datetime($question->timeanswered));
            }
            if ($answers) {
                writer::with_context($context)->export_data(array(get_string('pluginname', 'local_projectreview'),
                    get_string('questions', 'local_projectreview')), (object)array('answers' => $answers));
            }
        }
    }

    public static function delete_data_for_all_users_in_context(\context $context) {
        review::delete_runs(self::runs($context));
        questions::forget(self::assignment($context));
    }

    public static function delete_data_for_user(approved_contextlist $contextlist) {
        foreach ($contextlist->get_contexts() as $context) {
            review::delete_runs(self::runs($context, array($contextlist->get_user()->id)));
            self::forget_teachers($context, array($contextlist->get_user()->id));
        }
    }

    public static function delete_data_for_users(approved_userlist $userlist) {
        review::delete_runs(self::runs($userlist->get_context(), $userlist->get_userids()));
        self::forget_teachers($userlist->get_context(), $userlist->get_userids());
    }

    /** La règle reste : la classe a été notée avec elle. Son auteur et sa discussion disparaissent. */
    private static function forget_teachers(\context $context, array $userids) {
        global $DB;
        foreach ($userids as $userid) {
            foreach (array('thread' => null, 'userid' => 0) as $field => $value) {
                $DB->set_field(questions::QUESTION, $field, $value, array('assignment' => self::assignment($context), 'userid' => $userid));
            }
        }
    }

    private static function assignment(\context $context): int {
        $cm = ($context instanceof \context_module) ? get_coursemodule_from_id('assign', $context->instanceid) : false;
        return $cm ? (int)$cm->instance : 0;
    }

    /** @return \stdClass[] corrections de ce devoir, pour ces utilisateurs ou pour tous (null) */
    private static function runs(\context $context, ?array $userids = null): array {
        global $DB;
        $assignid = self::assignment($context);
        if (!$assignid || $userids === array()) {
            return array();
        }
        $where  = 'assignment = :assignment';
        $params = array('assignment' => $assignid);
        if ($userids !== null) {
            list($in, $inparams) = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
            $where  .= ' AND userid ' . $in;
            $params += $inparams;
        }
        return $DB->get_records_select(review::RUN, $where, $params);
    }
}

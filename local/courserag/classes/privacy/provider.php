<?php
namespace local_courserag\privacy;
defined('MOODLE_INTERNAL') || die();
class provider implements \core_privacy\local\metadata\provider,
        \core_privacy\local\request\plugin\provider, \core_privacy\local\request\core_userlist_provider {
    public static function get_metadata(\core_privacy\local\metadata\collection $collection): \core_privacy\local\metadata\collection {
        $collection->add_external_location_link('rag', ['query' => 'privacy:metadata:rag:query',
            'content' => 'privacy:metadata:rag:content'], 'privacy:metadata:rag');
        return $collection;
    }
    public static function get_contexts_for_userid(int $userid): \core_privacy\local\request\contextlist {
        return new \core_privacy\local\request\contextlist();
    }
    public static function get_users_in_context(\core_privacy\local\request\userlist $userlist) {}
    public static function export_user_data(\core_privacy\local\request\approved_contextlist $contextlist) {}
    public static function delete_data_for_all_users_in_context(\context $context) {}
    public static function delete_data_for_user(\core_privacy\local\request\approved_contextlist $contextlist) {}
    public static function delete_data_for_users(\core_privacy\local\request\approved_userlist $userlist) {}
}

<?php
defined('MOODLE_INTERNAL') || die();
class restore_local_courserag_plugin extends restore_local_plugin {
    protected $pending = [];
    protected function define_course_plugin_structure() {
        return [new restore_path_element('local_courserag_course', $this->get_pathfor('/courserag_course'))];
    }
    protected function define_module_plugin_structure() {
        return [new restore_path_element('local_courserag_policy', $this->get_pathfor('/courserag_policy'))];
    }
    public function process_local_courserag_course($data) {
        global $DB;
        $courseid = (int)$this->task->get_courseid();
        if (!$DB->record_exists('local_courserag_course', ['courseid' => $courseid])) {
            // Opt-in remains off until the teacher reviews the newly restored course.
            $DB->insert_record('local_courserag_course', (object)['courseid' => $courseid, 'enabled' => 0, 'lastsync' => 0]);
        }
    }
    public function process_local_courserag_policy($data) {
        global $DB;
        $data = (object)$data;
        $cmid = (int)$this->task->get_moduleid();
        if ($DB->record_exists('local_courserag_policy', ['cmid' => $cmid])) {
            return;
        }
        $mode = in_array($data->mode ?? '', ['inherit', 'off', 'selected'], true) ? $data->mode : 'off';
        $id = $DB->insert_record('local_courserag_policy', (object)['cmid' => $cmid,
            'courseid' => (int)$this->task->get_courseid(), 'excluded' => (int)!empty($data->excluded),
            'mode' => $mode, 'selection' => '[]']);
        // Defer cross-module mappings until the entire restore has completed.
        $this->pending[$id] = json_decode($data->selection ?? '[]', true) ?: [];
    }
    public function after_restore_course() {
        \local_courserag\manager::schedule((int)$this->task->get_courseid());
    }
    public function after_restore_module() {
        global $DB;
        foreach ($this->pending as $policyid => $selection) {
            $ids = [];
            foreach ($selection as $oldid) {
                $newid = (int)$this->get_mappingid('course_module', (int)$oldid, 0);
                if ($newid && $DB->record_exists('course_modules', ['id' => $newid,
                        'course' => (int)$this->task->get_courseid()])) {
                    $ids[] = $newid;
                }
            }
            $DB->set_field('local_courserag_policy', 'selection', json_encode($ids), ['id' => $policyid]);
        }
        \local_courserag\manager::schedule((int)$this->task->get_courseid());
    }
}

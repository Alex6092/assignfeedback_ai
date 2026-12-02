<?php
defined('MOODLE_INTERNAL') || die();
class backup_local_courserag_plugin extends backup_local_plugin {
    protected function define_course_plugin_structure() {
        $plugin = $this->get_plugin_element();
        $wrapper = new backup_nested_element($this->get_recommended_name());
        $config = new backup_nested_element('courserag_course', ['id'], ['enabled']);
        $plugin->add_child($wrapper);
        $wrapper->add_child($config);
        $config->set_source_table('local_courserag_course', ['courseid' => backup::VAR_COURSEID]);
        return $plugin;
    }

    protected function define_module_plugin_structure() {
        $plugin = $this->get_plugin_element();
        $wrapper = new backup_nested_element($this->get_recommended_name());
        $policy = new backup_nested_element('courserag_policy', ['id'], ['excluded', 'mode', 'selection']);
        $plugin->add_child($wrapper);
        $wrapper->add_child($policy);
        $policy->set_source_table('local_courserag_policy', ['cmid' => backup::VAR_MODID]);
        return $plugin;
    }
}

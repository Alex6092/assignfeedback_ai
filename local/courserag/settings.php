<?php
defined('MOODLE_INTERNAL') || die();
if ($hassiteconfig) {
    $settings = new admin_settingpage('local_courserag', get_string('pluginname', 'local_courserag'));
    $settings->add(new admin_setting_configcheckbox('local_courserag/enabled',
        get_string('enabled', 'local_courserag'), get_string('enabled_help', 'local_courserag'), 0));
    $settings->add(new admin_setting_configtext('local_courserag/serviceurl',
        get_string('serviceurl', 'local_courserag'), get_string('credentials', 'local_courserag'), '', PARAM_URL));
    $ADMIN->add('localplugins', $settings);
}

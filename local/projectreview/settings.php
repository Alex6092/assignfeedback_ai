<?php
defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_projectreview', get_string('pluginname', 'local_projectreview'));
    $ADMIN->add('localplugins', $settings);
    if ($ADMIN->fulltree) {
        $settings->add(new \local_aifeedback\admin\encrypted_password('local_projectreview/githubtoken',
            get_string('githubtoken', 'local_projectreview'), get_string('githubtoken_desc', 'local_projectreview'), ''));
        foreach (array('opinions' => 2, 'lanes' => 2, 'maxparallel' => 1, 'maxturns' => 8, 'contexttokens' => 60000) as $name => $default) {
            $settings->add(new admin_setting_configtext('local_projectreview/' . $name, get_string($name, 'local_projectreview'),
                get_string($name . '_desc', 'local_projectreview'), $default, PARAM_INT));
        }
        $modes = array(\local_projectreview\checker::DOUBT => 'doubt', \local_projectreview\checker::ALWAYS => 'always',
            \local_projectreview\checker::NEVER => 'never');
        $settings->add(new admin_setting_configselect('local_projectreview/factcheck', get_string('factcheck', 'local_projectreview'),
            get_string('factcheck_desc', 'local_projectreview'), \local_projectreview\checker::DOUBT, array_map(function($mode) {
                return get_string('factcheck_' . $mode, 'local_projectreview');
            }, $modes)));
        // Le nom « questions » est celui du réglage ; « asking » celui de son libellé, déjà pris par la page.
        $settings->add(new admin_setting_configcheckbox('local_projectreview/questions', get_string('asking', 'local_projectreview'),
            get_string('asking_desc', 'local_projectreview'), 1));
        foreach (array('questionsample' => 3, 'questionhours' => 24) as $name => $default) {
            $settings->add(new admin_setting_configtext('local_projectreview/' . $name, get_string($name, 'local_projectreview'),
                get_string($name . '_desc', 'local_projectreview'), $default, PARAM_INT));
        }
        $settings->add(new admin_setting_configcheckbox('local_projectreview/thinking', get_string('thinking', 'local_projectreview'),
            get_string('thinking_desc', 'local_projectreview'), 0));
        $settings->add(new admin_setting_configtext('local_projectreview/keepdays', get_string('keepdays', 'local_projectreview'),
            get_string('keepdays_desc', 'local_projectreview'), 0, PARAM_INT));
    }
}

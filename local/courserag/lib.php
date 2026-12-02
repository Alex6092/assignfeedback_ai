<?php
defined('MOODLE_INTERNAL') || die();

function local_courserag_extend_navigation_course(navigation_node $navigation, stdClass $course,
        context_course $context) {
    if (has_capability('local/courserag:manage', $context)) {
        $navigation->add(get_string('pluginname', 'local_courserag'),
            new moodle_url('/local/courserag/manage.php', ['courseid' => $course->id]),
            navigation_node::TYPE_SETTING, null, 'localcourserag');
    }
}

function local_courserag_coursemodule_standard_elements($formwrapper, $mform) {
    $current = $formwrapper->get_current();
    $modname = $current->modulename ?? '';
    if (!in_array($modname, array_merge(\local_courserag\catalog::MODS, ['assign']), true)
            || !has_capability('local/courserag:manage', $formwrapper->get_context())) {
        return;
    }
    $cm = $formwrapper->get_coursemodule();
    $policy = \local_courserag\manager::policy($cm ? (int)$cm->id : 0);
    $mform->addElement('header', 'courseragheader', get_string('pluginname', 'local_courserag'));
    if ($modname !== 'assign') {
        $mform->addElement('advcheckbox', 'courseragexcluded', get_string('exclude', 'local_courserag'));
        $mform->setDefault('courseragexcluded', $policy->excluded);
        return;
    }
    $mform->addElement('select', 'courseragmode', get_string('mode', 'local_courserag'), [
        'inherit' => get_string('inherit', 'local_courserag'), 'off' => get_string('off', 'local_courserag'),
        'selected' => get_string('selected', 'local_courserag')]);
    $mform->setDefault('courseragmode', $policy->mode);
    $options = [];
    $courseid = (int)($cm->course ?? $current->course ?? 0);
    if ($courseid) {
        foreach (get_fast_modinfo($courseid)->get_cms() as $source) {
            if (in_array($source->modname, \local_courserag\catalog::MODS, true)) {
                $options[$source->id] = format_string($source->name);
            }
        }
    }
    $mform->addElement('autocomplete', 'courseragselection', get_string('selection', 'local_courserag'),
        $options, ['multiple' => true]);
    $mform->setDefault('courseragselection', json_decode($policy->selection ?? '[]', true) ?: []);
    $mform->hideIf('courseragselection', 'courseragmode', 'neq', 'selected');
}

function local_courserag_coursemodule_edit_post_actions($moduleinfo, $course) {
    global $DB;
    if (!isset($moduleinfo->courseragmode) && !isset($moduleinfo->courseragexcluded)) {
        return $moduleinfo;
    }
    require_capability('local/courserag:manage', context_course::instance($course->id));
    $row = \local_courserag\manager::policy((int)$moduleinfo->coursemodule);
    $row->courseid = (int)$course->id;
    if (isset($moduleinfo->courseragexcluded)) {
        $row->excluded = (int)!empty($moduleinfo->courseragexcluded);
    }
    if (isset($moduleinfo->courseragmode)) {
        $row->mode = in_array($moduleinfo->courseragmode, ['inherit', 'off', 'selected'], true)
            ? $moduleinfo->courseragmode : 'off';
        $ids = [];
        foreach (get_fast_modinfo($course->id)->get_cms() as $cm) {
            if (in_array($cm->modname, \local_courserag\catalog::MODS, true)
                    && in_array((int)$cm->id, array_map('intval', (array)($moduleinfo->courseragselection ?? [])), true)) {
                $ids[] = (int)$cm->id;
            }
        }
        $row->selection = json_encode($ids);
    }
    if (!empty($row->id)) {
        $DB->update_record('local_courserag_policy', $row);
    } else {
        $DB->insert_record('local_courserag_policy', $row);
    }
    \local_courserag\manager::schedule((int)$course->id);
    return $moduleinfo;
}

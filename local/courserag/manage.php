<?php
require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/formslib.php');

$courseid = required_param('courseid', PARAM_INT);
$course = get_course($courseid);
require_login($course);
$context = context_course::instance($courseid);
require_capability('local/courserag:manage', $context);
$url = new moodle_url('/local/courserag/manage.php', ['courseid' => $courseid]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('pluginname', 'local_courserag'));
$PAGE->set_heading($course->fullname);

class local_courserag_course_form extends moodleform {
    public function definition() {
        $m = $this->_form;
        $m->addElement('hidden', 'courseid', $this->_customdata['courseid']);
        $m->setType('courseid', PARAM_INT);
        $m->addElement('advcheckbox', 'enabled', get_string('enabled', 'local_courserag'));
        $m->addElement('advcheckbox', 'reindex', get_string('reindex', 'local_courserag'));
        $this->add_action_buttons(false, get_string('save', 'local_courserag'));
    }
}
$row = $DB->get_record('local_courserag_course', ['courseid' => $courseid])
    ?: (object)['courseid' => $courseid, 'enabled' => 0, 'lastsync' => 0];
$form = new local_courserag_course_form($url, ['courseid' => $courseid]);
$form->set_data($row);
if ($data = $form->get_data()) {
    require_sesskey();
    $row->enabled = (int)!empty($data->enabled);
    if (!empty($row->id)) {
        $DB->update_record('local_courserag_course', $row);
    } else {
        $row->id = $DB->insert_record('local_courserag_course', $row);
    }
    if (!empty($data->reindex)) {
        $lock = \core\lock\lock_config::get_lock_factory('local_courserag')->get_lock('course_' . $courseid, 5);
        if (!$lock) {
            throw new moodle_exception('locktimeout', 'error');
        }
        try {
            $DB->execute("UPDATE {local_courserag_source} SET revision=revision+1, status='pending', jobid=0,
                error='', attempts=0, nextretry=0 WHERE courseid=?", [$courseid]);
        } finally {
            $lock->release();
        }
    }
    \local_courserag\manager::schedule($courseid);
    redirect($url);
}
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('pluginname', 'local_courserag'));
echo html_writer::tag('p', get_string('scope', 'local_courserag'));
if (!get_config('local_courserag', 'enabled')) {
    echo $OUTPUT->notification(get_string('siteoff', 'local_courserag'), 'warning');
}
if (get_config('local_aichat', 'promptonly')) {
    echo $OUTPUT->notification(get_string('promptonly', 'local_courserag'), 'warning');
}
$form->display();
echo html_writer::tag('p', get_string('lastsync', 'local_courserag', $row->lastsync ? userdate($row->lastsync) : '—'));
$table = new html_table();
$table->head = [get_string('name'), get_string('status', 'local_courserag'), get_string('error')];
$represented = [];
foreach ($DB->get_records('local_courserag_source', ['courseid' => $courseid], 'cmid,id') as $source) {
    $represented[$source->cmid] = true;
    $table->data[] = [s($source->title), get_string($source->status, 'local_courserag'), s($source->error)];
}
foreach (get_fast_modinfo($course)->get_cms() as $cm) {
    if (in_array($cm->modname, \local_courserag\catalog::MODS, true) && !isset($represented[$cm->id])) {
        $table->data[] = [format_string($cm->name), get_string('unsupported', 'local_courserag'), ''];
    }
}
echo html_writer::table($table);
echo $OUTPUT->footer();

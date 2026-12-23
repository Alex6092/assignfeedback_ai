<?php
// Questions de l'agent sur le barème d'un devoir : répondre, en discuter, revenir sur une réponse.
require('../../config.php');
require_once($CFG->dirroot . '/mod/assign/locallib.php');

use local_projectreview\harmony;
use local_projectreview\questions;
use local_projectreview\review;

$id = required_param('id', PARAM_INT); // Module du devoir.
list($course, $cm) = get_course_and_cm_from_cmid($id, 'assign');
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/assign:grade', $context);
require_capability('assignfeedback/ai:generate', $context);

$assignid = (int)$cm->instance;
$url      = questions::url((int)$cm->id);
$PAGE->set_url($url);
$PAGE->set_context($context);

if (optional_param('again', 0, PARAM_BOOL) && data_submitted() && confirm_sesskey()) {
    questions::check($assignid, true);
    redirect($url);
}

$string = function($name, $a = null) {
    return get_string($name, 'local_projectreview', $a);
};
$name = format_string($cm->name, true, array('context' => $context));
$PAGE->set_title($string('questions') . ' : ' . $name);
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_pagelayout('incourse');
$PAGE->activityheader->disable();

$ask  = questions::row($assignid);
$rows = $DB->get_records(questions::QUESTION, array('assignment' => $assignid), 'id');
$data = array();
foreach ($rows as $row) {
    $by = '';
    if ($row->source === questions::TEACHER) {
        $user = core_user::get_user($row->userid);
        $by   = $string('answeredby', (object)array('name' => $user ? fullname($user) : '?', 'date' => userdate($row->timeanswered)));
    } else if ($row->source === questions::AUTO) {
        $by = $string('answereddefault', userdate($row->timeanswered));
    } else if ($row->source === questions::IGNORED) {
        $by = $string('answeredignored');
    }
    $data[] = array('id' => (int)$row->id, 'criterion' => $row->label, 'question' => $row->question, 'context' => (string)$row->context,
        'options' => json_decode($row->options, true), 'answer' => (string)$row->answer, 'open' => $row->source === '', 'by' => $by,
        'thread' => (array)json_decode((string)$row->thread, true));
}
$open    = count(questions::open($assignid));
$waiting = $DB->count_records_select(review::RUN, 'assignment = ? AND status = ? AND harmony = ?',
    array($assignid, review::DONE, harmony::WAITING));

if ($data) {
    $labels = array();
    foreach (array('recommended', 'rule', 'rule_desc', 'validate', 'dismiss', 'modify', 'usethis', 'send', 'talkplaceholder', 'you', 'agent',
            'thinkingnow', 'allanswered', 'criterion', 'proposals', 'discuss', 'norule') as $label) {
        $labels[$label] = $string('q_' . $label);
    }
    $PAGE->requires->js_amd_inline('require(["core/ajax", "core/notification"], function(Ajax, Notification) {'
        . 'var DATA = ' . json_encode(array('questions' => $data, 'labels' => $labels), JSON_HEX_TAG | JSON_HEX_AMP) . ";\n"
        . file_get_contents(__DIR__ . '/questions.js') . '});');
}

echo $OUTPUT->header();
echo $OUTPUT->heading($string('questions') . ' : ' . $name);
echo html_writer::tag('p', html_writer::link(new moodle_url('/mod/assign/feedback/ai/manage.php', array('id' => $cm->id)), $string('q_back')));
if ($ask->status === questions::WRITING) {
    echo html_writer::div($string('questions_writing'), 'alert alert-info');
} else if ($open) {
    echo html_writer::div($string('q_intro', (object)array('open' => $open, 'waiting' => $waiting))
        . ($ask->deadline ? ' ' . $string('q_deadline', userdate($ask->deadline)) : ''), 'alert alert-info', array('id' => 'projectreview-state'));
} else {
    echo html_writer::div($string($data ? 'q_done' : 'q_none'), 'alert alert-info', array('id' => 'projectreview-state'));
}
echo html_writer::div('', 'projectreview-questions', array('id' => 'projectreview-questions', 'aria-live' => 'polite'));
echo html_writer::tag('noscript', $string('q_nojs'));
if ($ask->status === '' && !$open && $DB->record_exists(review::RUN, array('assignment' => $assignid, 'status' => review::DONE))) {
    echo $OUTPUT->single_button(new moodle_url($url, array('again' => 1)), $string('q_again'), 'post');
    echo html_writer::div($string('q_again_desc'), 'small text-muted');
}
echo $OUTPUT->footer();

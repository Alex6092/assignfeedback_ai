<?php
// Dossier de l'agent pour une copie : preuves, fiches, faits. Réservé aux enseignants du devoir.
require('../../config.php');
require_once($CFG->dirroot . '/mod/assign/locallib.php');

use local_projectreview\dossier;
use local_projectreview\review;

$id   = required_param('id', PARAM_INT); // Ligne assignfeedback_ai_grade.
$file = optional_param('file', '', PARAM_RAW);
$line = optional_param('line', 0, PARAM_INT);

$run = $DB->get_record(review::RUN, array('feedbackid' => $id), '*', MUST_EXIST);
list($course, $cm) = get_course_and_cm_from_instance($run->assignment, 'assign');
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/assign:grade', $context);
$assign = review::assign($run);
// Groupes séparés : can_view_submission() ne les regarde pas.
if (!$assign->can_view_submission($run->userid) || !groups_user_groups_visible($course, (int)$run->userid, $cm)) {
    throw new required_capability_exception($context, 'mod/assign:viewgrades', 'nopermission', '');
}
$canrestart = has_capability('assignfeedback/ai:generate', $context);

$url = new moodle_url('/local/projectreview/view.php', array('id' => $id));
$PAGE->set_url($url);
$PAGE->set_context($context);

if (optional_param('restart', 0, PARAM_BOOL) && data_submitted() && confirm_sesskey()) {
    require_capability('assignfeedback/ai:generate', $context);
    $fb = $DB->get_record('assignfeedback_ai_grade', array('id' => $id), '*', MUST_EXIST);
    assign_feedback_ai::enqueue_for_grade((int)$fb->assignment, (int)$fb->userid, (int)$fb->grade, true, true);
    redirect($url, get_string('restarted', 'local_projectreview'));
}

$blind = $assign->is_blind_marking();
$name  = $blind ? get_string('participant', 'assign') . ' ' . $assign->get_uniqueid_for_user($run->userid)
    : fullname(core_user::get_user($run->userid, '*', MUST_EXIST));
$title = get_string('dossiertitle', 'local_projectreview', $name);
$PAGE->set_title($title);
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_pagelayout('incourse');
$PAGE->activityheader->disable();

$dossier = new dossier($run, $blind);
echo $OUTPUT->header();
if ($file !== '') {
    echo $OUTPUT->heading(s($file));
    echo html_writer::tag('p', html_writer::link($url, get_string('backtodossier', 'local_projectreview')));
    echo $dossier->file($file, $line);
} else {
    echo $OUTPUT->heading(s($title));
    echo html_writer::tag('p', html_writer::link(new moodle_url('/mod/assign/view.php', array('id' => $cm->id,
        'action' => 'grader') + ($blind ? array('blindid' => $assign->get_uniqueid_for_user($run->userid))
        : array('userid' => $run->userid))), get_string('opengrader', 'local_projectreview')));
    echo $dossier->render();
    if ($canrestart) {
        echo $OUTPUT->single_button(new moodle_url($url, array('restart' => 1)), get_string('restart', 'local_projectreview'), 'post');
        echo html_writer::div(get_string('restart_desc', 'local_projectreview'), 'small text-muted');
    }
}
echo $OUTPUT->footer();

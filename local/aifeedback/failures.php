<?php
/**
 * Corrections IA en échec ou bloquées, tous devoirs et tests confondus, avec
 * relance groupée. Chacun n'y voit que les activités qu'il peut noter.
 *
 * @package local_aifeedback
 */

require_once(__DIR__ . '/../../config.php');

use local_aifeedback\failures;

$courseid = optional_param('courseid', 0, PARAM_INT);

if ($courseid) {
    $course  = get_course($courseid);
    require_login($course);
    $context = context_course::instance($course->id);
    $heading = format_string($course->fullname);
} else {
    require_login(null, false);
    $context = context_system::instance();
    $heading = get_string('failures_page', 'local_aifeedback');
}
if (isguestuser()) {
    throw new moodle_exception('noguest');
}

$pageurl = new moodle_url('/local/aifeedback/failures.php', $courseid ? array('courseid' => $courseid) : array());
$PAGE->set_context($context);
$PAGE->set_url($pageurl);
$PAGE->set_pagelayout($courseid ? 'incourse' : 'standard');
$PAGE->set_title(get_string('failures_page', 'local_aifeedback'));
$PAGE->set_heading($heading);

// === Relance (POST avec sesskey) ===
if (data_submitted() && confirm_sesskey()) {
    core_php_time_limit::raise(300);
    list($queued, $refused) = failures::requeue(optional_param_array('rows', array(), PARAM_RAW), $courseid);
    if ($refused) {
        redirect($pageurl, get_string('failures_partial', 'local_aifeedback',
            (object)array('queued' => $queued, 'refused' => $refused)), null, \core\output\notification::NOTIFY_WARNING);
    }
    redirect($pageurl, get_string($queued ? 'regrade_queued' : 'failures_noselection', 'local_aifeedback', $queued), null,
        $queued ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING);
}

// === Liste (GET) ===
$rows = failures::find($courseid);

echo $OUTPUT->header();

if ($courseid) {
    echo $OUTPUT->heading(get_string('failures_page', 'local_aifeedback'));
    echo html_writer::tag('p', html_writer::link(new moodle_url('/local/aifeedback/failures.php'),
        get_string('failures_allcourses', 'local_aifeedback')));
}
if (!$rows) {
    echo $OUTPUT->notification(get_string('failures_none', 'local_aifeedback'), 'success', false);
    echo $OUTPUT->footer();
    exit;
}

// Relancer sans serveur disponible ne ferait que remettre les copies en attente.
$unavailable = failures::unavailable_models();
if ($unavailable === null) {
    echo $OUTPUT->notification(get_string('failures_lbdown', 'local_aifeedback'), 'error', false);
} else if ($unavailable) {
    echo $OUTPUT->notification(get_string('failures_noworker', 'local_aifeedback', s(implode(', ', $unavailable))),
        'error', false);
}
echo html_writer::tag('p', get_string('failures_intro', 'local_aifeedback'));

// Cochées d'office : les corrections en échec qu'aucun enseignant n'a notées.
$preselected = array_filter($rows, function($row) {
    return $row->status === 'failed' && !$row->graded;
});

$table = new html_table();
$table->attributes['class'] = 'generaltable';
$table->head = array(
    $OUTPUT->render(new \core\output\checkbox_toggleall('aifailures', true, array(
        'id' => 'local_aifeedback_failures_all', 'name' => 'all', 'value' => 1,
        'checked' => count($preselected) === count($rows),
        'label' => get_string('selectall'), 'labelclasses' => 'visually-hidden sr-only',
    ))),
    get_string('failures_work', 'local_aifeedback'),
    get_string('failures_student', 'local_aifeedback'),
    get_string('failures_cause', 'local_aifeedback'),
    get_string('servers_col_since', 'local_aifeedback'),
);

foreach ($rows as $key => $row) {
    $activity = format_string($row->activity, true, array('context' => context_module::instance($row->cmid)));
    $work = html_writer::link($row->url, $activity);
    if ($row->item !== '') {
        $work .= html_writer::div(s($row->item), 'small');
    }
    if (!$courseid) {
        $work .= html_writer::div(format_string($row->course, true,
            array('context' => context_course::instance($row->courseid))), 'small text-muted');
    }

    $failed = ($row->status === 'failed');
    $cause  = failures::cause($row->error);
    $text   = html_writer::span(get_string($failed ? 'regrade_failed' : 'failures_waiting', 'local_aifeedback'),
        'badge ' . ($failed ? 'badge-danger bg-danger' : 'badge-warning bg-warning text-dark') . ' mr-1 me-1');
    $text  .= s(($cause !== '') ? get_string('failures_cause_' . $cause, 'local_aifeedback')
        : (($row->error !== '') ? shorten_text($row->error, 160) : ''));
    if ($row->graded) {
        $text .= html_writer::div(get_string('failures_graded', 'local_aifeedback'), 'small text-danger');
    }
    if ($cause !== '' || core_text::strlen($row->error) > 160) {
        $text .= html_writer::tag('details', html_writer::tag('summary', get_string('failures_details', 'local_aifeedback'))
            . s($row->error), array('class' => 'small text-muted'));
    }

    $table->data[] = array(
        $OUTPUT->render(new \core\output\checkbox_toggleall('aifailures', false, array(
            'id' => 'local_aifeedback_failures_' . str_replace(':', '_', $key), 'name' => 'rows[]', 'value' => $key,
            'checked' => isset($preselected[$key]),
            'label' => get_string('failures_select', 'local_aifeedback',
                (object)array('student' => $row->student, 'activity' => $row->activity)),
            'labelclasses' => 'visually-hidden sr-only',
        ))),
        $work,
        s($row->student),
        $text,
        userdate($row->since, get_string('strftimedatetimeshort', 'langconfig')),
    );
}

echo html_writer::start_tag('form', array('action' => $pageurl->out(false), 'method' => 'post'));
echo html_writer::empty_tag('input', array('type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()));
echo html_writer::table($table);
echo html_writer::empty_tag('input', array('type' => 'submit', 'class' => 'btn btn-primary',
    'value' => get_string('failures_submit', 'local_aifeedback')));
echo html_writer::end_tag('form');

echo $OUTPUT->footer();

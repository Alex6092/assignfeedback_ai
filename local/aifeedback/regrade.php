<?php
/**
 * Relance la correction IA des questions d'un test, pour toutes les copies
 * déjà rendues (après un correctif du correcteur, une modification du corrigé
 * attendu ou du prompt, une panne du serveur IA…). Réservé aux utilisateurs
 * ayant le droit de noter le test.
 *
 * Workflow :
 *   - GET  ?cmid=X                      → choix des questions et des copies
 *   - POST cmid, slots[], scope, sesskey → remise en file, retour à la page
 *
 * Seules les copies qui ont déjà une ligne de correction IA sont relancées :
 * celles écartées par le plafond de corrections par élève le restent.
 */

require_once(__DIR__ . '/../../config.php');

$cmid = required_param('cmid', PARAM_INT);

$cm     = get_coursemodule_from_id('quiz', $cmid, 0, false, MUST_EXIST);
$course = get_course($cm->course);
require_login($course, false, $cm);
$context = \context_module::instance($cm->id);
require_capability('mod/quiz:grade', $context);

$pageurl = new moodle_url('/local/aifeedback/regrade.php', array('cmid' => $cm->id));
$PAGE->set_url($pageurl);
$PAGE->set_title(get_string('regrade_pagetitle', 'local_aifeedback'));
$PAGE->set_heading($course->fullname);

// Lignes de correction IA de ce test, avec la position de la question.
$rows = $DB->get_records_sql("
    SELECT g.id, g.component, g.questionid, g.userid, g.status, qa.slot
      FROM {local_aifeedback_qgrading} g
      JOIN {question_attempts} qa ON qa.id = g.questionattemptid
      JOIN {quiz_attempts} qza ON qza.uniqueid = qa.questionusageid
     WHERE qza.quiz = :quizid
  ORDER BY qa.slot, g.id", array('quizid' => (int)$cm->instance));

// Groupes séparés : seulement les élèves que l'enseignant peut noter.
$cminfo  = get_fast_modinfo($course)->get_cm($cm->id);
$visible = array();
$rows = array_filter($rows, function($r) use ($course, $cminfo, &$visible) {
    if (!isset($visible[$r->userid])) {
        $visible[$r->userid] = groups_user_groups_visible($course, (int)$r->userid, $cminfo);
    }
    return $visible[$r->userid];
});

// Regroupement par position dans le test (une question aléatoire ou modifiée
// peut avoir plusieurs versions, donc plusieurs questionid, à la même place).
$slots = array();
foreach ($rows as $r) {
    $slot = (int)$r->slot;
    if (!isset($slots[$slot])) {
        $slots[$slot] = (object)array(
            'questionids' => array(),
            'counts'      => array('generated' => 0, 'kept' => 0, 'failed' => 0, 'pending' => 0),
        );
    }
    $slots[$slot]->questionids[(int)$r->questionid] = true;
    $status = isset($slots[$slot]->counts[$r->status]) ? $r->status : 'pending';
    $slots[$slot]->counts[$status]++;
}

// === Exécution (POST avec sesskey) ===
if (data_submitted() && confirm_sesskey()) {
    $chosen = optional_param_array('slots', array(), PARAM_INT);
    $scope  = optional_param('scope', 'all', PARAM_ALPHA);
    $replace = (bool)optional_param('replace', 0, PARAM_BOOL);
    if (empty($chosen)) {
        redirect($pageurl, get_string('regrade_noselection', 'local_aifeedback'), null,
            \core\output\notification::NOTIFY_WARNING);
    }
    $chosen = array_flip(array_map('intval', $chosen));

    $count = 0;
    $kept  = 0;
    foreach ($rows as $r) {
        if (!isset($chosen[(int)$r->slot])) {
            continue;
        }
        if ($scope === 'failed' && $r->status !== 'failed') {
            continue;
        }
        $row = $DB->get_record('local_aifeedback_qgrading', array('id' => (int)$r->id));
        if ($row && \local_aifeedback\quiz_grader::requeue($row, $replace)) {
            $count++;
        } else {
            $kept++;
        }
    }

    redirect($pageurl, get_string('regrade_queued', 'local_aifeedback', $count)
        . ($kept ? ' ' . get_string('regrade_keptcount', 'local_aifeedback', $kept) : ''), null,
        \core\output\notification::NOTIFY_SUCCESS);
}

// === Page de choix (GET) ===
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('regrade_pagetitle', 'local_aifeedback'));

$backurl = new moodle_url('/mod/quiz/report.php', array('id' => $cm->id, 'mode' => 'overview'));

if (empty($slots)) {
    echo $OUTPUT->notification(get_string('regrade_none', 'local_aifeedback'), 'info');
    echo $OUTPUT->single_button($backurl, get_string('back'), 'get');
    echo $OUTPUT->footer();
    exit;
}

echo html_writer::div(get_string('regrade_intro', 'local_aifeedback'), 'alert alert-info');
echo html_writer::div(get_string('regrade_warning', 'local_aifeedback'), 'alert alert-warning');

// Noms des questions (toutes versions confondues).
$qids = array();
foreach ($slots as $s) {
    $qids = array_merge($qids, array_keys($s->questionids));
}
$names = $DB->get_records_list('question', 'id', array_unique($qids), '', 'id, name');

echo html_writer::start_tag('form', array('action' => $pageurl->out(false), 'method' => 'post'));
echo html_writer::empty_tag('input', array('type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()));
echo html_writer::empty_tag('input', array('type' => 'hidden', 'name' => 'cmid', 'value' => (int)$cm->id));

$table = new html_table();
$table->attributes['class'] = 'generaltable';
$table->head = array(
    '',
    get_string('regrade_question', 'local_aifeedback'),
    get_string('regrade_generated', 'local_aifeedback'),
    get_string('regrade_kept', 'local_aifeedback'),
    get_string('regrade_failed', 'local_aifeedback'),
    get_string('regrade_pending', 'local_aifeedback'),
);
$single = count($slots) === 1;
foreach ($slots as $slot => $s) {
    $id = 'local_aifeedback_regrade_slot' . $slot;
    $checkbox = html_writer::empty_tag('input', array(
        'type' => 'checkbox', 'name' => 'slots[]', 'value' => $slot, 'id' => $id,
    ) + ($single ? array('checked' => 'checked') : array()));
    $qnames = array();
    foreach (array_keys($s->questionids) as $qid) {
        if (isset($names[$qid])) {
            $qnames[$names[$qid]->name] = true;
        }
    }
    $label = html_writer::tag('strong', get_string('regrade_slot', 'local_aifeedback', $slot));
    if ($qnames) {
        $label .= ' — ' . s(implode(' / ', array_keys($qnames)));
    }
    $table->data[] = array(
        $checkbox,
        html_writer::tag('label', $label, array('for' => $id)),
        $s->counts['generated'],
        $s->counts['kept'],
        $s->counts['failed'],
        $s->counts['pending'],
    );
}
echo html_writer::table($table);

// Copies concernées : toutes, ou seulement les corrections en échec.
echo html_writer::tag('p', html_writer::tag('strong', get_string('regrade_scope', 'local_aifeedback')), array('class' => 'mb-1'));
foreach (array('all', 'failed') as $scope) {
    $id = 'local_aifeedback_regrade_scope_' . $scope;
    echo html_writer::div(
        html_writer::empty_tag('input', array(
            'type' => 'radio', 'name' => 'scope', 'value' => $scope, 'id' => $id,
            'class' => 'form-check-input',
        ) + ($scope === 'all' ? array('checked' => 'checked') : array())) .
        html_writer::tag('label', get_string('regrade_scope_' . $scope, 'local_aifeedback'),
            array('for' => $id, 'class' => 'form-check-label')),
        'form-check');
}

echo html_writer::div(
    html_writer::empty_tag('input', array('type' => 'checkbox', 'name' => 'replace', 'value' => 1,
        'id' => 'local_aifeedback_regrade_replace', 'class' => 'form-check-input')) .
    html_writer::tag('label', get_string('regrade_replace', 'local_aifeedback'),
        array('for' => 'local_aifeedback_regrade_replace', 'class' => 'form-check-label')), 'form-check mt-2');

echo html_writer::start_div('mt-3');
echo html_writer::empty_tag('input', array(
    'type'  => 'submit',
    'class' => 'btn btn-primary',
    'value' => get_string('regrade_submit', 'local_aifeedback'),
));
echo ' ';
echo html_writer::link($backurl, get_string('cancel'), array('class' => 'btn btn-secondary'));
echo html_writer::end_div();
echo html_writer::end_tag('form');

echo $OUTPUT->footer();

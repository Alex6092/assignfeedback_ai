<?php
defined('MOODLE_INTERNAL') || true;

require_once(dirname(dirname(dirname(dirname(dirname(__FILE__))))).'/config.php');
require_once($CFG->dirroot . '/mod/assign/locallib.php');
require_once(dirname(__FILE__) . '/locallib.php');

$cmid   = required_param('id', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHANUMEXT);

list($course, $cm) = get_course_and_cm_from_cmid($cmid, 'assign');
require_login($course, false, $cm);

$context = context_module::instance($cm->id);
// Mêmes droits que la page « Corrections IA en échec » : relancer une correction, c'est noter.
require_all_capabilities(array('mod/assign:grade', 'assignfeedback/ai:generate'), $context);

$assign   = new assign($context, $cm, $course);
$assignid = (int)$assign->get_instance()->id;

// Copies remises, limitées aux groupes que cet enseignant peut voir : la page
// et ses actions ne portent que sur elles.
$copies = array_filter(assign_feedback_ai::submitted_copies($assign), function($copy) use ($course, $cm) {
    return groups_user_groups_visible($course, $copy->userid, $cm);
});
// Lignes de correction visibles, avec leur tentative (sans les preuves VM, volumineuses).
$fbrows = array_filter($DB->get_records_sql('SELECT fb.id, fb.assignment, fb.grade, fb.userid, fb.status, fb.attempts,
               fb.error_message, fb.timemodified, fb.vmstatus, fb.leadrow, fb.notbefore, g.attemptnumber
          FROM {' . assign_feedback_ai::TABLE_GRADE . '} fb JOIN {assign_grades} g ON g.id = fb.grade
         WHERE fb.assignment = ? ORDER BY fb.id', array($assignid)), function($row) use ($course, $cm) {
    return groups_user_groups_visible($course, (int)$row->userid, $cm);
});
$rowof = array();
foreach ($fbrows as $row) {
    $rowof[$row->userid . '/' . $row->attemptnumber] = $row;
}
// L'harmonisation concerne toute la classe : elle demande de la voir en entier.
$wholeclass = groups_get_activity_groupmode($cm, $course) != SEPARATEGROUPS
    || has_capability('moodle/site:accessallgroups', $context);

$pageurl = new moodle_url('/mod/assign/feedback/ai/manage.php', array('id' => $cmid));
$PAGE->set_url($pageurl);
$PAGE->set_context($context);
$PAGE->set_title(get_string('managepagetitle', 'assignfeedback_ai'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_pagelayout('incourse');

// =========================================================
//  ACTIONS
// =========================================================

if ($action !== '') {
    require_sesskey();

    $count = 0;
    // Remise de groupe : relancer un membre relance tout le groupe, donc une seule fois.
    $done    = array();
    $requeue = function($row, $recollect = false) use (&$done, &$count) {
        $lead = (int)$row->leadrow ?: (int)$row->id;
        if (!isset($done[$lead])) {
            $done[$lead] = true;
            assign_feedback_ai::requeue_row($row, $recollect);
            $count++;
        }
    };
    // Une ligne d'un autre devoir, ou d'un groupe que l'enseignant ne voit pas, n'existe pas ici.
    $chosen = function() use ($fbrows) {
        $rowid = required_param('rowid', PARAM_INT);
        if (!isset($fbrows[$rowid])) {
            throw new moodle_exception('invalidrecord', 'error', '', assign_feedback_ai::TABLE_GRADE);
        }
        return $fbrows[$rowid];
    };

    if ($action === 'requeue_one') {
        $requeue($chosen());

    } else if ($action === 'requeue_failed') {
        foreach ($fbrows as $row) {
            if ($row->status === assign_feedback_ai::STATUS_FAILED) {
                $requeue($row);
            }
        }

    } else if ($action === 'requeue_all' || $action === 'requeue_missing') {
        // Toutes les copies remises, ou seulement celles qui n'ont pas de ligne (rare, défense).
        // Remise de groupe : une seule relance, de préférence par la ligne qui existe déjà.
        $known = $new = array();
        foreach ($copies as $copy) {
            $copy->row = $rowof[$copy->userid . '/' . $copy->attemptnumber] ?? null;
            if ($copy->row) {
                $known[] = $copy;
            } else {
                $new[] = $copy;
            }
        }
        $teams = array();
        foreach (($action === 'requeue_all') ? array_merge($known, $new) : $new as $copy) {
            if ($copy->team !== null) {
                if (isset($teams[$copy->team])) {
                    continue;
                }
                $teams[$copy->team] = true;
            }
            if ($copy->row) {
                $requeue($copy->row);
            } else {
                $grade = $assign->get_user_grade($copy->userid, true, $copy->attemptnumber);
                assign_feedback_ai::enqueue_for_grade($assignid, $copy->userid, (int)$grade->id);
                $count++;
            }
        }

    } else if ($action === 'harmonize') {
        // Agent : l'enseignant n'attend plus les copies manquantes.
        if ($wholeclass && class_exists('\\local_projectreview\\harmony')) {
            \local_projectreview\harmony::check($assignid, true);
        }
        redirect(new moodle_url($pageurl, null, 'harmony'));

    } else if ($action === 'recheckvm_one' || $action === 'recheckvm_all') {
        // Vérification VM : nouvelle inspection de la VM (état actuel), puis
        // nouvelle correction. Les relances ci-dessus réutilisent la preuve
        // figée à la remise. De même pour le dépôt lu par l'agent.
        $vmcfg = $DB->get_record(assign_feedback_ai::TABLE_CONFIG, array('assignment' => $assignid));
        if (assign_feedback_ai::vm_active($vmcfg) || assign_feedback_ai::agent_active($vmcfg)) {
            if ($action === 'recheckvm_one') {
                $requeue($chosen(), true);
            } else {
                // Les tentatives précédentes gardent leur correction.
                foreach ($copies as $copy) {
                    if (isset($rowof[$copy->userid . '/' . $copy->attemptnumber])) {
                        $requeue($rowof[$copy->userid . '/' . $copy->attemptnumber], true);
                    }
                }
            }
        }
    }

    redirect($pageurl, get_string('queuedcount', 'assignfeedback_ai', $count));
}

// =========================================================
//  AFFICHAGE
// =========================================================

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('managepagetitle', 'assignfeedback_ai'));

// Compteurs.
$counts = array(
    'pending'   => 0,
    'generated' => 0,
    'failed'    => 0,
);
foreach ($fbrows as $row) {
    if (isset($counts[$row->status])) {
        $counts[$row->status]++;
    }
}

echo html_writer::tag('p',
    html_writer::span(get_string('countgenerated', 'assignfeedback_ai', $counts['generated']),
        'badge badge-success mr-2') .
    html_writer::span(get_string('countpending', 'assignfeedback_ai', $counts['pending']),
        'badge badge-info mr-2') .
    html_writer::span(get_string('countfailed', 'assignfeedback_ai', $counts['failed']),
        'badge badge-danger')
);

// Boutons globaux.
$baseparams = array('id' => $cmid, 'sesskey' => sesskey());
echo html_writer::start_div('mb-3');
echo $OUTPUT->single_button(
    new moodle_url($pageurl, array_merge($baseparams, array('action' => 'requeue_failed'))),
    get_string('requeuefailed', 'assignfeedback_ai'), 'post',
    array('class' => 'mr-2')
);
echo $OUTPUT->single_button(
    new moodle_url($pageurl, array_merge($baseparams, array('action' => 'requeue_missing'))),
    get_string('requeuemissing', 'assignfeedback_ai'), 'post',
    array('class' => 'mr-2')
);
echo $OUTPUT->single_button(
    new moodle_url($pageurl, array_merge($baseparams, array('action' => 'requeue_all'))),
    get_string('requeueall', 'assignfeedback_ai'), 'post'
);
echo html_writer::end_div();
echo html_writer::div(get_string('requeue_desc', 'assignfeedback_ai'), 'small text-muted mb-2');

echo html_writer::tag('p', html_writer::link(new moodle_url('/local/aifeedback/failures.php'),
    get_string('failuresall', 'assignfeedback_ai')));

// Vérification VM : état des réglages et revérification de toutes les VM.
$vmcfg    = $DB->get_record(assign_feedback_ai::TABLE_CONFIG, array('assignment' => $assignid));
$vmactive = assign_feedback_ai::vm_active($vmcfg);
if ($vmactive) {
    if (!\assignfeedback_ai\vm_bridge::enabled_for_course((int)$course->id)) {
        echo $OUTPUT->notification(get_string('vmcheck_courseoff', 'assignfeedback_ai'), 'warning');
    }
    $vmerrors = assign_feedback_ai::vm_settings_errors($vmcfg);
    if ($vmerrors) {
        echo $OUTPUT->notification(get_string('vmchecks_errors', 'assignfeedback_ai')
            . html_writer::alist(array_map('s', $vmerrors)), 'warning');
    }
    echo html_writer::div(get_string('vmrecheck_desc', 'assignfeedback_ai'), 'small text-muted mb-1');
    echo html_writer::start_div('mb-3');
    echo $OUTPUT->single_button(
        new moodle_url($pageurl, array_merge($baseparams, array('action' => 'recheckvm_all'))),
        get_string('vmrecheckall', 'assignfeedback_ai'), 'post'
    );
    echo html_writer::end_div();
}

// Agent : relire tous les dépôts, par exemple quand l'échéance est passée.
$agentactive = assign_feedback_ai::agent_active($vmcfg);
if ($agentactive) {
    echo html_writer::div(get_string('agentreread_desc', 'assignfeedback_ai'), 'small text-muted mb-1');
    echo html_writer::div($OUTPUT->single_button(
        new moodle_url($pageurl, array_merge($baseparams, array('action' => 'recheckvm_all'))),
        get_string('agentreread', 'assignfeedback_ai'), 'post'), 'mb-3');
    if ($wholeclass) {
        echo \local_projectreview\harmony::panel($assign,
            new moodle_url($pageurl, array_merge($baseparams, array('action' => 'harmonize'))));
    }
}

// Liste détaillée. Correction anonyme : ni nom, ni ordre alphabétique.
$blind = $assign->is_blind_marking();
$users = $DB->get_records_list('user', 'id', array_column($copies, 'userid'), '',
    'id, ' . implode(', ', \core_user\fields::get_name_fields()));
$rows  = array();
foreach ($copies as $copy) {
    if (!isset($users[$copy->userid])) {
        continue;
    }
    $row = $rowof[$copy->userid . '/' . $copy->attemptnumber] ?? new stdClass();
    $row->name = $blind
        ? get_string('hiddenuser', 'assign') . $assign->get_uniqueid_for_user($copy->userid)
        : fullname($users[$copy->userid]);
    $row->sort = $blind ? $row->name : $users[$copy->userid]->lastname . ' ' . $users[$copy->userid]->firstname;
    $rows[] = $row;
}
core_collator::asort_objects_by_property($rows, 'sort', core_collator::SORT_NATURAL);

if (empty($rows)) {
    echo $OUTPUT->notification(get_string('nosubmissions', 'assignfeedback_ai'), 'info');
} else {
    $table = new html_table();
    $table->head = array(
        get_string('student',       'assignfeedback_ai'),
        get_string('status',        'assignfeedback_ai'),
        get_string('attempts',      'assignfeedback_ai'),
        get_string('lasterror',     'assignfeedback_ai'),
        get_string('lastupdate',    'assignfeedback_ai'),
    );
    if ($vmactive) {
        $table->head[] = get_string('vmcolumn', 'assignfeedback_ai');
    }
    $table->head[] = get_string('actions', 'assignfeedback_ai');
    $table->attributes['class'] = 'generaltable';

    foreach ($rows as $r) {
        if (empty($r->id)) {
            $statushtml = html_writer::span(
                get_string('nofbrow', 'assignfeedback_ai'), 'badge badge-secondary');
            $action_btn = '';
        } else {
            switch ($r->status) {
                case assign_feedback_ai::STATUS_GENERATED:
                    $cls = 'success'; $lbl = get_string('statusgenerated', 'assignfeedback_ai'); break;
                case assign_feedback_ai::STATUS_FAILED:
                    $cls = 'danger';  $lbl = get_string('statusfailed',    'assignfeedback_ai'); break;
                default:
                    $cls = 'info';
                    $lbl = get_string(((int)$r->notbefore > time()) ? 'statuswaiting' : 'statuspending', 'assignfeedback_ai');
                    break;
            }
            $statushtml = html_writer::span($lbl, 'badge badge-' . $cls);

            $btnurl = new moodle_url($pageurl, array_merge(
                $baseparams,
                array('action' => 'requeue_one', 'rowid' => (int)$r->id)
            ));
            $action_btn = $OUTPUT->single_button($btnurl,
                get_string('retry', 'assignfeedback_ai'), 'post',
                array('class' => 'btn-sm'));
        }

        $err = !empty($r->error_message)
            ? html_writer::tag('small', s($r->error_message), array('class' => 'text-muted'))
            : '—';

        $time = !empty($r->timemodified) ? userdate((int)$r->timemodified) : '—';

        $cells = array(
            $r->name,
            $statushtml,
            !empty($r->id) ? (int)$r->attempts : '—',
            $err,
            $time,
        );
        if ($vmactive) {
            $vmcell = !empty($r->vmstatus)
                ? html_writer::span(\assignfeedback_ai\vm_render::status_label($r->vmstatus), 'small')
                : '—';
            if (!empty($r->id)) {
                $vmcell .= $OUTPUT->single_button(new moodle_url($pageurl, array_merge($baseparams,
                    array('action' => 'recheckvm_one', 'rowid' => (int)$r->id))),
                    get_string('vmrecheck', 'assignfeedback_ai'), 'post', array('class' => 'btn-sm'));
            }
            $cells[] = $vmcell;
        }
        if ($agentactive && !empty($r->id)) {
            $action_btn .= \local_projectreview\review::teacher_link((int)$r->leadrow ?: (int)$r->id);
        }
        $cells[] = $action_btn;
        $table->data[] = $cells;
    }

    echo html_writer::table($table);
}

echo $OUTPUT->footer();

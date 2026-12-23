<?php
/**
 * Évaluation de la communication client d'un groupe (compétence EFE « Communiquer »).
 *
 * Flux : l'enseignant évalue (par étudiant, à partir de ses tickets) → relit,
 * corrige ou écarte les niveaux proposés → envoie vers EFE (action sortante
 * explicite).
 */

require_once(__DIR__ . '/../../config.php');

use local_aimissions\efe_bridge;
use local_aimissions\group_helper;
use local_aimissions\job_handler;

$courseid  = required_param('courseid', PARAM_INT);
$projectid = required_param('projectid', PARAM_INT);
$action    = optional_param('action', '', PARAM_ALPHA);
$userid    = optional_param('userid', 0, PARAM_INT);

$course  = get_course($courseid);
require_login($course);

$context = context_course::instance($courseid);
require_capability('local/aimissions:review', $context);

$project = $DB->get_record('local_aimissions_project', array('id' => $projectid), '*', MUST_EXIST);
if ((int)$project->courseid !== $courseid) {
    throw new moodle_exception('invalidrecord', 'error');
}

$baseurl = new moodle_url('/local/aimissions/comm.php',
    array('courseid' => $courseid, 'projectid' => $projectid));
$PAGE->set_url($baseurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('comm_title', 'local_aimissions'));
$PAGE->set_heading(format_string($course->fullname));

$commcode = trim((string)get_config('local_aimissions', 'communication_competency'));

// Membres du groupe du projet.
$members = array();
if ((int)$project->groupid > 0) {
    $members = groups_get_members((int)$project->groupid, 'u.*');
}

// Dernière activité de chacun dans le fil : son dernier message, ou la dernière
// réponse reçue.
$activity = $DB->get_records_sql(
    'SELECT userid, COUNT(1) AS messages, MAX(timecreated) AS lastmessage, MAX(timeanswered) AS lastanswer
       FROM {local_aimissions_ticket}
      WHERE projectid = ?
   GROUP BY userid', array($projectid));
$lastactivity = function(int $uid) use ($activity): int {
    return isset($activity[$uid]) ? max((int)$activity[$uid]->lastmessage, (int)$activity[$uid]->lastanswer) : 0;
};

job_handler::release_lost_commevals($projectid);
$evalbyuser = array();
foreach ($DB->get_records('local_aimissions_commeval', array('projectid' => $projectid)) as $e) {
    $evalbyuser[(int)$e->userid] = $e;
}

// Couleur → libellé + classe badge.
$colourmap = array(
    'vert'  => array('badge bg-success',       get_string('colour_vert', 'local_aimissions')),
    'bleu'  => array('badge bg-primary',       get_string('colour_bleu', 'local_aimissions')),
    'jaune' => array('badge bg-warning text-dark', get_string('colour_jaune', 'local_aimissions')),
    'rouge' => array('badge bg-danger',        get_string('colour_rouge', 'local_aimissions')),
);

// --- Traitement -----------------------------------------------------------
if ($action === 'evaluate' && data_submitted() && confirm_sesskey() && $commcode !== '') {
    // Une évaluation par étudiant ayant écrit au client, confiée au serveur
    // IA : les résultats arrivent au fil de l'eau (la page se rafraîchit).
    // Seulement ceux dont le fil a changé depuis leur dernière évaluation.
    $queued = 0;
    foreach ($members as $m) {
        if (job_handler::needs_commeval($evalbyuser[(int)$m->id] ?? null, $lastactivity((int)$m->id))) {
            job_handler::schedule_commeval($project, (int)$m->id, (int)$USER->id, $commcode);
            $queued++;
        }
    }
    redirect($baseurl, $queued > 0 ? get_string('comm_evaluating', 'local_aimissions', $queued)
        : get_string('comm_uptodate', 'local_aimissions'), null,
        $queued > 0 ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_INFO);
}

// --- Un étudiant : refaire, écarter, reprendre ou corriger son évaluation ---
$eval = isset($members[$userid]) ? ($evalbyuser[$userid] ?? null) : null;
if ($action === 'redo' && $eval && $eval->status !== 'pending' && $lastactivity($userid) > 0
        && $commcode !== '' && confirm_sesskey()) {
    job_handler::schedule_commeval($project, $userid, (int)$USER->id, $commcode);
    redirect($baseurl, get_string('comm_evaluating', 'local_aimissions', 1), null,
        \core\output\notification::NOTIFY_SUCCESS);
}
$changes = array('discard' => array('draft', 'discarded'), 'restore' => array('discarded', 'draft'));
if (isset($changes[$action]) && $eval && $eval->status === $changes[$action][0] && confirm_sesskey()) {
    $DB->update_record('local_aimissions_commeval', (object)array('id' => $eval->id,
        'status' => $changes[$action][1], 'timemodified' => time()));
    redirect($baseurl);
}
if ($action === 'edit' && $eval && $eval->status !== 'pending') {
    $form = new \local_aimissions\form\commeval_form(
        new moodle_url($baseurl, array('action' => 'edit', 'userid' => $userid)),
        array('colours' => array_map(function($c) {
            return $c[1];
        }, $colourmap)));
    if ($form->is_cancelled()) {
        redirect($baseurl);
    }
    if ($data = $form->get_data()) {
        // Un niveau déjà envoyé repasse « à envoyer » : EFE remplacera l'ancien.
        $DB->update_record('local_aimissions_commeval', (object)array(
            'id'           => $eval->id,
            'efecode'      => $eval->efecode ?: $commcode,
            'colour'       => (string)$data->colour,
            'score'        => (int)$data->score,
            'comment'      => trim((string)$data->comment),
            'status'       => 'draft',
            'edited'       => 1,
            'timemodified' => time(),
        ));
        redirect($baseurl, get_string('comm_edited', 'local_aimissions'), null,
            \core\output\notification::NOTIFY_SUCCESS);
    }
    $form->set_data(array('colour' => $eval->colour ?: 'jaune', 'score' => (int)$eval->score,
        'comment' => $eval->comment));
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('comm_edit_title', 'local_aimissions', fullname($members[$userid])));
    $form->display();
    echo $OUTPUT->footer();
    exit;
}

if ($action === 'send' && data_submitted() && confirm_sesskey()) {
    $sent = 0;
    $failed = 0;
    // Seulement les lignes que l'enseignant vient de relire : un étudiant sorti
    // du groupe n'y figure plus.
    foreach (array_intersect_key($evalbyuser, $members) as $ev) {
        if ($ev->status !== 'draft' || empty($ev->efecode) || empty($ev->colour)) {
            continue;
        }
        $label = get_string('comm_efelabel', 'local_aimissions', format_string($project->companyname));
        $key = 'aimissions_comm_' . $projectid . '_' . (int)$ev->userid;
        $res = efe_bridge::report_competency((int)$ev->userid, $ev->efecode, $ev->colour,
            $key, $label, (int)$USER->id, $ev->comment);
        if (($res['status'] ?? 0) >= 200 && ($res['status'] ?? 0) < 300) {
            $DB->set_field('local_aimissions_commeval', 'status', 'sent', array('id' => $ev->id));
            $DB->set_field('local_aimissions_commeval', 'timemodified', time(), array('id' => $ev->id));
            $sent++;
        } else {
            $failed++;
        }
    }
    $msg = get_string('comm_sent', 'local_aimissions', $sent);
    $type = \core\output\notification::NOTIFY_SUCCESS;
    if ($failed > 0) {
        $msg .= ' ' . get_string('comm_sendfailed', 'local_aimissions', $failed);
        $type = \core\output\notification::NOTIFY_WARNING;
    }
    redirect($baseurl, $msg, null, $type);
}

// --- Rendu ----------------------------------------------------------------
if (in_array('pending', array_column($evalbyuser, 'status'), true)) {
    $PAGE->set_periodic_refresh_delay(10);
}
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('comm_title', 'local_aimissions'));

echo html_writer::div(
    html_writer::tag('strong', s($project->companyname)) . ' — ' . group_helper::label($project),
    'alert alert-secondary');

echo html_writer::div(get_string('comm_intro', 'local_aimissions'), 'mb-3');

if ($commcode === '') {
    echo $OUTPUT->notification(get_string('comm_nocode', 'local_aimissions'), 'warning');
    echo $OUTPUT->footer();
    exit;
}

if (empty($members)) {
    echo $OUTPUT->notification(get_string('comm_nostudents', 'local_aimissions'), 'info');
    echo $OUTPUT->footer();
    exit;
}

// Recadrages : ceux qu'un étudiant a provoqués plafonnent son niveau ; ceux
// dont l'auteur n'est pas connu ne pénalisent personne, à l'enseignant de juger.
$blamed = $DB->get_records_sql_menu(
    "SELECT userid, COUNT(1)
       FROM {local_aimissions_ticket}
      WHERE projectid = ? AND reaction IN ('warning', 'ended')
   GROUP BY userid", array($projectid));
$unknown = $DB->get_records_sql_menu(
    "SELECT userid, COUNT(1)
       FROM {local_aimissions_ticket}
      WHERE projectid = ? AND reaction IN ('warning" . job_handler::TEAM . "', 'ended" . job_handler::TEAM . "')
   GROUP BY userid", array($projectid));
$threadurl = new moodle_url('/local/aimissions/ticket.php',
    array('courseid' => $courseid, 'projectid' => $projectid));

$table = new html_table();
$table->head = array(
    get_string('comm_col_student', 'local_aimissions'),
    get_string('comm_col_tickets', 'local_aimissions'),
    get_string('comm_col_level', 'local_aimissions'),
    get_string('comm_col_comment', 'local_aimissions'),
    get_string('comm_col_status', 'local_aimissions'),
    get_string('manage_col_actions', 'local_aimissions'),
);
$table->attributes['class'] = 'generaltable';

$hasdraft = false;
foreach ($members as $m) {
    $uid = (int)$m->id;
    $eval = $evalbyuser[$uid] ?? null;
    $messages = isset($activity[$uid]) ? (int)$activity[$uid]->messages : 0;
    if (!empty($blamed[$uid])) {
        $messages .= html_writer::div(get_string('comm_blamed', 'local_aimissions', (int)$blamed[$uid]),
            'small text-danger');
    }
    if (!empty($unknown[$uid])) {
        $messages .= html_writer::div(html_writer::link($threadurl,
            get_string('comm_blameunknown', 'local_aimissions')), 'small');
    }

    $level = '—';
    $comment = '';
    $status = '';
    $actions = array();
    if ($eval) {
        if (!empty($eval->colour)) {
            $cm = $colourmap[$eval->colour] ?? array('badge bg-secondary', s($eval->colour));
            $level = html_writer::span($cm[1], $cm[0]) . ' <span class="text-muted">(' . (int)$eval->score . ')</span>';
            $comment = s($eval->comment);
        }
        if ($eval->status === 'pending') {
            $status = html_writer::span(get_string('comm_status_pending', 'local_aimissions'), 'badge bg-info text-white');
        } else if ($eval->status === 'failed') {
            $status = html_writer::span(get_string('comm_status_failed', 'local_aimissions'), 'badge bg-danger');
        } else if ($eval->status === 'sent') {
            $status = html_writer::span(get_string('comm_status_sent', 'local_aimissions'), 'badge bg-success');
        } else if ($eval->status === 'discarded') {
            $status = html_writer::span(get_string('comm_status_discarded', 'local_aimissions'),
                'badge bg-light text-dark');
        } else {
            $status = html_writer::span(get_string('comm_status_draft', 'local_aimissions'), 'badge bg-secondary text-white');
            $hasdraft = true;
        }
        if (!empty($eval->edited)) {
            $status .= ' ' . html_writer::span(get_string('comm_status_edited', 'local_aimissions'),
                'small text-muted');
        }
        if ($eval->status !== 'pending' && $eval->status !== 'failed'
                && $lastactivity($uid) > (int)$eval->timeevaluated) {
            $status .= html_writer::div(get_string('comm_outdated', 'local_aimissions'), 'small text-muted');
        }

        if ($eval->status !== 'pending') {
            $links = array('edit' => 'comm_edit');
            if ($messages) {
                $links['redo'] = 'comm_redo';
            }
            if ($eval->status === 'draft') {
                $links['discard'] = 'comm_discard';
            } else if ($eval->status === 'discarded') {
                $links['restore'] = 'comm_restore';
            }
            foreach ($links as $do => $key) {
                $actions[] = html_writer::link(new moodle_url($baseurl, array('action' => $do, 'userid' => $uid,
                    'sesskey' => sesskey())), get_string($key, 'local_aimissions'),
                    array('class' => 'btn btn-sm btn-outline-secondary mb-1'));
            }
        }
    }

    $table->data[] = array(
        fullname($m),
        $messages,
        $level,
        $comment,
        $status,
        implode(' ', $actions),
    );
}
echo html_writer::table($table);

// Boutons d'action.
echo html_writer::start_div('mt-3');

echo html_writer::start_tag('form', array('method' => 'post', 'action' => $baseurl->out(false),
    'style' => 'display:inline'));
echo html_writer::empty_tag('input', array('type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()));
echo html_writer::empty_tag('input', array('type' => 'hidden', 'name' => 'action', 'value' => 'evaluate'));
echo html_writer::tag('button', get_string('comm_evaluate', 'local_aimissions'),
    array('type' => 'submit', 'class' => 'btn btn-primary'));
echo html_writer::end_tag('form');

if ($hasdraft) {
    $cansend = efe_bridge::is_configured();
    echo ' ';
    echo html_writer::start_tag('form', array('method' => 'post', 'action' => $baseurl->out(false),
        'style' => 'display:inline'));
    echo html_writer::empty_tag('input', array('type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()));
    echo html_writer::empty_tag('input', array('type' => 'hidden', 'name' => 'action', 'value' => 'send'));
    $attrs = array('type' => 'submit', 'class' => 'btn btn-outline-success');
    if (!$cansend) {
        $attrs['disabled'] = 'disabled';
    }
    echo html_writer::tag('button', get_string('comm_send', 'local_aimissions'), $attrs);
    echo html_writer::end_tag('form');
    if (!$cansend) {
        echo html_writer::div(get_string('efe_unavailable', 'local_aimissions'), 'small text-muted mt-1');
    }
}
echo html_writer::end_div();

echo html_writer::div(
    html_writer::link(new moodle_url('/local/aimissions/manage.php', array('courseid' => $courseid)),
        get_string('back', 'core')), 'mt-3');

echo $OUTPUT->footer();

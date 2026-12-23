<?php
/**
 * Revue, publication et suppression des missions générées d'un cours.
 *
 * Les missions sont créées en devoirs CACHÉS (visible=0). L'enseignant les
 * relit (lien vers le devoir), les publie (rend le module visible), peut les
 * re-masquer, et peut SUPPRIMER le dernier sprint d'un groupe (ou une mission
 * orpheline dont le devoir a déjà été supprimé) pour le régénérer.
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');

use local_aimissions\group_helper;
use local_aimissions\job_handler;
use local_aimissions\mission_manager;
use local_aimissions\thread;

$courseid  = required_param('courseid', PARAM_INT);
$action    = optional_param('action', '', PARAM_ALPHA);
$missionid = optional_param('missionid', 0, PARAM_INT);
$eventid   = optional_param('eventid', 0, PARAM_INT);
$projectid = optional_param('projectid', 0, PARAM_INT);
$confirm   = optional_param('confirm', 0, PARAM_BOOL);

$course  = get_course($courseid);
require_login($course);

$context = context_course::instance($courseid);
require_capability('local/aimissions:review', $context);
$cangenerate = has_capability('local/aimissions:generate', $context);

$baseurl = new moodle_url('/local/aimissions/manage.php', array('courseid' => $courseid));
$PAGE->set_url($baseurl);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('manage_title', 'local_aimissions'));
$PAGE->set_heading(format_string($course->fullname));

/**
 * Vérifie que la mission appartient bien au cours courant.
 */
$load_mission_in_course = function(int $mid) use ($DB, $courseid) {
    $mission = $DB->get_record('local_aimissions_mission', array('id' => $mid));
    if (!$mission) {
        return null;
    }
    $project = $DB->get_record('local_aimissions_project', array('id' => $mission->projectid));
    if (!$project || (int)$project->courseid !== $courseid) {
        return null;
    }
    return $mission;
};

/** Projet demandé, s'il appartient bien au cours courant. */
$project_in_course = null;
if ($projectid > 0) {
    $project_in_course = $DB->get_record('local_aimissions_project',
        array('id' => $projectid, 'courseid' => $courseid)) ?: null;
}

// --- Actions publier / masquer (idempotentes, redirigent) ----------------
if (($action === 'publish' || $action === 'hide') && $missionid > 0 && confirm_sesskey()) {
    $mission = $load_mission_in_course($missionid);
    if ($mission && (int)$mission->assigncmid > 0) {
        if ($action === 'publish') {
            set_coursemodule_visible($mission->assigncmid, 1);
            $DB->set_field('local_aimissions_mission', 'status', 'published', array('id' => $missionid));
        } else {
            set_coursemodule_visible($mission->assigncmid, 0);
            $DB->set_field('local_aimissions_mission', 'status', 'draft', array('id' => $missionid));
        }
        rebuild_course_cache($courseid, true);
    }
    redirect($baseurl);
}

// --- Actions sur un événement (publier / masquer / supprimer) ------------
if (($action === 'eventpublish' || $action === 'eventhide' || $action === 'eventdelete')
        && $eventid > 0 && confirm_sesskey()) {
    $ev = $DB->get_record('local_aimissions_event', array('id' => $eventid));
    if ($ev) {
        $proj = $DB->get_record('local_aimissions_project', array('id' => $ev->projectid));
        if ($proj && (int)$proj->courseid === $courseid) {
            if ($action === 'eventpublish') {
                $DB->set_field('local_aimissions_event', 'applied', 1, array('id' => $eventid));
            } else if ($action === 'eventhide') {
                $DB->set_field('local_aimissions_event', 'applied', 0, array('id' => $eventid));
            } else {
                $DB->delete_records('local_aimissions_event', array('id' => $eventid));
            }
            // L'ensemble des consignes publiées a changé : on resynchronise
            // la grille de correction du devoir concerné.
            if ((int)$ev->missionid > 0) {
                \local_aimissions\correction_sync::sync_for_mission((int)$ev->missionid);
            }
        }
    }
    redirect($baseurl);
}

// --- Action : forcer la reprise d'un projet rompu ------------------------
if ($action === 'resume' && $project_in_course && confirm_sesskey()) {
    if ((string)$project_in_course->clientstatus !== 'ended') {
        redirect($baseurl);
    }
    $DB->update_record('local_aimissions_project', (object)array('id' => $projectid,
        'clientstatus' => 'active', 'timemodified' => time()));
    // Message de reprise visible dans le fil (event 'resume', publié).
    $ev = new stdClass();
    $ev->projectid   = $projectid;
    $ev->missionid   = 0;
    $ev->type        = 'resume';
    $ev->body        = get_string('resume_message', 'local_aimissions');
    $ev->applied     = 1;
    $ev->timecreated = time();
    $DB->insert_record('local_aimissions_event', $ev);
    // Messages restés sans réponse pendant la rupture.
    if ($DB->record_exists('local_aimissions_ticket', array('projectid' => $projectid, 'status' => 'pending'))) {
        $project_in_course->clientstatus = 'active';
        job_handler::schedule_reply($project_in_course);
    }
    redirect($baseurl, get_string('resume_done', 'local_aimissions'), null,
        \core\output\notification::NOTIFY_SUCCESS);
}

// --- Action : déclencher MAINTENANT la réponse du client -----------------
if ($action === 'forcereply' && $project_in_course && confirm_sesskey()) {
    $outcome = job_handler::reply_now($project_in_course);
    redirect($baseurl, get_string('forcereply_' . ($outcome === 'started' ? 'done' : ($outcome ?: 'none')),
        'local_aimissions'), null, $outcome === 'started'
            ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_INFO);
}

// --- Actions à confirmer : clore les messages en attente, supprimer un projet
if (($action === 'closepending' || $action === 'deleteproject') && $project_in_course) {
    if ($confirm && confirm_sesskey()) {
        if ($action === 'closepending') {
            $message = get_string('closepending_done', 'local_aimissions', thread::close_pending($projectid));
        } else {
            mission_manager::delete_project($project_in_course);
            $message = get_string('deleteproject_done', 'local_aimissions');
        }
        redirect($baseurl, $message, null, \core\output\notification::NOTIFY_SUCCESS);
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('manage_title', 'local_aimissions'));
    echo $OUTPUT->confirm(
        get_string($action . '_confirm', 'local_aimissions',
            s($project_in_course->companyname) . ' — ' . group_helper::label($project_in_course)),
        new moodle_url($baseurl, array('action' => $action, 'projectid' => $projectid, 'confirm' => 1,
            'sesskey' => sesskey())),
        $baseurl);
    echo $OUTPUT->footer();
    exit;
}

// --- Action dupliquer un sprint vers d'autres groupes ---------------------
if ($action === 'duplicate' && $missionid > 0) {
    require_capability('local/aimissions:generate', $context);
    $mission = $load_mission_in_course($missionid);
    if (!$mission || (int)$mission->assigncmid <= 0
            || !$DB->record_exists('course_modules', array('id' => (int)$mission->assigncmid))) {
        redirect($baseurl);
    }
    $sourceproject = $DB->get_record('local_aimissions_project', array('id' => (int)$mission->projectid));

    // Tous les groupes du cours sauf celui du sprint source, avec la raison
    // pour laquelle une copie à l'identique serait impossible.
    $targets = array();
    foreach (groups_get_all_groups($courseid) as $g) {
        if ((int)$g->id === (int)$sourceproject->groupid) {
            continue;
        }
        $reason = mission_manager::copy_blocker($mission, $sourceproject, (int)$g->id);
        $targets[(int)$g->id] = array(
            'name'    => format_string($g->name),
            'blocker' => ($reason === '') ? '' : get_string($reason, 'local_aimissions', (int)$mission->sprint - 1),
        );
    }

    $dupurl = new moodle_url($baseurl, array('action' => 'duplicate', 'missionid' => $missionid));
    $form = new \local_aimissions\form\duplicate_form($dupurl, array(
        'courseid'  => $courseid,
        'missionid' => $missionid,
        'groups'    => $targets,
    ));
    if ($form->is_cancelled()) {
        redirect($baseurl);
    }
    if ($data = $form->get_data()) {
        $chosen = \local_aimissions\form\duplicate_form::targets($data);
        if ($data->mode === \local_aimissions\form\duplicate_form::MODE_ADAPT) {
            foreach ($chosen as $gid) {
                mission_manager::enqueue_adapt($missionid, $gid, (int)$USER->id);
            }
            redirect(new moodle_url('/local/aimissions/status.php', array('courseid' => $courseid)),
                get_string('jobs_queued', 'local_aimissions', count($chosen)), null,
                \core\output\notification::NOTIFY_SUCCESS);
        }
        \core_php_time_limit::raise(180);
        $done = 0;
        foreach ($chosen as $gid) {
            mission_manager::duplicate_copy($missionid, $gid, (int)$USER->id);
            $done++;
        }
        redirect($baseurl, get_string('dup_done_copy', 'local_aimissions', $done), null,
            \core\output\notification::NOTIFY_SUCCESS);
    }

    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('dup_title', 'local_aimissions',
        (object)array('sprint' => (int)$mission->sprint, 'title' => format_string($mission->title))));
    echo html_writer::div(get_string('dup_intro', 'local_aimissions',
        (object)array('company' => format_string($sourceproject->companyname))), 'mb-3');
    $form->display();
    echo $OUTPUT->footer();
    exit;
}

// --- Action supprimer (destructive → confirmation) -----------------------
if ($action === 'delete' && $missionid > 0) {
    $mission = $load_mission_in_course($missionid);
    if (!$mission) {
        redirect($baseurl);
    }

    if ($confirm && confirm_sesskey()) {
        mission_manager::delete_mission_full($missionid);
        redirect($baseurl, get_string('manage_deleted', 'local_aimissions'), null,
            \core\output\notification::NOTIFY_SUCCESS);
    }

    // Page de confirmation.
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('manage_title', 'local_aimissions'));
    $confirmurl = new moodle_url($baseurl, array('action' => 'delete', 'missionid' => $missionid,
        'confirm' => 1, 'sesskey' => sesskey()));
    echo $OUTPUT->confirm(
        get_string('manage_delete_confirm', 'local_aimissions', s($mission->title)),
        $confirmurl,
        $baseurl
    );
    echo $OUTPUT->footer();
    exit;
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('manage_title', 'local_aimissions'));

echo html_writer::div(
    html_writer::link(
        new moodle_url('/local/aimissions/event.php', array('courseid' => $courseid)),
        get_string('manage_injectevent', 'local_aimissions'),
        array('class' => 'btn btn-outline-primary')),
    'mb-3');

$projects = $DB->get_records('local_aimissions_project', array('courseid' => $courseid), 'companyname ASC');

if (empty($projects)) {
    echo $OUTPUT->notification(get_string('manage_noprojects', 'local_aimissions'), 'info');
    echo $OUTPUT->footer();
    exit;
}

// Tout ce que la page affiche, lu une fois pour tous les projets.
list($insql, $inparams) = $DB->get_in_or_equal(array_keys($projects));
$labels = group_helper::labels($projects);
$ticketcounts = $DB->get_records_sql(
    "SELECT projectid, COUNT(1) AS total, SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending
       FROM {local_aimissions_ticket}
      WHERE projectid $insql
   GROUP BY projectid", $inparams);
$missionsof = array();
$cmids = array(0);
foreach ($DB->get_records_select('local_aimissions_mission', "projectid $insql", $inparams, 'sprint ASC, id ASC') as $m) {
    $missionsof[(int)$m->projectid][] = $m;
    $cmids[] = (int)$m->assigncmid;
}
$visible = $DB->get_records_list('course_modules', 'id', $cmids, '', 'id, visible');
$eventsof = array();
foreach ($DB->get_records_select('local_aimissions_event', "projectid $insql", $inparams, 'timecreated ASC, id ASC') as $ev) {
    $eventsof[(int)$ev->projectid][] = $ev;
}
// Dernière génération de réponse de chaque projet, pour en montrer l'échec.
$replyjobs = $DB->get_records_sql(
    "SELECT j.projectid, j.status, j.lasterror
       FROM {local_aimissions_job} j
       JOIN (SELECT MAX(id) AS id FROM {local_aimissions_job}
              WHERE kind = 'ticket' AND projectid $insql GROUP BY projectid) last ON last.id = j.id", $inparams);

foreach ($projects as $project) {
    echo $OUTPUT->heading(s($project->companyname) . ' — ' . $labels[(int)$project->groupid], 4);

    // Lien vers le fil de questions du groupe (lecture seule pour l'enseignant).
    $nbtickets = isset($ticketcounts[$project->id]) ? (int)$ticketcounts[$project->id]->total : 0;
    echo html_writer::div(
        html_writer::link(
            new moodle_url('/local/aimissions/ticket.php',
                array('courseid' => $courseid, 'projectid' => (int)$project->id)),
            get_string('manage_viewtickets', 'local_aimissions', $nbtickets))
        . ' · ' .
        html_writer::link(
            new moodle_url('/local/aimissions/comm.php',
                array('courseid' => $courseid, 'projectid' => (int)$project->id)),
            get_string('manage_evalcomm', 'local_aimissions'))
        . ' · ' .
        html_writer::link(
            new moodle_url($baseurl, array('action' => 'deleteproject', 'projectid' => (int)$project->id)),
            get_string('deleteproject', 'local_aimissions'), array('class' => 'text-danger')),
        'mb-2');

    // État de la relation client (jalons) + actions.
    $cs = (string)$project->clientstatus;
    if ($cs === 'ended') {
        $statusbadge = html_writer::span(get_string('clientstatus_ended', 'local_aimissions'), 'badge bg-danger');
    } else if ($cs === 'warned') {
        $statusbadge = html_writer::span(
            get_string('clientstatus_warned', 'local_aimissions', (int)$project->clientwarnings),
            'badge bg-warning text-dark');
    } else {
        $statusbadge = html_writer::span(get_string('clientstatus_active', 'local_aimissions'), 'badge bg-success');
    }
    $pendingreplies = isset($ticketcounts[$project->id]) ? (int)$ticketcounts[$project->id]->pending : 0;

    $statusline = get_string('clientstatus_label', 'local_aimissions') . ' ' . $statusbadge;
    if ($pendingreplies > 0) {
        $statusline .= ' · ' . html_writer::span(
            get_string('reply_pending', 'local_aimissions', $pendingreplies), 'badge bg-secondary text-white');
    }
    $cactions = array();
    if ($pendingreplies > 0) {
        if ($cs !== 'ended') {
            $cactions[] = html_writer::link(
                new moodle_url($baseurl, array('action' => 'forcereply', 'projectid' => (int)$project->id,
                    'sesskey' => sesskey())),
                get_string('forcereply', 'local_aimissions'),
                array('class' => 'btn btn-sm btn-outline-primary'));
        }
        $cactions[] = html_writer::link(
            new moodle_url($baseurl, array('action' => 'closepending', 'projectid' => (int)$project->id)),
            get_string('closepending', 'local_aimissions'),
            array('class' => 'btn btn-sm btn-outline-secondary'));
    }
    if ($cs === 'ended') {
        $cactions[] = html_writer::link(
            new moodle_url($baseurl, array('action' => 'resume', 'projectid' => (int)$project->id,
                'sesskey' => sesskey())),
            get_string('resume_action', 'local_aimissions'),
            array('class' => 'btn btn-sm btn-success'));
    }
    echo html_writer::div($statusline . (empty($cactions) ? '' : ' ' . implode(' ', $cactions)), 'mb-3');

    $replyjob = $replyjobs[$project->id] ?? null;
    if ($pendingreplies > 0 && $replyjob && $replyjob->status === 'failed') {
        echo $OUTPUT->notification(get_string('reply_failed', 'local_aimissions', s($replyjob->lasterror)),
            \core\output\notification::NOTIFY_WARNING);
    }

    $missions = $missionsof[(int)$project->id] ?? array();
    if (empty($missions)) {
        continue;
    }

    // Sprint max du projet : seul le dernier sprint (ou une orpheline) est supprimable.
    $maxsprint = 0;
    foreach ($missions as $m) {
        $maxsprint = max($maxsprint, (int)$m->sprint);
    }

    $table = new html_table();
    $table->head = array(
        get_string('manage_col_sprint', 'local_aimissions'),
        get_string('manage_col_title', 'local_aimissions'),
        get_string('manage_col_status', 'local_aimissions'),
        get_string('manage_col_actions', 'local_aimissions'),
    );
    $table->attributes['class'] = 'generaltable';

    foreach ($missions as $m) {
        $cmexists  = isset($visible[(int)$m->assigncmid]);
        $published = $cmexists && !empty($visible[(int)$m->assigncmid]->visible);

        $title = s($m->title);
        if ($cmexists) {
            $title = html_writer::link(
                new moodle_url('/mod/assign/view.php', array('id' => (int)$m->assigncmid)), $title);
        }

        if (!$cmexists) {
            $statuscell = html_writer::span(
                get_string('manage_orphan', 'local_aimissions'), 'badge bg-warning text-dark');
        } else {
            $statuscell = s(get_string($published ? 'mission_published' : 'mission_draft', 'local_aimissions'));
            if (\local_aimissions\aichat_bridge::is_enabled_on((int)$m->assigncmid)) {
                $statuscell .= ' ' . html_writer::link(
                    new moodle_url('/local/aichat/manage.php', array('id' => (int)$m->assigncmid)),
                    get_string('manage_tutor_badge', 'local_aimissions'),
                    array('class' => 'badge bg-info text-white'));
            }
        }

        $actions = array();
        if ($cmexists) {
            if ($published) {
                $actions[] = html_writer::link(
                    new moodle_url($baseurl, array('action' => 'hide', 'missionid' => $m->id,
                        'sesskey' => sesskey())),
                    get_string('manage_hide', 'local_aimissions'),
                    array('class' => 'btn btn-sm btn-outline-secondary'));
            } else {
                $actions[] = html_writer::link(
                    new moodle_url($baseurl, array('action' => 'publish', 'missionid' => $m->id,
                        'sesskey' => sesskey())),
                    get_string('manage_publish', 'local_aimissions'),
                    array('class' => 'btn btn-sm btn-primary'));
            }
        }
        // Duplication vers d'autres groupes (copie ou adaptation par l'IA).
        if ($cmexists && $cangenerate) {
            $actions[] = html_writer::link(
                new moodle_url($baseurl, array('action' => 'duplicate', 'missionid' => $m->id)),
                get_string('manage_duplicate', 'local_aimissions'),
                array('class' => 'btn btn-sm btn-outline-primary'));
        }
        // Suppression : seulement le dernier sprint, ou une orpheline.
        if ((int)$m->sprint === $maxsprint || !$cmexists) {
            $actions[] = html_writer::link(
                new moodle_url($baseurl, array('action' => 'delete', 'missionid' => $m->id)),
                get_string('manage_delete', 'local_aimissions'),
                array('class' => 'btn btn-sm btn-outline-danger'));
        }

        $table->data[] = array((int)$m->sprint, $title, $statuscell, implode(' ', $actions));
    }
    echo html_writer::table($table);

    // Événements générés pour ce projet (communications client).
    $events = $eventsof[(int)$project->id] ?? array();
    if ($events) {
        $etypes = array(
            'besoin' => get_string('event_besoin', 'local_aimissions'),
            'bug'    => get_string('event_bug', 'local_aimissions'),
            'rgpd'   => get_string('event_rgpd', 'local_aimissions'),
            'budget' => get_string('event_budget', 'local_aimissions'),
            'resume' => get_string('event_resume', 'local_aimissions'),
        );
        echo html_writer::tag('div', get_string('manage_events', 'local_aimissions'),
            array('class' => 'fw-bold mt-2 mb-1'));
        foreach ($events as $ev) {
            $typelabel = $etypes[$ev->type] ?? $ev->type;
            $statusbadge = $ev->applied
                ? html_writer::span(get_string('event_published', 'local_aimissions'), 'badge bg-success')
                : html_writer::span(get_string('event_pending', 'local_aimissions'), 'badge bg-secondary text-white');

            $evactions = array();
            if ($ev->applied) {
                $evactions[] = html_writer::link(new moodle_url($baseurl,
                    array('action' => 'eventhide', 'eventid' => $ev->id, 'sesskey' => sesskey())),
                    get_string('manage_hide', 'local_aimissions'),
                    array('class' => 'btn btn-sm btn-outline-secondary'));
            } else {
                $evactions[] = html_writer::link(new moodle_url($baseurl,
                    array('action' => 'eventpublish', 'eventid' => $ev->id, 'sesskey' => sesskey())),
                    get_string('manage_publish', 'local_aimissions'),
                    array('class' => 'btn btn-sm btn-primary'));
            }
            $evactions[] = html_writer::link(new moodle_url($baseurl,
                array('action' => 'eventdelete', 'eventid' => $ev->id, 'sesskey' => sesskey())),
                get_string('manage_delete', 'local_aimissions'),
                array('class' => 'btn btn-sm btn-outline-danger'));

            echo html_writer::div(
                html_writer::tag('span', '[' . s($typelabel) . '] ', array('class' => 'fw-bold'))
                . $statusbadge
                . html_writer::div(format_text((string)$ev->body, FORMAT_PLAIN), 'mt-1')
                . html_writer::div(implode(' ', $evactions), 'mt-1'),
                'border rounded p-2 mb-2');
        }
    }
}

echo $OUTPUT->footer();

<?php
defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'AI client missions';

// Capabilities.
$string['aimissions:generate']  = 'Generate AI client missions';
$string['aimissions:review']    = 'Review and publish generated missions';
$string['aimissions:askclient'] = 'Ask the AI client a question';

// Privacy.
$string['privacy:metadata'] = 'The local_aimissions plugin forwards the project dossier (a fictional company and the history of generated missions) and student questions to the LLM through local_aifeedback. Student questions to the AI client are stored to display the conversation thread.';
$string['privacy:metadata:ticket'] = 'Questions a student asks the AI client, and the AI answers.';
$string['privacy:metadata:ticket:userid'] = 'The student who asked the question.';
$string['privacy:metadata:ticket:question'] = 'The question asked to the AI client.';
$string['privacy:metadata:ticket:answer'] = 'The AI client answer.';
$string['privacy:metadata:llm'] = 'Data sent to the LLM to generate missions and answer client questions.';
$string['privacy:metadata:llm:dossier'] = 'The project dossier (fictional company, sprint history, technologies).';
$string['privacy:metadata:llm:question'] = 'The student question forwarded to the LLM.';

// Settings.
$string['settings_heading']       = 'AI client missions';
$string['settings_intro']         = 'This plugin reuses the global LLM connection configured in the AI Feedback plugin (local_aifeedback). The settings below only tune mission generation.';
$string['setting_model']          = 'Generation model (optional)';
$string['setting_model_desc']     = 'Model of the load balancer catalogue used to generate missions, client messages and replies, and communication evaluations. Empty: the AI grading model. An inexpensive model is usually enough.';
$string['setting_maxsprints']     = 'Maximum sprints per project';
$string['setting_maxsprints_desc'] = 'Upper bound on the number of sprints a single project can accumulate (safety cap).';

// Persona profiles.
$string['persona_neutre']       = 'Neutral / cooperative';
$string['persona_exigeant']     = 'Demanding';
$string['persona_imprecis']     = 'Vague / imprecise';
$string['persona_versatile']    = 'Changes their mind often';
$string['persona_lent']         = 'Slow to respond';
$string['persona_nontechnique'] = 'Non-technical';

// Event types.
$string['event_besoin'] = 'Change of requirement';
$string['event_bug']    = 'Critical bug reported';
$string['event_rgpd']   = 'New regulation (GDPR)';
$string['event_budget'] = 'Budget cut';

// Mission / job status.
$string['status_pending'] = 'Pending';
$string['status_running'] = 'Running';
$string['status_done']    = 'Done';
$string['status_failed']  = 'Failed';
$string['mission_draft']     = 'Draft (hidden)';
$string['mission_published'] = 'Published';
$string['mission_archived']  = 'Archived';

// EFE bridge.
$string['efe_unavailable'] = 'The EFE notes plugin (local_efenotes) is not installed or not configured: enter the competency as free text; it will not be reported to EFE.';

// Generation errors.
$string['error_maxsprints']      = 'The maximum number of sprints for this project has been reached.';
$string['error_llm_invalid']     = 'The LLM did not return a usable mission (missing title, request or rubric).';
$string['error_assign_creation'] = 'Assignment creation failed.';

// Generation form.
$string['form_intro'] = 'Describe the teaching context, pick the competencies to work on, the level and the groups. The AI generates a client request (brief) for each group, posts it as a hidden assignment, and grades it automatically on submission. Review then publish from the "Generated sprints" screen.';
$string['form_target']           = 'Learning target';
$string['form_competency'] = 'Assessed competencies (EFE)';
$string['form_competency_help'] = 'One or more EFE referential competencies to work on. Their labels guide generation (without being named in the client request); their codes are set on the assignment for automatic reporting to EFE on grading, and shown at the top of its description, as on other assignments.';
$string['form_competency_choose'] = 'Search a competency…';
$string['form_competencylabel']  = 'Competency to work on';
$string['form_competencylabel_help'] = 'Describe the targeted competency (e.g. "Design a relational database"). The LLM will craft a business need that exercises it without naming it. (EFE unavailable: no competency reporting.)';
$string['form_level']            = 'Level';
$string['form_complexity']       = 'Complexity';
$string['complexity_easy']       = 'Introductory';
$string['complexity_medium']     = 'Intermediate';
$string['complexity_hard']       = 'Advanced';
$string['form_constraints']      = 'Number of constraints';
$string['form_persona']          = 'Client profile';
$string['form_persona_help']     = 'The personality of the fictional client. It colours the tone of the requests (and later their answers to questions). The profile is fixed when a group\'s project is created.';
$string['form_groups_heading']   = 'Target groups';
$string['form_groups_help']      = 'A distinct project (fictional company) is generated per group: missions differ between groups (anti-cheating individualisation).';
$string['form_nogroups']         = 'No group in this course. Create groups first (Participants → Groups): each group gets its own client company.';
$string['form_submit']           = 'Generate missions';
$string['error_nogroup'] = 'Select at least one group, or enter one to create.';
$string['error_nocompetency']    = 'Provide a competency (EFE referential or free-text label).';
$string['jobs_queued']           = '{$a} generation(s) queued. They will be processed at the next cron run.';

// Status page.
$string['status_title']          = 'Mission generation — status';
$string['status_newgeneration'] = '+ New sprint';
$string['status_managemissions'] = 'Show generated sprints';
$string['status_nojobs']         = 'No generation yet.';
$string['status_col_created']    = 'Started';
$string['status_col_status']     = 'Status';
$string['status_col_result']     = 'Mission';
$string['status_col_log']        = 'Log';

// Manage / publish page.
$string['manage_title'] = 'Generated sprints';
$string['manage_noprojects']     = 'No mission generated for this course.';
$string['manage_nogroup']        = 'No group';
$string['manage_col_sprint']     = 'Sprint';
$string['manage_col_title']      = 'Mission';
$string['manage_col_status']     = 'Status';
$string['manage_col_actions']    = 'Actions';
$string['manage_publish']        = 'Publish';
$string['manage_hide']           = 'Hide';
$string['manage_delete']         = 'Delete';
$string['manage_delete_confirm'] = 'Delete the mission "{$a}"? The associated assignment will be removed from the course, along with any student submissions and grades. The group project will roll back to the previous sprint (you can regenerate it). This action cannot be undone.';
$string['manage_deleted']        = 'Mission deleted.';
$string['manage_orphan']         = 'Assignment deleted (orphan)';

// Job deletion on the status page.
$string['status_col_actions']    = 'Actions';
$string['status_deletejob']      = 'Remove';

// Tickets — questions to the AI client.
$string['ticket_title']          = 'Questions to the client';
$string['ticket_navlabel']       = 'Contact the client';
$string['ticket_noproject']      = 'No project is associated with your group yet. The client will appear once a first mission has been published.';
$string['ticket_chooseproject']  = 'You belong to several projects. Choose the one to view:';
$string['ticket_empty']          = 'No question yet. Ask the client the first one!';
$string['ticket_pending']        = 'The client is thinking…';
$string['ticket_failed']         = 'The client could not answer right now. Please try again later.';
$string['ticket_yourquestion']   = 'Your question to the client';
$string['ticket_send']           = 'Send to the client';
$string['ticket_readonly']       = 'Read-only view (teacher).';
$string['manage_viewtickets']    = 'Client questions ({$a})';

// Privacy (additional fields).
$string['privacy:metadata:ticket:timecreated'] = 'The date of the question.';
$string['privacy:metadata:job']         = 'Mission generation jobs started by a teacher.';
$string['privacy:metadata:job:userid']  = 'The teacher who started the generation.';
$string['privacy:metadata:job:timecreated'] = 'The date the generation was started.';
$string['privacy:path:tickets']  = 'Questions to the AI client';
$string['privacy:path:jobs']     = 'Mission generations';

// Events (the client reaches out).
$string['error_event_noproject'] = 'The project targeted by the event could not be found.';
$string['event_title']           = 'Inject a client event';
$string['event_intro']           = 'The client reaches out with an unexpected situation. A communication consistent with the project is generated for each target, pending your publication.';
$string['event_noprojects']      = 'No project in this course. Generate at least one mission first.';
$string['event_type']            = 'Event type';
$string['event_target']          = 'Target';
$string['event_target_all']      = 'All groups / projects';
$string['event_hint']            = 'Detail (optional)';
$string['event_hint_ph']         = 'E.g. "the new constraint concerns minors\' data"';
$string['event_submit']          = 'Generate the event';
$string['status_eventjob']       = 'Event';
$string['manage_injectevent']    = '+ Inject an event';
$string['manage_events']         = 'Client events';
$string['event_published']       = 'Published';
$string['event_pending']         = 'Pending';

// Setting: "Communicate" competency.
$string['setting_commcomp']      = '"Communicate" competency code (EFE)';
$string['setting_commcomp_desc'] = 'EFE code of the communication competency (e.g. C01) reported when assessing client communication. Leave empty to disable this assessment.';

// Client communication assessment.
$string['manage_evalcomm']       = 'Assess communication';
$string['comm_title']            = 'Client communication assessment';
$string['comm_intro']            = 'Assess each student\'s communication from the messages they sent to the client. Review the proposed levels, correct them or set them aside if needed, then send them to EFE (the "Communicate" competency). A message the client blames only counts for its author.';
$string['comm_nocode']           = 'The "Communicate" competency code is not configured. Set it in the plugin settings (Administration → Local plugins → AI client missions) to enable this assessment.';
$string['comm_nostudents']       = 'No student in this project\'s group.';
$string['comm_col_student']      = 'Student';
$string['comm_col_tickets']      = 'Messages';
$string['comm_col_level']        = 'Level';
$string['comm_col_comment']      = 'Comment';
$string['comm_col_status']       = 'Status';
$string['comm_evaluate']         = 'Assess communication';
$string['comm_send']             = 'Send to EFE';
$string['comm_evaluated']        = '{$a} student(s) assessed.';
$string['comm_sent']             = '{$a} competency position(s) sent to EFE.';
$string['comm_sendfailed']       = '{$a} send(s) failed (see logs).';
$string['comm_status_draft']     = 'To send';
$string['comm_status_sent']      = 'Sent';
$string['comm_notickets']        = 'No usable message for this student.';
$string['comm_efelabel']         = 'Client communication — {$a}';
$string['colour_vert']           = 'Green';
$string['colour_bleu']           = 'Blue';
$string['colour_jaune']          = 'Yellow';
$string['colour_rouge']          = 'Red';

// Privacy (communication assessment).
$string['privacy:metadata:commeval']             = 'Assessments of a student\'s client communication (transversal competency).';
$string['privacy:metadata:commeval:userid']      = 'The assessed student.';
$string['privacy:metadata:commeval:colour']      = 'The level (colour) awarded.';
$string['privacy:metadata:commeval:score']       = 'The estimated score (0-100).';
$string['privacy:metadata:commeval:comment']     = 'The assessment comment.';
$string['privacy:metadata:commeval:timecreated'] = 'The date of the assessment.';
$string['privacy:path:commeval'] = 'Client communication assessments';
$string['privacy:metadata:ticket:reaction'] = 'The client reaction to the message (warning / breakup).';

// Settings: client reply delays.
$string['setting_replydelays']      = 'Client reply delays (per persona)';
$string['setting_replydelays_desc'] = 'One line per persona, format "code: min-max" in HOURS (e.g. "lent: 12-36"). The client draws a random delay in the range before replying. Codes: neutre, exigeant, imprecis, versatile, lent, nontechnique. Missing/invalid lines fall back to defaults.';
$string['setting_replyfactor']      = 'Global delay multiplier';
$string['setting_replyfactor_desc'] = 'Multiplies all reply delays. 1 = realistic (hours/days). Use a small value (e.g. 0.01) to TEST quickly, or a larger one to stretch further.';

// Asynchronous communication (student thread).
$string['ticket_waiting']    = 'Waiting for the client to reply (for {$a}).';
$string['ticket_delayhint']  = 'The client does not reply instantly: they take time to read you, like a real client. No need to keep nudging.';
$string['ticket_warned']     = 'Warning: the client has already reprimanded you. Stay professional.';
$string['ticket_ended']      = 'The client has ended the collaboration and no longer replies. Contact your teacher.';
$string['reaction_warning']  = 'warning';
$string['reaction_ended']    = 'breakup';
$string['event_resume']      = 'Resumed';

// Manage: client relationship status + actions.
$string['clientstatus_label']   = 'Client relationship:';
$string['clientstatus_active']  = 'active';
$string['clientstatus_warned']  = 'warned ({$a})';
$string['clientstatus_ended']   = 'broken off';
$string['reply_pending']        = 'reply pending ({$a})';
$string['forcereply']           = 'Trigger the reply now';
$string['forcereply_done']      = 'Client reply triggered (processed immediately).';
$string['resume_action']        = 'Force resume';
$string['resume_done']          = 'The project has been resumed.';
$string['resume_message']       = 'Hello, following your supervisor\'s intervention, I agree to resume our exchanges. Let\'s keep things constructive and professional from now on.';

// 0.8.0 : contexte pédagogique, compétences multiples, groupes, tuteur, duplication, barème.
$string['efe_loaderror'] = 'The EFE referential could not be loaded (EFE server unreachable): enter the competency as free text; it will not be reported to EFE.';
$string['form_pedagogicalcontext'] = 'Teaching context';
$string['form_pedagogicalcontext_help'] = 'What you expect from the generated subject: module or subject, concepts to use, teaching constraints (expected work, duration, deliverables), imposed technology choices (language, database, hardware…). Imposed choices appear in the request as a client constraint, never as the solution. Prefilled with the context of the course\'s latest sprint.';
$string['error_contexttoolong'] = 'The teaching context must not exceed {$a} characters.';
$string['form_aichat_heading'] = 'AI tutor';
$string['form_aichat'] = 'Enable the AI tutor for this sprint';
$string['form_aichat_help'] = 'Students get a tutor on the assignment page: it guides them (concepts, method, questions) without ever giving the solution. It knows the client request and a teaching brief built from the grading rubric, which it never sees; the brief is only used once you have approved it. Settings can be changed afterwards in the assignment.';
$string['form_aichatsearch'] = 'Tutor searches';
$string['form_aichatsearch_help'] = '<strong>None</strong>: the tutor only uses its own knowledge.<br><strong>Occasional web search</strong>: it may look up recent information (documentation, software version…).<br><strong>Hardware search</strong>: it looks for references and reads datasheets, for a hardware selection mission.<br>Searches require each student\'s personal key.';
$string['aichatsearch_none'] = 'None';
$string['aichatsearch_web'] = 'Occasional web search';
$string['aichatsearch_material'] = 'Hardware search';
$string['form_nogroups_create'] = 'No group in this course: create them below. Each group gets its own client company.';
$string['form_newgroups'] = 'New groups';
$string['form_newgroups_help'] = 'One group name per line. "Create these groups" adds them to the course and ticks them; enrol students afterwards (Participants → Groups). Names left here when generating are created too.';
$string['form_creategroups'] = 'Create these groups';
$string['groups_created'] = '{$a} group(s) created and ticked.';
$string['manage_duplicate'] = 'Duplicate';
$string['manage_tutor_badge'] = 'AI tutor';
$string['dup_title'] = 'Duplicate sprint {$a->sprint} "{$a->title}"';
$string['dup_intro'] = 'Reuse this sprint, written for "{$a->company}", for other groups. Assignments are created hidden, to review then publish.';
$string['dup_mode'] = 'Duplication mode';
$string['dup_mode_help'] = '<strong>Identical copy</strong>: same request, same rubric, same competencies, same tutor settings, no AI call. Only possible for a group at the same point: without a project (it then takes over this group\'s company), or following the same company and at the previous sprint.<br><strong>Adapt with AI</strong>: the mission is rewritten for each group\'s company (created if needed): same needs, same constraints, same rubric, but different texts from one group to another. One generation per group, tracked on the status page.';
$string['dup_mode_copy'] = 'Identical copy';
$string['dup_mode_adapt'] = 'Adapt with AI to each group\'s company';
$string['dup_targets'] = 'Target groups';
$string['dup_nogroups'] = 'No other group in this course.';
$string['dup_reason_samegroup'] = 'source group';
$string['dup_reason_othercompany'] = 'another company: copy impossible, adaptation possible';
$string['dup_reason_othersprint'] = 'not at sprint {$a}: copy impossible, adaptation possible';
$string['dup_submit'] = 'Duplicate';
$string['dup_error_notarget'] = 'Tick at least one group.';
$string['dup_error_ineligible'] = 'Identical copy impossible for: {$a}. Choose "Adapt with AI" for these groups.';
$string['dup_done_copy'] = '{$a} sprint(s) copied: hidden assignments, to review then publish.';
$string['error_adapt_nosource'] = 'The sprint to adapt no longer exists.';
$string['setting_scalename'] = 'Assignment scale';
$string['setting_scalename_desc'] = 'Name of the scale used to grade generated assignments (course scale, else site scale). It must contain the 4 AI grading levels (Maîtrise insuffisante, Maîtrise fragile, Maîtrise satisfaisante, Très bonne maîtrise) for the grade to be set automatically. Empty: graded out of 100.';

// Load balancer (asynchronous generations)
$string['comm_evaluating']       = 'Evaluation started for {$a} student(s): results appear as they arrive.';
$string['comm_status_pending']   = 'Evaluation in progress';
$string['comm_status_failed']    = 'Evaluation failed';
$string['status_commevaljob']    = 'Communication evaluation';

// 0.9.2 : réaction au compte des seuls messages en cause, évaluations corrigeables,
// limites de messages, reprise après un échec, suppression d'un projet.
$string['reaction_message']      = 'message at fault';
$string['ticket_closed']         = 'Message closed by the teacher, with no reply from the client.';
$string['ticket_pages']          = 'The latest messages are on the first page.';
$string['ticket_limit_pending']  = 'You already have {$a} message(s) waiting: give the client time to reply before writing again.';
$string['ticket_limit_day']      = 'You have sent the client {$a} messages in 24 hours: wait until tomorrow to write again, and group your questions.';
$string['setting_maxpending']    = 'Pending messages per student';
$string['setting_maxpending_desc'] = 'How many messages a student may leave unanswered before having to wait for the client\'s reply. 0: no limit.';
$string['setting_maxperday']     = 'Messages per student per day';
$string['setting_maxperday_desc'] = 'How many messages a student may send to the client of a given project in 24 hours. 0: no limit.';
$string['manage_groupdeleted']   = 'group deleted';
$string['error_groupdeleted']    = 'The group of this mission has been deleted.';
$string['dup_reason_busy']       = 'a generation is in progress for this group: copy impossible for now';
$string['reply_failed']          = 'The client\'s last reply failed ({$a}). The messages are still waiting: use "Trigger the reply now" to start it again.';
$string['forcereply_running']    = 'A client reply is already being written.';
$string['forcereply_none']       = 'No message is waiting for a reply.';
$string['closepending']          = 'Close pending messages';
$string['closepending_confirm']  = 'Close the pending messages of {$a}? The client will not reply to them; they stay visible in the thread.';
$string['closepending_done']     = '{$a} message(s) closed.';
$string['deleteproject']         = 'Delete the project';
$string['deleteproject_confirm'] = 'Delete the project {$a}? The company, the message thread, the events and the communication evaluations will be permanently erased. The assignments stay in the course, with their submissions and grades. If the group still exists, its next mission will start from a new company.';
$string['deleteproject_done']    = 'Project deleted. Its assignments are still in the course.';
$string['comm_uptodate']         = 'No new message since the last evaluations: nothing to redo.';
$string['comm_edit']             = 'Correct';
$string['comm_edit_title']       = 'Communication of {$a}';
$string['comm_edited']           = 'Evaluation corrected: it is ready to be sent to EFE.';
$string['comm_redo']             = 'Redo';
$string['comm_discard']          = 'Set aside';
$string['comm_restore']          = 'Take back';
$string['comm_score']            = 'Score (0 to 100)';
$string['comm_score_range']      = 'The score ranges from 0 to 100.';
$string['comm_status_discarded'] = 'Set aside (not sent)';
$string['comm_status_edited']    = 'corrected';
$string['comm_outdated']         = 'The thread has changed since this evaluation.';
$string['comm_blamed']           = '{$a} message(s) at fault for the client: level capped';
$string['comm_blameunknown']     = 'The client blamed the team without saying whom: check the thread. The level does not take it into account.';
$string['privacy:metadata:commeval:edited'] = 'Whether the teacher corrected the suggested evaluation.';

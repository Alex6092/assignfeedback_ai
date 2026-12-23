<?php
defined('MOODLE_INTERNAL') || die();

$string['pluginname']         = 'AI Feedback';
$string['privacy:metadata']   = 'The AI Feedback plugin stores student submission text sent to an external LLM and the resulting feedback JSON. When the course VM check is enabled for an assignment, it also stores, with each submission, a frozen copy of the evidence read from the student\'s course VM (commands run, logins, services, modified files, state checks) and sends a summary of it to the LLM.';

$string['enabled']      = 'AI Feedback';
$string['enabled_help'] = 'If enabled, the assignment is corrected by an AI that can leave feedback comments for each submission.';

$string['default']                  = 'Enabled by default';
$string['default_help']             = 'If set, AI Feedback will be active for all new assignments.';
$string['sharedconfignote']         = 'Shared settings (AI load balancer, grading model, vision, binaries) are managed in the <em>AI feedback (shared library)</em> plugin — see <strong>Site administration → Plugins → Local plugins → AI feedback (shared library)</strong>.';
$string['apiurl']                   = 'External API URL';
$string['apiurl_help']              = 'By default, submissions are graded through the school AI load balancer. If the box is ticked and the URL filled in, this assignment is graded directly by this OpenAI Chat Completions compatible API (e.g. https://api.openai.com/v1/chat/completions), bypassing the load balancer. Then also fill in the model and the key of this API.';
$string['model']                    = 'Model';
$string['model_help']               = 'Without an external API: identifier of another model of the load balancer catalogue (it must be declared there, see the "AI server status" page). With an external API: model of that API (e.g. gpt-4o-mini). Without override: the site AI grading model.';
$string['apikey']                   = 'External API key';
$string['apikey_help']              = 'Secret key of the external API, sent as "Authorization: Bearer ...". Ignored without an external API: the load balancer uses the site key. The value is encrypted at rest.';
$string['apiurl_override']          = 'Grade with an external API (bypass the load balancer)';
$string['model_override']           = 'Force a model';
$string['apikey_override']          = 'Set the external API key';
$string['defaultsystemprompt']      = 'Default system prompt';
$string['defaultsystemprompt_help'] = 'Used when no assignment-level prompt is defined.';
$string['pdftotextpath']            = 'Path to pdftotext binary';
$string['pdftotextpath_help']       = 'Absolute path to the pdftotext executable (poppler-utils package). Leave empty to auto-detect in /usr/bin, /usr/local/bin, etc.';

// === Automatic grade reporting (1.9.0) ===
$string['autograde']            = 'Apply the grade proposed by the AI automatically';
$string['autograde_help']       = 'Ticked: the AI assesses the submission and its grade is written straight to the gradebook.

Unticked: the AI still assesses the submission and writes its feedback, but you enter the grade. The grade the AI proposes is shown to you in the grading interface without being applied. Students see the feedback (strengths, improvements, comments) but neither the level nor the score proposed by the AI: your grade is the one that counts.

If the assignment is graded with a rubric (Advanced grading), the AI fills in the rubric: one level and one remark per criterion. Ticked, this rubric gives the grade. Unticked, it is filled in for you and you have to save it.

A grade or a rubric that you have saved is never replaced: the next correction is only proposed to you. The grade is also only proposed when the work contains a text that tries to influence the correction; the student then sees nothing until you have validated it.

EFE reporting does not depend on this setting: it happens as soon as a grade is given, by the AI or by you.';
$string['autograde_proposed']   = 'Grade proposed by the AI: {$a}. It is not applied automatically: enter the grade yourself.';
$string['autograde_kept']       = 'Grade proposed by the AI: {$a}, for information. For the AI to grade this work itself, clear your grade first, then run the correction again.';
$string['autograde_off']        = 'The grade is not applied automatically for this assignment: enter it yourself.';
$string['autograde_off_badge']  = 'grade to enter';
$string['commentafterdue']      = 'AI comment visible only after the due date';
$string['commentafterdue_help'] = 'Unticked: students read the AI comment as soon as their work is marked.

Ticked: the grade is given and shown as usual, but students read the comment (strengths, improvements, level, competencies) only once the due date has passed. Until then, a message gives them this date. It is useful when they can still change their submission, or when other students have not submitted yet.

The date used is the later of the due date of the assignment and that of the student (override or extension). Without a due date, this option has no effect.

Two texts leave with the grade and are therefore not held back:

* the levels and remarks of the rubric, which Moodle shows itself. To hide the remarks, untick their display to students in the rubric options;
* the comment reported to EFE. To delay it, also tick "Report to EFE only after the due date".';
$string['commentlater']         = 'The comment on your work will be visible after the due date, from: {$a}.';
$string['commentlater_teacher'] = 'The student sees the grade, but will read this comment only after the due date, from: {$a}.';
$string['verdict_by_teacher']   = 'Graded by your teacher';

// === Moodle rubric filled in by the AI (2.4.0) ===
$string['gridcriterion']        = 'Criterion';
$string['gridlevel']            = 'Proposed level';
$string['grid_badge']           = 'rubric to confirm';
$string['grid_prefilled']       = 'The AI has filled in the rubric: {$a}. Check it, change it if needed, then save to give the grade. Until then, the student sees neither the rubric nor the grade. Moodle may say that the rubric definition was changed: ignore this message.';
$string['grid_held']            = 'A submitted PDF comes from a known generator: the grade is not applied. The AI has filled in the rubric: {$a}. Check it, change it if needed, then save to give the grade. Moodle may say that the rubric definition was changed: ignore this message.';
$string['grid_held_flag']       = 'The work contains a text that tries to influence the correction (see the report): the grade is not applied. The AI has filled in the rubric: {$a}. Check it, change it if needed, then save to give the grade. Until then, the student sees nothing. Moodle may say that the rubric definition was changed: ignore this message.';
$string['grid_held_source']     = 'The repository read may not be this student\'s (see the agent\'s file): the grade is not applied. The AI has filled in the rubric: {$a}. Review it, correct it if needed, then save to award the grade.';
$string['grid_held_teacher']    = 'You have already graded this work without filling in the rubric: your grade is kept. The AI has filled in the rubric: {$a}. Save it only if it must replace your grade.';
$string['grid_kept']            = 'You have already filled in the rubric for this submission: it is kept. This is what the AI proposes, for information.';
$string['grid_validated']       = 'A teacher has saved the rubric. This is what the AI had proposed: {$a}.';

// Project review agent (local_projectreview, 2.5.0)
$string['agentmode']            = 'In-depth correction by the agent';
$string['agentmode_help']       = 'For projects and large submissions. The agent reads the GitHub repository linked in the submission (online text or submission comment), or the submitted archive and files. It investigates each criterion of the assignment\'s rubric separately, then quotes the files, lines and commits it relies on.

Each criterion is assessed twice, separately. If the two opinions differ, the agent compares them and decides.

If "Automatically apply the grade proposed by the AI" is ticked, the grade is applied without any action from you, except in three cases: a criterion could not be assessed, the work contains a text that tries to influence the correction, or a PDF comes from a known generator. The grade is then only proposed, and the student sees nothing until you validate it. A grade you have entered is never replaced.

Allow several minutes per submission. Without a rubric, the agent investigates each competency chosen in the "EFE competencies" section of the assignment.';
$string['agentharmony']         = 'Harmonise the class before applying grades';
$string['agentharmony_help']    = 'Ticked: the agent\'s grades wait until every submission has been handed in and corrected. The agent then compares the submissions criterion by criterion. If it finds two similar pieces of work assessed differently, it reads the submission concerned again before deciding, and the grades are then applied.

A student who can still submit is waited for. To stop waiting, use the "Harmonise without waiting" button on the AI feedback management page. A later submission will be compared with the others, without changing the grades already applied.

Unticked: each grade is applied as soon as the submission is corrected.';
$string['agent_harmony']        = 'This submission is waiting for the rest of the class, or for your answers to the agent\'s questions about the marking scheme: its levels and grade may still change. The student sees nothing for now.';
$string['agent_harmony_link']   = 'See where the class stands';
$string['agent_harmony_badge']  = 'waiting for the class';
$string['agentnotes']           = 'Hints for the agent';
$string['agentnotes_help']      = 'Optional. Say where to look and what to watch for, criterion by criterion if needed. Example: "Tests: tests/ folder, at least one test per class. The lib/ folder is provided by the teacher, do not assess it."';
$string['agentreread']          = 'Read every work again and restart';
$string['agentreread_desc']     = 'The agent reviews the repository as it was when submitted. If students kept working on it, have it read again. The restarts above keep the version already read.';
$string['agent_awaiting']       = 'Your work is being graded by your teacher.';
$string['agent_unsure']         = 'The agent could not assess {$a} item(s) for lack of evidence: see its file before grading.';
$string['agent_flag']           = 'The work contains a text that tries to influence the correction: the grade is not applied. See the report.';
$string['agent_pdf']            = 'A submitted PDF comes from a known generator: the grade is not applied.';
$string['agent_source']         = 'The repository read may not be this student\'s: the grade is not applied. See the agent\'s file.';
$string['agent_teacher']        = 'You have already graded this submission: your grade is kept.';
$string['agent_arbitrated']     = 'The agent\'s two opinions differed on {$a} criterion(s). It made a decision: review these first in its file.';
$string['grid_incomplete']      = 'The agent has pre-filled the rubric, except for the criteria it could not assess for lack of evidence. Complete them, review the rest, then save to give the grade. Until then, the student sees neither the rubric, nor the comment, nor the grade.';
$string['grid_unsure']          = 'For you to check';
$string['gridmismatch']         = 'The AI\'s answer does not match the assignment\'s rubric (missing criterion, or rubric changed during the correction).';
$string['gradenotsaved']        = 'Moodle refused the grade calculated from the rubric.';

// === Vision ===
$string['vision_heading']               = 'Vision (image reading)';
$string['vision_enabled']               = 'Send images to the model';
$string['vision_enabled_help']          = 'If enabled, images found in submissions (PDFs with illustrations, embedded images in the online editor, PNG/JPEG attachments, etc.) are sent to the LLM together with the text. Requires a multimodal model in LM Studio.';
$string['vision_enabled_override']      = 'Override the site vision setting';
$string['maximagespersubmission']       = 'Maximum images per submission';
$string['maximagespersubmission_help']  = 'Global cap on images sent to the LLM for a single student submission. Controls context size and generation time. Default: 5.';
$string['imagemindimension']            = 'Minimum image dimension (pixels)';
$string['imagemindimension_help']       = 'Images extracted from a PDF whose width OR height is below this value are skipped (filters out decorative thumbnails). Default: 200.';
$string['pdftoppmpath']                 = 'Path to pdftoppm binary';
$string['pdftoppmpath_help']            = 'Absolute path to the pdftoppm executable (poppler-utils), used to rasterise PDF pages that contain images. Leave empty for auto-detection.';
$string['pdfimagespath']                = 'Path to pdfimages binary';
$string['pdfimagespath_help']           = 'Absolute path to the pdfimages executable (poppler-utils), used to detect pages containing images. Leave empty for auto-detection.';

$string['systemprompt']           = 'System prompt';
$string['systemprompt_help']      = 'Instructions sent to the AI as the system role.';
$string['exercise']               = 'Exercise statement';
$string['exercise_help']          = 'The exercise text the student had to answer.';
$string['expectedanswer']         = 'Expected answer / marking scheme';
$string['expectedanswer_help']    = 'Reference answer the AI uses to evaluate submissions.';

$string['nofeedback']            = 'No AI feedback generated yet.';
$string['feedbackerror']         = 'Error reading AI feedback. Please regenerate.';
$string['generate']              = 'Generate AI feedback';
$string['regenerate']            = 'Regenerate AI feedback';
$string['strengths']             = 'Strengths';
$string['improvements']          = 'Areas for improvement';
$string['detailedfeedback']      = 'Detailed feedback';
$string['competency_scores']     = 'Competency scores';
$string['competency']            = 'Competency';
$string['mastery_level']         = 'Mastery level';
$string['commentary']            = 'Commentary';
$string['score']                 = 'Score';
$string['showscore']             = 'Show the /100 score to students';
$string['showscore_help']        = 'If disabled (default), students only see the mastery level and the feedback, without the numeric score or the progress bar. Teachers always see the score. Prevents students from chasing "100/100" when mastery is already achieved. The Moodle grade (gradebook) is not affected.';
$string['submitdelay']           = 'Wait before marking a submission that can still change (minutes)';
$string['submitdelay_help']      = 'While the student can still change the submission, the correction waits for this time, and each new save restarts it: only the latest version is marked. A final submission ("Submit assignment" button, cut-off date passed) is marked at once, and so is a relaunch by a teacher. 0: never wait. Maximum: 60.';
$string['flag']                  = 'Alert';

$string['imagesubmission'] = '(The response is in the attached images)';
$string['pdfgeneratorbadge'] = 'Generation tool detected';
$string['pdfgeneratornotice'] = 'Generation tool reported in the PDF metadata: {$a}. The AI grade proposal is capped at the “Maîtrise fragile” level.';
$string['pdfgradecapped'] = 'The AI grade proposal was capped at the “Maîtrise fragile” level because of the generation tool reported in the PDF metadata.';
$string['unreadablepdf'] = 'PDF reading was incomplete. Automatic grading was stopped. File(s): {$a}.';
$string['nothingread']           = 'Nothing could be read in this submission: empty file, too large, or unsupported format ({$a}). The work is not graded. Open it and grade it yourself, or ask the student for a PDF.';
$string['nothingsubmitted']      = 'This submission has no readable text or file. The work is not graded: open it and grade it yourself.';
$string['unreadbadge']           = 'Unread files';
$string['unreadnotice']          = 'The AI did not read part of the submission: {$a}. It was told so, but open these files before you rely on its grade.';
$string['unreadpictures']        = '{$a->file}: {$a->count} picture(s) of the document';
$string['unreadmore']            = '{$a->file}: {$a->count} more file(s)';
$string['teamnotice']            = 'Group submission: the AI marked this work once, and every member gets the same feedback and the same grade. You can change the grade of one student: it will be kept.';
$string['noconfiguration']       = 'AI Feedback is not configured for this assignment.';
$string['generationerror']       = 'Error calling the AI. Check the service connection (URL, key, model).';
$string['apicalldetail']         = 'AI call failed: {$a}';
$string['generationsuccess']     = 'AI feedback generated successfully.';
$string['generationpending']     = 'AI feedback generation in progress…';
$string['waiting_student']       = 'Your submission is saved. It will be marked in a few minutes. If you change it before then, the latest version will be marked.';
$string['waiting_teacher']       = 'The correction will start around {$a}: the student can still change the submission, and only the latest version will be marked. To start now, use "Retry" on the management page.';
$string['generationfailed']      = 'Generation failed';
$string['queued']                = 'Feedback added to the generation queue.';
$string['queuedcount']           = '{$a} generation(s) added to the queue.';
$string['lockcontention']        = 'Another AI call is in progress, will retry later.';

$string['taskname']              = 'Deferred AI feedback generation';

// Manage page
$string['manage']                = 'Manage';
$string['managepagetitle']       = 'AI feedback management';
$string['student']               = 'Student';
$string['status']                = 'Status';
$string['attempts']              = 'Attempts';
$string['lasterror']             = 'Last error';
$string['lastupdate']            = 'Last update';
$string['actions']               = 'Actions';
$string['retry']                 = 'Retry';
$string['statuspending']         = 'In progress';
$string['statuswaiting']         = 'Waiting for the final version';
$string['statusgenerated']       = 'Generated';
$string['statusfailed']          = 'Failed';
$string['nofbrow']               = 'No row';
$string['nosubmissions']         = 'No submitted submissions for this assignment.';
$string['failuresall']           = 'See the failed AI corrections in all my courses';
$string['requeuefailed']         = 'Retry failed';
$string['requeueall']            = 'Regenerate all';
$string['requeue_desc']          = 'A grade or a rubric that you saved is never replaced: the new correction is then only proposed to you.';
$string['requeuemissing']        = 'Generate for submissions without feedback';
$string['countgenerated']        = '{$a} generated';
$string['countpending']          = '{$a} in progress';
$string['countfailed']           = '{$a} failed';

// === Course VM check (2.3.0, local_proxmoxvm) ===
$string['task_collectvm']        = 'Inspect the course VM of a submission (AI feedback)';
$string['vmcheck']               = 'Check the student\'s course VM';
$string['vmcheck_help']          = 'Requires the Proxmox VM plugin (local_proxmoxvm) and lab verification enabled in the course. At each submission, the student\'s course VM is inspected through its guest agent: commands actually typed (with their time), sudo, packages, logins, services, modified files, plus the state checks below, run as root in the VM. A stopped VM is started for that, without being opened to the student. The AI compares the report with this evidence: a step of the report that the VM does not confirm is not proven and weighs on the grade. The evidence is frozen at submission and reused when the correction is run again; "Check the VM again" on the management page takes a new one. Group submission: the VM inspected is that of the student who submitted the work. Students are told on the assignment page.';
$string['vmcheck_courseoff']     = 'Lab verification is not enabled in this course (Proxmox VM plugin, course VMs page): the VM will not be inspected and the AI grades the report alone.';
$string['vmwindow']              = 'Activity read (hours before the submission)';
$string['vmwindow_help']         = 'Commands and events of the VM read before the submission. 0: since the assignment opened ("Allow submissions from"), or 7 days without that date. The course VM serves several labs in a row: keep the window to the lab.';
$string['vmchecks']              = 'State checks run in the VM';
$string['vmchecks_help']         = 'One check per block: a [label], the command (cmd:), and optionally one or more expected results (attendu: or expect:, all must hold). Each command runs as root with bash, 15 s at most; prefer read-only commands.

Expected result: plain text = the output contains it (case and spaces ignored; "active" is also in "inactive", so use re:^active$ or exit:0 there); re:regex = the output matches; exit:N = the exit code is N; ! in front negates. Without expected result, the output is given to the AI for information. Lines starting with # are comments.

<pre>
[fail2ban active]
cmd: systemctl is-active fail2ban
attendu: re:^active$

[SSH root login disabled]
cmd: sshd -T | grep -i ^permitrootlogin
attendu: permitrootlogin no

[Port 443 listening]
cmd: ss -tlnp
attendu: re::443\b

[Firewall]
cmd: ufw status verbose
attendu: Status: active
attendu: !23/tcp

[Routing]
cmd: sysctl -n net.ipv4.ip_forward; ip route

[Package installed]
cmd: dpkg -s apache2
attendu: exit:0
</pre>
Other ideas: nft list ruleset, iptables -S, fail2ban-client status sshd, stat -c %a /etc/shadow, id student, apache2ctl -S, curl -s http://localhost.';
$string['vmexpected']            = 'Commands expected in the VM history';
$string['vmexpected_help']       = 'One per line: a command fragment (e.g. "ufw enable"), or re:regex. The AI and the teacher panel tell which ones are found in the history of the VM.';
$string['vmscript']              = 'Analysis script run in the VM';
$string['vmscript_help']         = 'Bash script run as root in the VM at each inspection, before the checks above: 60 s and 12,000 bytes at most, 32 KB of output read. Use it for finer analyses than a single command (loops, conditions, several files). Students are root in their VM and can read this script: keep the expected values in the checks above ("attendu:"), which stay in Moodle. Available functions:
<ul>
<li><code>ok "label" ["detail"]</code>: passed point;</li>
<li><code>ko "label" ["detail"]</code>: failed point;</li>
<li><code>info "label" "text"</code>: information for the AI;</li>
<li><code>check "label" command</code>: passed if the command returns 0, its output becomes the detail. Quoted, the command may hold pipes and &amp;&amp;.</li>
</ul>
Each point shows in the teacher panel and counts as a check for the AI; the rest of the output is given to it as is. Prefer read-only commands.
<pre>
check "fail2ban active" systemctl is-active --quiet fail2ban
check "sshd jail" fail2ban-client status sshd

v=$(sshd -T 2&gt;/dev/null | awk \'/^permitrootlogin/ {print $2}\')
[ "$v" = "no" ] &amp;&amp; ok "SSH root login denied" || ko "SSH root login denied" "permitrootlogin $v"

for port in 22 80 443; do
  ss -tln | grep -q ":$port " &amp;&amp; ok "Port $port listening" || ko "Port $port listening"
done

check "UFW active" "ufw status | grep -q \'Status: active\'"
info "UFW rules" "$(ufw status numbered)"
echo "--- Routes ---"; ip route
</pre>';
$string['vmchecks_errors']       = 'Some VM check settings cannot be used and are ignored:';
$string['vmbadge']               = 'VM';
$string['vmbadge_collecting']    = 'VM…';
$string['vmbadge_title']         = 'Report commands confirmed: {$a->claimed}; checks passed: {$a->checks}; AI verdict: {$a->verdict}';
$string['vmstatus_collecting']   = 'VM inspection in progress';
$string['vmstatus_ok']           = 'VM inspected';
$string['vmstatus_busy']         = 'VM not inspected: no free start slot';
$string['vmstatus_novm']         = 'No ready course VM for this student';
$string['vmstatus_disabled']     = 'Lab verification off in the course';
$string['vmstatus_stopped']      = 'VM stopped';
$string['vmstatus_noagent']      = 'The VM guest agent does not answer';
$string['vmstatus_error']        = 'VM inspection error';
$string['vmstatus_timeout']      = 'VM inspection not finished in time';
$string['vmstatus_reset']        = 'VM reset: the student\'s work is no longer in it';
$string['vmstatus_unavailable']  = 'Proxmox VM plugin missing';
$string['vmstatus_notcollected'] = 'VM not inspected for this submission';
$string['vmverdict_concordant']  = 'Consistent with the VM';
$string['vmverdict_partiel']     = 'Partly confirmed';
$string['vmverdict_discordant']  = 'Not consistent with the VM';
$string['vmverdict_indetermine'] = 'Undetermined';
$string['vmverdict_pass']        = 'Passed';
$string['vmverdict_fail']        = 'Failed';
$string['vmverdict_info']        = 'Information';
$string['vmverdict_notrun']      = 'Not run';
$string['vmpanel']               = 'Course VM check';
$string['vmpanel_collected']     = 'inspected on {$a}';
$string['vmpanel_window']        = 'activity from {$a->from} to {$a->to}';
$string['vmpanel_woke']          = 'VM started for the inspection';
$string['vmpanel_fulltrace']     = 'Full inspection';
$string['vmpanel_notproven']     = 'Not proven or contradicted:';
$string['vmpanel_notanalysed']   = 'The comparison with the report is made at the next correction.';
$string['vmpanel_foreignhosts']  = 'Prompts of another host in the report: {$a}';
$string['vmpanel_foreignusers']  = 'Prompt accounts that do not exist in the VM: {$a}';
$string['vmpanel_ipmissing']     = 'The VM address ({$a}) does not appear in the report.';
$string['vmpanel_activity']      = 'Activity: {$a->commands} timed command(s) from {$a->first} to {$a->last} ({$a->days} day(s)), {$a->untimed} untimed history line(s).';
$string['vmpanel_noactivity']    = 'Activity: no timed command in the window ({$a} untimed history line(s)).';
$string['vmpanel_checks']        = 'State checks: {$a->pass}/{$a->graded} passed';
$string['vmpanel_script']        = 'Analysis script: {$a->pass}/{$a->graded} point(s) passed';
$string['vmpanel_scriptoutput']  = 'Script output';
$string['vmpanel_check']         = 'Check';
$string['vmpanel_expected']      = 'Expected';
$string['vmpanel_result']        = 'Result';
$string['vmpanel_output']        = 'Output';
$string['vmpanel_claimed']       = 'Commands quoted in the report: {$a->found}/{$a->total} found in the VM';
$string['vmpanel_claimed_none']  = 'No command recognised in the report.';
$string['vmpanel_expectedhist']  = 'Expected in the history: {$a->found}/{$a->total} found';
$string['vmpanel_timeline']      = 'VM timeline ({$a} events)';
$string['vmflag_tptrace_missing']   = 'Traceability kit missing in the VM';
$string['vmflag_journal_volatile']  = 'Non-persistent system journal';
$string['vmflag_no_journalctl']     = 'No systemd journal';
$string['vmflag_history_devnull']   = 'Shell history sent to /dev/null for';
$string['vmflag_history_disabled']  = 'Shell history switched off in';
$string['vmflag_files_truncated']   = 'Modified files list truncated';
$string['vmflag_output_truncated']  = 'Inspection output truncated';
$string['vmflag_vm_restored']       = 'VM reset or created again: nothing is known before';
$string['vmmatch_exact']         = 'found';
$string['vmmatch_similar']       = 'similar command found';
$string['vmmatch_untimed']       = 'only in the untimed history';
$string['vmmatch_none']          = 'not in the VM';
$string['vmmatch_unknown']       = 'not compared';
$string['vmcolumn']              = 'Course VM';
$string['vmrecheck']             = 'Check the VM again';
$string['vmrecheckall']          = 'Check all VMs again';
$string['vmrecheck_desc']        = 'The other actions reuse the VM evidence frozen at submission. "Check the VM again" inspects the VM now (its current state), then runs the correction again.';
$string['vmstudentnotice']       = 'For this assignment, the commands you run on your course VM are recorded, and the state of the VM is checked when your work is marked (the VM may be started automatically for that).';

<?php
/** Read-only authorization snapshot for the synthetic retrieval benchmark. Contains no secret. */
define('CLI_SCRIPT', true);
require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');
[$options, $unknown] = cli_get_params(['cmid' => null, 'userid' => null, 'help' => false], ['h' => 'help']);
if ($unknown || $options['help'] || !$options['cmid'] || !$options['userid']) {
    cli_writeln('php local/courserag/cli/evaluation_manifest.php --cmid=TP_TEST --userid=STUDENT_TEST');
    exit($options['help'] ? 0 : 1);
}
$user = $DB->get_record('user', ['id' => (int)$options['userid'], 'deleted' => 0, 'suspended' => 0], '*', MUST_EXIST);
\core\session\manager::set_user($user);
[$course, $cm] = get_course_and_cm_from_cmid((int)$options['cmid']);
$context = context_course::instance($course->id);
if (!is_enrolled($context, $user, '', true) || !$cm->uservisible || $cm->modname !== 'assign') {
    cli_error('Use an enrolled test student and an accessible assignment.');
}
$sources = \local_courserag\manager::allowed((int)$course->id, (int)$cm->id, (int)$user->id);
echo json_encode(['instance' => \local_courserag\client::instance(), 'course_id' => (int)$course->id,
    'allowed' => array_values(array_map(['\local_courserag\retrieval', 'reference'], $sources))],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

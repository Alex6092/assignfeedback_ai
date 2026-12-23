<?php
defined('MOODLE_INTERNAL') || die();

/**
 * Ajoute « Corrections IA en échec » au menu du cours quand il y en a, pour qui
 * peut noter.
 *
 * @param navigation_node $parentnode
 * @param stdClass        $course
 * @param context_course  $context
 */
function local_aifeedback_extend_navigation_course(navigation_node $parentnode, stdClass $course, context_course $context) {
    if (!has_any_capability(array('mod/assign:grade', 'mod/quiz:grade'), $context)) {
        return;
    }
    $cache = cache::make('local_aifeedback', 'failurecount');
    $count = $cache->get((int)$course->id);
    if ($count === false) {
        $count = count(\local_aifeedback\failures::find((int)$course->id));
        $cache->set((int)$course->id, $count);
    }
    if (!$count) {
        return;
    }
    $parentnode->add(
        get_string('failures_nav', 'local_aifeedback', $count),
        new moodle_url('/local/aifeedback/failures.php', array('courseid' => (int)$course->id)),
        navigation_node::TYPE_SETTING,
        null,
        'localaifeedbackfailures',
        new pix_icon('i/warning', '')
    );
}

/**
 * Ajoute « Relancer la correction IA » au menu d'un test dont des questions
 * ont déjà été corrigées par IA, pour qui peut noter ce test.
 *
 * @param settings_navigation $settingsnav
 * @param context $context
 */
function local_aifeedback_extend_settings_navigation(settings_navigation $settingsnav, $context) {
    global $DB;
    if (!($context instanceof context_module)) {
        return;
    }
    // Pas de empty()/isset() sur $PAGE->cm : moodle_page l'expose par __get()
    // sans __isset(), empty() y vaut donc toujours true.
    $cm = $settingsnav->get_page()->cm;
    if (!$cm || $cm->modname !== 'quiz' || (int)$cm->id !== (int)$context->instanceid) {
        return;
    }
    if (!has_capability('mod/quiz:grade', $context)) {
        return;
    }
    $hasgradings = $DB->record_exists_sql("
        SELECT 1
          FROM {local_aifeedback_qgrading} g
          JOIN {question_attempts} qa ON qa.id = g.questionattemptid
          JOIN {quiz_attempts} qza ON qza.uniqueid = qa.questionusageid
         WHERE qza.quiz = :quizid", array('quizid' => (int)$cm->instance));
    if (!$hasgradings) {
        return;
    }
    $node = $settingsnav->get('modulesettings');
    if (!$node) {
        return;
    }
    $node->add(
        get_string('regrade_nav', 'local_aifeedback'),
        new moodle_url('/local/aifeedback/regrade.php', array('cmid' => (int)$cm->id)),
        navigation_node::TYPE_SETTING,
        null,
        'localaifeedbackregrade',
        new pix_icon('i/reload', '')
    );
}

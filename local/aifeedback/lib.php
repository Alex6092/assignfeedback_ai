<?php
defined('MOODLE_INTERNAL') || die();

/**
 * Ajoute « Relancer la correction IA » au menu d'un test dont des questions
 * ont déjà été corrigées par IA, pour qui peut noter ce test.
 *
 * @param settings_navigation $settingsnav
 * @param context $context
 */
function local_aifeedback_extend_settings_navigation(settings_navigation $settingsnav, $context) {
    global $DB, $PAGE;
    if (!($context instanceof context_module) || empty($PAGE->cm) || $PAGE->cm->modname !== 'quiz') {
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
         WHERE qza.quiz = :quizid", array('quizid' => (int)$PAGE->cm->instance));
    if (!$hasgradings) {
        return;
    }
    $node = $settingsnav->get('modulesettings');
    if (!$node) {
        return;
    }
    $node->add(
        get_string('regrade_nav', 'local_aifeedback'),
        new moodle_url('/local/aifeedback/regrade.php', array('cmid' => (int)$PAGE->cm->id)),
        navigation_node::TYPE_SETTING,
        null,
        'localaifeedbackregrade',
        new pix_icon('i/reload', '')
    );
}

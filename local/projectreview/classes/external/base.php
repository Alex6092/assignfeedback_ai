<?php
namespace local_projectreview\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use local_projectreview\questions;

/** Accès commun aux services de la page des questions : correcteurs du devoir seulement. */
abstract class base extends external_api {

    protected static function question(int $id): \stdClass {
        global $DB;
        $question = $DB->get_record(questions::QUESTION, array('id' => $id), '*', MUST_EXIST);
        $cm       = get_coursemodule_from_instance('assign', (int)$question->assignment, 0, false, MUST_EXIST);
        $context  = \context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('mod/assign:grade', $context);
        require_capability('assignfeedback/ai:generate', $context);
        return $question;
    }
}

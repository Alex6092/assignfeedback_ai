<?php
namespace local_projectreview\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_projectreview\questions;

/** Règle retenue pour une question. */
class answer extends base {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters(array(
            'questionid' => new external_value(PARAM_INT, 'Question'),
            'rule'       => new external_value(PARAM_RAW, 'Règle à ajouter au barème, vide pour écarter la question'),
        ));
    }

    public static function execute(int $questionid, string $rule): array {
        global $USER;
        $params   = self::validate_parameters(self::execute_parameters(), array('questionid' => $questionid, 'rule' => $rule));
        $question = self::question($params['questionid']);
        \core_php_time_limit::raise(300);
        return array('left' => questions::answer((int)$question->id, $params['rule'], questions::TEACHER, (int)$USER->id));
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure(array('left' => new external_value(PARAM_INT, 'Questions encore ouvertes')));
    }
}

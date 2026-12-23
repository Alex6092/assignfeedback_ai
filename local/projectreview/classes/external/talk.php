<?php
namespace local_projectreview\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_projectreview\questions;

/** Un message de l'enseignant, et la réponse de l'agent. */
class talk extends base {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters(array(
            'questionid' => new external_value(PARAM_INT, 'Question'),
            'text'       => new external_value(PARAM_RAW, 'Message'),
        ));
    }

    public static function execute(int $questionid, string $text): array {
        $params   = self::validate_parameters(self::execute_parameters(), array('questionid' => $questionid, 'text' => $text));
        $question = self::question($params['questionid']);
        // La réponse prend plusieurs secondes : les autres pages de l'enseignant ne doivent pas l'attendre.
        \core\session\manager::write_close();
        \core_php_time_limit::raise(300);
        return questions::talk($question, $params['text']);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure(array(
            'reply' => new external_value(PARAM_RAW, 'Réponse de l\'agent'),
            'rule'  => new external_value(PARAM_RAW, 'Règle proposée, vide si aucune'),
        ));
    }
}

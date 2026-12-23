<?php
namespace local_projectreview;

defined('MOODLE_INTERNAL') || die();

/**
 * Relie la file de jobs de local_aifeedback au déroulement d'une correction.
 * Payload : {runid, finding, step} pour une copie, voir review::payload() ;
 * {assignment, position} pour comparer une classe, voir harmony ; {ask, round,
 * step} pour écrire les questions à l'enseignant, voir questions. Une réponse
 * en retard porte une ancienne étape : elle est ignorée.
 */
class job_handler implements \local_aifeedback\async_handler {

    public function build_request(\stdClass $payload): ?\local_aifeedback\request {
        if (isset($payload->ask)) {
            return questions::next_request($payload);
        }
        return isset($payload->assignment) ? harmony::next_request($payload) : review::next_request($payload);
    }

    public function complete(\stdClass $payload, array $result, ?array $usage): ?\stdClass {
        if (isset($payload->ask)) {
            return questions::advance($payload, $result);
        }
        return isset($payload->assignment) ? harmony::advance($payload, $result)
            : review::advance($payload, $result, $usage);
    }

    public function fail(\stdClass $payload, string $error, bool $permanent): ?int {
        if (isset($payload->ask)) {
            return questions::step_failed($payload, $error, $permanent);
        }
        return isset($payload->assignment) ? harmony::step_failed($payload, $error, $permanent)
            : review::step_failed($payload, $error, $permanent);
    }

    public function pending_payloads(int $before): array {
        return array_merge(review::pending($before), questions::pending($before), harmony::pending($before));
    }
}

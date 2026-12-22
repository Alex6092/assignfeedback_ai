<?php
namespace local_projectreview;

defined('MOODLE_INTERNAL') || die();

/**
 * Relie la file de jobs de local_aifeedback au déroulement d'une correction.
 * Payload : {runid, step}. Une réponse en retard porte un ancien step : elle
 * est ignorée.
 */
class job_handler implements \local_aifeedback\async_handler {

    public function build_request(\stdClass $payload): ?\local_aifeedback\request {
        return review::next_request($payload);
    }

    public function complete(\stdClass $payload, array $result, ?array $usage): ?\stdClass {
        return review::advance($payload, $result, $usage);
    }

    public function fail(\stdClass $payload, string $error, bool $permanent): ?int {
        return review::step_failed($payload, $error, $permanent);
    }

    public function pending_payloads(int $before): array {
        return review::pending($before);
    }
}

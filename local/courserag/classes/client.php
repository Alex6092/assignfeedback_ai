<?php
namespace local_courserag;
defined('MOODLE_INTERNAL') || die();

/** Server-only credentials; no Moodle session or teacher token leaves Moodle. */
class client {
    public static function instance(): string {
        global $CFG;
        $id = (string)($CFG->local_courserag_instance ?? '');
        if (!preg_match('/^[a-zA-Z0-9_-]{16,64}$/', $id)) {
            throw new \moodle_exception('notconfigured', 'local_courserag');
        }
        return $id;
    }

    public static function call(string $method, string $path, ?array $body = null, int $timeout = 8): array {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $url = rtrim((string)get_config('local_courserag', 'serviceurl'), '/');
        $token = (string)($CFG->local_courserag_token ?? '');
        if (strlen($token) < 32 || parse_url($url, PHP_URL_SCHEME) !== 'https'
                || !preg_match('~^/(v1/[a-z0-9/_-]+|health/ready)$~', $path)) {
            throw new \moodle_exception('notconfigured', 'local_courserag');
        }
        $curl = new \curl();
        $curl->setHeader(['Authorization: Bearer ' . $token, 'Content-Type: application/json']);
        $options = ['CURLOPT_TIMEOUT' => $timeout, 'CURLOPT_CONNECTTIMEOUT' => min(3, $timeout),
            'CURLOPT_FOLLOWLOCATION' => false, 'CURLOPT_SSL_VERIFYPEER' => true];
        $json = $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if ($method === 'GET') {
            $response = $curl->get($url . $path, [], $options);
        } else {
            $options['CURLOPT_CUSTOMREQUEST'] = $method;
            $response = $curl->post($url . $path, $json, $options);
        }
        $code = (int)($curl->get_info()['http_code'] ?? 0);
        if ($curl->get_errno() || $code < 200 || $code >= 300) {
            throw new \moodle_exception('serviceerror', 'local_courserag', '', $code);
        }
        $decoded = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new \moodle_exception('serviceerror', 'local_courserag');
        }
        return $decoded;
    }
}

<?php
namespace local_projectreview;

defined('MOODLE_INTERNAL') || die();

/**
 * Dépôt GitHub impossible à lire. Le message est destiné à l'enseignant.
 */
class github_exception extends \moodle_exception {

    /** @var string notfound, empty, ratelimit, toobig, unauthorized, unavailable */
    public $kind;

    /** @var int heure à laquelle réessayer (0 : inutile, ou inconnue) */
    public $retryat;

    public function __construct(string $kind, string $repo = '', int $retryat = 0, string $debug = '') {
        $this->kind    = $kind;
        $this->retryat = $retryat;
        parent::__construct('github_' . $kind, 'local_projectreview', '', $repo, $debug);
    }
}

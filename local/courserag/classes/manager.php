<?php
namespace local_courserag;
defined('MOODLE_INTERNAL') || die();

class manager {
    /** Erreurs du service qui tiennent au document : le renvoyer tel quel donnerait la même. */
    const DOCUMENT_ERRORS = ['pdf_needs_ocr', 'empty_text', 'unsupported_pdf', 'file_too_large',
        'expanded_file_too_large', 'extracted_text_too_large', 'heading_too_long', 'unreadable_file'];
    /** Essais d'un même document avant de le déclarer en échec. */
    const MAX_ATTEMPTS = 5;

    public static function enabled(int $courseid): bool {
        global $DB;
        return (bool)get_config('local_courserag', 'enabled')
            && $DB->record_exists('local_courserag_course', ['courseid' => $courseid, 'enabled' => 1]);
    }

    public static function policy(int $cmid): \stdClass {
        global $DB;
        return $DB->get_record('local_courserag_policy', ['cmid' => $cmid])
            ?: (object)['cmid' => $cmid, 'excluded' => 0, 'mode' => 'inherit', 'selection' => '[]'];
    }

    public static function schedule(int $courseid): void {
        if ($courseid <= 0) {
            return;
        }
        $task = new \local_courserag\task\sync_course();
        $task->set_custom_data(['courseid' => $courseid]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Current authorization + current content fingerprint, never an ACL cached in Qdrant.
     *
     * @param int[]|null $cmids limite le contrôle à ces activités, quand elles sont déjà connues
     */
    public static function allowed(int $courseid, int $cmid, int $userid, bool $fresh = false, ?array $cmids = null): array {
        global $DB;
        if (!self::enabled($courseid)) {
            return [];
        }
        $policy = self::policy($cmid);
        if ($policy->mode === 'off') {
            return [];
        }
        $selection = json_decode($policy->selection ?? '[]', true) ?: [];
        $sources = catalog::scan($courseid, $userid, $fresh, $cmids);
        $out = [];
        foreach ($DB->get_records('local_courserag_source', ['courseid' => $courseid,
                'deleted' => 0, 'status' => 'ready']) as $row) {
            $source = $sources[$row->sourcekey] ?? null;
            if (!$source || !hash_equals($row->contenthash, $source['content_hash'])
                    || ($policy->mode === 'selected' && !in_array((int)$row->cmid, $selection, true))) {
                continue;
            }
            $out[(int)$row->id] = $source + ['source_id' => (int)$row->id, 'revision' => (int)$row->revision];
        }
        return $out;
    }

    public static function sync(int $courseid): void {
        global $DB;
        $lock = \core\lock\lock_config::get_lock_factory('local_courserag')->get_lock('course_' . $courseid, 0);
        if (!$lock) {
            return;
        }
        try {
            $exists = $DB->record_exists('course', ['id' => $courseid]);
            // Site kill switch stops requests; disabled individual courses still purge remotely.
            $active = $exists && $DB->record_exists('local_courserag_course', ['courseid' => $courseid, 'enabled' => 1]);
            $sources = $active ? catalog::scan($courseid) : [];
            $rows = $DB->get_records('local_courserag_source', ['courseid' => $courseid]);
            $bykey = [];
            foreach ($rows as $row) {
                $bykey[$row->sourcekey] = $row;
            }
            foreach ($sources as $key => $source) {
                if (!isset($bykey[$key])) {
                    $row = (object)['courseid' => $courseid, 'cmid' => $source['cmid'], 'sourcekey' => $key,
                        'contenthash' => $source['content_hash'], 'title' => \core_text::substr($source['title'], 0, 255),
                        'revision' => 1, 'status' => 'pending', 'jobid' => 0, 'deleted' => 0,
                        'error' => '', 'attempts' => 0, 'nextretry' => 0, 'timemodified' => time()];
                    $row->id = $DB->insert_record('local_courserag_source', $row);
                    $rows[$row->id] = $row;
                }
            }
            $stopped = false;
            foreach ($rows as $row) {
                $stored = (array)$row;
                $source = $sources[$row->sourcekey] ?? null;
                $deleted = $source === null;
                $hash = $deleted ? '' : $source['content_hash'];
                if ((bool)$row->deleted !== $deleted || $row->contenthash !== $hash) {
                    $row->revision++;
                    $row->contenthash = $hash;
                    $row->deleted = (int)$deleted;
                    $row->status = 'pending';
                    $row->jobid = 0;
                    $row->error = '';
                    $row->attempts = 0;
                    $row->nextretry = 0;
                }
                if ($source) {
                    $row->title = \core_text::substr($source['title'], 0, 255);
                }
                $stored = self::save($row, $stored);
                if ($stopped || in_array($row->status, ['ready', 'deleted', 'failed'], true)
                        || ($row->status === 'error' && (int)$row->nextretry > time())) {
                    continue;
                }
                try {
                    if ($row->jobid) {
                        $job = client::call('GET', '/v1/ingestions/' . $row->jobid);
                        if ((int)($job['revision'] ?? 0) !== (int)$row->revision) {
                            throw new \coding_exception('RAG revision mismatch');
                        }
                        if ($job['status'] === 'done') {
                            $row->status = $deleted ? 'deleted' : 'ready';
                            $row->error = '';
                            $row->attempts = 0;
                        } else if (in_array($job['status'], ['failed', 'superseded'], true)) {
                            $row->jobid = 0;
                            $error = preg_replace('/[^a-z_]/', '', (string)($job['error'] ?? '')) ?: 'processing_failed';
                            self::failed($row, $error, $error !== 'service_unavailable');
                        }
                    } else {
                        $body = ['instance' => client::instance(), 'course_id' => $courseid,
                            'revision' => (int)$row->revision];
                        if ($deleted) {
                            $job = client::call('DELETE', '/v1/sources/' . $row->id, $body, 30);
                        } else {
                            $body += ['source_id' => (int)$row->id, 'content_hash' => $row->contenthash];
                            $job = client::call('POST', '/v1/ingestions', $body + catalog::payload($source), 45);
                        }
                        $row->jobid = (int)$job['id'];
                        $row->status = 'indexing';
                        $row->error = '';
                    }
                } catch (\Throwable $e) {
                    $code = ($e->errorcode ?? '') === 'serviceerror' ? (int)$e->a : null;
                    // Service arrêté, saturé ou mal réglé : inutile d'attendre autant pour chaque document.
                    $stopped = in_array($code, [0, 401, 403, 408, 429, 502, 503, 504], true)
                        || in_array($e->errorcode ?? '', ['blocked', 'notconfigured'], true);
                    if (!$stopped) {
                        $row->jobid = 0; // Travail refusé ou inconnu du service : à redemander.
                    }
                    $errors = ['blocked' => 'address_blocked', 'notconfigured' => 'not_configured'];
                    self::failed($row, $errors[$e->errorcode ?? ''] ?? ($stopped ? 'service_unavailable' : 'processing_failed'),
                        !$stopped || $code === 408);
                }
                self::save($row, $stored);
            }
            $DB->set_field('local_courserag_course', 'lastsync', time(), ['courseid' => $courseid]);
            if (!$exists && !$DB->record_exists_select('local_courserag_source', "courseid = ? AND status <> 'deleted'",
                    [$courseid])) {
                // Cours supprimé et sources retirées du service : plus rien à synchroniser.
                $DB->delete_records('local_courserag_course', ['courseid' => $courseid]);
                $DB->delete_records('local_courserag_policy', ['courseid' => $courseid]);
            }
        } finally {
            $lock->release();
        }
    }

    /** N'écrit la ligne que si elle a changé ; rend son nouvel état enregistré. */
    private static function save(\stdClass $row, array $stored): array {
        global $DB;
        if (array_map('strval', (array)$row) !== array_map('strval', $stored)) {
            $row->timemodified = time();
            $DB->update_record('local_courserag_source', $row);
        }
        return (array)$row;
    }

    /**
     * Essai manqué. Une panne du service se réessaie sans limite ; un document qui échoue plusieurs
     * fois, de plus en plus espacées, est déclaré en échec jusqu'à sa modification ou une réindexation.
     * Un retrait, lui, n'est jamais abandonné : le contenu resterait dans l'index.
     */
    private static function failed(\stdClass $row, string $error, bool $counted): void {
        $row->error = $error;
        $row->status = 'error';
        $row->nextretry = time() + 5 * MINSECS;
        if (in_array($error, self::DOCUMENT_ERRORS, true)) {
            $row->status = 'failed';
        } else if ($counted) {
            // 5 min, 30 min, 3 h, 18 h.
            $row->nextretry = time() + 5 * MINSECS * 6 ** min(3, (int)$row->attempts);
            $row->attempts++;
            if ($row->attempts >= self::MAX_ATTEMPTS && !$row->deleted) {
                $row->status = 'failed';
            }
        }
    }
}

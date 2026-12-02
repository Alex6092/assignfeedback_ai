<?php
namespace local_courserag;
defined('MOODLE_INTERNAL') || die();

class manager {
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

    /** Current authorization + current content fingerprint, never an ACL cached in Qdrant. */
    public static function allowed(int $courseid, int $cmid, int $userid, bool $fresh = false): array {
        global $DB;
        if (!self::enabled($courseid)) {
            return [];
        }
        $policy = self::policy($cmid);
        if ($policy->mode === 'off') {
            return [];
        }
        $selection = json_decode($policy->selection ?? '[]', true) ?: [];
        $sources = catalog::scan($courseid, $userid, $fresh);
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
                        'error' => '', 'timemodified' => time()];
                    $row->id = $DB->insert_record('local_courserag_source', $row);
                    $rows[$row->id] = $row;
                }
            }
            foreach ($rows as $row) {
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
                }
                if ($source) {
                    $row->title = \core_text::substr($source['title'], 0, 255);
                }
                $DB->update_record('local_courserag_source', $row);
                if (in_array($row->status, ['ready', 'deleted', 'failed'], true)) {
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
                        } else if (in_array($job['status'], ['failed', 'superseded'], true)) {
                            $row->error = preg_replace('/[^a-z_]/', '', (string)($job['error'] ?? 'processing_failed'));
                            $row->status = in_array($row->error, ['pdf_needs_ocr', 'empty_text', 'unsupported_pdf',
                                'file_too_large', 'expanded_file_too_large', 'extracted_text_too_large'], true) ? 'failed' : 'error';
                            $row->jobid = 0;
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
                    $row->status = 'error';
                    $row->error = 'service_unavailable';
                }
                $row->timemodified = time();
                $DB->update_record('local_courserag_source', $row);
            }
            $DB->set_field('local_courserag_course', 'lastsync', time(), ['courseid' => $courseid]);
        } finally {
            $lock->release();
        }
    }
}

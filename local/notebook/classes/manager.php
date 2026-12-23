<?php
namespace local_notebook;
defined('MOODLE_INTERNAL') || die();

class manager {
    /** Valeur de launch.used : espace de travail rendu au service (0 émis, 1 ouvert, 2 remplacé). */
    const RELEASED = 3;

    public static function assignment(int $cmid): \assign {
        global $CFG;
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        [$course, $cm] = get_course_and_cm_from_cmid($cmid, 'assign');
        return new \assign(\context_module::instance($cmid), $cm, $course);
    }

    public static function allowed(int $cmid, int $userid, bool $teacher = false): bool {
        try {
            $assign = self::assignment($cmid);
            $ctx = $assign->get_context();
            if (!is_enrolled($ctx, $userid, '', true) && !has_capability('moodle/site:config', $ctx, $userid)) {
                return false;
            }
            if ($teacher) {
                return has_capability('local/notebook:manage', $ctx, $userid);
            }
            $cm = get_fast_modinfo($assign->get_course(), $userid)->get_cm($cmid);
            $plugin = $assign->get_submission_plugin_by_type('notebook');
            if (!$plugin || !$plugin->is_enabled() || !$cm->uservisible || $assign->get_instance()->teamsubmission) {
                return false;
            }
            // A released correction may make a restricted activity visible again;
            // that must not reopen its executable workspace outside a session.
            if (self::outside_session($cm, $userid)) {
                return false;
            }
            return has_capability('mod/assign:submit', $ctx, $userid)
                && $assign->submissions_open($userid) && $assign->can_edit_submission($userid, $userid);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Heures de cours, activité surveillée non ouverte, ou examen en cours dans une autre activité du cours. */
    private static function outside_session(\cm_info $cm, int $userid): bool {
        if (!class_exists('\local_classhours\access')) {
            return false;
        }
        if (\local_classhours\access::is_closed_for($cm, $userid)) {
            return true;
        }
        if (!method_exists('\local_classhours\access', 'exam_cmid')) {
            return false;
        }
        // Un espace déjà ouvert dans un autre onglet se ferme lui aussi pendant l'examen.
        $exam = \local_classhours\access::exam_cmid((int)$cm->course, $userid);
        return $exam !== null && $exam !== (int)$cm->id
            && !\local_classhours\gate::is_supervised_json($cm->availability);
    }

    public static function validate_bundle(array $bundle): void {
        if (($bundle['profile'] ?? 'python') !== 'python' || ($bundle['master']['nbformat'] ?? 0) !== 4
                || empty($bundle['master']['cells']) || empty($bundle['rubric'])
                || count($bundle['master']['cells']) > 300) {
            throw new \moodle_exception('invalidbundle', 'local_notebook');
        }
        $weight = $bundle['tests_weight'] ?? 70;
        if (!is_int($weight) || $weight < 0 || $weight > 100 || strlen(json_encode($bundle)) > 20 * 1024 * 1024) {
            throw new \moodle_exception('invalidbundle', 'local_notebook');
        }
        self::decode_files($bundle['files'] ?? []);
    }

    public static function decode_files(array $files): array {
        $total = 0;
        $decoded = [];
        if (count($files) > 100) {
            throw new \moodle_exception('invalidbundle', 'local_notebook');
        }
        foreach ($files as $name => $encoded) {
            if (!preg_match('~^[A-Za-z0-9][A-Za-z0-9_./-]{0,179}$~D', $name)
                    || preg_match('~(^|/)\.|//~', $name)
                    || !preg_match('~\.(ipynb|py|csv|json|txt|png|jpg|npy)$~i', $name)) {
                throw new \moodle_exception('invalidbundle', 'local_notebook');
            }
            $raw = base64_decode($encoded, true);
            if ($raw === false || ($total += strlen($raw)) > 20 * 1024 * 1024) {
                throw new \moodle_exception('invalidbundle', 'local_notebook');
            }
            $decoded[$name] = $raw;
        }
        return $decoded;
    }

    public static function put_version(int $cmid, array $bundle, bool $dryrun = false): array {
        global $DB, $USER;
        require_capability('local/notebook:manage', \context_module::instance($cmid));
        self::validate_bundle($bundle);
        $bundle['tests_weight'] = $bundle['tests_weight'] ?? 70;
        $bundle['files'] = (object)($bundle['files'] ?? []);
        $bundle['master']['metadata'] = (object)($bundle['master']['metadata'] ?? []);
        foreach ($bundle['master']['cells'] as &$cell) {
            $cell['metadata'] = (object)($cell['metadata'] ?? []);
        }
        unset($cell);
        $bundle['profile'] = 'python';
        $encoded = json_encode($bundle, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if ($dryrun) {
            return ['dryrun' => true, 'valid_structure' => true, 'tests_weight' => $bundle['tests_weight']];
        }
        $version = (object)['cmid' => $cmid, 'userid' => $USER->id, 'bundle' => $encoded,
            'testsweight' => $bundle['tests_weight'],
            'fingerprint' => hash('sha256', $encoded), 'status' => 'draft', 'timecreated' => time()];
        $version->id = $DB->insert_record('local_notebook_version', $version);
        return ['version' => (int)$version->id, 'status' => 'draft'];
    }

    /** Poids des tests inscrit dans un dossier pédagogique enregistré. */
    public static function weight(string $bundle): int {
        $weight = json_decode($bundle, true)['tests_weight'] ?? 70;
        return is_int($weight) ? min(100, max(0, $weight)) : 70;
    }

    public static function validate(int $id): array {
        global $DB, $CFG;
        $v = $DB->get_record('local_notebook_version', ['id' => $id], '*', MUST_EXIST);
        require_capability('local/notebook:manage', \context_module::instance($v->cmid));
        if ($v->status === 'valid') {
            return ['version' => $id, 'status' => 'valid', 'job' => $v->remoteid];
        }
        if (!self::erase_pending((int)$v->cmid, 'grader')) {
            throw new \moodle_exception('busy', 'local_notebook');
        }
        $job = client::call('grader', '/v1/jobs', ['kind' => 'validate',
            'payload' => ['bundle' => json_decode($v->bundle), 'owner' => ['site' => hash('sha256', $CFG->wwwroot),
                'userid' => (int)$v->userid, 'cmid' => (int)$v->cmid]]], 'validate-' . $v->id . '-' . $v->fingerprint);
        $DB->update_record('local_notebook_version', (object)['id' => $id, 'remoteid' => $job['id'], 'status' => 'validating',
            'report' => null]);
        return ['version' => $id, 'job' => $job['id'], 'status' => 'validating'];
    }

    public static function publish(int $id): void {
        global $DB;
        $v = $DB->get_record('local_notebook_version', ['id' => $id, 'status' => 'valid'], '*', MUST_EXIST);
        require_capability('local/notebook:manage', \context_module::instance($v->cmid));
        $assign = self::assignment($v->cmid);
        if ($assign->get_instance()->teamsubmission) {
            throw new \moodle_exception('individualonly', 'local_notebook');
        }
        $DB->set_field('assign', 'submissiondrafts', 1, ['id' => $assign->get_instance()->id]);
        foreach (['file', 'onlinetext'] as $type) {
            $other = $assign->get_submission_plugin_by_type($type);
            if ($other) { $other->set_config('enabled', 0); }
        }
        $assign->get_submission_plugin_by_type('notebook')->set_config('version', $id);
        $assign->get_submission_plugin_by_type('notebook')->set_config('enabled', 1);
    }

    public static function current(int $cmid): ?\stdClass {
        global $DB;
        $plugin = self::assignment($cmid)->get_submission_plugin_by_type('notebook');
        return $plugin ? ($DB->get_record('local_notebook_version', ['id' => (int)$plugin->get_config('version'),
            'cmid' => $cmid, 'status' => 'valid']) ?: null) : null;
    }

    public static function launch(int $cmid, bool $teacher, int $version = 0): string {
        global $DB, $USER;
        if (!self::allowed($cmid, (int)$USER->id, $teacher)) {
            throw new \moodle_exception(self::denied_message($cmid, $teacher), 'local_notebook');
        }
        if (!self::erase_pending($cmid, 'workspace')) {
            // Sinon l'effacement en retard emporterait aussi le nouveau travail.
            throw new \moodle_exception('busy', 'local_notebook');
        }
        $v = $teacher ? $DB->get_record('local_notebook_version', ['id' => $version, 'cmid' => $cmid], '*', MUST_EXIST)
            : self::current($cmid);
        if (!$v) {
            throw new \moodle_exception('notready', 'local_notebook');
        }
        // Existing work remains attached to the version with which it started.
        $old = $DB->get_records('local_notebook_launch', ['cmid' => $cmid, 'userid' => $USER->id,
            'teacher' => (int)$teacher], 'id DESC', '*', 0, 1);
        if (!$teacher && $old) {
            $v = $DB->get_record('local_notebook_version', ['id' => reset($old)->versionid], '*', MUST_EXIST);
        }
        $code = bin2hex(random_bytes(32));
        $DB->set_field('local_notebook_launch', 'used', 2, ['cmid' => $cmid, 'userid' => $USER->id, 'used' => 1]);
        $DB->insert_record('local_notebook_launch', (object)['cmid' => $cmid, 'userid' => $USER->id,
            'versionid' => $v->id, 'teacher' => (int)$teacher, 'codehash' => hash('sha256', $code),
            'lease' => bin2hex(random_bytes(32)), 'expires' => time() + 60, 'used' => 0]);
        return $code;
    }

    public static function exchange(string $code): array {
        global $DB, $CFG;
        $lock = \core\lock\lock_config::get_lock_factory('local_notebook')->get_lock(hash('sha256', $code), 5);
        if (!$lock) {
            throw new \moodle_exception('accessdenied', 'local_notebook');
        }
        try {
            $row = $DB->get_record('local_notebook_launch', ['codehash' => hash('sha256', $code), 'used' => 0], '*', MUST_EXIST);
            if ($row->expires < time() || !self::allowed($row->cmid, $row->userid, (bool)$row->teacher)) {
                throw new \moodle_exception('accessdenied', 'local_notebook');
            }
            $DB->set_field('local_notebook_launch', 'used', 1, ['id' => $row->id]);
            $v = $DB->get_record('local_notebook_version', ['id' => $row->versionid], '*', MUST_EXIST);
            $spec = json_decode($v->bundle, true);
            $files = $spec['files'];
            $files['assignment.ipynb'] = base64_encode($row->teacher ? json_encode(json_decode($v->bundle)->master) : $v->released);
            if (!$row->teacher && $DB->record_exists('local_notebook_launch', ['cmid' => $row->cmid,
                    'userid' => $row->userid, 'teacher' => 0, 'used' => self::RELEASED])) {
                // Espace libéré depuis : l'élève repart de sa dernière copie, pas du sujet vierge.
                $runs = $DB->get_records('local_notebook_run', ['cmid' => $row->cmid, 'userid' => $row->userid,
                    'versionid' => $row->versionid], 'id DESC', '*', 0, 1);
                $files = array_merge($files, $runs ? self::run_files(reset($runs)) : []);
            }
            return ['site' => hash('sha256', $CFG->wwwroot), 'userid' => (int)$row->userid, 'cmid' => (int)$row->cmid,
                'version' => (int)$row->versionid, 'teacher' => (bool)$row->teacher, 'lease' => $row->lease,
                'files' => $files, 'egress_hosts' => $spec['egress_hosts'] ?? [], 'environment' => $spec['environment'] ?? null,
                'return_url' => $CFG->wwwroot . '/local/notebook/capture.php?cmid=' . $row->cmid
                    . '&teacher=' . (int)$row->teacher];
        } finally {
            $lock->release();
        }
    }

    /** @param string[]|null $ignored fichiers de l'espace de travail laissés hors de la copie */
    public static function capture(int $cmid, bool $teacher = false, ?array &$ignored = null): int {
        global $DB, $USER;
        if (!self::allowed($cmid, $USER->id, $teacher)) {
            throw new \moodle_exception(self::denied_message($cmid, $teacher), 'local_notebook');
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_notebook')->get_lock('capture-' . $cmid . '-' . $USER->id, 5);
        if (!$lock) {
            throw new \moodle_exception('busy', 'local_notebook');
        }
        try {
            $rows = $DB->get_records('local_notebook_launch', ['cmid' => $cmid, 'userid' => $USER->id,
                'teacher' => (int)$teacher, 'used' => 1], 'id DESC', '*', 0, 1);
            $lease = reset($rows);
            if (!$lease) {
                throw new \moodle_exception('notready', 'local_notebook');
            }
            $capture = self::remote_capture($lease->lease);
            $ignored = array_map('strval', array_slice($capture['ignored'] ?? [], 0, 50));
            $raw = self::decode_files($capture['files']);
            if (!isset($raw['assignment.ipynb'])) {
                throw new \moodle_exception('missingnotebook', 'local_notebook');
            }
            if (!self::allowed($cmid, $USER->id, $teacher)) {
                throw new \moodle_exception(self::denied_message($cmid, $teacher), 'local_notebook');
            }
            if ($teacher) {
                $v = $DB->get_record('local_notebook_version', ['id' => $lease->versionid], '*', MUST_EXIST);
                $spec = json_decode($v->bundle, true);
                $spec['master'] = json_decode($raw['assignment.ipynb'], true, 512, JSON_THROW_ON_ERROR);
                unset($capture['files']['assignment.ipynb']);
                $spec['files'] = $capture['files'];
                return self::put_version($cmid, $spec)['version'];
            }
            $assign = self::assignment($cmid);
            $submission = $assign->get_user_submission($USER->id, true);
            if ($submission->status === ASSIGN_SUBMISSION_STATUS_SUBMITTED) {
                throw new \moodle_exception('accessdenied', 'local_notebook');
            }
            ksort($capture['files']);
            $fingerprint = hash('sha256', json_encode($capture['files']));
            $previous = self::run_for_submission($submission->id);
            if ($previous && $previous->status === 'draft' && (int)$previous->versionid === (int)$lease->versionid
                    && hash_equals($previous->fingerprint, $fingerprint)) {
                return (int)$previous->id;
            }
            $transaction = $DB->start_delegated_transaction();
            $run = (object)['cmid' => $cmid, 'userid' => $USER->id, 'submissionid' => $submission->id,
                'attempt' => $submission->attemptnumber, 'versionid' => $lease->versionid,
                'fingerprint' => $fingerprint, 'status' => 'draft',
                'generation' => bin2hex(random_bytes(16)), 'timecreated' => time(), 'timemodified' => time()];
            $run->id = $DB->insert_record('local_notebook_run', $run);
            foreach ($raw as $name => $bytes) {
                get_file_storage()->create_file_from_string(['contextid' => $assign->get_context()->id,
                    'component' => 'assignsubmission_notebook', 'filearea' => 'submission', 'itemid' => $run->id,
                    'filepath' => dirname($name) === '.' ? '/' : '/' . dirname($name) . '/',
                    'filename' => basename($name), 'userid' => $USER->id], $bytes);
            }
            $submission->status = ASSIGN_SUBMISSION_STATUS_DRAFT;
            $submission->timemodified = time();
            $DB->update_record('assign_submission', $submission);
            $transaction->allow_commit();
            return (int)$run->id;
        } finally {
            $lock->release();
        }
    }

    /** Dit à l'élève ce qu'il est advenu de sa copie : rien n'est enregistré tant que cet appel échoue. */
    private static function remote_capture(string $lease): array {
        try {
            return client::call('workspace', '/v1/capture', ['lease' => $lease]);
        } catch (\moodle_exception $e) {
            if ($e->errorcode === 'servicerefused') {
                throw new \moodle_exception('capturerefused', 'local_notebook');
            }
            if ($e->errorcode !== 'serviceerror') {
                throw $e;
            }
            throw new \moodle_exception(in_array((int)$e->a, [404, 409], true) ? 'capturereopen' : 'capturefailed',
                'local_notebook');
        }
    }

    /** Un notebook fermé hors séance rouvrira : ne pas laisser croire à un refus définitif. */
    private static function denied_message(int $cmid, bool $teacher): string {
        global $USER;
        try {
            $closed = !$teacher && self::outside_session(get_fast_modinfo(self::assignment($cmid)->get_course(),
                $USER->id)->get_cm($cmid), (int)$USER->id);
        } catch (\Throwable $e) {
            $closed = false;
        }
        return $closed ? 'closednow' : 'accessdenied';
    }

    public static function run_for_submission(int $id): ?\stdClass {
        global $DB;
        $rows = $DB->get_records('local_notebook_run', ['submissionid' => $id], 'id DESC', '*', 0, 1);
        return $rows ? reset($rows) : null;
    }

    public static function run_files(\stdClass $run): array {
        $files = get_file_storage()->get_area_files(\context_module::instance($run->cmid)->id,
            'assignsubmission_notebook', 'submission', $run->id, 'filepath, filename', false);
        $result = [];
        foreach ($files as $file) {
            $result[ltrim($file->get_filepath(), '/') . $file->get_filename()] = base64_encode($file->get_content());
        }
        return $result;
    }

    private static function identity(int $cmid, int $userid = 0): array {
        global $CFG;
        return ['site' => hash('sha256', $CFG->wwwroot), 'cmid' => $cmid, 'userid' => $userid];
    }

    /**
     * Demande l'effacement distant de tous les travaux d'une activité supprimée ou réinitialisée.
     * Le cron s'en charge : un service arrêté ne doit pas empêcher Moodle de supprimer un cours.
     */
    public static function forget_remote(int $cmid): void {
        global $DB;
        foreach (['workspace', 'grader'] as $server) {
            if (!$DB->record_exists('local_notebook_erase', ['cmid' => $cmid, 'server' => $server])) {
                $DB->insert_record('local_notebook_erase', (object)['cmid' => $cmid, 'server' => $server,
                    'timecreated' => time()]);
            }
        }
    }

    /**
     * Fait les effacements distants demandés, au besoin pour une seule activité et un seul service.
     *
     * @return bool plus rien en attente
     */
    public static function erase_pending(int $cmid = 0, string $server = ''): bool {
        global $DB;
        $filter = array_filter(['cmid' => $cmid, 'server' => $server]);
        $down = [];
        foreach ($DB->get_records('local_notebook_erase', $filter, 'id') as $row) {
            if (isset($down[$row->server])) {
                continue;
            }
            try {
                client::call($row->server, '/v1/data/delete', self::identity((int)$row->cmid));
                $DB->delete_records('local_notebook_erase', ['id' => $row->id]);
            } catch (\Throwable $e) {
                // 409 : une correction de ce devoir tourne encore, les autres activités peuvent passer.
                if ((int)($e->a ?? 0) !== 409) {
                    $down[$row->server] = true;
                }
            }
        }
        return !$DB->record_exists('local_notebook_erase', $filter);
    }

    /** Effacements demandés, puis données locales des activités qui n'existent plus. */
    public static function purge_orphans(): void {
        global $DB;
        $cmids = $DB->get_fieldset_sql('SELECT DISTINCT v.cmid FROM {local_notebook_version} v
            LEFT JOIN {course_modules} cm ON cm.id = v.cmid WHERE cm.id IS NULL');
        foreach ($cmids as $cmid) {
            self::forget_remote((int)$cmid);
        }
        if (!self::erase_pending()) {
            mtrace('Notebook cleanup: ' . $DB->count_records('local_notebook_erase') . ' remote erasures pending');
        }
        foreach ($cmids as $cmid) {
            if ($DB->record_exists('local_notebook_erase', ['cmid' => $cmid])) {
                continue;
            }
            foreach (['run', 'launch', 'gen', 'version'] as $table) {
                $DB->delete_records('local_notebook_' . $table, ['cmid' => $cmid]);
            }
        }
    }

    /**
     * Rend au service l'espace des élèves dont la copie est remise depuis plusieurs jours : les
     * emplacements sont en nombre fixe. Si la remise est rouverte, exchange() repart de la copie.
     *
     * @return int nombre d'espaces libérés
     */
    public static function release_finished(): int {
        global $DB;
        $days = (int)get_config('local_notebook', 'releasedays');
        if ($days <= 0) {
            return 0;
        }
        $rows = $DB->get_records_sql("SELECT MAX(l.id) AS id, l.cmid, l.userid
              FROM {local_notebook_launch} l
              JOIN {local_notebook_run} r ON r.cmid = l.cmid AND r.userid = l.userid
              JOIN {assign_submission} s ON s.id = r.submissionid
             WHERE l.teacher = 0 AND l.used IN (1, 2) AND s.latest = 1 AND s.status = :submitted
                   AND s.timemodified < :before
          GROUP BY l.cmid, l.userid", ['submitted' => 'submitted', 'before' => time() - $days * DAYSECS]);
        $done = 0;
        foreach ($rows as $row) {
            try {
                if (self::assignment((int)$row->cmid)->can_edit_submission($row->userid, $row->userid)) {
                    continue;
                }
                client::call('workspace', '/v1/data/delete', self::identity((int)$row->cmid, (int)$row->userid));
            } catch (\Throwable $e) {
                mtrace('Notebook workspace ' . $row->cmid . '/' . $row->userid . ': ' . $e->getMessage());
                if (($e->errorcode ?? '') === 'serviceerror') {
                    break; // Service arrêté : les suivants attendront demain.
                }
                continue;
            }
            $DB->set_field_select('local_notebook_launch', 'used', self::RELEASED,
                'cmid = ? AND userid = ? AND teacher = 0 AND used IN (1, 2)', [$row->cmid, $row->userid]);
            $done++;
        }
        return $done;
    }
}

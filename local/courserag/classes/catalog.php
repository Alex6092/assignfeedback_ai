<?php
namespace local_courserag;
defined('MOODLE_INTERNAL') || die();

/** Allowlisted source adapters. Never use aibridge's teacher-oriented exports here. */
class catalog {
    const MODS = ['page', 'book', 'lesson', 'resource', 'folder'];
    const FORMATS = ['pdf', 'docx', 'txt', 'md'];

    /**
     * Metadata and raw HTML only; binary bytes are read by the async exporter, not student requests.
     *
     * @param int[]|null $cmids limite la lecture à ces activités
     */
    public static function scan(int $courseid, ?int $userid = null, bool $fresh = false, ?array $cmids = null): array {
        global $DB;
        $out = [];
        // Read cacherev from the database, not the request's cached $COURSE object.
        $course = $DB->get_record('course', ['id' => $courseid]);
        if (!$course || empty($course->visible)) {
            return [];
        }
        if ($fresh) {
            \course_modinfo::clear_instance_cache($courseid);
            // A long HTTP call may span a role or completion change in another request.
            reload_all_capabilities();
            if (class_exists('\\availability_completion\\condition')) {
                \availability_completion\condition::wipe_static_cache();
            }
        }
        $modinfo = get_fast_modinfo($course, $userid ?? -1);
        $policies = $DB->get_records('local_courserag_policy', ['courseid' => $courseid], '', 'cmid,excluded');
        foreach ($modinfo->get_cms() as $cm) {
            if (!in_array($cm->modname, self::MODS, true) || !empty($policies[$cm->id]->excluded)
                    || ($cmids !== null && !in_array((int)$cm->id, $cmids, true))) {
                continue;
            }
            // Hidden sources are never indexed, including when the current user is an administrator.
            $section = $modinfo->get_section_info($cm->sectionnum);
            if (!$cm->visible || !$section || !$section->visible) {
                continue;
            }
            if ($userid !== null && !self::accessible($cm, $userid)) {
                continue;
            }
            $record = $DB->get_record($cm->modname, ['id' => $cm->instance]);
            if ($record && $userid !== null && $cm->modname === 'lesson') {
                $record = self::effective_lesson($record, $userid);
            }
            if (!$record || ($cm->modname === 'lesson' && !self::simple_lesson($record))) {
                continue;
            }
            if ($userid !== null && $cm->modname === 'lesson') {
                $now = time();
                if ((!empty($record->available) && $now < $record->available)
                        || (!empty($record->deadline) && $now >= $record->deadline)) {
                    continue;
                }
            }
            $base = ['cmid' => (int)$cm->id, 'course_id' => $courseid,
                'title' => (string)$cm->name, 'section' => get_section_name($courseid, $section),
                'url' => (new \moodle_url('/mod/' . $cm->modname . '/view.php', ['id' => $cm->id]))->out(false)];
            if ($cm->modname === 'page') {
                self::html($out, $base, 'page', 0, (string)$record->content, 'mod_page', 'content');
            } else if ($cm->modname === 'book') {
                $parenthidden = false;
                foreach ($DB->get_records('book_chapters', ['bookid' => $record->id], 'pagenum,id') as $chapter) {
                    if (empty($chapter->subchapter)) {
                        $parenthidden = !empty($chapter->hidden);
                    }
                    if ($parenthidden || !empty($chapter->hidden)) {
                        continue;
                    }
                    $part = $base;
                    $part['title'] .= ' — ' . $chapter->title;
                    $part['url'] .= '&chapterid=' . (int)$chapter->id;
                    self::html($out, $part, 'chapter', (int)$chapter->id, (string)$chapter->content,
                        'mod_book', 'chapter');
                }
            } else if ($cm->modname === 'lesson') {
                foreach ($DB->get_records('lesson_pages', ['lessonid' => $record->id]) as $page) {
                    $part = $base;
                    $part['title'] .= ' — ' . $page->title;
                    $part['url'] .= '&pageid=' . (int)$page->id;
                    self::html($out, $part, 'lessonpage', (int)$page->id, (string)$page->contents,
                        'mod_lesson', 'page_contents');
                }
            } else {
                self::files($out, $base, 'mod_' . $cm->modname, 'content', 0);
            }
        }
        return $out;
    }

    public static function accessible(\cm_info $cm, int $userid): bool {
        $context = \context_module::instance($cm->id);
        $capability = 'mod/' . $cm->modname . ($cm->modname === 'book' ? ':read' : ':view');
        if (!$cm->uservisible || !has_capability($capability, $context, $userid)) {
            return false;
        }
        if (class_exists('\\local_classhours\\access')
                && method_exists('\\local_classhours\\access', 'closed_reason')
                && \local_classhours\access::closed_reason($cm, $userid) !== null) {
            return false;
        }
        return true;
    }

    /** Dates, mot de passe et durée tels que cet utilisateur les a, dérogations comprises. */
    private static function effective_lesson(\stdClass $record, int $userid): \stdClass {
        global $CFG, $DB;
        if (!$DB->record_exists('lesson_overrides', ['lessonid' => $record->id])) {
            return $record;
        }
        require_once($CFG->dirroot . '/mod/lesson/locallib.php');
        $lesson = new \lesson(clone $record);
        $lesson->update_effective_access($userid);
        return $lesson->properties();
    }

    /** Conservative V1: no questions, passwords, timers, dependencies or non-linear jumps. */
    public static function simple_lesson(\stdClass $lesson): bool {
        global $DB;
        if (!empty($lesson->usepassword) || !empty($lesson->dependency) || !empty($lesson->timelimit)
                || !empty($lesson->grade) || !empty($lesson->displayleftif) || !empty($lesson->nextpagedefault)) {
            return false;
        }
        $pages = $DB->get_records('lesson_pages', ['lessonid' => $lesson->id]);
        if (!$pages) {
            return false;
        }
        $first = null;
        foreach ($pages as $page) {
            if ((int)$page->qtype !== 20) {
                return false;
            }
            if (!(int)$page->prevpageid) {
                if ($first !== null) {
                    return false;
                }
                $first = $page;
            }
        }
        $seen = [];
        for ($page = $first; $page; $page = $pages[$page->nextpageid] ?? null) {
            if (isset($seen[$page->id])) {
                return false;
            }
            $seen[$page->id] = true;
            foreach ($DB->get_records('lesson_answers', ['pageid' => $page->id]) as $answer) {
                $allowed = $page->nextpageid ? [-1, (int)$page->nextpageid] : [-9, -1];
                if ($page->prevpageid) {
                    $allowed[] = -40; // Moodle's LESSON_PREVIOUSPAGE.
                    $allowed[] = (int)$page->prevpageid;
                }
                if (!in_array((int)$answer->jumpto, $allowed, true)) {
                    return false;
                }
            }
        }
        return count($seen) === count($pages);
    }

    private static function html(array &$out, array $base, string $kind, int $itemid,
            string $html, string $component, string $area): void {
        $source = $base + ['format' => 'html', 'html' => $html];
        self::add($out, $source, $kind . ':' . $itemid, $html);
        // Only files actually linked from the permitted pedagogical content, never all file areas.
        self::files($out, $base, $component, $area, $itemid, $html);
    }

    private static function files(array &$out, array $base, string $component, string $area,
            int $itemid, ?string $html = null): void {
        $context = \context_module::instance($base['cmid']);
        foreach (get_file_storage()->get_area_files($context->id, $component, $area, $itemid,
                'filepath,filename', false) as $file) {
            $format = strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION));
            if (!in_array($format, self::FORMATS, true) || $file->is_external_file()
                    || $file->get_filesize() > 20000000) {
                continue;
            }
            if ($html !== null && strpos(rawurldecode($html), '@@PLUGINFILE@@'
                    . $file->get_filepath() . $file->get_filename()) === false) {
                continue;
            }
            $source = $base + ['format' => $format, 'fileid' => (int)$file->get_id()];
            $source['title'] .= ' — ' . $file->get_filename();
            // Activity/parent URL preserves Moodle's native access checks and presentation.
            self::add($out, $source, 'file:' . $file->get_id(), $file->get_contenthash());
        }
    }

    private static function add(array &$out, array $source, string $key, string $content): void {
        $source['sourcekey'] = hash('sha256', $source['course_id'] . ':' . $source['cmid'] . ':' . $key);
        $source['content_hash'] = hash('sha256', json_encode([$source['title'], $source['section'],
            $source['url'], $source['format'], $content], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $out[$source['sourcekey']] = $source;
    }

    public static function payload(array $source): array {
        $content = $source['html'] ?? null;
        if ($content === null) {
            $file = get_file_storage()->get_file_by_id($source['fileid']);
            if (!$file || $file->is_external_file()) {
                throw new \moodle_exception('filenotfound', 'error');
            }
            $content = $file->get_content();
        }
        return ['title' => \core_text::substr($source['title'], 0, 512),
            'section' => \core_text::substr($source['section'], 0, 512),
            'format' => $source['format'], 'content' => base64_encode($content)];
    }
}

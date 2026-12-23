<?php
namespace local_courserag;
defined('MOODLE_INTERNAL') || die();

/** @covers \local_courserag\catalog @covers \local_courserag\manager @covers \local_courserag\retrieval */
final class access_test extends \advanced_testcase {
    private function setup_course(): array {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $g = $this->getDataGenerator();
        $course = $g->create_course();
        $student = $g->create_user();
        $g->enrol_user($student->id, $course->id, 'student');
        $assign = $g->create_module('assign', ['course' => $course->id]);
        set_config('enabled', 1, 'local_courserag');
        $DB->insert_record('local_courserag_course', (object)['courseid' => $course->id, 'enabled' => 1]);
        return [$g, $course, $student, $assign];
    }

    private function publish_catalog(int $courseid): void {
        global $DB;
        foreach (catalog::scan($courseid) as $key => $source) {
            $DB->insert_record('local_courserag_source', (object)['courseid' => $courseid,
                'cmid' => $source['cmid'], 'sourcekey' => $key, 'contenthash' => $source['content_hash'],
                'title' => $source['title'], 'revision' => 1, 'status' => 'ready']);
        }
    }

    public function test_current_hash_and_visibility_override_index(): void {
        global $DB;
        [$g, $course, $student, $assign] = $this->setup_course();
        $page = $g->create_module('page', ['course' => $course->id, 'content' => '<p>MQTT</p>']);
        $this->publish_catalog($course->id);
        $this->setUser($student);
        $this->assertCount(1, manager::allowed($course->id, $assign->cmid, $student->id));
        $DB->set_field('page', 'content', '<p>Revised</p>', ['id' => $page->id]);
        $this->assertSame([], manager::allowed($course->id, $assign->cmid, $student->id));
        $DB->set_field('page', 'content', '<p>MQTT</p>', ['id' => $page->id]);
        set_coursemodule_visible($page->cmid, 0);
        $this->assertSame([], manager::allowed($course->id, $assign->cmid, $student->id));
    }

    public function test_empty_assignment_selection_and_course_exclusion(): void {
        global $DB;
        [$g, $course, $student, $assign] = $this->setup_course();
        $page = $g->create_module('page', ['course' => $course->id]);
        $this->publish_catalog($course->id);
        $DB->insert_record('local_courserag_policy', (object)['courseid' => $course->id,
            'cmid' => $assign->cmid, 'mode' => 'selected', 'selection' => '[]']);
        $this->setUser($student);
        $this->assertSame([], manager::allowed($course->id, $assign->cmid, $student->id));
        $DB->set_field('local_courserag_policy', 'selection', json_encode([(int)$page->cmid]), ['cmid' => $assign->cmid]);
        $this->assertCount(1, manager::allowed($course->id, $assign->cmid, $student->id));
        $DB->insert_record('local_courserag_policy', (object)['courseid' => $course->id,
            'cmid' => $page->cmid, 'excluded' => 1]);
        $this->assertSame([], manager::allowed($course->id, $assign->cmid, $student->id));
    }

    public function test_hidden_book_parent_and_questions_are_not_sources(): void {
        [$g, $course, $student] = $this->setup_course();
        $book = $g->create_module('book', ['course' => $course->id]);
        $bg = $g->get_plugin_generator('mod_book');
        $bg->create_chapter(['bookid' => $book->id, 'pagenum' => 1, 'hidden' => 1]);
        $bg->create_chapter(['bookid' => $book->id, 'pagenum' => 2, 'subchapter' => 1, 'hidden' => 0]);
        $visible = $bg->create_chapter(['bookid' => $book->id, 'pagenum' => 3, 'hidden' => 0]);
        $lesson = $g->create_module('lesson', ['course' => $course->id, 'grade' => 0]);
        $lg = $g->get_plugin_generator('mod_lesson');
        $lg->create_content($lesson);
        $lg->create_question_truefalse($lesson);
        $this->setUser($student);
        $sources = array_values(catalog::scan($course->id, $student->id));
        $this->assertCount(1, $sources);
        $this->assertStringContainsString('chapterid=' . $visible->id, $sources[0]['url']);
    }

    public function test_date_and_group_availability(): void {
        global $DB;
        [$g, $course, $student, $assign] = $this->setup_course();
        $group = $g->create_group(['courseid' => $course->id]);
        $page = $g->create_module('page', ['course' => $course->id]);
        $this->publish_catalog($course->id);
        $this->setUser($student);
        $DB->set_field('course_modules', 'availability', json_encode(['op' => '&', 'showc' => [true],
            'c' => [['type' => 'group', 'id' => (int)$group->id]]]), ['id' => $page->cmid]);
        rebuild_course_cache($course->id, true);
        $this->assertSame([], manager::allowed($course->id, $assign->cmid, $student->id));
        $DB->set_field('course_modules', 'availability', json_encode(['op' => '&', 'showc' => [true],
            'c' => [['type' => 'date', 'd' => '>=', 't' => time() + DAYSECS]]]), ['id' => $page->cmid]);
        rebuild_course_cache($course->id, true);
        $this->assertSame([], manager::allowed($course->id, $assign->cmid, $student->id));
    }

    public function test_revoked_history_discards_derived_assistant_turns(): void {
        [$g, $course, $student, $assign] = $this->setup_course();
        $page = $g->create_module('page', ['course' => $course->id]);
        $this->publish_catalog($course->id);
        $this->setUser($student);
        $allowed = manager::allowed($course->id, $assign->cmid, $student->id);
        $refs = json_encode([retrieval::reference(reset($allowed))]);
        $rows = [1 => (object)['role' => 'user', 'content' => 'Question'],
            2 => (object)['role' => 'assistant', 'content' => 'Source', 'ragrefs' => $refs],
            3 => (object)['role' => 'assistant', 'content' => 'Paraphrase', 'ragrefs' => null]];
        $access = (object)['course' => $course, 'cm' => get_fast_modinfo($course)->get_cm($assign->cmid)];
        $this->assertCount(3, retrieval::filter_history($rows, $access));
        set_coursemodule_visible($page->cmid, 0);
        $this->assertSame([1], array_keys(retrieval::filter_history($rows, $access)));
    }

    public function test_only_linked_pedagogical_file_areas_are_indexed(): void {
        [$g, $course, $student] = $this->setup_course();
        $page = $g->create_module('page', ['course' => $course->id,
            'content' => '<p>Cours</p><a href="@@PLUGINFILE@@/notes.txt">Notes</a>']);
        $context = \context_module::instance($page->cmid);
        $fileinfo = ['contextid' => $context->id, 'component' => 'mod_page',
            'filearea' => 'content', 'itemid' => 0, 'filepath' => '/', 'filename' => 'notes.txt'];
        $fs = get_file_storage();
        $fs->create_file_from_string($fileinfo, 'Document pédagogique');
        $fileinfo['filename'] = 'orphan.txt';
        $fs->create_file_from_string($fileinfo, 'Unreferenced');
        $fileinfo['component'] = 'assignsubmission_file';
        $fileinfo['filearea'] = 'submission_files';
        $fileinfo['filename'] = 'student.txt';
        $fs->create_file_from_string($fileinfo, 'Student work');
        $this->setUser($student);
        $sources = catalog::scan($course->id, $student->id);
        $this->assertCount(2, $sources); // Page plus linked notes, neither orphan nor submission.
        $titles = implode(' ', array_column($sources, 'title'));
        $this->assertStringContainsString('notes.txt', $titles);
        $this->assertStringNotContainsString('orphan.txt', $titles);
        $this->assertStringNotContainsString('student.txt', $titles);
    }
    public function test_lesson_overrides_apply_to_the_student(): void {
        global $DB;
        [$g, $course, $student] = $this->setup_course();
        $other = $g->create_user();
        $g->enrol_user($other->id, $course->id, 'student');
        $lesson = $g->create_module('lesson', ['course' => $course->id, 'grade' => 0]);
        $g->get_plugin_generator('mod_lesson')->create_content($lesson);
        $DB->insert_record('lesson_overrides', (object)['lessonid' => $lesson->id, 'userid' => $student->id,
            'available' => time() + DAYSECS]);
        $this->setUser($student);
        $this->assertCount(0, catalog::scan($course->id, $student->id));
        $this->setUser($other);
        $this->assertCount(1, catalog::scan($course->id, $other->id));
    }
}

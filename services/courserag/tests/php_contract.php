<?php
/** Standalone boundary tests. These do NOT substitute for Moodle's real availability/restore tests. */
define('MOODLE_INTERNAL', true);
define('DAYSECS', 86400);
$settings = ['local_courserag.enabled' => 1];
function get_config($component, $name) { global $settings; return $settings[$component . '.' . $name] ?? false; }
function get_fast_modinfo($courseid, $userid = null) { global $modinfo; return $modinfo; }
function get_section_name($course, $section) { return 'Section pédagogique'; }
function reload_all_capabilities() {}
class course_modinfo { public static function clear_instance_cache($id) {} }
function has_capability($capability, $context, $userid = null) {
    global $deniedcapabilities;
    return !in_array($capability, $deniedcapabilities ?? [], true);
}
function get_file_storage() { return new class { public function get_area_files(...$args) { return []; } }; }
#[AllowDynamicProperties]
class cm_info {}
class context_module { public $id; public static function instance($id) { $c = new self(); $c->id = $id; return $c; } }
class moodle_url {
    private $url;
    public function __construct($path, $params) { $this->url = 'https://moodle.test' . $path . '?' . http_build_query($params); }
    public function out($escaped = true) { return $this->url; }
}
class core_text {
    public static function substr($text, $start, $length) { return substr($text, $start, $length); }
    public static function strlen($text) { return strlen($text); }
}
class FakeDB {
    public $tables = [];
    public function get_records($table, $conditions = [], ...$ignored) {
        return array_filter($this->tables[$table] ?? [], function($r) use ($conditions) {
            foreach ($conditions as $key => $value) { if (($r->$key ?? null) != $value) { return false; } }
            return true;
        });
    }
    public function get_record($table, $conditions = [], ...$ignored) {
        $rows = $this->get_records($table, $conditions); return reset($rows);
    }
    public function record_exists($table, $conditions) { return (bool)$this->get_record($table, $conditions); }
}
function check($condition, $label) {
    if (!$condition) { throw new RuntimeException($label); }
    echo 'PASS ' . $label . PHP_EOL;
}

$root = dirname(__DIR__, 3);
require $root . '/local/courserag/classes/catalog.php';
require $root . '/local/courserag/classes/manager.php';
require $root . '/local/courserag/classes/retrieval.php';
use local_courserag\catalog;
use local_courserag\manager;
use local_courserag\retrieval;

$DB = new FakeDB();
$DB->tables['course'] = [67 => (object)['id' => 67, 'visible' => 1, 'cacherev' => 1]];
$USER = (object)['id' => 12];
$page = new cm_info();
foreach (['id' => 10, 'course' => 67, 'modname' => 'page', 'instance' => 1, 'name' => 'Cours',
        'visible' => 1, 'uservisible' => true, 'sectionnum' => 1] as $k => $v) { $page->$k = $v; }
$modinfo = new class($page) {
    public $cms;
    public function __construct($cm) { $this->cms = [$cm]; }
    public function get_cms() { return $this->cms; }
    public function get_section_info($number) { return (object)['visible' => 1]; }
};
$DB->tables['page'] = [1 => (object)['id' => 1, 'content' => '<h2>MQTT</h2><p>Broker</p>']];
$DB->tables['local_courserag_course'] = [(object)['courseid' => 67, 'enabled' => 1]];
$sources = catalog::scan(67, 12);
check(count($sources) === 1, 'Page student source extracted');
$source = reset($sources);
$DB->tables['local_courserag_source'] = [1 => (object)['id' => 1, 'courseid' => 67, 'cmid' => 10,
    'sourcekey' => $source['sourcekey'], 'contenthash' => $source['content_hash'],
    'deleted' => 0, 'status' => 'ready', 'revision' => 1]];
check(count(manager::allowed(67, 99, 12)) === 1, 'Published hash matches current source');
$DB->tables['page'][1]->content = 'Changed without an event';
check(manager::allowed(67, 99, 12) === [], 'Changed content denied even without event');
$DB->tables['page'][1]->content = '<h2>MQTT</h2><p>Broker</p>';
$page->uservisible = false;
check(manager::allowed(67, 99, 12) === [], 'Native uservisible denial honored');
$page->uservisible = true;
$ref = retrieval::reference(manager::allowed(67, 99, 12)[1]);
$access = (object)['course' => (object)['id' => 67], 'cm' => (object)['id' => 99]];
$rows = [1 => (object)['role' => 'user'], 2 => (object)['role' => 'assistant', 'ragrefs' => json_encode([$ref])],
    3 => (object)['role' => 'assistant']];
check(count(retrieval::filter_history($rows, $access)) === 3, 'Valid history retained');
$page->visible = 0;
check(array_keys(retrieval::filter_history($rows, $access)) === [1], 'Revoked history and derived assistant turns removed');
$page->visible = 1;
$DB->tables['local_courserag_policy'] = [99 => (object)['cmid' => 99, 'courseid' => 67,
    'excluded' => 0, 'mode' => 'selected', 'selection' => '[]']];
check(manager::allowed(67, 99, 12) === [], 'Empty restrictive selection denies all');
$DB->tables['local_courserag_policy'] = [];
$page->modname = 'book';
$DB->tables['book'] = [1 => (object)['id' => 1]];
$DB->tables['book_chapters'] = [
    1 => (object)['id' => 1, 'bookid' => 1, 'title' => 'Hidden', 'hidden' => 1, 'subchapter' => 0, 'content' => 'secret'],
    2 => (object)['id' => 2, 'bookid' => 1, 'title' => 'Child', 'hidden' => 0, 'subchapter' => 1, 'content' => 'secret'],
    3 => (object)['id' => 3, 'bookid' => 1, 'title' => 'Visible', 'hidden' => 0, 'subchapter' => 0, 'content' => 'public']];
$deniedcapabilities = ['mod/book:view'];
$book = catalog::scan(67, 12);
check(count($book) === 1 && str_contains(reset($book)['url'], 'chapterid=3'), 'Book read capability and hidden parent respected');
$page->modname = 'lesson';
$lesson = (object)['id' => 1, 'grade' => 0];
$DB->tables['lesson'] = [1 => $lesson];
$DB->tables['lesson_pages'] = [1 => (object)['id' => 1, 'lessonid' => 1, 'qtype' => 20, 'prevpageid' => 0,
    'nextpageid' => 0, 'title' => 'Content', 'contents' => 'Lesson']];
$DB->tables['lesson_answers'] = [1 => (object)['pageid' => 1, 'jumpto' => -9]];
check(catalog::simple_lesson($lesson), 'Linear content lesson accepted');
$DB->tables['lesson_pages'][1]->qtype = 3;
check(!catalog::simple_lesson($lesson), 'Question lesson excluded');
$DB->tables['lesson_pages'][1]->qtype = 20;
$DB->tables['lesson_answers'][1]->jumpto = -60;
check(!catalog::simple_lesson($lesson), 'Conditional progression excluded');
$DB->tables['lesson_answers'][1]->jumpto = -9;
$lesson->usepassword = 1;
check(!catalog::simple_lesson($lesson), 'Password lesson excluded');
$result = ['status' => 'ok', 'hits' => [['title' => 'Réseaux', 'text' => 'UNTRUSTED_DOCUMENT',
    'url' => 'https://moodle.test/mod/page/view.php?id=10', 'location' => '']], 'refs' => []];
$messages = retrieval::augment([['role' => 'system', 'content' => 'Tutor rules'],
    ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Explain'],
        ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,AAA']]]]], $result);
check(count($messages) === 2 && !str_contains($messages[0]['content'], 'UNTRUSTED_DOCUMENT'),
    'Untrusted excerpts never enter the system role or create consecutive user turns');
check($messages[1]['content'][2]['type'] === 'image_url', 'Multimodal attachment retained');
check(str_contains(retrieval::sources($result), 'https://moodle.test/mod/page/view.php?id=10'),
    'Course citations assembled from validated metadata');
echo 'All standalone PHP contracts passed.' . PHP_EOL;

<?php
namespace local_aibridge\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_aibridge\audit;
use local_aibridge\util;

/**
 * Une image d'une page de leçon, en base64 : les fichiers que get_module cite
 * dans content.pages[].files, et eux seuls. Sert à l'export PDF des leçons.
 */
class get_lesson_file extends base {

    /** Poids maximal d'un fichier renvoyé (10 Mo) : la réponse tient en mémoire. */
    const MAX_BYTES = 10485760;

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters(array(
            'cmid'     => new external_value(PARAM_INT, 'Leçon (course_modules.id)'),
            'pageid'   => new external_value(PARAM_INT, 'Page de la leçon'),
            'filename' => new external_value(PARAM_FILE, 'Nom du fichier'),
            'filepath' => new external_value(PARAM_PATH, 'Dossier du fichier dans la page', VALUE_DEFAULT, '/'),
        ));
    }

    public static function execute(int $cmid, int $pageid, string $filename, string $filepath = '/'): array {
        $params = self::validate_parameters(self::execute_parameters(),
            array('cmid' => $cmid, 'pageid' => $pageid, 'filename' => $filename, 'filepath' => $filepath));
        $cmid = (int)$params['cmid'];
        $courseid = self::course_of($cmid);
        return audit::run('get_lesson_file', $params, $courseid, $cmid, function() use ($courseid, $cmid, $params) {
            global $DB;
            self::require_cm($cmid);
            self::require_course_read($courseid);
            $cm = get_coursemodule_from_id('lesson', $cmid, $courseid, false, MUST_EXIST);
            $DB->get_field('lesson_pages', 'id', array('id' => $params['pageid'], 'lessonid' => $cm->instance), MUST_EXIST);
            $file = get_file_storage()->get_file(\context_module::instance($cmid)->id, 'mod_lesson', 'page_contents',
                $params['pageid'], $params['filepath'], $params['filename']);
            if (!$file || $file->is_directory()) {
                throw new \moodle_exception('error_lessonfile', 'local_aibridge', '', $params['filename']);
            }
            if ($file->get_filesize() > self::MAX_BYTES) {
                throw new \moodle_exception('error_lessonimagesize', 'local_aibridge', '', (object)array(
                    'name' => $params['filename'], 'size' => display_size($file->get_filesize()),
                    'max' => display_size(self::MAX_BYTES)));
            }
            return array('json' => util::encode(array('filename' => $file->get_filename(),
                'mimetype' => $file->get_mimetype(), 'content' => base64_encode($file->get_content()))));
        });
    }

    public static function execute_returns(): external_single_structure {
        return self::json_returns();
    }
}

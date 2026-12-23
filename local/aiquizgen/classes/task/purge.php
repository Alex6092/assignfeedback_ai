<?php
namespace local_aiquizgen\task;

defined('MOODLE_INTERNAL') || die();

use local_aiquizgen\job_handler;

/**
 * Efface la source et les questions brutes des générations terminées : elles ne
 * servent qu'à construire le test, et le document déposé peut être protégé par
 * le droit d'auteur. La demande, son état et son journal restent.
 *
 * @package local_aiquizgen
 */
class purge extends \core\task\scheduled_task {

    /** Durée de conservation après la fin de la génération. */
    const KEEP = YEARSECS;

    public function get_name() {
        return get_string('task_purge', 'local_aiquizgen');
    }

    public function execute() {
        global $DB;
        $fs   = get_file_storage();
        $jobs = $DB->get_records_select(job_handler::TABLE,
            'status IN (?, ?) AND timemodified < ? AND (sourcetext IS NOT NULL OR generated IS NOT NULL)',
            array('done', 'failed', time() - self::KEEP), 'id', 'id, courseid');
        foreach ($jobs as $job) {
            $context = \context_course::instance((int)$job->courseid, IGNORE_MISSING);
            if ($context) {
                $fs->delete_area_files($context->id, 'local_aiquizgen', 'source', (int)$job->id);
            }
            $DB->execute('UPDATE {' . job_handler::TABLE . '} SET sourcetext = NULL, generated = NULL WHERE id = ?',
                array((int)$job->id));
        }
        if ($jobs) {
            mtrace('local_aiquizgen: ' . count($jobs) . ' source(s) effacée(s)');
        }
    }
}

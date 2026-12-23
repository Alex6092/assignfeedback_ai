<?php
namespace local_notebook\task;
defined('MOODLE_INTERNAL') || die();

/** Libère chaque nuit les espaces de travail des copies remises. */
class release extends \core\task\scheduled_task {
    public function get_name() {
        return get_string('releasetask', 'local_notebook');
    }

    public function execute() {
        mtrace('Notebook workspaces released: ' . \local_notebook\manager::release_finished());
    }
}

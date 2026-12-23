<?php
namespace local_attemptcheck\task;

defined('MOODLE_INTERNAL') || die();

use local_attemptcheck\notifier;

/**
 * Analyse d'une seule tentative : ne sert plus qu'aux tâches déjà en file au
 * moment de la mise à jour (voir analyse_activity).
 *
 * Données : type (quiz|assign), id.
 */
class analyse_item extends \core\task\adhoc_task {

    public function get_name() {
        return get_string('task_analyse', 'local_attemptcheck');
    }

    public function execute() {
        $data = $this->get_custom_data();
        if (empty($data->type) || empty($data->id) || !in_array($data->type, array('quiz', 'assign'), true)) {
            return;
        }
        notifier::submitted((string)$data->type, (int)$data->id);
    }
}

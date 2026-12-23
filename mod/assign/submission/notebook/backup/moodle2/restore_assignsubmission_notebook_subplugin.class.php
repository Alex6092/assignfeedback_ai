<?php
defined('MOODLE_INTERNAL') || die();

class restore_assignsubmission_notebook_subplugin extends restore_subplugin {
    protected $activeversion = 0;
    /** @var int[] identifiant dans la sauvegarde => identifiant restauré */
    protected $versions = [];

    protected function define_assign_subplugin_structure() {
        return [new restore_path_element($this->get_namefor('version'), $this->get_pathfor('/notebook_version'))];
    }
    protected function define_submission_subplugin_structure() {
        return [new restore_path_element($this->get_namefor('run'), $this->get_pathfor('/notebook_run'))];
    }
    public function process_assignsubmission_notebook_version($data) {
        global $DB;
        $data = (object)$data;
        $oldid = $data->id;
        $active = (int)$data->activeversion === (int)$oldid;
        unset($data->id, $data->activeversion);
        $data->cmid = $this->task->get_moduleid();
        $data->userid = $this->get_mappingid('user', $data->userid, $this->task->get_userid());
        // Recalculé : les sauvegardes ne le contiennent pas.
        $data->testsweight = \local_notebook\manager::weight((string)$data->bundle);
        // Validation can be reused only with a stored release; remote jobs are not restored.
        if ($data->status !== 'valid' || empty($data->released)) {
            $data->status = 'draft';
        }
        $id = $DB->insert_record('local_notebook_version', $data);
        $this->versions[(int)$oldid] = (int)$id;
        if ($active && $data->status === 'valid') {
            $this->activeversion = $id;
        }
    }
    public function process_assignsubmission_notebook_run($data) {
        global $DB;
        $data = (object)$data;
        $oldid = $data->id;
        unset($data->id);
        $data->cmid = $this->task->get_moduleid();
        $data->userid = $this->get_mappingid('user', $data->userid);
        $data->submissionid = $this->get_mappingid('submission', $data->submissionid);
        // La sauvegarde donne les remises avant les versions : l'ancien identifiant est gardé
        // en négatif, puis remplacé dans after_execute_assign().
        $data->versionid = -(int)$data->versionid;
        $data->status = 'restored';
        $id = $DB->insert_record('local_notebook_run', $data);
        $this->set_mapping('notebook_run', $oldid, $id, true);
    }
    protected function after_execute_assign() {
        global $DB;
        // Appelée pour chaque devoir restauré, notebook ou non, et avant que le cache du cours
        // connaisse le nouveau module : tout se fait en base, sans construire l'objet assign.
        $cmid = $this->task->get_moduleid();
        foreach ($this->versions as $oldid => $newid) {
            $DB->set_field('local_notebook_run', 'versionid', $newid, ['cmid' => $cmid, 'versionid' => -$oldid]);
        }
        $DB->set_field_select('local_notebook_run', 'versionid', 0, 'cmid = ? AND versionid < 0', [$cmid]);
        // Réglage recopié avec l'ancien identifiant ; absent d'un devoir sans notebook.
        $DB->set_field('assign_plugin_config', 'value', $this->activeversion, ['name' => 'version',
            'assignment' => $this->get_new_parentid('assign'), 'subtype' => 'assignsubmission', 'plugin' => 'notebook']);
    }
    protected function after_execute_submission() {
        $this->add_related_files('assignsubmission_notebook', 'submission', 'notebook_run');
    }
}

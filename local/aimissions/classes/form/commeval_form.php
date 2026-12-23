<?php
namespace local_aimissions\form;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * Correction par l'enseignant d'une évaluation de communication proposée par l'IA.
 *
 * customdata attendu : colours (array couleur => libellé)
 */
class commeval_form extends \moodleform {

    protected function definition() {
        $mform = $this->_form;

        $mform->addElement('select', 'colour', get_string('comm_col_level', 'local_aimissions'),
            $this->_customdata['colours']);
        $mform->addElement('text', 'score', get_string('comm_score', 'local_aimissions'), array('size' => 4));
        $mform->setType('score', PARAM_INT);
        $mform->addRule('score', null, 'numeric', null, 'client');
        $mform->addElement('textarea', 'comment', get_string('comm_col_comment', 'local_aimissions'),
            array('rows' => 6, 'cols' => 70));
        $mform->setType('comment', PARAM_TEXT);

        $this->add_action_buttons(true, get_string('savechanges'));
    }

    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if ((int)$data['score'] < 0 || (int)$data['score'] > 100) {
            $errors['score'] = get_string('comm_score_range', 'local_aimissions');
        }
        return $errors;
    }
}

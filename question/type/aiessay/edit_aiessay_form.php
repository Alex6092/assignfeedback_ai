<?php
defined('MOODLE_INTERNAL') || die();

/**
 * Formulaire d'édition d'une question AI Essay.
 *
 * Hérite du formulaire standard de question Moodle ; on ajoute les champs
 * spécifiques à la composition (UI réponse + pièces jointes) et la config
 * IA (prompt, corrigé attendu, compétences, overrides URL/modèle/clé/vision).
 */
class qtype_aiessay_edit_form extends question_edit_form {

    public function qtype() {
        return 'aiessay';
    }

    protected function definition_inner($mform) {
        // --- Options de réponse. Pas de pièces jointes ni de limite de mots : l'IA ne lit que le texte. ---
        $mform->addElement('header', 'responseoptions',
            get_string('responseoptions', 'qtype_aiessay'));

        $mform->addElement('select', 'responseformat',
            get_string('responseformat', 'qtype_aiessay'),
            array(
                'editor'             => get_string('formateditor', 'qtype_aiessay'),
                'plain'              => get_string('formatplain', 'qtype_aiessay'),
                'monospaced'         => get_string('formatmonospaced', 'qtype_aiessay'),
            )
        );
        $mform->setDefault('responseformat', 'editor');

        $mform->addElement('select', 'responserequired',
            get_string('responserequired', 'qtype_aiessay'),
            array(0 => get_string('responsenotrequired', 'qtype_aiessay'),
                  1 => get_string('responseisrequired', 'qtype_aiessay')));
        $mform->setDefault('responserequired', 1);

        $mform->addElement('select', 'responsefieldlines',
            get_string('responsefieldlines', 'qtype_aiessay'),
            array_combine(range(5, 40, 5), range(5, 40, 5)));
        $mform->setDefault('responsefieldlines', 15);

        // --- Configuration IA ---
        $mform->addElement('header', 'aiconfig',
            get_string('aiconfig_heading', 'qtype_aiessay'));

        // Champs de contenu en PARAM_RAW : PARAM_TEXT passe par strip_tags(), qui
        // détruit le code source (« #include <iostream> » perd <iostream>, un
        // « i<n » ouvre une balise jamais fermée et avale tout le reste). Ces
        // valeurs ne sont jamais affichées sans échappement (prompts LLM + textarea).
        $mform->addElement('textarea', 'systemprompt',
            get_string('systemprompt', 'qtype_aiessay'),
            array('rows' => 6, 'cols' => 60));
        $mform->setType('systemprompt', PARAM_RAW);
        $mform->addHelpButton('systemprompt', 'systemprompt', 'qtype_aiessay');

        $mform->addElement('textarea', 'expectedanswer',
            get_string('expectedanswer', 'qtype_aiessay'),
            array('rows' => 6, 'cols' => 60));
        $mform->setType('expectedanswer', PARAM_RAW);
        $mform->addHelpButton('expectedanswer', 'expectedanswer', 'qtype_aiessay');

        $mform->addElement('textarea', 'competencies',
            get_string('competencies', 'qtype_aiessay'),
            array('rows' => 3, 'cols' => 60));
        $mform->setType('competencies', PARAM_RAW);
        $mform->addHelpButton('competencies', 'competencies', 'qtype_aiessay');

        // --- Overrides URL / Modèle / Clé ---
        $mform->addElement('header', 'aioverrides',
            get_string('aioverrides_heading', 'qtype_aiessay'));

        $mform->addElement('advcheckbox', 'apiurl_override',
            get_string('apiurl_override', 'qtype_aiessay'));
        $mform->setDefault('apiurl_override', 0);
        $mform->addElement('text', 'apiurl', get_string('apiurl', 'qtype_aiessay'),
            array('size' => 60));
        $mform->setType('apiurl', PARAM_URL);
        $mform->addHelpButton('apiurl', 'apiurl', 'qtype_aiessay');
        $mform->disabledIf('apiurl', 'apiurl_override', 'notchecked');

        $mform->addElement('advcheckbox', 'model_override',
            get_string('model_override', 'qtype_aiessay'));
        $mform->setDefault('model_override', 0);
        $mform->addElement('text', 'model', get_string('model', 'qtype_aiessay'),
            array('size' => 40));
        $mform->setType('model', PARAM_TEXT);
        $mform->addHelpButton('model', 'model', 'qtype_aiessay');
        $mform->disabledIf('model', 'model_override', 'notchecked');

        $mform->addElement('advcheckbox', 'apikey_override',
            get_string('apikey_override', 'qtype_aiessay'));
        $mform->setDefault('apikey_override', 0);
        $mform->addElement('passwordunmask', 'apikey',
            get_string('apikey', 'qtype_aiessay'), array('size' => 60));
        $mform->setType('apikey', PARAM_RAW);
        $mform->addHelpButton('apikey', 'apikey', 'qtype_aiessay');
        $mform->disabledIf('apikey', 'apikey_override', 'notchecked');
    }

    /**
     * On utilise PARAM_RAW pour les champs cleartext stockés en TEXT.
     */
    protected function data_preprocessing($question) {
        $question = parent::data_preprocessing($question);
        if (!empty($question->options)) {
            $question->responseformat       = \qtype_aiessay::text_format((string)$question->options->responseformat);
            $question->responserequired     = $question->options->responserequired;
            $question->responsefieldlines   = $question->options->responsefieldlines;
            $question->systemprompt              = $question->options->systemprompt;
            $question->expectedanswer            = $question->options->expectedanswer;
            $question->competencies              = $question->options->competencies;
            $question->apiurl                    = $question->options->apiurl;
            $question->apiurl_override           = $question->options->apiurl_override;
            $question->model                     = $question->options->model;
            $question->model_override            = $question->options->model_override;
            $question->apikey                    = \local_aifeedback\secret::decrypt((string)$question->options->apikey);
            $question->apikey_override           = $question->options->apikey_override;
        }
        return $question;
    }
}

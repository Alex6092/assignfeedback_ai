<?php
defined('MOODLE_INTERNAL') || die();

/**
 * Renderer pour qtype_aiessay.
 *
 * - formulation_and_controls : zone de saisie (éditeur HTML ou texte)
 * - feedback : carte structurée IA quand la note est arrivée (à la review)
 */
class qtype_aiessay_renderer extends qtype_renderer {

    public function formulation_and_controls(question_attempt $qa, question_display_options $options) {
        $question = $qa->get_question();
        $responseoutput = $this->response_area($qa, $question, $options);
        $files = '';
        if ($options->readonly) {
            $files = $this->files_read_only($qa, $options);
        }

        $result  = html_writer::tag('div', $question->format_questiontext($qa),
            array('class' => 'qtext'));
        $result .= html_writer::start_tag('div', array('class' => 'ablock'));
        $result .= $responseoutput;
        if ($files !== '') {
            $result .= $files;
        }
        $result .= html_writer::end_tag('div');
        return $result;
    }

    /**
     * Zone de réponse selon le format choisi à l'édition.
     */
    private function response_area(question_attempt $qa, $question, question_display_options $options) {
        $step    = $qa->get_last_step_with_qt_var('answer');
        $current = $step->get_qt_var('answer');
        $format  = $step->get_qt_var('answerformat');
        $name    = $qa->get_qt_field_name('answer');

        if ($options->readonly) {
            // À la review on affiche la réponse en lecture seule. Sans format
            // enregistré, c'est du texte brut : l'afficher comme tel (FORMAT_MOODLE
            // par défaut lirait « a<b » comme une balise), comme le voit la correction IA.
            $class = 'qtype_aiessay_response readonly';
            if ($format === null || $format === '') {
                $format = FORMAT_PLAIN;
                if ($question->responseformat === 'monospaced') {
                    $class .= ' font-monospace';
                }
            }
            $html = $current !== null ? format_text($current, $format, array('context' => $options->context)) : '';
            return html_writer::div($html, $class);
        }

        $responseformat = \qtype_aiessay::text_format((string)$question->responseformat);
        if ($responseformat === 'editor') {
            $editor = editors_get_preferred_editor($format);
            $editor->use_editor($name, array('autosave' => false), array());
            $textarea = html_writer::tag('textarea', s($current), array(
                'id'   => $name,
                'name' => $name,
                'rows' => (int)$question->responsefieldlines,
                'cols' => 80,
                'class' => 'qtype_aiessay_editor form-control',
            ));
            $hidden = html_writer::empty_tag('input', array(
                'type' => 'hidden', 'name' => $name . 'format', 'value' => FORMAT_HTML,
            ));
            return $textarea . $hidden;
        }

        $class = 'qtype_aiessay_plain form-control';
        if ($responseformat === 'monospaced') {
            $class .= ' monospaced';
        }
        return html_writer::tag('textarea', s($current), array(
            'id'   => $name,
            'name' => $name,
            'rows' => (int)$question->responsefieldlines,
            'cols' => 80,
            'class' => $class,
        ));
    }

    /** Fichiers joints à une réponse d'avant leur retrait. */
    private function files_read_only(question_attempt $qa, question_display_options $options) {
        $files = $qa->get_last_qt_files('attachments', $options->context->id);
        $output = '';
        foreach ($files as $file) {
            $output .= html_writer::tag('p', html_writer::link(
                $qa->get_response_file_url($file),
                $this->output->pix_icon(file_file_icon($file), get_mimetype_description($file),
                    'moodle', array('class' => 'icon')) . ' ' . s($file->get_filename())
            ));
        }
        return $output;
    }

    /** État de la correction IA, puis le feedback habituel. */
    public function feedback(question_attempt $qa, question_display_options $options) {
        return \local_aifeedback\feedback_card::status($qa, $options) . parent::feedback($qa, $options);
    }
}

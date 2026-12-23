<?php
namespace local_aifeedback;

defined('MOODLE_INTERNAL') || die();

/**
 * Rendu HTML partagé de la "carte" de feedback IA pour les types de question.
 *
 * La carte masque automatiquement les sections vides : un schéma allégé
 * (réponse courte, sans points_forts / competences_evaluees) produit donc
 * naturellement une carte réduite, sans code spécifique.
 */
class feedback_card {

    /**
     * État de la correction IA, au-dessus du feedback de la question : en
     * attente, niveau et score, échec. Le commentaire de notation, lui, est
     * enregistré une fois pour toutes et ne contient que le texte.
     *
     * Chacun ne voit que son dû : le score suit l'option « Notes » de la
     * relecture ; l'erreur, la relance et la proposition écartée sont réservées
     * à qui peut noter.
     */
    public static function status(\question_attempt $qa, \question_display_options $options): string {
        global $DB;
        $row = $DB->get_record('local_aifeedback_qgrading', array('questionattemptid' => (int)$qa->get_database_id()));
        if (!$row) {
            return '';
        }
        $grader = $options->context && has_capability('mod/quiz:grade', $options->context);
        // Sur une question notée à la main, Moodle masque « feedback » et ne garde que « manualcomment ».
        $shown = $options->feedback || $options->manualcomment;
        if ($row->status === 'pending') {
            return $shown ? \html_writer::div(get_string('feedback_pending', 'local_aifeedback'), 'alert alert-info') : '';
        }
        if ($row->status === 'failed') {
            if (!$grader) {
                return '';
            }
            $url = new \moodle_url('/local/aifeedback/retry.php', array('id' => (int)$row->id));
            return \html_writer::div(\html_writer::div(s((string)$row->error_message), 'small mb-2')
                . \html_writer::link($url, get_string('retry_button', 'local_aifeedback'), array('class' => 'btn btn-secondary btn-sm')),
                'alert alert-warning');
        }
        $result = json_decode((string)$row->aifeedback, true);
        if (!is_array($result) || !isset($result['score'])) {
            return '';
        }
        $level = self::level($result);
        if (quiz_grader::teacher_step($row, $qa) !== null) {
            return $grader ? \html_writer::div(get_string('feedback_kept', 'local_aifeedback') . ' ' . $level, 'small text-muted mb-2') : '';
        }
        return ($shown && $options->marks >= \question_display_options::MARK_AND_MAX)
            ? \html_writer::div($level, 'mb-2') : '';
    }

    /** Niveau et score proposés par l'IA. */
    private static function level(array $result): string {
        $niveau = isset($result['niveau']) ? (string)$result['niveau'] : '—';
        return \html_writer::span(s($niveau), 'badge badge-' . self::niveau_to_badge($niveau)) . ' '
            . (int)$result['score'] . '/100';
    }

    /**
     * Commentaire de notation : titre du type de question et texte pour
     * l'élève. Ni score ni niveau ici : ce commentaire s'affiche même quand
     * l'enseignant masque les notes à la relecture.
     *
     * @param array  $result    payload JSON du LLM
     * @param string $component pour l'en-tête (pluginname du qtype)
     */
    public static function render(array $result, string $component): string {
        $feedback = isset($result['feedback']) ? (string)$result['feedback'] : '';
        return \html_writer::div(
            \html_writer::div(\html_writer::tag('strong', get_string('pluginname', $component)), 'card-header py-2')
            . \html_writer::div(($feedback === '') ? get_string('feedback_empty', 'local_aifeedback') : nl2br(s($feedback)), 'card-body'),
            'card mb-3 local-aifeedback-card');
    }

    private static function niveau_to_badge($niveau) {
        $map = array(
            'tres bonne maitrise'    => 'success',
            'maitrise satisfaisante' => 'info',
            'maitrise fragile'       => 'warning',
            'maitrise insuffisante'  => 'danger',
        );
        $key = strtolower(self::strip_accents($niveau));
        return isset($map[$key]) ? $map[$key] : 'secondary';
    }

    private static function strip_accents($s) {
        $from = array('é','è','ê','ë','à','â','ä','î','ï','ô','ö','ù','û','ü','ç',
                      'É','È','Ê','Ë','À','Â','Ä','Î','Ï','Ô','Ö','Ù','Û','Ü','Ç');
        $to   = array('e','e','e','e','a','a','a','i','i','o','o','u','u','u','c',
                      'E','E','E','E','A','A','A','I','I','O','O','U','U','U','C');
        return str_replace($from, $to, $s);
    }
}

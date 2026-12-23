<?php
namespace assignfeedback_ai;

defined('MOODLE_INTERNAL') || die();

/**
 * Rappels de hooks de assignfeedback_ai (voir db/hooks.php).
 *
 * Compatibilité PHP : 7.2+ (le hook n'existe qu'à partir de Moodle 4.4).
 *
 * @package assignfeedback_ai
 */
class hook_callbacks {

    /**
     * Page d'un devoir avec vérification VM, vue par un élève : l'avertir que
     * ses commandes sur la VM de cours sont enregistrées et que l'état de la
     * VM est vérifié à la correction. Pas d'avertissement quand l'agent corrige :
     * la VM n'est alors pas inspectée.
     *
     * Affiché comme notification de page (rendue avec l'en-tête du contenu,
     * qui suit le haut du corps de page).
     *
     * @param \core\hook\output\before_standard_top_of_body_html_generation $hook
     */
    public static function before_standard_top_of_body_html_generation($hook) {
        global $PAGE, $DB;
        try {
            if (during_initial_install() || !isloggedin() || isguestuser()
                    || $PAGE->pagetype !== 'mod-assign-view') {
                return;
            }
            $cm = $PAGE->cm;
            if (!$cm || $cm->modname !== 'assign') {
                return;
            }
            $context = \context_module::instance($cm->id);
            if (has_capability('mod/assign:grade', $context) || !has_capability('mod/assign:submit', $context)) {
                return;
            }
            $cfg = $DB->get_record('assignfeedback_ai', array('assignment' => $cm->instance), 'id, vmcheck, agentmode');
            if (!$cfg || empty($cfg->vmcheck)
                    || (!empty($cfg->agentmode) && class_exists('\\local_projectreview\\review'))) {
                return;
            }
            $enabled = $DB->get_field('assign_plugin_config', 'value', array('assignment' => $cm->instance,
                'plugin' => 'ai', 'subtype' => 'assignfeedback', 'name' => 'enabled'));
            if (empty($enabled) || !vm_bridge::enabled_for_course((int)$cm->course)) {
                return;
            }
            \core\notification::add(get_string('vmstudentnotice', 'assignfeedback_ai'), \core\notification::INFO);
        } catch (\Throwable $e) {
            debugging('assignfeedback_ai hook: ' . $e->getMessage(), DEBUG_DEVELOPER);
        }
    }
}

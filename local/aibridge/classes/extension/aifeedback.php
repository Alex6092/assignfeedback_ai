<?php
namespace local_aibridge\extension;

use local_aibridge\util;

defined('MOODLE_INTERNAL') || die();

/**
 * Correction IA d'un devoir (assignfeedback_ai) : activation dans
 * assign_plugin_config, réglages dans la table assignfeedback_ai. La clé
 * d'API est masquée par le pont.
 */
class aifeedback implements extension {

    public function key(): string {
        return 'aifeedback';
    }

    public function component(): string {
        return 'assignfeedback_ai';
    }

    public function is_available(): bool {
        return util::table_exists('assignfeedback_ai');
    }

    public function read(\cm_info $cm): ?array {
        global $DB;
        if ($cm->modname !== 'assign') {
            return null;
        }
        $enabled = $DB->get_field('assign_plugin_config', 'value', array(
            'assignment' => $cm->instance, 'subtype' => 'assignfeedback', 'plugin' => 'ai', 'name' => 'enabled'));
        $row = $DB->get_record('assignfeedback_ai', array('assignment' => $cm->instance));
        if ($enabled === false && !$row) {
            return null;
        }
        $config = util::row($row, array('id', 'assignment'));
        $data = array(
            'enabled' => (int)$enabled,
            // Devoir activé sans ligne de réglages : cas d'un devoir créé hors formulaire.
            'config'  => $config,
        );
        // Vérification VM (assignfeedback_ai 2.3.0 et plus) : colonnes vmcheck, vmwindow,
        // vmchecks, vmexpected, vmscript, déjà dans « config » ; leur lecture est résumée ici.
        if ($row && property_exists($row, 'vmcheck')) {
            $data['vm'] = self::vm_status((int)$cm->course, $row);
        }
        // Agent de correction (assignfeedback_ai 2.6.0) : agentmode, agentharmony et agentnotes sont dans « config ».
        if ($row && property_exists($row, 'agentmode')) {
            $available = class_exists('\local_projectreview\review');
            $data['agent'] = array('active' => !empty($row->agentmode) && $available, 'available' => $available);
        }
        // Avec une grille active, l'IA la remplit et Moodle calcule la note.
        $data['rubric'] = $DB->record_exists('grading_areas', array('contextid' => $cm->context->id,
            'component' => 'mod_assign', 'areaname' => 'submissions', 'activemethod' => 'rubric'));
        return $data;
    }

    public function summary(array $data): ?string {
        if (empty($data['enabled'])) {
            return null;
        }
        if (empty($data['config'])) {
            return 'Correction IA (sans réglages !)';
        }
        $label = 'Correction IA';
        if (!empty($data['config']['agentmode'])) {
            $label .= ' par l\'agent' . (empty($data['agent']['available']) ? ' (absent du site !)' : '');
        }
        if (!empty($data['rubric'])) {
            $label .= ' + grille';
        }
        if (!empty($data['config']['vmcheck'])) {
            $vm = $data['vm'] ?? array();
            $label .= ' + vérification VM';
            $notes = array();
            if (!empty($vm['errors'])) {
                $notes[] = count($vm['errors']) . ' erreur(s) de réglage';
            }
            if (isset($vm['available']) && !$vm['available']) {
                $notes[] = 'local_proxmoxvm absent';
            } else if (isset($vm['course_enabled']) && !$vm['course_enabled']) {
                $notes[] = 'non activée dans le cours';
            }
            if ($notes) {
                $label .= ' (' . implode(', ', $notes) . ' !)';
            }
        }
        return $label;
    }

    /**
     * Lecture des réglages de vérification VM par le plugin lui-même : nombre de
     * vérifications, de traces attendues, taille du script, erreurs de lecture
     * (blocs ignorés à la correction), et disponibilité côté Proxmox. Rien n'est
     * exécuté. Sans les classes du plugin (version plus ancienne), seuls les
     * comptes bruts sont renvoyés.
     *
     * @param int       $courseid
     * @param \stdClass $row ligne de assignfeedback_ai
     * @return array {active, available, course_enabled, checks, expected, script_bytes, errors[]}
     */
    public static function vm_status(int $courseid, \stdClass $row): array {
        $script = str_replace(array("\r\n", "\r"), "\n", (string)($row->vmscript ?? ''));
        $status = array(
            'active'         => false,
            'available'      => null,
            'course_enabled' => null,
            'checks'         => null,
            'expected'       => null,
            'script_bytes'   => trim($script) === '' ? 0 : strlen($script),
            'errors'         => array(),
        );
        try {
            if (class_exists('\assignfeedback_ai\vm_bridge')) {
                $status['available'] = (bool)\assignfeedback_ai\vm_bridge::available();
                $status['course_enabled'] = $status['available']
                    ? (bool)\assignfeedback_ai\vm_bridge::enabled_for_course($courseid) : false;
            }
            if (class_exists('\assignfeedback_ai\vm_checks')) {
                $checks = \assignfeedback_ai\vm_checks::parse($row->vmchecks ?? '');
                $expected = \assignfeedback_ai\vm_checks::parse_expected($row->vmexpected ?? '');
                $status['checks'] = count($checks['checks']);
                $status['expected'] = count($expected['items']);
                $status['errors'] = array_merge($checks['errors'], $expected['errors'],
                    method_exists('\assignfeedback_ai\vm_checks', 'script_errors')
                        ? \assignfeedback_ai\vm_checks::script_errors($script) : array());
            }
        } catch (\Throwable $e) {
            $status['errors'][] = 'Lecture impossible : ' . $e->getMessage();
        }
        $status['active'] = !empty($row->vmcheck) && $status['available'] && $status['course_enabled'];
        return $status;
    }
}

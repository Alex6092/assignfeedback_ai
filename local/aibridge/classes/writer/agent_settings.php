<?php
namespace local_aibridge\writer;

defined('MOODLE_INTERNAL') || die();

/**
 * Correction approfondie par l'agent (local_projectreview, assignfeedback_ai
 * 2.6.0 et plus) : projets GitHub, archives et gros rendus. Champs agentmode,
 * agentharmony (attendre toute la classe et comparer les copies) et agentnotes
 * (conseils : où chercher).
 *
 * Le pont reste utilisable sans l'agent : les réglages sont alors enregistrés,
 * avec un avertissement.
 */
class agent_settings {

    /** Champs, sans le préfixe du formulaire. */
    const FIELDS = array('agentmode', 'agentharmony', 'agentnotes');

    /** Préfixe des champs dans le formulaire du devoir. */
    const PREFIX = 'assignfeedback_ai_';

    /** Des champs de l'agent figurent-ils dans des réglages de formulaire (préfixés) ? */
    public static function present(array $settings): bool {
        foreach (self::FIELDS as $field) {
            if (array_key_exists(self::PREFIX . $field, $settings)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Création d'un devoir : contrôle les champs préfixés de $settings (modifiés sur place).
     *
     * @param array    $settings  réglages du formulaire
     * @param bool     $hasrubric une grille est créée avec le devoir
     * @param string[] $warnings
     * @return array|null résumé, null sans champ de l'agent
     */
    public static function prepare_settings(array &$settings, bool $hasrubric, array &$warnings): ?array {
        global $DB;
        if (!self::present($settings)) {
            return null;
        }
        $values = array('agentmode' => 0, 'agentharmony' => 1, 'agentnotes' => '');
        foreach (self::FIELDS as $field) {
            if (array_key_exists(self::PREFIX . $field, $settings)) {
                $values[$field] = $settings[self::PREFIX . $field];
            }
        }
        $values = self::normalize($values);
        if ($values['agentmode']) {
            if (empty($settings[self::PREFIX . 'enabled'])) {
                self::refuse('l\'agent demande la Correction IA (assignfeedback_ai_enabled).');
            }
            if (!array_key_exists('agentmode', $DB->get_columns('assignfeedback_ai'))) {
                throw new \moodle_exception('error_agentplugin', 'local_aibridge');
            }
        }
        foreach ($values as $field => $value) {
            $settings[self::PREFIX . $field] = $value;
        }
        return self::summary($values, $hasrubric, !empty($settings[self::PREFIX . 'vmcheck']), $warnings);
    }

    /**
     * Brouillon existant : champs sans préfixe, ceux qui manquent gardent leur valeur.
     *
     * @param \stdClass|\cm_info $cm devoir brouillon du pont
     * @param mixed    $agent     {agentmode?, agentharmony?, agentnotes?}
     * @param bool     $hasrubric une grille est posée par le même appel
     * @param bool     $dryrun
     * @param string[] $warnings
     * @return array résumé
     */
    public static function apply_to_draft($cm, $agent, bool $hasrubric, bool $dryrun, array &$warnings): array {
        global $DB;
        if (!is_array($agent)) {
            self::refuse('« agent » doit être un objet {agentmode, agentharmony, agentnotes}.');
        }
        if ($cm->modname !== 'assign') {
            self::refuse('l\'activité ' . $cm->id . ' n\'est pas un devoir.');
        }
        $unknown = array_diff(array_keys($agent), self::FIELDS);
        if ($unknown) {
            self::refuse('champ(s) inconnu(s) : ' . implode(', ', $unknown) . ' (attendus : '
                . implode(', ', self::FIELDS) . ').');
        }
        $row = \local_aibridge\util::table_exists('assignfeedback_ai')
            ? $DB->get_record('assignfeedback_ai', array('assignment' => $cm->instance)) : false;
        if (!$row) {
            self::refuse('pas de Correction IA configurée pour ce devoir.');
        }
        if (!property_exists($row, 'agentmode')) {
            throw new \moodle_exception('error_agentplugin', 'local_aibridge');
        }
        $values = array();
        foreach (self::FIELDS as $field) {
            $values[$field] = array_key_exists($field, $agent) ? $agent[$field] : $row->$field;
        }
        $values = self::normalize($values);
        if ($values['agentmode'] && empty($DB->get_field('assign_plugin_config', 'value', array(
                'assignment' => $cm->instance, 'subtype' => 'assignfeedback', 'plugin' => 'ai', 'name' => 'enabled')))) {
            $warnings[] = 'Agent : la Correction IA n\'est pas activée sur ce devoir.';
        }
        $hasrubric = $hasrubric || $DB->record_exists('grading_areas', array(
            'contextid' => \context_module::instance($cm->id)->id, 'component' => 'mod_assign', 'activemethod' => 'rubric'));
        $summary = self::summary($values, $hasrubric, !empty($row->vmcheck), $warnings);
        if (!$dryrun) {
            $DB->update_record('assignfeedback_ai', (object)($values + array('id' => $row->id, 'timemodified' => time())));
        }
        return $summary;
    }

    /** Cases ramenées à 0 ou 1, conseils en texte. */
    private static function normalize(array $values): array {
        $notes = $values['agentnotes'];
        if ($notes !== null && !is_string($notes)) {
            self::refuse('agentnotes : texte attendu.');
        }
        return array(
            'agentmode'    => empty($values['agentmode']) ? 0 : 1,
            'agentharmony' => empty($values['agentharmony']) ? 0 : 1,
            'agentnotes'   => trim(str_replace(array("\r\n", "\r"), "\n", (string)$notes)),
        );
    }

    /**
     * Résumé et avertissements.
     *
     * @return array {agentmode, agentharmony, notes_bytes, available, rubric}
     */
    private static function summary(array $values, bool $hasrubric, bool $vmcheck, array &$warnings): array {
        $available = class_exists('\local_projectreview\review');
        if ($values['agentmode']) {
            if (!$available) {
                $warnings[] = 'Agent : local_projectreview absent du site ; réglages enregistrés, mais le devoir garde la '
                    . 'Correction IA ordinaire.';
            } else if ((string)get_config('local_projectreview', 'githubtoken') === '') {
                $warnings[] = 'Agent : aucun jeton GitHub sur le site ; GitHub limite alors le serveur à deux ou trois '
                    . 'projets par heure.';
            }
            if (!$hasrubric) {
                $warnings[] = 'Agent sans grille d\'évaluation : il jugera chaque ligne de « Compétences évaluées », sans '
                    . 'niveaux décrits. Une grille est conseillée.';
            }
            if ($vmcheck) {
                $warnings[] = 'Agent et vérification VM sur le même devoir : la vérification VM sera inactive.';
            }
        }
        return array('agentmode' => $values['agentmode'], 'agentharmony' => $values['agentharmony'],
            'notes_bytes' => strlen($values['agentnotes']), 'available' => $available, 'rubric' => $hasrubric);
    }

    private static function refuse(string $why): void {
        throw new \moodle_exception('error_agent', 'local_aibridge', '', $why);
    }
}

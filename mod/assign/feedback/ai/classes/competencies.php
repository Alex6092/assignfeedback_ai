<?php
namespace assignfeedback_ai;

defined('MOODLE_INTERNAL') || die();

/**
 * Compétences d'un devoir, telles que l'IA les reçoit : celles choisies dans sa
 * section « Compétences EFE » (local_efenotes), reportées ou non.
 *
 * L'ancien champ libre de la Correction IA n'est plus proposé (2.7.0). Sa
 * colonne ne sert plus que si le devoir n'a aucune compétence EFE : missions
 * générées par local_aimissions sans EFE, devoirs pas encore classés.
 */
class competencies {

    const EFE = '\\local_efenotes\\activity_config';

    /**
     * Codes EFE du devoir (vide : aucun choix, ou local_efenotes absent).
     *
     * @param \stdClass $cfg ligne de réglages assignfeedback_ai
     * @return string[]
     */
    public static function codes($cfg): array {
        if (empty($cfg->assignment) || !class_exists(self::EFE) || !method_exists(self::EFE, 'get_evaluated_codes')) {
            return array();
        }
        $cm  = get_coursemodule_from_instance('assign', (int)$cfg->assignment);
        $efe = $cm ? call_user_func(array(self::EFE, 'get_for_cmid'), (int)$cm->id) : null;
        return $efe ? array_values(call_user_func(array(self::EFE, 'get_evaluated_codes'), $efe)) : array();
    }

    /**
     * Texte donné à l'IA, une compétence par ligne.
     *
     * @param \stdClass $cfg ligne de réglages assignfeedback_ai
     */
    public static function text($cfg): string {
        $lines = array_map(array(self::class, 'line'), self::codes($cfg));
        return $lines ? implode("\n", $lines) : trim((string)($cfg->competencies ?? ''));
    }

    /**
     * « C08.3.D4.T5 — compétence > critère > tâche » : l'intitulé d'une tâche ne
     * dit pas à lui seul ce qui est jugé.
     */
    private static function line(string $code): string {
        $parts  = explode('.', $code);
        $labels = array();
        foreach (array_unique(array($parts[0], implode('.', array_slice($parts, 0, 2)), $code)) as $level) {
            $labels[] = (string)\local_efenotes\referentiel::label($level);
        }
        $labels = array_filter($labels, 'strlen');
        return $code . ($labels ? ' — ' . implode(' > ', $labels) : '');
    }
}

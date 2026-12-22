<?php
namespace local_aibridge\writer;

defined('MOODLE_INTERNAL') || die();

/**
 * Grille d'évaluation (« rubric » du cœur) d'un devoir créé par le pont :
 * critères, niveaux et points, écrits par le contrôleur de Moodle, comme
 * l'éditeur de grille. Chaque critère peut porter un code EFE : le report se
 * fait alors critère par critère (local_efenotes 1.9.0).
 *
 * Format reçu, identique à celui que renvoie module_reader :
 *   {"name": "…", "description": "…", "criteria": [
 *     {"description": "…", "efe": "C08.3", "levels": [{"score": 0, "definition": "…"}, …]}, …]}
 *
 * Une grille mal formée REFUSE l'écriture : elle fait la note. Une grille déjà
 * utilisée pour noter n'est jamais remplacée ; une grille retouchée par un
 * enseignant ne l'est que sur demande (« replace »).
 */
class rubric_writer {

    const MAX_CRITERIA = 20;
    const MAX_LEVELS = 10;
    const MAX_SCORE = 1000;

    /** Clés acceptées : une faute de frappe doit se voir, pas être ignorée. */
    const KEYS = array('format', 'name', 'description', 'options', 'criteria', 'replace');
    const CRITERION_KEYS = array('id', 'description', 'efe', 'levels');
    const LEVEL_KEYS = array('id', 'score', 'definition');

    /**
     * Contrôle une grille reçue, sans rien écrire.
     *
     * @param mixed    $rubric
     * @param string[] $warnings
     * @return array {name, description, options, replace, criteria: [{description, efe, levels: [{score, definition}]}]}
     */
    public static function normalize($rubric, array &$warnings): array {
        if (!is_array($rubric)) {
            self::refuse('un objet {name, criteria} est attendu.');
        }
        self::check_keys($rubric, self::KEYS, 'grille');
        $criteria = $rubric['criteria'] ?? null;
        if (!is_array($criteria) || !$criteria) {
            self::refuse('« criteria » doit être une liste non vide.');
        }
        if (count($criteria) > self::MAX_CRITERIA) {
            self::refuse(count($criteria) . ' critères, ' . self::MAX_CRITERIA . ' au plus.');
        }
        $out = array(
            'name'        => self::text($rubric['name'] ?? '', 'name') ?: 'Grille d\'évaluation',
            'description' => self::text($rubric['description'] ?? '', 'description'),
            'options'     => self::options($rubric['options'] ?? array()),
            'replace'     => !empty($rubric['replace']),
            'criteria'    => array(),
        );
        $seen = array();
        foreach (array_values($criteria) as $i => $criterion) {
            $where = 'critère ' . ($i + 1);
            if (!is_array($criterion)) {
                self::refuse($where . ' : un objet {description, levels} est attendu.');
            }
            self::check_keys($criterion, self::CRITERION_KEYS, $where);
            $description = self::text($criterion['description'] ?? '', $where . ', description');
            if ($description === '') {
                self::refuse($where . ' : description vide.');
            }
            if (isset($seen[$description])) {
                self::refuse($where . ' : même description que le critère ' . $seen[$description] . '.');
            }
            $seen[$description] = $i + 1;
            $efe = trim(self::text($criterion['efe'] ?? '', $where . ', efe'));
            if ($efe !== '' && !module_writer::valid_efe_code($efe)) {
                throw new \moodle_exception('error_efecode', 'local_aibridge', '', $efe);
            }
            $out['criteria'][] = array('description' => $description, 'efe' => $efe,
                'levels' => self::levels($criterion['levels'] ?? null, $where, $warnings));
            if (self::has_markup($description)) {
                $warnings[] = 'Grille, ' . $where . ' : balises HTML dans la description ; Moodle les affiche telles quelles.';
            }
        }
        return $out;
    }

    /** Niveaux d'un critère, du plus bas au plus haut. */
    private static function levels($levels, string $where, array &$warnings): array {
        if (!is_array($levels) || count($levels) < 2) {
            self::refuse($where . ' : deux niveaux au moins.');
        }
        if (count($levels) > self::MAX_LEVELS) {
            self::refuse($where . ' : ' . self::MAX_LEVELS . ' niveaux au plus.');
        }
        $out = array();
        foreach (array_values($levels) as $j => $level) {
            $here = $where . ', niveau ' . ($j + 1);
            if (!is_array($level)) {
                self::refuse($here . ' : un objet {score, definition} est attendu.');
            }
            self::check_keys($level, self::LEVEL_KEYS, $here);
            $score = $level['score'] ?? null;
            if (!is_numeric($score) || $score < 0 || $score > self::MAX_SCORE) {
                self::refuse($here . ' : « score » doit être un nombre entre 0 et ' . self::MAX_SCORE . '.');
            }
            $definition = self::text($level['definition'] ?? '', $here . ', definition');
            if ($definition === '') {
                self::refuse($here . ' : définition vide.');
            }
            foreach ($out as $other) {
                if (abs($other['score'] - (float)$score) < 0.00001) {
                    self::refuse($here . ' : deux niveaux à ' . (float)$score . ' point(s).');
                }
                if ($other['definition'] === $definition) {
                    self::refuse($here . ' : même définition qu\'un autre niveau.');
                }
            }
            if (self::has_markup($definition)) {
                $warnings[] = 'Grille, ' . $here . ' : balises HTML dans la définition ; Moodle les affiche telles quelles.';
            }
            $out[] = array('score' => (float)$score, 'definition' => $definition);
        }
        usort($out, function($a, $b) {
            return $a['score'] <=> $b['score'];
        });
        if ($out[0]['score'] > 0) {
            $warnings[] = 'Grille, ' . $where . ' : aucun niveau à 0 point ; un travail absent garderait '
                . $out[0]['score'] . ' point(s).';
        }
        return $out;
    }

    /**
     * Pose la grille sur un devoir. Avec $dryrun, tout est contrôlé et rien n'est écrit.
     *
     * @param \stdClass|\cm_info $cm devoir brouillon du pont (déjà autorisé par guard)
     * @param array    $rubric   voir normalize()
     * @param bool     $dryrun
     * @param string[] $warnings
     * @return array résumé
     */
    public static function apply($cm, array $rubric, bool $dryrun, array &$warnings): array {
        global $CFG, $DB, $USER;
        if ($cm->modname !== 'assign') {
            self::refuse('l\'activité ' . $cm->id . ' n\'est pas un devoir.');
        }
        $context = \context_module::instance($cm->id);
        require_capability('moodle/grade:managegradingforms', $context);
        self::check_grade((int)$DB->get_field('assign', 'grade', array('id' => $cm->instance), MUST_EXIST));

        // Lecture directe : le gestionnaire de Moodle crée la zone de notation dès qu'on l'interroge.
        $area = $DB->get_record('grading_areas',
            array('contextid' => $context->id, 'component' => 'mod_assign', 'areaname' => 'submissions'));
        $old = null;
        if ($area) {
            if (!empty($area->activemethod) && $area->activemethod !== 'rubric'
                    && $DB->record_exists('grading_definitions', array('areaid' => $area->id, 'method' => $area->activemethod))) {
                self::refuse('ce devoir utilise déjà une autre méthode d\'évaluation (' . $area->activemethod . ').');
            }
            $old = $DB->get_record('grading_definitions', array('areaid' => $area->id, 'method' => 'rubric')) ?: null;
        }
        if ($old) {
            // 0 : formulaire de notation ouvert puis abandonné, sans note.
            if ($DB->record_exists_select('grading_instances', 'definitionid = ? AND status <> 0', array($old->id))) {
                self::refuse('la grille actuelle a déjà servi à noter ; à modifier dans Moodle.');
            }
            if ((int)$old->usermodified !== (int)$USER->id && !$rubric['replace']) {
                self::refuse('la grille actuelle a été modifiée par un enseignant ; « replace » la remplace.');
            }
        }

        $summary = self::summary($rubric);
        $summary['replaced'] = (bool)$old;
        if ($dryrun) {
            self::save_efe($cm, $rubric, array(), true, $warnings);
            return $summary;
        }

        require_once($CFG->dirroot . '/grade/grading/lib.php');
        $manager = get_grading_manager($context, 'mod_assign', 'submissions');
        $manager->set_active_method('rubric');
        $controller = $manager->get_controller('rubric');
        $controller->update_definition(self::definition($rubric));

        // Critères relus dans l'ordre : leurs identifiants relient chacun à sa compétence.
        $definitionid = $DB->get_field('grading_definitions', 'id',
            array('areaid' => $DB->get_field('grading_areas', 'id', array('contextid' => $context->id,
                'component' => 'mod_assign', 'areaname' => 'submissions'), MUST_EXIST), 'method' => 'rubric'), MUST_EXIST);
        $ids = array_keys($DB->get_records('gradingform_rubric_criteria', array('definitionid' => $definitionid),
            'sortorder', 'id'));
        if (count($ids) !== count($rubric['criteria'])) {
            throw new \coding_exception('Grille : critères enregistrés différents des critères envoyés.');
        }
        self::save_efe($cm, $rubric, $ids, false, $warnings);
        return $summary;
    }

    /** Résumé d'une grille contrôlée. */
    public static function summary(array $rubric): array {
        $points = 0.0;
        $codes = array();
        foreach ($rubric['criteria'] as $criterion) {
            $points += end($criterion['levels'])['score'];
            $codes[] = $criterion['efe'];
        }
        return array('criteria' => count($rubric['criteria']), 'points' => $points,
            'efe' => array_values(array_unique(array_filter($codes, 'strlen'))));
    }

    /** Une grille ne donne pas de note à un devoir non noté. */
    public static function check_grade(int $grade): void {
        if ($grade === 0) {
            self::refuse('le devoir n\'est pas noté (« grade » vaut 0).');
        }
    }

    /** Définition au format de l'éditeur de grille. */
    private static function definition(array $rubric): \stdClass {
        $criteria = array();
        $levelnum = 0;
        foreach ($rubric['criteria'] as $i => $criterion) {
            $levels = array();
            foreach ($criterion['levels'] as $level) {
                $levels['NEWID' . (++$levelnum)] = array('score' => $level['score'], 'definition' => $level['definition']);
            }
            $criteria['NEWID' . ($i + 1)] = array('sortorder' => $i + 1, 'description' => $criterion['description'],
                'levels' => $levels);
        }
        return (object)array(
            'name'               => $rubric['name'],
            'description_editor' => array('text' => $rubric['description'] === '' ? ''
                : text_to_html($rubric['description'], false), 'format' => FORMAT_HTML, 'itemid' => 0),
            'rubric'             => array('criteria' => $criteria, 'options' => $rubric['options']),
            'status'             => \gradingform_controller::DEFINITION_STATUS_READY,
        );
    }

    /**
     * Compétence de chaque critère, dans la configuration EFE de l'activité. Les
     * codes précédents visent des critères supprimés : ils sont toujours remplacés.
     *
     * @param \stdClass|\cm_info $cm
     * @param array    $rubric
     * @param int[]    $ids      critères enregistrés, dans l'ordre
     * @param bool     $dryrun
     * @param string[] $warnings
     */
    private static function save_efe($cm, array $rubric, array $ids, bool $dryrun, array &$warnings): void {
        global $CFG;
        $codes = array_filter(array_column($rubric['criteria'], 'efe'), 'strlen');
        $config = '\local_efenotes\activity_config';
        if (!class_exists($config) || !method_exists($config, 'get_criterion_competences')) {
            if ($codes) {
                $warnings[] = 'Grille : compétences par critère ignorées, local_efenotes n\'est pas installé (ou trop ancien).';
            }
            return;
        }
        $cfg = $config::get_for_cmid((int)$cm->id);
        if (!$cfg) {
            if ($codes) {
                $warnings[] = 'Grille : compétences par critère ignorées, le report EFE n\'est pas réglé sur ce devoir.';
            }
            return;
        }
        self::efe_warnings($rubric, !empty($cfg->enabled), $warnings);
        if ($dryrun || (!$codes && !$config::get_criterion_competences($cfg))) {
            return;
        }
        $extra = $config::get_extra($cfg);
        $extra['criteria'] = array();
        foreach ($rubric['criteria'] as $i => $criterion) {
            if ($criterion['efe'] !== '') {
                $extra['criteria'][(string)$ids[$i]] = $criterion['efe'];
            }
        }
        $config::upsert((int)$cm->id, (int)$cm->course, array('competences_json' => json_encode($extra)));
        // Bloc « Compétence évaluée » de la description, comme à l'enregistrement du formulaire.
        if (file_exists($CFG->dirroot . '/local/efenotes/lib.php')) {
            require_once($CFG->dirroot . '/local/efenotes/lib.php');
            if (function_exists('local_efenotes_update_activity_intro')) {
                local_efenotes_update_activity_intro((int)$cm->id, (int)$cm->course, $config::get_for_cmid((int)$cm->id));
            }
        }
    }

    /**
     * Ce qui ne remontera pas à EFE.
     *
     * @param array    $rubric
     * @param bool     $enabled report EFE actif sur le devoir
     * @param string[] $warnings
     */
    public static function efe_warnings(array $rubric, bool $enabled, array &$warnings): void {
        $without = array();
        foreach ($rubric['criteria'] as $i => $criterion) {
            if ($criterion['efe'] === '') {
                $without[] = $i + 1;
            }
        }
        if (count($without) === count($rubric['criteria'])) {
            return; // Report de la note globale : rien d'inhabituel.
        }
        if (!$enabled) {
            $warnings[] = 'Grille : compétences par critère travaillées seulement, le report EFE n\'est pas activé.';
        }
        if ($without) {
            $warnings[] = 'Grille : critère(s) ' . implode(', ', $without) . ' sans compétence ; leurs points comptent '
                . 'dans la note, mais ne remontent pas à EFE.';
        }
    }

    /** Options d'affichage de la grille : celles de Moodle, avec les écarts demandés. */
    private static function options($options): array {
        global $CFG;
        require_once($CFG->dirroot . '/grade/grading/form/rubric/lib.php');
        $defaults = \gradingform_rubric_controller::get_default_options();
        if (!is_array($options)) {
            self::refuse('« options » doit être un objet.');
        }
        self::check_keys($options, array_keys($defaults), 'options');
        foreach ($options as $name => $value) {
            $defaults[$name] = empty($value) ? 0 : 1;
        }
        return $defaults;
    }

    /** Texte simple, fins de ligne Unix. */
    private static function text($value, string $where): string {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            self::refuse($where . ' : texte attendu.');
        }
        return trim(str_replace(array("\r\n", "\r"), "\n", $value));
    }

    /** Moodle affiche une grille en texte brut : « <iostream> » est légitime, « <strong> » est une erreur. */
    private static function has_markup(string $text): bool {
        return (bool)preg_match('~</?(p|br|strong|em|b|i|ul|ol|li|div|span|code|pre|table|h[1-6])\b[^>]*>~i', $text);
    }

    private static function check_keys(array $values, array $known, string $where): void {
        $unknown = array_diff(array_map('strval', array_keys($values)), $known);
        if ($unknown) {
            self::refuse($where . ' : champ(s) inconnu(s) ' . implode(', ', $unknown) . ' (attendus : '
                . implode(', ', $known) . ').');
        }
    }

    private static function refuse(string $why): void {
        throw new \moodle_exception('error_rubric', 'local_aibridge', '', $why);
    }
}

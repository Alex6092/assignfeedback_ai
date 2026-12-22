<?php
namespace assignfeedback_ai;

defined('MOODLE_INTERNAL') || die();

/**
 * Grille d'évaluation native de Moodle (« rubric ») remplie par l'IA.
 *
 * Quand le devoir a une grille active, l'IA ne donne plus de note globale :
 * elle choisit un niveau et rédige une remarque pour chaque critère. Moodle
 * calcule ensuite le total, comme pour un enseignant. Tout ce qui lit la grille
 * (affichage à l'élève, report EFE par critère) fonctionne donc sans
 * distinguer les deux.
 *
 * Une grille remplie par l'IA est enregistrée sans évaluateur (AI_RATER). C'est
 * ce qui permet de ne jamais remplacer celle d'un enseignant.
 *
 * Le guide d'évaluation (« marking guide ») n'est pas pris en charge : ces
 * devoirs gardent la note globale.
 */
class rubric {

    /** Évaluateur enregistré pour une grille remplie par l'IA : aucun utilisateur. */
    const AI_RATER = 0;

    /** Grille appliquée : elle fait la note. */
    const APPLIED = 'applied';
    /** Grille pré-remplie, à valider : le devoir est en notation manuelle. */
    const PREFILLED = 'prefilled';
    /** Grille pré-remplie, à valider : PDF issu d'un générateur reconnu. */
    const HELD = 'held';
    /** Grille pré-remplie, à compléter : l'agent n'a pas pu juger tous les critères. */
    const INCOMPLETE = 'incomplete';
    /** Grille d'un enseignant conservée : la proposition de l'IA est seulement affichée. */
    const KEPT = 'kept';

    /**
     * Contrôleur de la grille active du devoir, prêt à calculer une note.
     *
     * @param \assign $assign
     * @return \gradingform_rubric_controller|null null sans grille utilisable
     */
    public static function controller(\assign $assign) {
        global $CFG;

        $instance = $assign->get_instance();
        if (!$instance || (int)$instance->grade === 0) {
            return null; // Devoir non noté.
        }
        require_once($CFG->dirroot . '/grade/grading/lib.php');
        $manager = get_grading_manager($assign->get_context(), 'mod_assign', 'submissions');
        if ($manager->get_active_method() !== 'rubric') {
            return null;
        }
        $controller = $manager->get_controller('rubric');
        if (!$controller->is_form_available()) {
            return null; // Grille absente, ou encore à l'état de brouillon.
        }
        $scores = $controller->get_min_max_score();
        if (!$scores || $scores['maxscore'] <= $scores['minscore']) {
            return null; // Moodle ne saurait pas en tirer une note.
        }
        $controller->set_grade_range(make_grades_menu($instance->grade), $instance->grade > 0);
        return $controller;
    }

    /**
     * Critères de la grille, avec leurs niveaux du plus bas au plus haut.
     *
     * Le libellé d'un niveau porte son rang et ses points : si l'enseignant
     * change la grille pendant une correction, la réponse de l'IA ne correspond
     * plus et n'est pas appliquée de travers.
     *
     * @param \gradingform_rubric_controller $controller
     * @return array id du critère => ['description' => string, 'max' => float,
     *               'levels' => [libellé => ['id' => int, 'score' => float, 'definition' => string]]]
     */
    public static function criteria($controller) {
        $criteria = array();
        foreach ($controller->get_definition()->rubric_criteria as $id => $criterion) {
            $levels = array();
            foreach ($criterion['levels'] as $levelid => $level) {
                $levels[] = array('id' => (int)$levelid, 'score' => (float)$level['score'],
                    'definition' => trim((string)$level['definition']));
            }
            usort($levels, function($a, $b) {
                return ($a['score'] <=> $b['score']) ?: ($a['id'] <=> $b['id']);
            });
            $named = array();
            foreach ($levels as $i => $level) {
                $named['niveau ' . ($i + 1) . ' (' . self::points($level['score']) . ' pt)'] = $level;
            }
            $criteria[(int)$id] = array(
                'description' => trim((string)$criterion['description']),
                'max'         => $levels ? end($levels)['score'] : 0.0,
                'levels'      => $named,
            );
        }
        return $criteria;
    }

    /** Nombre de points sans zéros inutiles, toujours avec un point décimal. */
    public static function points($score) {
        $text = sprintf('%.5F', (float)$score);
        return rtrim(rtrim($text, '0'), '.');
    }

    /**
     * Champ « grille » du schéma de réponse : une entrée par critère, toutes
     * obligatoires, chacune limitée à ses propres niveaux. La remarque vient
     * avant le niveau : le modèle justifie, puis il conclut.
     *
     * @param array $criteria voir criteria()
     * @return array
     */
    public static function schema_property(array $criteria) {
        $properties = array();
        foreach ($criteria as $id => $criterion) {
            $properties['critere_' . $id] = array(
                'type'                 => 'object',
                'additionalProperties' => false,
                'properties'           => array(
                    'remarque' => array('type' => 'string'),
                    'niveau'   => array('type' => 'string', 'enum' => array_keys($criterion['levels'])),
                ),
                'required' => array('remarque', 'niveau'),
            );
        }
        return array(
            'type'                 => 'object',
            'additionalProperties' => false,
            'properties'           => $properties,
            'required'             => array_keys($properties),
        );
    }

    /**
     * Grille décrite dans le message utilisateur.
     *
     * @param array $criteria
     * @return string
     */
    public static function prompt_block(array $criteria) {
        $lines = array("GRILLE D'EVALUATION :");
        foreach ($criteria as $id => $criterion) {
            $lines[] = "\ncritere_" . $id . ' : ' . $criterion['description'];
            foreach ($criterion['levels'] as $label => $level) {
                $lines[] = '- ' . $label . ' : ' . $level['definition'];
            }
        }
        return implode("\n", $lines);
    }

    /** Consigne non modifiable, à la place de celle sur le score global. */
    public static function suffix() {
        $c  = "\n\nIMPORTANT — Grille d'évaluation : ce devoir est noté avec la grille fournie. Remplis le ";
        $c .= "champ \"grille\" : pour chaque critère, écris d'abord \"remarque\" (une à trois phrases ";
        $c .= "adressées à l'étudiant, appuyées sur ce qui se trouve réellement dans sa copie), puis ";
        $c .= "\"niveau\", recopié exactement parmi les niveaux de CE critère. Juge chaque critère ";
        $c .= "séparément : une réussite ou un échec ailleurs ne doit pas l'influencer. Choisis le niveau ";
        $c .= "dont la description correspond le mieux à la copie ; si rien ne permet de juger le critère, ";
        $c .= "choisis le niveau le plus bas et dis dans la remarque ce qui manque. Ne donne ni score ni ";
        $c .= "niveau global : ils sont calculés à partir de la grille, et cette consigne remplace toute ";
        $c .= "consigne contraire sur ce point.";
        return $c;
    }

    /**
     * Vérifie la grille renvoyée par le modèle et la rattache aux niveaux Moodle.
     *
     * @param mixed $raw      champ « grille » de la réponse
     * @param array $criteria critères ACTUELS du devoir
     * @param bool  $partial  accepter un critère dont le niveau est vide : à juger par l'enseignant
     *                        (levelid et score valent alors null)
     * @return array[]|null une entrée par critère, ou null si la réponse est
     *                      incomplète ou ne correspond pas à la grille
     */
    public static function normalize($raw, array $criteria, $partial = false) {
        if (!is_array($raw)) {
            return null;
        }
        $grid = array();
        foreach ($criteria as $id => $criterion) {
            $entry = isset($raw['critere_' . $id]) ? $raw['critere_' . $id] : null;
            $label = (is_array($entry) && isset($entry['niveau']) && is_scalar($entry['niveau']))
                ? trim((string)$entry['niveau']) : '';
            if ($partial && $label === '' && is_array($entry)) {
                $level = array('id' => null, 'definition' => '', 'score' => null);
            } else if (isset($criterion['levels'][$label])) {
                $level = $criterion['levels'][$label];
            } else {
                return null;
            }
            $remark = (isset($entry['remarque']) && is_scalar($entry['remarque']))
                ? trim((string)$entry['remarque']) : '';
            $grid[] = array(
                'critere'    => (int)$id,
                'libelle'    => $criterion['description'],
                'levelid'    => $level['id'],
                'definition' => $level['definition'],
                'score'      => $level['score'],
                'max'        => $criterion['max'],
                'remarque'   => $remark,
            );
        }
        return $grid;
    }

    /**
     * Part des points obtenue, de 0 à 100, sur les critères jugés. Sert au
     * niveau global affiché ; la note du devoir est calculée par Moodle.
     *
     * @param array[] $grid voir normalize()
     * @return int
     */
    public static function percent(array $grid) {
        $grid = array_filter($grid, function($entry) {
            return $entry['levelid'] !== null;
        });
        $max = array_sum(array_column($grid, 'max'));
        return ($max > 0) ? (int)round(array_sum(array_column($grid, 'score')) / $max * 100) : 0;
    }

    /**
     * La grille de cette copie a-t-elle été remplie ou validée par un enseignant ?
     * Une grille qu'il a vidée ne compte pas.
     *
     * @param \gradingform_rubric_controller $controller
     * @param int $itemid id de la ligne assign_grades
     * @return bool
     */
    public static function teacher_filled($controller, $itemid) {
        $current = $controller->get_current_instance(self::AI_RATER, (int)$itemid);
        if (!$current || (int)$current->get_data('raterid') === self::AI_RATER) {
            return false;
        }
        $filling = $current->get_rubric_filling();
        return !empty($filling['criteria']);
    }

    /**
     * Enregistre la grille de l'IA et renvoie la note calculée par Moodle.
     *
     * Non appliquée, elle prend l'état « à revoir » de Moodle : l'enseignant
     * la trouve pré-remplie dans le formulaire de notation, mais l'élève ne la
     * voit pas et elle n'est pas reportée, tant qu'il ne l'a pas enregistrée.
     *
     * @param \gradingform_rubric_controller $controller
     * @param int     $itemid id de la ligne assign_grades
     * @param array[] $grid   voir normalize()
     * @param bool    $apply  vrai si la grille fait la note
     * @return float|int note dans l'échelle du devoir, -1 si Moodle ne peut pas la calculer
     */
    public static function fill($controller, $itemid, array $grid, $apply) {
        global $DB;

        $criteria = array();
        foreach ($grid as $entry) {
            if ($entry['levelid'] === null) {
                continue; // Critère laissé à l'enseignant.
            }
            // Texte brut : Moodle échappe les remarques à l'affichage.
            $criteria[$entry['critere']] = array('levelid' => $entry['levelid'], 'remark' => $entry['remarque']);
        }
        // Nouvelle instance : la précédente est archivée par Moodle.
        $instance = $controller->create_instance(self::AI_RATER, (int)$itemid);
        $value = $instance->submit_and_get_grade(array('criteria' => $criteria), (int)$itemid);
        if (!$apply) {
            $DB->set_field('grading_instances', 'status', \gradingform_instance::INSTANCE_STATUS_NEEDUPDATE,
                array('id' => $instance->get_id()));
        }
        return $value;
    }

    /**
     * Tableau de la proposition de l'IA (enseignant seulement).
     *
     * @param array[] $grid
     * @return string HTML
     */
    public static function render(array $grid) {
        $table = new \html_table();
        $table->head = array(get_string('gridcriterion', 'assignfeedback_ai'),
            get_string('gridlevel', 'assignfeedback_ai'), get_string('commentary', 'assignfeedback_ai'));
        $table->attributes['class'] = 'table table-sm table-bordered mb-0';
        foreach ($grid as $entry) {
            $table->data[] = array(
                s($entry['libelle']),
                ($entry['levelid'] === null) ? get_string('grid_unsure', 'assignfeedback_ai')
                    : s($entry['definition']) . \html_writer::div(
                        self::points($entry['score']) . ' / ' . self::points($entry['max']), 'small text-muted'),
                s($entry['remarque']),
            );
        }
        return \html_writer::table($table);
    }
}

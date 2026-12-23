<?php
namespace local_aichat;

defined('MOODLE_INTERNAL') || die();

/**
 * Ce qu'un enseignant peut voir des élèves derrière les conversations d'une
 * activité : comme dans le devoir lui-même, seulement ses groupes quand ils sont
 * séparés, et pas les noms tant que l'évaluation est anonyme.
 */
class audience {

    /**
     * Élèves visibles pour cet enseignant.
     *
     * @param \cm_info|\stdClass $cm
     * @param int                $viewerid
     * @return bool[]|null par userid ; null = tous
     */
    public static function visible($cm, $viewerid) {
        $cm = \cm_info::create($cm);
        if (groups_get_activity_groupmode($cm) != SEPARATEGROUPS
                || has_capability('moodle/site:accessallgroups', \context_module::instance($cm->id), $viewerid)) {
            return null;
        }
        $users = array((int)$viewerid => true); // ses propres essais
        foreach (groups_get_all_groups((int)$cm->course, (int)$viewerid, (int)$cm->groupingid, 'g.id') as $group) {
            foreach (groups_get_members((int)$group->id, 'u.id', 'u.id') as $user) {
                $users[(int)$user->id] = true;
            }
        }
        return $users;
    }

    /** Cet enseignant peut-il voir les conversations de cet élève ? */
    public static function can_see($cm, $studentid, $viewerid) {
        $visible = self::visible($cm, $viewerid);
        return $visible === null || isset($visible[(int)$studentid]);
    }

    /**
     * Les noms sont-ils masqués à cet enseignant (évaluation anonyme) ?
     *
     * @param \cm_info|\stdClass $cm
     * @param int                $viewerid
     * @return bool
     */
    public static function anonymous($cm, $viewerid) {
        global $CFG;
        $cm = \cm_info::create($cm);
        if ($cm->modname !== 'assign') {
            return false;
        }
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        $context = \context_module::instance($cm->id);
        $assign  = new \assign($context, $cm, $cm->get_course());
        return $assign->is_blind_marking() && !has_capability('mod/assign:viewblinddetails', $context, $viewerid);
    }

    /** « Participant 12 » : le même numéro que dans le tableau d'évaluation du devoir. */
    public static function participant($cm, $studentid) {
        global $CFG;
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        return trim(get_string('hiddenuser', 'assign')) . ' '
            . \assign::get_uniqueid_for_user_static((int)$cm->instance, (int)$studentid);
    }
}

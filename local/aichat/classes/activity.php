<?php
namespace local_aichat;

defined('MOODLE_INTERNAL') || die();

/**
 * Configuration du tuteur pour une activité, et garde d'accès commune aux
 * points d'entrée (ajax.php, stream.php).
 */
class activity {

    /**
     * Modules sur lesquels le tuteur peut être activé.
     *
     * Les tentatives de test (mod_quiz) sont prévues dans une étape ultérieure :
     * les colonnes quizscope/quiztag existent déjà en base, mais tant que le
     * widget n'est pas injecté sur la page de tentative on n'affiche pas
     * l'option à l'enseignant, pour ne pas promettre ce qui n'existe pas encore.
     */
    const SUPPORTED_MODS = array('assign');

    const TABLE = 'local_aichat_activity';

    /**
     * Configuration du tuteur pour un module de cours, ou null si jamais
     * enregistrée.
     *
     * @param int $cmid
     * @return \stdClass|null
     */
    public static function get($cmid) {
        global $DB;
        $row = $DB->get_record(self::TABLE, array('cmid' => (int)$cmid));
        return $row ? $row : null;
    }

    /** Le tuteur est-il activé sur cette activité ? */
    public static function is_enabled($cmid) {
        $cfg = self::get($cmid);
        return ($cfg !== null && !empty($cfg->enabled));
    }

    /**
     * Valeur de « Transmettre la consigne au tuteur » pour une activité
     * nouvellement configurée : réglage du site, décoché par défaut. Avec la
     * consigne, le modèle peut juger la réponse de l'élève et la lui confirmer.
     */
    public static function includeintro_default(): int {
        return get_config('local_aichat', 'includeintrodefault') ? 1 : 0;
    }

    /**
     * Enregistre (crée ou met à jour) la configuration d'une activité.
     *
     * @param int   $cmid
     * @param int   $courseid
     * @param array $data champs à écrire
     * @return \stdClass la configuration enregistrée
     */
    public static function save($cmid, $courseid, array $data) {
        global $DB;
        $now = time();
        $row = self::get($cmid);

        if ($row === null) {
            $row = (object)array(
                'cmid'         => (int)$cmid,
                'courseid'     => (int)$courseid,
                'enabled'      => 0,
                'includeintro' => self::includeintro_default(),
                'includebrief' => 1,
                'brief'        => null,
                'briefstatus'  => 'none',
                'briefhash'    => '',
                'briefdraft'   => null,
                'briefnotify'  => 0,
                'brieferror'   => null,
                'customprompt' => null,
                'quizscope'    => 'all',
                'quiztag'      => '',
                'websearch'    => 0,
                'websearchsites' => null,
                'timecreated'  => $now,
                'timemodified' => $now,
            );
            foreach ($data as $key => $value) {
                $row->{$key} = $value;
            }
            $row->id = $DB->insert_record(self::TABLE, $row);
            return $row;
        }

        $row->courseid     = (int)$courseid;
        $row->timemodified = $now;
        foreach ($data as $key => $value) {
            $row->{$key} = $value;
        }
        $DB->update_record(self::TABLE, $row);
        return $row;
    }

    /**
     * Garde commune des points d'entrée élève : identifie l'activité, exige la
     * connexion, le sesskey et la capacité, et vérifie que le tuteur y est
     * bien activé.
     *
     * @param int $cmid
     * @return \stdClass {cm, course, context, config}
     * @throws \moodle_exception
     */
    public static function require_access($cmid) {
        global $USER;
        $cmid = (int)$cmid;
        list($course, $cm) = get_course_and_cm_from_cmid($cmid);
        require_login($course, false, $cm);
        require_sesskey();

        $context = \context_module::instance($cm->id);
        require_capability('local/aichat:use', $context);

        if (!in_array($cm->modname, self::SUPPORTED_MODS, true)) {
            throw new \moodle_exception('notsupported', 'local_aichat');
        }
        $config = self::get($cmid);
        if ($config === null || empty($config->enabled)) {
            throw new \moodle_exception('tutordisabled', 'local_aichat');
        }
        $reason = self::closed_reason($cm, (int)$USER->id);
        if ($reason !== null) {
            throw new \moodle_exception($reason, 'local_aichat');
        }

        return (object)array(
            'cm'      => $cm,
            'course'  => $course,
            'context' => $context,
            'config'  => $config,
        );
    }

    /**
     * Le tuteur est-il fermé à cet utilisateur sur cette activité ? Renvoie la
     * clé de la raison (chaîne de langue), ou null s'il est ouvert.
     *
     *   - hors des heures de cours, sur une activité qui y est restreinte : un
     *     élève déjà noté peut relire son devoir hors créneau, mais pas y
     *     travailler avec le tuteur. Dépendance souple : local_classhours n'est
     *     qu'une option ;
     *   - activité surveillée que l'enseignant n'a pas ouverte (même règle) ;
     *   - pendant une activité surveillée en mode examen : tout le cours ;
     *   - devoir pas encore ouvert (dérogations comprises) : le tuteur connaît
     *     la consigne et le brief, que l'élève ne doit pas découvrir avant ;
     *   - devoir déjà remis et plus modifiable (brouillons exigés et devoir
     *     envoyé, ou date limite passée) : il n'y a plus rien à y travailler.
     *     Une nouvelle tentative rouverte rend le tuteur de nouveau disponible.
     *
     * L'enseignant n'est jamais concerné : il doit pouvoir essayer le tuteur.
     *
     * @param \cm_info $cm
     * @param int      $userid
     * @return string|null
     */
    public static function closed_reason(\cm_info $cm, int $userid): ?string {
        $context = \context_module::instance($cm->id);
        if ($cm->modname === 'assign' && has_capability('mod/assign:grade', $context, $userid)) {
            return null;
        }
        if (class_exists('\local_classhours\access')) {
            // Mode examen d'une activité surveillée : tuteur coupé dans tout le cours.
            if (method_exists('\local_classhours\access', 'exam_cmid')
                    && \local_classhours\access::exam_cmid((int)$cm->course, $userid) !== null) {
                return 'closed_exam';
            }
            if (method_exists('\local_classhours\access', 'closed_reason')) {
                $closed = \local_classhours\access::closed_reason($cm, $userid);
                if ($closed !== null) {
                    return $closed === 'supervised' ? 'closed_supervised' : 'closed_classhours';
                }
            } else if (\local_classhours\access::is_closed_for($cm, $userid)) {
                return 'closed_classhours';
            }
        }
        if ($cm->modname === 'assign') {
            global $CFG;
            require_once($CFG->dirroot . '/mod/assign/locallib.php');
            $assign = new \assign($context, $cm, $cm->get_course());
            // Dates de cet élève : dérogations individuelles ou de groupe.
            $assign->update_effective_access($userid);
            if ((int)$assign->get_instance($userid)->allowsubmissionsfromdate > time()) {
                return 'closed_notopen';
            }
            if (self::submission_locked($assign, $userid)) {
                return 'closed_submitted';
            }
        }
        return null;
    }

    /**
     * L'élève a-t-il remis ce devoir sans pouvoir le modifier ?
     */
    private static function submission_locked(\assign $assign, int $userid): bool {
        $submission = !empty($assign->get_instance()->teamsubmission)
            ? $assign->get_group_submission($userid, 0, false)
            : $assign->get_user_submission($userid, false);
        if (!$submission || $submission->status !== ASSIGN_SUBMISSION_STATUS_SUBMITTED) {
            return false;
        }
        return !$assign->can_edit_submission($userid, $userid);
    }

    /**
     * Enregistrement de l'activité (assign ou quiz) : nom + description.
     *
     * @param \cm_info|\stdClass $cm
     * @return \stdClass|false
     */
    public static function module_record($cm) {
        global $DB;
        if (!in_array($cm->modname, self::SUPPORTED_MODS, true)) {
            return false;
        }
        $fields = 'id, name, intro, introformat';
        if ($cm->modname === 'assign') {
            $fields .= ', activity, activityformat';
        }
        return $DB->get_record($cm->modname, array('id' => (int)$cm->instance), $fields);
    }

    /**
     * Consigne donnée aux élèves, en texte brut : la description, puis les
     * « Instructions de l'activité » d'un devoir. Ce second champ fait partie
     * de la consigne (Moodle ne l'affiche que sur la page de remise, et le
     * plugin EFE réserve la description au bloc de compétence : c'est là que
     * les Missions client IA mettent la demande du client).
     *
     * @param \cm_info|\stdClass $cm
     * @param \context           $context
     * @param int                $maxlen troncature
     * @return string '' s'il n'y a rien
     */
    public static function student_instructions($cm, $context, $maxlen = 5000) {
        $record = self::module_record($cm);
        if (!$record) {
            return '';
        }
        $parts = array();
        foreach (array('intro' => 'introformat', 'activity' => 'activityformat') as $field => $format) {
            if (isset($record->$field) && trim((string)$record->$field) !== '') {
                $text = content::to_plain_text((string)$record->$field, (int)$record->$format, $context, 0);
                if ($text !== '') {
                    $parts[] = $text;
                }
            }
        }
        return content::truncate(implode("\n\n", $parts), $maxlen);
    }

    /**
     * Configuration de la correction IA du devoir, si le plugin
     * assignfeedback_ai est installé et configuré sur cette activité.
     *
     * Sert UNIQUEMENT à récupérer les compétences (transmises au tuteur) et le
     * corrigé (utilisé hors ligne pour fabriquer le brief). Le corrigé n'est
     * jamais donné au tuteur.
     *
     * @param \cm_info|\stdClass $cm
     * @return \stdClass|null
     */
    public static function feedback_config($cm) {
        global $DB;
        if ($cm->modname !== 'assign') {
            return null;
        }
        if (!$DB->get_manager()->table_exists('assignfeedback_ai')) {
            return null;
        }
        $row = $DB->get_record('assignfeedback_ai', array('assignment' => (int)$cm->instance));
        return $row ? $row : null;
    }

    /**
     * Compétences du devoir : celles choisies dans EFE, à défaut l'ancien texte
     * libre de la correction IA (seul lu avant assignfeedback_ai 2.7.0).
     *
     * @param \stdClass $fbcfg réglages de la correction IA
     */
    public static function competencies(\stdClass $fbcfg): string {
        return class_exists('\\assignfeedback_ai\\competencies')
            ? \assignfeedback_ai\competencies::text($fbcfg) : trim((string)$fbcfg->competencies);
    }

    /**
     * Supprime les conversations et messages d'un module, en conservant la
     * configuration du tuteur (cas d'un effacement de données personnelles :
     * l'activité, elle, continue d'exister).
     */
    public static function delete_conversations_for_cmid($cmid) {
        global $DB;
        $cmid = (int)$cmid;

        $conversationids = $DB->get_fieldset_select('local_aichat_conversation', 'id',
            'cmid = ?', array($cmid));
        if (!empty($conversationids)) {
            attachment::delete_for_conversations($conversationids);
            foreach (array_chunk($conversationids, 500) as $chunk) {
                list($insql, $params) = $DB->get_in_or_equal($chunk);
                $DB->delete_records_select('local_aichat_message', "conversationid $insql", $params);
            }
        }
        $DB->delete_records('local_aichat_conversation', array('cmid' => $cmid));
    }

    /**
     * Modules d'un cours sur lesquels le tuteur a été configuré.
     *
     * @param int         $courseid
     * @param string|null $modname  restreint à un type d'activité (nécessite que
     *                              les modules existent encore : pas après la
     *                              suppression du cours)
     * @return int[]
     */
    public static function cmids_for_course($courseid, $modname = null) {
        global $DB;
        if ($modname === null) {
            return array_map('intval', $DB->get_fieldset_select(self::TABLE, 'cmid',
                'courseid = ?', array((int)$courseid)));
        }
        return array_map('intval', $DB->get_fieldset_sql(
            "SELECT a.cmid
               FROM {" . self::TABLE . "} a
               JOIN {course_modules} cm ON cm.id = a.cmid
               JOIN {modules} m ON m.id = cm.module
              WHERE a.courseid = ? AND m.name = ?",
            array((int)$courseid, (string)$modname)));
    }

    /**
     * Supprime toutes les données liées à un module, configuration comprise
     * (activité supprimée du cours).
     */
    public static function delete_for_cmid($cmid) {
        global $DB;
        self::delete_conversations_for_cmid($cmid);
        $DB->delete_records(self::TABLE, array('cmid' => (int)$cmid));
    }
}

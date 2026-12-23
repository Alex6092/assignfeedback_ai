<?php
namespace local_classhours;

defined('MOODLE_INTERNAL') || die();

/**
 * Rattrapage des activités surveillées.
 *
 * Une activité est « à rattraper » pour un élève quand une séance a eu lieu
 * pour lui (une ouverture qui le concernait, terminée pour lui) et qu'il n'a
 * rien rendu :
 *   - test : aucune tentative terminée ;
 *   - devoir : pas de remise envoyée ni de note ;
 *   - autre activité : achèvement suivi et non atteint. Sans suivi
 *     d'achèvement, on ne sait pas : jamais « à rattraper » (pas de fausse
 *     alerte).
 *
 * L'élève peut demander un rattrapage ; les enseignants sont prévenus, et
 * ouvrir l'activité pour lui marque la demande comme traitée.
 *
 * Une activité réglée « Pas de rattrapage » (TP fait en classe, activité
 * bonus que la plupart ne feront pas) n'est jamais à rattraper.
 */
class catchup {

    const TABLE = 'local_classhours_catchup';

    const PENDING   = 'pending';
    const DONE      = 'done';
    const CANCELLED = 'cancelled';

    /** @var array courseid => ouvertures du cours (toutes, historique compris) */
    private static $openings = array();

    /** @var array "courseid|userid" => travail rendu par l'élève */
    private static $work = array();

    public static function reset_cache(): void {
        self::$openings = array();
        self::$work = array();
    }

    // -------------------------------------------------------------------------
    //  Séances et travail rendu
    // -------------------------------------------------------------------------

    /** Toutes les ouvertures d'un cours (une requête par cours). */
    private static function openings(int $courseid): array {
        global $DB;
        if (!isset(self::$openings[$courseid])) {
            self::$openings[$courseid] = $DB->get_records(gate::TABLE, array('courseid' => $courseid), 'timeopened, id',
                'id, courseid, cmid, scope, scopeid, timeopened, closeat, timeclosed');
        }
        return self::$openings[$courseid];
    }

    /**
     * Séances terminées pour l'élève : cmid => heure de la dernière.
     *
     * @return int[]
     */
    public static function sessions_held(int $courseid, int $userid, ?int $now = null): array {
        $now = $now ?? schedule::now();
        $percent = extratime::percent($courseid, $userid);
        $groupids = null;
        $held = array();
        foreach (self::openings($courseid) as $o) {
            if ($o->scope === gate::SCOPE_GROUP && $groupids === null) {
                $groupids = gate::user_groupids($courseid, $userid);
            }
            if (!gate::applies($o, $userid, $groupids ?? array())) {
                continue;
            }
            if (gate::ended_at($o, $percent, $now) === 0) {
                continue; // Séance en cours pour lui.
            }
            $held[(int)$o->cmid] = max($held[(int)$o->cmid] ?? 0, (int)$o->timeopened);
        }
        return $held;
    }

    /**
     * Travail rendu par l'élève dans le cours : tests terminés, devoirs remis
     * ou notés, activités achevées. Mémorisé.
     *
     * @return array ['quiz' => [instance => true], 'assign' => [instance => true], 'complete' => [cmid => true]]
     */
    public static function work_done(int $courseid, int $userid): array {
        self::load_work($courseid, array($userid));
        return self::$work[$courseid . '|' . $userid];
    }

    /**
     * Charge le travail rendu de plusieurs élèves : cinq requêtes en tout, pas
     * par élève (la page de pilotage examine toute la classe).
     *
     * @param int   $courseid
     * @param int[] $userids
     */
    private static function load_work(int $courseid, array $userids): void {
        global $DB;
        $missing = array();
        foreach ($userids as $userid) {
            if (!isset(self::$work[$courseid . '|' . (int)$userid])) {
                self::$work[$courseid . '|' . (int)$userid] = array('quiz' => array(), 'assign' => array(),
                    'complete' => array());
                $missing[] = (int)$userid;
            }
        }
        if (!$missing) {
            return;
        }
        list($insql, $params) = $DB->get_in_or_equal($missing, SQL_PARAMS_NAMED);
        $params['courseid'] = $courseid;
        // Un seul résultat par élève et par activité, quel que soit le nombre de copies.
        $queries = array(
            array('quiz', "SELECT DISTINCT qa.userid, q.id AS itemid
                             FROM {quiz} q JOIN {quiz_attempts} qa ON qa.quiz = q.id
                            WHERE q.course = :courseid AND qa.state = 'finished' AND qa.preview = 0 AND qa.userid $insql"),
            array('assign', "SELECT DISTINCT s.userid, a.id AS itemid
                               FROM {assign} a JOIN {assign_submission} s ON s.assignment = a.id
                              WHERE a.course = :courseid AND s.latest = 1 AND s.status = 'submitted' AND s.userid $insql"),
            // Remise de groupe : elle vaut pour chaque membre.
            array('assign', "SELECT DISTINCT gm.userid, a.id AS itemid
                               FROM {assign} a JOIN {assign_submission} s ON s.assignment = a.id AND s.userid = 0
                               JOIN {groups_members} gm ON gm.groupid = s.groupid
                              WHERE a.course = :courseid AND s.latest = 1 AND s.status = 'submitted' AND gm.userid $insql"),
            array('assign', "SELECT DISTINCT g.userid, a.id AS itemid
                               FROM {assign} a JOIN {assign_grades} g ON g.assignment = a.id
                              WHERE a.course = :courseid AND g.grade >= 0 AND g.userid $insql"),
            array('complete', "SELECT DISTINCT cmc.userid, cm.id AS itemid
                                 FROM {course_modules} cm JOIN {course_modules_completion} cmc ON cmc.coursemoduleid = cm.id
                                WHERE cm.course = :courseid AND cmc.completionstate > 0 AND cmc.userid $insql"),
        );
        foreach ($queries as list($type, $sql)) {
            $rs = $DB->get_recordset_sql($sql, $params);
            foreach ($rs as $row) {
                self::$work[$courseid . '|' . (int)$row->userid][$type][(int)$row->itemid] = true;
            }
            $rs->close();
        }
    }

    /**
     * L'élève a-t-il rendu ce travail ? null si on ne peut pas le savoir
     * (activité sans suivi d'achèvement, autre qu'un test ou un devoir).
     *
     * @param \cm_info|\stdClass $cm (id, modname, instance, completion)
     */
    public static function is_done(int $courseid, $cm, int $userid): ?bool {
        $work = self::work_done($courseid, $userid);
        if ($cm->modname === 'quiz' || $cm->modname === 'assign') {
            return isset($work[$cm->modname][(int)$cm->instance]);
        }
        if (empty($cm->completion)) {
            return null;
        }
        return isset($work['complete'][(int)$cm->id]);
    }

    /** Le rattrapage de l'activité est-il suivi ? (non pour « Pas de rattrapage ») */
    public static function tracked(int $courseid, int $cmid): bool {
        return empty(plan::options($courseid, $cmid)->nocatchup);
    }

    /** L'activité est-elle à rattraper pour l'élève ? */
    public static function is_due(int $courseid, $cm, int $userid, ?int $now = null): bool {
        if (!self::tracked($courseid, (int)$cm->id)) {
            return false;
        }
        if (!isset(self::sessions_held($courseid, $userid, $now)[(int)$cm->id])) {
            return false;
        }
        if (gate::in_window($courseid, (int)$cm->id, $userid, $now)) {
            return false;
        }
        return self::is_done($courseid, $cm, $userid) === false;
    }

    // -------------------------------------------------------------------------
    //  Demandes
    // -------------------------------------------------------------------------

    /**
     * Demandes en attente d'un élève dans un cours.
     *
     * @return int[] cmid => id de la demande
     */
    public static function pending_for(int $courseid, int $userid): array {
        global $DB;
        $out = array();
        foreach ($DB->get_records(self::TABLE, array('courseid' => $courseid, 'userid' => $userid,
                'status' => self::PENDING), 'id', 'id, cmid') as $row) {
            $out[(int)$row->cmid] = (int)$row->id;
        }
        return $out;
    }

    /**
     * Demandes en attente d'un cours (vue enseignant).
     *
     * @return array cmid => [userid => id]
     */
    public static function pending_for_course(int $courseid): array {
        global $DB;
        $out = array();
        foreach ($DB->get_records(self::TABLE, array('courseid' => $courseid, 'status' => self::PENDING), 'id',
                'id, cmid, userid') as $row) {
            $out[(int)$row->cmid][(int)$row->userid] = (int)$row->id;
        }
        return $out;
    }

    /**
     * L'élève demande à rattraper une activité. Une demande déjà en attente
     * est renvoyée telle quelle, sans nouvelle notification.
     *
     * @return \stdClass la demande
     */
    public static function request(\cm_info $cm, int $userid): \stdClass {
        global $DB;
        $existing = $DB->get_record(self::TABLE, array('cmid' => (int)$cm->id, 'userid' => $userid,
            'status' => self::PENDING));
        if ($existing) {
            return $existing;
        }
        $row = (object)array(
            'courseid'    => (int)$cm->course,
            'cmid'        => (int)$cm->id,
            'userid'      => $userid,
            'status'      => self::PENDING,
            'timecreated' => schedule::now(),
            'timedone'    => 0,
        );
        $row->id = $DB->insert_record(self::TABLE, $row);
        notifier::catchup_requested($cm, $userid);
        return $row;
    }

    /** L'enseignant a ouvert l'activité pour l'élève : sa demande est traitée. */
    public static function mark_done(int $cmid, int $userid): void {
        global $DB;
        $DB->execute('UPDATE {' . self::TABLE . '} SET status = :done, timedone = :now
                       WHERE cmid = :cmid AND userid = :userid AND status = :pending',
            array('done' => self::DONE, 'now' => schedule::now(), 'cmid' => $cmid, 'userid' => $userid,
                'pending' => self::PENDING));
    }

    /** L'activité passe en « Pas de rattrapage » : ses demandes en attente sont annulées. */
    public static function cancel_pending(int $cmid): void {
        global $DB;
        $DB->execute('UPDATE {' . self::TABLE . '} SET status = :cancelled, timedone = :now
                       WHERE cmid = :cmid AND status = :pending',
            array('cancelled' => self::CANCELLED, 'now' => schedule::now(), 'cmid' => $cmid,
                'pending' => self::PENDING));
    }

    /**
     * Élèves à rattraper sur une activité (vue enseignant).
     *
     * @param int      $courseid
     * @param \cm_info $cm
     * @param int[]    $userids élèves du cours
     * @return int[] ids des élèves à rattraper
     */
    public static function students_due(int $courseid, \cm_info $cm, array $userids): array {
        self::load_work($courseid, $userids);
        schedule::load_groupids($courseid, $userids);
        $out = array();
        foreach ($userids as $userid) {
            if (self::is_due($courseid, $cm, (int)$userid)) {
                $out[] = (int)$userid;
            }
        }
        return $out;
    }
}

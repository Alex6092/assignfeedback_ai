<?php
defined('MOODLE_INTERNAL') || die();

use local_classhours\availability_json;
use local_classhours\gate;
use local_classhours\grant;
use local_classhours\schedule;
use mod_quiz\local\access_rule_base;
use mod_quiz\quiz_settings;

/**
 * Test restreint aux heures de cours (condition « Pendant les heures de
 * cours » à la racine de sa restriction d'accès), ou test surveillé
 * (condition « Activité surveillée »), ou les deux.
 *
 * Heures de cours : la tentative se termine à la fin du créneau dans lequel
 * elle a commencé. end_time() suffit, le cœur du test fait le reste (compte à
 * rebours, envoi automatique par le navigateur, clôture par la tâche des
 * tentatives en retard, selon le réglage « Quand le temps est écoulé » du
 * test). La restriction d'accès reste ouverte quelques minutes après le
 * créneau (tolérance de local_classhours) pour que l'envoi automatique passe ;
 * aucune tentative ne peut commencer pendant cette tolérance.
 *
 * Test surveillé : pas de nouvelle tentative tant que l'enseignant ne l'a pas
 * ouvert pour l'élève (l'élève peut rouvrir le test après coup pour relire sa
 * tentative). Ouvert avec une durée, la tentative se termine à l'heure prévue ;
 * fermé à la main, la tentative en cours est ramassée (voir gate_collector).
 *
 * En cas de doute, on ferme : une tentative qui n'est dans aucune fenêtre
 * connue (créneau supprimé, accès retiré, séance fermée) est finie, sinon un
 * élève qui peut relire une tentative précédente continuerait celle-ci chez lui.
 */
class quizaccess_classhours extends access_rule_base {

    /** @var bool le test porte la condition Heures de cours */
    private $classhours = false;

    /** @var bool le test porte la condition Activité surveillée */
    private $supervised = false;

    public static function make(quiz_settings $quizobj, $timenow, $canignoretimelimits) {
        $cm = $quizobj->get_cm();
        if (empty($cm->availability)) {
            return null;
        }
        $classhours = availability_json::has_root_condition($cm->availability)
            && availability_json::condition_enabled();
        $supervised = gate::is_supervised_json($cm->availability)
            && availability_json::condition_enabled(gate::TYPE);
        if (!$classhours && !$supervised) {
            return null;
        }
        $rule = new self($quizobj, $timenow);
        $rule->classhours = $classhours;
        $rule->supervised = $supervised;
        return $rule;
    }

    public function prevent_new_attempt($numprevattempts, $lastattempt) {
        global $USER;
        if (has_capability('moodle/course:ignoreavailabilityrestrictions', $this->quizobj->get_context())) {
            return false;
        }
        $userid = (int)$USER->id;
        if ($this->classhours) {
            $message = $this->classhours_prevents($userid);
            if ($message !== false) {
                return $message;
            }
        }
        if ($this->supervised && !gate::is_open_for((int)$this->quizobj->get_courseid(),
                (int)$this->quizobj->get_cmid(), $userid, (int)$this->timenow)) {
            return $this->prevent_access() ?: get_string('notopen_supervised', 'quizaccess_classhours');
        }
        return false;
    }

    /**
     * Séance ouverte dont l'élève n'a pas encore saisi le code : il ne reprend
     * pas non plus une tentative commencée plus tôt.
     *
     * @return string|false message, avec le lien vers la saisie du code
     */
    public function prevent_access() {
        global $USER;
        if (!$this->supervised || has_capability('moodle/course:ignoreavailabilityrestrictions', $this->quizobj->get_context())
                || !gate::needs_code((int)$this->quizobj->get_courseid(), (int)$this->quizobj->get_cmid(), (int)$USER->id,
                    (int)$this->timenow)) {
            return false;
        }
        $message = get_string('needcode_supervised', 'quizaccess_classhours');
        if (WS_SERVER || AJAX_SCRIPT) {
            return $message; // Les services web n'acceptent que du texte.
        }
        $url = new moodle_url('/local/classhours/code.php', array('cmid' => (int)$this->quizobj->get_cmid()));
        return $message . ' ' . html_writer::link($url, get_string('needcode_link', 'quizaccess_classhours'));
    }

    /**
     * Refus des Heures de cours : hors créneau et sans accès ponctuel.
     *
     * @return string|false
     */
    private function classhours_prevents(int $userid) {
        $sched = $this->schedule();
        if ($sched->interval_for_user($userid, (int)$this->timenow) !== null) {
            return false;
        }
        // Accès ponctuel accordé par l'enseignant : la tentative peut commencer.
        if (grant::window_at((int)$this->quizobj->get_cmid(), $userid, (int)$this->timenow) !== null) {
            return false;
        }
        $next = $sched->next_opening_for_user($userid, (int)$this->timenow);
        if ($next === null) {
            return get_string('notinslot', 'quizaccess_classhours');
        }
        return get_string('notinslot_next', 'quizaccess_classhours', $sched->format_time($next));
    }

    /**
     * La plus proche des fins des deux conditions (voir classhours_end() et
     * supervised_end()).
     *
     * @param stdClass $attempt
     * @return int|false
     */
    public function end_time($attempt) {
        if (empty($attempt->timestart) || empty($attempt->userid)) {
            return false;
        }
        $ends = array_filter(array(
            $this->classhours ? $this->classhours_end($attempt) : null,
            $this->supervised ? $this->supervised_end($attempt) : null,
        ));
        return $ends ? min($ends) : false;
    }

    /**
     * Heures de cours : fin du créneau (fusionné) ou de l'accès ponctuel qui
     * contient le début de la tentative. Un accès accordé en ce moment l'emporte
     * toujours : l'enseignant a permis à l'élève de finir.
     *
     * Début dans aucune fenêtre connue (créneau modifié depuis) : fin de la
     * fenêtre où l'élève se trouve maintenant ; s'il n'est dans aucune, la
     * tentative est finie depuis la dernière activité connue de l'élève.
     *
     * @return int|null null : pas de limite
     */
    private function classhours_end(stdClass $attempt): ?int {
        global $USER;
        $userid = (int)$attempt->userid;
        $now = (int)$this->timenow;
        $grants = grant::windows((int)$this->quizobj->get_cmid(), $userid);
        $end = $this->window_end($userid, (int)$attempt->timestart, $grants);
        if ($end === null || self::end_at($grants, $now) !== null) {
            $end = max((int)$end, (int)$this->window_end($userid, $now, $grants)) ?: null;
        }
        if ($end !== null || $this->is_exempt($attempt)) {
            return $end;
        }
        // Un créneau se modifie en le supprimant puis en le recréant : les tâches
        // planifiées attendent le lendemain, une classe est peut-être en train de
        // composer entre les deux.
        $tz = $this->schedule()->get_timezone();
        $day = function(int $t) use ($tz) {
            return (new DateTimeImmutable('@' . $t))->setTimezone($tz)->format('Ymd');
        };
        if ((int)$USER->id !== $userid && $day((int)$attempt->timestart) === $day($now)) {
            return null;
        }
        return self::last_activity($attempt);
    }

    /**
     * Test surveillé. Dans une séance : son heure de fermeture prévue, s'il y en
     * a une. Hors séance : la fin de la dernière séance de l'élève, sinon sa
     * dernière activité connue.
     *
     * Hors séance, seul l'élève est arrêté ainsi : pour les tâches planifiées,
     * les tentatives en cours reviennent au ramassage (gate_collector), qui les
     * envoie quel que soit le réglage « Quand le temps est écoulé » ; et une
     * tentative commencée avant que le test soit surveillé attend la séance.
     *
     * @return int|null null : pas de limite
     */
    private function supervised_end(stdClass $attempt): ?int {
        global $USER;
        $userid = (int)$attempt->userid;
        $courseid = (int)$this->quizobj->get_courseid();
        $cmid = (int)$this->quizobj->get_cmid();
        $now = (int)$this->timenow;
        $end = gate::end_for($courseid, $cmid, $userid, $now);
        if ($end !== null) {
            return $end ?: null;
        }
        if ((int)$USER->id !== $userid || $this->is_exempt($attempt)) {
            return null;
        }
        $last = gate::last_end_for($courseid, $cmid, $userid, $now);
        return ($last !== null && $last >= (int)$attempt->timestart) ? $last : self::last_activity($attempt);
    }

    /**
     * Fin de la fenêtre continue (créneaux et accès ponctuels qui se
     * chevauchent ou se touchent) qui contient $t, null si aucune.
     *
     * @param int     $userid
     * @param int     $t
     * @param int[][] $grants accès ponctuels de l'élève (voir grant::windows())
     */
    private function window_end(int $userid, int $t, array $grants): ?int {
        $end = null;
        do {
            $before = $end;
            $at = $end ?? $t;
            $interval = $this->schedule()->interval_for_user($userid, $at);
            $end = max((int)$end, $interval ? (int)$interval[1] : 0, (int)self::end_at($grants, $at)) ?: null;
        } while ($end !== $before);
        return $end;
    }

    /** Fin de l'accès ponctuel qui contient $t, null si aucun. */
    private static function end_at(array $grants, int $t): ?int {
        foreach ($grants as $window) {
            if ($window[0] <= $t && $t < $window[1]) {
                return (int)$window[1];
            }
        }
        return null;
    }

    /** Dernier enregistrement connu de la tentative (son début, à défaut). */
    private static function last_activity(stdClass $attempt): int {
        return max((int)$attempt->timestart, (int)($attempt->timemodified ?? 0));
    }

    /** Aperçu, ou enseignant qui passe outre les restrictions : jamais arrêté. */
    private function is_exempt(stdClass $attempt): bool {
        return !empty($attempt->preview) || has_capability('moodle/course:ignoreavailabilityrestrictions',
            $this->quizobj->get_context(), (int)$attempt->userid);
    }

    public function description() {
        $descriptions = array();
        if ($this->classhours) {
            $descriptions[] = get_string('ruledescription', 'quizaccess_classhours');
        }
        if ($this->supervised) {
            $descriptions[] = get_string('ruledescription_supervised', 'quizaccess_classhours');
        }
        return $descriptions;
    }

    private function schedule(): schedule {
        return schedule::for_course((int)$this->quizobj->get_courseid());
    }
}

<?php
namespace local_classhours;

defined('MOODLE_INTERNAL') || die();

/**
 * Essais faux du code de séance, comptés par élève et par ouverture.
 *
 * Cinq essais, puis une attente, doublée à chaque nouvelle série de cinq. Le
 * compte est en base et ne repart pas à zéro avec une nouvelle connexion. Il
 * est oublié dès que le code est accepté ou que la séance est fermée.
 */
class codetry {

    const TABLE = 'local_classhours_codetry';

    /** Essais faux avant chaque attente. */
    const TRIES = 5;

    /** Première attente, puis attente la plus longue (secondes). */
    const WAIT = 60;
    const MAXWAIT = 600;

    /**
     * L'élève essaie un code.
     *
     * @return int 0 : accepté ; -1 : faux ; sinon, secondes à attendre avant le
     *             prochain essai
     */
    public static function submit(int $courseid, int $cmid, int $userid, string $code): int {
        global $DB;
        $gateid = 0;
        foreach (gate::windows_for($courseid, $cmid, $userid) as $opening) {
            if ((string)$opening->code !== '') {
                $gateid = max($gateid, (int)$opening->id);
            }
        }
        if (!$gateid || trim($code) === '') {
            return -1;
        }
        // Un seul essai à la fois par élève, même avec plusieurs connexions.
        $lock = \core\lock\lock_config::get_lock_factory('local_classhours')->get_lock('codetry_' . $userid, 5);
        if (!$lock) {
            return self::TRIES;
        }
        try {
            $now = schedule::now();
            $row = $DB->get_record(self::TABLE, array('gateid' => $gateid, 'userid' => $userid));
            if ($row && (int)$row->waituntil > $now) {
                return (int)$row->waituntil - $now;
            }
            if (gate::submit_code($courseid, $cmid, $userid, $code)) {
                $DB->delete_records(self::TABLE, array('gateid' => $gateid, 'userid' => $userid));
                return 0;
            }
            $row = $row ?: (object)array('gateid' => $gateid, 'userid' => $userid, 'tries' => 0);
            $row->tries = (int)$row->tries + 1;
            $wait = self::wait_after($row->tries);
            $row->waituntil = $wait ? $now + $wait : 0;
            if (empty($row->id)) {
                $DB->insert_record(self::TABLE, $row);
            } else {
                $DB->update_record(self::TABLE, $row);
            }
            return $wait ?: -1;
        } finally {
            $lock->release();
        }
    }

    /** Attente imposée après ce nombre d'essais faux (0 : aucune). */
    public static function wait_after(int $tries): int {
        if ($tries <= 0 || $tries % self::TRIES !== 0) {
            return 0;
        }
        return (int)min(self::MAXWAIT, self::WAIT * pow(2, min(10, intdiv($tries, self::TRIES) - 1)));
    }

    /**
     * Oublie les essais d'ouvertures fermées.
     *
     * @param int[] $gateids
     */
    public static function forget(array $gateids): void {
        global $DB;
        if ($gateids) {
            $DB->delete_records_list(self::TABLE, 'gateid', $gateids);
        }
    }
}

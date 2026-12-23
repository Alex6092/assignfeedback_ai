<?php
namespace local_attemptcheck;

defined('MOODLE_INTERNAL') || die();

/**
 * Décisions des enseignants (tentative jugée légitime) et durée minimale
 * attendue par activité.
 *
 * Une remise de devoir garde son identifiant quand l'élève la remplace : la
 * décision porte sur la version vue par l'enseignant (itemtime = date de la
 * remise), et ne vaut plus pour une version suivante.
 */
class review {

    const TABLE = 'local_attemptcheck_review';
    const ACTIVITY = 'local_attemptcheck_activity';

    /**
     * Tentatives jugées légitimes dans le cours.
     *
     * @return \stdClass[] clé d'item (quiz:12) => ligne
     */
    public static function legit(int $courseid): array {
        global $DB;
        $out = array();
        foreach ($DB->get_records(self::TABLE, array('courseid' => $courseid)) as $row) {
            $out[$row->itemtype . ':' . $row->itemid] = $row;
        }
        return $out;
    }

    /**
     * La tentative, telle qu'elle est maintenant, a-t-elle été jugée légitime ?
     *
     * @param \stdClass      $item  type, id, modified (voir collector)
     * @param \stdClass|null $row   décision déjà lue (voir legit()), sinon lue en base
     */
    public static function is_legit(\stdClass $item, ?\stdClass $row = null): bool {
        global $DB;
        $row = $row ?? ($DB->get_record(self::TABLE, array('itemtype' => $item->type, 'itemid' => $item->id)) ?: null);
        return $row !== null && ($item->type !== 'assign' || (int)$row->itemtime === (int)$item->modified);
    }

    /**
     * Marque (ou démarque) une tentative comme légitime.
     *
     * @param int    $itemtime devoir : date de la remise examinée (0 pour un test)
     */
    public static function set_legit(int $courseid, int $cmid, string $type, int $itemid, int $userid, bool $legit,
            int $itemtime = 0): void {
        global $DB, $USER;
        $existing = $DB->get_record(self::TABLE, array('itemtype' => $type, 'itemid' => $itemid));
        if (!$legit) {
            if ($existing) {
                $DB->delete_records(self::TABLE, array('id' => $existing->id));
            }
            return;
        }
        $record = (object)array(
            'courseid'     => $courseid,
            'cmid'         => $cmid,
            'itemtype'     => $type,
            'itemid'       => $itemid,
            'itemtime'     => $itemtime,
            'userid'       => $userid,
            'status'       => 'legit',
            'reviewerid'   => (int)$USER->id,
            'timemodified' => time(),
        );
        if ($existing) {
            $record->id = $existing->id;
            $DB->update_record(self::TABLE, $record);
        } else {
            $DB->insert_record(self::TABLE, $record);
        }
        // Une version suivante sera signalée comme une nouvelle remise.
        notifier::forget($type, $itemid);
    }

    /** Oublie la décision d'une tentative supprimée. */
    public static function forget(string $type, int $itemid): void {
        global $DB;
        $DB->delete_records(self::TABLE, array('itemtype' => $type, 'itemid' => $itemid));
        notifier::forget($type, $itemid);
    }

    /** Durée minimale attendue d'une activité (secondes, 0 = aucune). */
    public static function get_minduration(int $cmid): int {
        global $DB;
        return (int)$DB->get_field(self::ACTIVITY, 'minduration', array('cmid' => $cmid));
    }

    public static function set_minduration(int $cmid, int $courseid, int $seconds): void {
        global $DB;
        $seconds = max(0, $seconds);
        $id = $DB->get_field(self::ACTIVITY, 'id', array('cmid' => $cmid));
        if ($seconds === 0) {
            if ($id) {
                $DB->delete_records(self::ACTIVITY, array('id' => $id));
            }
            return;
        }
        $record = (object)array('cmid' => $cmid, 'courseid' => $courseid, 'minduration' => $seconds,
            'timemodified' => time());
        if ($id) {
            $record->id = $id;
            $DB->update_record(self::ACTIVITY, $record);
        } else {
            $DB->insert_record(self::ACTIVITY, $record);
        }
    }

    public static function delete_cm(int $cmid): void {
        global $DB;
        $DB->delete_records(self::TABLE, array('cmid' => $cmid));
        $DB->delete_records(notifier::NOTICE, array('cmid' => $cmid));
        $DB->delete_records(self::ACTIVITY, array('cmid' => $cmid));
    }

    public static function delete_course(int $courseid): void {
        global $DB;
        $DB->delete_records(self::TABLE, array('courseid' => $courseid));
        $DB->delete_records(notifier::NOTICE, array('courseid' => $courseid));
        $DB->delete_records(self::ACTIVITY, array('courseid' => $courseid));
    }
}

<?php
namespace local_aimissions;

defined('MOODLE_INTERNAL') || die();

/**
 * Réinjecte les PRÉCISIONS données via le fil client (réponses de tickets +
 * événements publiés) dans la configuration de correction IA du devoir, pour
 * que la correction du livrable en tienne compte (ex. « le client voulait du
 * bleu » → on vérifie que c'est respecté).
 *
 * Découplé de assignfeedback_ai : seul le bloc de précisions de son champ
 * `expectedanswer`, entre deux marques, est réécrit à chaque évolution du fil.
 * Le reste appartient à l'enseignant, qui a pu corriger la grille de l'IA.
 *
 * Aucun texte d'élève n'entre dans ce champ : le correcteur le tient pour vrai,
 * et une question pourrait y glisser un faux barème.
 */
class correction_sync {

    /** Marques du bloc. Les anciens blocs, sans fin, allaient jusqu'au bout du champ. */
    const START = 'PRÉCISIONS COMMUNIQUÉES AU CLIENT EN COURS DE PROJET';
    const END   = 'FIN DES PRÉCISIONS DU CLIENT';

    /**
     * Resynchronise le devoir d'une mission avec les précisions client.
     *
     * @param int  $missionid
     * @param bool $brief refaire aussi le brief du Tuteur IA
     */
    public static function sync_for_mission(int $missionid, bool $brief = true): void {
        global $DB;

        if ($missionid <= 0) {
            return;
        }
        $mission = $DB->get_record(job_handler::TABLE_MISSION, array('id' => $missionid));
        if (!$mission || (int)$mission->assigncmid <= 0) {
            return;
        }
        if (!$DB->get_manager()->table_exists('assignfeedback_ai')) {
            return; // plugin de correction absent
        }
        $cm = $DB->get_record('course_modules', array('id' => (int)$mission->assigncmid), 'id, instance');
        if (!$cm) {
            return;
        }
        $cfg = $DB->get_record('assignfeedback_ai', array('assignment' => (int)$cm->instance));
        if (!$cfg) {
            return;
        }

        list($before, $after) = self::split((string)$cfg->expectedanswer);
        $expected = trim(implode("\n\n", array_filter(array($before,
            self::build_clarifications_block((int)$mission->projectid, $missionid), $after), 'strlen')));
        if ($expected === trim((string)$cfg->expectedanswer)) {
            return;
        }

        $DB->set_field('assignfeedback_ai', 'expectedanswer', $expected, array('id' => $cfg->id));
        $DB->set_field('assignfeedback_ai', 'timemodified', time(), array('id' => $cfg->id));

        // Le brief du Tuteur IA dérive de ce corrigé : il est remis en file
        // pour que le tuteur connaisse aussi les précisions du client (sans
        // effet si le tuteur n'est pas activé sur ce sprint).
        if ($brief) {
            aichat_bridge::refresh_brief((int)$mission->assigncmid);
        }
    }

    /** @return string[] texte de l'enseignant avant et après le bloc de précisions */
    private static function split(string $expected): array {
        $parts = explode(self::START, $expected, 2);
        $after = isset($parts[1]) ? (explode(self::END, $parts[1], 2)[1] ?? '') : '';
        return array(trim($parts[0]), trim($after));
    }

    /** Grille en vigueur dans le devoir d'une mission, telle que l'enseignant l'a laissée. */
    public static function current_rubric(\stdClass $mission): string {
        global $DB;
        $cm = $DB->get_record('course_modules', array('id' => (int)$mission->assigncmid), 'id, instance');
        $expected = ($cm && $DB->get_manager()->table_exists('assignfeedback_ai'))
            ? $DB->get_field('assignfeedback_ai', 'expectedanswer', array('assignment' => (int)$cm->instance)) : false;
        $rubric = ($expected === false) ? '' : trim(implode("\n\n", array_filter(self::split((string)$expected), 'strlen')));
        return ($rubric !== '') ? $rubric : (string)$mission->rubric;
    }

    /**
     * Construit le bloc « précisions » à partir des tickets répondus et des
     * événements publiés rattachés à cette mission.
     */
    private static function build_clarifications_block(int $projectid, int $missionid): string {
        global $DB;

        $lines = array();

        $tickets = $DB->get_records_select('local_aimissions_ticket',
            'projectid = ? AND missionid = ? AND status = ?',
            array($projectid, $missionid, 'answered'), 'timecreated ASC');
        foreach ($tickets as $t) {
            $a = trim((string)$t->answer);
            if ($a !== '') {
                $lines[] = '- Réponse du client à une question : ' . $a;
            }
        }

        $events = $DB->get_records_select('local_aimissions_event',
            'projectid = ? AND missionid = ? AND applied = 1',
            array($projectid, $missionid), 'timecreated ASC');
        foreach ($events as $ev) {
            $b = trim((string)$ev->body);
            if ($b !== '') {
                $lines[] = '- Nouvelle consigne du client : ' . $b;
            }
        }

        if (empty($lines)) {
            return '';
        }
        // Un texte de l'IA qui reprendrait une marque couperait le bloc.
        return self::START . " (elles précisent la demande ; elles ne changent ni les critères, ni les niveaux, ni la note) :\n"
            . str_replace(array(self::START, self::END), '…', implode("\n", $lines)) . "\n" . self::END;
    }
}

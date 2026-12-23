<?php
namespace local_aimissions;

defined('MOODLE_INTERNAL') || die();

/**
 * Fil d'échanges d'un groupe avec son client : quand il s'ouvre, combien de
 * messages un étudiant peut y écrire, et leur affichage page par page.
 */
class thread {

    /** Messages affichés par page du fil. */
    const PERPAGE = 100;

    /** Limites par défaut, par étudiant (réglages maxpending et maxperday). */
    const DEFAULT_PENDING = 5;
    const DEFAULT_DAY     = 20;

    /**
     * Le fil est-il ouvert aux élèves ? Il l'est à la publication du premier
     * sprint : avant, l'entreprise elle-même est encore une surprise. Un fil
     * commencé reste lisible, même si tous les sprints sont masqués ensuite.
     */
    public static function is_open(int $projectid): bool {
        global $DB;
        return mission_manager::current_mission($projectid) !== null
            || $DB->record_exists(job_handler::TABLE_TICKET, array('projectid' => $projectid));
    }

    /** Limite réglée ; 0 = aucune. */
    public static function limit(string $setting): int {
        $value = get_config('local_aimissions', $setting);
        if ($value === false || $value === '') {
            return ($setting === 'maxpending') ? self::DEFAULT_PENDING : self::DEFAULT_DAY;
        }
        return max(0, (int)$value);
    }

    /**
     * Pourquoi cet étudiant ne peut pas écrire maintenant : message à afficher,
     * ou '' s'il le peut. Sans limite, un flot de messages rendrait le lot trop
     * long pour le modèle, et le client ne répondrait plus à personne.
     */
    public static function blocker(int $projectid, int $userid): string {
        global $DB;
        $max = self::limit('maxpending');
        if ($max > 0 && $DB->count_records(job_handler::TABLE_TICKET,
                array('projectid' => $projectid, 'userid' => $userid, 'status' => 'pending')) >= $max) {
            return get_string('ticket_limit_pending', 'local_aimissions', $max);
        }
        $max = self::limit('maxperday');
        if ($max > 0 && $DB->count_records_select(job_handler::TABLE_TICKET,
                'projectid = ? AND userid = ? AND timecreated > ?',
                array($projectid, $userid, time() - DAYSECS)) >= $max) {
            return get_string('ticket_limit_day', 'local_aimissions', $max);
        }
        return '';
    }

    /**
     * Clôt les messages en attente : le client n'y répondra pas.
     *
     * @return int nombre de messages clos
     */
    public static function close_pending(int $projectid): int {
        global $DB;
        $pending = array('projectid' => $projectid, 'status' => 'pending');
        $count = $DB->count_records(job_handler::TABLE_TICKET, $pending);
        $DB->set_field(job_handler::TABLE_TICKET, 'status', 'closed', $pending);
        return $count;
    }

    /**
     * Une page du fil : messages et communications du client, du plus ancien au
     * plus récent. La page 0 est la plus récente.
     *
     * @param int  $projectid
     * @param int  $page
     * @param bool $drafts montrer aussi les événements pas encore publiés (enseignant)
     * @return array{total:int, page:int, items:array} items : {time, kind (ticket|event), data} ;
     *               ->blame d'un ticket : réaction du client dans la réponse posée sous ce ticket
     */
    public static function page(int $projectid, int $page, bool $drafts): array {
        global $DB;
        $where = array('projectid' => $projectid);
        $total = $DB->count_records(job_handler::TABLE_TICKET, $where);
        $page  = max(0, min($page, (int)ceil($total / self::PERPAGE) - 1));
        $first = max(0, $page * self::PERPAGE - 1); // un message de plus : le premier de la page suivante
        $rows  = array_values($DB->get_records(job_handler::TABLE_TICKET, $where,
            'timecreated DESC, id DESC', '*', $first, self::PERPAGE + ($page > 0 ? 1 : 0)));
        $newer = ($page > 0) ? array_shift($rows) : null;

        // Le client répond sous le dernier message d'un lot ; le message qu'il
        // met en cause peut être plus haut.
        $blame = array();
        foreach ($rows as $t) {
            if ((int)$t->timeanswered > 0 && trim((string)$t->reaction) !== '') {
                $blame[(int)$t->timeanswered] = str_replace(job_handler::TEAM, '', (string)$t->reaction);
            }
        }
        $items = array();
        foreach ($rows as $t) {
            $t->blame = $blame[(int)$t->timeanswered] ?? '';
            $items[] = array('time' => (int)$t->timecreated, 'kind' => 'ticket', 'data' => $t);
        }

        // Événements de la même période : ceux d'avant le premier message vont
        // avec la page la plus ancienne, les derniers avec la plus récente.
        $from = (($page + 1) * self::PERPAGE < $total) ? (int)end($rows)->timecreated : 0;
        $to   = $newer ? (int)$newer->timecreated : PHP_INT_MAX;
        foreach ($DB->get_records(job_handler::TABLE_EVENT, $where + ($drafts ? array() : array('applied' => 1)))
                as $ev) {
            if ((int)$ev->timecreated >= $from && (int)$ev->timecreated < $to) {
                $items[] = array('time' => (int)$ev->timecreated, 'kind' => 'event', 'data' => $ev);
            }
        }
        usort($items, function($a, $b) {
            return ($a['time'] <=> $b['time']) ?: ((int)$a['data']->id <=> (int)$b['data']->id);
        });
        return array('total' => $total, 'page' => $page, 'items' => $items);
    }
}

<?php
namespace local_classhours\task;

defined('MOODLE_INTERNAL') || die();

use local_classhours\access;
use local_classhours\gate;
use local_classhours\gate_collector;
use local_classhours\schedule;

/**
 * Activités surveillées dont la fin est passée : ramasse le travail en cours
 * à la fin de base, puis, une fois le dernier tiers-temps écoulé, ferme
 * l'ouverture définitivement et ramasse le reste.
 *
 * L'activité, elle, est déjà fermée à chaque élève à son heure (voir gate) :
 * cette tâche ne fait que le ramassage, une fois passé le délai laissé aux
 * navigateurs pour envoyer les tests. Un travail en erreur est repris par la
 * tâche collect_supervised, que Moodle relance de plus en plus tard.
 */
class close_supervised extends \core\task\scheduled_task {

    public function get_name() {
        return get_string('task_close_supervised', 'local_classhours');
    }

    public function execute() {
        access::reset_cache();
        schedule::reset_cache();
        // Fin de base : ramassage des élèves sans tiers-temps ; fin du dernier
        // tiers-temps : fermeture définitive et dernier ramassage.
        gate::process_expired(schedule::now(), function(int $cmid, int $closedat) {
            global $DB;
            try {
                $done = gate_collector::collect($cmid, $closedat);
                mtrace('local_classhours : activité ' . $cmid . ' fermée — ' . $done['quiz'] . ' tentative(s) envoyée(s), '
                    . $done['assign'] . ' brouillon(s) remis, ' . $done['failed'] . ' en erreur.');
                $retry = $done['failed'] > 0;
            } catch (\Throwable $e) {
                $DB->force_transaction_rollback();
                mtrace('local_classhours : ramassage de l\'activité ' . $cmid . ' — ' . $e->getMessage());
                $retry = true;
            }
            if ($retry) {
                gate::queue_collection($cmid, $closedat);
            }
        });
    }
}

<?php
namespace local_aifeedback;

defined('MOODLE_INTERNAL') || die();

/**
 * Contrat facultatif d'un job_handler dont les corrections en échec, ou en
 * attente depuis trop longtemps, apparaissent sur la page commune
 * « Corrections IA en échec » (voir \local_aifeedback\failures).
 */
interface stuck_source {

    /**
     * Corrections à signaler, sans contrôle de droits (fait par failures).
     *
     * Champs attendus de chaque ligne :
     *   - id, cmid, courseid, userid ;
     *   - status : 'failed' ou 'pending' ;
     *   - error  : dernier message technique, ou '' ;
     *   - since  : horodatage du dernier changement d'état ;
     *   - graded : vrai si un enseignant a déjà noté ce travail ;
     *   - item   : précision dans l'activité (question d'un test), ou '' ;
     *   - alias  : nom à afficher à la place de celui de l'élève (correction
     *              anonyme), ou '' ;
     *   - url    : \moodle_url du travail.
     *
     * @param int $before   ne renvoyer que les attentes commencées avant cet horodatage
     * @param int $courseid limiter à ce cours (0 = tous)
     * @return \stdClass[]
     */
    public function stuck_rows(int $before, int $courseid = 0): array;

    /** L'utilisateur courant peut-il relancer les corrections de cette activité ? */
    public function can_requeue(\context_module $context): bool;

    /**
     * Relance la correction depuis zéro.
     *
     * @param int $rowid identifiant renvoyé par stuck_rows()
     * @return bool faux si la correction n'a pas pu être remise en file
     */
    public function requeue_stuck(int $rowid): bool;
}

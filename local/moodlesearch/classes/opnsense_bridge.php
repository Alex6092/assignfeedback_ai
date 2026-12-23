<?php
namespace local_moodlesearch;

defined('MOODLE_INTERNAL') || die();

/**
 * Pont OPTIONNEL vers le bloc OPNsense (block_opnsenseaccess) : ouverture d'un
 * site pour la classe quand l'élève clique un résultat, liste noire, mode examen.
 *
 * No-op silencieux si le bloc n'est pas installé (ou trop ancien pour avoir
 * l'API site_request) : MoodleSearch fonctionne alors sans ouverture de site.
 * Aucune erreur du pare-feu ne doit empêcher une recherche.
 */
class opnsense_bridge {

    /** Statut d'un clic quand le pare-feu n'est pas concerné (pas de bloc, pas de classe). */
    const NONE = 'none';

    /** Statut d'un clic pendant un mode examen du pont (= site_request::EXAM). */
    const EXAM = 'exam';

    public static function available(): bool {
        return class_exists('\block_opnsenseaccess\site_request');
    }

    /**
     * L'utilisateur est-il un élève d'une classe gérée par OPNsense ? Sinon
     * (personnel, élève sans classe configurée), un clic ouvre directement le site.
     */
    public static function concerned(int $userid): bool {
        if (!self::available()) {
            return false;
        }
        try {
            $cohortid = \block_opnsenseaccess\manager::get_user_cohort($userid);
            return $cohortid !== null && (bool)\block_opnsenseaccess\manager::get_classmap($cohortid);
        } catch (\Throwable $e) {
            debugging('local_moodlesearch : OPNsense — ' . $e->getMessage(), DEBUG_DEVELOPER);
            return false;
        }
    }

    /**
     * Un mode examen du pont est-il actif pour l'élève ?
     *
     * Toute cohorte de l'élève compte (un élève de deux cohortes passait à
     * travers), et aussi la classe de chacun de ses postes déclarés : c'est
     * elle que le pont filtre. Même règle que exam_mode::user_in_exam() du
     * bloc depuis sa 0.3.1 ; gardée ici pour les versions antérieures, dont
     * site_request::exam_active_for_user() ne regardait que la cohorte d'un
     * élève inscrit dans EXACTEMENT une cohorte. L'avis du bloc compte en plus :
     * il connaît aussi les postes relevés sur le pont au début de l'examen.
     */
    public static function exam_active(int $userid): bool {
        if (!self::available() || !class_exists('\block_opnsenseaccess\exam_mode')) {
            return false;
        }
        try {
            foreach (self::exam_cohortids($userid) as $cohortid) {
                if (\block_opnsenseaccess\exam_mode::get_active($cohortid) !== null) {
                    return true;
                }
            }
            return method_exists('\block_opnsenseaccess\exam_mode', 'user_in_exam')
                && \block_opnsenseaccess\exam_mode::user_in_exam($userid);
        } catch (\Throwable $e) {
            debugging('local_moodlesearch : OPNsense — ' . $e->getMessage(), DEBUG_DEVELOPER);
            return false;
        }
    }

    /**
     * Cohortes dont le mode examen concerne l'élève : les siennes, et celles
     * où ses postes sont déclarés.
     *
     * @return int[]
     */
    private static function exam_cohortids(int $userid): array {
        global $DB;
        $ids = $DB->get_fieldset_select('cohort_members', 'cohortid', 'userid = :userid', array('userid' => $userid));
        $dbman = $DB->get_manager();
        if ($dbman->table_exists('block_opnsenseaccess_macuser')) {
            $ids = array_merge($ids, $DB->get_fieldset_select('block_opnsenseaccess_macuser', 'cohortid',
                'userid = :userid', array('userid' => $userid)));
        }
        return array_values(array_unique(array_filter(array_map('intval', $ids))));
    }

    /** Un mode examen est-il actif pour cette cohorte ? (page des cohortes) */
    public static function exam_active_for_cohort(int $cohortid): bool {
        if (!self::available()) {
            return false;
        }
        try {
            return \block_opnsenseaccess\exam_mode::get_active($cohortid) !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Quels résultats pointent vers un site en liste noire pour la classe de
     * l'élève ? (badge « Bloqué par l'établissement »)
     *
     * @param int      $userid
     * @param string[] $urls
     * @return array url => bool
     */
    public static function blocked(int $userid, array $urls): array {
        $none = array_fill_keys($urls, false);
        if (!self::available() || empty($urls)) {
            return $none;
        }
        try {
            return \block_opnsenseaccess\site_request::blocked_domains_for_user($userid, $urls) + $none;
        } catch (\Throwable $e) {
            debugging('local_moodlesearch : OPNsense — ' . $e->getMessage(), DEBUG_DEVELOPER);
            return $none;
        }
    }

    /**
     * Demande l'ouverture du site pour la classe de l'élève : liste noire,
     * mode examen, ouverture automatique ou demande à l'enseignant, selon la
     * politique du bloc OPNsense. Un site en liste noire n'est JAMAIS ouvert,
     * et le clic n'encombre pas la liste des demandes de l'enseignant (il reste
     * dans le rapport MoodleSearch).
     *
     * Pendant un mode examen, RIEN n'est demandé au pont : la vérification
     * d'exam_active() (toutes les cohortes de l'élève et de ses postes) passe
     * avant, et le refus du bloc est exigé explicitement en plus.
     *
     * @return string statut (\block_opnsenseaccess\site_request::*, ou self::NONE)
     */
    public static function open(int $userid, string $url): string {
        if (!self::available()) {
            return self::NONE;
        }
        if (self::exam_active($userid)) {
            return self::EXAM;
        }
        try {
            $result = \block_opnsenseaccess\site_request::request_for_user($userid, $url,
                get_string('opnsense_reason', 'local_moodlesearch'),
                array('recordblocked' => false, 'checkexam' => true));
            return (string)$result->status;
        } catch (\Throwable $e) {
            debugging('local_moodlesearch : OPNsense — ' . $e->getMessage(), DEBUG_DEVELOPER);
            return 'error';
        }
    }
}

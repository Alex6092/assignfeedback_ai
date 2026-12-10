<?php
namespace assignfeedback_ai;

defined('MOODLE_INTERNAL') || die();

/**
 * Pont vers local_proxmoxvm (VM de cours des élèves), dépendance OPTIONNELLE :
 * sans le plugin, ou s'il lève une erreur, chaque appel renvoie une valeur
 * neutre. Aucune dépendance déclarée dans version.php (assignfeedback_ai
 * fonctionne dès Moodle 4.2, local_proxmoxvm demande 5.2).
 *
 * Compatibilité PHP : 7.2+.
 *
 * @package assignfeedback_ai
 */
class vm_bridge {

    /** Classe publique de local_proxmoxvm utilisée. */
    const API = '\\local_proxmoxvm\\trace\\api';

    /**
     * local_proxmoxvm (version avec la vérification des TP) est-il installé ?
     *
     * @return bool
     */
    public static function available() {
        try {
            return class_exists(self::API) && method_exists(self::API, 'inspect');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Le cours a-t-il activé la vérification des TP (VM de cours + case cochée) ?
     *
     * @param int $courseid
     * @return bool
     */
    public static function enabled_for_course($courseid) {
        if (!self::available()) {
            return false;
        }
        try {
            $api = self::API;
            return (bool)$api::is_enabled((int)$courseid);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Inspecte la VM de cours de l'élève (à appeler depuis une tâche, jamais
     * dans une requête web : la VM peut être démarrée pour l'occasion).
     *
     * @param int    $courseid
     * @param int    $userid
     * @param int    $from      début de la période (timestamp)
     * @param int    $to        fin de la période (timestamp, 0 = maintenant)
     * @param array  $checks    [['id' => libellé, 'cmd' => commande], ...]
     * @param string $initiator ex. « assignfeedback_ai:42 »
     * @return array résultat de local_proxmoxvm (clé 'status' toujours présente)
     */
    public static function inspect($courseid, $userid, $from, $to, array $checks, $initiator) {
        if (!self::available()) {
            return array('status' => 'unavailable', 'message' => '');
        }
        try {
            $api = self::API;
            $result = $api::inspect((int)$courseid, (int)$userid, (int)$from, (int)$to, $checks, true,
                (string)$initiator, 'correction');
            return is_array($result) && isset($result['status'])
                ? $result
                : array('status' => 'error', 'message' => 'invalid result');
        } catch (\Throwable $e) {
            return array('status' => 'error', 'message' => $e->getMessage());
        }
    }

    /**
     * Page des inspections de l'élève (local_proxmoxvm), pour l'enseignant.
     *
     * @param int $courseid
     * @param int $userid
     * @param int $traceid inspection à afficher (0 = la liste)
     * @return \moodle_url|null
     */
    public static function trace_url($courseid, $userid, $traceid = 0) {
        if (!self::available()) {
            return null;
        }
        $params = array('id' => (int)$courseid, 'userid' => (int)$userid);
        if ($traceid > 0) {
            $params['traceid'] = (int)$traceid;
        }
        return new \moodle_url('/local/proxmoxvm/trace.php', $params);
    }
}

<?php
/**
 * MoodleSearch — demande d'ouverture du site d'un clic pour la classe de
 * l'élève (page d'attente de go.php). Répond en JSON.
 *
 * L'appel au pare-feu peut durer plusieurs secondes (reconfiguration
 * d'OPNsense) : c'est pour cela qu'il se fait ici, derrière une page d'attente.
 *
 * @package local_moodlesearch
 */

define('AJAX_SCRIPT', true);

require_once(__DIR__ . '/../../config.php');

use local_moodlesearch\access;
use local_moodlesearch\clicks;
use local_moodlesearch\opnsense_bridge;
use local_moodlesearch\output;

require_login(null, false);
require_sesskey();

$clickid = required_param('clickid', PARAM_INT);
$click = clicks::get($clickid, (int)$USER->id);

header('Content-Type: application/json; charset=utf-8');
if (!$click) {
    echo json_encode(array('status' => 'invalid') + output::click_outcome('invalid'));
    exit;
}

$status = (string)$click->opnstatus;

// Mode examen du pont commencé depuis le clic (page d'attente restée ouverte ou rechargée) :
// aucune demande au pare-feu, et une réponse donnée avant l'examen n'y conduit plus.
if (access::reason((int)$USER->id, false) === access::EXAM) {
    if ($status === '') {
        clicks::set_status($clickid, opnsense_bridge::EXAM);
    }
    echo json_encode(array('status' => opnsense_bridge::EXAM) + output::click_outcome(opnsense_bridge::EXAM));
    exit;
}

// Une seule demande par clic (page d'attente rechargée : même réponse).
if ($status === '') {
    \core_php_time_limit::raise(90);
    // Le pare-feu peut être long : les autres onglets de la personne n'attendent pas.
    \core\session\manager::write_close();
    $status = opnsense_bridge::open((int)$USER->id, (string)$click->url);
    clicks::set_status($clickid, $status);
}
echo json_encode(array('status' => $status) + output::click_outcome($status));

<?php
defined('MOODLE_INTERNAL') || die();

$plugin->version   = 2026122700;
$plugin->requires  = 2023042400; // Moodle 4.2
$plugin->component = 'assignfeedback_ai';
$plugin->maturity  = MATURITY_ALPHA;
$plugin->release   = '2.8.0';      // Commentaire après la date de remise (au choix), attente d'une remise définitive, remises de groupe.
$plugin->dependencies = array(
    // >= 2.4.0 : appels d'outils (agent).
    'local_aifeedback' => 2026122301,
);

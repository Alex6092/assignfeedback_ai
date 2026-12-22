<?php
defined('MOODLE_INTERNAL') || die();

$plugin->version   = 2026122401;
$plugin->requires  = 2023042400; // Moodle 4.2
$plugin->component = 'assignfeedback_ai';
$plugin->maturity  = MATURITY_ALPHA;
$plugin->release   = '2.6.0';      // Notes de l'agent appliquées, après harmonisation de la classe.
$plugin->dependencies = array(
    // >= 2.4.0 : appels d'outils (agent).
    'local_aifeedback' => 2026122301,
);

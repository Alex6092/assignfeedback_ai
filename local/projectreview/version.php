<?php
defined('MOODLE_INTERNAL') || die();

$plugin->component = 'local_projectreview';
$plugin->version   = 2026122501;
$plugin->requires  = 2022112800; // Moodle 4.1.
$plugin->maturity  = MATURITY_BETA;
$plugin->release   = '0.2.2'; // Heures des commits corrigées quand l'horloge du poste était en avance.
$plugin->dependencies = array(
    // >= 2.4.0 : appels d'outils.
    'local_aifeedback'  => 2026122301,
    // >= 2.7.0 : compétences choisies dans EFE.
    'assignfeedback_ai' => 2026122500,
);

<?php
defined('MOODLE_INTERNAL') || die();

$plugin->version   = 2026122200;
$plugin->requires  = 2023042400; // Moodle 4.2
$plugin->component = 'assignfeedback_ai';
$plugin->maturity  = MATURITY_ALPHA;
$plugin->release   = '2.4.0';      // Grille d'évaluation Moodle remplie par l'IA, critère par critère.
$plugin->dependencies = array(
    'local_aifeedback' => 2026111300,
);

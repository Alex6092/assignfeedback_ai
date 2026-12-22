<?php
defined('MOODLE_INTERNAL') || die();

$plugin->component = 'local_projectreview';
$plugin->version   = 2026122300;
$plugin->requires  = 2022112800; // Moodle 4.1.
$plugin->maturity  = MATURITY_BETA;
$plugin->release   = '0.1.0';
$plugin->dependencies = array(
    // >= 2.4.0 : appels d'outils.
    'local_aifeedback'  => 2026122301,
    // >= 2.5.0 : option « agent » du devoir, grille partielle.
    'assignfeedback_ai' => 2026122301,
);

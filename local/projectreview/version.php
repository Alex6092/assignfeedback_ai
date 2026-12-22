<?php
defined('MOODLE_INTERNAL') || die();

$plugin->component = 'local_projectreview';
$plugin->version   = 2026122400;
$plugin->requires  = 2022112800; // Moodle 4.1.
$plugin->maturity  = MATURITY_BETA;
$plugin->release   = '0.2.0';
$plugin->dependencies = array(
    // >= 2.4.0 : appels d'outils.
    'local_aifeedback'  => 2026122301,
    // >= 2.6.0 : notes de l'agent appliquées, après harmonisation.
    'assignfeedback_ai' => 2026122401,
);

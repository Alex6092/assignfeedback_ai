<?php
defined('MOODLE_INTERNAL') || die();

$plugin->version   = 2026122500;
$plugin->requires  = 2023042400; // Moodle 4.2
$plugin->component = 'assignfeedback_ai';
$plugin->maturity  = MATURITY_ALPHA;
$plugin->release   = '2.7.0';      // Compétences prises dans la section EFE du devoir (champ libre retiré).
$plugin->dependencies = array(
    // >= 2.4.0 : appels d'outils (agent).
    'local_aifeedback' => 2026122301,
);

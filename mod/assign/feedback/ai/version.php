<?php
defined('MOODLE_INTERNAL') || die();

$plugin->version   = 2026120701;
$plugin->requires  = 2023042400; // Moodle 4.2
$plugin->component = 'assignfeedback_ai';
$plugin->maturity  = MATURITY_ALPHA;
$plugin->release   = '2.3.0';      // Vérification de la VM de cours (local_proxmoxvm, optionnel).
$plugin->dependencies = array(
    'local_aifeedback' => 2026111300,
);

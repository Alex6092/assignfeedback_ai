<?php
defined('MOODLE_INTERNAL') || die();

$plugin->component = 'local_projectreview';
$plugin->version   = 2026122703;
$plugin->requires  = 2022112800; // Moodle 4.1.
$plugin->maturity  = MATURITY_BETA;
$plugin->release   = '0.5.3'; // Dépôt d'un autre élève signalé, faits vérifiés en cas de doute.
$plugin->dependencies = array(
    // >= 2.4.1 : lecture bornée des fichiers.
    'local_aifeedback'  => 2026122700,
    // >= 2.8.0 : attente d'une remise définitive, remises de groupe.
    'assignfeedback_ai' => 2026122700,
);

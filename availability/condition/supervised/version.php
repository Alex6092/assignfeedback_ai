<?php
defined('MOODLE_INTERNAL') || die();

/**
 * Condition d'accès « Activité surveillée » : l'activité n'est ouverte que
 * lorsque l'enseignant l'ouvre en classe (pour tout le cours, un groupe ou un
 * élève). Les ouvertures, la page de pilotage et le ramassage du travail en
 * cours sont dans local_classhours.
 */
$plugin->component = 'availability_supervised';
$plugin->version   = 2026122700;       // YYYYMMDDXX
$plugin->requires  = 2024042200;       // Moodle 4.4
$plugin->maturity  = MATURITY_ALPHA;
$plugin->release   = '0.2.1';          // Envoi final d'un test accepté à la fin de la séance
$plugin->dependencies = array(
    // Ouvertures (gate), lecture du travail noté (access).
    'local_classhours' => 2026122700,
);

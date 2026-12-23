<?php
defined('MOODLE_INTERNAL') || die();

$plugin->version    = 2026122700;
$plugin->requires   = 2023042400; // Moodle 4.2
$plugin->component  = 'qtype_aishortanswer';
$plugin->maturity   = MATURITY_ALPHA;
$plugin->release    = '0.2.1';      // Note de l'enseignant gardée, score affiché selon les options de relecture
$plugin->dependencies = array(
    // >= 2.0.0 : quiz_grader en handler asynchrone (load balancer).
    'local_aifeedback' => 2026122701,
);

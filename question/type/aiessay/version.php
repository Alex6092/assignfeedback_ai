<?php
defined('MOODLE_INTERNAL') || die();

$plugin->version    = 2026121500;
$plugin->requires   = 2023042400; // Moodle 4.2
$plugin->component  = 'qtype_aiessay';
$plugin->maturity   = MATURITY_ALPHA;
$plugin->release    = '0.3.1';      // Réponses en texte brut affichées et résumées sans perte
$plugin->dependencies = array(
    // >= 2.2.0 : quiz_grader::response_to_text().
    'local_aifeedback' => 2026121500,
);

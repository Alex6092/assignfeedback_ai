<?php
defined('MOODLE_INTERNAL') || die();

$plugin->version   = 2026122201;
$plugin->requires  = 2023042400; // Moodle 4.2
$plugin->component = 'assignfeedback_ai';
$plugin->maturity  = MATURITY_ALPHA;
$plugin->release   = '2.4.1';      // Copies en échec relancées depuis une page commune.
$plugin->dependencies = array(
    // >= 2.3.0 : stuck_source (page « Corrections IA en échec »).
    'local_aifeedback' => 2026122201,
);

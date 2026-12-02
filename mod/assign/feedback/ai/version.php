<?php
defined('MOODLE_INTERNAL') || die();

$plugin->version   = 2026120200;
$plugin->requires  = 2023042400; // Moodle 4.2
$plugin->component = 'assignfeedback_ai';
$plugin->maturity  = MATURITY_ALPHA;
$plugin->release   = '2.2.1';      // Class loading fix for AI feedback in cron.
$plugin->dependencies = array(
    'local_aifeedback' => 2026111300,
);

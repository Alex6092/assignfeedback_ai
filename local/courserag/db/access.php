<?php
defined('MOODLE_INTERNAL') || die();
$capabilities = ['local/courserag:manage' => [
    'captype' => 'write', 'contextlevel' => CONTEXT_COURSE,
    'archetypes' => ['editingteacher' => CAP_ALLOW, 'manager' => CAP_ALLOW],
]];

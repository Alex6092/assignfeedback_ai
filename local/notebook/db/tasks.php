<?php
defined('MOODLE_INTERNAL') || die();
$tasks = [[
    'classname' => '\local_notebook\task\reconcile', 'blocking' => 0,
    'minute' => '*', 'hour' => '*', 'day' => '*', 'month' => '*', 'dayofweek' => '*',
], [
    'classname' => '\local_notebook\task\release', 'blocking' => 0,
    'minute' => 'R', 'hour' => '3', 'day' => '*', 'month' => '*', 'dayofweek' => '*',
]];

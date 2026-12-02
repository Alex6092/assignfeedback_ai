<?php
defined('MOODLE_INTERNAL') || die();
$tasks = [['classname' => '\local_courserag\task\reconcile', 'blocking' => 0,
    'minute' => '*/15', 'hour' => '*', 'day' => '*', 'month' => '*', 'dayofweek' => '*']];
$tasks[] = ['classname' => '\local_courserag\task\poll', 'blocking' => 0,
    'minute' => '*', 'hour' => '*', 'day' => '*', 'month' => '*', 'dayofweek' => '*'];

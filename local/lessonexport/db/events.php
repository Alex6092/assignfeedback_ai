<?php
defined('MOODLE_INTERNAL') || die();

$observers = array(
    array(
        'eventname' => '\\core\\event\\course_deleted',
        'callback'  => '\\local_lessonexport\\course_settings::course_deleted',
    ),
);

<?php
defined('MOODLE_INTERNAL') || die();
$observers = [];
foreach (['\\core\\event\\course_module_created', '\\core\\event\\course_module_updated',
        '\\core\\event\\course_module_deleted', '\\core\\event\\course_section_updated',
        '\\core\\event\\course_updated', '\\core\\event\\course_deleted',
        '\\core\\event\\course_restored', '\\core\\event\\course_reset_ended',
        '\\mod_lesson\\event\\page_created', '\\mod_lesson\\event\\page_updated', '\\mod_lesson\\event\\page_deleted',
        '\\mod_book\\event\\chapter_created', '\\mod_book\\event\\chapter_updated', '\\mod_book\\event\\chapter_deleted'] as $event) {
    $observers[] = ['eventname' => $event, 'callback' => '\\local_courserag\\observer::changed', 'internal' => false];
}

<?php
defined('MOODLE_INTERNAL') || die();

$observers = array(
    // Cours supprimé : ses demandes de génération partent avec lui (les fichiers
    // déposés sont supprimés par Moodle avec le contexte du cours).
    array(
        'eventname' => '\core\event\course_deleted',
        'callback'  => '\local_aiquizgen\observer::course_deleted',
    ),
);

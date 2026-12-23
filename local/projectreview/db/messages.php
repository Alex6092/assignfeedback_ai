<?php
defined('MOODLE_INTERNAL') || die();

/**
 * harmony : rappel à la fin d'une séance surveillée, où en sont les copies et
 * faut-il lancer l'harmonisation. questions : l'agent demande de préciser le barème.
 */
$messageproviders = array(
    'harmony' => array(
        'capability' => 'assignfeedback/ai:generate',
        'defaults'   => array(
            'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED,
        ),
    ),
    'questions' => array(
        'capability' => 'assignfeedback/ai:generate',
        'defaults'   => array(
            'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
        ),
    ),
);

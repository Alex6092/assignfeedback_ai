<?php
defined('MOODLE_INTERNAL') || die();

/**
 * Notifications envoyées aux enseignants : message d'élève signalé par la
 * modération, briefs pédagogiques à relire. Activées par défaut dans les
 * notifications du site (cloche) ; l'envoi par courriel reste au choix de
 * chaque destinataire.
 */
$messageproviders = array(
    'briefreview' => array(
        'capability' => 'local/aichat:configure',
        'defaults'   => array(
            'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED,
        ),
    ),
    'flagged' => array(
        'capability' => 'local/aichat:viewconversations',
        'defaults'   => array(
            'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED,
        ),
    ),
);

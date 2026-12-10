<?php
defined('MOODLE_INTERNAL') || die();

/**
 * Rappels de hooks (Moodle 4.4+ ; ignoré par les versions antérieures).
 *
 * @package assignfeedback_ai
 */
$callbacks = array(
    array(
        // Avertissement aux élèves des devoirs avec vérification de la VM de cours.
        'hook' => \core\hook\output\before_standard_top_of_body_html_generation::class,
        'callback' => '\assignfeedback_ai\hook_callbacks::before_standard_top_of_body_html_generation',
        'priority' => 0,
    ),
);

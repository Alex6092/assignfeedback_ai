<?php
defined('MOODLE_INTERNAL') || die();

$functions = array(
    'local_projectreview_talk' => array(
        'classname'   => 'local_projectreview\\external\\talk',
        'description' => 'Discuss a question about the marking scheme with the agent',
        'type'        => 'write',
        'ajax'        => true,
        'capabilities' => 'mod/assign:grade, assignfeedback/ai:generate',
    ),
    'local_projectreview_answer' => array(
        'classname'   => 'local_projectreview\\external\\answer',
        'description' => 'Answer a question about the marking scheme',
        'type'        => 'write',
        'ajax'        => true,
        'capabilities' => 'mod/assign:grade, assignfeedback/ai:generate',
    ),
);

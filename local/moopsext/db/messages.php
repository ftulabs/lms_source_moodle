<?php
defined('MOODLE_INTERNAL') || die();

$messageproviders = [
    // Sent to the teacher when a course they requested from a template is ready (or failed).
    'clonecompleted' => [
        'defaults' => [
            'popup' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
            'email' => MESSAGE_PERMITTED + MESSAGE_DEFAULT_ENABLED,
        ],
    ],
];

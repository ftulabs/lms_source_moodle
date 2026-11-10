<?php
defined('MOODLE_INTERNAL') || die();

$capabilities = [
    'local/moopsext:use' => [
        'captype'      => 'read',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes'   => [
            'manager' => CAP_ALLOW,
        ],
    ],

    // Held only by the OWUI bot account: it may create courses from templates on behalf
    // of a teacher whose (verified) email it passes in.
    'local/moopsext:createfromtemplate' => [
        'riskbitmask'  => RISK_CONFIG | RISK_PERSONAL,
        'captype'      => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes'   => [],
    ],
];

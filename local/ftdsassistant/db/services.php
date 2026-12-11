<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * External functions (AJAX only, site admins only).
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'local_ftdsassistant_get_state' => [
        'classname' => \local_ftdsassistant\external\get_state::class,
        'description' => 'Current sidebar conversation and link status of the calling admin.',
        'type' => 'read',
        'ajax' => true,
        'loginrequired' => true,
        'readonlysession' => true,
        'capabilities' => 'moodle/site:config',
    ],
    'local_ftdsassistant_send_message' => [
        'classname' => \local_ftdsassistant\external\send_message::class,
        'description' => 'Queue a message for the Open WebUI course assistant.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => true,
        'readonlysession' => true,
        'capabilities' => 'moodle/site:config',
    ],
    'local_ftdsassistant_poll_turn' => [
        'classname' => \local_ftdsassistant\external\poll_turn::class,
        'description' => 'Progress of a queued turn (partial answer, tool status, pending confirmation).',
        'type' => 'read',
        'ajax' => true,
        'loginrequired' => true,
        'readonlysession' => true,
        'capabilities' => 'moodle/site:config',
    ],
    'local_ftdsassistant_answer_confirmation' => [
        'classname' => \local_ftdsassistant\external\answer_confirmation::class,
        'description' => 'Accept or decline a confirmation dialog raised by an Open WebUI tool.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => true,
        'readonlysession' => true,
        'capabilities' => 'moodle/site:config',
    ],
    'local_ftdsassistant_manage_conversations' => [
        'classname' => \local_ftdsassistant\external\manage_conversations::class,
        'description' => 'List, reopen or remove the calling admin\'s sidebar conversations.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => true,
        'readonlysession' => true,
        'capabilities' => 'moodle/site:config',
    ],
    'local_ftdsassistant_new_conversation' => [
        'classname' => \local_ftdsassistant\external\new_conversation::class,
        'description' => 'Close the current sidebar conversation and start a new one.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => true,
        'readonlysession' => true,
        'capabilities' => 'moodle/site:config',
    ],
];

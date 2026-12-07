<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Web service definitions.
 *
 * @package    quizaccess_examlock
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'quizaccess_examlock_heartbeat' => [
        'classname' => \quizaccess_examlock\external\heartbeat::class,
        'description' => 'Student heartbeat: monitoring events, answer checkpoint, supervisor messages.',
        'type' => 'write',
        'ajax' => true,
        'loginrequired' => true,
    ],
    'quizaccess_examlock_get_examples' => [
        'classname' => \quizaccess_examlock\external\get_examples::class,
        'description' => 'Example tests of the CodeRunner questions in an attempt, prepared for in-browser checking.',
        'type' => 'read',
        'ajax' => true,
        'loginrequired' => true,
    ],
];

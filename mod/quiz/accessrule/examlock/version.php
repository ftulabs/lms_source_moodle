<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Exam lock (browser-only exam monitoring) for the quiz module.
 *
 * @package    quizaccess_examlock
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$plugin->component = 'quizaccess_examlock';
$plugin->version   = 2026120200;
$plugin->requires  = 2023042400; // Moodle 4.2 (mod_quiz\local\access_rule_base).
$plugin->maturity  = MATURITY_BETA;
$plugin->release   = '0.2.0';

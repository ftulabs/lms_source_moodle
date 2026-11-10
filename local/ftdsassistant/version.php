<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Admin-only chat sidebar that proxies to the Open WebUI "moodle-course-assistant" agent.
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$plugin->component = 'local_ftdsassistant';
$plugin->version   = 2026102702;
$plugin->requires  = 2024042200; // Moodle 4.4 (hook API).
$plugin->maturity  = MATURITY_BETA;
$plugin->release   = '0.1.1';

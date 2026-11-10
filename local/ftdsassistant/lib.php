<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Navbar toggle (same slot as the messaging/notification icons).
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Render the navbar toggle button for site admins only.
 *
 * @param renderer_base $renderer
 * @return string
 */
function local_ftdsassistant_render_navbar_output(\renderer_base $renderer): string {
    if (!\local_ftdsassistant\hook_callbacks::should_show()) {
        return '';
    }
    return $renderer->render_from_template('local_ftdsassistant/navbar_toggle', [
        'title' => get_string('toggle', 'local_ftdsassistant'),
    ]);
}

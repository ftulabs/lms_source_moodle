<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * CTAS: serves the generated cover of a course that has no uploaded image.
 *
 * @package    theme_almondb
 * @copyright  2026 CTAS, Foreign Trade University
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// The cover is an image, so no debugging output may end up in it.
define('NO_DEBUG_DISPLAY', true);

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/filelib.php');

$id = required_param('id', PARAM_INT);

require_login(null, false);

$course = get_course($id);
if ($course->id == SITEID || !core_course_category::can_view_course_info($course)) {
    send_header_404();
    die();
}

$svg = \theme_almondb\output\ctas_courseimage::svg($course);

// Names and teachers change rarely; an hour of private caching keeps the dashboard fast.
header('Content-Type: image/svg+xml; charset=utf-8');
header('Cache-Control: private, max-age=3600');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; img-src data:; style-src 'unsafe-inline'");
echo $svg;

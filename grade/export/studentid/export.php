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
 * Download the student ID + grades workbook.
 *
 * @package    gradeexport_studentid
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once('../../../config.php');
require_once($CFG->dirroot . '/grade/export/lib.php');
require_once(__DIR__ . '/grade_export_studentid.php');

$id = required_param('id', PARAM_INT); // Course id.
$PAGE->set_url('/grade/export/studentid/export.php', ['id' => $id]);
$course = $DB->get_record('course', ['id' => $id], '*', MUST_EXIST);

require_login($course);
$context = context_course::instance($id);
$groupid = groups_get_course_group($course, true);
require_capability('moodle/grade:export', $context);
require_capability('gradeexport/studentid:view', $context);

if (groups_get_course_groupmode($COURSE) == SEPARATEGROUPS && !has_capability('moodle/site:accessallgroups', $context)) {
    if (!groups_is_member($groupid, $USER->id)) {
        throw new \moodle_exception('cannotaccessgroup', 'grades');
    }
}

$mform = new grade_export_form(null, ['simpleui' => true, 'multipledisplaytypes' => true]);
$formdata = $mform->get_data();
$export = new grade_export_studentid($course, $groupid, $formdata);

\gradeexport_studentid\event\grade_exported::create(['context' => $context])->trigger();
$export->print_grades();

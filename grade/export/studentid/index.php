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
 * Export form for the student ID + grades export.
 *
 * @package    gradeexport_studentid
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once('../../../config.php');
require_once($CFG->dirroot . '/grade/export/lib.php');

$id = required_param('id', PARAM_INT); // Course id.

$PAGE->set_url('/grade/export/studentid/index.php', ['id' => $id]);
$course = $DB->get_record('course', ['id' => $id], '*', MUST_EXIST);

require_login($course);
$context = context_course::instance($id);
require_capability('moodle/grade:export', $context);
require_capability('gradeexport/studentid:view', $context);

$actionbar = new \core_grades\output\export_action_bar($context, null, 'studentid');
print_grade_page_head(
    $COURSE->id,
    'export',
    'studentid',
    get_string('exportto', 'grades') . ' ' . get_string('pluginname', 'gradeexport_studentid'),
    false,
    false,
    true,
    null,
    null,
    null,
    $actionbar
);
export_verify_grades($COURSE->id);

$mform = new grade_export_form(
    new moodle_url('/grade/export/studentid/export.php'),
    ['simpleui' => true, 'multipledisplaytypes' => true]
);

$groupmode = groups_get_course_groupmode($course);
$currentgroup = groups_get_course_group($course, true);
if ($groupmode == SEPARATEGROUPS && !$currentgroup && !has_capability('moodle/site:accessallgroups', $context)) {
    echo $OUTPUT->heading(get_string('notingroup'));
    echo $OUTPUT->footer();
    die;
}

groups_print_course_menu($course, 'index.php?id=' . $id);
echo $OUTPUT->notification(get_string('intro', 'gradeexport_studentid'), 'info');
$mform->display();

echo $OUTPUT->footer();

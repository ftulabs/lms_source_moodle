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

namespace gradeexport_studentid;

/**
 * Tests for the student ID + grades export.
 *
 * @package    gradeexport_studentid
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \grade_export_studentid
 */
final class export_test extends \advanced_testcase {
    public function test_rows_are_id_and_grade_only(): void {
        global $CFG;
        require_once($CFG->dirroot . '/grade/export/studentid/grade_export_studentid.php');
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $withid = $gen->create_and_enrol($course, 'student', ['idnumber' => '0000000001', 'email' => 'a@example.com']);
        $fromemail = $gen->create_and_enrol($course, 'student', ['email' => 'k61.0000000002@ftu.edu.vn']);
        $noid = $gen->create_and_enrol($course, 'student', ['email' => 'guest@example.com']);
        $record = $gen->create_grade_item(['courseid' => $course->id, 'itemname' => 'Final', 'grademax' => 10]);
        $item = \grade_item::fetch(['id' => $record->id]);
        $item->update_final_grade($withid->id, 8.5);
        $item->update_final_grade($fromemail->id, 7);
        grade_regrade_final_grades($course->id);

        $formdata = (object) ['itemids' => [$item->id => 1], 'display' => ['real' => GRADE_DISPLAY_TYPE_REAL],
            'decimals' => 2, 'export_feedback' => 1, 'export_onlyactive' => 1];
        $export = new \grade_export_studentid($course, 0, $formdata);

        $this->assertSame(['Student ID', 'Final (Real)'], $export->get_header());
        $rows = $export->get_rows();
        usort($rows, fn($a, $b) => strcmp($a[0], $b[0]));
        $this->assertSame([
            ['0000000001', '8.50'],
            ['0000000002', '7.00'],
            ['guest@example.com', '-'],
        ], $rows);
    }
}

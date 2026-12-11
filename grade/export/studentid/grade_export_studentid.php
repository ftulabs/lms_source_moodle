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
 * Excel export with one Student ID column followed by the selected grades.
 *
 * @package    gradeexport_studentid
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/grade/export/lib.php');

use local_ftuaccount\student_account;

/**
 * Student ID + grades export.
 */
class grade_export_studentid extends grade_export {
    /** @var string */
    public $plugin = 'studentid';

    /**
     * Constructor.
     *
     * @param stdClass $course
     * @param int $groupid id of selected group, 0 means all
     * @param stdClass $formdata validated data from the grade export form
     */
    public function __construct($course, $groupid, $formdata) {
        parent::__construct($course, $groupid, $formdata);
        // ID and grades only.
        $this->export_feedback = false;
        $this->onlyactive = true;
    }

    /**
     * Header row: Student ID, then one column per grade item and display type.
     *
     * @return string[]
     */
    public function get_header(): array {
        $header = [get_string('studentid', 'gradeexport_studentid')];
        foreach ($this->columns as $gradeitem) {
            foreach ($this->displaytype as $gradedisplayname => $gradedisplayconst) {
                $header[] = $this->format_column_name($gradeitem, false, $gradedisplayname);
            }
        }
        return $header;
    }

    /**
     * Data rows, in the same column order as get_header().
     *
     * @return array[] each row: [studentid, grade, grade, ...]
     */
    public function get_rows(): array {
        $rows = [];
        $gui = new graded_users_iterator($this->course, $this->columns, $this->groupid);
        $gui->require_active_enrolment($this->onlyactive);
        $gui->init();
        while ($userdata = $gui->next_user()) {
            $id = student_account::student_id($userdata->user);
            $row = [$id !== '' ? $id : $userdata->user->email];
            foreach ($userdata->grades as $grade) {
                foreach ($this->displaytype as $gradedisplayconst) {
                    $row[] = $this->format_grade($grade, $gradedisplayconst);
                }
            }
            $rows[] = $row;
        }
        $gui->close();
        return $rows;
    }

    /**
     * Send the workbook and stop.
     */
    public function print_grades() {
        global $CFG;
        require_once($CFG->dirroot . '/lib/excellib.class.php');

        $exporttracking = $this->track_exports();
        \core_form\util::form_download_complete();

        $strgrades = get_string('grades');
        $shortname = format_string($this->course->shortname, true, ['context' => context_course::instance($this->course->id)]);
        $workbook = new MoodleExcelWorkbook('-');
        $workbook->send(clean_filename("$shortname $strgrades.xlsx"));
        $sheet = $workbook->add_worksheet($strgrades);

        foreach ($this->get_header() as $col => $name) {
            $sheet->write_string(0, $col, $name);
        }
        foreach ($this->get_rows() as $r => $row) {
            // Always text: IDs like 2211410041 must not turn into numbers in Excel.
            $sheet->write_string($r + 1, 0, (string) array_shift($row));
            foreach ($row as $c => $value) {
                if (is_numeric($value)) {
                    $sheet->write_number($r + 1, $c + 1, $value);
                } else {
                    $sheet->write_string($r + 1, $c + 1, $value);
                }
            }
        }

        if ($exporttracking) {
            // Same "exported" bookkeeping the stock exports do.
            $geub = new grade_export_update_buffer();
            $gui = new graded_users_iterator($this->course, $this->columns, $this->groupid);
            $gui->require_active_enrolment($this->onlyactive);
            $gui->init();
            while ($userdata = $gui->next_user()) {
                foreach ($userdata->grades as $grade) {
                    $geub->track($grade);
                }
            }
            $gui->close();
            $geub->close();
        }

        $workbook->close();
        exit;
    }
}

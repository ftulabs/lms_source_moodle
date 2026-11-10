<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\requester;
use local_moopsext\local\ws;

/**
 * Preview (dryrun=1) or delete a quiz of a course the teacher teaches. Quizzes with student
 * attempts are refused (graded work must be removed by hand in Moodle). Deleted quizzes go to the
 * course recycle bin when it is enabled, so they can be restored. Questions stay in the bank.
 */
class delete_quiz extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'quizid' => new external_value(PARAM_INT, 'Quiz id (0 if cmid is given)', VALUE_DEFAULT, 0),
            'cmid' => new external_value(PARAM_INT, 'Course module id, the id= in mod/quiz/view.php?id=... (0 if quizid is given)',
                VALUE_DEFAULT, 0),
            'dryrun' => new external_value(PARAM_BOOL, '1 = preview, 0 = delete', VALUE_DEFAULT, true),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'status' => new external_value(PARAM_ALPHA, 'preview | deleted'),
            'quizid' => new external_value(PARAM_INT, 'Quiz id'),
            'name' => new external_value(PARAM_TEXT, 'Quiz name'),
            'course' => new external_value(PARAM_TEXT, 'Course full name'),
            'summary' => new external_value(PARAM_RAW, 'What will be / was deleted'),
        ]);
    }

    public static function execute($requesteremail, $quizid = 0, $cmid = 0, $dryrun = true): array {
        global $DB;
        $p = self::validate_parameters(self::execute_parameters(), compact('requesteremail', 'quizid', 'cmid', 'dryrun'));
        if ($p['cmid']) {
            $cm = get_coursemodule_from_id('quiz', $p['cmid']);
        } else if ($p['quizid']) {
            $quiz = $DB->get_record('quiz', ['id' => $p['quizid']]);
            $cm = $quiz ? get_coursemodule_from_instance('quiz', $quiz->id, $quiz->course) : false;
        } else {
            throw requester::error('Give the quiz id or the quiz link (cmid).');
        }
        if (!$cm) {
            throw requester::error('That quiz does not exist (maybe it was already deleted).');
        }
        [, $course] = ws::teacher_course($p['requesteremail'], (int)$cm->course);
        $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
        $attempts = $DB->count_records('quiz_attempts', ['quiz' => $quiz->id, 'preview' => 0]);
        $slots = $DB->count_records('quiz_slots', ['quizid' => $quiz->id]);
        $section = (string)$DB->get_field('course_sections', 'name', ['id' => $cm->section]);
        if ($attempts) {
            throw requester::error("'{$quiz->name}' already has {$attempts} student attempt(s). Deleting it would delete graded "
                . 'work, so the assistant will not do it; delete it in Moodle yourself if you are sure.');
        }
        $bin = (bool)get_config('tool_recyclebin', 'coursebinenable');
        $summary = sprintf("'%s' (quiz id %d, %d question(s), section '%s') in '%s'%s.", $quiz->name, $quiz->id, $slots,
            $section, $course->fullname, $bin ? '; it goes to the course recycle bin (restorable for 7 days), '
            . 'questions stay in the question bank' : '; questions stay in the question bank');
        if ($p['dryrun']) {
            return ['status' => 'preview', 'quizid' => (int)$quiz->id, 'name' => $quiz->name, 'course' => $course->fullname,
                'summary' => 'Will delete ' . $summary];
        }
        course_delete_module($cm->id);
        rebuild_course_cache($course->id, true);
        return ['status' => 'deleted', 'quizid' => (int)$quiz->id, 'name' => $quiz->name, 'course' => $course->fullname,
            'summary' => 'Deleted ' . $summary];
    }
}

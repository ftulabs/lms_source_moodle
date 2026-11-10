<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\exam_builder;
use local_moopsext\local\grade_sheet;
use local_moopsext\local\question_picker;
use local_moopsext\local\ws;

/**
 * Everything the assistant needs to plan exams and grade sheets for one course: question bank
 * categories with counts, the Midterm/Final exam quizzes, and the grade items.
 */
class course_overview extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'courseid' => new external_value(PARAM_INT, 'Course id'),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        $quiz = new external_single_structure([
            'id' => new external_value(PARAM_INT, 'Quiz id'),
            'name' => new external_value(PARAM_TEXT, 'Quiz name'),
            'questions' => new external_value(PARAM_INT, 'Question slots'),
            'timelimitmin' => new external_value(PARAM_INT, 'Time limit (minutes)'),
            'opens' => new external_value(PARAM_TEXT, 'Open time or empty'),
        ]);
        return new external_single_structure([
            'course' => new external_value(PARAM_TEXT, 'Course full name'),
            'categories' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Question category id'),
                'name' => new external_value(PARAM_TEXT, 'Category name'),
                'shared' => new external_value(PARAM_INT, '1 = shared course-category bank'),
                'multichoice' => new external_value(PARAM_INT, 'Multiple-choice questions'),
                'truefalse' => new external_value(PARAM_INT, 'True/false questions'),
                'coderunner' => new external_value(PARAM_INT, 'Coding (CodeRunner) questions'),
                'coderunnerwithref' => new external_value(PARAM_INT, 'Coding questions with a stored reference answer'),
                'other' => new external_value(PARAM_INT, 'Other question types'),
            ])),
            'midterm' => new external_multiple_structure($quiz, 'Quizzes in the Midterm section'),
            'final' => new external_multiple_structure($quiz, 'Quizzes in the Final section'),
            'gradeitems' => new external_multiple_structure(new external_value(PARAM_TEXT, 'Grade item name (max)')),
        ]);
    }

    public static function execute($requesteremail, $courseid): array {
        $p = self::validate_parameters(self::execute_parameters(), compact('requesteremail', 'courseid'));
        [, $course] = ws::teacher_course($p['requesteremail'], $p['courseid']);
        $quizzes = function(string $kind) use ($course): array {
            try {
                $section = exam_builder::exam_section($course->id, $kind);
            } catch (\moodle_exception $e) {
                return [];
            }
            return array_map(fn($q) => [
                'id' => (int)$q->id, 'name' => $q->name, 'questions' => (int)$q->slots,
                'timelimitmin' => (int)round($q->timelimit / 60),
                'opens' => $q->timeopen ? userdate($q->timeopen, '%d/%m/%Y %H:%M') : '',
            ], exam_builder::section_quizzes($course->id, $section));
        };
        return [
            'course' => $course->fullname,
            'categories' => question_picker::categories($course->id),
            'midterm' => $quizzes('midterm'),
            'final' => $quizzes('final'),
            'gradeitems' => array_values(array_map(fn($i) => "{$i['name']} (/" . format_float($i['max'], 2) . ')',
                grade_sheet::items($course->id))),
        ];
    }
}

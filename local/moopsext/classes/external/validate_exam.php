<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\exam_validator;
use local_moopsext\local\requester;
use local_moopsext\local\ws;

/**
 * Check every question of an exam quiz; coding questions with a stored reference answer are
 * graded on Jobe (reference must score 1.0, an empty stub must not).
 */
class validate_exam extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'quizid' => new external_value(PARAM_INT, 'Quiz id'),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'quiz' => new external_value(PARAM_TEXT, 'Quiz name'),
            'ok' => new external_value(PARAM_INT, 'Questions that pass'),
            'total' => new external_value(PARAM_INT, 'Questions checked'),
            'report' => new external_value(PARAM_RAW, 'One line per question'),
        ]);
    }

    public static function execute($requesteremail, $quizid): array {
        global $DB;
        $p = self::validate_parameters(self::execute_parameters(), compact('requesteremail', 'quizid'));
        $quiz = $DB->get_record('quiz', ['id' => $p['quizid']]);
        if (!$quiz) {
            throw requester::error("Quiz {$p['quizid']} does not exist.");
        }
        ws::teacher_course($p['requesteremail'], (int)$quiz->course);
        \core_php_time_limit::raise(300);
        $r = exam_validator::validate((int)$quiz->id);
        return ['quiz' => $quiz->name, 'ok' => $r['ok'], 'total' => $r['total'], 'report' => implode("\n", $r['lines'])];
    }
}

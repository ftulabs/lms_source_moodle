<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace quizaccess_examlock\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Example tests of the CodeRunner questions in an attempt, for in-browser "Run examples".
 *
 * Only tests marked "use as example" are returned: students already see them in the
 * "For example" table. Hidden tests never leave the server.
 *
 * @package    quizaccess_examlock
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_examples extends external_api {

    /** Marker the browser replaces with the (escaped) student answer. */
    public const ANSWER_TOKEN = '@@EXAMLOCK_STUDENT_ANSWER@@';

    /** CodeRunner prototypes the browser runner reproduces exactly. */
    private const KINDS = [
        'python3_ftds' => 'python',
        'sql_AdventureWorksLT2019' => 'sql',
    ];

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'attemptid' => new external_value(PARAM_INT, 'Quiz attempt id'),
        ]);
    }

    public static function execute(int $attemptid): array {
        global $DB, $USER, $CFG;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $params = self::validate_parameters(self::execute_parameters(), ['attemptid' => $attemptid]);

        $attemptobj = \mod_quiz\quiz_attempt::create($params['attemptid']);
        self::validate_context($attemptobj->get_context());
        if ((int) $attemptobj->get_userid() !== (int) $USER->id) {
            throw new \moodle_exception('notyourattempt', 'quiz');
        }
        $settings = $DB->get_record('quizaccess_examlock', ['quizid' => $attemptobj->get_quizid()]);
        $active = in_array($attemptobj->get_state(), [\mod_quiz\quiz_attempt::IN_PROGRESS, \mod_quiz\quiz_attempt::OVERDUE], true);
        if (!$settings || empty($settings->enabled) || empty($settings->browsercheck) || !$active) {
            return ['questions' => []];
        }

        $questions = [];
        foreach ($attemptobj->get_slots() as $slot) {
            $question = $attemptobj->get_question_attempt($slot)->get_question();
            if (!($question instanceof \qtype_coderunner_question)) {
                continue;
            }
            $kind = self::KINDS[$question->coderunnertype] ?? null;
            if ($kind === null || empty($question->template) && $kind === 'python') {
                continue;
            }
            $examples = [];
            foreach (array_values($question->example_testcases()) as $tc) {
                $examples[] = self::example($question, $kind, $tc);
            }
            if (!$examples) {
                continue;
            }
            $qparams = (array) ($question->parameters ?? []);
            $widths = $qparams['columnwidths'] ?? [];
            $questions[] = [
                'slot' => (int) $slot,
                'kind' => $kind,
                'columnwidths' => json_encode(array_values(array_map('intval', (array) $widths))),
                'timelimit' => min(30, 3 * (int) ($question->cputimelimitsecs ?: 5)),
                'examples' => $examples,
            ];
        }
        return ['questions' => $questions];
    }

    /**
     * Prepare one example test for the browser.
     *
     * @param \qtype_coderunner_question $question
     * @param string $kind python|sql
     * @param \stdClass $tc test case
     * @return array
     */
    private static function example(\qtype_coderunner_question $question, string $kind, \stdClass $tc): array {
        $program = '';
        if ($kind === 'python') {
            // Expand the real template for this test exactly as the grader does, with a marker
            // where the student's answer goes.
            $program = $question->twig_expand($question->template, [
                'STUDENT_ANSWER' => self::ANSWER_TOKEN,
                'ESCAPED_STUDENT_ANSWER' => self::ANSWER_TOKEN,
                'IS_PRECHECK' => '0',
                'ANSWER_LANGUAGE' => 'python3',
                'ATTACHMENTS' => '',
                'TEST' => $tc,
                'TESTCASES' => [$tc],
            ]);
        }
        return [
            'testcode' => (string) $tc->testcode,
            'stdin' => (string) ($tc->stdin ?? ''),
            'extra' => (string) ($tc->extra ?? ''),
            'expected' => (string) $tc->expected,
            'program' => (string) $program,
        ];
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'questions' => new external_multiple_structure(new external_single_structure([
                'slot' => new external_value(PARAM_INT, 'Slot'),
                'kind' => new external_value(PARAM_ALPHA, 'python or sql'),
                'columnwidths' => new external_value(PARAM_RAW, 'JSON list of column widths (SQL)'),
                'timelimit' => new external_value(PARAM_INT, 'Seconds allowed per example in the browser'),
                'examples' => new external_multiple_structure(new external_single_structure([
                    'testcode' => new external_value(PARAM_RAW, 'Test code'),
                    'stdin' => new external_value(PARAM_RAW, 'Standard input'),
                    'extra' => new external_value(PARAM_RAW, 'Extra'),
                    'expected' => new external_value(PARAM_RAW, 'Expected output'),
                    'program' => new external_value(PARAM_RAW, 'Expanded test program (python)'),
                ])),
            ])),
        ]);
    }
}

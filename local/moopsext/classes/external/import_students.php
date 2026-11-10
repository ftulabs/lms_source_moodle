<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\student_import;
use local_moopsext\local\ws;

/**
 * Preview (dryrun=1) or apply a class-list import into a course the teacher teaches: student-id
 * (MSSV) login accounts with the default password, Google accounts converted, everyone enrolled.
 */
class import_students extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'courseid' => new external_value(PARAM_INT, 'Course to enrol the students in'),
            'classcode' => new external_value(PARAM_TEXT, 'Class code printed on the list, e.g. TIN314(2627-HK1)GD2.4',
                VALUE_DEFAULT, ''),
            'students' => new external_multiple_structure(new external_single_structure([
                'mssv' => new external_value(PARAM_RAW_TRIMMED, 'Student id, 10 digits'),
                'lastname' => new external_value(PARAM_TEXT, 'Family + middle name (Họ đệm)', VALUE_DEFAULT, ''),
                'firstname' => new external_value(PARAM_TEXT, 'Given name (Tên)', VALUE_DEFAULT, ''),
                'email' => new external_value(PARAM_RAW_TRIMMED, 'Email as listed', VALUE_DEFAULT, ''),
            ])),
            'dryrun' => new external_value(PARAM_BOOL, '1 = preview, 0 = apply', VALUE_DEFAULT, true),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'status' => new external_value(PARAM_ALPHA, 'preview | done'),
            'course' => new external_value(PARAM_TEXT, 'Course full name'),
            'summary' => new external_value(PARAM_RAW, 'Counts and what they mean'),
            'report' => new external_value(PARAM_RAW, 'One line per student'),
            'warnings' => new external_multiple_structure(new external_value(PARAM_RAW, 'Warning')),
            'created' => new external_value(PARAM_INT, 'New accounts'),
            'converted' => new external_value(PARAM_INT, 'Google accounts converted'),
            'reset' => new external_value(PARAM_INT, 'Accounts whose undelivered password was set to the default'),
            'renamed' => new external_value(PARAM_INT, 'sv<MSSV> accounts renamed to the bare MSSV'),
            'enrolled' => new external_value(PARAM_INT, 'Existing accounts enrolled as they are'),
            'unchanged' => new external_value(PARAM_INT, 'Already enrolled, nothing to do'),
            'skipped' => new external_value(PARAM_INT, 'Not touched (see report)'),
        ]);
    }

    public static function execute($requesteremail, $courseid, $classcode = '', $students = [], $dryrun = true): array {
        $p = self::validate_parameters(self::execute_parameters(),
            compact('requesteremail', 'courseid', 'classcode', 'students', 'dryrun'));
        [, $course] = ws::teacher_course($p['requesteremail'], (int)$p['courseid']);
        $plan = $p['dryrun']
            ? student_import::plan($course, $p['students'], $p['classcode'])
            : student_import::apply($course, $p['students'], $p['classcode']);
        $done = !$p['dryrun'];
        $c = $plan['counts'];
        return [
            'status' => $done ? 'done' : 'preview',
            'course' => $course->fullname,
            'summary' => student_import::summary($plan, $done),
            'report' => student_import::report($plan, $done),
            'warnings' => $plan['warnings'],
            'created' => $c['create'] ?? 0,
            'converted' => $c['convert'] ?? 0,
            'reset' => $c['reset'] ?? 0,
            'renamed' => $c['rename'] ?? 0,
            'enrolled' => $c['enrol'] ?? 0,
            'unchanged' => $c['none'] ?? 0,
            'skipped' => $c['skip'] ?? 0,
        ];
    }
}

<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\course_scope;
use local_moopsext\local\requester;
use local_moopsext\local\ws;

/**
 * Call a course-level Moodle web-service function AS the teacher, limited to courses they teach.
 * Write functions return status=preview until called again with confirm=1.
 */
class call_function extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'courseid' => new external_value(PARAM_INT, 'The teacher\'s course this call is about (0 = site, full-access accounts only)'),
            'function' => new external_value(PARAM_ALPHANUMEXT, 'Moodle web-service function name'),
            'args' => new external_value(PARAM_RAW, 'Arguments as a JSON object'),
            'confirm' => new external_value(PARAM_BOOL, '1 = the teacher confirmed this write', VALUE_DEFAULT, false),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'status' => new external_value(PARAM_ALPHA, 'preview | done'),
            'type' => new external_value(PARAM_ALPHA, 'read | write'),
            'result' => new external_value(PARAM_RAW, 'Result as JSON'),
            'truncated' => new external_value(PARAM_BOOL, 'Result cut at 4 MB'),
        ]);
    }

    public static function execute($requesteremail, $courseid, $function, $args, $confirm = false): array {
        $p = self::validate_parameters(self::execute_parameters(),
            compact('requesteremail', 'courseid', 'function', 'args', 'confirm'));
        $teacher = ws::teacher($p['requesteremail']);
        // Full-access accounts may address the whole site with courseid 0 (or the site id).
        $course = course_scope::full_access($teacher) && in_array((int)$p['courseid'], [0, SITEID], true)
            ? get_site()
            : requester::assert_course_teacher($teacher, (int)$p['courseid']);
        $decoded = $p['args'] === '' ? [] : json_decode($p['args'], true);
        if (!is_array($decoded) || ($decoded && array_is_list($decoded))) {
            throw requester::error('args must be a JSON object, e.g. {"courseid": 74}.');
        }
        return course_scope::call($teacher, $course, $p['function'], $decoded, (bool)$p['confirm']);
    }
}

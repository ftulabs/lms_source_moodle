<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\requester;
use local_moopsext\local\ws;

/**
 * Courses the teacher can manage with the assistant (editing teacher; all courses for admins).
 */
class list_my_courses extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
        ]);
    }

    public static function execute_returns(): external_multiple_structure {
        return new external_multiple_structure(new external_single_structure([
            'id' => new external_value(PARAM_INT, 'Course id'),
            'shortname' => new external_value(PARAM_TEXT, 'Short name'),
            'fullname' => new external_value(PARAM_TEXT, 'Full name'),
            'visible' => new external_value(PARAM_INT, '1 = visible to students'),
            'start' => new external_value(PARAM_TEXT, 'Start date'),
        ]));
    }

    public static function execute($requesteremail): array {
        $p = self::validate_parameters(self::execute_parameters(), compact('requesteremail'));
        $teacher = ws::teacher($p['requesteremail']);
        return array_values(array_map(fn($c) => [
            'id' => (int)$c->id, 'shortname' => $c->shortname, 'fullname' => $c->fullname,
            'visible' => (int)$c->visible, 'start' => $c->startdate ? userdate($c->startdate, '%d/%m/%Y') : '',
        ], requester::teacher_courses($teacher)));
    }
}

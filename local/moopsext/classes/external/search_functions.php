<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\course_scope;
use local_moopsext\local\ws;

/** Find course-level Moodle web-service functions the assistant may call (an exact name returns its full signature). */
class search_functions extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'query' => new external_value(PARAM_RAW_TRIMMED, 'Words (e.g. "quiz attempts review") or an exact function name'),
            'limit' => new external_value(PARAM_INT, 'Max results', VALUE_DEFAULT, 12),
        ]);
    }

    public static function execute_returns(): external_multiple_structure {
        return new external_multiple_structure(new external_single_structure([
            'name' => new external_value(PARAM_RAW, 'Function name'),
            'type' => new external_value(PARAM_ALPHA, 'read | write'),
            'description' => new external_value(PARAM_RAW, 'What it does'),
            'params' => new external_value(PARAM_RAW, 'Parameter signature'),
            'returns' => new external_value(PARAM_RAW, 'Return signature (exact-name lookups only)'),
        ]));
    }

    public static function execute($requesteremail, $query, $limit = 12): array {
        $p = self::validate_parameters(self::execute_parameters(), compact('requesteremail', 'query', 'limit'));
        $teacher = ws::teacher($p['requesteremail']);
        return course_scope::search($p['query'], max(1, min(30, (int)$p['limit'])), course_scope::full_access($teacher));
    }
}

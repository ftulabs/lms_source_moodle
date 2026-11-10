<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\course_content;
use local_moopsext\local\ws;

/**
 * Sections and activities (cmid, type, name, files/questions) of a course the teacher teaches or
 * a template, to pick what to copy and to read cmids from mod/.../view.php?id= links.
 */
class course_contents extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'courseid' => new external_value(PARAM_INT, 'Course id'),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'course' => new external_value(PARAM_TEXT, 'Course full name'),
            'shortname' => new external_value(PARAM_TEXT, 'Course short name'),
            'sections' => new external_multiple_structure(new external_single_structure([
                'section' => new external_value(PARAM_INT, 'Section number'),
                'name' => new external_value(PARAM_TEXT, 'Section name'),
                'visible' => new external_value(PARAM_INT, '1 = visible'),
                'items' => new external_multiple_structure(new external_single_structure([
                    'cmid' => new external_value(PARAM_INT, 'Course module id (the id= in view.php links)'),
                    'modname' => new external_value(PARAM_ALPHANUMEXT, 'resource, folder, page, url, quiz, assign, ...'),
                    'name' => new external_value(PARAM_TEXT, 'Activity name'),
                    'visible' => new external_value(PARAM_INT, '1 = visible'),
                    'detail' => new external_value(PARAM_TEXT, 'Questions / files count'),
                ])),
            ])),
        ]);
    }

    public static function execute($requesteremail, $courseid): array {
        $p = self::validate_parameters(self::execute_parameters(), compact('requesteremail', 'courseid'));
        $teacher = ws::teacher($p['requesteremail']);
        $course = ws::source_course($teacher, (int)$p['courseid']);
        return ['course' => $course->fullname, 'shortname' => $course->shortname,
            'sections' => course_content::outline((int)$course->id)];
    }
}

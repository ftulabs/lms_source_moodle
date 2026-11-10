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
 * Turn files uploaded with upload_file into File resources (or one Folder) in a section of a course
 * the teacher teaches. The section is matched by number or name and created if the name is new.
 */
class add_files extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'draftitemid' => new external_value(PARAM_INT, 'Draft area from upload_file'),
            'section' => new external_value(PARAM_TEXT, 'Section number or name (a new name creates the section)'),
            'foldername' => new external_value(PARAM_TEXT, "'' = one File resource per file; a name = one Folder", VALUE_DEFAULT, ''),
            'visible' => new external_value(PARAM_BOOL, 'Show to students now', VALUE_DEFAULT, true),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'course' => new external_value(PARAM_TEXT, 'Course full name'),
            'section' => new external_value(PARAM_TEXT, 'Section the files went to'),
            'items' => new external_multiple_structure(new external_single_structure([
                'cmid' => new external_value(PARAM_INT, 'New activity cmid'),
                'modname' => new external_value(PARAM_ALPHA, 'resource | folder'),
                'name' => new external_value(PARAM_TEXT, 'Title shown in the course'),
                'files' => new external_value(PARAM_RAW, 'File name(s)'),
                'url' => new external_value(PARAM_RAW, 'Link'),
            ])),
        ]);
    }

    public static function execute($requesteremail, $courseid, $draftitemid, $section, $foldername = '', $visible = true): array {
        $p = self::validate_parameters(self::execute_parameters(),
            compact('requesteremail', 'courseid', 'draftitemid', 'section', 'foldername', 'visible'));
        [, $course] = ws::teacher_course($p['requesteremail'], (int)$p['courseid']);
        $r = course_content::add_files($course, (int)$p['draftitemid'], trim($p['section']), trim($p['foldername']),
            (bool)$p['visible']);
        return ['course' => $course->fullname, 'section' => $r['section'], 'items' => array_map(fn($i) => $i + [
            'url' => (new \moodle_url("/mod/{$i['modname']}/view.php", ['id' => $i['cmid']]))->out(false)], $r['items'])];
    }
}

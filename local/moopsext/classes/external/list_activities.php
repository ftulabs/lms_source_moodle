<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * List all date-bearing activities in a course.
 * Useful for previewing a schedule before shifting or setting a timeline.
 */
class list_activities extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course ID'),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'courseid'   => new external_value(PARAM_INT, 'Course ID'),
            'shortname'  => new external_value(PARAM_TEXT, 'Course short name'),
            'startdate'  => new external_value(PARAM_INT, 'Course start date (unix ts)'),
            'enddate'    => new external_value(PARAM_INT, 'Course end date (unix ts)'),
            'activities' => new external_multiple_structure(
                new external_single_structure([
                    'cmid'        => new external_value(PARAM_INT, 'Course module ID'),
                    'modname'     => new external_value(PARAM_TEXT, 'Module type (quiz, assign, ...)'),
                    'instanceid'  => new external_value(PARAM_INT, 'Instance ID'),
                    'name'        => new external_value(PARAM_TEXT, 'Activity name'),
                    'section'     => new external_value(PARAM_INT, 'Section number'),
                    'timeopen'    => new external_value(PARAM_INT, 'Open/allow date (unix ts, 0 if none)'),
                    'timeclose'   => new external_value(PARAM_INT, 'Close/due date (unix ts, 0 if none)'),
                    'timeopen_iso'  => new external_value(PARAM_TEXT, 'Open date ISO format'),
                    'timeclose_iso' => new external_value(PARAM_TEXT, 'Close date ISO format'),
                ])
            ),
        ]);
    }

    public static function execute($courseid): array {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), ['courseid' => $courseid]);
        $courseid = $params['courseid'];

        self::validate_context(\context_course::instance($courseid));

        $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);

        $activities = [];
        $modinfo = get_fast_modinfo($courseid);

        foreach ($modinfo->get_cms() as $cm) {
            $timeopen = 0;
            $timeclose = 0;

            switch ($cm->modname) {
                case 'quiz':
                    $inst = $DB->get_record('quiz', ['id' => $cm->instance], 'id, timeopen, timeclose');
                    $timeopen = (int)$inst->timeopen;
                    $timeclose = (int)$inst->timeclose;
                    break;
                case 'assign':
                    $inst = $DB->get_record('assign', ['id' => $cm->instance], 'id, allowsubmissionsfromdate, duedate');
                    $timeopen = (int)$inst->allowsubmissionsfromdate;
                    $timeclose = (int)$inst->duedate;
                    break;
                case 'lesson':
                    $inst = $DB->get_record('lesson', ['id' => $cm->instance], 'id, available, deadline');
                    $timeopen = (int)($inst->available ?? 0);
                    $timeclose = (int)($inst->deadline ?? 0);
                    break;
                case 'feedback':
                case 'choice':
                    $inst = $DB->get_record($cm->modname, ['id' => $cm->instance], 'id, timeopen, timeclose');
                    $timeopen = (int)($inst->timeopen ?? 0);
                    $timeclose = (int)($inst->timeclose ?? 0);
                    break;
                default:
                    // Skip activities without dates
                    continue 2;
            }

            $activities[] = [
                'cmid'          => $cm->id,
                'modname'       => $cm->modname,
                'instanceid'    => $cm->instance,
                'name'          => $cm->name,
                'section'       => $cm->sectionnum,
                'timeopen'      => $timeopen,
                'timeclose'     => $timeclose,
                'timeopen_iso'  => $timeopen  ? date('Y-m-d H:i', $timeopen)  : '',
                'timeclose_iso' => $timeclose ? date('Y-m-d H:i', $timeclose) : '',
            ];
        }

        return [
            'courseid'   => $courseid,
            'shortname'  => $course->shortname,
            'startdate'  => (int)$course->startdate,
            'enddate'    => (int)$course->enddate,
            'activities' => $activities,
        ];
    }
}

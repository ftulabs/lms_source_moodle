<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Set an automatic weekly timeline for a course.
 *
 * Distributes activities (quizzes, assignments) across weeks. Modes:
 *   - "section": use section number to compute week (week = sectionnum - 1)
 *   - "order":   order activities as encountered, N per week
 *   - "map":     explicit per-activity week map
 *
 * Each activity is scheduled on a given weekday of its week, with configurable
 * open/close times. Useful for rolling out a course to a new semester.
 */
class set_timeline extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid'  => new external_value(PARAM_INT,  'Course ID'),
            'startdate' => new external_value(PARAM_TEXT, 'First-week start date YYYY-MM-DD'),
            'mode'      => new external_value(PARAM_ALPHA, 'section|order|map', VALUE_DEFAULT, 'section'),
            'openday'   => new external_value(PARAM_INT,  'Weekday to open (0=Mon..6=Sun)', VALUE_DEFAULT, 0),
            'closeday'  => new external_value(PARAM_INT,  'Weekday to close (0=Mon..6=Sun)', VALUE_DEFAULT, 6),
            'opentime'  => new external_value(PARAM_TEXT, 'HH:MM open time', VALUE_DEFAULT, '08:00'),
            'closetime' => new external_value(PARAM_TEXT, 'HH:MM close time', VALUE_DEFAULT, '23:59'),
            'perweek'   => new external_value(PARAM_INT,  'Activities per week (mode=order)', VALUE_DEFAULT, 1),
            'activitymap' => new external_multiple_structure(
                new external_single_structure([
                    'cmid' => new external_value(PARAM_INT, 'Course module ID'),
                    'week' => new external_value(PARAM_INT, 'Week number (1-based)'),
                ]),
                'Activity → week map (mode=map only)',
                VALUE_DEFAULT, []
            ),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'courseid'  => new external_value(PARAM_INT, 'Course ID'),
            'scheduled' => new external_value(PARAM_INT, 'Number of activities scheduled'),
            'schedule'  => new external_multiple_structure(
                new external_single_structure([
                    'cmid'      => new external_value(PARAM_INT,  'Course module ID'),
                    'modname'   => new external_value(PARAM_TEXT, 'Module type'),
                    'name'      => new external_value(PARAM_TEXT, 'Activity name'),
                    'week'      => new external_value(PARAM_INT,  'Assigned week (1-based)'),
                    'timeopen'  => new external_value(PARAM_TEXT, 'Open ISO'),
                    'timeclose' => new external_value(PARAM_TEXT, 'Close ISO'),
                ])
            ),
        ]);
    }

    public static function execute(
        $courseid, $startdate, $mode = 'section', $openday = 0, $closeday = 6,
        $opentime = '08:00', $closetime = '23:59', $perweek = 1, $activitymap = []
    ): array {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid'    => $courseid,
            'startdate'   => $startdate,
            'mode'        => $mode,
            'openday'     => $openday,
            'closeday'    => $closeday,
            'opentime'    => $opentime,
            'closetime'   => $closetime,
            'perweek'     => $perweek,
            'activitymap' => $activitymap,
        ]);

        self::validate_context(\context_course::instance($params['courseid']));
        require_capability('moodle/course:update', \context_course::instance($params['courseid']));

        // Parse start date. Snap to Monday of that week.
        $startts = strtotime($params['startdate']);
        if ($startts === false) {
            throw new \moodle_exception('invaliddate', '', '', $params['startdate']);
        }
        // Snap to Monday 00:00
        $weekday = (int)date('N', $startts); // 1=Mon..7=Sun
        $startts = strtotime('-' . ($weekday - 1) . ' days 00:00', $startts);

        // Parse open/close time HH:MM
        [$oh, $om] = explode(':', $params['opentime']);
        [$ch, $clm] = explode(':', $params['closetime']);

        // Build map: cmid => week
        $cmweek = [];
        $modinfo = get_fast_modinfo($params['courseid']);

        if ($params['mode'] === 'map') {
            foreach ($params['activitymap'] as $m) {
                $cmweek[(int)$m['cmid']] = (int)$m['week'];
            }
        } elseif ($params['mode'] === 'section') {
            foreach ($modinfo->get_cms() as $cm) {
                if (in_array($cm->modname, ['quiz', 'assign', 'lesson', 'feedback', 'choice'])) {
                    $cmweek[$cm->id] = max(1, (int)$cm->sectionnum);
                }
            }
        } else { // order
            $i = 0;
            foreach ($modinfo->get_cms() as $cm) {
                if (in_array($cm->modname, ['quiz', 'assign', 'lesson', 'feedback', 'choice'])) {
                    $cmweek[$cm->id] = intdiv($i, max(1, $params['perweek'])) + 1;
                    $i++;
                }
            }
        }

        $schedule = [];
        foreach ($cmweek as $cmid => $week) {
            $cm = $modinfo->get_cm($cmid);

            // Compute open/close dates for this week
            $weekstart = $startts + ($week - 1) * WEEKSECS;
            $opents  = $weekstart + $params['openday']  * DAYSECS + $oh * HOURSECS + $om  * MINSECS;
            $closets = $weekstart + $params['closeday'] * DAYSECS + $ch * HOURSECS + $clm * MINSECS;

            switch ($cm->modname) {
                case 'quiz':
                    $inst = $DB->get_record('quiz', ['id' => $cm->instance]);
                    $inst->timeopen  = $opents;
                    $inst->timeclose = $closets;
                    $inst->timemodified = time();
                    $DB->update_record('quiz', $inst);
                    break;
                case 'assign':
                    $inst = $DB->get_record('assign', ['id' => $cm->instance]);
                    $inst->allowsubmissionsfromdate = $opents;
                    $inst->duedate                  = $closets;
                    $inst->gradingduedate           = $closets + 7 * DAYSECS;
                    $inst->timemodified             = time();
                    $DB->update_record('assign', $inst);
                    break;
                case 'lesson':
                    $inst = $DB->get_record('lesson', ['id' => $cm->instance]);
                    $inst->available = $opents;
                    $inst->deadline  = $closets;
                    $DB->update_record('lesson', $inst);
                    break;
                case 'feedback':
                case 'choice':
                    $inst = $DB->get_record($cm->modname, ['id' => $cm->instance]);
                    $inst->timeopen  = $opents;
                    $inst->timeclose = $closets;
                    $DB->update_record($cm->modname, $inst);
                    break;
            }

            $schedule[] = [
                'cmid'      => $cm->id,
                'modname'   => $cm->modname,
                'name'      => $cm->name,
                'week'      => $week,
                'timeopen'  => date('Y-m-d H:i', $opents),
                'timeclose' => date('Y-m-d H:i', $closets),
            ];
        }

        rebuild_course_cache($params['courseid'], true);
        purge_all_caches();

        return [
            'courseid'  => $params['courseid'],
            'scheduled' => count($schedule),
            'schedule'  => $schedule,
        ];
    }
}

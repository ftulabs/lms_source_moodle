<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Shift all activity dates (quizzes, assignments, lessons, etc.) in a course
 * by a given number of days. Positive = forward, negative = backward.
 *
 * Also updates the course start date by the same offset.
 */
class shift_dates extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course ID'),
            'days'     => new external_value(PARAM_INT, 'Days to shift (can be negative)'),
            'updatecoursedates' => new external_value(PARAM_INT, 'Also shift course start/end dates', VALUE_DEFAULT, 1),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'courseid'   => new external_value(PARAM_INT, 'Course ID'),
            'shifted'    => new external_value(PARAM_INT, 'Number of activities shifted'),
            'offset_sec' => new external_value(PARAM_INT, 'Offset applied in seconds'),
            'log'        => new external_value(PARAM_RAW,  'Operation log'),
        ]);
    }

    public static function execute($courseid, $days, $updatecoursedates = 1): array {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'days'     => $days,
            'updatecoursedates' => $updatecoursedates,
        ]);

        $courseid = $params['courseid'];
        $offset = $params['days'] * DAYSECS;

        self::validate_context(\context_course::instance($courseid));
        require_capability('moodle/course:update', \context_course::instance($courseid));

        $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        $log = [];
        $log[] = "Shifting course {$courseid} ({$course->shortname}) by {$params['days']} days";

        $shifted = 0;
        $modinfo = get_fast_modinfo($courseid);

        foreach ($modinfo->get_cms() as $cm) {
            switch ($cm->modname) {
                case 'quiz':
                    $inst = $DB->get_record('quiz', ['id' => $cm->instance]);
                    $changed = false;
                    if ($inst->timeopen  > 0) { $inst->timeopen  += $offset; $changed = true; }
                    if ($inst->timeclose > 0) { $inst->timeclose += $offset; $changed = true; }
                    if ($changed) {
                        $inst->timemodified = time();
                        $DB->update_record('quiz', $inst);
                        $shifted++;
                        $log[] = "  quiz:  {$cm->name}";
                    }
                    break;

                case 'assign':
                    $inst = $DB->get_record('assign', ['id' => $cm->instance]);
                    $changed = false;
                    if ($inst->allowsubmissionsfromdate > 0) { $inst->allowsubmissionsfromdate += $offset; $changed = true; }
                    if ($inst->duedate > 0)                  { $inst->duedate += $offset;                  $changed = true; }
                    if ($inst->cutoffdate > 0)               { $inst->cutoffdate += $offset;               $changed = true; }
                    if ($inst->gradingduedate > 0)           { $inst->gradingduedate += $offset;           $changed = true; }
                    if ($changed) {
                        $inst->timemodified = time();
                        $DB->update_record('assign', $inst);
                        $shifted++;
                        $log[] = "  assign: {$cm->name}";
                    }
                    break;

                case 'lesson':
                    $inst = $DB->get_record('lesson', ['id' => $cm->instance]);
                    $changed = false;
                    if (!empty($inst->available)) { $inst->available += $offset; $changed = true; }
                    if (!empty($inst->deadline))  { $inst->deadline  += $offset; $changed = true; }
                    if ($changed) {
                        $DB->update_record('lesson', $inst);
                        $shifted++;
                        $log[] = "  lesson: {$cm->name}";
                    }
                    break;

                case 'feedback':
                case 'choice':
                    $inst = $DB->get_record($cm->modname, ['id' => $cm->instance]);
                    $changed = false;
                    if (!empty($inst->timeopen))  { $inst->timeopen  += $offset; $changed = true; }
                    if (!empty($inst->timeclose)) { $inst->timeclose += $offset; $changed = true; }
                    if ($changed) {
                        $DB->update_record($cm->modname, $inst);
                        $shifted++;
                        $log[] = "  {$cm->modname}: {$cm->name}";
                    }
                    break;
            }
        }

        // Shift calendar events for this course
        $DB->execute(
            "UPDATE {event} SET timestart = timestart + ? WHERE courseid = ? AND timestart > 0",
            [$offset, $courseid]
        );

        // Update course start/end
        if ($params['updatecoursedates']) {
            $updated = false;
            if ($course->startdate > 0) { $course->startdate += $offset; $updated = true; }
            if ($course->enddate   > 0) { $course->enddate   += $offset; $updated = true; }
            if ($updated) {
                $course->timemodified = time();
                $DB->update_record('course', $course);
                $log[] = "Updated course dates";
            }
        }

        // Rebuild course cache so changes take effect
        rebuild_course_cache($courseid, true);
        purge_all_caches();

        $log[] = "Shifted {$shifted} activities";

        return [
            'courseid'   => $courseid,
            'shifted'    => $shifted,
            'offset_sec' => $offset,
            'log'        => implode("\n", $log),
        ];
    }
}

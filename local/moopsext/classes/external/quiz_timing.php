<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/quiz/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\requester;
use local_moopsext\local\ws;

/**
 * Preview (dryrun=1) or change the quiz-wide open time, close time and time limit of a quiz in a course
 * the teacher teaches. -1 = keep the current value, 0 = none. (Per-student / per-group dates are overrides,
 * done with mod_quiz_save_overrides.)
 */
class quiz_timing extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'quizid' => new external_value(PARAM_INT, 'Quiz id (0 if cmid is given)', VALUE_DEFAULT, 0),
            'cmid' => new external_value(PARAM_INT, 'Course module id (mod/quiz/view.php?id=...)', VALUE_DEFAULT, 0),
            'timeopen' => new external_value(PARAM_INT, 'Unix time; -1 keep, 0 no open date', VALUE_DEFAULT, -1),
            'timeclose' => new external_value(PARAM_INT, 'Unix time; -1 keep, 0 no close date', VALUE_DEFAULT, -1),
            'timelimit' => new external_value(PARAM_INT, 'Minutes; -1 keep, 0 no limit', VALUE_DEFAULT, -1),
            'dryrun' => new external_value(PARAM_BOOL, '1 = preview, 0 = apply', VALUE_DEFAULT, true),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'status' => new external_value(PARAM_ALPHA, 'preview | done | unchanged'),
            'quizid' => new external_value(PARAM_INT, 'Quiz id'),
            'name' => new external_value(PARAM_TEXT, 'Quiz name'),
            'course' => new external_value(PARAM_TEXT, 'Course full name'),
            'summary' => new external_value(PARAM_RAW, 'Before → after'),
        ]);
    }

    private static function fmt(int $t): string {
        return $t ? userdate($t, '%d/%m/%Y %H:%M', 'Asia/Ho_Chi_Minh') : 'none';
    }

    public static function execute($requesteremail, $quizid = 0, $cmid = 0, $timeopen = -1, $timeclose = -1,
                                   $timelimit = -1, $dryrun = true): array {
        global $DB;
        $p = self::validate_parameters(self::execute_parameters(),
            compact('requesteremail', 'quizid', 'cmid', 'timeopen', 'timeclose', 'timelimit', 'dryrun'));
        if ($p['cmid']) {
            $cm = get_coursemodule_from_id('quiz', $p['cmid']);
        } else if ($p['quizid']) {
            $q = $DB->get_record('quiz', ['id' => $p['quizid']]);
            $cm = $q ? get_coursemodule_from_instance('quiz', $q->id, $q->course) : false;
        } else {
            throw requester::error('Give the quiz id or the quiz link (cmid).');
        }
        if (!$cm) {
            throw requester::error('That quiz does not exist.');
        }
        [, $course] = ws::teacher_course($p['requesteremail'], (int)$cm->course);
        $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);

        foreach (['timeopen', 'timeclose', 'timelimit'] as $k) {
            if ($p[$k] < -1) {
                throw requester::error("{$k} must be -1 (keep), 0 (none) or a positive value.");
            }
        }
        $new = [
            'timeopen' => $p['timeopen'] === -1 ? (int)$quiz->timeopen : $p['timeopen'],
            'timeclose' => $p['timeclose'] === -1 ? (int)$quiz->timeclose : $p['timeclose'],
            'timelimit' => $p['timelimit'] === -1 ? (int)$quiz->timelimit : $p['timelimit'] * 60,
        ];
        if ($new['timeopen'] && $new['timeclose'] && $new['timeclose'] <= $new['timeopen']) {
            throw requester::error('The close time (' . self::fmt($new['timeclose']) . ') must be after the open time ('
                . self::fmt($new['timeopen']) . '). Nothing was changed.');
        }
        if ($new['timelimit'] > 24 * 3600) {
            throw requester::error('Time limit over 24 hours looks wrong (give minutes). Nothing was changed.');
        }
        $summary = sprintf("'%s' in '%s': open %s → %s; close %s → %s; time limit %s → %s.", $quiz->name,
            $course->fullname, self::fmt((int)$quiz->timeopen), self::fmt($new['timeopen']),
            self::fmt((int)$quiz->timeclose), self::fmt($new['timeclose']),
            $quiz->timelimit ? ($quiz->timelimit / 60) . ' min' : 'none',
            $new['timelimit'] ? ($new['timelimit'] / 60) . ' min' : 'none');
        $out = ['quizid' => (int)$quiz->id, 'name' => $quiz->name, 'course' => $course->fullname];
        if ($new['timeopen'] === (int)$quiz->timeopen && $new['timeclose'] === (int)$quiz->timeclose
                && $new['timelimit'] === (int)$quiz->timelimit) {
            return $out + ['status' => 'unchanged', 'summary' => 'Already set: ' . $summary];
        }
        if ($p['dryrun']) {
            return $out + ['status' => 'preview', 'summary' => 'Will change ' . $summary];
        }
        $DB->update_record('quiz', (object)(['id' => $quiz->id, 'timemodified' => time()] + $new));
        $quiz = $DB->get_record('quiz', ['id' => $quiz->id], '*', MUST_EXIST);
        $quiz->coursemodule = $cm->id;
        quiz_update_events($quiz);
        quiz_update_open_attempts(['quizid' => $quiz->id]);
        rebuild_course_cache($course->id, true);
        error_log("local_moopsext quiz_timing course={$course->id} quiz={$quiz->id} " . json_encode($new));
        return $out + ['status' => 'done', 'summary' => 'Changed ' . $summary];
    }
}

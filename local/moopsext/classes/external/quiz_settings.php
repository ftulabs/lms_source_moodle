<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/quiz/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->dirroot . '/course/lib.php');

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\exam_rules;
use local_moopsext\local\requester;
use local_moopsext\local\ws;

/**
 * Preview (dryrun=1) or change common quiz settings of a quiz in a course the teacher teaches:
 * access password, attempts, Safe Exam Browser (+ quit password), question shuffling, navigation,
 * visibility. Every setting defaults to "keep". When students already have attempts the summary says so.
 */
class quiz_settings extends external_api {

    const KEEP = '__keep__';

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'quizid' => new external_value(PARAM_INT, 'Quiz id (0 if cmid is given)', VALUE_DEFAULT, 0),
            'cmid' => new external_value(PARAM_INT, 'Course module id (mod/quiz/view.php?id=...)', VALUE_DEFAULT, 0),
            'password' => new external_value(PARAM_RAW, 'Access password; "__keep__" keep, "" remove', VALUE_DEFAULT, self::KEEP),
            'attempts' => new external_value(PARAM_INT, 'Attempts allowed; -1 keep, 0 unlimited', VALUE_DEFAULT, -1),
            'seb' => new external_value(PARAM_INT, 'Safe Exam Browser; -1 keep, 0 off, 1 on', VALUE_DEFAULT, -1),
            'quitpassword' => new external_value(PARAM_RAW, 'SEB quit password; "__keep__" keep (new random if SEB is turned on)', VALUE_DEFAULT, self::KEEP),
            'shuffle' => new external_value(PARAM_INT, 'Shuffle question order; -1 keep, 0 off, 1 on', VALUE_DEFAULT, -1),
            'navmethod' => new external_value(PARAM_ALPHA, 'Navigation: "" keep, free, sequential', VALUE_DEFAULT, ''),
            'visible' => new external_value(PARAM_INT, 'Show to students; -1 keep, 0 hide, 1 show', VALUE_DEFAULT, -1),
            'dryrun' => new external_value(PARAM_BOOL, '1 = preview, 0 = apply', VALUE_DEFAULT, true),
            'browserexam' => new external_value(PARAM_INT, 'Browser exam (no install; monitored fullscreen; coding Check runs in the student browser, hidden tests graded at submit); -1 keep, 0 off, 1 on (turns SEB off)', VALUE_DEFAULT, -1),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'status' => new external_value(PARAM_ALPHA, 'preview | done | unchanged'),
            'quizid' => new external_value(PARAM_INT, 'Quiz id'),
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
            'name' => new external_value(PARAM_TEXT, 'Quiz name'),
            'course' => new external_value(PARAM_TEXT, 'Course full name'),
            'summary' => new external_value(PARAM_RAW, 'Before -> after, one change per line'),
        ]);
    }

    public static function execute($requesteremail, $quizid = 0, $cmid = 0, $password = self::KEEP, $attempts = -1,
                                   $seb = -1, $quitpassword = self::KEEP, $shuffle = -1, $navmethod = '',
                                   $visible = -1, $dryrun = true, $browserexam = -1): array {
        global $DB;
        $p = self::validate_parameters(self::execute_parameters(), compact('requesteremail', 'quizid', 'cmid',
            'password', 'attempts', 'seb', 'quitpassword', 'shuffle', 'navmethod', 'visible', 'dryrun', 'browserexam'));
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
        foreach (['attempts', 'seb', 'shuffle', 'visible', 'browserexam'] as $k) {
            if ($p[$k] < -1 || ($k !== 'attempts' && $p[$k] > 1)) {
                throw requester::error("{$k}: use -1 (keep)" . ($k === 'attempts' ? ', 0 (unlimited) or a number.' : ', 0 or 1.'));
            }
        }
        if ($p['attempts'] > 100) {
            throw requester::error('attempts over 100 looks wrong. Nothing was changed.');
        }
        if ($p['seb'] === 1 && $p['browserexam'] === 1) {
            throw requester::error('Choose either Safe Exam Browser or the browser exam, not both.');
        }
        if ($p['navmethod'] !== '' && !in_array($p['navmethod'], ['free', 'sequential'], true)) {
            throw requester::error('navmethod must be free or sequential.');
        }
        if ($p['password'] !== self::KEEP && \core_text::strlen($p['password']) > 255) {
            throw requester::error('Password too long.');
        }

        $sebrec = $DB->get_record('quizaccess_seb_quizsettings', ['quizid' => $quiz->id]);
        $sebon = $sebrec && (int)$sebrec->requiresafeexambrowser > 0;
        $browseron = exam_rules::browser_exam_on((int)$quiz->id);
        $shuffled = (bool)$DB->get_field_sql('SELECT MAX(shufflequestions) FROM {quiz_sections} WHERE quizid = ?', [$quiz->id]);
        $changes = [];
        $quizupd = [];
        if ($p['password'] !== self::KEEP && $p['password'] !== (string)$quiz->password) {
            $changes[] = 'password: ' . ($quiz->password === '' ? 'none' : 'set') . ' -> '
                . ($p['password'] === '' ? 'none' : "'{$p['password']}'");
            $quizupd['password'] = $p['password'];
        }
        if ($p['attempts'] !== -1 && $p['attempts'] !== (int)$quiz->attempts) {
            $fmt = fn($n) => $n ? (string)$n : 'unlimited';
            $changes[] = 'attempts: ' . $fmt((int)$quiz->attempts) . ' -> ' . $fmt($p['attempts']);
            $quizupd['attempts'] = $p['attempts'];
        }
        if ($p['navmethod'] !== '' && $p['navmethod'] !== $quiz->navmethod) {
            $changes[] = "navigation: {$quiz->navmethod} -> {$p['navmethod']}";
            $quizupd['navmethod'] = $p['navmethod'];
        }
        $newquit = $p['quitpassword'] !== self::KEEP ? $p['quitpassword'] : '';
        if ($p['seb'] === 1 && (!$sebon || $newquit !== '')) {
            $changes[] = 'Safe Exam Browser: ' . ($sebon ? 'on' : 'off') . ' -> on'
                . ($newquit !== '' ? " (quit password '{$newquit}')" : ($sebon ? '' : ' (random quit password)'));
        } else if ($p['seb'] === 0 && $sebon) {
            $changes[] = 'Safe Exam Browser: on -> off';
        } else if ($p['seb'] === -1 && $newquit !== '' && $sebon) {
            $changes[] = "SEB quit password -> '{$newquit}'";
        }
        if ($p['browserexam'] !== -1 && (bool)$p['browserexam'] !== $browseron) {
            $changes[] = 'browser exam: ' . ($browseron ? 'on' : 'off') . ' -> ' . ($p['browserexam'] ? 'on' : 'off')
                . ($p['browserexam'] ? ' (all questions on one page' . ($sebon ? '; Safe Exam Browser turned off' : '') . ')' : '');
        }
        if ($p['seb'] === 1 && $browseron && $p['browserexam'] === -1) {
            $changes[] = 'browser exam: on -> off (replaced by Safe Exam Browser)';
        }
        if ($p['shuffle'] !== -1 && (bool)$p['shuffle'] !== $shuffled) {
            $changes[] = 'shuffle questions: ' . ($shuffled ? 'on' : 'off') . ' -> ' . ($p['shuffle'] ? 'on' : 'off');
        }
        if ($p['visible'] !== -1 && (bool)$p['visible'] !== (bool)$cm->visible) {
            $changes[] = 'visible to students: ' . ($cm->visible ? 'yes' : 'no') . ' -> ' . ($p['visible'] ? 'yes' : 'no');
        }
        $out = ['quizid' => (int)$quiz->id, 'cmid' => (int)$cm->id, 'name' => $quiz->name, 'course' => $course->fullname];
        $nattempts = $DB->count_records('quiz_attempts', ['quiz' => $quiz->id, 'preview' => 0]);
        $head = "'{$quiz->name}' in '{$course->fullname}'" . ($nattempts ? " ({$nattempts} student attempts exist)" : '') . ":\n";
        if (!$changes) {
            return $out + ['status' => 'unchanged', 'summary' => $head . 'nothing to change (already set).'];
        }
        $summary = $head . '- ' . implode("\n- ", $changes);
        if ($p['dryrun']) {
            return $out + ['status' => 'preview', 'summary' => $summary];
        }

        if ($quizupd) {
            $DB->update_record('quiz', (object)(['id' => $quiz->id, 'timemodified' => time()] + $quizupd));
        }
        if ($p['seb'] === 1 || ($p['seb'] === -1 && $newquit !== '' && $sebon)) {
            $quit = $newquit !== '' ? $newquit : ($sebrec && $sebrec->quitpassword !== '' ? $sebrec->quitpassword
                : exam_rules::random_password());
            exam_rules::enable_seb((int)$quiz->id, (int)$cm->id, $quit);
        } else if ($p['seb'] === 0 && $sebon) {
            $rec = \quizaccess_seb\seb_quiz_settings::get_record(['quizid' => $quiz->id]);
            $rec->set('requiresafeexambrowser', \quizaccess_seb\settings_provider::USE_SEB_NO);
            $rec->save();
        }
        if ($p['browserexam'] === 1) {
            exam_rules::set_browser_exam((int)$quiz->id, true);
            exam_rules::disable_seb((int)$quiz->id);
        } else if ($p['browserexam'] === 0 || ($p['seb'] === 1 && $browseron)) {
            exam_rules::set_browser_exam((int)$quiz->id, false);
        }
        if ($p['shuffle'] !== -1) {
            $DB->set_field('quiz_sections', 'shufflequestions', $p['shuffle'], ['quizid' => $quiz->id]);
        }
        if ($p['visible'] !== -1) {
            set_coursemodule_visible($cm->id, $p['visible']);
        }
        \cache_helper::purge_by_event('changesinquizaccess');
        rebuild_course_cache($course->id, true);
        // Never write exam passwords to the server log; the teacher's summary above keeps them.
        $logged = array_map(function(string $c): string {
            return preg_match('/^(password|SEB quit password)/', $c) ? preg_replace("/'.*'/s", "'[redacted]'", $c) : $c;
        }, $changes);
        error_log("local_moopsext quiz_settings course={$course->id} quiz={$quiz->id} " . implode(' | ', $logged));
        return $out + ['status' => 'done', 'summary' => $summary];
    }
}

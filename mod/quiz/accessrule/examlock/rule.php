<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Exam lock access rule: browser-only exam monitoring.
 *
 * @package    quizaccess_examlock
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_quiz\form\preflight_check_form;
use mod_quiz\local\access_rule_base;
use mod_quiz\quiz_settings;

/**
 * Shows students they are monitored, logs departures and keeps checkpoints.
 */
class quizaccess_examlock extends access_rule_base {

    /** @var string[] Pages where the student monitor runs. */
    private const MONITORED_PAGES = ['mod-quiz-attempt', 'mod-quiz-summary'];

    public static function make(quiz_settings $quizobj, $timenow, $canignoretimelimits) {
        if (empty($quizobj->get_quiz()->examlockenabled)) {
            return null;
        }
        return new self($quizobj, $timenow);
    }

    public function description() {
        $out = [get_string('studentnotice', 'quizaccess_examlock')];
        if (has_capability('quizaccess/examlock:monitor', $this->quizobj->get_context())) {
            $url = new moodle_url('/mod/quiz/accessrule/examlock/monitor.php', ['cmid' => $this->quizobj->get_cmid()]);
            $out[] = html_writer::link($url, get_string('openroomview', 'quizaccess_examlock'),
                ['class' => 'btn btn-secondary']);
        }
        return $out;
    }

    public function is_preflight_check_required($attemptid) {
        // Ask for acknowledgement only when starting a new attempt.
        return empty($attemptid);
    }

    public function add_preflight_check_form_fields(preflight_check_form $quizform, MoodleQuickForm $mform, $attemptid) {
        $mform->addElement('header', 'examlockheader', get_string('preflightheader', 'quizaccess_examlock'));
        $mform->addElement('static', 'examlockinfo', '', get_string('preflightinfo', 'quizaccess_examlock'));
        $mform->addElement('checkbox', 'examlockagree', '', get_string('preflightagree', 'quizaccess_examlock'));
    }

    public function validate_preflight_check($data, $files, $errors, $attemptid) {
        if (empty($data['examlockagree'])) {
            $errors['examlockagree'] = get_string('preflightrequired', 'quizaccess_examlock');
        }
        return $errors;
    }

    public function setup_attempt_page($page) {
        if (!in_array($page->pagetype, self::MONITORED_PAGES, true)) {
            return;
        }
        $attemptid = optional_param('attempt', 0, PARAM_INT);
        if (!$attemptid) {
            return;
        }
        $page->add_body_class('quizaccess-examlock');
        $page->requires->js_call_amd('quizaccess_examlock/monitor', 'init', [$attemptid]);
        if ($page->pagetype === 'mod-quiz-attempt' && !empty($this->quizobj->get_quiz()->examlockbrowsercheck)) {
            $base = (new moodle_url('/mod/quiz/accessrule/examlock/runner/'))->out(false);
            // Changes whenever the runner files change, so caches never serve a stale mix.
            $dir = __DIR__ . '/runner/';
            $version = substr(sha1(implode(',', array_map(fn($f) => (string) @filemtime($dir . $f),
                ['worker.js', 'examlock_runner.py', 'sqlcli.py']))), 0, 10);
            $page->requires->js_call_amd('quizaccess_examlock/browsercheck', 'init', [$attemptid, $base, $version]);
        }
    }

    public static function add_settings_form_fields(mod_quiz_mod_form $quizform, MoodleQuickForm $mform) {
        $mform->addElement('selectyesno', 'examlockenabled', get_string('enabled', 'quizaccess_examlock'));
        $mform->addHelpButton('examlockenabled', 'enabled', 'quizaccess_examlock');
        $mform->setDefault('examlockenabled', 0);
        $mform->addElement('selectyesno', 'examlockbrowsercheck', get_string('browsercheck', 'quizaccess_examlock'));
        $mform->addHelpButton('examlockbrowsercheck', 'browsercheck', 'quizaccess_examlock');
        $mform->setDefault('examlockbrowsercheck', 0);
        $mform->disabledIf('examlockbrowsercheck', 'examlockenabled', 'eq', 0);
    }

    public static function save_settings($quiz) {
        global $DB;
        if (!property_exists($quiz, 'examlockenabled')) {
            return;
        }
        $existing = $DB->get_record('quizaccess_examlock', ['quizid' => $quiz->id]);
        if (empty($quiz->examlockenabled)) {
            if ($existing) {
                $DB->delete_records('quizaccess_examlock', ['quizid' => $quiz->id]);
            }
            return;
        }
        $record = (object) [
            'quizid' => $quiz->id,
            'enabled' => 1,
            'browsercheck' => empty($quiz->examlockbrowsercheck) ? 0 : 1,
        ];
        if ($existing) {
            $record->id = $existing->id;
            $DB->update_record('quizaccess_examlock', $record);
        } else {
            $DB->insert_record('quizaccess_examlock', $record);
        }
    }

    public static function delete_settings($quiz) {
        global $DB;
        foreach (['quizaccess_examlock', 'quizaccess_examlock_state', 'quizaccess_examlock_event',
                'quizaccess_examlock_ckpt', 'quizaccess_examlock_msg'] as $table) {
            $DB->delete_records($table, ['quizid' => $quiz->id]);
        }
    }

    public static function get_settings_sql($quizid) {
        return [
            'examlock.enabled AS examlockenabled, examlock.browsercheck AS examlockbrowsercheck',
            'LEFT JOIN {quizaccess_examlock} examlock ON examlock.quizid = quiz.id',
            [],
        ];
    }
}

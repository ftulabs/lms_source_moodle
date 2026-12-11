<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace quizaccess_examlock\local;

use stdClass;

/**
 * Storage for monitoring state, events, checkpoints and messages.
 *
 * @package    quizaccess_examlock
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class store {

    /** Event types that mean the student left the exam. */
    public const DEPARTURES = ['hidden', 'blur', 'fullscreen_exit', 'left_page'];

    /** Event types that are suspicious but not departures. */
    public const FLAGS = ['devtools_key', 'devtools_suspect', 'paste_blocked', 'drop_blocked', 'nosignal'];

    /** Informational event types. */
    public const INFO = ['contextmenu', 'nofullscreen', 'fsfailed', 'restore_view', 'checkpoint_too_large', 'jserror', 'submit',
        'focusdebug'];

    /** Seconds without a heartbeat before a student counts as "no signal". */
    public const SIGNAL_TIMEOUT = 30;

    /** Maximum checkpoint size in bytes. */
    public const MAX_CHECKPOINT = 512000;

    /** Maximum events accepted per heartbeat. */
    private const MAX_EVENTS = 200;

    /**
     * Record one heartbeat for an attempt that is still in progress.
     *
     * @param stdClass $attempt quiz_attempts row
     * @param string $eventsjson JSON list of {type, a (ms ago), d (seconds), x (detail)}
     * @param string $checkpoint JSON object of answer fields, or ''
     * @param bool $away whether the student is away right now
     * @param string $reason why they are away
     * @return stdClass updated state row
     */
    public static function record(stdClass $attempt, string $eventsjson, string $checkpoint,
            bool $away, string $reason): stdClass {
        global $DB;
        $now = time();
        $state = self::get_or_create_state($attempt, $now);

        $rows = [];
        if ($state->lastseen && $now - $state->lastseen > self::SIGNAL_TIMEOUT) {
            $rows[] = self::event_row($attempt, 'nosignal', $state->lastseen, $now - $state->lastseen, '', $now);
            $state->flags++;
        }

        $events = json_decode($eventsjson, true);
        $events = is_array($events) ? array_slice($events, 0, self::MAX_EVENTS) : [];
        foreach ($events as $e) {
            if (!is_array($e)) {
                continue;
            }
            $type = clean_param((string) ($e['type'] ?? ''), PARAM_ALPHANUMEXT);
            if (!in_array($type, array_merge(self::DEPARTURES, self::FLAGS, self::INFO), true)) {
                continue;
            }
            $agoseconds = (int) floor(max(0, (int) ($e['a'] ?? 0)) / 1000);
            $start = max((int) $attempt->timestart - 60, $now - $agoseconds);
            $duration = max(0, min(86400, (int) ($e['d'] ?? 0)));
            $detail = \core_text::substr(clean_param((string) ($e['x'] ?? ''), PARAM_TEXT), 0, 250);
            $rows[] = self::event_row($attempt, $type, $start, $duration, $detail, $now);
            if (in_array($type, self::DEPARTURES, true)) {
                $state->departures++;
                $state->awaytotal += $duration;
            } else if (in_array($type, self::FLAGS, true)) {
                $state->flags++;
            }
        }
        if ($rows) {
            $DB->insert_records('quizaccess_examlock_event', $rows);
        }

        if ($checkpoint !== '') {
            self::save_checkpoint($attempt, $state, $checkpoint, $now);
        }

        $reason = $away ? clean_param($reason, PARAM_ALPHANUMEXT) : '';
        $state->awaysince = $away ? ($state->away ? $state->awaysince : $now) : 0;
        $state->away = $away ? 1 : 0;
        $state->awayreason = \core_text::substr($reason, 0, 32);
        $state->lastseen = $now;
        $DB->update_record('quizaccess_examlock_state', $state);
        return $state;
    }

    /**
     * Messages for this student newer than $afterid.
     *
     * @param int $quizid
     * @param int $userid
     * @param int $afterid
     * @return array list of ['id', 'message', 'timecreated']
     */
    public static function messages_for(int $quizid, int $userid, int $afterid): array {
        global $DB;
        $records = $DB->get_records_select('quizaccess_examlock_msg',
            'quizid = :quizid AND id > :afterid AND (userid = 0 OR userid = :userid)',
            ['quizid' => $quizid, 'afterid' => $afterid, 'userid' => $userid],
            'id ASC', 'id, message, timecreated', 0, 20);
        return array_values(array_map(fn($m) => [
            'id' => (int) $m->id,
            'message' => $m->message,
            'timecreated' => (int) $m->timecreated,
        ], $records));
    }

    /**
     * Live room data for the supervisor view.
     *
     * @param stdClass $quiz
     * @param int $cmid
     * @return array
     */
    public static function room(stdClass $quiz, int $cmid): array {
        global $DB;
        $now = time();
        $namesql = \core_user\fields::for_name()->get_sql('u', false, '', '', true)->selects;
        $sql = "SELECT qa.id AS attemptid, qa.userid, qa.state, qa.preview, qa.timestart, qa.timefinish,
                       u.username, u.idnumber $namesql,
                       s.lastseen, s.away, s.awaysince, s.awayreason, s.departures, s.awaytotal, s.flags, s.lastckpt
                  FROM {quiz_attempts} qa
                  JOIN {user} u ON u.id = qa.userid
             LEFT JOIN {quizaccess_examlock_state} s ON s.attemptid = qa.id
                 WHERE qa.quiz = :quizid
                   AND (qa.state IN ('inprogress', 'overdue') OR qa.timefinish > :since)
              ORDER BY u.lastname, u.firstname, qa.id";
        $records = $DB->get_records_sql($sql, ['quizid' => $quiz->id, 'since' => $now - 6 * HOURSECS]);

        $rows = [];
        $counts = ['ok' => 0, 'away' => 0, 'nosignal' => 0, 'submitted' => 0];
        foreach ($records as $r) {
            if (!in_array($r->state, ['inprogress', 'overdue'], true)) {
                $status = 'submitted';
            } else if (empty($r->lastseen) || $now - $r->lastseen > self::SIGNAL_TIMEOUT) {
                $status = 'nosignal';
            } else if (!empty($r->away)) {
                $status = 'away';
            } else {
                $status = 'ok';
            }
            $counts[$status]++;
            $rows[] = [
                'attemptid' => (int) $r->attemptid,
                'userid' => (int) $r->userid,
                'name' => fullname($r),
                'username' => $r->username,
                'idnumber' => (string) $r->idnumber,
                'preview' => (bool) $r->preview,
                'status' => $status,
                'awayreason' => (string) $r->awayreason,
                'awayfor' => ($status === 'away' && $r->awaysince) ? $now - (int) $r->awaysince : 0,
                'lastseenago' => $r->lastseen ? $now - (int) $r->lastseen : -1,
                'departures' => (int) $r->departures,
                'awaytotal' => (int) $r->awaytotal,
                'flags' => (int) $r->flags,
                'lastckptago' => $r->lastckpt ? $now - (int) $r->lastckpt : -1,
                'detailurl' => (new \moodle_url('/mod/quiz/accessrule/examlock/monitor.php',
                    ['cmid' => $cmid, 'attemptid' => $r->attemptid]))->out(false),
            ];
        }
        return ['now' => $now, 'counts' => $counts, 'rows' => $rows];
    }

    /**
     * Load or create the state row for an attempt.
     *
     * @param stdClass $attempt
     * @param int $now
     * @return stdClass
     */
    private static function get_or_create_state(stdClass $attempt, int $now): stdClass {
        global $DB;
        $state = $DB->get_record('quizaccess_examlock_state', ['attemptid' => $attempt->id]);
        if ($state) {
            return $state;
        }
        $state = (object) [
            'attemptid' => $attempt->id, 'quizid' => $attempt->quiz, 'userid' => $attempt->userid,
            'lastseen' => 0, 'away' => 0, 'awaysince' => 0, 'awayreason' => '', 'departures' => 0,
            'awaytotal' => 0, 'flags' => 0, 'lastckpt' => 0, 'ckpthash' => '', 'timecreated' => $now,
        ];
        try {
            $state->id = $DB->insert_record('quizaccess_examlock_state', $state);
        } catch (\dml_write_exception $e) {
            // Two heartbeats raced to create the row; use the one that won.
            $state = $DB->get_record('quizaccess_examlock_state', ['attemptid' => $attempt->id], '*', MUST_EXIST);
        }
        return $state;
    }

    /**
     * Store a checkpoint if it changed since the last one.
     *
     * @param stdClass $attempt
     * @param stdClass $state updated in place
     * @param string $checkpoint
     * @param int $now
     */
    private static function save_checkpoint(stdClass $attempt, stdClass $state, string $checkpoint, int $now): void {
        global $DB;
        if (strlen($checkpoint) > self::MAX_CHECKPOINT) {
            $DB->insert_record('quizaccess_examlock_event', self::event_row($attempt, 'checkpoint_too_large',
                $now, 0, (string) strlen($checkpoint), $now));
            return;
        }
        $decoded = json_decode($checkpoint, true);
        if (!is_array($decoded)) {
            return;
        }
        $hash = sha1($checkpoint);
        if ($hash === $state->ckpthash) {
            return;
        }
        $DB->insert_record('quizaccess_examlock_ckpt', (object) [
            'attemptid' => $attempt->id, 'quizid' => $attempt->quiz, 'userid' => $attempt->userid,
            'data' => $checkpoint, 'hash' => $hash, 'timecreated' => $now,
        ]);
        $state->ckpthash = $hash;
        $state->lastckpt = $now;
    }

    /**
     * Build an event row.
     *
     * @param stdClass $attempt
     * @param string $type
     * @param int $start
     * @param int $duration
     * @param string $detail
     * @param int $now
     * @return stdClass
     */
    private static function event_row(stdClass $attempt, string $type, int $start, int $duration,
            string $detail, int $now): stdClass {
        return (object) [
            'attemptid' => $attempt->id, 'quizid' => $attempt->quiz, 'userid' => $attempt->userid,
            'type' => $type, 'timestart' => $start, 'duration' => $duration, 'detail' => $detail,
            'timecreated' => $now,
        ];
    }
}

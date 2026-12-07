<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace quizaccess_examlock\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use quizaccess_examlock\local\store;

/**
 * Student heartbeat web service.
 *
 * @package    quizaccess_examlock
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class heartbeat extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'attemptid' => new external_value(PARAM_INT, 'Quiz attempt id'),
            'events' => new external_value(PARAM_RAW, 'JSON list of events', VALUE_DEFAULT, '[]'),
            'checkpoint' => new external_value(PARAM_RAW, 'JSON object of answer fields', VALUE_DEFAULT, ''),
            'away' => new external_value(PARAM_INT, '1 if the student is away now', VALUE_DEFAULT, 0),
            'awayreason' => new external_value(PARAM_ALPHANUMEXT, 'Why away', VALUE_DEFAULT, ''),
            'lastmsgid' => new external_value(PARAM_INT, 'Last message id seen', VALUE_DEFAULT, 0),
        ]);
    }

    public static function execute(int $attemptid, string $events = '[]', string $checkpoint = '',
            int $away = 0, string $awayreason = '', int $lastmsgid = 0): array {
        global $DB, $USER;
        $params = self::validate_parameters(self::execute_parameters(), compact(
            'attemptid', 'events', 'checkpoint', 'away', 'awayreason', 'lastmsgid'));

        $attempt = $DB->get_record('quiz_attempts', ['id' => $params['attemptid']], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('quiz', $attempt->quiz, 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        self::validate_context($context);
        if ((int) $attempt->userid !== (int) $USER->id) {
            throw new \moodle_exception('notyourattempt', 'quiz');
        }

        $enabled = $DB->record_exists('quizaccess_examlock', ['quizid' => $attempt->quiz, 'enabled' => 1]);
        $active = $enabled && in_array($attempt->state, ['inprogress', 'overdue'], true);
        $departures = 0;
        if ($active) {
            $state = store::record($attempt, $params['events'], $params['checkpoint'],
                (bool) $params['away'], $params['awayreason']);
            $departures = (int) $state->departures;
        }
        return [
            'active' => $active,
            'servertime' => time(),
            'departures' => $departures,
            'messages' => $enabled ? store::messages_for((int) $attempt->quiz, (int) $USER->id,
                max(0, $params['lastmsgid'])) : [],
        ];
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'active' => new external_value(PARAM_BOOL, 'Monitoring active for this attempt'),
            'servertime' => new external_value(PARAM_INT, 'Server time'),
            'departures' => new external_value(PARAM_INT, 'Departures recorded so far'),
            'messages' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Message id'),
                'message' => new external_value(PARAM_TEXT, 'Message text'),
                'timecreated' => new external_value(PARAM_INT, 'Time sent'),
            ])),
        ]);
    }
}

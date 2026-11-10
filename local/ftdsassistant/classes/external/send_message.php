<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_ftdsassistant\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_ftdsassistant\local\access;
use local_ftdsassistant\local\conversation;
use local_ftdsassistant\local\credentials;
use local_ftdsassistant\local\launcher;

/**
 * Queue a user message and start the background worker.
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class send_message extends external_api {

    /** Max characters per message. */
    private const MAXLEN = 4000;

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'message' => new external_value(PARAM_RAW, 'Plain-text message for the assistant'),
        ]);
    }

    /**
     * Execute.
     *
     * @param string $message
     * @return array
     */
    public static function execute(string $message): array {
        global $DB, $USER;
        ['message' => $message] = self::validate_parameters(self::execute_parameters(), ['message' => $message]);
        access::require_admin();
        $c = 'local_ftdsassistant';

        $message = trim(clean_param($message, PARAM_RAW));
        if ($message === '') {
            return ['turnid' => 0, 'error' => get_string('emptymessage', $c)];
        }
        if (\core_text::strlen($message) > self::MAXLEN) {
            return ['turnid' => 0, 'error' => get_string('messagetoolong', $c, self::MAXLEN)];
        }
        if (conversation::active_turn((int)$USER->id)) {
            return ['turnid' => 0, 'error' => get_string('busy', $c)];
        }
        $cred = credentials::check($USER);
        if (!$cred['ok']) {
            return ['turnid' => 0, 'error' => $cred['message']];
        }

        $conv = conversation::current((int)$USER->id, true);
        $now = time();
        $turnid = $DB->insert_record(conversation::T_TURN, (object)[
            'convid' => $conv->id, 'userid' => $USER->id, 'prompt' => $message, 'response' => '',
            'status' => 'queued', 'statustext' => get_string('connecting', $c),
            'timecreated' => $now, 'timemodified' => $now,
        ]);
        if (!launcher::spawn((int)$turnid)) {
            $DB->update_record(conversation::T_TURN, (object)['id' => $turnid, 'status' => 'error',
                'errormsg' => get_string('err_spawn', $c), 'timemodified' => time()]);
            return ['turnid' => (int)$turnid, 'error' => get_string('err_spawn', $c)];
        }
        return ['turnid' => (int)$turnid, 'error' => ''];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'turnid' => new external_value(PARAM_INT, 'Queued turn id (0 if refused)'),
            'error' => new external_value(PARAM_TEXT, 'Why the message was refused'),
        ]);
    }
}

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
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_ftdsassistant\local\access;
use local_ftdsassistant\local\conversation;

/**
 * List the calling admin's sidebar conversations, reopen one, or remove one from the sidebar.
 *
 * Removing only hides it here (closed = 2): the chat stays in the admin's Open WebUI history.
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class manage_conversations extends external_api {

    /** Conversations listed. */
    private const LIMIT = 40;

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'action' => new external_value(PARAM_ALPHA, 'list, open or delete'),
            'convid' => new external_value(PARAM_INT, 'Conversation for open/delete', VALUE_DEFAULT, 0),
        ]);
    }

    /**
     * Execute.
     *
     * @param string $action
     * @param int $convid
     * @return array
     */
    public static function execute(string $action, int $convid = 0): array {
        global $DB, $USER;
        ['action' => $action, 'convid' => $convid] = self::validate_parameters(self::execute_parameters(),
            ['action' => $action, 'convid' => $convid]);
        access::require_admin();
        $userid = (int)$USER->id;
        $c = 'local_ftdsassistant';

        if ($action === 'open' || $action === 'delete') {
            $conv = $DB->get_record(conversation::T_CONV, ['id' => $convid, 'userid' => $userid]);
            if (!$conv || (int)$conv->closed === 2) {
                return self::result(false, get_string('err_noconv', $c));
            }
            if (conversation::active_turn($userid)) {
                return self::result(false, get_string('busy', $c));
            }
            if ($action === 'open') {
                conversation::close_all($userid);
                $DB->set_field(conversation::T_CONV, 'closed', 0, ['id' => $conv->id]);
            } else {
                $DB->set_field(conversation::T_CONV, 'closed', 2, ['id' => $conv->id]);
            }
        } else if ($action !== 'list') {
            throw new \invalid_parameter_exception('action');
        }
        return self::result(true, '');
    }

    /**
     * Current list plus status.
     *
     * @param bool $ok
     * @param string $error
     * @return array
     */
    private static function result(bool $ok, string $error): array {
        global $DB, $USER;
        $base = rtrim(trim((string)get_config('local_ftdsassistant', 'owuipublicurl')), '/');
        $sql = "SELECT c.id, c.owuichatid, c.closed, c.timemodified,
                       (SELECT COUNT(1) FROM {" . conversation::T_TURN . "} t WHERE t.convid = c.id) AS turns
                  FROM {" . conversation::T_CONV . "} c
                 WHERE c.userid = ? AND c.closed < 2
              ORDER BY c.timemodified DESC, c.id DESC";
        $list = [];
        foreach ($DB->get_records_sql($sql, [$USER->id], 0, self::LIMIT) as $r) {
            if ((int)$r->turns === 0 && (int)$r->closed !== 0) {
                continue;
            }
            $first = $DB->get_records(conversation::T_TURN, ['convid' => $r->id], 'id ASC', 'id, prompt', 0, 1);
            $title = $first ? trim(preg_replace('/\s+/u', ' ', (string)reset($first)->prompt)) : '';
            $list[] = [
                'id' => (int)$r->id,
                'title' => \core_text::substr($title, 0, 90),
                'turns' => (int)$r->turns,
                'current' => (int)$r->closed === 0,
                'when' => userdate((int)$r->timemodified, get_string('strftimedatetimeshort', 'langconfig')),
                'owuiurl' => ($base !== '' && $r->owuichatid) ? $base . '/c/' . rawurlencode($r->owuichatid) : '',
            ];
        }
        return ['ok' => $ok, 'error' => $error, 'conversations' => $list];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'ok' => new external_value(PARAM_BOOL, 'Done'),
            'error' => new external_value(PARAM_TEXT, 'Why not'),
            'conversations' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Conversation id'),
                'title' => new external_value(PARAM_TEXT, 'First message, shortened'),
                'turns' => new external_value(PARAM_INT, 'Messages sent'),
                'current' => new external_value(PARAM_BOOL, 'Open in the sidebar now'),
                'when' => new external_value(PARAM_TEXT, 'Last activity'),
                'owuiurl' => new external_value(PARAM_URL, 'Same chat in Open WebUI (empty if unknown)'),
            ])),
        ]);
    }
}

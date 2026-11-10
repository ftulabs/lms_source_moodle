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

/**
 * Start a new conversation (the next message opens a new OWUI chat).
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class new_conversation extends external_api {

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([]);
    }

    /**
     * Execute.
     *
     * @return array
     */
    public static function execute(): array {
        global $USER;
        access::require_admin();
        if (conversation::active_turn((int)$USER->id)) {
            return ['ok' => false, 'error' => get_string('busy', 'local_ftdsassistant')];
        }
        conversation::close_all((int)$USER->id);
        return ['ok' => true, 'error' => ''];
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
        ]);
    }
}

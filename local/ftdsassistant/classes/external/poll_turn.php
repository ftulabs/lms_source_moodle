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
 * Progress of a turn.
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class poll_turn extends external_api {

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'turnid' => new external_value(PARAM_INT, 'Turn id'),
        ]);
    }

    /**
     * Execute.
     *
     * @param int $turnid
     * @return array
     */
    public static function execute(int $turnid): array {
        ['turnid' => $turnid] = self::validate_parameters(self::execute_parameters(), ['turnid' => $turnid]);
        access::require_admin();
        $turn = conversation::expire_if_stale(access::own_turn($turnid));
        return conversation::export_turn($turn);
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return conversation::turn_structure();
    }
}

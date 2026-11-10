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
 * Answer a tool confirmation dialog (relayed to OWUI by the worker).
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class answer_confirmation extends external_api {

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'turnid' => new external_value(PARAM_INT, 'Turn id'),
            'accept' => new external_value(PARAM_BOOL, 'true = Confirm, false = Cancel'),
        ]);
    }

    /**
     * Execute.
     *
     * @param int $turnid
     * @param bool $accept
     * @return array
     */
    public static function execute(int $turnid, bool $accept): array {
        global $DB;
        $p = self::validate_parameters(self::execute_parameters(), ['turnid' => $turnid, 'accept' => $accept]);
        access::require_admin();
        $turn = access::own_turn($p['turnid']);
        // Only the first answer to a pending dialog counts.
        $ok = $turn->status === 'confirm' && $turn->confirmanswer === null;
        if ($ok) {
            $DB->execute('UPDATE {' . conversation::T_TURN . '} SET confirmanswer = ? WHERE id = ? AND status = ?
                AND confirmanswer IS NULL', [$p['accept'] ? 1 : 0, $turn->id, 'confirm']);
        }
        return ['ok' => $ok];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'ok' => new external_value(PARAM_BOOL, 'Answer recorded'),
        ]);
    }
}

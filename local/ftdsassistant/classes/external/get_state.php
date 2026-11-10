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
use local_ftdsassistant\local\credentials;

/**
 * Conversation + link status for the drawer.
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_state extends external_api {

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
        // Cheap local check only (no OWUI round trip on every drawer open); send_message verifies with OWUI.
        $linked = credentials::get_token((int)$USER->id) !== '';
        $notice = $linked ? '' : get_string('err_notlinked', 'local_ftdsassistant', s($USER->email));
        $turns = [];
        $active = 0;
        if ($conv = conversation::current((int)$USER->id, false)) {
            foreach (conversation::turns((int)$conv->id) as $t) {
                $turns[] = conversation::export_turn($t);
                if (in_array($t->status, conversation::ACTIVE, true)) {
                    $active = (int)$t->id;
                }
            }
        }
        return ['linked' => $linked, 'notice' => $notice, 'activeturnid' => $active, 'turns' => $turns];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'linked' => new external_value(PARAM_BOOL, 'A credential is stored for this admin'),
            'notice' => new external_value(PARAM_TEXT, 'Why the assistant cannot be used, if so'),
            'activeturnid' => new external_value(PARAM_INT, 'Turn still in progress (0 = none)'),
            'turns' => new external_multiple_structure(conversation::turn_structure()),
        ]);
    }
}

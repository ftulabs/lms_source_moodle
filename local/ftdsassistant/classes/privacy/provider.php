<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_ftdsassistant\privacy;

use core_privacy\local\metadata\collection;

/**
 * Privacy metadata (admin-only tool).
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements \core_privacy\local\metadata\provider {

    /**
     * Describe stored/exported data.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('local_ftdsassistant_turn', [
            'prompt' => 'privacy:metadata:local_ftdsassistant_turn:prompt',
            'response' => 'privacy:metadata:local_ftdsassistant_turn:response',
        ], 'privacy:metadata:local_ftdsassistant_turn');
        $collection->add_external_location_link('owui', [
            'prompt' => 'privacy:metadata:owui:prompt',
        ], 'privacy:metadata:owui');
        return $collection;
    }
}

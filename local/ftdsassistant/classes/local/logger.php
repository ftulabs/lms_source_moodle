<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_ftdsassistant\local;

/**
 * Optional debug log (no credentials, no message content).
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class logger {

    /**
     * Append one line when the debuglog setting is on.
     *
     * @param string $line
     */
    public static function log(string $line): void {
        if (!get_config('local_ftdsassistant', 'debuglog')) {
            return;
        }
        $dir = make_temp_directory('local_ftdsassistant');
        @file_put_contents($dir . '/worker.log', date('c') . ' [' . getmypid() . '] ' . $line . "\n", FILE_APPEND);
    }
}

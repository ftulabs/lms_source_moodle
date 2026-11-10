<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_ftdsassistant\local;

/**
 * Starts the detached CLI worker for a turn.
 *
 * A worker (not the AJAX request) talks to OWUI because a turn can last
 * minutes (tool calls + waiting for a human confirmation) while Cloudflare
 * cuts browser requests at ~100 s. The browser only makes short polls.
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class launcher {

    /**
     * Spawn the worker in the background.
     *
     * @param int $turnid
     * @return bool true when the process was started
     */
    public static function spawn(int $turnid): bool {
        global $CFG;
        $php = trim((string)get_config('local_ftdsassistant', 'phpcli'));
        if ($php === '') {
            $php = !empty($CFG->pathtophp) ? $CFG->pathtophp : '/usr/bin/php';
        }
        if (!is_executable($php)) {
            logger::log("spawn: php cli not executable: $php");
            return false;
        }
        $script = $CFG->dirroot . '/local/ftdsassistant/cli/run_turn.php';
        $cmd = 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($script) . ' --turnid=' . $turnid
            . ' > /dev/null 2>&1 < /dev/null &';
        $out = [];
        $rc = 0;
        exec($cmd, $out, $rc);
        logger::log("spawn: turn=$turnid rc=$rc");
        return $rc === 0;
    }
}

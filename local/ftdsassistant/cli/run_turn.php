<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Background worker for one sidebar turn (spawned by the send_message external function).
 *
 * Usage: sudo -u www-data php local/ftdsassistant/cli/run_turn.php --turnid=123
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options] = cli_get_params(['turnid' => 0, 'help' => false], ['h' => 'help']);
if ($options['help'] || empty($options['turnid'])) {
    cli_writeln('Usage: php local/ftdsassistant/cli/run_turn.php --turnid=ID');
    exit(empty($options['help']) ? 1 : 0);
}

\core_php_time_limit::raise(900);
\local_ftdsassistant\local\turn_runner::run((int)$options['turnid'], true);
exit(0);

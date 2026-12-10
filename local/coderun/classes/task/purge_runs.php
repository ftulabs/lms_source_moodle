<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace local_coderun\task;

/**
 * Deletes run records older than the retention period.
 *
 * @package    local_coderun
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class purge_runs extends \core\task\scheduled_task {

    /**
     * Name shown in the task list.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('taskpurgeruns', 'local_coderun');
    }

    /**
     * Deletes the old records.
     */
    public function execute(): void {
        global $DB;
        $days = max(1, (int) get_config('local_coderun', 'keepdays'));
        $DB->delete_records_select('local_coderun_run', 'timecreated < ?', [time() - $days * DAYSECS]);
    }
}

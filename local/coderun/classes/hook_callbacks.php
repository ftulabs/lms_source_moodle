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

namespace local_coderun;

use core\hook\output\before_footer_html_generation;

/**
 * Adds the Run panel to the quiz attempt page.
 *
 * @package    local_coderun
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class hook_callbacks {

    /**
     * Loads the panel script when a student is working on an attempt. The script finds the
     * CodeRunner questions on the page itself.
     *
     * @param before_footer_html_generation $hook
     */
    public static function before_footer(before_footer_html_generation $hook): void {
        global $PAGE;
        if ($PAGE->pagetype !== 'mod-quiz-attempt' || !get_config('local_coderun', 'enabled')) {
            return;
        }
        $attemptid = optional_param('attempt', 0, PARAM_INT);
        if ($attemptid) {
            $PAGE->requires->js_call_amd('local_coderun/panel', 'init', [$attemptid]);
        }
    }
}

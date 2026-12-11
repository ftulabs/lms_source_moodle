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

namespace local_ftuaccount;

/**
 * Event observers.
 *
 * @package    local_ftuaccount
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class observer {
    /**
     * On a Google login by a student, give the account a student-ID username and password.
     *
     * Runs on every login but only acts while the account is still oauth2, so each student is
     * converted once: brand-new accounts on their first login, existing ones on their next.
     *
     * @param \core\event\user_loggedin $event
     */
    public static function user_loggedin(\core\event\user_loggedin $event): void {
        global $DB, $USER;

        $user = $DB->get_record('user', ['id' => $event->objectid]);
        if (!$user || $user->auth !== 'oauth2') {
            return;
        }
        $password = student_account::convert($user);
        if ($password === null) {
            return;
        }

        $user = $DB->get_record('user', ['id' => $user->id], '*', MUST_EXIST);
        if ((int) $USER->id === (int) $user->id) {
            // Keep the live session in step with the record.
            $USER->auth = $user->auth;
            $USER->username = $user->username;
            $USER->idnumber = $user->idnumber;
        }
        student_account::notify($user, $password);
    }
}

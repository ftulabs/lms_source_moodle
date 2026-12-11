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

use core_user;
use stdClass;

/**
 * Turns a Google (oauth2) FTU student account into a student-ID login.
 *
 * Student mailboxes look like k61.0000000001@ftu.edu.vn (cohort prefix optional), so the
 * digits after the last dot are the student ID. Staff mailboxes (cucntt@, lan.lp@, ...)
 * have no such ID and are left alone.
 *
 * The account keeps its Google linked login, so "Sign in with Google" keeps working; it just
 * also gets a local username/password so the student can log in without Google's phone check.
 *
 * @package    local_ftuaccount
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class student_account {
    /** Local part of a student mailbox: optional "k61." style prefix, then the numeric ID. */
    const STUDENT_LOCALPART = '/^(?:[a-z0-9]+\.)?(\d{8,})$/';

    /**
     * Student ID encoded in an FTU student email, or null for any other address.
     *
     * @param string $email
     * @return string|null
     */
    public static function student_id_from_email(string $email): ?string {
        $domain = trim(\core_text::strtolower((string) get_config('local_ftuaccount', 'domain')));
        $email = trim(\core_text::strtolower($email));
        $at = strrpos($email, '@');
        if ($domain === '' || $at === false || substr($email, $at + 1) !== $domain) {
            return null;
        }
        if (!preg_match(self::STUDENT_LOCALPART, substr($email, 0, $at), $m)) {
            return null;
        }
        return $m[1];
    }

    /**
     * Student ID for an exported user: the idnumber if set, else the one in their email.
     *
     * @param stdClass $user needs idnumber and email
     * @return string empty if neither gives one
     */
    public static function student_id(stdClass $user): string {
        if (trim((string) ($user->idnumber ?? '')) !== '') {
            return trim($user->idnumber);
        }
        return self::student_id_from_email((string) ($user->email ?? '')) ?? '';
    }

    /**
     * Convert an oauth2 student account to a manual account named by student ID.
     *
     * @param stdClass $user full user record
     * @return string|null the new plain-text password, or null if the user was not converted
     */
    public static function convert(stdClass $user): ?string {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/user/lib.php');

        if (
            !get_config('local_ftuaccount', 'enabled') || $user->auth !== 'oauth2'
                || !empty($user->deleted) || !empty($user->suspended)
        ) {
            return null;
        }
        $studentid = self::student_id_from_email($user->email);
        if ($studentid === null) {
            return null;
        }

        // Never take a username or ID number that already belongs to someone else.
        $clash = $DB->record_exists_select(
            'user',
            'id <> :id AND mnethostid = :mnethostid AND (username = :username OR idnumber = :idnumber)',
            ['id' => $user->id, 'mnethostid' => $user->mnethostid, 'username' => $studentid, 'idnumber' => $studentid]
        );
        if ($clash) {
            debugging("local_ftuaccount: student ID {$studentid} already used by another account; "
                . "user {$user->id} left on oauth2", DEBUG_DEVELOPER);
            return null;
        }
        if (trim((string) $user->idnumber) !== '' && $user->idnumber !== $studentid) {
            debugging(
                "local_ftuaccount: user {$user->id} already has idnumber {$user->idnumber}; left on oauth2",
                DEBUG_DEVELOPER
            );
            return null;
        }

        $password = generate_password();
        $transaction = $DB->start_delegated_transaction();
        user_update_user((object) [
            'id' => $user->id,
            'auth' => 'manual',
            'username' => $studentid,
            'idnumber' => $studentid,
        ], false);
        $updated = $DB->get_record('user', ['id' => $user->id], '*', MUST_EXIST);
        update_internal_user_password($updated, $password);
        $transaction->allow_commit();

        return $password;
    }

    /**
     * Tell the student their new login, by email and on the next page they see.
     *
     * @param stdClass $user the converted user
     * @param string $password
     */
    public static function notify(stdClass $user, string $password): void {
        global $CFG;
        $a = (object) [
            'username' => $user->username,
            'password' => $password,
            'loginurl' => (new \moodle_url('/login/index.php'))->out(false),
            'changeurl' => (new \moodle_url('/login/change_password.php'))->out(false),
            'sitename' => format_string(get_site()->fullname),
        ];
        email_to_user(
            $user,
            core_user::get_noreply_user(),
            get_string('emailsubject', 'local_ftuaccount', $a),
            get_string('emailbody', 'local_ftuaccount', $a)
        );
        \core\notification::info(get_string('loginnotice', 'local_ftuaccount', $a));
    }
}

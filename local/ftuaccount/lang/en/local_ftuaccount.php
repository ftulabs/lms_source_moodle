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

/**
 * Strings for local_ftuaccount.
 *
 * @package    local_ftuaccount
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

$string['domain'] = 'Student email domain';
$string['domain_desc'] = 'Google logins from this domain whose mailbox ends in a student ID (k61.0000000001@...) are converted.';
$string['emailbody'] = 'Hello {$a->sitename} student,

Besides "Sign in with Google", you can now log in with your student ID, without a phone check:

  Username: {$a->username}
  Password: {$a->password}

Log in at {$a->loginurl}
Please change this password at {$a->changeurl}. If you lose it, use "Forgotten your password?" on the login page.';
$string['emailsubject'] = '{$a->sitename}: your student ID login';
$string['enabled'] = 'Create student-ID logins';
$string['enabled_desc'] = 'On a student\'s Google login, change their account to username = student ID with a random password (emailed to them and shown once). Google sign-in keeps working.';
$string['loginnotice'] = 'You can now also log in without Google: username <strong>{$a->username}</strong>, password <strong>{$a->password}</strong>. Save it now, or <a href="{$a->changeurl}">change it</a>. It was also emailed to you.';
$string['pluginname'] = 'FTU student accounts';
$string['privacy:metadata'] = 'The FTU student accounts plugin does not store any personal data.';

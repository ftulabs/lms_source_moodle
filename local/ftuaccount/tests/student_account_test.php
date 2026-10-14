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
 * Tests for the student account conversion.
 *
 * @package    local_ftuaccount
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_ftuaccount\student_account
 * @covers     \local_ftuaccount\observer
 */
final class student_account_test extends \advanced_testcase {
    /**
     * Mailboxes and the student ID each one should give.
     *
     * @return array
     */
    public static function email_provider(): array {
        return [
            'cohort prefix' => ['k61.0000000001@ftu.edu.vn', '0000000001'],
            'upper case' => ['K65.000000000005@FTU.edu.vn', '000000000005'],
            'bare id' => ['0000000003@ftu.edu.vn', '0000000003'],
            'other prefix' => ['f33a.0000000004@ftu.edu.vn', '0000000004'],
            'staff' => ['staff@ftu.edu.vn', null],
            'staff dotted' => ['staff.branch@ftu.edu.vn', null],
            'staff with digits' => ['staff.k50@ftu.edu.vn', null],
            'short number' => ['k61.123@ftu.edu.vn', null],
            'other domain' => ['k61.0000000001@gmail.com', null],
            'subdomain' => ['k61.0000000001@mail.ftu.edu.vn', null],
        ];
    }

    /**
     * Student ID parsing from FTU mailboxes.
     *
     * @dataProvider email_provider
     * @param string $email
     * @param string|null $expected
     */
    public function test_student_id_from_email(string $email, ?string $expected): void {
        $this->resetAfterTest();
        $this->assertSame($expected, student_account::student_id_from_email($email));
    }

    public function test_convert_student(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user(['auth' => 'oauth2',
            'username' => 'k61.0000000001@ftu.edu.vn', 'email' => 'k61.0000000001@ftu.edu.vn']);

        $password = student_account::convert($user);

        $this->assertNotEmpty($password);
        $after = $DB->get_record('user', ['id' => $user->id]);
        $this->assertSame('manual', $after->auth);
        $this->assertSame('0000000001', $after->username);
        $this->assertSame('0000000001', $after->idnumber);
        $this->assertTrue(validate_internal_user_password($after, $password));
        // Already manual: a second run does nothing.
        $this->assertNull(student_account::convert($after));
    }

    public function test_convert_skips_staff_and_manual(): void {
        $this->resetAfterTest();
        $staff = $this->getDataGenerator()->create_user(['auth' => 'oauth2', 'email' => 'staff@ftu.edu.vn']);
        $manual = $this->getDataGenerator()->create_user(['auth' => 'manual', 'email' => 'k61.0000000002@ftu.edu.vn']);
        $this->assertNull(student_account::convert($staff));
        $this->assertNull(student_account::convert($manual));
    }

    public function test_convert_skips_clash(): void {
        global $DB;
        $this->resetAfterTest();
        $this->getDataGenerator()->create_user(['username' => '0000000001']);
        $user = $this->getDataGenerator()->create_user(['auth' => 'oauth2', 'email' => 'k61.0000000001@ftu.edu.vn']);
        $this->assertNull(student_account::convert($user));
        $this->assertDebuggingCalled();
        $this->assertSame('oauth2', $DB->get_field('user', 'auth', ['id' => $user->id]));
    }

    public function test_convert_disabled(): void {
        $this->resetAfterTest();
        set_config('enabled', 0, 'local_ftuaccount');
        $user = $this->getDataGenerator()->create_user(['auth' => 'oauth2', 'email' => 'k61.0000000001@ftu.edu.vn']);
        $this->assertNull(student_account::convert($user));
    }

    public function test_observer_converts_on_login(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $sink = $this->redirectEmails();
        $user = $this->getDataGenerator()->create_user(['auth' => 'oauth2', 'email' => 'k61.0000000001@ftu.edu.vn']);

        // Same event complete_user_login() fires; the login itself needs a real session.
        $this->setUser($user);
        \core\event\user_loggedin::create(['userid' => $user->id, 'objectid' => $user->id,
            'other' => ['username' => $user->username]])->trigger();

        $this->assertSame('0000000001', $DB->get_field('user', 'username', ['id' => $user->id]));
        $this->assertSame('0000000001', $USER->username);
        $this->assertSame('manual', $USER->auth);
        $this->assertCount(1, $sink->get_messages());
        $this->assertCount(1, \core\notification::fetch());
    }

    public function test_student_id_for_export(): void {
        $this->resetAfterTest();
        $this->assertSame('99', student_account::student_id((object) ['idnumber' => '99', 'email' => 'k61.0000000001@ftu.edu.vn']));
        $this->assertSame(
            '0000000001',
            student_account::student_id((object) ['idnumber' => '', 'email' => 'k61.0000000001@ftu.edu.vn'])
        );
        $this->assertSame('', student_account::student_id((object) ['idnumber' => '', 'email' => 'staff@ftu.edu.vn']));
    }
}

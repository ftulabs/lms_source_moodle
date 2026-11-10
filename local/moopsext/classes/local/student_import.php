<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/user/lib.php');

/**
 * Import a registrar class list: every student gets a manual-login account whose username is the
 * student id (MSSV), default password DEFAULT_PASSWORD (changed at first login), and is enrolled as
 * student. Google sign-in keeps working: auth_oauth2 links a Google login to the account with the
 * same email (issuer requireconfirmation=0), and converted accounts keep their linked logins.
 *
 * Accounts are matched only through MSSV-bearing identifiers (username MSSV / svMSSV, idnumber,
 * FTU email), never through a personal email. Staff/admin accounts, suspended accounts and
 * ambiguous matches are never modified. A password account whose emailed password was never
 * delivered (create_password still pending, e.g. made by Upload users while SMTP is down) gets the
 * default password; cron otherwise re-randomises it on every failed send. A cron run already in
 * flight can still overwrite it, so a re-run also repairs never-used accounts this import set up
 * (forced password change pending, no login yet) whose password is no longer the default.
 * Legacy password accounts named sv<MSSV> are renamed to the bare MSSV (password kept unless unusable).
 */
class student_import {

    public const DEFAULT_PASSWORD = 'ftu@12345';
    public const MAX_ROWS = 400;
    private const STAFF_ARCHETYPES = ['manager', 'coursecreator', 'editingteacher', 'teacher'];
    private const FTU_DOMAIN = 'ftu.edu.vn';

    /** 0000000001 -> k64.0000000001@ftu.edu.vn (intake year 20yy is cohort K(yy+39)). */
    public static function ftu_email(string $mssv): string {
        return 'k' . ((int)substr($mssv, 0, 2) + 39) . '.' . $mssv . '@' . self::FTU_DOMAIN;
    }

    /** Listed email when it is a valid FTU address, else the FTU address derived from the MSSV. */
    public static function pick_email(string $mssv, string $listed): array {
        $listed = \core_text::strtolower(trim($listed));
        if (validate_email($listed) && str_ends_with($listed, '@' . self::FTU_DOMAIN)) {
            $other = preg_match('/\d{10}/', $listed, $m) && $m[0] !== $mssv
                ? "listed email {$listed} carries another student id ({$m[0]}); kept as listed" : '';
            return [$listed, $other];
        }
        $email = self::ftu_email($mssv);
        $why = $listed === '' ? 'no email in the list' : "listed email '{$listed}' is not an FTU address";
        return [$email, "{$why}; using {$email}"];
    }

    /**
     * Decide what happens to each listed student. Nothing is written.
     *
     * @param \stdClass $course
     * @param array $rows [{mssv, lastname, firstname, email}]
     * @param string $classcode class code printed on the list ('' = unknown)
     * @return array{rows: array, counts: array, warnings: array}
     */
    public static function plan(\stdClass $course, array $rows, string $classcode = ''): array {
        if (count($rows) > self::MAX_ROWS) {
            throw requester::error('The list has ' . count($rows) . ' students; at most ' . self::MAX_ROWS . ' per import.');
        }
        $warnings = [];
        $norm = fn(string $s) => \core_text::strtolower(preg_replace('/\s+/', '', $s));
        if ($classcode !== '' && $norm($classcode) !== $norm($course->shortname)) {
            $warnings[] = "The list is for class '{$classcode}' but the course is '{$course->shortname}'. Check you picked the right course.";
        }
        $enrolled = self::enrolled_users((int)$course->id);
        $seen = [];
        $out = [];
        foreach ($rows as $r) {
            $mssv = trim((string)$r['mssv']);
            $name = trim(trim((string)$r['lastname']) . ' ' . trim((string)$r['firstname']));
            if (!preg_match('/^\d{10}$/', $mssv)) {
                $warnings[] = "Skipped '{$mssv}' ({$name}): a student id must have 10 digits.";
                continue;
            }
            if (isset($seen[$mssv])) {
                $warnings[] = "{$mssv} ({$name}) is listed twice; imported once.";
                continue;
            }
            $seen[$mssv] = true;
            [$email, $emailnote] = self::pick_email($mssv, (string)($r['email'] ?? ''));
            $row = ['mssv' => $mssv, 'lastname' => trim((string)$r['lastname']), 'firstname' => trim((string)$r['firstname']),
                'name' => $name, 'email' => $email, 'userid' => 0, 'username' => $mssv, 'notes' => array_filter([$emailnote])];
            $out[] = self::decide($row, $enrolled);
        }
        $counts = array_count_values(array_column($out, 'action'));
        return ['rows' => $out, 'counts' => $counts, 'warnings' => $warnings];
    }

    /** Apply a fresh plan in one transaction. */
    public static function apply(\stdClass $course, array $rows, string $classcode = ''): array {
        global $DB;
        $plan = self::plan($course, $rows, $classcode);
        [$manual, $instance, $roleid] = self::enrol_target((int)$course->id);
        $transaction = $DB->start_delegated_transaction();
        foreach ($plan['rows'] as &$row) {
            if ($row['action'] === 'create') {
                $row['userid'] = self::create_account($row);
            } else if ($row['action'] === 'convert') {
                self::convert_account($row);
            } else if ($row['action'] === 'reset') {
                self::reset_account($row);
            } else if ($row['action'] === 'rename') {
                user_update_user((object)['id' => $row['userid'], 'username' => $row['mssv']], false, true);
            }
            if ($row['userid'] && !$row['enrolled'] && $row['action'] !== 'skip') {
                $manual->enrol_user($instance, $row['userid'], $roleid, time());
            }
        }
        unset($row);
        try {
            $transaction->allow_commit();
        } catch (\moodle_exception $e) {
            // Enrolment welcome messages are buffered until commit; a mail failure surfaces only after it.
            if ($DB->is_transaction_started()) {
                throw $e;
            }
            $plan['warnings'][] = 'Accounts saved, but the welcome emails could not be sent (mail server unreachable).';
        }
        foreach (\core\task\manager::get_running_tasks() as $task) {
            if (str_ends_with($task->classname, 'send_new_user_passwords_task')) {
                $plan['warnings'][] = "Moodle's password-email task is running and may overwrite some of these passwords "
                    . 'in the next few minutes. Run the same import again in about 10 minutes to repair them.';
                break;
            }
        }
        return $plan;
    }

    private static function decide(array $row, array $enrolled): array {
        $mssv = $row['mssv'];
        $matches = self::matching_users($mssv, [$row['email'], self::ftu_email($mssv)]);
        if (count($matches) > 1) {
            $who = implode(', ', array_map(fn($u) => "{$u->username} (id {$u->id})", $matches));
            return ['action' => 'skip', 'enrolled' => false, 'notes' => array_merge($row['notes'],
                ["several accounts match this student: {$who}; merge them by hand"])] + $row;
        }
        if (!$matches) {
            return ['action' => 'create', 'enrolled' => false] + $row;
        }
        $u = reset($matches);
        $row['userid'] = (int)$u->id;
        $row['username'] = $u->username;
        $row['enrolled'] = isset($enrolled[$u->id]);
        if ($u->suspended) {
            $row['notes'][] = 'account is suspended; not changed';
            return ['action' => 'skip'] + $row;
        }
        if (self::is_staff((int)$u->id)) {
            $row['notes'][] = "staff/admin account '{$u->username}'; login not changed";
            return ['action' => $row['enrolled'] ? 'none' : 'enrol'] + $row;
        }
        if ($u->auth === 'oauth2') {
            $row['notes'][] = "Google account '{$u->username}' -> username {$mssv}";
            return ['action' => 'convert', 'from' => $u->username] + $row;
        }
        $undelivered = $u->auth === 'manual' && get_user_preferences('create_password', 0, (int)$u->id);
        $row['rename'] = $u->auth === 'manual' && $u->username === 'sv' . $mssv;
        if ($row['rename']) {
            $row['notes'][] = "username {$u->username} -> {$mssv}";
        }
        if ($undelivered || self::default_password_lost($u)) {
            $row['notes'][] = $undelivered ? 'emailed password was never delivered; set to the default password'
                : 'default password was overwritten before first login; set back to the default';
            $row['placeholdername'] = $u->firstname === $u->username || trim($u->firstname) === '';
            $row['idnumberempty'] = $u->idnumber === '';
            return ['action' => 'reset'] + $row;
        }
        if ($row['rename']) {
            return ['action' => 'rename'] + $row;
        }
        if ($u->auth !== 'manual') {
            $row['notes'][] = "account uses '{$u->auth}' login; not changed";
        } else if ($u->username !== $mssv) {
            $row['notes'][] = "already has a password login as '{$u->username}'; kept";
        }
        return ['action' => $row['enrolled'] ? 'none' : 'enrol'] + $row;
    }

    /** Distinct live accounts reachable through an MSSV-bearing identifier. */
    private static function matching_users(string $mssv, array $emails): array {
        global $DB, $CFG;
        $emails = array_values(array_unique(array_map('core_text::strtolower', $emails)));
        [$esql, $eparams] = $DB->get_in_or_equal($emails, SQL_PARAMS_NAMED, 'em');
        $sql = "SELECT id, username, auth, email, idnumber, suspended, firstname, lastname, lastlogin
                  FROM {user}
                 WHERE deleted = 0 AND mnethostid = :mnet
                   AND (username = :u1 OR username = :u2 OR idnumber = :idn OR LOWER(email) $esql)";
        return array_values($DB->get_records_sql($sql, ['mnet' => $CFG->mnet_localhost_id, 'u1' => $mssv,
            'u2' => 'sv' . $mssv, 'idn' => $mssv] + $eparams));
    }

    /** Account set up by this import, never used, whose default password was since overwritten (cron race). */
    private static function default_password_lost(\stdClass $u): bool {
        global $DB;
        if ($u->auth !== 'manual' || $u->lastlogin || !get_user_preferences('auth_forcepasswordchange', 0, (int)$u->id)) {
            return false;
        }
        return !validate_internal_user_password($DB->get_record('user', ['id' => $u->id]), self::DEFAULT_PASSWORD);
    }

    private static function is_staff(int $userid): bool {
        global $DB;
        if (is_siteadmin($userid)) {
            return true;
        }
        [$insql, $params] = $DB->get_in_or_equal(self::STAFF_ARCHETYPES, SQL_PARAMS_NAMED);
        $params['userid'] = $userid;
        return $DB->record_exists_sql("SELECT 1 FROM {role_assignments} ra JOIN {role} r ON r.id = ra.roleid
                                        WHERE ra.userid = :userid AND r.archetype $insql", $params);
    }

    /** userid => true for every user with an enrolment (any status) in the course. */
    private static function enrolled_users(int $courseid): array {
        global $DB;
        $ids = $DB->get_fieldset_sql("SELECT DISTINCT ue.userid FROM {user_enrolments} ue
                                        JOIN {enrol} e ON e.id = ue.enrolid WHERE e.courseid = ?", [$courseid]);
        return array_fill_keys($ids, true);
    }

    /** [manual plugin, manual instance, student role id] */
    private static function enrol_target(int $courseid): array {
        global $DB;
        $manual = enrol_get_plugin('manual');
        $instance = $DB->get_record('enrol', ['courseid' => $courseid, 'enrol' => 'manual'], '*', IGNORE_MULTIPLE);
        if (!$instance) {
            $course = get_course($courseid);
            $instance = $DB->get_record('enrol', ['id' => $manual->add_default_instance($course)], '*', MUST_EXIST);
        }
        $roles = get_archetype_roles('student');
        if (!$roles) {
            throw requester::error('This site has no student role.');
        }
        return [$manual, $instance, (int)reset($roles)->id];
    }

    private static function create_account(array $row): int {
        global $CFG;
        $user = (object)[
            'username' => $row['mssv'], 'auth' => 'manual', 'confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id,
            'firstname' => $row['firstname'] !== '' ? $row['firstname'] : $row['mssv'],
            'lastname' => $row['lastname'] !== '' ? $row['lastname'] : '-',
            'email' => $row['email'], 'idnumber' => $row['mssv'],
        ];
        // No password here: user_create_user() would apply the site password policy to the default password.
        $id = user_create_user($user, false, true);
        self::set_default_password($id);
        return $id;
    }

    private static function convert_account(array $row): void {
        global $DB;
        $current = $DB->get_record('user', ['id' => $row['userid']], 'id, idnumber', MUST_EXIST);
        user_update_user((object)['id' => $row['userid'], 'username' => $row['mssv'], 'auth' => 'manual',
            'idnumber' => $current->idnumber !== '' ? $current->idnumber : $row['mssv']], false, true);
        self::set_default_password($row['userid']);
    }

    /** Default password, plus the list's name/idnumber where the account only had placeholders. */
    private static function reset_account(array $row): void {
        $fields = ['id' => $row['userid']] + (!empty($row['rename']) ? ['username' => $row['mssv']] : []);
        if ($row['placeholdername'] && $row['firstname'] !== '') {
            $fields += ['firstname' => $row['firstname'], 'lastname' => $row['lastname'] !== '' ? $row['lastname'] : '-'];
        }
        if ($row['idnumberempty']) {
            $fields['idnumber'] = $row['mssv'];
        }
        if (count($fields) > 1) {
            user_update_user((object)$fields, false, true);
        }
        self::set_default_password($row['userid']);
    }

    private static function set_default_password(int $userid): void {
        global $DB;
        $user = $DB->get_record('user', ['id' => $userid], '*', MUST_EXIST);
        update_internal_user_password($user, self::DEFAULT_PASSWORD);
        set_user_preference('auth_forcepasswordchange', 1, $userid);
        unset_user_preference('create_password', $userid);
    }

    /** One-line-per-student report for the teacher. */
    public static function report(array $plan, bool $done): string {
        $label = $done
            ? ['create' => 'created', 'convert' => 'converted', 'reset' => 'password reset', 'rename' => 'renamed',
                'enrol' => 'enrolled', 'none' => 'unchanged', 'skip' => 'SKIPPED']
            : ['create' => 'will create', 'convert' => 'will convert', 'reset' => 'will reset password', 'rename' => 'will rename',
                'enrol' => 'will enrol', 'none' => 'unchanged', 'skip' => 'WILL SKIP'];
        $lines = [];
        foreach ($plan['rows'] as $r) {
            $enrol = in_array($r['action'], ['create', 'convert', 'reset', 'rename'], true) && !$r['enrolled'] ? ' + enrol' : '';
            $lines[] = sprintf('%s | %s | login %s | %s%s%s', $r['mssv'], $r['name'],
                in_array($r['action'], ['create', 'convert', 'rename'], true) || !empty($r['rename']) ? $r['mssv'] : $r['username'],
                $label[$r['action']], $enrol, $r['notes'] ? ' | ' . implode('; ', $r['notes']) : '');
        }
        return implode("\n", $lines);
    }

    public static function summary(array $plan, bool $done): string {
        $c = $plan['counts'] + ['create' => 0, 'convert' => 0, 'reset' => 0, 'rename' => 0, 'enrol' => 0, 'none' => 0, 'skip' => 0];
        $total = array_sum($c);
        $verb = $done ? '' : 'will be ';
        return "{$total} students: {$c['create']} new accounts {$verb}created, {$c['convert']} Google accounts {$verb}"
            . "converted to student-id login, {$c['reset']} accounts with an unusable password {$verb}reset to the default, "
            . "{$c['rename']} sv-accounts {$verb}renamed to the bare student id (password kept), "
            . "{$c['enrol']} existing accounts {$verb}enrolled as they are, "
            . "{$c['none']} already enrolled (no change), {$c['skip']} skipped. New/converted/reset accounts: username = MSSV, "
            . 'password ' . self::DEFAULT_PASSWORD . ' (must be changed at first login); Google sign-in keeps working.';
    }
}

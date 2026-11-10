<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Identity checks for template-clone requests.
 *
 * The calling web-service user is a bot; the person asking is identified by the email the
 * bot vouches for (OWUI injects it server-side from the verified Google login). That person
 * must be an active Moodle user who already teaches: editingteacher in at least one course,
 * or a manager / site admin.
 */
class requester {

    public static function resolve_teacher(string $email): \stdClass {
        global $DB, $CFG;

        $email = \core_text::strtolower(trim($email));
        if (!validate_email($email)) {
            throw self::error("Invalid requester email '{$email}'.");
        }
        $users = $DB->get_records_select('user', 'LOWER(email) = ? AND deleted = 0 AND mnethostid = ?',
            [$email, $CFG->mnet_localhost_id], 'id ASC', 'id, username, email, firstname, lastname, suspended, auth');
        if (!$users) {
            throw self::error("No Moodle account uses {$email}. Ask an admin to create one or to link your FTU email first.");
        }
        $active = array_filter($users, fn($u) => !$u->suspended && $u->auth !== 'nologin');
        if (count($active) !== 1) {
            throw self::error(count($active) ? "Several Moodle accounts use {$email}; an admin must merge them first."
                               : "The Moodle account for {$email} is suspended.");
        }
        $user = reset($active);

        if (!is_siteadmin($user->id) && !self::is_teacher($user->id)) {
            throw self::error("{$email} is not an editing teacher in any Moodle course, so it cannot create courses.");
        }
        return $user;
    }

    /**
     * The teacher must teach THIS course (editingteacher in it), or be a manager / site admin.
     * Returns the course record.
     */
    public static function assert_course_teacher(\stdClass $user, int $courseid): \stdClass {
        global $DB;
        $course = $DB->get_record('course', ['id' => $courseid]);
        if (!$course || $courseid == SITEID) {
            throw self::error("Course {$courseid} does not exist.");
        }
        if (is_siteadmin($user->id)) {
            return $course;
        }
        $ctx = \context_course::instance($courseid);
        $sql = "SELECT 1 FROM {role_assignments} ra JOIN {role} r ON r.id = ra.roleid
                 WHERE ra.userid = ? AND ra.contextid = ? AND r.shortname IN ('editingteacher', 'manager')";
        if (!$DB->record_exists_sql($sql, [$user->id, $ctx->id])
                && !self::is_manager_of($user->id, $ctx)) {
            throw self::error("{$user->email} is not an editing teacher of '{$course->fullname}'.");
        }
        return $course;
    }

    /** Courses where the user is an editing teacher (all courses for admins). */
    public static function teacher_courses(\stdClass $user): array {
        global $DB;
        if (is_siteadmin($user->id)) {
            return $DB->get_records_select('course', 'id <> ?', [SITEID], 'id DESC', 'id, shortname, fullname, visible, startdate');
        }
        return $DB->get_records_sql("
            SELECT DISTINCT c.id, c.shortname, c.fullname, c.visible, c.startdate
              FROM {role_assignments} ra
              JOIN {role} r ON r.id = ra.roleid AND r.shortname = 'editingteacher'
              JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel = ?
              JOIN {course} c ON c.id = ctx.instanceid
             WHERE ra.userid = ?
          ORDER BY c.id DESC", [CONTEXT_COURSE, $user->id]);
    }

    private static function is_manager_of(int $userid, \context $ctx): bool {
        global $DB;
        [$insql, $params] = $DB->get_in_or_equal($ctx->get_parent_context_ids(true));
        return $DB->record_exists_sql("SELECT 1 FROM {role_assignments} ra JOIN {role} r ON r.id = ra.roleid
                                        WHERE ra.userid = ? AND r.shortname = 'manager' AND ra.contextid {$insql}",
            array_merge([$userid], $params));
    }

    /** Errors carry a human-readable message the chat agent relays verbatim. */
    public static function error(string $message): \moodle_exception {
        return new \moodle_exception('error', 'local_moopsext', '', $message);
    }

    private static function is_teacher(int $userid): bool {
        global $DB;
        $sql = "SELECT 1
                  FROM {role_assignments} ra
                  JOIN {role} r ON r.id = ra.roleid
                  JOIN {context} ctx ON ctx.id = ra.contextid
                 WHERE ra.userid = ?
                   AND ((r.shortname = 'editingteacher' AND ctx.contextlevel = ?)
                        OR (r.shortname = 'manager' AND ctx.contextlevel IN (?, ?)))";
        return $DB->record_exists_sql($sql, [$userid, CONTEXT_COURSE, CONTEXT_SYSTEM, CONTEXT_COURSECAT]);
    }
}

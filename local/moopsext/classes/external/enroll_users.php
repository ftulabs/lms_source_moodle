<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/enrollib.php');

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Bulk enrol users into a course by email OR username OR user id.
 * Creates missing enrolments, skips users already enrolled.
 */
class enroll_users extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Target course ID'),
            'roleshortname' => new external_value(PARAM_ALPHAEXT, 'Role shortname (student, editingteacher, ...)', VALUE_DEFAULT, 'student'),
            'users' => new external_multiple_structure(
                new external_single_structure([
                    'identifier' => new external_value(PARAM_TEXT, 'Email, username, or userid'),
                    'by'         => new external_value(PARAM_ALPHA, 'email|username|id', VALUE_DEFAULT, 'email'),
                ])
            ),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'enrolled' => new external_value(PARAM_INT, 'Count newly enrolled'),
            'skipped'  => new external_value(PARAM_INT, 'Already enrolled'),
            'missing'  => new external_multiple_structure(new external_value(PARAM_TEXT, 'Identifier not found')),
            'log'      => new external_value(PARAM_RAW, 'Operation log'),
        ]);
    }

    public static function execute($courseid, $roleshortname = 'student', $users = []): array {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid, 'roleshortname' => $roleshortname, 'users' => $users,
        ]);
        $courseid = $params['courseid'];

        self::validate_context(\context_course::instance($courseid));
        require_capability('moodle/course:enrolreview', \context_course::instance($courseid));
        require_capability('enrol/manual:enrol', \context_course::instance($courseid));

        $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        $role = $DB->get_record('role', ['shortname' => $params['roleshortname']], '*', MUST_EXIST);
        // Only roles the caller may assign in this course (as core's enrol_manual_enrol_users does);
        // otherwise an editing teacher could enrol anyone, themselves included, as manager.
        if (!array_key_exists($role->id, get_assignable_roles(\context_course::instance($courseid), ROLENAME_SHORT))) {
            throw new \moodle_exception('nopermissions', 'error', '', "assign role {$role->shortname}");
        }

        // Find the manual enrol instance for the course
        $manual = enrol_get_plugin('manual');
        $instances = enrol_get_instances($courseid, true);
        $instance = null;
        foreach ($instances as $inst) {
            if ($inst->enrol === 'manual') {
                $instance = $inst;
                break;
            }
        }
        if (!$instance) {
            // Create a manual enrol instance if none exists
            $manual->add_default_instance($course);
            $instances = enrol_get_instances($courseid, true);
            foreach ($instances as $inst) {
                if ($inst->enrol === 'manual') { $instance = $inst; break; }
            }
            if (!$instance) {
                throw new \moodle_exception('No manual enrol instance available');
            }
        }

        $enrolled = 0;
        $skipped = 0;
        $missing = [];
        $log = ["Enrolling into [{$courseid}] {$course->shortname} as '{$role->shortname}'"];

        foreach ($params['users'] as $u) {
            $by = $u['by'] ?: 'email';
            $id = trim($u['identifier']);
            if ($id === '') { continue; }

            $user = null;
            if ($by === 'email') {
                $user = $DB->get_record('user', ['email' => $id, 'deleted' => 0]);
            } elseif ($by === 'username') {
                $user = $DB->get_record('user', ['username' => $id, 'deleted' => 0]);
            } elseif ($by === 'id') {
                $user = $DB->get_record('user', ['id' => (int)$id, 'deleted' => 0]);
            }

            if (!$user) {
                $missing[] = $id;
                continue;
            }

            if (is_enrolled(\context_course::instance($courseid), $user)) {
                $skipped++;
                continue;
            }

            $manual->enrol_user($instance, $user->id, $role->id, time());
            $enrolled++;
        }

        $log[] = "Enrolled: {$enrolled}, skipped: {$skipped}, missing: " . count($missing);

        return [
            'enrolled' => $enrolled,
            'skipped'  => $skipped,
            'missing'  => $missing,
            'log'      => implode("\n", $log),
        ];
    }
}

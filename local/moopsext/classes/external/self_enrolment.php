<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\requester;
use local_moopsext\local\ws;

/**
 * Show / enable / disable the "Self enrolment" method of a course the teacher teaches (late students join with a key).
 * Enabling keeps the current key unless a new one is given (default ftds.online), optionally with a closing time.
 */
class self_enrolment extends external_api {

    const DEFAULT_KEY = \local_moopsext\local\self_enrol_rule::DEFAULT_KEY;

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'action' => new external_value(PARAM_ALPHA, 'status | enable | disable', VALUE_DEFAULT, 'status'),
            'enrolkey' => new external_value(PARAM_RAW_TRIMMED, 'New enrolment key (enable only; empty = keep)', VALUE_DEFAULT, ''),
            'enddate' => new external_value(PARAM_RAW_TRIMMED, '"YYYY-MM-DD HH:MM" self-enrolment closes; "none" = no limit; empty = keep',
                VALUE_DEFAULT, ''),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'course' => new external_value(PARAM_TEXT, 'Course full name'),
            'enabled' => new external_value(PARAM_BOOL, 'Self enrolment is on'),
            'enrolkey' => new external_value(PARAM_RAW, 'Enrolment key ("" = none)'),
            'enddate' => new external_value(PARAM_RAW, 'Closing time "YYYY-MM-DD HH:MM" or ""'),
            'url' => new external_value(PARAM_URL, 'Page where students enrol'),
            'students' => new external_value(PARAM_INT, 'Students currently enrolled'),
        ]);
    }

    public static function execute($requesteremail, $courseid, $action = 'status', $enrolkey = '', $enddate = ''): array {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/enrol/locallib.php');
        $p = self::validate_parameters(self::execute_parameters(),
            compact('requesteremail', 'courseid', 'action', 'enrolkey', 'enddate'));
        [, $course] = ws::teacher_course($p['requesteremail'], (int)$p['courseid']);
        $action = strtolower($p['action']);
        if (!in_array($action, ['status', 'enable', 'disable'], true)) {
            throw requester::error('action must be status, enable or disable.');
        }
        if (!enrol_is_enabled('self')) {
            throw requester::error('The self enrolment plugin is disabled on this site (ask the administrator).');
        }
        $plugin = enrol_get_plugin('self');
        $instances = array_values(array_filter(enrol_get_instances($course->id, false), fn($i) => $i->enrol === 'self'));

        if ($action === 'enable') {
            $end = null;
            if ($p['enddate'] === 'none') {
                $end = 0;
            } else if ($p['enddate'] !== '') {
                $end = ws::datetime($p['enddate']);
                if ($end <= time()) {
                    throw requester::error('The closing time must be in the future.');
                }
            }
            if (!$instances) {
                $plugin->add_instance($course, [
                    'status' => ENROL_INSTANCE_ENABLED, 'password' => $p['enrolkey'] !== '' ? $p['enrolkey'] : self::DEFAULT_KEY,
                    'customint6' => 1, 'enrolenddate' => (int)$end,
                    'roleid' => $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST),
                ]);
            } else {
                // update_status() saves the whole record, so put every change on the same object.
                foreach ($instances as $instance) {
                    if ($p['enrolkey'] !== '') {
                        $instance->password = $p['enrolkey'];
                    } else if ((string)$instance->password === '') {
                        $instance->password = self::DEFAULT_KEY;
                    }
                    if ($end !== null) {
                        $instance->enrolenddate = $end;
                    } else if ($instance->enrolenddate && $instance->enrolenddate <= time()) {
                        $instance->enrolenddate = 0;   // An expired window would make "enable" a no-op.
                    }
                    $instance->customint6 = 1;
                    $instance->timemodified = time();
                    $plugin->update_status($instance, ENROL_INSTANCE_ENABLED);
                }
            }
        } else if ($action === 'disable') {
            foreach ($instances as $instance) {
                $plugin->update_status($instance, ENROL_INSTANCE_DISABLED);
            }
        }

        $instances = array_values(array_filter(enrol_get_instances($course->id, false), fn($i) => $i->enrol === 'self'));
        $on = array_values(array_filter($instances, fn($i) => (int)$i->status === ENROL_INSTANCE_ENABLED
            && (!$i->enrolenddate || $i->enrolenddate > time())));
        $show = $on[0] ?? ($instances[0] ?? null);
        $students = (int)$DB->count_records_sql("
            SELECT COUNT(DISTINCT ra.userid) FROM {role_assignments} ra JOIN {role} r ON r.id = ra.roleid AND r.shortname = 'student'
             WHERE ra.contextid = ?", [\context_course::instance($course->id)->id]);
        return [
            'course' => $course->fullname,
            'enabled' => (bool)$on,
            'enrolkey' => $show ? (string)$show->password : '',
            'enddate' => $show && $show->enrolenddate ? userdate($show->enrolenddate, '%Y-%m-%d %H:%M') : '',
            'url' => (new \moodle_url('/enrol/index.php', ['id' => $course->id]))->out(false),
            'students' => $students,
        ];
    }
}

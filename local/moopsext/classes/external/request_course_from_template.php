<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\clone_jobs;
use local_moopsext\local\clone_request;
use local_moopsext\local\requester;

/**
 * Preview (dryrun=1, default) or queue (dryrun=0) a new course built from a template for
 * the teacher identified by requesteremail. The caller is a trusted bot (capability
 * local/moopsext:createfromtemplate) that vouches for the email.
 */
class request_course_from_template extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'templateid' => new external_value(PARAM_INT, 'Template course id (see list_templates)'),
            'fullname' => new external_value(PARAM_TEXT, 'Full name of the new course'),
            'shortname' => new external_value(PARAM_TEXT, 'Unique short name of the new course'),
            'startdate' => new external_value(PARAM_RAW_TRIMMED, 'First day of term, YYYY-MM-DD'),
            'slots' => new external_multiple_structure(new external_single_structure([
                'weekday' => new external_value(PARAM_INT, 'ISO weekday 1=Mon .. 7=Sun'),
                'time' => new external_value(PARAM_RAW_TRIMMED, 'Class start HH:MM (local time)'),
            ]), 'Weekly class slots'),
            'sessions' => new external_value(PARAM_INT, 'Number of sessions (0 = one per lecture section)',
                VALUE_DEFAULT, 0),
            'skipdates' => new external_multiple_structure(
                new external_value(PARAM_RAW_TRIMMED, 'YYYY-MM-DD with no class (holiday)'),
                'Holidays', VALUE_DEFAULT, []),
            'opendaysbefore' => new external_value(PARAM_INT, 'Lecture becomes visible N days before class',
                VALUE_DEFAULT, 2),
            'enrolkey' => new external_value(PARAM_RAW_TRIMMED, 'Self-enrolment key', VALUE_DEFAULT, 'ftds.online'),
            'enddate' => new external_value(PARAM_RAW_TRIMMED, 'Course end YYYY-MM-DD (empty = 8 weeks after last session)',
                VALUE_DEFAULT, ''),
            'dryrun' => new external_value(PARAM_BOOL, '1 = preview only, 0 = create', VALUE_DEFAULT, true),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'jobid' => new external_value(PARAM_INT, 'Job id to poll with clone_status (0 for a dry run)'),
            'status' => new external_value(PARAM_ALPHA, 'preview | queued'),
            'template' => new external_value(PARAM_TEXT, 'Template full name'),
            'teacher' => new external_value(PARAM_TEXT, 'Teacher who will own the course'),
            'sessions' => new external_multiple_structure(new external_value(PARAM_TEXT, 'Session date/time')),
            'plan' => new external_value(PARAM_RAW, 'What will happen to each section, one per line'),
            'warnings' => new external_multiple_structure(new external_value(PARAM_TEXT, 'Warning')),
            'summary' => new external_value(PARAM_RAW, 'Short summary for the chat'),
        ]);
    }

    public static function execute($requesteremail, $templateid, $fullname, $shortname, $startdate, $slots,
            $sessions = 0, $skipdates = [], $opendaysbefore = 2, $enrolkey = 'ftds.online', $enddate = '',
            $dryrun = true): array {
        $raw = self::validate_parameters(self::execute_parameters(), compact('requesteremail', 'templateid',
            'fullname', 'shortname', 'startdate', 'slots', 'sessions', 'skipdates', 'opendaysbefore', 'enrolkey',
            'enddate', 'dryrun'));
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/moopsext:createfromtemplate', $context);

        $teacher = requester::resolve_teacher($raw['requesteremail']);
        $template = clone_request::template($raw['templateid']);
        $p = clone_request::normalise($raw, $template);
        $preview = clone_request::preview($p, clone_request::timezone());

        $jobid = 0;
        if (!$raw['dryrun']) {
            clone_jobs::assert_quota((int)$teacher->id);
            $jobid = clone_jobs::create((int)$teacher->id, (int)$template->id, $p['shortname'], $p);
            $task = new \local_moopsext\task\clone_from_template();
            $task->set_custom_data(['jobid' => $jobid]);
            \core\task\manager::queue_adhoc_task($task);
        }

        $teachername = fullname($teacher) . " ({$teacher->email})";
        $summary = sprintf("%s '%s' (%s) from template '%s' for %s: %d sessions, %s to %s. Course will be HIDDEN; "
            . "self-enrol key '%s'.", $jobid ? "Queued job {$jobid}:" : 'Preview:', $p['fullname'], $p['shortname'],
            $template->fullname, $teachername, count($preview['sessions']), reset($preview['sessions']),
            end($preview['sessions']), $p['enrolkey']);
        if ($jobid) {
            $summary .= ' Creation runs in the background (usually a few minutes); the teacher gets a Moodle '
                . 'notification and email when it is ready.';
        }
        return [
            'jobid' => $jobid,
            'status' => $jobid ? 'queued' : 'preview',
            'template' => $template->fullname,
            'teacher' => $teachername,
            'sessions' => $preview['sessions'],
            'plan' => implode("\n", $preview['lines']),
            'warnings' => $preview['warnings'],
            'summary' => $summary,
        ];
    }
}

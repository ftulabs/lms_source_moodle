<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\clone_jobs;
use local_moopsext\local\requester;

/**
 * Status of a teacher's background jobs (template clones, exam archives). A teacher only ever sees their own jobs.
 */
class clone_status extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'jobid' => new external_value(PARAM_INT, 'Job id (0 = this teacher\'s 5 most recent jobs)', VALUE_DEFAULT, 0),
        ]);
    }

    public static function execute_returns(): external_multiple_structure {
        return new external_multiple_structure(new external_single_structure([
            'jobid' => new external_value(PARAM_INT, 'Job id'),
            'jobtype' => new external_value(PARAM_ALPHA, 'clone | archive'),
            'status' => new external_value(PARAM_ALPHA, 'queued | running | done | failed'),
            'fullname' => new external_value(PARAM_TEXT, 'Requested course name'),
            'shortname' => new external_value(PARAM_TEXT, 'Requested short name'),
            'courseid' => new external_value(PARAM_INT, 'New course id (0 until restored)'),
            'url' => new external_value(PARAM_RAW, 'Course URL when done'),
            'queuedat' => new external_value(PARAM_TEXT, 'When it was requested'),
            'elapsedmin' => new external_value(PARAM_INT, 'Minutes since it started (0 if not started)'),
            'log' => new external_value(PARAM_RAW, 'Progress log'),
        ]));
    }

    public static function execute($requesteremail, $jobid = 0): array {
        global $DB;
        $params = self::validate_parameters(self::execute_parameters(), compact('requesteremail', 'jobid'));
        $context = \context_system::instance();
        self::validate_context($context);
        require_capability('local/moopsext:createfromtemplate', $context);

        $teacher = requester::resolve_teacher($params['requesteremail']);
        $where = ['requesterid' => $teacher->id];
        if ($params['jobid']) {
            $where['id'] = $params['jobid'];
        }
        $jobs = $DB->get_records(clone_jobs::TABLE, $where, 'id DESC', '*', 0, 5);
        if ($params['jobid'] && !$jobs) {
            throw requester::error("No job {$params['jobid']} for {$teacher->email}.");
        }

        $out = [];
        foreach ($jobs as $j) {
            $p = json_decode($j->params, true);
            $end = $j->timefinished ?: time();
            $out[] = [
                'jobid' => (int)$j->id,
                'jobtype' => (string)$j->jobtype,
                'status' => $j->status,
                'fullname' => (string)($p['fullname'] ?? ''),
                'shortname' => $j->shortname,
                'courseid' => (int)$j->newcourseid,
                'url' => $j->status === clone_jobs::DONE && $j->newcourseid
                    ? (new \moodle_url('/course/view.php', ['id' => $j->newcourseid]))->out(false) : '',
                'queuedat' => userdate($j->timecreated, '%d/%m/%Y %H:%M'),
                'elapsedmin' => $j->timestarted ? (int)floor(($end - $j->timestarted) / 60) : 0,
                'log' => (string)$j->log,
            ];
        }
        return $out;
    }
}

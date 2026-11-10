<?php
namespace local_moopsext\task;

defined('MOODLE_INTERNAL') || die();

use local_moopsext\local\clone_jobs;
use local_moopsext\local\clone_request;
use local_moopsext\local\course_cloner;

/**
 * Adhoc task: create one course from a template for a teacher (see clone_request).
 * Custom data: {"jobid": int}.
 */
class clone_from_template extends \core\task\adhoc_task {

    /** Restores must never overlap: they share backup temp state and the PHP/DB pool. */
    protected function get_default_concurrency_limit(): int {
        return 1;
    }

    public function get_name(): string {
        return get_string('task_clonefromtemplate', 'local_moopsext');
    }

    public function execute() {
        global $DB;

        $jobid = (int)($this->get_custom_data()->jobid ?? 0);
        $job = clone_jobs::get($jobid);
        if (!$job || $job->status !== clone_jobs::QUEUED) {
            mtrace("local_moopsext: job {$jobid} missing or not queued, skipping.");
            return;
        }
        clone_jobs::update($jobid, ['status' => clone_jobs::RUNNING, 'timestarted' => time()]);
        $log = function(string $line) use ($jobid) {
            mtrace("job {$jobid}: {$line}");
            clone_jobs::append_log($jobid, [$line]);
        };

        $newcourseid = 0;
        try {
            \core_php_time_limit::raise();
            raise_memory_limit(MEMORY_HUGE);

            $p = json_decode($job->params, true);
            $requester = $DB->get_record('user', ['id' => $job->requesterid], '*', MUST_EXIST);
            $template = $DB->get_record('course', ['id' => $job->templateid], '*', MUST_EXIST);
            // Re-validate: the shortname may have been taken while the job sat in the queue.
            $tz = clone_request::timezone();
            $sessions = clone_request::sessions_for($p, $tz);
            if ($DB->record_exists('course', ['shortname' => $p['shortname']])) {
                throw new \moodle_exception('error', 'local_moopsext', '',
                    "Short name '{$p['shortname']}' was taken by another course before this job ran.");
            }

            $newcourseid = course_cloner::backup_restore((int)$template->id, (int)$template->category,
                function(int $id) use ($jobid, &$newcourseid) {
                    $newcourseid = $id;
                    clone_jobs::update($jobid, ['newcourseid' => $id]);
                }, $log);
            course_cloner::finalise($newcourseid, $p, $requester, $sessions, $tz, $log);

            clone_jobs::update($jobid, ['status' => clone_jobs::DONE, 'timefinished' => time()]);
            $log('Done.');
            self::notify($requester, $job, $newcourseid, true, '');
        } catch (\Throwable $e) {
            $msg = $e instanceof \moodle_exception ? $e->getMessage() : get_class($e) . ': ' . $e->getMessage();
            $log("FAILED: {$msg}");
            if ($newcourseid) {
                // A half-restored course is useless and blocks the shortname; remove it.
                try {
                    delete_course($newcourseid, false);
                    $log("Removed incomplete course {$newcourseid}.");
                } catch (\Throwable $cleanup) {
                    $log("Could not remove incomplete course {$newcourseid}: {$cleanup->getMessage()}");
                }
            }
            clone_jobs::update($jobid, ['status' => clone_jobs::FAILED, 'timefinished' => time(), 'newcourseid' => 0]);
            if (isset($requester)) {
                self::notify($requester, $job, 0, false, $msg);
            }
            // Swallow: a retry would re-run a 40-minute restore that already failed once.
        }
    }

    private static function notify(\stdClass $user, \stdClass $job, int $courseid, bool $ok, string $error): void {
        $p = json_decode($job->params, true);
        $url = new \moodle_url('/course/view.php', ['id' => $courseid]);
        $message = new \core\message\message();
        $message->component = 'local_moopsext';
        $message->name = 'clonecompleted';
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = $user;
        $message->notification = 1;
        if ($ok) {
            $message->subject = "Course ready: {$p['fullname']}";
            $message->fullmessage = "Your course '{$p['fullname']}' has been created from a template.\n\n"
                . "It is HIDDEN from students until you open it: Course settings > Visibility > Show.\n"
                . "Midterm/Final sections are hidden too; open them when the exams are ready.\n"
                . "Self-enrolment key: {$p['enrolkey']}\n\n{$url->out(false)}";
            $message->contexturl = $url->out(false);
            $message->contexturlname = $p['fullname'];
        } else {
            $message->subject = "Course creation failed: {$p['fullname']}";
            $message->fullmessage = "Creating '{$p['fullname']}' failed: {$error}\n\nNothing was left behind; "
                . "you can try again, or forward this message to the Moodle admin.";
        }
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = '';
        $message->smallmessage = $message->subject;
        try {
            message_send($message);
        } catch (\Throwable $e) {
            mtrace('local_moopsext: notification failed: ' . $e->getMessage());
        }
    }
}

<?php
namespace local_moopsext\task;

defined('MOODLE_INTERNAL') || die();

use local_moopsext\local\answer_export;
use local_moopsext\local\clone_jobs;
use local_moopsext\local\drive_archive;
use local_moopsext\local\exam_content;
use local_moopsext\local\renderer;

/**
 * Adhoc task: archive a final exam to Google Drive -
 *   <term>/<class>/Đề thi + Đáp án - <shortname>[ - Đề k].docx   (one per paper)
 *   <term>/<class>/<HỌ TÊN> - <MSSV>.txt                        (one per student, all answers)
 * Custom data: {"jobid": int}. Never deletes or overwrites anything else on Drive.
 */
class archive_final_exam extends \core\task\adhoc_task {

    protected function get_default_concurrency_limit(): int {
        return 1;
    }

    public function get_name(): string {
        return get_string('task_archivefinalexam', 'local_moopsext');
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
        $p = json_decode($job->params, true);
        $requester = $DB->get_record('user', ['id' => $job->requesterid], '*', MUST_EXIST);
        $dir = make_temp_directory('local_moopsext/archive_' . $jobid);
        try {
            \core_php_time_limit::raise();
            raise_memory_limit(MEMORY_HUGE);
            $course = get_course((int)$p['courseid']);
            foreach ($p['papers'] as $i => $quizids) {
                $label = count($p['papers']) > 1 ? ' - Đề ' . ($i + 1) : '';
                $header = $p['header'] + ['de' => count($p['papers']) > 1 ? (string)($i + 1) : ''];
                $file = renderer::render('exam', exam_content::paper($quizids, $header),
                    (($p['header']['examtitle'] ?? '') !== '' ? 'Đề kiểm tra giữa kỳ + Đáp án' : 'Đề thi + Đáp án')
                    . " - {$course->shortname}{$label}.docx");
                rename($file, $dir . '/' . basename($file));
                $log('Rendered ' . basename($file));
            }
            $all = array_merge(...$p['papers']);
            $answers = answer_export::export($all, $course->id);
            foreach ($answers as $a) {
                file_put_contents($dir . '/' . $a['filename'], $a['text']);
            }
            $log(count($answers) . ' student answer file(s) written.');
            $path = $p['termfolder'] . '/' . $p['classfolder'];
            drive_archive::upload($dir, $path);
            $url = drive_archive::folder_url($p['termfolder'], $p['classfolder']);
            $log("Uploaded to Drive: {$path}" . ($url ? " ({$url})" : ''));
            clone_jobs::update($jobid, ['status' => clone_jobs::DONE, 'timefinished' => time()]);
            $log('Done.');
            self::notify($requester, "Đã lưu đề thi lên Drive: {$course->shortname}",
                "Đề thi + đáp án và bài làm của " . count($answers) . " sinh viên đã được lưu vào:\n{$path}\n{$url}");
        } catch (\Throwable $e) {
            $log('FAILED: ' . $e->getMessage());
            clone_jobs::update($jobid, ['status' => clone_jobs::FAILED, 'timefinished' => time()]);
            self::notify($requester, 'Lưu đề thi lên Drive thất bại', $e->getMessage());
        } finally {
            fulldelete($dir);
        }
    }

    private static function notify(\stdClass $user, string $subject, string $body): void {
        $m = new \core\message\message();
        $m->component = 'local_moopsext';
        $m->name = 'clonecompleted';
        $m->userfrom = \core_user::get_noreply_user();
        $m->userto = $user;
        $m->notification = 1;
        $m->subject = $subject;
        $m->fullmessage = $body;
        $m->fullmessageformat = FORMAT_PLAIN;
        $m->fullmessagehtml = '';
        $m->smallmessage = $subject;
        try {
            message_send($m);
        } catch (\Throwable $e) {
            mtrace('local_moopsext: notification failed: ' . $e->getMessage());
        }
    }
}

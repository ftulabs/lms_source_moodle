<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/questionlib.php');

/**
 * One plain-text file per student with every question and their answer, in the format already
 * used in the exam archive on Drive ("<HỌ TÊN> - <MSSV>.txt"):
 *
 *   Họ tên: ... / Mã SV: ... / Email: ... / ====
 *   CÂU n / ---- / question text / "Các lựa chọn:" options / "Bài làm:" answer
 */
class answer_export {

    const RULE = '======================================================================';
    const THIN = '----------------------------------------------------------------------';

    /** Student id = the 10-digit number in username/email (k63.0000000001@ftu.edu.vn), else idnumber/username. */
    public static function mssv(\stdClass $user): string {
        foreach ([$user->username, $user->email, $user->idnumber ?? ''] as $s) {
            if (preg_match('/(\d{10})/', (string)$s, $m)) {
                return $m[1];
            }
        }
        return (string)($user->idnumber ?: $user->username);
    }

    /**
     * @param int[] $quizids quizzes of the exam (e.g. theory + coding); answers are concatenated
     * @param int $courseid when given, only users with the student role in it (no staff test attempts)
     * @return array [userid => ['filename' => ..., 'text' => ..., 'user' => stdClass]]
     */
    public static function export(array $quizids, int $courseid = 0): array {
        global $DB;
        $students = $courseid ? grade_sheet::students($courseid) : null;
        [$insql, $params] = $DB->get_in_or_equal($quizids);
        $attempts = $DB->get_records_sql("
            SELECT qa.id, qa.quiz, qa.userid, qa.uniqueid, qa.attempt
              FROM {quiz_attempts} qa
             WHERE qa.quiz {$insql} AND qa.state = 'finished' AND qa.preview = 0
          ORDER BY qa.userid, qa.quiz, qa.attempt", $params);
        $byuser = [];
        foreach ($attempts as $a) {
            if ($students !== null && !isset($students[$a->userid])) {
                continue;
            }
            // Keep the last finished attempt per quiz.
            $byuser[$a->userid][$a->quiz] = $a;
        }
        $order = array_flip($quizids);
        $out = [];
        foreach ($byuser as $userid => $perquiz) {
            uksort($perquiz, fn($x, $y) => $order[$x] <=> $order[$y]);
            $user = $DB->get_record('user', ['id' => $userid], '*', MUST_EXIST);
            $lines = ['Họ tên: ' . grade_sheet::clean_name(fullname($user)), 'Mã SV: ' . self::mssv($user), 'Email: ' . $user->email, self::RULE, ''];
            $n = 0;
            foreach ($perquiz as $attempt) {
                $quba = \question_engine::load_questions_usage_by_activity($attempt->uniqueid);
                foreach ($quba->get_slots() as $slot) {
                    $n++;
                    array_push($lines, ...self::question_block($n, $quba->get_question_attempt($slot)));
                }
            }
            $name = trim(preg_replace('/[\\\\\/:*?"<>|]+/', ' ', grade_sheet::clean_name(fullname($user))));
            $out[$userid] = [
                'filename' => "{$name} - " . self::mssv($user) . '.txt',
                'text' => implode("\n", $lines) . "\n",
                'user' => $user,
            ];
        }
        return $out;
    }

    private static function question_block(int $n, \question_attempt $qa): array {
        $q = $qa->get_question();
        $lines = ["CÂU {$n}", self::THIN, self::text($q->questiontext), ''];
        $data = $qa->get_last_qt_data();
        $qtype = $q->get_type_name();
        if ($qtype === 'multichoice') {
            $order = $q->get_order($qa);
            $lines[] = 'Các lựa chọn:';
            foreach ($order as $ansid) {
                $lines[] = '  - ' . self::text($q->answers[$ansid]->answer);
            }
            $lines[] = '';
            $lines[] = 'Bài làm:';
            $picked = [];
            if ($q instanceof \qtype_multichoice_single_question) {
                if (isset($data['answer']) && $data['answer'] !== '' && isset($order[(int)$data['answer']])) {
                    $picked[] = $order[(int)$data['answer']];
                }
            } else {
                foreach ($order as $i => $ansid) {
                    if (!empty($data['choice' . $i])) {
                        $picked[] = $ansid;
                    }
                }
            }
            foreach ($picked as $ansid) {
                $lines[] = '  - ' . self::text($q->answers[$ansid]->answer);
            }
            if (!$picked) {
                $lines[] = '  (không trả lời)';
            }
        } else if ($qtype === 'truefalse') {
            $lines[] = 'Bài làm:';
            $lines[] = isset($data['answer']) && $data['answer'] !== '' ? ((int)$data['answer'] ? 'True' : 'False')
                : '(không trả lời)';
        } else if ($qtype === 'coderunner') {
            $lines[] = 'Bài làm:';
            $code = rtrim((string)($data['answer'] ?? ''));
            $lines[] = $code !== '' ? $code : '(không trả lời)';
        } else {
            $lines[] = 'Bài làm:';
            $summary = $qa->get_response_summary();
            $lines[] = $summary !== null && $summary !== '' ? $summary : '(không trả lời)';
        }
        $lines[] = '';
        $lines[] = '';
        return $lines;
    }

    private static function text(string $html): string {
        return trim(html_to_text(str_replace('@@PLUGINFILE@@/', '', $html), 0, false));
    }
}

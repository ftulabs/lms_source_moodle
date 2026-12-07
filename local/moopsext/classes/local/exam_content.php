<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/questionlib.php');

/**
 * Structured content of an exam paper (one or more quizzes, e.g. theory + coding) for the
 * docx renderer: header metadata + questions with points on a 10-point scale.
 */
class exam_content {

    /**
     * @param int[] $quizids quizzes of ONE paper, in the order they should appear
     * @param array $overrides header fields the teacher set (khoa, bomon, khoahoc, approvertitle, ...)
     */
    public static function paper(array $quizids, array $overrides): array {
        global $DB;
        $quizzes = [];
        foreach ($quizids as $id) {
            $quizzes[] = $DB->get_record('quiz', ['id' => $id], '*', MUST_EXIST);
        }
        $course = get_course($quizzes[0]->course);
        foreach ($quizzes as $q) {
            if ((int)$q->course !== (int)$course->id) {
                throw requester::error('All quizzes of one paper must belong to the same course.');
            }
        }
        $slots = [];
        foreach ($quizzes as $quiz) {
            foreach (self::slots((int)$quiz->id) as $s) {
                $slots[] = $s;
            }
        }
        if (!$slots) {
            throw requester::error('These quizzes have no questions yet.');
        }
        $total = array_sum(array_column($slots, 'maxmark'));
        $items = [];
        foreach ($slots as $s) {
            $items[] = self::question((int)$s['questionid'], round($s['maxmark'] * 10 / $total, 2), (int)$quizzes[0]->id);
        }
        $first = $quizzes[0];
        return [
            'header' => self::header($course, $first, array_sum(array_column($quizzes, 'timelimit')), $overrides),
            'items' => $items,
        ];
    }

    private static function slots(int $quizid): array {
        global $DB;
        return array_values(array_map(fn($r) => ['questionid' => (int)$r->questionid, 'maxmark' => (float)$r->maxmark],
            $DB->get_records_sql("
                SELECT s.slot, s.maxmark, qv.questionid
                  FROM {quiz_slots} s
                  JOIN {question_references} r ON r.component = 'mod_quiz' AND r.questionarea = 'slot' AND r.itemid = s.id
                  JOIN {question_versions} qv ON qv.questionbankentryid = r.questionbankentryid
                 WHERE s.quizid = ?
                   AND qv.version = COALESCE(r.version, (SELECT MAX(v2.version) FROM {question_versions} v2
                                                          WHERE v2.questionbankentryid = r.questionbankentryid))
              ORDER BY s.slot", [$quizid])));
    }

    /**
     * The bank usually stores the right option first and Moodle shuffles per attempt; the printed
     * paper shuffles too (seeded by paper + question, so the paper and its key always agree).
     */
    private static function question(int $qid, float $points, int $salt): array {
        global $DB;
        $q = \question_bank::load_question($qid);
        $item = [
            'qtype' => $q->qtype->name(),
            'name' => $q->name,
            'points' => $points,
            'html' => self::clean_html($q->questiontext),
        ];
        if ($item['qtype'] === 'multichoice') {
            $item['single'] = (bool)$q->single;
            $item['options'] = array_values(array_map(fn($a) => [
                'html' => self::clean_html($a->answer), 'correct' => (float)$a->fraction > 0,
            ], $q->answers));
            if (!empty($q->shuffleanswers)) {
                mt_srand(crc32("{$salt}-{$qid}"));
                for ($j = count($item['options']) - 1; $j > 0; $j--) {
                    $k = mt_rand(0, $j);
                    [$item['options'][$j], $item['options'][$k]] = [$item['options'][$k], $item['options'][$j]];
                }
            }
        } else if ($item['qtype'] === 'truefalse') {
            $item['single'] = true;
            $item['options'] = [
                ['html' => 'Đúng', 'correct' => (bool)$q->rightanswer],
                ['html' => 'Sai', 'correct' => !$q->rightanswer],
            ];
        } else if ($item['qtype'] === 'coderunner') {
            $opts = $DB->get_record('question_coderunner_options', ['questionid' => $qid]);
            $item['language'] = (string)$opts->coderunnertype;
            $item['reference'] = (string)$opts->answer;
            $item['tests'] = array_values(array_map(fn($t) => [
                'code' => (string)$t->testcode, 'stdin' => (string)$t->stdin, 'expected' => (string)$t->expected,
                'hidden' => $t->display === 'HIDE', 'example' => (int)$t->useasexample === 1,
            ], $DB->get_records('question_coderunner_tests', ['questionid' => $qid], 'testtype, id')));
        }
        return $item;
    }

    /** Drop images (rendered as a placeholder) and Moodle file tokens; the renderer handles the rest. */
    private static function clean_html(string $html): string {
        $html = preg_replace('/<img\b[^>]*>/i', '<i>[Hình minh hoạ – xem trên Moodle]</i>', $html);
        return str_replace('@@PLUGINFILE@@/', '', $html);
    }

    private static function header(\stdClass $course, \stdClass $quiz, int $seconds, array $o): array {
        global $DB;
        $cat = $DB->get_record('course_categories', ['id' => $course->category], 'name, description');
        $subject = trim(html_to_text(preg_split('#</p>#i', (string)$cat->description)[0] ?? '', 0, false));
        $term = self::term($course->shortname);
        $default = [
            'truong' => 'TRƯỜNG ĐẠI HỌC NGOẠI THƯƠNG',
            'khoa' => 'KHOA CN&KHDL',
            'bomon' => 'BỘ KHMT&KHDL',
            'monhoc' => \core_text::strtoupper($subject ?: $course->fullname) . " ({$cat->name})",
            'giaidoan' => $term['giaidoan'],
            'hocky' => $term['hocky'],
            'namhoc' => $term['namhoc'],
            'he' => 'Chính Quy',
            'khoahoc' => $course->shortname,
            'ngaythi' => $quiz->timeopen ? userdate($quiz->timeopen, '%d/%m/%Y') : '',
            'cathi' => $quiz->timeopen ? userdate($quiz->timeopen, '%Hh%M') : '',
            'thoigian' => (string)round($seconds / 60),
            'de' => '',
            'approvertitle' => (string)(get_config('local_moopsext', 'approvertitle') ?: 'TRƯỞNG BỘ MÔN'),
            'approvername' => (string)get_config('local_moopsext', 'approvername'),
            'yeucau' => '',
            'tailieu' => false,
            'examtitle' => 'ĐỀ THI KẾT THÚC HỌC PHẦN',
        ];
        foreach ($o as $k => $v) {
            if (array_key_exists($k, $default) && $v !== '' && $v !== null) {
                $default[$k] = $v;
            }
        }
        return $default;
    }

    /** "TIN314(2627-HK1)GD1.1" -> Giai đoạn 1, Học kỳ I, 2026 – 2027. Unknown parts stay blank. */
    public static function term(string $shortname): array {
        $out = ['giaidoan' => '', 'hocky' => '', 'namhoc' => '', 'ky' => 0, 'y1' => 0];
        if (preg_match('/\((\d{2})(\d{2})[.\-\s]*(?:HK)?\s*(\d)?[^)]*\)/iu', $shortname, $m)) {
            $out['y1'] = 2000 + (int)$m[1];
            $out['namhoc'] = sprintf('%d – %d', 2000 + (int)$m[1], 2000 + (int)$m[2]);
            $out['ky'] = (int)($m[3] ?? 0);
        }
        if (preg_match('/\)\s*(?:GD|GĐ)\.?\s*(\d)/iu', $shortname, $m)) {
            $out['giaidoan'] = $m[1];
        } else if (preg_match('/\)\s*He\b/iu', $shortname)) {
            $out['giaidoan'] = '3';
            $out['ky'] = 3;
        }
        $out['hocky'] = [1 => 'I', 2 => 'II', 3 => 'Hè'][$out['ky']] ?? '';
        return $out;
    }
}

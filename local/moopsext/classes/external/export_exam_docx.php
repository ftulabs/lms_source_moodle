<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\exam_content;
use local_moopsext\local\renderer;
use local_moopsext\local\requester;
use local_moopsext\local\ws;

/**
 * Final exam paper + answer key as .docx in the FTU format (header, Phần I trắc nghiệm,
 * Phần II tự luận, approval blocks). One paper = one or more quizzes (e.g. theory + coding).
 */
class export_exam_docx extends external_api {

    public static function header_parameters(): array {
        $opt = fn($d) => new external_value(PARAM_TEXT, $d, VALUE_DEFAULT, '');
        return [
            'de' => $opt('Paper number shown as "Đề số"'),
            'khoahoc' => $opt('"Khóa" line (default: course short name)'),
            'he' => $opt('"Hệ" (default Chính Quy)'),
            'ngaythi' => $opt('Exam date dd/mm/yyyy (default: quiz open date)'),
            'cathi' => $opt('Exam time, e.g. 9h15 (default: quiz open time)'),
            'thoigian' => $opt('Duration in minutes (default: quiz time limit)'),
            'approvertitle' => $opt('Approver title (default TRƯỞNG BỘ MÔN)'),
            'approvername' => $opt('Approver name printed under the signature'),
            'yeucau' => $opt('General instruction line ("Yêu cầu chung: ...")'),
            'monhoc' => $opt('Subject line (default from the course category)'),
        ];
    }

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'quizids' => new external_multiple_structure(new external_value(PARAM_INT, 'Quiz id'), 'Quizzes of ONE paper'),
            'tailieu' => new external_value(PARAM_BOOL, 'Students may use materials', VALUE_DEFAULT, false),
        ] + self::header_parameters());
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'filename' => new external_value(PARAM_RAW, 'File name'),
            'contentbase64' => new external_value(PARAM_RAW, 'The .docx, base64'),
            'summary' => new external_value(PARAM_RAW, 'What is in the file'),
        ]);
    }

    public static function execute($requesteremail, $quizids, $tailieu = false, $de = '', $khoahoc = '', $he = '',
            $ngaythi = '', $cathi = '', $thoigian = '', $approvertitle = '', $approvername = '', $yeucau = '',
            $monhoc = ''): array {
        global $DB;
        $names = array_keys(self::header_parameters());
        $p = self::validate_parameters(self::execute_parameters(), compact('requesteremail', 'quizids', 'tailieu',
            'de', 'khoahoc', 'he', 'ngaythi', 'cathi', 'thoigian', 'approvertitle', 'approvername', 'yeucau', 'monhoc'));
        if (!$p['quizids']) {
            throw requester::error('Give at least one quiz id.');
        }
        $courseid = (int)$DB->get_field('quiz', 'course', ['id' => $p['quizids'][0]], MUST_EXIST);
        [, $course] = ws::teacher_course($p['requesteremail'], $courseid);
        $quizids = array_map('intval', $p['quizids']);
        $kind = ws::exam_kind($course->id, $quizids);
        $overrides = array_intersect_key($p, array_flip($names)) + ['tailieu' => (bool)$p['tailieu']]
            + ($kind === 'midterm' ? ['examtitle' => ws::MIDTERM_TITLE] : []);
        $content = exam_content::paper($quizids, $overrides);
        $label = $p['de'] !== '' ? " - Đề {$p['de']}" : '';
        $prefix = $kind === 'midterm' ? 'Đề kiểm tra giữa kỳ + Đáp án' : 'Đề thi + Đáp án';
        $file = renderer::render('exam', $content, "{$prefix} - {$course->shortname}{$label}.docx");
        $theory = count(array_filter($content['items'], fn($i) => in_array($i['qtype'], ['multichoice', 'truefalse'])));
        $coding = count($content['items']) - $theory;
        $noref = count(array_filter($content['items'], fn($i) => $i['qtype'] === 'coderunner' && trim($i['reference']) === ''));
        return [
            'filename' => basename($file),
            'contentbase64' => base64_encode(file_get_contents($file)),
            'summary' => "Đề thi + đáp án: {$theory} câu trắc nghiệm, {$coding} câu tự luận"
                . ($noref ? "; {$noref} câu lập trình chưa có lời giải mẫu (đáp án ghi test case)" : '') . '.',
        ];
    }
}

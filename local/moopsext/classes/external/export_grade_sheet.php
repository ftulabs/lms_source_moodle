<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\grade_sheet;
use local_moopsext\local\renderer;
use local_moopsext\local\ws;

/**
 * Grade sheet in the Phòng QLĐT layout. CC / KTGK / Điểm thi are formulas over the course's
 * grade items, written by the assistant from what the teacher says, e.g.
 *   thi = "[Final Exam]"   or   cc = "avg([Quiz *])", gk = "[Midterm*]", thi = "0.7*[Final Exam] + 0.3*[Project]"
 * Items are scaled to 10. An empty formula leaves that column (and the course grade) blank.
 */
class export_grade_sheet extends external_api {

    public static function execute_parameters(): external_function_parameters {
        $f = fn($d) => new external_value(PARAM_RAW_TRIMMED, $d, VALUE_DEFAULT, '');
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'cc' => $f('Formula for Điểm CC (chuyên cần)'),
            'gk' => $f('Formula for Điểm KTGK (giữa kỳ)'),
            'thi' => $f('Formula for Điểm thi (cuối kỳ)'),
            'wcc' => new external_value(PARAM_FLOAT, 'CC weight %', VALUE_DEFAULT, 10),
            'wgk' => new external_value(PARAM_FLOAT, 'KTGK weight %', VALUE_DEFAULT, 30),
            'wthi' => new external_value(PARAM_FLOAT, 'Điểm thi weight %', VALUE_DEFAULT, 60),
            'ngaythi' => $f('Ngày thi'),
            'ngaynop' => $f('Ngày nộp điểm'),
            'tothi' => $f('Tổ thi (default 001)'),
            'dryrun' => new external_value(PARAM_BOOL, '1 = preview, 0 = produce the files', VALUE_DEFAULT, true),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'preview' => new external_value(PARAM_RAW, 'Rows as text (all students)'),
            'stats' => new external_value(PARAM_RAW, 'Counts and means'),
            'used' => new external_multiple_structure(new external_value(PARAM_TEXT, 'Grade item used')),
            'warnings' => new external_multiple_structure(new external_value(PARAM_TEXT, 'Warning')),
            'xlsxname' => new external_value(PARAM_RAW, 'File name', VALUE_OPTIONAL),
            'xlsxbase64' => new external_value(PARAM_RAW, 'Grade sheet .xlsx, base64', VALUE_OPTIONAL),
            'csv' => new external_value(PARAM_RAW, 'Same data as CSV (UTF-8)', VALUE_OPTIONAL),
        ]);
    }

    public static function execute($requesteremail, $courseid, $cc = '', $gk = '', $thi = '', $wcc = 10, $wgk = 30,
            $wthi = 60, $ngaythi = '', $ngaynop = '', $tothi = '', $dryrun = true): array {
        $p = self::validate_parameters(self::execute_parameters(), compact('requesteremail', 'courseid', 'cc', 'gk', 'thi',
            'wcc', 'wgk', 'wthi', 'ngaythi', 'ngaynop', 'tothi', 'dryrun'));
        [$teacher, $course] = ws::teacher_course($p['requesteremail'], $p['courseid']);
        $weights = ['cc' => $p['wcc'], 'gk' => $p['wgk'], 'thi' => $p['wthi']];
        $sheet = grade_sheet::build($course->id, ['cc' => $p['cc'], 'gk' => $p['gk'], 'thi' => $p['thi']], $weights);
        $fmt = fn($v) => $v === null ? '' : number_format($v, 1, '.', '');
        $lines = [];
        $csv = ["STT,Mã SV,Họ đệm,Tên,Điểm CC,Điểm KTGK,Điểm thi,Điểm HP (số),Điểm HP (chữ),Ghi chú"];
        foreach ($sheet['rows'] as $i => $r) {
            $lines[] = sprintf('%3d %s %-28s CC=%s GK=%s Thi=%s HP=%s %s', $i + 1, $r['mssv'], "{$r['hodem']} {$r['ten']}",
                $fmt($r['cc']), $fmt($r['gk']), $fmt($r['thi']), $fmt($r['hp']), $r['ghichu']);
            $csv[] = implode(',', array_map(fn($v) => '"' . str_replace('"', '""', (string)$v) . '"', [
                $i + 1, $r['mssv'], $r['hodem'], $r['ten'], $fmt($r['cc']), $fmt($r['gk']), $fmt($r['thi']), $fmt($r['hp']),
                self::words($r['hp']), $r['ghichu']]));
        }
        $hp = array_filter(array_column($sheet['rows'], 'hp'), fn($v) => $v !== null);
        $stats = sprintf('%d students; course grade computed for %d; mean %s; below 4.0: %d. Formulas: CC=%s | KTGK=%s | Thi=%s; weights %s/%s/%s.',
            count($sheet['rows']), count($hp), $hp ? number_format(array_sum($hp) / count($hp), 2) : '-',
            count(array_filter($hp, fn($v) => $v < 4)), $p['cc'] ?: '(blank)', $p['gk'] ?: '(blank)', $p['thi'] ?: '(blank)',
            $p['wcc'], $p['wgk'], $p['wthi']);
        $out = ['preview' => implode("\n", $lines), 'stats' => $stats, 'used' => $sheet['used'], 'warnings' => $sheet['warnings']];
        if (!$p['dryrun']) {
            $header = grade_sheet::header($course, fullname($teacher), array_filter([
                'ngaythi' => $p['ngaythi'], 'ngaynop' => $p['ngaynop'], 'tothi' => $p['tothi']]));
            $file = renderer::render('gradesheet', ['header' => $header, 'weights' => $weights, 'rows' => $sheet['rows']],
                "Bảng điểm - {$course->shortname}.xlsx");
            $out['xlsxname'] = basename($file);
            $out['xlsxbase64'] = base64_encode(file_get_contents($file));
            $out['csv'] = "\xEF\xBB\xBF" . implode("\r\n", $csv) . "\r\n";
        }
        return $out;
    }

    /** Same wording as the registrar sheet: 9.3 -> "Chín phẩy ba". */
    public static function words(?float $x): string {
        if ($x === null) {
            return '';
        }
        $d = ['Không', 'Một', 'Hai', 'Ba', 'Bốn', 'Năm', 'Sáu', 'Bảy', 'Tám', 'Chín', 'Mười'];
        $x = round($x + 1e-9, 1);
        $whole = (int)floor($x);
        $dec = (int)round(($x - $whole) * 10);
        return $d[$whole] . ' phẩy ' . \core_text::strtolower($d[$dec]);
    }
}

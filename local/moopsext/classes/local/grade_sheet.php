<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/gradelib.php');

/**
 * Builds the Phòng QLĐT grade sheet (Bảng điểm tổng hợp đánh giá học phần) from teacher-given
 * formulas over the course's grade items. The teacher decides what CC / KTGK / Điểm thi mean;
 * an empty formula leaves that column blank.
 */
class grade_sheet {

    /** Grade items of the course: [id => ['name' => ..., 'max' => ..., 'min' => ...]]. */
    public static function items(int $courseid): array {
        $out = [];
        foreach (\grade_item::fetch_all(['courseid' => $courseid]) ?: [] as $gi) {
            if ($gi->gradetype != GRADE_TYPE_VALUE) {
                continue;
            }
            $name = $gi->itemtype === 'course' ? 'Course total' : ($gi->itemtype === 'category'
                ? 'Category total: ' . ($gi->get_item_category()->fullname ?? '') : (string)$gi->itemname);
            if ($name === '') {
                continue;
            }
            $out[(int)$gi->id] = ['name' => $name, 'max' => (float)$gi->grademax, 'min' => (float)$gi->grademin,
                'type' => $gi->itemtype . ($gi->itemmodule ? "/{$gi->itemmodule}" : '')];
        }
        return $out;
    }

    /** Active students (role student) of the course. */
    public static function students(int $courseid): array {
        global $DB;
        $context = \context_course::instance($courseid);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        return get_role_users($roleid, $context, false, 'u.id, u.username, u.email, u.idnumber, u.firstname, u.lastname, '
            . 'u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename', 'u.lastname, u.firstname', true);
    }

    /**
     * @param array $f ['cc' => formula, 'gk' => formula, 'thi' => formula]
     * @param array $w ['cc' => 10, 'gk' => 30, 'thi' => 60] percentages
     * @return array ['rows' => [...], 'warnings' => [...], 'used' => [...]]
     */
    public static function build(int $courseid, array $f, array $w): array {
        global $DB;
        if (abs(array_sum($w) - 100) > 0.01) {
            throw requester::error('Weights must add up to 100 %.');
        }
        $items = self::items($courseid);
        $students = self::students($courseid);
        if (!$students) {
            throw requester::error('This course has no enrolled students.');
        }
        $grades = [];
        if ($items) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($items));
            foreach ($DB->get_recordset_select('grade_grades', "itemid {$insql} AND finalgrade IS NOT NULL", $params,
                    '', 'id, itemid, userid, finalgrade') as $g) {
                $it = $items[$g->itemid];
                $range = $it['max'] - $it['min'];
                $grades[$g->userid][$g->itemid] = $range > 0 ? ($g->finalgrade - $it['min']) / $range * 10 : 0.0;
            }
        }
        $rows = [];
        $warnings = [];
        $used = [];
        foreach ($students as $u) {
            $lookup = function(string $pattern) use ($items, $grades, $u): array {
                $re = '/^' . str_replace('\*', '.*', preg_quote(\core_text::strtolower(trim($pattern)), '/')) . '$/u';
                $out = [];
                foreach ($items as $id => $it) {
                    if (preg_match($re, \core_text::strtolower($it['name']))) {
                        $out[$it['name']] = $grades[$u->id][$id] ?? null;
                    }
                }
                return $out;
            };
            $vals = [];
            $missing = [];
            foreach (['cc', 'gk', 'thi'] as $k) {
                if (trim((string)$f[$k]) === '') {
                    $vals[$k] = null;
                    continue;
                }
                $ev = new grade_formula($lookup);
                try {
                    $vals[$k] = round(max(0.0, min(10.0, $ev->evaluate($f[$k]))) + 1e-9, 1);
                } catch (\InvalidArgumentException $e) {
                    throw requester::error(strtoupper($k) . ' formula: ' . $e->getMessage());
                }
                $missing += $ev->missing;
                $used += $ev->used;
            }
            $hp = null;
            if ($vals['cc'] !== null && $vals['gk'] !== null && $vals['thi'] !== null) {
                $hp = round(($vals['cc'] * $w['cc'] + $vals['gk'] * $w['gk'] + $vals['thi'] * $w['thi']) / 100 + 1e-9, 1);
            }
            [$hodem, $ten] = self::split_name(fullname($u));
            $rows[] = [
                'mssv' => answer_export::mssv($u), 'hodem' => $hodem, 'ten' => $ten,
                'cc' => $vals['cc'], 'gk' => $vals['gk'], 'thi' => $vals['thi'], 'hp' => $hp,
                'ghichu' => $missing ? 'Thiếu điểm: ' . implode(', ', array_keys($missing)) : '',
            ];
            if ($missing) {
                $warnings[] = fullname($u) . ' (' . answer_export::mssv($u) . '): no grade in ' . implode(', ', array_keys($missing))
                    . ' (counted as 0)';
            }
        }
        return ['rows' => $rows, 'warnings' => $warnings, 'used' => array_keys($used)];
    }

    /** "Nguyễn Thị Ngọc Hà" -> ["NGUYỄN THỊ NGỌC", "HÀ"] (registrar style, upper case). */
    public static function split_name(string $full): array {
        $parts = preg_split('/\s+/u', self::clean_name($full));
        $ten = array_pop($parts) ?? '';
        return [\core_text::strtoupper(implode(' ', $parts)), \core_text::strtoupper($ten)];
    }

    /** Drop Google-sync prefixes such as "K62.FTU" or "2026.HTQT" (any leading token with a digit or a dot). */
    public static function clean_name(string $full): string {
        $parts = preg_split('/\s+/u', trim($full));
        while (count($parts) > 1 && preg_match('/[\d.]/u', $parts[0])) {
            array_shift($parts);
        }
        return implode(' ', $parts);
    }

    /** Header for the renderer. */
    public static function header(\stdClass $course, string $teacher, array $o): array {
        global $DB;
        $cat = $DB->get_record('course_categories', ['id' => $course->category], 'name, description');
        $subject = trim(html_to_text(preg_split('#</p>#i', (string)$cat->description)[0] ?? '', 0, false));
        $t = exam_content::term($course->shortname);
        return [
            'hocky' => $o['hocky'] ?? ($t['ky'] ? (string)$t['ky'] : ''),
            'namhoc' => $o['namhoc'] ?? ($t['y1'] ? $t['y1'] . ' - ' . ($t['y1'] + 1) : ''),
            'monhoc' => $o['monhoc'] ?? ($subject ?: $course->fullname),
            'nhomthi' => $o['nhomthi'] ?? $course->shortname,
            'tothi' => $o['tothi'] ?? '001',
            'ngaythi' => $o['ngaythi'] ?? '',
            'ngaynop' => $o['ngaynop'] ?? '',
            'giaovien' => $teacher,
        ];
    }
}

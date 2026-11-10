<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Validates a "new course from template" request and builds its preview.
 * Shared by the web-service function (dry run + queue) and the adhoc task.
 */
class clone_request {

    const TEMPLATE_PREFIX = 'template:';

    public static function timezone(): \DateTimeZone {
        return \core_date::get_server_timezone_object();
    }

    /** Courses whose idnumber starts with "template:". */
    public static function templates(): array {
        global $DB;
        return $DB->get_records_select('course', $DB->sql_like('idnumber', '?'), [self::TEMPLATE_PREFIX . '%'],
            'fullname', 'id, shortname, fullname, idnumber, category');
    }

    public static function template(int $templateid): \stdClass {
        global $DB;
        $course = $DB->get_record('course', ['id' => $templateid], 'id, shortname, fullname, idnumber, category');
        if (!$course || strpos((string)$course->idnumber, self::TEMPLATE_PREFIX) !== 0) {
            throw requester::error("Course {$templateid} is not a template. Use list_templates to see the allowed ones.");
        }
        return $course;
    }

    /**
     * Validate raw parameters. Returns the normalised parameter array stored with the job.
     */
    public static function normalise(array $raw, \stdClass $template): array {
        global $DB;

        $fullname = trim(clean_param($raw['fullname'], PARAM_TEXT));
        $shortname = trim(clean_param($raw['shortname'], PARAM_TEXT));
        if ($fullname === '' || \core_text::strlen($fullname) > 254) {
            throw requester::error('Full name is required (max 254 characters).');
        }
        if ($shortname === '' || \core_text::strlen($shortname) > 100) {
            throw requester::error('Short name is required (max 100 characters).');
        }
        if ($DB->record_exists('course', ['shortname' => $shortname]) || clone_jobs::shortname_pending($shortname)) {
            throw requester::error("Short name '{$shortname}' is already used by another course. Pick another one.");
        }
        $key = trim((string)$raw['enrolkey']);
        if ($key === '' || \core_text::strlen($key) > 50) {
            throw requester::error('Enrolment key is required (max 50 characters).');
        }
        $opendays = (int)$raw['opendaysbefore'];
        if ($opendays < 0 || $opendays > 14) {
            throw requester::error('opendaysbefore must be between 0 and 14.');
        }
        $count = (int)$raw['sessions'] ?: course_plan::lecture_count((int)$template->id);
        if ($count < 1) {
            throw requester::error('This template has no lecture sections, so the number of sessions must be given.');
        }
        $slots = array_map(fn($s) => ['weekday' => (int)$s['weekday'], 'time' => (string)$s['time']], $raw['slots']);

        $p = [
            'templateid' => (int)$template->id,
            'fullname' => $fullname,
            'shortname' => $shortname,
            'startdate' => trim($raw['startdate']),
            'enddate' => trim((string)$raw['enddate']),
            'slots' => $slots,
            'sessions' => $count,
            'skipdates' => array_values(array_map('trim', $raw['skipdates'])),
            'opendaysbefore' => $opendays,
            'enrolkey' => $key,
        ];
        $tz = self::timezone();
        $sessions = self::sessions_for($p, $tz);
        if ($p['enddate'] !== '' && schedule::parse_date($p['enddate'], $tz)->getTimestamp() <= end($sessions)) {
            throw requester::error('End date must be after the last session.');
        }
        return $p;
    }

    /** Session timestamps for normalised params; schedule errors become user-facing errors. */
    public static function sessions_for(array $p, \DateTimeZone $tz): array {
        try {
            return schedule::sessions($p['startdate'], $p['slots'], (int)$p['sessions'], $p['skipdates'], $tz);
        } catch (\InvalidArgumentException $e) {
            throw requester::error('Schedule: ' . $e->getMessage());
        }
    }

    /** Human-readable preview of what the clone will do, built against the template. */
    public static function preview(array $p, \DateTimeZone $tz): array {
        $sessions = self::sessions_for($p, $tz);
        $plan = course_plan::build((int)$p['templateid'], $sessions, (int)$p['opendaysbefore'], $tz);
        $lines = [];
        foreach ($plan['sections'] as $row) {
            $name = $row['name'] !== '' ? $row['name'] : "Section {$row['section']}";
            if ($row['kind'] === section_rules::LECTURE) {
                $lines[] = sprintf('Session %2d %s | %s | %s | %d quiz(zes) open at class time, 1 attempt',
                    $row['session'], userdate($row['sessionts'], '%a %d/%m/%Y %H:%M'), $name,
                    $row['gatets'] ? 'visible from ' . userdate($row['gatets'], '%d/%m %H:%M') : 'visible now',
                    count($row['quizzes']));
            } else if ($row['kind'] === section_rules::EXAM) {
                $lines[] = "Hidden (exam)  | {$name}";
                foreach ($row['quizzes'] as $q) {
                    $lines[] = '               |   ' . $q['name'] . ': ' . (exam_rules::is_mock($q['name'])
                        ? 'mock/practice, copied unchanged'
                        : 'old questions removed, exam rules applied (1 attempt, new password, SEB) - fill it with the exam builder');
                }
            } else {
                $lines[] = "Unchanged      | {$name}";
            }
        }
        $extra = array_slice($sessions, $plan['lecturecount']);
        foreach ($extra as $i => $ts) {
            $lines[] = sprintf('Session %2d %s | (no lecture section; e.g. review/exam day)',
                $plan['lecturecount'] + $i + 1, userdate($ts, '%a %d/%m/%Y %H:%M'));
        }
        return [
            'sessions' => array_map(fn($ts) => userdate($ts, '%a %d/%m/%Y %H:%M'), $sessions),
            'lines' => $lines,
            'warnings' => $plan['warnings'],
        ];
    }
}

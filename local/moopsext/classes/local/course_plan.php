<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/mod/quiz/lib.php');

/**
 * Maps a session calendar onto a course's sections and applies it.
 *
 * Rules (CREATE_COURSE.md):
 *  - lecture section k  <-> session k. The first lecture is open immediately; later ones
 *    open at local midnight $opendaysbefore days before their session.
 *  - every quiz in lecture section k opens at session k's start, never closes, 1 attempt.
 *  - exam sections (midterm/final) are hidden; their quizzes keep the template settings.
 *  - other sections are untouched.
 *
 * build() is read-only so it can serve the dry-run preview (on the template) and the real
 * run (on the restored copy, whose quiz ids differ).
 */
class course_plan {

    public static function build(int $courseid, array $sessions, int $opendaysbefore, \DateTimeZone $tz): array {
        global $DB;

        $sections = $DB->get_records('course_sections', ['course' => $courseid], 'section', 'id, section, name');
        $quizzes = self::quizzes_by_section($courseid);

        $out = [];
        $warnings = [];
        $lecture = 0;
        $last = count($sessions);
        foreach ($sections as $s) {
            if ((int)$s->section === 0) {
                continue;
            }
            $kind = section_rules::classify((string)$s->name);
            $row = [
                'section' => (int)$s->section,
                'name' => (string)$s->name,
                'kind' => $kind,
                'session' => 0,
                'sessionts' => 0,
                'gatets' => 0,
                'quizzes' => $quizzes[$s->id] ?? [],
            ];
            if ($kind === section_rules::LECTURE) {
                $lecture++;
                $k = min($lecture, $last);
                if ($lecture > $last) {
                    $warnings[] = "'{$s->name}' has no session of its own (only {$last} sessions); it opens with session {$last}.";
                }
                $row['session'] = $k;
                $row['sessionts'] = $sessions[$k - 1];
                $row['gatets'] = $lecture === 1 ? 0 : schedule::midnight_before($sessions[$k - 1], $opendaysbefore, $tz);
            }
            $out[] = $row;
        }
        if ($lecture === 0) {
            $warnings[] = 'No lecture sections found (names like "Lecture 01", "Bài 1", "Buổi 1"); no drip release or quiz dates were set.';
        }
        return ['sections' => $out, 'lecturecount' => $lecture, 'warnings' => $warnings];
    }

    /** Count lecture sections without loading quizzes (used to default the session count). */
    public static function lecture_count(int $courseid): int {
        global $DB;
        $n = 0;
        foreach ($DB->get_fieldset_select('course_sections', 'name', 'course = ? AND section > 0', [$courseid]) as $name) {
            if (section_rules::classify((string)$name) === section_rules::LECTURE) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * Apply a plan built on the same course. Returns log lines.
     */
    public static function apply(int $courseid, array $plan): array {
        global $DB;
        $log = [];
        foreach ($plan['sections'] as $row) {
            if ($row['kind'] === section_rules::LECTURE) {
                $availability = $row['gatets'] ? json_encode([
                    'op' => '&',
                    'c' => [['type' => 'date', 'd' => '>=', 't' => $row['gatets']]],
                    'showc' => [true],
                ]) : null;
                $DB->set_field('course_sections', 'availability', $availability,
                    ['course' => $courseid, 'section' => $row['section']]);
                foreach ($row['quizzes'] as $q) {
                    $quiz = $DB->get_record('quiz', ['id' => $q['quizid']], '*', MUST_EXIST);
                    $quiz->timeopen = $row['sessionts'];
                    $quiz->timeclose = 0;
                    $quiz->attempts = 1;
                    $quiz->timemodified = time();
                    $DB->update_record('quiz', $quiz);
                    $quiz->coursemodule = $q['cmid'];
                    quiz_update_events($quiz);
                }
                $log[] = sprintf('s%d session %d: %s, %d quiz(zes) open %s', $row['section'], $row['session'],
                    $row['gatets'] ? 'opens ' . userdate($row['gatets'], '%d/%m/%Y %H:%M') : 'open now',
                    count($row['quizzes']), userdate($row['sessionts'], '%a %d/%m/%Y %H:%M'));
            } else if ($row['kind'] === section_rules::EXAM) {
                set_section_visible($courseid, $row['section'], 0);
                $log[] = "s{$row['section']} '{$row['name']}' hidden (exam)";
            }
        }
        rebuild_course_cache($courseid, true);
        return $log;
    }

    private static function quizzes_by_section(int $courseid): array {
        global $DB;
        $rows = $DB->get_records_sql(
            "SELECT cm.id AS cmid, cm.section, q.id AS quizid, q.name
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
               JOIN {quiz} q ON q.id = cm.instance
              WHERE cm.course = ? AND cm.deletioninprogress = 0
           ORDER BY cm.id", [$courseid]);
        $out = [];
        foreach ($rows as $r) {
            $out[$r->section][] = ['cmid' => (int)$r->cmid, 'quizid' => (int)$r->quizid, 'name' => $r->name];
        }
        return $out;
    }
}

<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

/**
 * Builds exam quizzes from drawn questions: fills an empty exam shell or creates new quizzes
 * in the course's Midterm/Final section, then applies exam_rules.
 */
class exam_builder {

    const FINAL_RE = '/(\bfinal\b|cuối\s*kỳ)/iu';
    const MIDTERM_RE = '/(mid-?\s?term|giữa\s*kỳ)/iu';

    /** Section number of the course's midterm or final section. */
    public static function exam_section(int $courseid, string $kind): int {
        global $DB;
        $re = $kind === 'final' ? self::FINAL_RE : self::MIDTERM_RE;
        foreach ($DB->get_records('course_sections', ['course' => $courseid], 'section', 'section, name') as $s) {
            if ($s->section > 0 && preg_match($re, (string)$s->name)) {
                return (int)$s->section;
            }
        }
        throw requester::error("This course has no " . ($kind === 'final' ? 'Final/Cuối kỳ' : 'Midterm/Giữa kỳ')
            . ' section. Add one in Moodle first.');
    }

    /** Quizzes of an exam section with their slot counts (for listing and shell detection). */
    public static function section_quizzes(int $courseid, int $sectionnum): array {
        global $DB;
        return array_values($DB->get_records_sql("
            SELECT q.id, q.name, cm.id AS cmid, q.timelimit, q.timeopen,
                   (SELECT COUNT(*) FROM {quiz_slots} s WHERE s.quizid = q.id) AS slots
              FROM {course_modules} cm
              JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
              JOIN {quiz} q ON q.id = cm.instance
              JOIN {course_sections} cs ON cs.id = cm.section
             WHERE cm.course = ? AND cs.section = ? AND cm.deletioninprogress = 0
          ORDER BY cm.id", [$courseid, $sectionnum]));
    }

    /**
     * Create (or fill) one quiz per paper. $spec keys: courseid, kind, name, timelimit (min),
     * timeopen (ts|0), password, quitpassword, seb, browserexam, targetquizid. Returns per-paper results.
     */
    public static function build(array $spec, array $papers): array {
        global $DB;
        $course = get_course($spec['courseid']);
        $sectionnum = self::exam_section($course->id, $spec['kind']);
        $base = self::base_quiz($course->id, $sectionnum, (int)$spec['targetquizid']);
        $results = [];
        foreach ($papers as $i => $questions) {
            $label = count($papers) > 1 ? ' - Đề ' . ($i + 1) : '';
            if ($i === 0 && $spec['targetquizid']) {
                $quiz = $DB->get_record('quiz', ['id' => $spec['targetquizid']], '*', MUST_EXIST);
                $DB->update_record('quiz', (object)[
                    'id' => $quiz->id, 'name' => $spec['name'] . $label,
                    'timelimit' => $spec['timelimit'] * 60, 'timeopen' => $spec['timeopen'], 'timeclose' => 0,
                ]);
                $cmid = (int)get_coursemodule_from_instance('quiz', $quiz->id, $course->id, false, MUST_EXIST)->id;
            } else {
                [$quizid, $cmid] = self::create_quiz($course, $sectionnum, $base, $spec, $spec['name'] . $label);
                $quiz = $DB->get_record('quiz', ['id' => $quizid], '*', MUST_EXIST);
            }
            foreach ($questions as $j => $q) {
                quiz_add_quiz_question($q['questionid'], $quiz, $j + 1, $q['mark']);
            }
            \mod_quiz\quiz_settings::create($quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
            $quiz = $DB->get_record('quiz', ['id' => $quiz->id], '*', MUST_EXIST);
            quiz_grade_item_update($quiz);
            $password = $spec['password'] !== '' ? $spec['password'] : exam_rules::random_password();
            $log = exam_rules::apply($quiz->id, $password, (string)$spec['quitpassword'], (bool)$spec['seb'],
                (bool)($spec['browserexam'] ?? true));
            if (!($i === 0 && $spec['targetquizid'])) {
                set_coursemodule_visible($cmid, 1);
            }
            $results[] = [
                'quizid' => (int)$quiz->id, 'cmid' => $cmid, 'name' => $quiz->name,
                'questions' => count($questions), 'password' => $password, 'log' => implode('; ', $log),
            ];
        }
        rebuild_course_cache($course->id, true);
        return $results;
    }

    /** Quiz whose settings new exam quizzes copy: the target shell, else any exam quiz, else any quiz. */
    private static function base_quiz(int $courseid, int $sectionnum, int $targetquizid): \stdClass {
        global $DB;
        if ($targetquizid) {
            $quiz = $DB->get_record('quiz', ['id' => $targetquizid, 'course' => $courseid]);
            if (!$quiz) {
                throw requester::error("Quiz {$targetquizid} is not in this course.");
            }
            if ($DB->record_exists('quiz_slots', ['quizid' => $targetquizid])) {
                throw requester::error("Quiz '{$quiz->name}' already has questions; pick an empty exam quiz or create a new one.");
            }
            if ($DB->record_exists('quiz_attempts', ['quiz' => $targetquizid])) {
                throw requester::error("Quiz '{$quiz->name}' already has attempts; it cannot be reused.");
            }
            return $quiz;
        }
        $inside = self::section_quizzes($courseid, $sectionnum);
        $id = $inside ? $inside[0]->id : $DB->get_field_sql('SELECT MIN(id) FROM {quiz} WHERE course = ?', [$courseid]);
        if (!$id) {
            throw requester::error('This course has no quiz to copy settings from.');
        }
        return $DB->get_record('quiz', ['id' => $id], '*', MUST_EXIST);
    }

    private static function create_quiz(\stdClass $course, int $sectionnum, \stdClass $base, array $spec, string $name): array {
        global $DB;
        $skip = ['id', 'course', 'name', 'intro', 'introformat', 'sumgrades', 'timecreated', 'timemodified',
            'timeopen', 'timeclose', 'timelimit', 'password', 'attempts'];
        $mod = new \stdClass();
        foreach ((array)$base as $field => $value) {
            if (!in_array($field, $skip, true)) {
                $mod->$field = $value;
            }
        }
        $mod->course = $course->id;
        $mod->module = $DB->get_field('modules', 'id', ['name' => 'quiz'], MUST_EXIST);
        $mod->modulename = 'quiz';
        $mod->section = $sectionnum;
        $mod->name = $name;
        $mod->intro = '<p>Bài thi chỉ được làm <b>1 lần</b>. Câu lập trình: bấm <i>Check</i> để chạy test case '
            . '(10 lần kiểm tra đầu không bị trừ điểm); một số test case được ẩn. Câu trắc nghiệm nhiều đáp án: '
            . 'chọn sai sẽ bị trừ điểm.</p>';
        $mod->introformat = FORMAT_HTML;
        $mod->timeopen = $spec['timeopen'];
        $mod->timeclose = 0;
        $mod->timelimit = $spec['timelimit'] * 60;
        $mod->attempts = 1;
        $mod->grade = 10;
        $mod->password = $mod->quizpassword = '';
        // Created hidden: it has no password yet. build() shows it once exam_rules::apply has
        // set the password and the browser rules, so a failure part-way never leaves an open exam.
        $mod->visible = 0;
        $mod->visibleoncoursepage = 1;
        $mod->completion = 0;
        $mod->completionview = 0;
        $mod->completionusegrade = 0;
        $mod->completionexpected = 0;
        $mod->availability = null;
        $mod->groupmode = 0;
        $mod->groupingid = 0;
        $mod->cmidnumber = '';
        $mod->showdescription = 0;
        $mod->questionsperpage = 1;
        $mi = add_moduleinfo($mod, $course);
        return [(int)$mi->instance, (int)$mi->coursemodule];
    }
}

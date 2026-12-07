<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

/**
 * Entry checks shared by the teacher-facing web-service functions: the caller is the trusted
 * bot (capability), the requester is a real teacher, and (when given) teaches the course.
 */
class ws {

    public static function teacher(string $email): \stdClass {
        $context = \context_system::instance();
        \core_external\external_api::validate_context($context);
        require_capability('local/moopsext:createfromtemplate', $context);
        return requester::resolve_teacher($email);
    }

    /** @return array [teacher, course] */
    public static function teacher_course(string $email, int $courseid): array {
        $teacher = self::teacher($email);
        return [$teacher, requester::assert_course_teacher($teacher, $courseid)];
    }

    /** A course the teacher may copy from: a template, or one they teach. */
    public static function source_course(\stdClass $teacher, int $courseid): \stdClass {
        global $DB;
        $course = $DB->get_record('course', ['id' => $courseid]);
        if ($course && $courseid != SITEID && str_starts_with((string)$course->idnumber, clone_request::TEMPLATE_PREFIX)) {
            return $course;
        }
        return requester::assert_course_teacher($teacher, $courseid);
    }

    /** "YYYY-MM-DD HH:MM" (server time) -> timestamp; '' -> 0. */
    public static function datetime(string $s): int {
        $s = trim($s);
        if ($s === '') {
            return 0;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $s, \core_date::get_server_timezone_object());
        if (!$d || $d->format('Y-m-d H:i') !== $s) {
            throw requester::error("Date/time must be 'YYYY-MM-DD HH:MM', got '{$s}'.");
        }
        return $d->getTimestamp();
    }

    const MIDTERM_TITLE = 'ĐỀ KIỂM TRA GIỮA KỲ';

    /** 'final' or 'midterm': every quiz must sit in that exam section of $courseid. */
    public static function exam_kind(int $courseid, array $quizids): string {
        foreach (['final', 'midterm'] as $kind) {
            try {
                $section = exam_builder::exam_section($courseid, $kind);
            } catch (\moodle_exception $e) {
                continue;
            }
            $allowed = array_map(fn($q) => (int)$q->id, exam_builder::section_quizzes($courseid, $section));
            if (!array_diff(array_map('intval', $quizids), $allowed)) {
                return $kind;
            }
        }
        throw requester::error('All quizzes of a paper must be in the Final or all in the Midterm section of this course.');
    }

    /** Quizzes must exist, belong to $courseid and sit in a Final section. */
    public static function final_quizzes(int $courseid, array $quizids): array {
        global $DB;
        $section = exam_builder::exam_section($courseid, 'final');
        $allowed = array_map(fn($q) => (int)$q->id, exam_builder::section_quizzes($courseid, $section));
        foreach ($quizids as $id) {
            if (!in_array((int)$id, $allowed, true)) {
                $name = $DB->get_field('quiz', 'name', ['id' => $id]) ?: "#{$id}";
                throw requester::error("Quiz {$name} is not in this course's Final section (docx/archive are for the final only).");
            }
        }
        return array_map('intval', $quizids);
    }
}

<?php
namespace local_moopsext\local;

/**
 * Classifies course sections by name (pure, no Moodle dependencies).
 *
 *  - lecture: one class session each, drip-released, its quizzes open on session day
 *  - exam:    midterm / final sections, hidden in a fresh clone until the teacher opens them
 *  - other:   left exactly as the template has it (slides, coding practice, sample exams...)
 */
class section_rules {

    const LECTURE = 'lecture';
    const EXAM = 'exam';
    const OTHER = 'other';

    /** Section name starts with a session word followed by a number, separator or end. */
    const LECTURE_RE = '/^\s*(lecture|lec|bài|buổi|session|week|tuần|chapter|chương|topic|chủ đề)(?=[\s\d:.\-–]|$)/iu';

    /** Midterm / final in English or Vietnamese anywhere in the name. */
    const EXAM_RE = '/(mid-?\s?term|\bfinal\b|giữa\s*kỳ|cuối\s*kỳ)/iu';

    public static function classify(string $name): string {
        if (preg_match(self::EXAM_RE, $name)) {
            return self::EXAM;
        }
        if (preg_match(self::LECTURE_RE, $name)) {
            return self::LECTURE;
        }
        return self::OTHER;
    }
}

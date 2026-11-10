<?php
namespace local_moopsext;

defined('MOODLE_INTERNAL') || die();

use local_moopsext\local\self_enrol_rule;

/** Event observers. */
class observer {

    /** New course (any route: web form, upload, CLI, assistant clone) -> self enrolment on with a key. */
    public static function course_created(\core\event\course_created $event): void {
        self::open($event->courseid);
    }

    /** Restored INTO A NEW course -> same rule (restores into existing courses are left alone). */
    public static function course_restored(\core\event\course_restored $event): void {
        global $CFG;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        if ((int)($event->other['target'] ?? -1) === \backup::TARGET_NEW_COURSE) {
            self::open($event->courseid);
        }
    }

    private static function open(int $courseid): void {
        try {
            self_enrol_rule::ensure($courseid);
        } catch (\Throwable $e) {
            debugging('local_moopsext self-enrol rule failed for course ' . $courseid . ': ' . $e->getMessage());
        }
    }
}

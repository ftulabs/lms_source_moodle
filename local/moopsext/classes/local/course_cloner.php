<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/enrollib.php');

/**
 * Content-only course copy + new-term configuration. Runs inside the adhoc task, never
 * in a web request (restores can take minutes and must not overlap).
 */
class course_cloner {

    /** Backup settings: content only, no users/grades/logs/attempts. */
    const BACKUP_SETTINGS = [
        'users' => 0, 'role_assignments' => 0, 'activities' => 1, 'blocks' => 1,
        'files' => 1, 'filters' => 1, 'comments' => 0, 'badges' => 0,
        'calendarevents' => 1, 'userscompletion' => 0, 'logs' => 0, 'histories' => 0,
        'questionbank' => 1, 'groups' => 0, 'competencies' => 1,
        'contentbankcontent' => 1, 'legacyfiles' => 1,
    ];

    /**
     * Back up $sourceid without users and restore it as a new course in $categoryid.
     * $onnewcourse is called with the new id as soon as it exists, so the caller can
     * clean up a half-restored course if anything later fails.
     */
    public static function backup_restore(int $sourceid, int $categoryid, callable $onnewcourse, callable $log): int {
        $admin = get_admin();

        $log('Backing up template (content only)...');
        $bc = new \backup_controller(\backup::TYPE_1COURSE, $sourceid, \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_YES, \backup::MODE_GENERAL, $admin->id);
        $plan = $bc->get_plan();
        foreach (self::BACKUP_SETTINGS as $name => $value) {
            if (!$plan->setting_exists($name)) {
                continue;
            }
            $setting = $plan->get_setting($name);
            if ($setting->get_status() !== \backup_setting::NOT_LOCKED) {
                $setting->set_status(\backup_setting::NOT_LOCKED);
            }
            $setting->set_value($value);
        }
        $filename = 'template-clone-' . $sourceid . '-' . time() . '.mbz';
        $plan->get_setting('filename')->set_value($filename);
        $bc->finish_ui();
        $bc->execute_plan();
        $file = $bc->get_results()['backup_destination'];
        $filepath = make_request_directory() . '/' . $filename;
        $file->copy_content_to($filepath);
        $file->delete();
        $bc->destroy();

        $log('Restoring into a new course...');
        $backupdir = \restore_controller::get_tempdir_name(SITEID, $admin->id);
        $extractpath = make_backup_temp_directory($backupdir);
        get_file_packer('application/vnd.moodle.backup')->extract_to_pathname($filepath, $extractpath);
        @unlink($filepath);

        [$tmpfullname, $tmpshortname] = \restore_dbops::calculate_course_names(0,
            get_string('restoringcourse', 'backup'), get_string('restoringcourseshortname', 'backup'));
        $newcourseid = \restore_dbops::create_new_course($tmpfullname, $tmpshortname, $categoryid);
        $onnewcourse($newcourseid);

        try {
            $rc = new \restore_controller($backupdir, $newcourseid, \backup::INTERACTIVE_NO,
                \backup::MODE_GENERAL, $admin->id, \backup::TARGET_NEW_COURSE);
            if (!$rc->execute_precheck()) {
                $errors = $rc->get_precheck_results()['errors'] ?? [];
                if ($errors) {
                    throw requester::error('Restore precheck failed: ' . implode('; ', $errors));
                }
            }
            $rc->execute_plan();
            $rc->destroy();
        } finally {
            fulldelete($extractpath);
        }
        $log("Restored as course {$newcourseid}.");
        return $newcourseid;
    }

    /**
     * Rename, re-date, apply the session plan, open self-enrolment and make the requester
     * the editing teacher. The course stays hidden.
     */
    public static function finalise(int $courseid, array $p, \stdClass $requester, array $sessions,
            \DateTimeZone $tz, callable $log): void {
        global $DB;

        $startts = schedule::parse_date($p['startdate'], $tz)->getTimestamp();
        $endts = $p['enddate'] !== ''
            ? schedule::parse_date($p['enddate'], $tz)->getTimestamp()
            : schedule::midnight_of(end($sessions), $tz) + 56 * DAYSECS;
        update_course((object)[
            'id' => $courseid,
            'fullname' => $p['fullname'],
            'shortname' => $p['shortname'],
            'startdate' => $startts,
            'enddate' => $endts,
            'visible' => 0,
            // Never let a copy inherit the "template:" tag and become a template itself.
            'idnumber' => '',
        ]);
        $log("Renamed to '{$p['fullname']}' ({$p['shortname']}), " . userdate($startts, '%d/%m/%Y') . ' - '
            . userdate($endts, '%d/%m/%Y') . ', hidden.');

        $plan = course_plan::build($courseid, $sessions, (int)$p['opendaysbefore'], $tz);
        foreach (course_plan::apply($courseid, $plan) as $line) {
            $log($line);
        }
        foreach ($plan['warnings'] as $w) {
            $log("WARNING: {$w}");
        }
        self::reset_real_exams($courseid, $plan, $log);

        $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        self::open_self_enrolment($course, $p['enrolkey']);
        $log("Self-enrolment on, key '{$p['enrolkey']}'.");
        self::enrol_teacher($course, (int)$requester->id);
        $log("Enrolled {$requester->email} as editing teacher.");
        rebuild_course_cache($courseid, true);
    }

    /**
     * Real exams copied from the template hold a previous term's questions and drifted settings:
     * empty them (questions stay in the bank) and apply the exam rules. Mock tests are kept.
     */
    private static function reset_real_exams(int $courseid, array $plan, callable $log): void {
        foreach ($plan['sections'] as $row) {
            if ($row['kind'] !== section_rules::EXAM) {
                continue;
            }
            foreach ($row['quizzes'] as $q) {
                if (exam_rules::is_mock($q['name'])) {
                    $log("'{$q['name']}' kept as is (mock/practice).");
                    continue;
                }
                $n = exam_rules::empty_quiz($q['quizid']);
                $log("'{$q['name']}': removed {$n} old question(s); build the new exam with the exam builder.");
                foreach (exam_rules::apply($q['quizid']) as $line) {
                    $log($line);
                }
            }
        }
    }

    private static function open_self_enrolment(\stdClass $course, string $key): void {
        global $DB;
        $plugin = enrol_get_plugin('self');
        $instances = array_filter(enrol_get_instances($course->id, false), fn($i) => $i->enrol === 'self');
        if (!$instances) {
            $plugin->add_instance($course, [
                'status' => ENROL_INSTANCE_ENABLED, 'password' => $key, 'customint6' => 1,
                'roleid' => $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST),
            ]);
            return;
        }
        // Restores bring the method back disabled and without its key; fix every copy.
        // update_status() saves the whole record, so set the key on the same object.
        foreach ($instances as $instance) {
            $instance->password = $key;
            $instance->customint6 = 1;
            $instance->timemodified = time();
            $plugin->update_status($instance, ENROL_INSTANCE_ENABLED);
        }
    }

    private static function enrol_teacher(\stdClass $course, int $userid): void {
        global $DB;
        $plugin = enrol_get_plugin('manual');
        $instance = null;
        foreach (enrol_get_instances($course->id, false) as $i) {
            if ($i->enrol === 'manual') {
                $instance = $i;
                break;
            }
        }
        if (!$instance) {
            $instance = $DB->get_record('enrol', ['id' => $plugin->add_default_instance($course)], '*', MUST_EXIST);
        } else if ((int)$instance->status !== ENROL_INSTANCE_ENABLED) {
            $plugin->update_status($instance, ENROL_INSTANCE_ENABLED);
        }
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        $plugin->enrol_user($instance, $userid, $roleid);
    }
}

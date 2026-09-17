<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Clone a Moodle course without users, grades, or logs.
 * Wraps the existing CLI logic into an MCP-callable external function.
 */
class clone_course extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'sourceid'   => new external_value(PARAM_INT, 'Source course ID to clone'),
            'shortname'  => new external_value(PARAM_TEXT, 'Short name for new course'),
            'fullname'   => new external_value(PARAM_TEXT, 'Full name for new course'),
            'categoryid' => new external_value(PARAM_INT, 'Category ID', VALUE_DEFAULT, 1),
            'startdate'  => new external_value(PARAM_TEXT, 'Start date YYYY-MM-DD (empty = today)', VALUE_DEFAULT, ''),
            'visible'    => new external_value(PARAM_INT, 'Visibility 0|1', VALUE_DEFAULT, 1),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'newcourseid' => new external_value(PARAM_INT, 'ID of the new course'),
            'shortname'   => new external_value(PARAM_TEXT, 'Short name of new course'),
            'url'         => new external_value(PARAM_URL,  'URL to the new course'),
            'log'         => new external_value(PARAM_RAW,  'Operation log'),
        ]);
    }

    public static function execute($sourceid, $shortname, $fullname, $categoryid = 1, $startdate = '', $visible = 1): array {
        global $CFG, $DB;

        $params = self::validate_parameters(self::execute_parameters(), [
            'sourceid'   => $sourceid,
            'shortname'  => $shortname,
            'fullname'   => $fullname,
            'categoryid' => $categoryid,
            'startdate'  => $startdate,
            'visible'    => $visible,
        ]);

        self::validate_context(\context_system::instance());

        $sourceid   = $params['sourceid'];
        $shortname  = $params['shortname'];
        $fullname   = $params['fullname'];
        $categoryid = $params['categoryid'];
        $visible    = $params['visible'];

        $log = [];
        $log[] = "=== Cloning course ===";

        // Validate source
        $source = $DB->get_record('course', ['id' => $sourceid], '*', MUST_EXIST);
        if ($DB->record_exists('course', ['shortname' => $shortname])) {
            throw new \moodle_exception('shortnametaken', '', '', $shortname);
        }
        $DB->get_record('course_categories', ['id' => $categoryid], '*', MUST_EXIST);

        $startts = $params['startdate'] ? strtotime($params['startdate']) : time();
        if ($startts === false) {
            throw new \moodle_exception('invaliddate', '', '', $params['startdate']);
        }

        $admin = get_admin();
        if (!$admin) {
            throw new \moodle_exception('noadmin');
        }

        $log[] = "Source: [{$sourceid}] {$source->shortname}";
        $log[] = "New:    {$shortname} — {$fullname}";

        // Step 1: Backup (content only, no users/grades/logs)
        $log[] = "Step 1/3: Backup...";

        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $sourceid,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_YES,
            \backup::MODE_GENERAL,
            $admin->id
        );

        $plan = $bc->get_plan();
        $settings = [
            'users' => 0, 'role_assignments' => 0, 'activities' => 1, 'blocks' => 1,
            'files' => 1, 'filters' => 1, 'comments' => 0, 'badges' => 0,
            'calendarevents' => 1, 'userscompletion' => 0, 'logs' => 0, 'histories' => 0,
            'questionbank' => 1, 'groups' => 0, 'competencies' => 1,
            'contentbankcontent' => 1, 'legacyfiles' => 1,
        ];

        foreach ($settings as $name => $value) {
            try {
                $setting = $plan->get_setting($name);
                if ($setting->get_status() !== \backup_setting::NOT_LOCKED) {
                    $setting->set_status(\backup_setting::NOT_LOCKED);
                }
                $setting->set_value($value);
            } catch (\Exception $e) {
                // setting may not exist, skip
            }
        }

        $tmpdir = make_request_directory();
        $filename = 'clone-backup-' . $sourceid . '-' . time() . '.mbz';
        $filepath = $tmpdir . '/' . $filename;
        $plan->get_setting('filename')->set_value($filename);

        $bc->finish_ui();
        $bc->execute_plan();
        $results = $bc->get_results();
        $file = $results['backup_destination'];
        $file->copy_content_to($filepath);
        $file->delete();
        $bc->destroy();

        // Step 2: Restore into new course
        $log[] = "Step 2/3: Restore...";

        $backupdir = \restore_controller::get_tempdir_name(SITEID, $admin->id);
        $extractpath = make_backup_temp_directory($backupdir);
        $fp = get_file_packer('application/vnd.moodle.backup');
        $fp->extract_to_pathname($filepath, $extractpath);

        list($tmpfullname, $tmpshortname) = \restore_dbops::calculate_course_names(
            0,
            get_string('restoringcourse', 'backup'),
            get_string('restoringcourseshortname', 'backup')
        );
        $newcourseid = \restore_dbops::create_new_course($tmpfullname, $tmpshortname, $categoryid);

        $rc = new \restore_controller(
            $backupdir,
            $newcourseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $admin->id,
            \backup::TARGET_NEW_COURSE
        );
        $rc->execute_precheck();
        $rc->execute_plan();
        $rc->destroy();

        fulldelete($extractpath);
        @unlink($filepath);

        // Step 3: Update metadata
        $log[] = "Step 3/3: Update metadata...";

        $newcourse = $DB->get_record('course', ['id' => $newcourseid], '*', MUST_EXIST);
        $newcourse->shortname    = $shortname;
        $newcourse->fullname     = $fullname;
        $newcourse->category     = $categoryid;
        $newcourse->startdate    = $startts;
        $newcourse->visible      = $visible;
        $newcourse->timemodified = time();
        $DB->update_record('course', $newcourse);

        $context = \context_course::instance($newcourseid);
        $context->update_moved(\context_coursecat::instance($categoryid));

        purge_all_caches();

        $log[] = "Done! New course ID: {$newcourseid}";

        return [
            'newcourseid' => $newcourseid,
            'shortname'   => $shortname,
            'url'         => $CFG->wwwroot . '/course/view.php?id=' . $newcourseid,
            'log'         => implode("\n", $log),
        ];
    }
}

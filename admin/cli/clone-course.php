<?php
// Clone a Moodle course without students, grades, or logs.
//
// Usage:
//   sudo -u www-data php clone-course.php \
//     --source=8 \
//     --shortname="TIN313(2627-1)GD1.01" \
//     --fullname="TIN313(2627-1)GD1.01 - CƠ SỞ DỮ LIỆU - Minh" \
//     [--categoryid=1] \
//     [--startdate="2026-09-01"] \
//     [--visible=1]
//
// What is INCLUDED:  activities, questions, resources, files, blocks, filters,
//                    calendar events, competencies, question bank, content bank
// What is EXCLUDED:  users, role assignments, grades, logs, comments, badges,
//                    user completion data

define('CLI_SCRIPT', 1);

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

list($options, $unrecognized) = cli_get_params([
    'source'     => false,
    'shortname'  => '',
    'fullname'   => '',
    'categoryid' => 1,
    'startdate'  => '',
    'visible'    => 1,
    'help'       => false,
], ['h' => 'help', 's' => 'source']);

if ($options['help'] || !$options['source'] || !$options['shortname'] || !$options['fullname']) {
    $help = <<<EOL
Clone a Moodle course without students, grades, or logs.

Required:
  --source=ID           Source course ID to clone from
  --shortname=STRING    Short name for the new course
  --fullname=STRING     Full name for the new course

Optional:
  --categoryid=INT      Category ID for the new course (default: 1)
  --startdate=STRING    Course start date, e.g. "2026-09-01" (default: today)
  --visible=0|1         Course visibility (default: 1)
  -h, --help            Print this help

Example:
  sudo -u www-data php clone-course.php \\
    --source=8 \\
    --shortname="TIN313(2627-1)GD1.01" \\
    --fullname="TIN313(2627-1)GD1.01 - CƠ SỞ DỮ LIỆU - Minh" \\
    --startdate="2026-09-01"

EOL;
    echo $help;
    exit($options['help'] ? 0 : 1);
}

// ── Validate ──

$admin = get_admin();
if (!$admin) {
    cli_error('No admin account found.');
}

$sourceid = (int)$options['source'];
$source = $DB->get_record('course', ['id' => $sourceid]);
if (!$source) {
    cli_error("Source course ID $sourceid not found.");
}

if ($DB->record_exists('course', ['shortname' => $options['shortname']])) {
    cli_error("A course with shortname '{$options['shortname']}' already exists.");
}

$categoryid = (int)$options['categoryid'];
if (!$DB->record_exists('course_categories', ['id' => $categoryid])) {
    cli_error("Category ID $categoryid not found.");
}

$startdate = $options['startdate'] ? strtotime($options['startdate']) : time();
if ($startdate === false) {
    cli_error("Invalid start date: {$options['startdate']}");
}

// ── Step 1: Backup source course (no users, no grades, no logs) ──

mtrace("=== Cloning course ===");
mtrace("Source:    [$sourceid] {$source->shortname} — {$source->fullname}");
mtrace("New:      {$options['shortname']} — {$options['fullname']}");
mtrace("");
mtrace("Step 1/3: Creating backup of source course (content only)...");

$bc = new backup_controller(
    backup::TYPE_1COURSE,
    $sourceid,
    backup::FORMAT_MOODLE,
    backup::INTERACTIVE_YES,
    backup::MODE_GENERAL,
    $admin->id
);

// Disable everything user/grade related.
$plan = $bc->get_plan();
$settings = [
    'users'              => 0,
    'role_assignments'   => 0,
    'activities'         => 1,
    'blocks'             => 1,
    'files'              => 1,
    'filters'            => 1,
    'comments'           => 0,
    'badges'             => 0,
    'calendarevents'     => 1,
    'userscompletion'    => 0,
    'logs'               => 0,
    'histories'          => 0,
    'questionbank'       => 1,
    'groups'             => 0,
    'competencies'       => 1,
    'contentbankcontent' => 1,
    'legacyfiles'        => 1,
];

foreach ($settings as $name => $value) {
    try {
        $setting = $plan->get_setting($name);
        if ($setting->get_status() !== \backup_setting::NOT_LOCKED) {
            $setting->set_status(\backup_setting::NOT_LOCKED);
        }
        $setting->set_value($value);
    } catch (Exception $e) {
        // Setting may not exist in this Moodle version, skip.
    }
}

// Save backup to a temp file.
$tmpdir = make_request_directory();
$filename = 'clone-backup-' . $sourceid . '-' . time() . '.mbz';
$filepath = $tmpdir . '/' . $filename;
$plan->get_setting('filename')->set_value($filename);

$bc->finish_ui();
$bc->execute_plan();
$results = $bc->get_results();
$file = $results['backup_destination'];

// Write the .mbz file to disk.
$file->copy_content_to($filepath);
$file->delete();
$bc->destroy();

mtrace("  Backup complete ($filename)");

// ── Step 2: Restore into a new course ──

mtrace("Step 2/3: Restoring backup as new course...");

// Extract the .mbz into a temp directory (same approach as restore_backup.php).
$backupdir = restore_controller::get_tempdir_name(SITEID, $admin->id);
$extractpath = make_backup_temp_directory($backupdir);
$fp = get_file_packer('application/vnd.moodle.backup');
$fp->extract_to_pathname($filepath, $extractpath);

// Create a placeholder course, then restore into it.
list($tmpfullname, $tmpshortname) = restore_dbops::calculate_course_names(
    0, get_string('restoringcourse', 'backup'), get_string('restoringcourseshortname', 'backup')
);
$newcourseid = restore_dbops::create_new_course($tmpfullname, $tmpshortname, $categoryid);

$rc = new restore_controller(
    $backupdir,
    $newcourseid,
    backup::INTERACTIVE_NO,
    backup::MODE_GENERAL,
    $admin->id,
    backup::TARGET_NEW_COURSE
);

$rc->execute_precheck();
$rc->execute_plan();
$rc->destroy();

// Clean up temp files.
fulldelete($extractpath);
unlink($filepath);

mtrace("  Restored as course ID: $newcourseid");

// ── Step 3: Update course metadata ──

mtrace("Step 3/3: Updating course metadata...");

$newcourse = $DB->get_record('course', ['id' => $newcourseid], '*', MUST_EXIST);
$newcourse->shortname    = $options['shortname'];
$newcourse->fullname     = $options['fullname'];
$newcourse->category     = $categoryid;
$newcourse->startdate    = $startdate;
$newcourse->visible      = (int)$options['visible'];
$newcourse->timemodified = time();

$DB->update_record('course', $newcourse);

// Fix the context path after category change.
$context = context_course::instance($newcourseid);
$context->update_moved(context_coursecat::instance($categoryid));

// Purge caches so the new course appears immediately.
purge_all_caches();

mtrace("  Updated: shortname={$newcourse->shortname}, startdate=" . date('Y-m-d', $startdate));
mtrace("");
mtrace("=== Done! New course: [$newcourseid] {$options['shortname']} ===");
mtrace("    URL: {$CFG->wwwroot}/course/view.php?id=$newcourseid");

exit(0);

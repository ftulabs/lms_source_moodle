<?php
// usage: php copy_activity.php <source_cmid> <target_courseid> [target_section_number]
// Copies one activity (no user data) into another course via a 1-activity backup/restore.
define('CLI_SCRIPT', true);
require('/var/www/html/moodle/config.php');
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
[$_, $cmid, $courseid] = $argv + [null, null, null];
$section = isset($argv[3]) ? (int)$argv[3] : null;
if (!$cmid || !$courseid) { fwrite(STDERR, "usage: copy_activity.php cmid courseid [section]\n"); exit(2); }
$admin = get_admin();
$bc = new backup_controller(backup::TYPE_1ACTIVITY, (int)$cmid, backup::FORMAT_MOODLE,
    backup::INTERACTIVE_NO, backup::MODE_IMPORT, $admin->id);
foreach (['users', 'role_assignments', 'logs', 'grade_histories', 'comments', 'userscompletion'] as $s) {
    if ($bc->get_plan()->setting_exists($s)) { $st = $bc->get_plan()->get_setting($s); if ($st->get_status() == backup_setting::NOT_LOCKED) { $st->set_value(false); } }
}
$bc->execute_plan();
$backupid = $bc->get_backupid();
$bc->destroy();
$before = $DB->get_fieldset_select('course_modules', 'id', 'course = ?', [$courseid]);
$rc = new restore_controller($backupid, (int)$courseid, backup::INTERACTIVE_NO, backup::MODE_IMPORT,
    $admin->id, backup::TARGET_EXISTING_ADDING);
$rc->execute_precheck();
$rc->execute_plan();
$rc->destroy();
$after = $DB->get_fieldset_select('course_modules', 'id', 'course = ?', [$courseid]);
$new = array_values(array_diff($after, $before));
if ($section !== null && $new) {
    $sec = $DB->get_record('course_sections', ['course' => $courseid, 'section' => $section], '*', MUST_EXIST);
    require_once($CFG->dirroot . '/course/lib.php');
    foreach ($new as $id) { moveto_module(get_coursemodule_from_id('', $id), $sec); }
}
rebuild_course_cache((int)$courseid, true);
echo json_encode(['new_cmids' => $new]) . "\n";

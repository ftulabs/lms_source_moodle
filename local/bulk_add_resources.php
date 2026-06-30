<?php
// CLI: bulk-add Moodle Resource or Folder activities to a section.
//
// Resource mode (one Resource per file):
//   php bulk_add_resources.php resource <courseid> <sectionnum> <file1> [file2 ...]
//
// Folder mode (one Folder containing all files, with relative paths preserved):
//   php bulk_add_resources.php folder <courseid> <sectionnum> <foldername> <basedir> <file1> [file2 ...]
//   - basedir defines the path prefix to strip; remaining path becomes the folder structure inside the Folder activity.

define('CLI_SCRIPT', true);
require_once(__DIR__ . '/../config.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/lib/filelib.php');

if ($argc < 5) {
    fwrite(STDERR, "Usage:\n");
    fwrite(STDERR, "  php bulk_add_resources.php resource <courseid> <sectionnum> <file1> [file2 ...]\n");
    fwrite(STDERR, "  php bulk_add_resources.php folder   <courseid> <sectionnum> <foldername> <basedir> <file1> [file2 ...]\n");
    exit(1);
}

$mode       = $argv[1];
$courseid   = (int)$argv[2];
$sectionnum = (int)$argv[3];

\core\cron::setup_user(get_admin());

$course = get_course($courseid);
$usercontext = context_user::instance($USER->id);
$fs = get_file_storage();

if ($mode === 'resource') {
    $files = array_slice($argv, 4);
    $module = $DB->get_record('modules', ['name' => 'resource'], '*', MUST_EXIST);

    $ok = 0; $fail = 0;
    foreach ($files as $filepath) {
        if (!is_file($filepath)) {
            fwrite(STDERR, "SKIP not-a-file: $filepath\n");
            $fail++;
            continue;
        }
        $filename = basename($filepath);
        $name = pathinfo($filename, PATHINFO_FILENAME);

        $draftitemid = file_get_unused_draft_itemid();
        $filerecord = [
            'contextid' => $usercontext->id,
            'component' => 'user',
            'filearea'  => 'draft',
            'itemid'    => $draftitemid,
            'filepath'  => '/',
            'filename'  => $filename,
        ];
        $existing = $fs->get_file($usercontext->id, 'user', 'draft', $draftitemid, '/', $filename);
        if ($existing) { $existing->delete(); }
        $fs->create_file_from_pathname($filerecord, $filepath);

        $moduleinfo = (object)[
            'modulename'        => 'resource',
            'course'            => $courseid,
            'section'           => $sectionnum,
            'visible'           => 1,
            'visibleoncoursepage' => 1,
            'name'              => $name,
            'intro'             => '',
            'introformat'       => FORMAT_HTML,
            'showdescription'   => 0,
            'files'             => $draftitemid,
            'display'           => 0,
            'printintro'        => 0,
            'showtype'          => 1,
            'showsize'          => 1,
            'showdate'          => 0,
            'popupwidth'        => 620,
            'popupheight'       => 450,
            'filterfiles'       => 0,
            'cmidnumber'        => '',
            'groupmode'         => 0,
            'groupingid'        => 0,
            'completion'        => 0,
            'completionview'    => 0,
            'completionexpected' => 0,
            'tags'              => [],
            'module'            => $module->id,
            'instance'          => 0,
            'add'               => 'resource',
            'update'            => 0,
            'return'            => 0,
            'sr'                => 0,
            'availabilityconditionsjson' => '',
        ];

        try {
            $created = add_moduleinfo($moduleinfo, $course, null);
            echo "OK resource cmid={$created->coursemodule} section={$sectionnum} file={$filename}\n";
            $ok++;
        } catch (\Throwable $e) {
            fwrite(STDERR, "FAIL file={$filename} err=" . $e->getMessage() . "\n");
            $fail++;
        }
    }
    echo "Summary: ok={$ok} fail={$fail}\n";
    exit($fail === 0 ? 0 : 2);

} elseif ($mode === 'folder') {
    if ($argc < 7) {
        fwrite(STDERR, "Folder mode needs: <courseid> <sectionnum> <foldername> <basedir> <file1> [...]\n");
        exit(1);
    }
    $foldername = $argv[4];
    $basedir    = rtrim($argv[5], '/');
    $files      = array_slice($argv, 6);
    $module     = $DB->get_record('modules', ['name' => 'folder'], '*', MUST_EXIST);

    $draftitemid = file_get_unused_draft_itemid();
    $added = 0;
    foreach ($files as $filepath) {
        if (!is_file($filepath)) {
            fwrite(STDERR, "SKIP not-a-file: $filepath\n");
            continue;
        }
        $rel = ltrim(substr($filepath, strlen($basedir)), '/');
        $reldir = dirname($rel);
        $filepath_in_folder = ($reldir === '.' || $reldir === '') ? '/' : '/' . $reldir . '/';
        $filename = basename($filepath);
        $filerecord = [
            'contextid' => $usercontext->id,
            'component' => 'user',
            'filearea'  => 'draft',
            'itemid'    => $draftitemid,
            'filepath'  => $filepath_in_folder,
            'filename'  => $filename,
        ];
        $existing = $fs->get_file($usercontext->id, 'user', 'draft', $draftitemid, $filepath_in_folder, $filename);
        if ($existing) { $existing->delete(); }
        $fs->create_file_from_pathname($filerecord, $filepath);
        $added++;
    }
    if ($added === 0) {
        fwrite(STDERR, "FAIL no files added to folder draft\n");
        exit(2);
    }

    $moduleinfo = (object)[
        'modulename'        => 'folder',
        'course'            => $courseid,
        'section'           => $sectionnum,
        'visible'           => 1,
        'visibleoncoursepage' => 1,
        'name'              => $foldername,
        'intro'             => '',
        'introformat'       => FORMAT_HTML,
        'showdescription'   => 0,
        'files'             => $draftitemid,
        'display'           => 0,
        'showexpanded'      => 1,
        'showdownloadfolder' => 1,
        'forcedownload'     => 1,
        'cmidnumber'        => '',
        'groupmode'         => 0,
        'groupingid'        => 0,
        'completion'        => 0,
        'completionview'    => 0,
        'completionexpected' => 0,
        'tags'              => [],
        'module'            => $module->id,
        'instance'          => 0,
        'add'               => 'folder',
        'update'            => 0,
        'return'            => 0,
        'sr'                => 0,
        'availabilityconditionsjson' => '',
    ];

    try {
        $created = add_moduleinfo($moduleinfo, $course, null);
        echo "OK folder cmid={$created->coursemodule} section={$sectionnum} name={$foldername} files={$added}\n";
        exit(0);
    } catch (\Throwable $e) {
        fwrite(STDERR, "FAIL folder name={$foldername} err=" . $e->getMessage() . "\n");
        exit(2);
    }
} else {
    fwrite(STDERR, "Unknown mode: $mode (expected 'resource' or 'folder')\n");
    exit(1);
}

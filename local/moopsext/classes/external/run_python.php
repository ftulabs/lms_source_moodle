<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\sandbox;
use local_moopsext\local\ws;

/**
 * Run Python for the teacher assistant on the Jobe sandbox (no network, no Moodle access). Input files come
 * from a draft area filled with upload_file; files the code writes come back base64.
 */
class run_python extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'code' => new external_value(PARAM_RAW, 'Python 3 source; files are in the working directory'),
            'draftitemid' => new external_value(PARAM_INT, 'Draft area with the input files (0 = none)', VALUE_DEFAULT, 0),
            'cputime' => new external_value(PARAM_INT, 'CPU seconds (1-50)', VALUE_DEFAULT, 30),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'ok' => new external_value(PARAM_BOOL, 'Ran without error'),
            'stdout' => new external_value(PARAM_RAW, 'Printed output (truncated to 100 kB)'),
            'stderr' => new external_value(PARAM_RAW, 'Errors / traceback (truncated to 20 kB)'),
            'files' => new external_multiple_structure(new external_single_structure([
                'name' => new external_value(PARAM_RAW, 'File name'),
                'content' => new external_value(PARAM_RAW, 'Base64 bytes'),
            ])),
        ]);
    }

    public static function execute($requesteremail, $code, $draftitemid = 0, $cputime = 30): array {
        global $USER;
        $p = self::validate_parameters(self::execute_parameters(), compact('requesteremail', 'code', 'draftitemid', 'cputime'));
        ws::teacher($p['requesteremail']);
        $inputs = [];
        if ($p['draftitemid']) {
            $fs = get_file_storage();
            $usercontext = \context_user::instance($USER->id);
            foreach ($fs->get_area_files($usercontext->id, 'user', 'draft', $p['draftitemid'], 'filename', false) as $f) {
                $inputs[$f->get_filename()] = $f->get_content();
            }
            $fs->delete_area_files($usercontext->id, 'user', 'draft', $p['draftitemid']);
        }
        $r = sandbox::run($p['code'], $inputs, (int)$p['cputime']);
        $files = [];
        foreach ($r['files'] as $name => $bytes) {
            $files[] = ['name' => $name, 'content' => base64_encode($bytes)];
        }
        return ['ok' => $r['ok'], 'stdout' => \core_text::substr($r['stdout'], 0, 100000),
            'stderr' => \core_text::substr($r['stderr'], 0, 20000), 'files' => $files];
    }
}

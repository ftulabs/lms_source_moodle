<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\course_content;
use local_moopsext\local\ws;

/**
 * One chunk of a file the assistant uploads for add_files (web requests are capped at 8 MB here).
 */
class upload_file extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'uploadkey' => new external_value(PARAM_ALPHANUM, 'Random hex id of this file upload'),
            'filename' => new external_value(PARAM_FILE, 'File name'),
            'offset' => new external_value(PARAM_INT, 'Byte offset of this chunk'),
            'data' => new external_value(PARAM_RAW, 'Chunk, base64'),
            'final' => new external_value(PARAM_BOOL, '1 = last chunk'),
            'draftitemid' => new external_value(PARAM_INT, 'Draft area to add the file to (0 = new)', VALUE_DEFAULT, 0),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'draftitemid' => new external_value(PARAM_INT, 'Draft area holding the finished file(s)'),
            'size' => new external_value(PARAM_INT, 'Bytes received so far'),
        ]);
    }

    public static function execute($requesteremail, $uploadkey, $filename, $offset, $data, $final, $draftitemid = 0): array {
        $p = self::validate_parameters(self::execute_parameters(),
            compact('requesteremail', 'uploadkey', 'filename', 'offset', 'data', 'final', 'draftitemid'));
        ws::teacher($p['requesteremail']);
        $bytes = base64_decode($p['data'], true);
        if ($bytes === false) {
            throw \local_moopsext\local\requester::error('Chunk is not valid base64.');
        }
        return course_content::store_chunk($p['uploadkey'], $p['filename'], (int)$p['offset'], $bytes, (bool)$p['final'],
            (int)$p['draftitemid']);
    }
}

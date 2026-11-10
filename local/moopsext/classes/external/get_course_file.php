<?php
namespace local_moopsext\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_moopsext\local\course_files;
use local_moopsext\local\course_scope;
use local_moopsext\local\ws;

/** Download (in 4 MB chunks) a file stored in one of the teacher's courses, by its Moodle file URL. */
class get_course_file extends external_api {

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'requesteremail' => new external_value(PARAM_RAW_TRIMMED, 'Verified email of the teacher asking'),
            'fileurl' => new external_value(PARAM_RAW_TRIMMED, 'pluginfile.php URL as returned by Moodle'),
            'offset' => new external_value(PARAM_INT, 'Byte offset', VALUE_DEFAULT, 0),
        ]);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'filename' => new external_value(PARAM_RAW, 'File name'),
            'mimetype' => new external_value(PARAM_RAW, 'MIME type'),
            'size' => new external_value(PARAM_INT, 'Total bytes'),
            'offset' => new external_value(PARAM_INT, 'Offset of this chunk'),
            'content' => new external_value(PARAM_RAW, 'Chunk, base64'),
            'final' => new external_value(PARAM_BOOL, 'Last chunk'),
        ]);
    }

    public static function execute($requesteremail, $fileurl, $offset = 0): array {
        $p = self::validate_parameters(self::execute_parameters(), compact('requesteremail', 'fileurl', 'offset'));
        $teacher = ws::teacher($p['requesteremail']);
        $file = course_files::from_url($p['fileurl'],
            course_scope::full_access($teacher) ? null : course_scope::courses((int)$teacher->id));
        $size = (int)$file->get_filesize();
        $offset = max(0, (int)$p['offset']);
        $fh = $file->get_content_file_handle();
        fseek($fh, $offset);
        $chunk = (string)fread($fh, course_files::CHUNK);
        fclose($fh);
        return ['filename' => $file->get_filename(), 'mimetype' => (string)$file->get_mimetype(), 'size' => $size,
            'offset' => $offset, 'content' => base64_encode($chunk), 'final' => $offset + strlen($chunk) >= $size];
    }
}

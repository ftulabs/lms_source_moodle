<?php
namespace local_moopsext\local;

defined('MOODLE_INTERNAL') || die();

/** Reading a stored file of one of the teacher's courses, addressed by the URL Moodle's APIs return. */
class course_files {

    const CHUNK = 4 * 1024 * 1024;

    /** pluginfile / webservice/pluginfile / tokenpluginfile URL -> stored_file inside $allowed courses. */
    /** @param array|null $allowed course ids, null = any course (full-access accounts) */
    public static function from_url(string $url, ?array $allowed): \stored_file {
        $path = rawurldecode((string)parse_url($url, PHP_URL_PATH));
        if (!preg_match('~/(?:webservice/)?(token)?pluginfile\.php/(.+)$~', $path, $m)) {
            throw requester::error('Not a Moodle file URL (expected …/pluginfile.php/<contextid>/<component>/<area>/…).');
        }
        $parts = explode('/', $m[2]);
        if ($m[1]) {
            array_shift($parts);
        }
        [$contextid, $component, $filearea] = array_pad(array_slice($parts, 0, 3), 3, '');
        $rest = '/' . implode('/', array_slice($parts, 3));
        if ($component === 'user' || $filearea === 'draft' || !ctype_digit((string)$contextid)) {
            throw requester::error('Only files of course activities and resources can be downloaded.');
        }
        $ctx = \context::instance_by_id((int)$contextid, IGNORE_MISSING);
        $course = $ctx ? $ctx->get_course_context(false) : false;
        if (!$course || ($allowed !== null && !in_array((int)$course->instanceid, $allowed, true))) {
            throw requester::error('That file is not in a course you teach.');
        }
        $best = null;
        foreach (get_file_storage()->get_area_files($ctx->id, $component, $filearea, false, 'itemid, filepath, filename', false) as $f) {
            if (str_ends_with($rest, $f->get_filepath() . $f->get_filename())
                    && (!$best || strlen($f->get_filepath()) > strlen($best->get_filepath()))) {
                $best = $f;
            }
        }
        if (!$best) {
            throw requester::error('File not found: ' . basename($rest));
        }
        return $best;
    }
}

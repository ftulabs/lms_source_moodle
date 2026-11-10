<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Download proxy for files the OWUI tool created (e.g. export_final_exam_docx, export_grade_sheet).
 *
 * Those files belong to the admin's own OWUI user, so they are fetched server-side with that admin's
 * credential (never exposed to the browser). Only ids that appear in this admin's own sidebar answers
 * are served.
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use local_ftdsassistant\local\conversation;
use local_ftdsassistant\local\credentials;
use local_ftdsassistant\local\owui_http;

$id = required_param('id', PARAM_ALPHANUMEXT);

require_login(null, false);
require_sesskey();
$context = context_system::instance();
require_capability('moodle/site:config', $context);
if (!is_siteadmin() || \core\session\manager::is_loggedinas() || !get_config('local_ftdsassistant', 'enabled')) {
    throw new moodle_exception('err_notadmin', 'local_ftdsassistant');
}
if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id)) {
    throw new moodle_exception('invalidparameter', 'debug');
}
$given = $DB->record_exists_select(conversation::T_TURN,
    'userid = ? AND ' . $DB->sql_like('response', '?'), [$USER->id, '%' . $DB->sql_like_escape($id) . '%']);
if (!$given) {
    throw new moodle_exception('err_filenotfound', 'local_ftdsassistant');
}
$cred = credentials::check($USER);
if (!$cred['ok']) {
    throw new moodle_exception('err_owuierror', 'local_ftdsassistant', '', $cred['message']);
}

\core\session\manager::write_close();

$tmp = make_request_directory() . '/download';
$fh = fopen($tmp, 'wb');
$headers = [];
$ch = curl_init(owui_http::base_url() . '/api/v1/files/' . $id . '/content');
curl_setopt_array($ch, [
    CURLOPT_FILE => $fh,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $cred['token']],
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT => 120,
    CURLOPT_MAXFILESIZE => 100 * 1024 * 1024,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    CURLOPT_HEADERFUNCTION => function($ch, $line) use (&$headers) {
        $parts = explode(':', $line, 2);
        if (count($parts) === 2) {
            $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
        }
        return strlen($line);
    },
]);
$ok = curl_exec($ch);
$code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
$err = curl_error($ch);
curl_close($ch);
fclose($fh);
if ($ok === false || $code !== 200) {
    throw new moodle_exception($code === 404 ? 'err_filenotfound' : 'err_owuidown', 'local_ftdsassistant', '',
        $err !== '' ? $err : 'HTTP ' . $code);
}

$filename = '';
$cd = $headers['content-disposition'] ?? '';
if (preg_match("/filename\\*=UTF-8''([^;]+)/i", $cd, $m)) {
    $filename = rawurldecode(trim($m[1], " \""));
} else if (preg_match('/filename="?([^";]+)"?/i', $cd, $m)) {
    $filename = trim($m[1]);
}
if ($filename === '') {
    $meta = owui_http::request('GET', '/api/v1/files/' . $id, $cred['token'], null, 10);
    $filename = (string)($meta['json']['meta']['name'] ?? $meta['json']['filename'] ?? '');
}
$filename = clean_filename($filename !== '' ? $filename : 'owui-' . $id);
$mimetype = trim(explode(';', $headers['content-type'] ?? '')[0]);

send_file($tmp, $filename, 0, 0, false, true, $mimetype !== '' ? $mimetype : mimeinfo('type', $filename));

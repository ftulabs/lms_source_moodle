<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Attach a file to the next sidebar message: uploads it to the admin's own OWUI account.
 *
 * POST multipart: file, sesskey. Returns JSON {id, name, type, size} or {error}.
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);
require(__DIR__ . '/../../config.php');

use local_ftdsassistant\local\attachments;
use local_ftdsassistant\local\credentials;

require_login(null, false);
require_sesskey();
require_capability('moodle/site:config', context_system::instance());
$c = 'local_ftdsassistant';
if (!is_siteadmin() || \core\session\manager::is_loggedinas() || !get_config($c, 'enabled')) {
    throw new moodle_exception('err_notadmin', $c);
}
\core\session\manager::write_close();

$out = static function(array $data): void {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    die();
};

$f = $_FILES['file'] ?? null;
if (!is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
    $code = is_array($f) ? (int)$f['error'] : UPLOAD_ERR_NO_FILE;
    $out(['error' => in_array($code, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
        ? get_string('err_filetoobig', $c, display_size(attachments::MAXBYTES)) : get_string('err_upload', $c, $code)]);
}
if ((int)$f['size'] > attachments::MAXBYTES) {
    $out(['error' => get_string('err_filetoobig', $c, display_size(attachments::MAXBYTES))]);
}
$name = clean_filename(core_text::substr((string)$f['name'], 0, 200));
if ($name === '' || $name === '_') {
    $name = 'file';
}
$mimetype = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) ?: mimeinfo('type', $name);

$cred = credentials::check($USER);
if (!$cred['ok']) {
    $out(['error' => $cred['message']]);
}
try {
    $out(attachments::upload($cred['token'], $f['tmp_name'], $name, $mimetype));
} catch (moodle_exception $e) {
    $out(['error' => $e->getMessage()]);
}

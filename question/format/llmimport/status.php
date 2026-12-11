<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Status and cancel proxy for the progress page.
 *
 * The browser never talks to the import service and never sees its address or token. This script checks that the job
 * belongs to the signed in user, that the user may still add questions to the target category, and then forwards the
 * call.
 *
 * @package    qformat_llmimport
 * @copyright  2026 FTU
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

require_once(__DIR__ . '/../../../config.php');

use qformat_llmimport\job_access;
use qformat_llmimport\service_client;
use qformat_llmimport\service_exception;

$job = required_param('job', PARAM_ALPHANUMEXT);
$action = optional_param('action', 'status', PARAM_ALPHA);

require_login();
require_sesskey();

/**
 * Send a JSON answer and stop.
 *
 * @param int $code HTTP status code.
 * @param array $body Body to encode.
 */
function qformat_llmimport_reply(int $code, array $body): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body);
    die;
}

try {
    $info = job_access::recall($job);
    $category = $DB->get_record('question_categories', ['id' => $info['categoryid']], '*', MUST_EXIST);
    if (!has_capability('moodle/question:add', context::instance_by_id($category->contextid))) {
        qformat_llmimport_reply(403, ['error' => ['code' => 403, 'detail' => 'not allowed']]);
    }
} catch (moodle_exception $e) {
    qformat_llmimport_reply(404, ['error' => ['code' => 404, 'detail' => 'unknown job']]);
}

// Polling must not hold the session lock, or the pages the user opens meanwhile would wait for it.
\core\session\manager::write_close();

$client = service_client::from_config();
if ($client === null) {
    qformat_llmimport_reply(503, ['error' => ['code' => 503, 'detail' => 'service not configured']]);
}

try {
    if ($action === 'cancel') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            qformat_llmimport_reply(405, ['error' => ['code' => 405, 'detail' => 'POST required']]);
        }
        $client->cancel($job);
        qformat_llmimport_reply(200, ['job' => $job]);
    }
    $status = $client->status($job);
    $allowed = ['job', 'state', 'file', 'queue_ahead', 'elapsed_ms', 'stages', 'pages', 'events', 'questions', 'error',
        'result'];
    qformat_llmimport_reply(200, array_intersect_key($status, array_flip($allowed)));
} catch (service_exception $e) {
    qformat_llmimport_reply($e->httpcode === 404 ? 404 : 502,
        ['error' => ['code' => $e->httpcode, 'detail' => $e->detail]]);
}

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
 * Imports the questions of a finished job into the category that was chosen when the import started.
 *
 * @package    qformat_llmimport
 * @copyright  2026 FTU
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../config.php');
require_once($CFG->dirroot . '/question/format.php');
require_once(__DIR__ . '/format.php');

use qformat_llmimport\job_access;
use qformat_llmimport\service_client;
use qformat_llmimport\service_exception;

$job = required_param('job', PARAM_ALPHANUMEXT);

require_login();
require_sesskey();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    throw new moodle_exception('invalidrequest', 'error');
}

$info = job_access::recall($job);
$target = job_access::load_import_target((int)$info['categoryid']);

$PAGE->set_url('/question/format/llmimport/finish.php', ['job' => $job]);
$PAGE->set_title(get_string('finish_title', 'qformat_llmimport'));
$PAGE->set_heading($target->course->fullname);
$PAGE->activityheader->disable();

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('finish_title', 'qformat_llmimport'));

$backurl = new moodle_url('/question/bank/importquestions/import.php',
    $target->editparams + ['category' => $target->category->id . ',' . $target->category->contextid]);

$client = service_client::from_config();
$done = false;
if ($client === null) {
    echo $OUTPUT->notification(get_string('error_serviceunconfigured', 'qformat_llmimport'),
        \core\output\notification::NOTIFY_ERROR);
} else {
    try {
        $status = $client->status($job);
    } catch (service_exception $e) {
        $a = (object)['code' => $e->httpcode, 'detail' => s($e->detail)];
        echo $OUTPUT->notification(get_string('error_backendunreachable', 'qformat_llmimport', $a),
            \core\output\notification::NOTIFY_ERROR);
        $status = null;
    }
    if ($status !== null && ($status['state'] ?? '') !== 'done') {
        echo $OUTPUT->notification(get_string('finish_notdone', 'qformat_llmimport'),
            \core\output\notification::NOTIFY_ERROR);
    } else if ($status !== null) {
        $qformat = new qformat_llmimport();
        $qformat->setCategory($target->category);
        $qformat->setContexts($target->contexts);
        $qformat->setCourse($target->course);
        $qformat->setMatchgrades($info['matchgrades']);
        $qformat->setStoponerror($info['stoponerror']);
        $done = $qformat->importpreprocess() && $qformat->import_job_result($client, $job) && $qformat->importpostprocess();
    }
}

if ($done) {
    // A second submit of this page must not import the same questions again.
    job_access::forget($job);
    $event = \core\event\questions_imported::create([
        'contextid' => $target->category->contextid,
        'other' => ['format' => 'llmimport', 'categoryid' => $target->category->id],
    ]);
    $event->trigger();
    echo $OUTPUT->continue_button(new moodle_url('/question/edit.php',
        $target->editparams + ['category' => $target->category->id . ',' . $target->category->contextid]));
} else {
    echo $OUTPUT->single_button($backurl, get_string('button_back', 'qformat_llmimport'), 'get');
}
echo $OUTPUT->footer();

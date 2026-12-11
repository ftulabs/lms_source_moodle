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
 * Progress page of an import job that did not finish within the request that started it.
 *
 * @package    qformat_llmimport
 * @copyright  2026 FTU
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../config.php');

use qformat_llmimport\job_access;

$job = required_param('job', PARAM_ALPHANUMEXT);
$categoryid = required_param('category', PARAM_INT);

require_login();
$info = job_access::recall($job);
if ((int)$info['categoryid'] !== $categoryid) {
    throw new moodle_exception('error_unknownjob', 'qformat_llmimport');
}
$target = job_access::load_import_target($categoryid);

$PAGE->set_url('/question/format/llmimport/job.php', ['job' => $job, 'category' => $categoryid]);
$PAGE->set_title(get_string('progress_title', 'qformat_llmimport'));
$PAGE->set_heading($target->course->fullname);
$PAGE->activityheader->disable();

$backurl = new moodle_url('/question/bank/importquestions/import.php',
    $target->editparams + ['category' => $target->category->id . ',' . $target->category->contextid]);

// Strings for the script. Placeholders such as {count} are filled in by the script.
$keys = [
    'now_queued', 'now_queued_sub', 'now_ingest', 'now_ocr', 'now_ocr_sub', 'now_rules', 'now_llm', 'now_export',
    'now_done', 'now_failed', 'now_cancelled', 'now_lost', 'step_ingest', 'step_ocr', 'step_rules', 'step_llm',
    'step_export', 'unit_pages', 'unit_chunks', 'unit_seconds', 'skipped', 'why_ingest', 'why_skipped_text_layer',
    'why_skipped_no_pages', 'why_skipped_disabled', 'why_skipped_rules_complete', 'legend_text', 'legend_running',
    'legend_done', 'legend_retry', 'legend_failed', 'notice_retry', 'notice_fallback', 'error_generic',
    'error_unknownjob', 'error_noquestions', 'file_pages', 'found_empty', 'button_import', 'button_import_n',
];
$strings = [];
foreach ($keys as $key) {
    $strings[$key] = get_string($key, 'qformat_llmimport');
}

// Question type names come from Moodle itself, so they match the rest of the question bank.
$types = [];
foreach (['multichoice', 'truefalse', 'shortanswer', 'numerical', 'match', 'essay', 'ddwtos', 'coderunner'] as $type) {
    if (get_string_manager()->string_exists('pluginname', 'qtype_' . $type)) {
        $types[$type] = get_string('pluginname', 'qtype_' . $type);
    }
}

$PAGE->requires->js_call_amd('qformat_llmimport/progress', 'init', [[
    'job' => $job,
    'statusurl' => (new moodle_url('/question/format/llmimport/status.php'))->out(false),
    'sesskey' => sesskey(),
    'interval' => 1000,
    'strings' => $strings,
    'types' => $types,
]]);

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('progress_title', 'qformat_llmimport'));
echo $OUTPUT->render_from_template('qformat_llmimport/progress', [
    'job' => $job,
    'finishurl' => (new moodle_url('/question/format/llmimport/finish.php'))->out(false),
    'backurl' => $backurl->out(false),
    'sesskey' => sesskey(),
]);
echo $OUTPUT->footer();

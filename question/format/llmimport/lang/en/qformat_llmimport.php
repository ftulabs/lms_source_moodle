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
 * Strings for component 'qformat_llmimport', language 'en'.
 *
 * @package    qformat_llmimport
 * @copyright  2026 FTU
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['button_back'] = 'Back to the import page';
$string['button_cancel'] = 'Cancel';
$string['button_import'] = 'Preview and import';
$string['button_import_n'] = 'Preview and import {count} questions';
$string['button_viewprogress'] = 'Show progress';
$string['error_backendunreachable'] = 'Failed to connect to the server (HTTP {$a->code} {$a->detail}).';
$string['error_filenotfound'] = 'Uploaded file could not be found.';
$string['error_generic'] = 'The document could not be converted.';
$string['error_invalidresponse'] = 'The server returned an invalid response payload.';
$string['error_jobcancelled'] = 'The import was cancelled before it finished.';
$string['error_jobfailed'] = 'The document could not be converted: {$a}';
$string['error_noquestions'] = 'No questions were found in the uploaded file.';
$string['error_serviceunconfigured'] = 'Server URL is not configured (set the qformat_llmimport serviceurl setting or the LLMIMPORT_URL environment variable).';
$string['error_unknownjob'] = 'This import is not known any more. Start the import again from the question bank.';
$string['file_pages'] = '{pages} pages';
$string['finish_notdone'] = 'The document is not finished yet, so its questions cannot be imported.';
$string['finish_title'] = 'Importing the questions';
$string['found_empty'] = 'Questions will appear here as soon as they are found.';
$string['found_heading'] = 'Questions found';
$string['legend_done'] = 'Done';
$string['legend_failed'] = 'Failed';
$string['legend_retry'] = 'Retrying on another machine';
$string['legend_running'] = 'Being read';
$string['legend_text'] = 'Has text';
$string['notice_fallback'] = 'Page {page} was moved to the GPU server';
$string['notice_jobcontinues'] = 'The document is still being processed. The progress is shown on the next page.';
$string['notice_retry'] = 'Page {page} is being read again on another machine';
$string['notice_reviewrequired'] = 'Note: Questions were extracted automatically with AI assistance. Please review wording, answer keys, and grades before use.';
$string['notice_validationwarnings'] = 'Validation reported {$a} warning(s) to review (for example, missing answer keys or testcases).';
$string['now_cancelled'] = 'The import was cancelled';
$string['now_done'] = 'Finished: {count} questions found';
$string['now_export'] = 'Building and checking the XML';
$string['now_failed'] = 'The import stopped';
$string['now_ingest'] = 'Reading the document';
$string['now_llm'] = 'Extracting questions with AI';
$string['now_lost'] = 'Lost contact with the server, trying again';
$string['now_ocr'] = 'Recognising text on {count} scanned pages';
$string['now_ocr_sub'] = 'The pages are read at the same time on several machines';
$string['now_queued'] = 'Waiting for a turn';
$string['now_queued_sub'] = '{count} document(s) are running ahead of this one';
$string['now_rules'] = 'Extracting questions by rules';
$string['pluginname'] = 'Exam Import (PDF/DOCX/Image)';
$string['pluginname_help'] = 'Upload PDF, DOCX, or image exams to extract questions and import them into the question bank as Moodle XML.';
$string['privacy:metadata'] = 'The AI Document Import plugin does not store any personal data.';
$string['progress_elapsed'] = 'Time elapsed';
$string['progress_loading'] = 'Loading the progress of the import';
$string['progress_title'] = 'Import questions from a document';
$string['skipped'] = 'Skipped';
$string['step_export'] = 'Build and check the XML';
$string['step_ingest'] = 'Read the document';
$string['step_llm'] = 'Extract with AI';
$string['step_ocr'] = 'Recognise text on scanned pages';
$string['step_rules'] = 'Extract by rules';
$string['unit_chunks'] = '{done}/{total} sections';
$string['unit_pages'] = '{done}/{total} pages';
$string['unit_seconds'] = '{secs} s';
$string['why_ingest'] = '{text} pages have a text layer, {scan} pages are scanned images';
$string['why_skipped_disabled'] = 'Skipped: switched off on the server';
$string['why_skipped_no_pages'] = 'Skipped: there are no pages to read';
$string['why_skipped_rules_complete'] = 'Skipped: the rules were enough';
$string['why_skipped_text_layer'] = 'Skipped: every page already has text';

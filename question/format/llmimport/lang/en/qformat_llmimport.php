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

$string['button_viewprogress'] = 'Show progress';
$string['error_backendunreachable'] = 'Failed to connect to the server (HTTP {$a->code} {$a->detail}).';
$string['error_filenotfound'] = 'Uploaded file could not be found.';
$string['error_invalidresponse'] = 'The server returned an invalid response payload.';
$string['error_jobcancelled'] = 'The import was cancelled before it finished.';
$string['error_jobfailed'] = 'The document could not be converted: {$a}';
$string['error_noquestions'] = 'No questions were found in the uploaded file.';
$string['error_serviceunconfigured'] = 'Server URL is not configured (set the qformat_llmimport serviceurl setting or the LLMIMPORT_URL environment variable).';
$string['error_unknownjob'] = 'This import is not known any more. Start the import again from the question bank.';
$string['notice_jobcontinues'] = 'The document is still being processed. The progress is shown on the next page.';
$string['notice_reviewrequired'] = 'Note: Questions were extracted automatically with AI assistance. Please review wording, answer keys, and grades before use.';
$string['notice_validationwarnings'] = 'Validation reported {$a} warning(s) to review (for example, missing answer keys or testcases).';
$string['pluginname'] = 'Exam Import (PDF/DOCX/Image)';
$string['pluginname_help'] = 'Upload PDF, DOCX, or image exams to extract questions and import them into the question bank as Moodle XML.';
$string['privacy:metadata'] = 'The AI Document Import plugin does not store any personal data.';

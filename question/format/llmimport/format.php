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
 * Question import format for PDF, DOCX and image exams, converted by the llmimport service.
 *
 * @package    qformat_llmimport
 * @copyright  2026 FTU
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use qformat_llmimport\job_access;
use qformat_llmimport\service_client;
use qformat_llmimport\service_exception;

/**
 * Hands the uploaded document to the llmimport service as a job and imports the Moodle XML it produces.
 *
 * The service works asynchronously. This format waits for the job for a bounded time inside the web request, so short
 * documents import straight away. A longer job is left running and the lecturer is sent to job.php, which shows the
 * progress and finishes the import through finish.php. The wait stays well below the 100 second limit of Cloudflare.
 */
class qformat_llmimport extends qformat_default {

    /** @var string[] File types the service can read. */
    private const ALLOWED_MIMES = [
        'application/pdf',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    /** @var string[] Extension to use when the uploaded name has none, by MIME type. */
    private const EXTENSIONS = [
        'application/pdf' => '.pdf',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => '.docx',
        'image/jpeg' => '.jpg',
        'image/png' => '.png',
        'image/webp' => '.webp',
    ];

    public function provide_import() {
        return true;
    }

    public function mime_type() {
        return 'application/pdf';
    }

    public function export_file_extension() {
        return '.pdf';
    }

    public function can_import_file($file) {
        return in_array($file->get_mimetype(), self::ALLOWED_MIMES, true);
    }

    public function importprocess() {
        global $OUTPUT, $PAGE;

        $started = microtime(true);

        $filename = !empty($this->filename) ? $this->filename : $this->realfilename;
        if (empty($filename) || !file_exists($filename)) {
            $this->error(get_string('error_filenotfound', 'qformat_llmimport'));
            return false;
        }

        $client = service_client::from_config();
        if ($client === null) {
            $this->error(get_string('error_serviceunconfigured', 'qformat_llmimport'));
            return false;
        }

        $origname = !empty($this->realfilename) ? basename($this->realfilename) : basename($filename);
        $mime = mime_content_type($filename) ?: 'application/octet-stream';
        if (!str_contains($origname, '.')) {
            $origname .= self::EXTENSIONS[$mime] ?? '.pdf';
        }

        try {
            $job = $client->submit($filename, $mime, $origname, current_language());
            $status = $client->wait_for_job($job, $started + service_client::wait_budget());
        } catch (service_exception $e) {
            return $this->fail_unreachable($e);
        }

        switch ($status['state'] ?? '') {
            case 'done':
                return $this->import_job_result($client, $job);
            case 'failed':
                $message = $status['error']['message'] ?? '';
                $this->error(get_string('error_jobfailed', 'qformat_llmimport', s($message)));
                return false;
            case 'cancelled':
                $this->error(get_string('error_jobcancelled', 'qformat_llmimport'));
                return false;
        }

        // The job is still running. Leave it and continue on the progress page, which is not tied to this request.
        job_access::remember($job, [
            'categoryid' => (int)$this->category->id,
            'matchgrades' => $this->matchgrades,
            'stoponerror' => (bool)$this->stoponerror,
            'filename' => $origname,
        ]);
        $url = new moodle_url('/question/format/llmimport/job.php', ['job' => $job, 'category' => $this->category->id]);
        echo $OUTPUT->notification(get_string('notice_jobcontinues', 'qformat_llmimport'),
            \core\output\notification::NOTIFY_INFO);
        echo $OUTPUT->single_button($url, get_string('button_viewprogress', 'qformat_llmimport'), 'get',
            ['type' => single_button::BUTTON_PRIMARY]);
        $PAGE->requires->js_amd_inline('setTimeout(function() { window.location.href = ' .
            json_encode($url->out(false)) . '; }, 800);');
        echo $OUTPUT->footer();
        exit;
    }

    /**
     * Fetch the result of a finished job and import its Moodle XML into the category of this format.
     *
     * @param service_client $client Client for the service that ran the job.
     * @param string $job Id of a job in state done.
     * @return bool Whether the import succeeded.
     */
    public function import_job_result(service_client $client, string $job): bool {
        global $CFG, $OUTPUT;

        try {
            $json = $client->result($job);
        } catch (service_exception $e) {
            return $this->fail_unreachable($e);
        }

        if (empty($json['xml']) || !is_string($json['xml'])) {
            $this->error(get_string('error_invalidresponse', 'qformat_llmimport'));
            return false;
        }

        $xmlstring = $json['xml'];
        if (!str_contains($xmlstring, '<question')) {
            $this->error(get_string('error_noquestions', 'qformat_llmimport'));
            return false;
        }

        require_once($CFG->dirroot . '/question/format/xml/format.php');

        $tempxml = make_request_directory() . '/temp_llmimport_parsed.xml';
        file_put_contents($tempxml, $xmlstring);

        $xmlformat = new qformat_xml();
        $xmlformat->setCategory($this->category);
        $xmlformat->setContexts($this->contexts);
        $xmlformat->setCourse($this->course);
        $xmlformat->setFilename($tempxml);
        $xmlformat->realfilename = $tempxml;
        $xmlformat->matchgrades = $this->matchgrades;
        $xmlformat->stoponerror = $this->stoponerror;

        $result = $xmlformat->importprocess();

        if ($result) {
            echo $OUTPUT->notification(get_string('notice_reviewrequired', 'qformat_llmimport'),
                \core\output\notification::NOTIFY_WARNING);
            if (!empty($json['validation']['warnings'])) {
                $wcount = count($json['validation']['warnings']);
                echo $OUTPUT->notification(get_string('notice_validationwarnings', 'qformat_llmimport', $wcount),
                    \core\output\notification::NOTIFY_INFO);
            }
        }

        @unlink($tempxml);
        return $result;
    }

    /**
     * Report that the service could not be used.
     *
     * @param service_exception $e What went wrong.
     * @return bool Always false, so callers can return it.
     */
    private function fail_unreachable(service_exception $e): bool {
        $a = (object)['code' => $e->httpcode, 'detail' => s($e->detail)];
        $this->error(get_string('error_backendunreachable', 'qformat_llmimport', $a));
        return false;
    }
}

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

namespace qformat_llmimport;

defined('MOODLE_INTERNAL') || die();

/**
 * Client for the llmimport job API.
 *
 * Only the job submission moves a file. Every other call is a short JSON request, so each call has its own small
 * timeout and the web request that uses this client never waits on one long upstream response. Plain PHP curl is used
 * on purpose: Moodle's own curl helper refuses private hosts and non-standard ports, which is where the service runs.
 *
 * @package    qformat_llmimport
 * @copyright  2026 FTU
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class service_client {

    /** @var int Seconds allowed to open the connection. */
    const CONNECT_TIMEOUT = 5;

    /** @var int Upper bound for the time of one call, in seconds. */
    const MAX_CALL_TIMEOUT = 30;

    /** @var int Default time of one call, in seconds. */
    const DEFAULT_CALL_TIMEOUT = 20;

    /** @var int Default in-request wait for a job, in seconds. */
    const DEFAULT_WAIT_BUDGET = 45;

    /** @var int Hard maximum of the in-request wait, in seconds. */
    const MAX_WAIT_BUDGET = 80;

    /** @var string[] Job states after which nothing changes any more. */
    const FINAL_STATES = ['done', 'failed', 'cancelled'];

    /** @var string Base URL without a trailing slash or path. */
    private $baseurl;

    /** @var string Bearer token, empty when the service is open. */
    private $token;

    /** @var int Time of one call in seconds. */
    private $timeout;

    /**
     * Constructor.
     *
     * @param string $baseurl Service base URL.
     * @param string $token Optional bearer token.
     * @param int $timeout Time of one call in seconds, capped at MAX_CALL_TIMEOUT.
     */
    public function __construct(string $baseurl, string $token = '', int $timeout = self::DEFAULT_CALL_TIMEOUT) {
        $this->baseurl = self::normalise_url($baseurl);
        $this->token = trim($token);
        $this->timeout = max(1, min($timeout, self::MAX_CALL_TIMEOUT));
    }

    /**
     * Build a client from the plugin settings, falling back to the environment.
     *
     * @return service_client|null Null when no service URL is configured anywhere.
     */
    public static function from_config(): ?service_client {
        $url = trim((string)get_config('qformat_llmimport', 'serviceurl'));
        if ($url === '') {
            $url = trim((string)getenv('LLMIMPORT_URL'));
        }
        if ($url === '') {
            return null;
        }
        $token = trim((string)get_config('qformat_llmimport', 'servicetoken'));
        if ($token === '') {
            $token = trim((string)getenv('LLMIMPORT_TOKEN'));
        }
        $timeout = (int)get_config('qformat_llmimport', 'timeout');
        return new self($url, $token, $timeout > 0 ? $timeout : self::DEFAULT_CALL_TIMEOUT);
    }

    /**
     * The in-request wait budget in seconds, from the plugin settings.
     *
     * @return int Between 0 and MAX_WAIT_BUDGET.
     */
    public static function wait_budget(): int {
        $configured = get_config('qformat_llmimport', 'waitbudget');
        $budget = ($configured === false || $configured === '') ? self::DEFAULT_WAIT_BUDGET : (int)$configured;
        return max(0, min($budget, self::MAX_WAIT_BUDGET));
    }

    /**
     * Reduce a configured URL to the service root. Old settings may carry an API path.
     *
     * @param string $url Configured URL.
     * @return string Base URL without trailing slash.
     */
    public static function normalise_url(string $url): string {
        $url = trim($url);
        $apipos = strpos($url, '/api/');
        if ($apipos !== false) {
            $url = substr($url, 0, $apipos);
        }
        return rtrim($url, '/?');
    }

    /**
     * Whether a string looks like a job id the service could have issued.
     *
     * @param string $job Candidate id.
     * @return bool
     */
    public static function is_valid_job_id(string $job): bool {
        return (bool)preg_match('/^[A-Za-z0-9_-]{4,64}$/', $job);
    }

    /**
     * Submit a document and start a job.
     *
     * @param string $path Local path of the uploaded file.
     * @param string $mime MIME type of the file.
     * @param string $name Original file name, with its extension.
     * @param string $locale Moodle language code, used for the review notices in the output.
     * @param string $category Optional question category path for the XML.
     * @return string The job id.
     * @throws service_exception
     */
    public function submit(string $path, string $mime, string $name, string $locale, string $category = ''): string {
        $query = ['locale' => $locale];
        if ($category !== '') {
            $query['category'] = $category;
        }
        $data = $this->call('POST', '/api/v1/jobs', $query, ['file' => new \CURLFile($path, $mime, $name)]);
        if (empty($data['job']) || !is_string($data['job']) || !self::is_valid_job_id($data['job'])) {
            throw new service_exception(0, 'the service did not return a job id');
        }
        return $data['job'];
    }

    /**
     * Fetch the status document of a job.
     *
     * @param string $job Job id.
     * @return array Decoded status document.
     * @throws service_exception
     */
    public function status(string $job): array {
        return $this->call('GET', '/api/v1/jobs/' . $this->check_id($job));
    }

    /**
     * Fetch the finished result of a job.
     *
     * @param string $job Job id.
     * @return array Decoded result with the xml and validation keys.
     * @throws service_exception
     */
    public function result(string $job): array {
        return $this->call('GET', '/api/v1/jobs/' . $this->check_id($job) . '/result');
    }

    /**
     * Cancel a job. Cancelling a finished job is harmless.
     *
     * @param string $job Job id.
     * @return array Decoded answer of the service.
     * @throws service_exception
     */
    public function cancel(string $job): array {
        return $this->call('DELETE', '/api/v1/jobs/' . $this->check_id($job));
    }

    /**
     * Poll a job until it reaches a final state or the deadline passes.
     *
     * A few failed polls in a row are tolerated, since the caller can only fall back to the progress page anyway.
     *
     * @param string $job Job id.
     * @param float $deadline Absolute time from microtime(true) after which polling stops.
     * @return array The last status document seen.
     * @throws service_exception When the service keeps failing.
     */
    public function wait_for_job(string $job, float $deadline): array {
        $polls = 0;
        $failures = 0;
        $status = null;
        while (true) {
            try {
                $status = $this->status($job);
                $failures = 0;
            } catch (service_exception $e) {
                if ($e->httpcode === 404 || ++$failures >= 3) {
                    throw $e;
                }
            }
            if ($status !== null && in_array($status['state'] ?? '', self::FINAL_STATES, true)) {
                return $status;
            }
            if (microtime(true) >= $deadline) {
                break;
            }
            usleep(++$polls <= 3 ? 300000 : 1000000);
        }
        if ($status === null) {
            throw new service_exception(0, 'the service did not answer in time');
        }
        return $status;
    }

    /**
     * Validate a job id before it is placed in a URL.
     *
     * @param string $job Job id.
     * @return string The same id.
     */
    private function check_id(string $job): string {
        if (!self::is_valid_job_id($job)) {
            throw new \InvalidArgumentException('Invalid job id');
        }
        return $job;
    }

    /**
     * Perform one HTTP call and decode the JSON answer.
     *
     * @param string $method HTTP method.
     * @param string $path Path below the base URL.
     * @param array $query Query parameters.
     * @param array|null $fields Multipart fields, only for POST.
     * @return array Decoded JSON object.
     * @throws service_exception
     */
    private function call(string $method, string $path, array $query = [], ?array $fields = null): array {
        $url = $this->baseurl . $path;
        if ($query) {
            $url .= '?' . http_build_query($query);
        }
        $headers = ['Accept: application/json'];
        if ($this->token !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->token;
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        if ($fields !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $fields);
        }
        $body = curl_exec($ch);
        $error = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($body === false) {
            // The curl message names the service address, so it only goes to the server log.
            error_log('qformat_llmimport: request to the service failed: ' . ($error !== '' ? $error : 'no response'));
            throw new service_exception(0, 'no connection');
        }
        $decoded = json_decode((string)$body, true);
        if ($code < 200 || $code >= 300) {
            $detail = is_array($decoded) && isset($decoded['detail']) && is_string($decoded['detail'])
                ? $decoded['detail']
                : substr(trim((string)$body), 0, 200);
            throw new service_exception($code, $detail);
        }
        if (!is_array($decoded)) {
            throw new service_exception($code, 'the service returned a response that is not JSON');
        }
        return $decoded;
    }
}

<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_ftdsassistant\local;

/**
 * Minimal JSON-over-HTTP client for Open WebUI.
 *
 * Uses raw PHP curl rather than Moodle's \curl wrapper: the OWUI host is an
 * admin-configured private address (192.168.122.x) which Moodle's
 * curlsecurityblockedhosts list blocks by design for user-supplied URLs.
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class owui_http {

    /**
     * Configured OWUI base URL without trailing slash.
     *
     * @return string
     */
    public static function base_url(): string {
        $url = trim((string)get_config('local_ftdsassistant', 'owuiurl'));
        return rtrim($url !== '' ? $url : 'http://owui.internal:3001', '/');
    }

    /**
     * Perform a request.
     *
     * @param string $method GET or POST
     * @param string $path Path starting with /
     * @param string $token Bearer credential
     * @param array|null $body JSON body for POST
     * @param int $timeout Total timeout in seconds
     * @return array{code:int, json:mixed, error:string}
     */
    public static function request(string $method, string $path, string $token, ?array $body = null,
            int $timeout = 20): array {
        $ch = curl_init(self::base_url() . $path);
        $headers = ['Accept: application/json', 'Authorization: Bearer ' . $token];
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ];
        if ($method === 'POST') {
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = json_encode($body ?? new \stdClass(), JSON_UNESCAPED_UNICODE);
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = $raw === false ? curl_error($ch) : '';
        curl_close($ch);
        $json = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if ($error === '' && $code >= 400) {
            $detail = is_array($json) ? ($json['detail'] ?? $json['error']['message'] ?? $json['message'] ?? null) : null;
            $error = is_string($detail) ? $detail : ('HTTP ' . $code);
        }
        return ['code' => $code, 'json' => $json, 'error' => $error];
    }
}

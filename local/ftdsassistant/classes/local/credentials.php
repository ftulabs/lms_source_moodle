<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_ftdsassistant\local;

/**
 * Per-admin OWUI credentials. Each Moodle admin is mapped to the OWUI account
 * with the SAME email, so the OWUI tool (which reads __user__) attributes
 * every action to the right person. A credential that resolves to another
 * email is refused, unless the site admin explicitly linked that admin to a
 * different OWUI email (setting owuiemail_<userid>, e.g. the shared Moodle
 * "admin" account acting as admin@example.edu.vn).
 *
 * @package    local_ftdsassistant
 * @copyright  2026 FTU Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class credentials {

    /**
     * Stored credential for a Moodle user ('' when none).
     *
     * @param int $userid
     * @return string
     */
    public static function get_token(int $userid): string {
        return trim((string)get_config('local_ftdsassistant', 'token_' . $userid));
    }

    /**
     * OWUI email this Moodle user must resolve to: the explicit link if set, else their Moodle email.
     *
     * @param \stdClass $user
     * @return string
     */
    public static function expected_email(\stdClass $user): string {
        $linked = trim((string)get_config('local_ftdsassistant', 'owuiemail_' . $user->id));
        return $linked !== '' ? $linked : trim((string)$user->email);
    }

    /**
     * Expiry timestamp of a JWT, without verifying it (display/early check only).
     *
     * @param string $token
     * @return int|null
     */
    public static function jwt_expiry(string $token): ?int {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }
        $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
        return is_array($payload) && isset($payload['exp']) ? (int)$payload['exp'] : null;
    }

    /**
     * Check that $user has a working credential whose OWUI identity has the same email.
     *
     * @param \stdClass $user Moodle user record (needs id, email)
     * @return array{ok:bool, token:string, owuiemail:string, message:string, transient:bool}
     */
    public static function check(\stdClass $user): array {
        $c = 'local_ftdsassistant';
        $fail = fn(string $msg, bool $transient = false) =>
            ['ok' => false, 'token' => '', 'owuiemail' => '', 'message' => $msg, 'transient' => $transient];

        $token = self::get_token((int)$user->id);
        if ($token === '') {
            return $fail(get_string('err_notlinked', $c, s($user->email)));
        }
        $exp = self::jwt_expiry($token);
        if ($exp !== null && $exp < time()) {
            return $fail(get_string('err_tokenexpired', $c, userdate($exp)));
        }
        $r = owui_http::request('GET', '/api/v1/auths/', $token, null, 10);
        if ($r['code'] === 401 || $r['code'] === 403) {
            return $fail(get_string('err_tokeninvalid', $c, $r['code']));
        }
        if ($r['code'] !== 200 || !is_array($r['json'])) {
            return $fail(get_string('err_owuidown', $c, s($r['error'] ?: ('HTTP ' . $r['code']))), true);
        }
        $owuiemail = (string)($r['json']['email'] ?? '');
        $expected = self::expected_email($user);
        if ($owuiemail === '' || \core_text::strtolower($owuiemail) !== \core_text::strtolower($expected)) {
            return $fail(get_string('err_emailmismatch', $c, (object)['owui' => s($owuiemail), 'moodle' => s($expected)]));
        }
        return ['ok' => true, 'token' => $token, 'owuiemail' => $owuiemail, 'message' => '', 'transient' => false];
    }
}

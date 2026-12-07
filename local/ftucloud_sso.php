<?php
// FTU Cloud sign-in bridge, served by Moodle at /local/ftucloud_sso.php.
//
// FTU Cloud sends the browser here with ?state=<random>. require_login() signs
// the student in with whatever method their account uses (Google OAuth2 or a
// Moodle password), and this page returns them to FTU Cloud with an assertion
// of who they are: base64url(JSON claims) "." base64url(HMAC-SHA256). The key
// is shared with FTU Cloud (FTUCLOUD_SSO_SECRET) and read from KEY_FILE, which
// must be readable by the web server user only.
//
// Sign-out: FTU Cloud's panel sends the browser here with ?logout=<token>
// after ending its own session. The token is signed by FTU Cloud with the same
// key, carries purpose "logout", lives at most 120 s and has a nonce used once,
// so another site cannot sign people out of Moodle and a token cannot be
// replayed. This page then ends the Moodle session and returns to FTU Cloud's
// fixed sign-in page; it never takes a return URL from the request.
//
// Install (on the Moodle host):
//   sudo install -o root -g www-data -m 640 /dev/stdin /etc/moodle-ftucloud/sso.key
//   sudo install -o root -g www-data -m 644 ftucloud_sso.php \
//        /var/www/html/moodle/local/ftucloud_sso.php

require(__DIR__ . '/../config.php');

const FTUCLOUD_AUDIENCE = 'cloud.ftds.online';
const FTUCLOUD_CALLBACK = 'https://cloud.ftds.online/api/auth/sso/callback';
const FTUCLOUD_KEY_FILE = '/etc/moodle-ftucloud/sso.key';
const FTUCLOUD_LIFETIME_S = 120;
const FTUCLOUD_SIGNED_OUT = 'https://cloud.ftds.online/';
const FTUCLOUD_CLOCK_SKEW_S = 60;

function ftucloud_b64url(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function ftucloud_b64url_decode(string $data) {
    return base64_decode(strtr($data, '-_', '+/'), true);
}

function ftucloud_key(): string {
    $key = @file_get_contents(FTUCLOUD_KEY_FILE);
    $key = $key === false ? '' : trim($key);
    if ($key === '') {
        throw new moodle_exception('generalexceptionmessage', 'error', '',
            'FTU Cloud sign-in is not configured on this Moodle.');
    }
    return $key;
}

// Returns the token's nonce, or null when the token must be refused.
function ftucloud_logout_nonce(string $token, string $key, int $now) {
    if ($token === '' || strlen($token) > 4096) {
        return null;
    }
    $parts = explode('.', $token);
    if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
        return null;
    }
    $expected = ftucloud_b64url(hash_hmac('sha256', $parts[0], $key, true));
    if (!hash_equals($expected, $parts[1])) {
        return null;
    }
    $json = ftucloud_b64url_decode($parts[0]);
    $claims = $json === false ? null : json_decode($json, true);
    if (!is_array($claims)
            || ($claims['v'] ?? null) !== 1
            || ($claims['purpose'] ?? null) !== 'logout'
            || ($claims['aud'] ?? null) !== FTUCLOUD_AUDIENCE
            || !is_int($claims['iat'] ?? null)
            || !is_int($claims['exp'] ?? null)
            || !is_string($claims['nonce'] ?? null)
            || !preg_match('/^[A-Za-z0-9_-]{22,64}$/', $claims['nonce'])) {
        return null;
    }
    if ($claims['exp'] - $claims['iat'] > FTUCLOUD_LIFETIME_S
            || $claims['iat'] > $now + FTUCLOUD_CLOCK_SKEW_S
            || $claims['exp'] < $now) {
        return null;
    }
    return $claims['nonce'];
}

$logout = optional_param('logout', '', PARAM_RAW_TRIMMED);
if ($logout !== '') {
    $PAGE->set_url(new moodle_url('/local/ftucloud_sso.php'));
    $PAGE->set_context(context_system::instance());
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    $nonce = ftucloud_logout_nonce($logout, ftucloud_key(), time());
    // A refused token changes nothing here; the panel session is already over.
    if ($nonce === null) {
        redirect(new moodle_url(FTUCLOUD_SIGNED_OUT));
    }
    // One use per nonce, kept past the token's lifetime in Moodle's cache.
    $used = cache::make_from_params(cache_store::MODE_APPLICATION, 'local_ftucloud', 'logoutnonce',
        [], ['simplekeys' => true, 'ttl' => 2 * FTUCLOUD_LIFETIME_S]);
    $nonceKey = strtr($nonce, '-', '_');
    if ($used->get($nonceKey) !== false) {
        redirect(new moodle_url(FTUCLOUD_SIGNED_OUT));
    }
    $used->set($nonceKey, 1);
    if (isloggedin()) {
        require_logout();
    }
    redirect(new moodle_url(FTUCLOUD_SIGNED_OUT));
}

$state = required_param('state', PARAM_ALPHANUMEXT);
if (strlen($state) < 32 || strlen($state) > 128) {
    throw new moodle_exception('invalidparameter', 'debug');
}

$PAGE->set_url(new moodle_url('/local/ftucloud_sso.php', ['state' => $state]));
$PAGE->set_context(context_system::instance());
require_login(null, false);
if (isguestuser()) {
    throw new moodle_exception('noguest');
}

$key = ftucloud_key();

$now = time();
$claims = [
    'v' => 1,
    'aud' => FTUCLOUD_AUDIENCE,
    'state' => $state,
    'iat' => $now,
    'exp' => $now + FTUCLOUD_LIFETIME_S,
    'sub' => (int) $USER->id,
    'username' => core_text::strtolower($USER->username),
    'fullname' => fullname($USER),
    'email' => $USER->email,
];
$body = ftucloud_b64url(json_encode($claims, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
$signature = ftucloud_b64url(hash_hmac('sha256', $body, $key, true));

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
redirect(new moodle_url(FTUCLOUD_CALLBACK, ['assertion' => $body . '.' . $signature]));

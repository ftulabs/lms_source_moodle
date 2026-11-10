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
// Install (on the Moodle host):
//   sudo install -o root -g www-data -m 640 /dev/stdin /etc/moodle-ftucloud/sso.key
//   sudo install -o root -g www-data -m 644 ftucloud_sso.php \
//        /var/www/html/moodle/local/ftucloud_sso.php

require(__DIR__ . '/../config.php');

const FTUCLOUD_AUDIENCE = 'cloud.ftds.online';
const FTUCLOUD_CALLBACK = 'https://cloud.ftds.online/api/auth/sso/callback';
const FTUCLOUD_KEY_FILE = '/etc/moodle-ftucloud/sso.key';
const FTUCLOUD_LIFETIME_S = 120;

function ftucloud_b64url(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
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

$key = @file_get_contents(FTUCLOUD_KEY_FILE);
$key = $key === false ? '' : trim($key);
if ($key === '') {
    throw new moodle_exception('generalexceptionmessage', 'error', '',
        'FTU Cloud sign-in is not configured on this Moodle.');
}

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

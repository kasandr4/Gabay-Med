<?php
// includes/sms.php
// Text messages through iProg SMS (https://www.iprogsms.com/api/v1/...),
// with an admin on/off switch so credits are only used when SMS is ON
// (admin -> System Settings -> SMS, sql/sms_settings_2026-12-06.sql).
//
// WHEN IS SMS ACTUALLY SENT? sms_status() decides, in this order:
//   1. SMS_TEST_MODE=true in .env  -> OFF (override, e.g. while testing)
//   2. sms_enabled setting is 0     -> OFF (the default)
//   3. no API token                 -> OFF (and System Settings warns the admin)
//   4. otherwise                    -> ON
// The token is the one saved on System Settings (encrypted with APP_KEY), or
// IPROG_SMS_API_TOKEN from .env when none is saved there.
//
// WHEN OFF, sms_send() never calls iProg (no credit used): it logs a 'test'
// row and returns status 'test'.
//
// ONE-TIME CODES (2026-12-08): the switch decides the CHANNEL - otp_channel():
//   SMS ON  -> the code goes by SMS only (to the mobile number)
//   SMS OFF -> the code goes by email only (includes/mailer.php, Gmail)
// SMS_TEST_MODE=true (or no token) counts as OFF. otp_deliver() sends one
// code by one channel; sign-up (includes/registration.php) and Forgot
// Password (forgot-password.php) both use it. If an SMS fails, those pages
// offer "Send the code by email instead". There is no on-screen test code
// any more: only APP_DEBUG_SHOW_CODE=true with APP_ENV=local shows the code,
// and only when the EMAIL itself couldn't be sent (otp_debug_code_allowed()).
//
// Every message (sent / failed / test) is written to sms_log with only the
// last 4 digits of the number, so the admin can see what used credits.
// Never throws: a network or provider problem comes back as status 'failed'.

require_once __DIR__ . '/../config/env.php';
require_once __DIR__ . '/system_settings.php';

const SMS_API_BASE = 'https://www.iprogsms.com/api/v1';
const SMS_CREDITS_CACHE_SECONDS = 300;   // ask iProg for the balance at most every 5 minutes
const SMS_LOW_CREDITS = 2;               // "Low credits" warning at this many or fewer
const SMS_HTTP_TIMEOUT = 10;             // seconds

/** iProg base URL. IPROG_SMS_BASE_URL in .env overrides it (local testing only). */
function sms_api_base(): string
{
    $override = trim((string) getenv('IPROG_SMS_BASE_URL'));
    return $override !== '' ? rtrim($override, '/') : SMS_API_BASE;
}

/** true for "1", "true", "yes", "on" (any case). */
function sms_env_flag(string $key): bool
{
    return in_array(strtolower(trim((string) getenv($key))), ['1', 'true', 'yes', 'on'], true);
}

function sms_is_production(): bool
{
    return strtolower(trim((string) getenv('APP_ENV'))) === 'production';
}

/**
 * Show a code on screen? Only when the email carrying it failed AND this is a
 * local copy (APP_ENV=local) with APP_DEBUG_SHOW_CODE=true. Never live.
 */
function otp_debug_code_allowed(): bool
{
    return strtolower(trim((string) getenv('APP_ENV'))) === 'local' && sms_env_flag('APP_DEBUG_SHOW_CODE');
}

// ---------------------------------------------------------------------------
// Token encryption (AES-256-GCM, key derived from APP_KEY in .env)
// ---------------------------------------------------------------------------

/** 32-byte key from APP_KEY, or '' when APP_KEY isn't set. */
function sms_crypto_key(): string
{
    $appKey = trim((string) getenv('APP_KEY'));
    return $appKey === '' ? '' : hash('sha256', 'gabaymed-sms|' . $appKey, true);
}

/** 'v1:' + base64(iv | tag | ciphertext), or '' when it can't be encrypted. */
function sms_encrypt(string $plain): string
{
    $key = sms_crypto_key();
    if ($key === '' || $plain === '') {
        return '';
    }
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return $cipher === false ? '' : 'v1:' . base64_encode($iv . $tag . $cipher);
}

/** The plain text, or '' when it's empty, damaged, or APP_KEY changed. */
function sms_decrypt(string $stored): string
{
    $key = sms_crypto_key();
    if ($key === '' || strncmp($stored, 'v1:', 3) !== 0) {
        return '';
    }
    $raw = base64_decode(substr($stored, 3), true);
    if ($raw === false || strlen($raw) < 29) {
        return '';
    }
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $plain === false ? '' : $plain;
}

// ---------------------------------------------------------------------------
// Settings (read fresh, not through get_setting()'s per-request cache, so a
// page that saves and then reads in the same request sees the new value)
// ---------------------------------------------------------------------------

function sms_setting_raw(mysqli $conn, string $key): string
{
    $stmt = $conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_row();
    $stmt->close();
    return $row ? (string) $row[0] : '';
}

/** Writes an 'sms' category setting (the row exists from the migration). */
function sms_setting_write(mysqli $conn, string $key, string $value, ?int $adminId = null): void
{
    $stmt = $conn->prepare(
        "UPDATE system_settings SET setting_value = ?, updated_by = COALESCE(?, updated_by), updated_at = NOW()
         WHERE setting_key = ? AND category = 'sms'"
    );
    $stmt->bind_param('sis', $value, $adminId, $key);
    $stmt->execute();
    $stmt->close();
}

/** The admin's switch (ignores the token and SMS_TEST_MODE). */
function sms_switch_on(mysqli $conn): bool
{
    return sms_setting_raw($conn, 'sms_enabled') === '1';
}

/** Is a token saved on System Settings (and readable with today's APP_KEY)? */
function sms_has_saved_token(mysqli $conn): bool
{
    return sms_saved_token($conn) !== '';
}

function sms_saved_token(mysqli $conn): string
{
    $stored = sms_setting_raw($conn, 'sms_api_token_enc');
    return $stored === '' ? '' : sms_decrypt($stored);
}

/** True when a token is saved but can't be decrypted (APP_KEY missing or changed). */
function sms_saved_token_unreadable(mysqli $conn): bool
{
    $stored = sms_setting_raw($conn, 'sms_api_token_enc');
    return $stored !== '' && sms_decrypt($stored) === '';
}

/** The token to use: saved one first, then IPROG_SMS_API_TOKEN from .env. */
function sms_token(mysqli $conn): string
{
    $saved = sms_saved_token($conn);
    return $saved !== '' ? $saved : trim((string) getenv('IPROG_SMS_API_TOKEN'));
}

/** Where the token in use comes from: 'saved', 'env' or ''. */
function sms_token_source(mysqli $conn): string
{
    if (sms_saved_token($conn) !== '') {
        return 'saved';
    }
    return trim((string) getenv('IPROG_SMS_API_TOKEN')) !== '' ? 'env' : '';
}

/**
 * ['on' => bool, 'reason' => 'on' | 'forced_off' | 'off' | 'no_token'].
 * 'on' is the only state in which iProg is called.
 */
function sms_status(mysqli $conn): array
{
    if (sms_env_flag('SMS_TEST_MODE')) {
        return ['on' => false, 'reason' => 'forced_off'];
    }
    if (!sms_switch_on($conn)) {
        return ['on' => false, 'reason' => 'off'];
    }
    if (sms_token($conn) === '') {
        return ['on' => false, 'reason' => 'no_token'];
    }
    return ['on' => true, 'reason' => 'on'];
}

function sms_is_on(mysqli $conn): bool
{
    return sms_status($conn)['on'];
}

// ---------------------------------------------------------------------------
// Numbers
// ---------------------------------------------------------------------------

/** '639171234567' for any PH mobile format (+63 917..., 0917..., 917...), or '' if not one. */
function sms_normalize_phone(string $phone): string
{
    $d = preg_replace('/\D/', '', $phone);
    if (preg_match('/^09\d{9}$/', $d)) {
        $d = '63' . substr($d, 1);
    } elseif (preg_match('/^9\d{9}$/', $d)) {
        $d = '63' . $d;
    }
    return preg_match('/^639\d{9}$/', $d) ? $d : '';
}

/** "••7784" */
function sms_mask_tail(string $tail): string
{
    return $tail === '' ? '—' : "\u{2022}\u{2022}" . $tail;
}

// ---------------------------------------------------------------------------
// HTTP
// ---------------------------------------------------------------------------

/**
 * One request to iProg. Returns ['ok' => bool (HTTP answered), 'code' => int,
 * 'json' => ?array, 'error' => string]. The token is never logged.
 */
function sms_http(string $method, string $path, array $params): array
{
    $url = sms_api_base() . $path;
    $body = http_build_query($params);
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL            => $method === 'GET' ? $url . '?' . $body : $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => SMS_HTTP_TIMEOUT,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = $raw === false ? curl_error($ch) : '';
    curl_close($ch);
    if ($raw === false) {
        return ['ok' => false, 'code' => 0, 'json' => null, 'error' => 'Could not reach iProg SMS (' . $err . ').'];
    }
    $json = json_decode((string) $raw, true);
    return ['ok' => true, 'code' => $code, 'json' => is_array($json) ? $json : null, 'error' => ''];
}

/** A short, safe message from an iProg reply (no token, max 200 chars). */
function sms_reply_message(array $res, string $fallback): string
{
    $msg = $res['error'] !== '' ? $res['error'] : (string) ($res['json']['message'] ?? '');
    if ($msg === '') {
        $msg = $fallback . ($res['code'] ? " (HTTP {$res['code']})" : '');
    }
    return mb_substr(preg_replace('/api_token=[^&\s]+/i', 'api_token=***', $msg), 0, 200);
}

// ---------------------------------------------------------------------------
// Sending
// ---------------------------------------------------------------------------

function sms_log(mysqli $conn, string $purpose, string $phone, string $status, ?string $ref, ?string $error, ?int $userId, ?int $sentBy): void
{
    try {
        $tail = substr(preg_replace('/\D/', '', $phone), -4);
        $stmt = $conn->prepare(
            "INSERT INTO sms_log (purpose, phone_tail, status, provider_ref, error, user_id, sent_by) VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->bind_param('sssssii', $purpose, $tail, $status, $ref, $error, $userId, $sentBy);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        error_log('sms.php: could not write sms_log: ' . $e->getMessage());
    }
}

/**
 * Sends one text. Returns ['status' => 'sent' | 'failed' | 'test', 'error' => string].
 *   test   - SMS is off (switch, SMS_TEST_MODE or no token): iProg was NOT
 *            called and no credit was used.
 *   failed - bad number, network problem, or iProg refused it.
 * $ignoreSwitch: send even though the admin's switch is off (Forgot Password
 * for an account with no email). SMS_TEST_MODE and a missing token still win.
 */
function sms_send(mysqli $conn, string $phone, string $message, string $purpose, ?int $userId = null, ?int $sentBy = null, bool $ignoreSwitch = false): array
{
    $status = sms_status($conn);
    if (!$status['on'] && !($ignoreSwitch && $status['reason'] === 'off' && sms_token($conn) !== '')) {
        sms_log($conn, $purpose, $phone, 'test', null, 'SMS off (' . $status['reason'] . ')', $userId, $sentBy);
        return ['status' => 'test', 'error' => ''];
    }
    $number = sms_normalize_phone($phone);
    if ($number === '') {
        sms_log($conn, $purpose, $phone, 'failed', null, 'Not a Philippine mobile number.', $userId, $sentBy);
        return ['status' => 'failed', 'error' => 'Not a Philippine mobile number.'];
    }
    $res = sms_http('POST', '/sms_messages', [
        'api_token'    => sms_token($conn),
        'phone_number' => $number,
        'message'      => $message,
    ]);
    $json = $res['json'] ?? [];
    $okStatus = $json['status'] ?? null;
    if ($res['ok'] && ((int) $okStatus === 200 || $okStatus === 'success')) {
        $ref = isset($json['message_id']) ? mb_substr((string) $json['message_id'], 0, 64) : null;
        sms_log($conn, $purpose, $number, 'sent', $ref, null, $userId, $sentBy);
        sms_credits_forget($conn); // the balance changed
        return ['status' => 'sent', 'error' => ''];
    }
    $error = sms_reply_message($res, 'iProg SMS did not accept the message');
    error_log("sms.php: {$purpose} SMS to ••" . substr($number, -4) . " failed: {$error}");
    sms_log($conn, $purpose, $number, 'failed', null, $error, $userId, $sentBy);
    return ['status' => 'failed', 'error' => $error];
}

// ---------------------------------------------------------------------------
// One-time codes: which channel, masked destinations, delivery
// ---------------------------------------------------------------------------

/** 'sms' when SMS is on (switch + token, no SMS_TEST_MODE), otherwise 'email'. */
function otp_channel(mysqli $conn): string
{
    return sms_is_on($conn) ? 'sms' : 'email';
}

/** Can a text go out if we ignore the admin's switch (has a token, no SMS_TEST_MODE)? */
function otp_sms_possible(mysqli $conn): bool
{
    $s = sms_status($conn);
    return $s['on'] || ($s['reason'] === 'off' && sms_token($conn) !== '');
}

/** "+639171234567" -> "0917•••4567". */
function otp_mask_phone(string $phone): string
{
    $n = sms_normalize_phone($phone);
    if ($n === '') {
        $d = preg_replace('/\D/', '', $phone);
        return $d === '' ? "\u{2014}" : "\u{2022}\u{2022}\u{2022}" . substr($d, -4);
    }
    $local = '0' . substr($n, 2);
    return substr($local, 0, 4) . "\u{2022}\u{2022}\u{2022}" . substr($local, -4);
}

/** "kasandra@gmail.com" -> "ka•••@gmail.com". */
function otp_mask_email(string $email): string
{
    [$user, $domain] = array_pad(explode('@', $email, 2), 2, '');
    return mb_substr($user, 0, 2) . "\u{2022}\u{2022}\u{2022}@" . $domain;
}

function otp_mask(string $channel, array $to): string
{
    return $channel === 'sms' ? otp_mask_phone((string) ($to['phone'] ?? '')) : otp_mask_email((string) ($to['email'] ?? ''));
}

/**
 * Sends one code by ONE channel. Nothing is sent by the other.
 *   $to   = ['phone' => ..., 'email' => ..., 'name' => ...]
 *   $text = ['purpose' => 'signup' | 'password_reset', 'what' => 'sign-up',
 *            'minutes' => 10, 'subject' => ..., 'html' => email body]
 * Returns ['status' => 'sent' | 'failed', 'channel' => 'sms' | 'email',
 *          'to' => masked destination, 'error' => reason (for logs, never
 *          the token), 'dev_code' => '' | code (otp_debug_code_allowed() and
 *          the email failed)].
 */
function otp_deliver(mysqli $conn, string $channel, array $to, string $code, array $text, ?int $userId = null, bool $ignoreSwitch = false): array
{
    $out = ['status' => 'failed', 'channel' => $channel, 'to' => otp_mask($channel, $to), 'error' => '', 'dev_code' => ''];
    if ($channel === 'sms') {
        $message = "Your GabayMed {$text['what']} code is {$code}. It expires in {$text['minutes']} minutes. Do not share this code with anyone.";
        $r = sms_send($conn, (string) ($to['phone'] ?? ''), $message, $text['purpose'], $userId, null, $ignoreSwitch);
        if ($r['status'] === 'sent') {
            $out['status'] = 'sent';
        } else {
            $out['error'] = $r['status'] === 'test' ? 'SMS is off.' : $r['error'];
        }
        return $out;
    }
    require_once __DIR__ . '/mailer.php';
    $email = (string) ($to['email'] ?? '');
    if ($email !== '' && send_email($email, (string) ($to['name'] ?? ''), $text['subject'], $text['html'])) {
        $out['status'] = 'sent';
        return $out;
    }
    $out['error'] = $email === '' ? 'No email address.' : (mailer_last_error() ?: 'The email could not be sent.');
    error_log("sms.php: {$text['purpose']} code email for user " . ($userId ?? '-') . " failed: {$out['error']}");
    if (otp_debug_code_allowed()) {
        $out['dev_code'] = $code;
    }
    return $out;
}

// ---------------------------------------------------------------------------
// Credits (GET /account/sms_credits) - doesn't use a credit
// ---------------------------------------------------------------------------

function sms_credits_forget(mysqli $conn): void
{
    sms_setting_write($conn, 'sms_credits_cache', '');
}

/**
 * ['ok' => bool, 'credits' => ?int, 'checked_at' => ?int, 'cached' => bool, 'error' => string].
 * Uses the 5-minute cache unless $force. Needs a token, not the switch: the
 * admin can see the balance before turning SMS on.
 */
function sms_credits(mysqli $conn, bool $force = false): array
{
    $token = sms_token($conn);
    if ($token === '') {
        return ['ok' => false, 'credits' => null, 'checked_at' => null, 'cached' => false, 'error' => 'No API token saved.'];
    }
    $cache = sms_setting_raw($conn, 'sms_credits_cache');
    if (!$force && preg_match('/^(-?\d+(?:\.\d+)?)\|(\d+)$/', $cache, $m) && (time() - (int) $m[2]) < SMS_CREDITS_CACHE_SECONDS) {
        return ['ok' => true, 'credits' => (int) floor((float) $m[1]), 'checked_at' => (int) $m[2], 'cached' => true, 'error' => ''];
    }
    $res = sms_http('GET', '/account/sms_credits', ['api_token' => $token]);
    $balance = $res['json']['data']['load_balance'] ?? null;
    if ($res['ok'] && is_numeric($balance)) {
        $now = time();
        sms_setting_write($conn, 'sms_credits_cache', $balance . '|' . $now);
        return ['ok' => true, 'credits' => (int) floor((float) $balance), 'checked_at' => $now, 'cached' => false, 'error' => ''];
    }
    return ['ok' => false, 'credits' => null, 'checked_at' => null, 'cached' => false,
        'error' => sms_reply_message($res, 'Could not read the credits')];
}

// ---------------------------------------------------------------------------
// Recent messages (System Settings)
// ---------------------------------------------------------------------------

function sms_recent(mysqli $conn, int $limit = 10): array
{
    $limit = max(1, min(50, $limit));
    $res = $conn->query("SELECT sms_id, created_at, purpose, phone_tail, status, error FROM sms_log ORDER BY sms_id DESC LIMIT {$limit}");
    return $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}

const SMS_PURPOSE_LABELS = [
    'signup'         => 'Sign-up code',
    'password_reset' => 'Password reset code',
    'test'           => 'Test message',
];

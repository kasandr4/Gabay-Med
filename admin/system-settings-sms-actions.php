<?php
// admin/system-settings-sms-actions.php
// System Settings -> SMS tab (2026-12-06, sql/sms_settings_2026-12-06.sql).
// Admin only; every request needs the CSRF token.
//
//   action=save     (form POST, redirects back to system-settings.php?tab=sms)
//                   sms_enabled 0/1, api_token (blank = keep), remove_token.
//                   The token is stored encrypted (includes/sms.php,
//                   AES-256-GCM with APP_KEY) and never sent back to the page.
//   action=credits  (JSON) remaining iProg credits; force=1 skips the
//                   5-minute cache (the Refresh button). Uses no credit.
//   action=test     (JSON) one test SMS to the given number - only while SMS
//                   is ON, at most once every 30 seconds. Uses 1 credit.
//
// Turning SMS on/off, saving/removing the token and test messages are
// written to the audit trail ("SMS turned on by ..."). The token itself is
// never logged.

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/audit_log.php';
require_once '../includes/sms.php';

$adminId = (int) $_SESSION['user_id'];
$adminName = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')) ?: 'admin #' . $adminId;
$action = (string) ($_POST['action'] ?? '');

function sms_json(array $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sms_json(['success' => false, 'error' => 'Invalid request.'], 405);
}

// ---------------------------------------------------------------------------
// Save (form)
// ---------------------------------------------------------------------------
if ($action === 'save') {
    require_csrf('system-settings.php?tab=sms', 'settings_flash');

    $flash = function (string $type, string $message): void {
        $_SESSION['settings_flash'] = ['type' => $type, 'message' => $message, 'category' => 'sms'];
        header('Location: system-settings.php?tab=sms');
        exit;
    };

    $wantOn = ($_POST['sms_enabled'] ?? '0') === '1';
    $newToken = trim((string) ($_POST['api_token'] ?? ''));
    $removeToken = !empty($_POST['remove_token']);

    if ($newToken !== '' && (strlen($newToken) > 200 || preg_match('/\s/', $newToken))) {
        $flash('error', 'That API token doesn\'t look right (no spaces, at most 200 characters). Nothing was saved.');
    }
    if ($newToken !== '' && sms_crypto_key() === '') {
        $flash('error', 'Add APP_KEY to the .env file first - it is needed to store the token encrypted. Nothing was saved.');
    }

    $wasOn = sms_switch_on($conn);
    $hadSaved = sms_setting_raw($conn, 'sms_api_token_enc') !== '';
    $changes = [];

    if ($newToken !== '') {
        $enc = sms_encrypt($newToken);
        if ($enc === '' || strlen($enc) > 255) {
            $flash('error', 'The token could not be stored. Nothing was saved.');
        }
        sms_setting_write($conn, 'sms_api_token_enc', $enc, $adminId);
        sms_credits_forget($conn);
        $changes[] = 'token saved';
        write_audit_log($conn, $adminId, 'admin', 'sms_token_saved', 'system_settings', "SMS API token " . ($hadSaved ? 'replaced' : 'saved') . " by {$adminName}.");
    } elseif ($removeToken && $hadSaved) {
        sms_setting_write($conn, 'sms_api_token_enc', '', $adminId);
        sms_credits_forget($conn);
        $changes[] = 'token removed';
        write_audit_log($conn, $adminId, 'admin', 'sms_token_removed', 'system_settings', "Saved SMS API token removed by {$adminName}.");
    }

    if ($wantOn !== $wasOn) {
        sms_setting_write($conn, 'sms_enabled', $wantOn ? '1' : '0', $adminId);
        $changes[] = $wantOn ? 'SMS turned on' : 'SMS turned off';
        write_audit_log($conn, $adminId, 'admin', $wantOn ? 'sms_turned_on' : 'sms_turned_off', 'system_settings', 'SMS turned ' . ($wantOn ? 'on' : 'off') . " by {$adminName}.");
    }

    if (!$changes) {
        $flash('success', 'No changes were made.');
    }
    $status = sms_status($conn);
    $message = ucfirst(implode(', ', $changes)) . '.';
    if ($wantOn && $status['reason'] === 'no_token') {
        $flash('warning', $message . ' SMS is on, but there is no API token - codes are not being sent by SMS until you add one.');
    }
    if ($wantOn && $status['reason'] === 'forced_off') {
        $flash('warning', $message . ' SMS_TEST_MODE in .env is forcing SMS off - nothing is sent until it is removed.');
    }
    $flash('success', $message);
}

// ---------------------------------------------------------------------------
// JSON actions
// ---------------------------------------------------------------------------
$expected = $_SESSION['csrf_token'] ?? '';
if ($expected === '' || !hash_equals($expected, (string) ($_POST['csrf_token'] ?? ''))) {
    sms_json(['success' => false, 'error' => 'Your session expired. Please refresh the page and try again.'], 403);
}

if ($action === 'credits') {
    $r = sms_credits($conn, ($_POST['force'] ?? '') === '1');
    if (!$r['ok']) {
        sms_json(['success' => false, 'error' => $r['error']]);
    }
    sms_json([
        'success'    => true,
        'credits'    => $r['credits'],
        'low'        => $r['credits'] <= SMS_LOW_CREDITS,
        'checked_at' => date('M j, g:i A', $r['checked_at']),
        'cached'     => $r['cached'],
    ]);
}

if ($action === 'test') {
    $status = sms_status($conn);
    if (!$status['on']) {
        sms_json(['success' => false, 'error' => 'SMS is off - turn it on (with an API token) to send a test.'], 409);
    }
    $number = sms_normalize_phone((string) ($_POST['phone'] ?? ''));
    if ($number === '') {
        sms_json(['success' => false, 'error' => 'Enter a Philippine mobile number, e.g. 0917 123 4567.'], 422);
    }
    $last = (int) ($_SESSION['sms_test_at'] ?? 0);
    if (time() - $last < 30) {
        sms_json(['success' => false, 'error' => 'Please wait ' . (30 - (time() - $last)) . ' seconds before sending another test.'], 429);
    }
    $_SESSION['sms_test_at'] = time();

    $r = sms_send($conn, $number, 'GabayMed test message: SMS is working. (Sent from System Settings.)', 'test', null, $adminId);
    $tail = substr($number, -4);
    write_audit_log($conn, $adminId, 'admin', 'sms_test', 'system_settings',
        "Test SMS to \u{2022}\u{2022}{$tail} by {$adminName}: " . ($r['status'] === 'sent' ? 'sent' : 'failed - ' . $r['error']));
    if ($r['status'] !== 'sent') {
        sms_json(['success' => false, 'error' => $r['error'] ?: 'The test message was not sent.']);
    }
    sms_json(['success' => true, 'message' => "Test message sent to \u{2022}\u{2022}{$tail}. It may take a minute to arrive."]);
}

sms_json(['success' => false, 'error' => 'Unknown action.'], 400);

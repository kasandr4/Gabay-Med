<?php
// forgot-password.php
// Step 1 of "Forgot password?": the person enters their username, mobile
// number or email. If it matches an account a 6-digit code is sent; either
// way they go to reset-password.php to enter it.
//
// NO ACCOUNT ENUMERATION (2026-12-08): the next screen, its wording, the
// 60-second "please wait" message and the response time are the SAME whether
// or not an account matched:
//   "If an account matches, we sent a 6-digit code to its registered email
//    or mobile number."
// No masked destination, no "this account has no email", no "the SMS
// failed". The cooldown is counted per typed username/number/email in this
// browser (so a made-up one gets it too); the per-account limits in the
// database (one code a minute, RESET_MAX_REQUESTS_PER_HOUR an hour) are
// applied silently. Every request is padded to about 2-2.6 seconds so a
// real send (Gmail / iProg) can't be told apart by timing.
//
// WHICH CHANNEL (otp_channel() in includes/sms.php): the admin's SMS switch.
//   ON  -> SMS only, to the account's mobile number
//   OFF -> email only (includes/mailer.php)
// An account without that channel uses the other one (staff-made and older
// accounts can have no email - then the code goes by SMS even with the
// switch off). Failures are logged (System Settings -> SMS -> Recent SMS,
// audit log), not shown.
//
// "Send the code by email instead": while the switch is ON the next page
// offers it to EVERYONE (action=email_instead here). It emails a new code only
// when the last request matched an account that has an email; the reply is
// the same either way. Once per request.
//
// The code: 6 digits (random_int), only a bcrypt hash is stored, valid
// RESET_CODE_MINUTES, single use, RESET_MAX_WRONG_GUESSES wrong tries; a new
// code voids the earlier one. Also 3 requests per browser per 10 minutes.
//
// DEV MODE: APP_DEBUG_SHOW_CODE=true with APP_ENV=local says why nothing was
// sent / shows the code when the email failed. Never on the live site.

require_once __DIR__ . '/includes/error_handler.php'; // crash page + error reference (2026-12-17)
require_once __DIR__ . '/includes/session.php'; // HttpOnly + SameSite cookie (2026-12-15)
gm_session_start();
require_once 'config/db.php';
require_once 'includes/csrf.php';
require_once 'includes/audit_log.php';
require_once 'includes/password_reset.php';

const FP_MIN_SECONDS = 2.0;    // every request takes at least this long...
const FP_JITTER_SECONDS = 0.6; // ...plus up to this much at random

$errors = [];
$field_errors = []; // which box an error belongs to (2026-12-12, form-validate.js)
$channelNow = otp_channel($conn);
$started = microtime(true);

if (!empty($_SESSION['csrf_flash'])) {
    $errors[] = $_SESSION['csrf_flash']['message'];
    unset($_SESSION['csrf_flash']);
}

/** The one message shown after every request. */
function fp_generic_notice(): string
{
    return 'If an account matches, we sent a 6-digit code to its registered email or mobile number. The code expires in '
        . RESET_CODE_MINUTES . ' minutes.';
}

/** Waits until the request has taken FP_MIN_SECONDS (+ jitter). */
function fp_pad(float $started): void
{
    $target = FP_MIN_SECONDS + random_int(0, (int) (FP_JITTER_SECONDS * 1000)) / 1000;
    $left = $target - (microtime(true) - $started);
    if ($left > 0) {
        usleep((int) ($left * 1000000));
    }
}

/**
 * Goes to reset-password.php with the same screen for everyone. $after (the
 * actual send, for a real account) runs AFTER the redirect has gone to the
 * browser and the session is closed, so a slow Gmail / iProg call doesn't
 * make a real account's response slower than a made-up one's. Only in local
 * DEV MODE does it run first (so a failed email's code can be shown).
 */
function fp_finish(float $started, string $notice, string $error = '', ?callable $after = null): void
{
    $_SESSION['reset_notice'] = $notice;
    $_SESSION['reset_error'] = $error;
    unset($_SESSION['reset_ok']); // a new request starts the code step again
    if ($after && otp_debug_code_allowed()) {
        $after();
        $after = null;
    }
    fp_pad($started);
    if ($after) {
        session_write_close();
        ignore_user_abort(true);
        set_time_limit(60);
        header('Location: reset-password.php');
        header('Connection: close');
        header('Content-Length: 0');
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();
        $after();
        exit;
    }
    header('Location: reset-password.php');
    exit;
}

/** Sends a code for a real account and logs how it went (nothing is shown). */
function fp_send(mysqli $conn, array $user, string $channel, bool $ignoreSwitch, string $note): array
{
    $r = reset_send_code($conn, $user, $channel, $ignoreSwitch);
    $how = ($r['channel'] === 'sms' ? 'texted' : 'emailed') . ($r['status'] === 'sent' ? '' : ' - FAILED: ' . rtrim(mb_substr($r['error'], 0, 150), '.'));
    write_audit_log($conn, (int) $user['user_id'], $user['role'], 'password_reset_requested', 'auth', "Reset code {$how}." . ($note !== '' ? ' ' . $note : ''));
    return $r;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    require_csrf('forgot-password.php');
    $action = (string) ($_POST['action'] ?? 'send');

    // ---- "Send the code by email instead" (offered to everyone while SMS is on)
    if ($action === 'email_instead') {
        $fb = $_SESSION['reset_fallback'] ?? null;
        unset($_SESSION['reset_fallback']);
        $_SESSION['reset_offer_email'] = false; // once per request
        $notice = 'If an account matches and has an email address, we sent a new code there. The code expires in '
            . RESET_CODE_MINUTES . ' minutes. Check your spam folder too.';
        $user = (is_array($fb) && ($fb['until'] ?? 0) > time()) ? reset_user_by_id($conn, (int) $fb['user_id']) : null;
        $after = null;
        if ($user && filter_var($user['email'] ?? '', FILTER_VALIDATE_EMAIL)
            && reset_codes_last_hour($conn, (int) $user['user_id']) < RESET_MAX_REQUESTS_PER_HOUR) {
            $after = function () use ($conn, $user) {
                $r = fp_send($conn, $user, 'email', false, 'Sent by email on request (after a text).');
                if ($r['dev_code'] !== '') {
                    $_SESSION['reset_notice'] = "DEV MODE (local only): the email failed - your code is: {$r['dev_code']}";
                }
            };
        }
        $_SESSION['reset_sent_at'] = time();
        fp_finish($started, $notice, '', $after);
    }

    // ---- Send a code
    $identifier = trim($_POST['identifier'] ?? '');

    // Per-browser throttle: at most 3 requests every 10 minutes (counts
    // requests, not accounts, so it reveals nothing).
    $_SESSION['reset_sends'] = array_values(array_filter($_SESSION['reset_sends'] ?? [], function ($t) {
        return $t > time() - 600;
    }));
    // Per typed value: one request a minute - for made-up ones too.
    $key = hash('sha256', strtolower($identifier));
    $lastFor = array_filter($_SESSION['reset_last_for'] ?? [], function ($t) {
        return $t > time() - RESET_RESEND_SECONDS;
    });
    $_SESSION['reset_last_for'] = $lastFor;

    if ($identifier === '') {
        $errors[] = $field_errors['identifier'] = "Please enter your username, mobile number or email.";
    } elseif (strlen($identifier) > 100) {
        $errors[] = $field_errors['identifier'] = "That doesn't look right. Please check and try again.";
    } elseif (count($_SESSION['reset_sends']) >= 3) {
        $wait = max(1, (int) ceil(($_SESSION['reset_sends'][0] + 600 - time()) / 60));
        $errors[] = "You've requested a code several times just now. Please wait about {$wait} minute(s) and try again - or use the last code we sent you.";
    } elseif (isset($lastFor[$key])) {
        $wait = RESET_RESEND_SECONDS - (time() - $lastFor[$key]);
        $_SESSION['reset_identifier'] = $identifier;
        fp_finish($started, '', "We just sent a code. Please wait {$wait} seconds before asking for another one.");
    } else {
        $_SESSION['reset_sends'][] = time();
        $_SESSION['reset_last_for'][$key] = time();
        $_SESSION['reset_identifier'] = $identifier;
        $_SESSION['reset_sent_at'] = time();
        $_SESSION['reset_offer_email'] = $channelNow === 'sms';
        unset($_SESSION['reset_fallback']);
        $notice = fp_generic_notice();
        $devNote = '';
        $after = null;

        $user = find_resettable_user($conn, $identifier);
        if (!$user) {
            $devNote = 'no active account matches that username, mobile number or email.';
        } else {
            $userId = (int) $user['user_id'];
            $hasEmail = (bool) filter_var($user['email'] ?? '', FILTER_VALIDATE_EMAIL);
            $hasPhone = sms_normalize_phone((string) ($user['phone_number'] ?? '')) !== '';

            // The switch decides; an account without that channel uses the other.
            $channel = $channelNow;
            $ignoreSwitch = false;
            $note = '';
            if ($channel === 'email' && !$hasEmail && $hasPhone && otp_sms_possible($conn)) {
                [$channel, $ignoreSwitch, $note] = ['sms', true, 'No email on the account, so it went by SMS.'];
            } elseif ($channel === 'sms' && !$hasPhone && $hasEmail) {
                [$channel, $note] = ['email', 'No mobile number on the account, so it went by email.'];
            }
            $possible = ($channel === 'email' && $hasEmail) || ($channel === 'sms' && $hasPhone);
            $since = reset_seconds_since_last_code($conn, $userId);

            if (!$possible) {
                $devNote = 'that account has no ' . ($channel === 'email' ? 'email address' : 'mobile number') . ' and the other channel is not available.';
            } elseif ($since !== null && $since < RESET_RESEND_SECONDS) {
                $devNote = 'this account got a code less than a minute ago (another browser), so nothing was sent.';
            } elseif (reset_codes_last_hour($conn, $userId) >= RESET_MAX_REQUESTS_PER_HOUR) {
                $devNote = 'this account already had ' . RESET_MAX_REQUESTS_PER_HOUR . ' codes in the last hour, so nothing was sent.';
            } else {
                if ($channel === 'sms' && $hasEmail) {
                    // For "Send the code by email instead" on the next page.
                    $_SESSION['reset_fallback'] = ['user_id' => $userId, 'until' => time() + 600];
                }
                // Sent after the response (fp_finish) - see there.
                $after = function () use ($conn, $user, $channel, $ignoreSwitch, $note) {
                    $r = fp_send($conn, $user, $channel, $ignoreSwitch, $note);
                    if ($r['dev_code'] !== '') {
                        $_SESSION['reset_notice'] = "DEV MODE (local only): the email failed - your code is: {$r['dev_code']}";
                    }
                };
            }
        }

        // DEV MODE only: say why nothing was sent (reveals whether an account
        // exists, so local only).
        if ($devNote !== '' && otp_debug_code_allowed()) {
            $notice = "Nothing was sent (DEV MODE, local only): {$devNote}";
        }
        fp_finish($started, $notice, '', $after);
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Forgot Password - GabayMed</title>
    <link rel="icon" type="image/png" href="logo-icon.png">
    <meta name="theme-color" content="#0B8FAC">
    <link rel="stylesheet" href="assets/css/fonts.css?v=<?= @filemtime(__DIR__ . '/assets/css/fonts.css') ?>">
    <link rel="stylesheet" href="assets/css/auth.css?v=<?= @filemtime(__DIR__ . '/assets/css/auth.css') ?>">
    <!-- The card over the Mindoro picture (2026-12-14, approved design). -->
    <link rel="stylesheet" href="assets/css/auth-card.css?v=<?= @filemtime(__DIR__ . '/assets/css/auth-card.css') ?>">
    <script src="assets/js/page-transitions.js?v=<?= @filemtime(__DIR__ . '/assets/js/page-transitions.js') ?>"></script>
    <noscript>
        <style>
            body {
                opacity: 1 !important;
            }
        </style>
    </noscript>
</head>

<body class="ac">

    <?php // 2026-12-14: one card (approved design); the form and its rules are unchanged. ?>
    <main class="auth-wrapper">

        <div class="auth-form-panel">
            <a href="login.php" class="auth-back-link" data-wipe="Log in">&larr; Back to log in</a>

            <div class="auth-form-container">

                <h1 class="auth-title">Forgot your password?</h1>
                <p class="auth-description">We'll send you a 6-digit code to choose a new one.</p>

                <?php if (!empty($errors)): ?>
                    <div class="error-banner">
                        <?php foreach ($errors as $error): ?>
                            <div><?= htmlspecialchars($error) ?></div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <form method="POST" action="forgot-password.php">
                    <?= csrf_field() ?>

                    <div class="form-group">
                        <label for="identifier">Username, mobile number or email</label>
                        <input type="text" id="identifier" name="identifier" placeholder="juan.delacruz, 0917 123 4567 or you@gmail.com"
                            value="<?= htmlspecialchars($_POST['identifier'] ?? '') ?>" required autofocus>
                    </div>

                    <button type="submit" class="btn-primary">Send Verification Code</button>
                </form>

                <p class="auth-footer-text">Already have a code? <a href="reset-password.php">Enter it here</a></p>
                <p class="auth-footer-text" style="margin-top: 8px;">Remembered it? <a href="login.php" data-wipe="Log in">Log in</a></p>

            </div>
        </div>

    </main>

    <!-- Red outline on empty / invalid fields (2026-09-30). -->
    <script>window.formFieldErrors = <?= json_encode($field_errors ?: new stdClass()) ?>;</script><!-- errors per field (2026-12-12) -->
    <script src="assets/js/form-feedback.js?v=<?= @filemtime(__DIR__ . '/assets/js/form-feedback.js') ?>" defer></script><!-- shake / sliding message (2026-12-12) -->
    <script src="assets/js/form-validate.js?v=<?= @filemtime(__DIR__ . '/assets/js/form-validate.js') ?>" defer></script>
    <!-- No zoom-in on phone inputs (2026-10-18). -->
    <script src="assets/js/responsive-fixes.js?v=<?= @filemtime(__DIR__ . '/assets/js/responsive-fixes.js') ?>" defer></script>
    <!-- Shared public footer (2026-12-06, includes/public_footer.php). -->
    <?php require_once __DIR__ . '/includes/public_footer.php'; render_public_footer(); ?>
</body>

</html>

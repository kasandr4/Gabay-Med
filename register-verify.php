<?php
// register-verify.php
// Sign-up verification, steps 2 and 3 (2026-10-14, 058_signup_verification.sql).
//
//   Step 2 - Enter the code: the 6-digit code register.php sent (10 minutes,
//            single use, 5 wrong tries). "Send a new code" (one a minute, 5
//            per sign-up) and "Change email" (if it was mistyped).
//   Step 3 - ID check: once the code is right the sign-up waits for the front
//            desk to check the valid ID (staff/id-verification.php). This page
//            then just says so; the person is emailed when the account is
//            ready (or why it wasn't approved).
//
// WHICH CHANNEL (2026-12-08, otp_channel() in includes/sms.php): the admin's
// SMS switch decides. ON -> the code goes by SMS only; OFF -> by email only.
// The screen follows the channel of the last code ("We sent a 6-digit code to
// 0917•••4567" / "... to ka•••@gmail.com"). If the SMS couldn't be sent the
// page says so and offers "Send the code by email instead" (no minute wait,
// since the text reached no one). A resend uses the same channel as the last
// code. The old "SMS is turned off - test code" screen is gone; only
// APP_DEBUG_SHOW_CODE=true with APP_ENV=local shows a code, and only when the
// email itself failed.
//
// The email isn't checked when the code goes by SMS, so the SMS screen shows
// it masked - "Your email: ka•••@gmail.com · Change" - and Change opens
// register.php?edit=1 with everything kept (2026-12-08).
//
// Which sign-up: the one register.php (or login.php, for a sign-up whose
// code was never entered) put in $_SESSION['reg_request_id']. Helpers in
// includes/registration.php.

require_once __DIR__ . '/includes/error_handler.php'; // crash page + error reference (2026-12-17)
require_once __DIR__ . '/includes/session.php'; // HttpOnly + SameSite cookie (2026-12-15)
gm_session_start();
require_once 'config/db.php';
require_once 'includes/csrf.php';
require_once 'includes/registration.php';

reg_cleanup($conn);

$requestId = (int) ($_SESSION['reg_request_id'] ?? 0);
$req = $requestId > 0 ? reg_load($conn, $requestId) : null;
$errors = [];
// Which box an error belongs to (2026-12-12): marked red under that box by
// assets/js/form-validate.js + form-feedback.js (window.formFieldErrors).
$field_errors = [];
$notice = '';
$devCode = '';

// The last code sent for this sign-up: channel, masked destination, sent/failed.
$last = $_SESSION['reg_last'] ?? null;
if (!is_array($last) || (int) ($last['id'] ?? 0) !== $requestId) {
    $last = null;
}

/**
 * What a reg_send_code() result means for this page. $okNotice is shown when
 * the code went out ('' = the lead line says enough).
 */
$takeSend = function (array $sent, string $okNotice) use (&$errors, &$notice, &$devCode, &$last, $requestId): void {
    if ($sent['status'] === 'refused') {
        $errors[] = $sent['error'];
        return;
    }
    $last = ['id' => $requestId, 'channel' => $sent['channel'], 'to' => $sent['to'], 'status' => $sent['status']];
    $_SESSION['reg_last'] = $last;
    if ($sent['status'] === 'sent') {
        if ($okNotice !== '') {
            $notice = str_replace('{to}', $sent['to'], $okNotice);
        }
        return;
    }
    if ($sent['channel'] === 'email') {
        $errors[] = "We couldn't send the email just now. Try \"send a new code\" in a minute, or check that the email address is right.";
        $devCode = $sent['dev_code'];
    }
    // A failed SMS is shown by the "We couldn't send the SMS" box below.
};

if (!empty($_SESSION['csrf_flash'])) {
    $errors[] = $_SESSION['csrf_flash']['message'];
    unset($_SESSION['csrf_flash']);
}
// After "Change" (register.php?edit=1): the details were saved.
if (!empty($_SESSION['reg_edit_notice'])) {
    $notice = (string) $_SESSION['reg_edit_notice'];
    unset($_SESSION['reg_edit_notice']);
}
// The code register.php just sent (or tried to send).
if (!empty($_SESSION['reg_send_result'])) {
    $sent = $_SESSION['reg_send_result'];
    unset($_SESSION['reg_send_result']);
    if (isset($sent['status'])) {
        $takeSend($sent, '');
    }
}

if ($req && $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf('register-verify.php');
    $action = $_POST['action'] ?? '';
    if ($req['status'] !== 'email_pending') {
        // Already verified - nothing to do but show where it stands.
    } elseif ($action === 'verify') {
        $code = preg_replace('/\D/', '', (string) ($_POST['code'] ?? ''));
        $problem = reg_check_code($conn, $req, $code);
        if ($problem === '') {
            unset($_SESSION['reg_last']);
            session_regenerate_id(true);
            header('Location: register-verify.php');
            exit;
        }
        $errors[] = $problem;
        $field_errors['code'] = $problem;
    } elseif ($action === 'resend') {
        // Same channel as the last code: email stays email; otherwise the
        // switch decides (SMS, or email if the admin turned SMS off since).
        $channel = ($last['channel'] ?? '') === 'email' ? 'email' : otp_channel($conn);
        $sent = reg_send_code($conn, $req, $channel);
        $takeSend($sent, 'A new code was sent to {to}. The earlier code no longer works.');
    } elseif ($action === 'email_instead') {
        $smsFailed = ($last['channel'] ?? '') === 'sms' && ($last['status'] ?? '') === 'failed';
        $sent = reg_send_code($conn, $req, 'email', $smsFailed);
        $takeSend($sent, 'We sent the code by email to {to} instead. The earlier code no longer works.');
    } elseif ($action === 'change_email') {
        $newEmail = trim((string) ($_POST['email'] ?? ''));
        if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL) || strlen($newEmail) > 255) {
            $errors[] = $field_errors['email'] = "That email address doesn't look valid.";
        } else {
            $stmt = $conn->prepare("SELECT 1 FROM users WHERE email = ? AND user_id <> ? LIMIT 1");
            $guest = (int) ($req['guest_user_id'] ?? 0);
            $stmt->bind_param('si', $newEmail, $guest);
            $stmt->execute();
            $taken = (bool) $stmt->get_result()->fetch_row();
            $stmt->close();
            if ($taken) {
                $errors[] = $field_errors['email'] = "An account with that email already exists.";
            } elseif (reg_pending_holds($conn, 'email', $newEmail, (int) $req['request_id'])) {
                $errors[] = $field_errors['email'] = "A sign-up with that email is already waiting to be verified.";
            } else {
                $stmt = $conn->prepare("UPDATE registration_requests SET email = ?, email_code_sent_at = NULL WHERE request_id = ? AND status = 'email_pending'");
                $stmt->bind_param('si', $newEmail, $req['request_id']);
                $stmt->execute();
                $stmt->close();
                $req = reg_load($conn, (int) $req['request_id']);
                $sent = reg_send_code($conn, $req, 'email');
                $takeSend($sent, 'Email changed. A new code was sent to {to}.');
            }
        }
    }
    $req = reg_load($conn, (int) $req['request_id']);
}

$status = $req['status'] ?? null;
$resendWait = 0;
if ($status === 'email_pending' && $req['email_code_sent_at']) {
    $resendWait = max(0, REG_CODE_RESEND_SECONDS - (time() - strtotime($req['email_code_sent_at'])));
}
// The sign-up is finished from this browser's point of view.
if (in_array($status, ['approved', 'rejected'], true)) {
    unset($_SESSION['reg_request_id'], $_SESSION['reg_last']);
}
$step = $status === 'email_pending' ? 2 : 3;
// Seconds the current code has left, for the live 'Code expires in 9:59' line.
$codeLeft = ($status === 'email_pending' && !empty($req['email_code_expires_at']))
    ? max(0, strtotime($req['email_code_expires_at']) - time()) : null;

// What the code screen says.
$channel = 'email';
$sentTo = '';
$smsFailed = false;
$emailMasked = '';
if ($req && $status === 'email_pending') {
    $channel = $last['channel'] ?? otp_channel($conn);
    $to = ['phone' => (string) $req['phone_number'], 'email' => (string) $req['email']];
    $sentTo = $last['to'] ?? otp_mask($channel, $to);
    $smsFailed = $channel === 'sms' && ($last['status'] ?? '') === 'failed';
    $emailMasked = otp_mask_email((string) $req['email']);
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= $status === 'email_pending' ? 'Enter your code' : 'Sign-up status' ?> - GabayMed</title>
    <link rel="icon" type="image/png" href="logo-icon.png">
    <meta name="theme-color" content="#0B8FAC">
    <link rel="stylesheet" href="assets/css/fonts.css?v=<?= @filemtime(__DIR__ . '/assets/css/fonts.css') ?>">
    <link rel="stylesheet" href="assets/css/auth.css?v=<?= @filemtime(__DIR__ . '/assets/css/auth.css') ?>">
    <link rel="stylesheet" href="assets/css/register.css?v=<?= @filemtime(__DIR__ . '/assets/css/register.css') ?>">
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

<body class="reg-body ac">
    <?php
    // 2026-12-14: one card (approved design docs/landing-draft). The back
    // link and the step indicator sit at the top of whichever card is shown.
    $acBack = '<a href="index.php" class="ac-back" data-wipe="GabayMed" data-wipe-dir="right">&larr; Back to home</a>';
    $acSteps = '';
    if ($req) {
        $acSteps = '<ol class="rsteps" aria-label="Sign-up steps">'
            . '<li class="done"><b>&#10003;</b>Your details</li>'
            . ($step === 2
                ? '<li class="on" aria-current="step"><b>2</b>Enter code</li>'
                : '<li class="done"><b>&#10003;</b>Code verified</li>')
            . '<li' . ($step === 3 ? ' class="on" aria-current="step"' : '') . '><b>3</b>ID check</li>'
            . '</ol>';
    }
    ?>
    <div class="reg-page">

    <?php if (!$req): ?>
        <main class="reg-card reg-card-narrow reg-center">
            <?= $acBack ?>
            <h1 class="reg-done-title">No sign-up in progress</h1>
            <p class="reg-lead">This page shows a sign-up started in this browser. If you already signed up, check your email &mdash; we'll write when your account is ready.</p>
            <a href="register.php" class="btn-primary reg-submit reg-btn-link" data-wipe="Create account">Create an account</a>
            <p class="reg-footer">Already have an account? <a href="login.php" data-wipe="Log in">Log in</a></p>
        </main>
    <?php else: ?>

        <?php if ($status === 'email_pending'): ?>
            <main class="reg-card reg-card-narrow reg-center">
                <?= $acBack ?><?= $acSteps ?>
                <div class="reg-big-ic <?= $smsFailed ? 'reg-ic-red' : 'reg-ic-teal' ?>" aria-hidden="true"><?= $channel === 'sms' ? '&#128241;' : '&#9993;' ?></div>
                <h1 class="reg-done-title"><?= $channel === 'sms' ? 'Check your phone' : 'Check your email' ?></h1>
                <?php if ($smsFailed): ?>
                    <p class="reg-lead">Your code couldn't be sent to <strong><?= htmlspecialchars($sentTo) ?></strong>.</p>
                <?php else: ?>
                    <p class="reg-lead">We sent a 6-digit code to <strong><?= htmlspecialchars($sentTo) ?></strong>. </p>
                <?php endif; ?>
                <?php if ($channel === 'sms'): ?>
                    <!-- The email isn't checked when the code goes by SMS: show it so a typo can be fixed now. -->
                    <p class="reg-myemail">Your email: <strong><?= htmlspecialchars($emailMasked) ?></strong> &middot; <a href="register.php?edit=1">Change</a></p>
                <?php endif; ?>
                <?php if ($errors): ?>
                    <div class="error-banner reg-left"><?php foreach ($errors as $e): ?><div><?= htmlspecialchars($e) ?></div><?php endforeach; ?></div>
                <?php endif; ?>
                <?php if ($smsFailed): ?>
                    <div class="otp-fallback" role="alert">
                        <b>We couldn't send the SMS.</b>
                        <p>We can send the code to your email, <strong><?= htmlspecialchars($emailMasked) ?></strong>, instead.</p>
                        <form method="POST" action="register-verify.php">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="email_instead">
                            <button type="submit" class="otp-alt-btn">Send the code by email instead</button>
                        </form>
                    </div>
                <?php endif; ?>
                <?php if ($devCode !== ''): ?>
                    <div class="reg-dev">DEV MODE (APP_DEBUG_SHOW_CODE, local only): the email couldn't be sent - your code is <strong><?= htmlspecialchars($devCode) ?></strong></div>
                <?php endif; ?>
                <?php if ($notice !== ''): ?>
                    <div class="success-banner reg-left"><?= htmlspecialchars($notice) ?></div>
                <?php endif; ?>
                <form method="POST" action="register-verify.php" class="reg-code-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="verify">
                    <label for="code" class="reg-sr">6-digit code</label>
                    <input type="text" id="code" name="code" class="reg-code num" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" placeholder="••••••" required autofocus data-ff-msg="Enter the 6-digit code we sent you.">
                    <button type="submit" class="btn-primary reg-submit">Verify</button>
                </form>
                <?php if ($codeLeft !== null && !$smsFailed): ?>
                    <p class="code-timer<?= $codeLeft <= 0 ? ' is-expired' : ($codeLeft <= 60 ? ' is-soon' : '') ?>" data-expires-in="<?= (int) $codeLeft ?>"><?= $codeLeft > 0 ? 'Code expires in <span class="num">' . intdiv($codeLeft, 60) . ':' . str_pad((string) ($codeLeft % 60), 2, '0', STR_PAD_LEFT) . '</span>' : 'This code has expired. Send a new code below.' ?></p>
                <?php endif; ?>
                <div class="reg-code-more">
                    Didn't get it? <?= $channel === 'email' ? 'Check your spam folder, or' : '' ?>
                    <form method="POST" action="register-verify.php" class="reg-inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="resend">
                        <button type="submit" class="reg-linkbtn" id="resendBtn" data-wait="<?= (int) $resendWait ?>" <?= $resendWait > 0 ? ' disabled' : '' ?>>send a new code<?= $resendWait > 0 ? ' (in ' . $resendWait . 's)' : '' ?></button>
                    </form>
                    <?php if ($channel === 'email'): ?>
                        &middot; <button type="button" class="reg-linkbtn" id="changeEmailBtn">change email</button>
                    <?php elseif (!$smsFailed): ?>
                        &middot;
                        <form method="POST" action="register-verify.php" class="reg-inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="email_instead">
                            <button type="submit" class="reg-linkbtn" data-wait="<?= (int) $resendWait ?>" <?= $resendWait > 0 ? ' disabled' : '' ?>>send it by email instead</button>
                        </form>
                    <?php endif; ?>
                </div>
                <?php if ($channel === 'email'): ?>
                    <form method="POST" action="register-verify.php" class="reg-change" id="changeEmail" <?= isset($field_errors['email']) ? '' : 'hidden' ?>>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="change_email">
                        <label for="new_email">Correct email address</label>
                        <div class="reg-change-row">
                            <input type="email" id="new_email" name="email" required placeholder="juan@example.com" autocomplete="email" data-ff-rule="email" value="<?= htmlspecialchars(isset($field_errors['email']) ? (string) ($_POST['email'] ?? '') : '') ?>">
                            <button type="submit" class="btn-primary">Send code</button>
                        </div>
                    </form>
                <?php endif; ?>
                <p class="reg-footer">Your account is created after you enter the code and the front desk has checked your ID.</p>
            </main>

        <?php elseif ($status === 'id_pending'): ?>
            <main class="reg-card reg-card-narrow reg-center">
                <?= $acBack ?><?= $acSteps ?>
                <div class="reg-big-ic reg-ic-amber" aria-hidden="true">&#9203;</div>
                <h1 class="reg-done-title">Code verified &mdash; now we check your ID</h1>
                <div class="success-banner reg-left">Your sign-up request <strong><span class="num"><?= htmlspecialchars($req['request_no']) ?></span></strong> is with the OMCDH front desk. They'll compare your <?= htmlspecialchars(reg_id_label($req['id_type'])) ?> with the details you gave.</div>
                <ul class="reg-list">
                    <li>Usually checked within <strong>1 working day</strong> (Monday to Friday, 8 AM &ndash; 5 PM).</li>
                    <li>We'll email <strong><?= htmlspecialchars(reg_mask_email($req['email'])) ?></strong> when your account is ready &mdash; then sign in with <strong><?= htmlspecialchars($req['username']) ?></strong>.</li>
                    <li>If something doesn't match, we'll email you the reason so you can sign up again.</li>
                </ul>
                <a href="index.php" class="btn-secondary-link">Back to Home</a>
            </main>

        <?php elseif ($status === 'approved'): ?>
            <main class="reg-card reg-card-narrow reg-center">
                <?= $acBack ?><?= $acSteps ?>
                <div class="reg-big-ic reg-ic-teal" aria-hidden="true">&#10003;</div>
                <h1 class="reg-done-title">Your account is ready</h1>
                <div class="success-banner reg-left">The front desk checked your ID. Sign in with your username <strong><?= htmlspecialchars($req['username']) ?></strong> or your email.</div>
                <a href="login.php" class="btn-primary reg-submit reg-btn-link" data-wipe="Log in">Continue to log in</a>
            </main>

        <?php else: ?>
            <main class="reg-card reg-card-narrow reg-center">
                <?= $acBack ?><?= $acSteps ?>
                <div class="reg-big-ic reg-ic-red" aria-hidden="true">&#10005;</div>
                <h1 class="reg-done-title">We couldn't confirm your ID</h1>
                <div class="error-banner reg-left"><?= htmlspecialchars((string) $req['reject_reason']) ?></div>
                <p class="reg-lead">Please sign up again with a clear photo of a valid government ID.</p>
                <a href="register.php" class="btn-primary reg-submit reg-btn-link">Sign up again</a>
            </main>
        <?php endif; ?>
    <?php endif; ?>

    </div>

    <!-- Wrong code / email: red box, message under it, shake (2026-12-12). -->
    <script>
        window.formFieldErrors = <?= json_encode($field_errors ?: new stdClass()) ?>;
    </script>
    <script src="assets/js/form-feedback.js?v=<?= @filemtime(__DIR__ . '/assets/js/form-feedback.js') ?>" defer></script>
    <script src="assets/js/form-validate.js?v=<?= @filemtime(__DIR__ . '/assets/js/form-validate.js') ?>" defer></script>
    <script src="assets/js/code-timer.js?v=<?= @filemtime(__DIR__ . '/assets/js/code-timer.js') ?>" defer></script>
    <script>
        (function() {
            const btn = document.getElementById('changeEmailBtn');
            if (btn) btn.addEventListener('click', function() {
                const f = document.getElementById('changeEmail');
                f.hidden = !f.hidden;
                if (!f.hidden) document.getElementById('new_email').focus();
            });
            // Only digits in the code box.
            const code = document.getElementById('code');
            if (code) code.addEventListener('input', function() {
                code.value = code.value.replace(/\D/g, '').slice(0, 6);
            });
            // "send a new code (in 45s)" counts down; "send it by email
            // instead" waits the same minute.
            document.querySelectorAll('.reg-linkbtn[data-wait]').forEach(function(b) {
                let left = +b.dataset.wait;
                if (left <= 0) return;
                const label = b.id === 'resendBtn' ? 'send a new code' : 'send it by email instead';
                const t = setInterval(function() {
                    left--;
                    if (left <= 0) {
                        clearInterval(t);
                        b.disabled = false;
                        b.textContent = label;
                    } else if (b.id === 'resendBtn') b.textContent = label + ' (in ' + left + 's)';
                }, 1000);
            });
        })();
    </script>
<?php require_once __DIR__ . '/includes/analytics.php'; render_analytics('public'); // PostHog for testing (masked; off unless POSTHOG_KEY is set) ?>
</body>

</html>

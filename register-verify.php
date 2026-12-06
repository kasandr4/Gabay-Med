<?php
// register-verify.php
// Sign-up verification, steps 2 and 3 (2026-10-14, 058_signup_verification.sql).
//
//   Step 2 - Verify email: the 6-digit code register.php emailed (10 minutes,
//            single use, 5 wrong tries). "Send a new code" (one a minute, 5
//            per sign-up) and "Change email" (if it was mistyped).
//   Step 3 - ID check: once the code is right the sign-up waits for the front
//            desk to check the valid ID (staff/id-verification.php). This page
//            then just says so; the person is emailed when the account is
//            ready (or why it wasn't approved).
//
// Which sign-up: the one register.php (or login.php, for a sign-up whose
// email was never verified) put in $_SESSION['reg_request_id']. Helpers in
// includes/registration.php. Same DEV MODE as Forgot Password: with
// APP_DEBUG_SHOW_CODE=true in .env the code is shown when Gmail can't send it.

session_start();
require_once 'config/db.php';
require_once 'includes/csrf.php';
require_once 'includes/registration.php';

reg_cleanup($conn);

$requestId = (int) ($_SESSION['reg_request_id'] ?? 0);
$req = $requestId > 0 ? reg_load($conn, $requestId) : null;
$errors = [];
$notice = '';
$devCode = '';
$smsLine = '';   // "SMS is turned off - test code: 123456" (not on the live site)

/**
 * What a reg_send_code() result means for this page (SMS 2026-12-06). The
 * code goes by email AND by SMS when SMS is on, so a failed email is not a
 * dead end if the text went out. $okNotice is shown when everything worked.
 */
$takeSend = function (array $sent, string $okNotice, string $mailFailed) use (&$errors, &$notice, &$devCode, &$smsLine): void {
    $texted = ($sent['sms'] ?? '') === 'sent';
    $tail = (string) ($sent['phone_tail'] ?? '');
    if (($sent['sms_test_code'] ?? '') !== '') {
        $smsLine = sms_test_code_line($sent['sms_test_code']);
    }
    if ($sent['error'] === '') {
        if ($okNotice !== '') {
            $notice = $okNotice . ($texted ? " It was also texted to \u{2022}\u{2022}{$tail}." : '');
        }
    } elseif ($sent['error'] === 'mail_failed') {
        if ($texted) {
            $notice = "We couldn't send the email just now, but the code was texted to \u{2022}\u{2022}{$tail}.";
        } else {
            $errors[] = $mailFailed;
        }
        $devCode = $sent['dev_code'];
    } else {
        $errors[] = $sent['error'];
    }
};

if (!empty($_SESSION['csrf_flash'])) {
    $errors[] = $_SESSION['csrf_flash']['message'];
    unset($_SESSION['csrf_flash']);
}
// The code register.php just sent (or tried to send).
if (!empty($_SESSION['reg_send_result'])) {
    $sent = $_SESSION['reg_send_result'];
    unset($_SESSION['reg_send_result']);
    $takeSend($sent, '', "We couldn't send the email just now. Try \"Send a new code\" in a minute, or check that the email address is right.");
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
            session_regenerate_id(true);
            header('Location: register-verify.php');
            exit;
        }
        $errors[] = $problem;
    } elseif ($action === 'resend') {
        $sent = reg_send_code($conn, $req);
        $takeSend($sent, 'A new code was sent to ' . reg_mask_email($req['email']) . '. The earlier code no longer works.',
            "We couldn't send the email just now. Please try again in a minute.");
    } elseif ($action === 'change_email') {
        $newEmail = trim((string) ($_POST['email'] ?? ''));
        if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL) || strlen($newEmail) > 255) {
            $errors[] = "That email address doesn't look valid.";
        } else {
            $stmt = $conn->prepare("SELECT 1 FROM users WHERE email = ? AND user_id <> ? LIMIT 1");
            $guest = (int) ($req['guest_user_id'] ?? 0);
            $stmt->bind_param('si', $newEmail, $guest);
            $stmt->execute();
            $taken = (bool) $stmt->get_result()->fetch_row();
            $stmt->close();
            if ($taken) {
                $errors[] = "An account with that email already exists.";
            } elseif (reg_pending_holds($conn, 'email', $newEmail, (int) $req['request_id'])) {
                $errors[] = "A sign-up with that email is already waiting to be verified.";
            } else {
                $stmt = $conn->prepare("UPDATE registration_requests SET email = ?, email_code_sent_at = NULL WHERE request_id = ? AND status = 'email_pending'");
                $stmt->bind_param('si', $newEmail, $req['request_id']);
                $stmt->execute();
                $stmt->close();
                $req = reg_load($conn, (int) $req['request_id']);
                $sent = reg_send_code($conn, $req);
                $takeSend($sent, 'Email changed. A new code was sent to ' . reg_mask_email($newEmail) . '.',
                    "Email changed, but we couldn't send the code just now. Try \"Send a new code\" in a minute.");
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
    unset($_SESSION['reg_request_id']);
}
$step = $status === 'email_pending' ? 2 : 3;
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $status === 'email_pending' ? 'Verify your email' : 'Sign-up status' ?> - GabayMed</title>
    <link rel="stylesheet" href="assets/css/auth.css">
    <link rel="stylesheet" href="assets/css/register.css">
    <noscript>
        <style>
            body {
                opacity: 1 !important;
            }
        </style>
    </noscript>
</head>

<body class="reg-body">
    <header class="reg-top">
        <a href="index.php" class="reg-brand"><img src="logo-icon.png" alt="GabayMed logo"> GabayMed</a>
        <a href="index.php" class="auth-back-link reg-back">&larr; Back to Home</a>
    </header>

    <?php if (!$req): ?>
        <main class="reg-card reg-card-narrow reg-center">
            <h1 class="reg-done-title">No sign-up in progress</h1>
            <p class="reg-lead">This page shows a sign-up started in this browser. If you already signed up, check your email &mdash; we'll write when your account is ready.</p>
            <a href="register.php" class="btn-primary reg-submit reg-btn-link">Create an account</a>
            <p class="reg-footer">Already have an account? <a href="login.php">Sign in</a></p>
        </main>
    <?php else: ?>
        <div class="reg-steps" aria-label="Sign-up steps">
            <span class="done">&#10003; Your details</span>
            <span class="<?= $step === 2 ? 'on' : 'done' ?>"><?= $step === 2 ? '2 &middot; Verify email' : '&#10003; Verify email' ?></span>
            <span class="<?= $step === 3 ? 'on' : '' ?>">3 &middot; ID check</span>
        </div>

        <?php if ($status === 'email_pending'): ?>
            <main class="reg-card reg-card-narrow reg-center">
                <div class="reg-big-ic reg-ic-teal" aria-hidden="true">&#9993;</div>
                <h1 class="reg-done-title">Check your email</h1>
                <p class="reg-lead">We sent a 6-digit code to <strong><?= htmlspecialchars(reg_mask_email($req['email'])) ?></strong><?php if (sms_is_on($conn)): ?> and by text to <strong><?= htmlspecialchars(sms_mask_tail(substr(preg_replace('/\D/', '', (string) $req['phone_number']), -4))) ?></strong><?php endif; ?>. It expires in <?= REG_CODE_MINUTES ?> minutes.</p>
                <?php if ($errors): ?>
                    <div class="error-banner reg-left"><?php foreach ($errors as $e): ?><div><?= htmlspecialchars($e) ?></div><?php endforeach; ?></div>
                <?php endif; ?>
                <?php if ($smsLine !== ''): ?>
                    <div class="reg-dev"><?= htmlspecialchars($smsLine) ?></div>
                <?php endif; ?>
                <?php if ($devCode !== ''): ?>
                    <div class="reg-dev">DEV MODE (APP_DEBUG_SHOW_CODE): your code is <strong><?= htmlspecialchars($devCode) ?></strong></div>
                <?php endif; ?>
                <?php if ($notice !== ''): ?>
                    <div class="success-banner reg-left"><?= htmlspecialchars($notice) ?></div>
                <?php endif; ?>
                <form method="POST" action="register-verify.php" class="reg-code-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="verify">
                    <label for="code" class="reg-sr">6-digit code</label>
                    <input type="text" id="code" name="code" class="reg-code" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" placeholder="••••••" required autofocus>
                    <button type="submit" class="btn-primary reg-submit">Verify email</button>
                </form>
                <div class="reg-code-more">
                    Didn't get it? Check your spam folder, or
                    <form method="POST" action="register-verify.php" class="reg-inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="resend">
                        <button type="submit" class="reg-linkbtn" id="resendBtn" data-wait="<?= (int) $resendWait ?>" <?= $resendWait > 0 ? ' disabled' : '' ?>>send a new code<?= $resendWait > 0 ? ' (in ' . $resendWait . 's)' : '' ?></button>
                    </form>
                    &middot; <button type="button" class="reg-linkbtn" id="changeEmailBtn">change email</button>
                </div>
                <form method="POST" action="register-verify.php" class="reg-change" id="changeEmail" hidden>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="change_email">
                    <label for="new_email">Correct email address</label>
                    <div class="reg-change-row">
                        <input type="email" id="new_email" name="email" required placeholder="juan@example.com" autocomplete="email">
                        <button type="submit" class="btn-primary">Send code</button>
                    </div>
                </form>
                <p class="reg-footer">Your account is created after your email is verified and the front desk has checked your ID.</p>
            </main>

        <?php elseif ($status === 'id_pending'): ?>
            <main class="reg-card reg-card-narrow reg-center">
                <div class="reg-big-ic reg-ic-amber" aria-hidden="true">&#9203;</div>
                <h1 class="reg-done-title">Email verified &mdash; now we check your ID</h1>
                <div class="success-banner reg-left">Your sign-up request <strong><?= htmlspecialchars($req['request_no']) ?></strong> is with the OMCDH front desk. They'll compare your <?= htmlspecialchars(reg_id_label($req['id_type'])) ?> with the details you gave.</div>
                <ul class="reg-list">
                    <li>Usually checked within <strong>1 working day</strong> (Monday to Friday, 8 AM &ndash; 5 PM).</li>
                    <li>We'll email <strong><?= htmlspecialchars(reg_mask_email($req['email'])) ?></strong> when your account is ready &mdash; then sign in with <strong><?= htmlspecialchars($req['username']) ?></strong>.</li>
                    <li>If something doesn't match, we'll email you the reason so you can sign up again.</li>
                </ul>
                <a href="index.php" class="btn-secondary-link">Back to Home</a>
            </main>

        <?php elseif ($status === 'approved'): ?>
            <main class="reg-card reg-card-narrow reg-center">
                <div class="reg-big-ic reg-ic-teal" aria-hidden="true">&#10003;</div>
                <h1 class="reg-done-title">Your account is ready</h1>
                <div class="success-banner reg-left">The front desk checked your ID. Sign in with your username <strong><?= htmlspecialchars($req['username']) ?></strong> or your email.</div>
                <a href="login.php" class="btn-primary reg-submit reg-btn-link">Continue to Sign In</a>
            </main>

        <?php else: ?>
            <main class="reg-card reg-card-narrow reg-center">
                <div class="reg-big-ic reg-ic-red" aria-hidden="true">&#10005;</div>
                <h1 class="reg-done-title">We couldn't confirm your ID</h1>
                <div class="error-banner reg-left"><?= htmlspecialchars((string) $req['reject_reason']) ?></div>
                <p class="reg-lead">Please sign up again with a clear photo of a valid government ID.</p>
                <a href="register.php" class="btn-primary reg-submit reg-btn-link">Sign up again</a>
            </main>
        <?php endif; ?>
    <?php endif; ?>

    <script src="assets/js/page-transitions.js"></script>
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
            // "send a new code (in 45s)" counts down.
            const resend = document.getElementById('resendBtn');
            if (resend && +resend.dataset.wait > 0) {
                let left = +resend.dataset.wait;
                const t = setInterval(function() {
                    left--;
                    if (left <= 0) {
                        clearInterval(t);
                        resend.disabled = false;
                        resend.textContent = 'send a new code';
                    } else resend.textContent = 'send a new code (in ' + left + 's)';
                }, 1000);
            }
        })();
    </script>
</body>

</html>
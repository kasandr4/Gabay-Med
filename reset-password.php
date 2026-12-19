<?php
// reset-password.php
// Step 2 of "Forgot password?", in two screens (2026-12-08):
//
//   A. ENTER THE CODE - shows NO account details (not the username, not
//      where the code went), so it looks the same whether or not the typed
//      username / number / email matched an account (forgot-password.php
//      sends the same people here either way). The typed value is kept in
//      the session; it's asked for only when someone opens this page
//      directly ("Already have a code? Enter it here").
//      A wrong code - or a code for no account - gets the same message, and
//      takes about as long (a dummy bcrypt check when there is no code).
//      "Resend code" waits RESET_RESEND_SECONDS. While the SMS switch is on,
//      "Send the code by email instead" is offered to everyone.
//   B. NEW PASSWORD - only after a correct code; shows the username. The code
//      is used up when the new password is saved (or after 10 minutes).
//
// The code must belong to the account typed, be unused, unexpired, and have
// fewer than RESET_MAX_WRONG_GUESSES wrong guesses (then it is voided). Once
// used, every other unused code for that account is voided too. A successful
// reset also clears any failed-login lockout. It does NOT sign the person in.
//
// Password rules match register.php exactly (includes/password_reset.php).

require_once __DIR__ . '/includes/error_handler.php'; // crash page + error reference (2026-12-17)
require_once __DIR__ . '/includes/session.php'; // HttpOnly + SameSite cookie (2026-12-15)
gm_session_start();
require_once 'config/db.php';
require_once 'includes/csrf.php';
require_once 'includes/mailer.php';
require_once 'includes/audit_log.php';
require_once 'includes/password_reset.php';

const RESET_OK_SECONDS = 600; // time to choose a password after a correct code
// A bcrypt hash of nothing anyone can type - checked when there is no code,
// so "no account" takes as long as "wrong code".
const RESET_DUMMY_HASH = '$2y$10$aHwhzXIVJOynQYEoxzM0wOKHQ7pbWGOt21KIbDiwkhubZ0g7OjFbi';

$errors = [];
// Which box an error belongs to (2026-12-12, form-validate.js). Not the
// re-enter box: input-guard.js shows its own live line there.
$field_errors = [];

$notice = $_SESSION['reset_notice'] ?? '';
unset($_SESSION['reset_notice']);
if (!empty($_SESSION['reset_error'])) {
    $errors[] = $_SESSION['reset_error'];
}
unset($_SESSION['reset_error']);

if (!empty($_SESSION['csrf_flash'])) {
    $errors[] = $_SESSION['csrf_flash']['message'];
    unset($_SESSION['csrf_flash']);
}

// What the person typed in step 1 - kept in the session, never shown.
$identifier = (string) ($_SESSION['reset_identifier'] ?? '');

// Screen B: a correct code was entered (user_id, reset_id, username, until).
$ok = $_SESSION['reset_ok'] ?? null;
if (!is_array($ok) || ($ok['until'] ?? 0) < time()) {
    if (is_array($ok)) {
        $errors[] = 'That took too long. Please ask for a new code.';
    }
    unset($_SESSION['reset_ok']);
    $ok = null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    require_csrf('reset-password.php');
    $action = (string) ($_POST['action'] ?? 'check_code');

    // Blunt brute-force throttle per browser session; the real protection is
    // the per-code wrong-guess limit below.
    $_SESSION['reset_tries'] = array_filter($_SESSION['reset_tries'] ?? [], function ($t) {
        return $t > time() - 600;
    });

    if ($action === 'start_over') {
        unset($_SESSION['reset_ok'], $_SESSION['reset_identifier'], $_SESSION['reset_fallback']);
        header('Location: forgot-password.php');
        exit;
    }

    if ($action === 'check_code' && !$ok) {
        $typed = trim((string) ($_POST['identifier'] ?? ''));
        if ($typed !== '') {
            $identifier = $typed;
            $_SESSION['reset_identifier'] = $identifier;
        }
        $code = preg_replace('/\D/', '', (string) ($_POST['code'] ?? ''));

        if (count($_SESSION['reset_tries']) >= 10) {
            $errors[] = "Too many attempts. Please wait a few minutes and try again.";
        } elseif ($identifier === '') {
            $errors[] = $field_errors['identifier'] = "Please enter your username, mobile number or email.";
        } elseif (!preg_match('/^[0-9]{6}$/', $code)) {
            $errors[] = $field_errors['code'] = "Please enter the 6-digit code we sent you.";
        } else {
            $_SESSION['reset_tries'][] = time();
            $user = find_resettable_user($conn, $identifier);
            $row = null;
            if ($user) {
                $maxGuesses = RESET_MAX_WRONG_GUESSES;
                $stmt = $conn->prepare(
                    "SELECT reset_id, token_hash FROM password_resets
                     WHERE user_id = ? AND used_at IS NULL AND expires_at > NOW() AND attempts < $maxGuesses
                     ORDER BY reset_id DESC LIMIT 1"
                );
                $uid = (int) $user['user_id'];
                $stmt->bind_param("i", $uid);
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
            }
            $right = password_verify($code, $row ? $row['token_hash'] : RESET_DUMMY_HASH) && $row;

            if (!$right) {
                if ($row) {
                    // Wrong guess against a live code: count it, void it on the last one.
                    $rid = (int) $row['reset_id'];
                    $maxGuesses = RESET_MAX_WRONG_GUESSES;
                    $stmt = $conn->prepare("UPDATE password_resets SET attempts = attempts + 1 WHERE reset_id = ?");
                    $stmt->bind_param("i", $rid);
                    $stmt->execute();
                    $stmt->close();
                    $stmt = $conn->prepare("UPDATE password_resets SET used_at = NOW() WHERE reset_id = ? AND used_at IS NULL AND attempts >= $maxGuesses");
                    $stmt->bind_param("i", $rid);
                    $stmt->execute();
                    $stmt->close();
                }
                $errors[] = $field_errors['code'] = "The code is invalid or has expired. Please check it, or ask for a new one.";
            } else {
                $stmt = $conn->prepare("SELECT username FROM users WHERE user_id = ?");
                $uid = (int) $user['user_id'];
                $stmt->bind_param('i', $uid);
                $stmt->execute();
                $uname = (string) ($stmt->get_result()->fetch_row()[0] ?? '');
                $stmt->close();
                $_SESSION['reset_ok'] = [
                    'user_id'  => $uid,
                    'reset_id' => (int) $row['reset_id'],
                    'username' => $uname,
                    'until'    => time() + RESET_OK_SECONDS,
                ];
                session_regenerate_id(true);
                header('Location: reset-password.php');
                exit;
            }
        }
    }

    if ($action === 'set_password' && $ok) {
        $password = $_POST['password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';
        if ($password === '') {
            $errors[] = $field_errors['password'] = "Password is required.";
        } else {
            $issues = password_rule_issues($password);
            if (!empty($issues)) {
                $errors[] = $field_errors['password'] = "Password must contain " . implode(", ", $issues) . ".";
            }
        }
        if ($password !== $confirm) {
            $errors[] = "Passwords do not match.";
        }

        if (empty($errors)) {
            $user = reset_user_by_id($conn, (int) $ok['user_id']);
            $userId = (int) $ok['user_id'];
            $resetId = (int) $ok['reset_id'];
            $hashed = password_hash($password, PASSWORD_BCRYPT);

            $conn->begin_transaction();
            // Claim the code: only one request can flip used_at from NULL, so a
            // double-click or second tab can't reuse it.
            $stmt = $conn->prepare("UPDATE password_resets SET used_at = NOW() WHERE reset_id = ? AND user_id = ? AND used_at IS NULL");
            $stmt->bind_param("ii", $resetId, $userId);
            $stmt->execute();
            $claimed = $stmt->affected_rows === 1;
            $stmt->close();

            if (!$claimed || !$user) {
                $conn->rollback();
                unset($_SESSION['reset_ok']);
                $ok = null;
                $errors[] = "That code was already used or replaced. Please ask for a new one.";
            } else {
                $stmt = $conn->prepare("UPDATE users SET password = ?, failed_attempts = 0, lockout_until = NULL WHERE user_id = ?");
                $stmt->bind_param("si", $hashed, $userId);
                $stmt->execute();
                $stmt->close();

                $stmt = $conn->prepare("UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL");
                $stmt->bind_param("i", $userId);
                $stmt->execute();
                $stmt->close();
                $conn->commit();

                write_audit_log($conn, $userId, $user['role'], 'password_reset_completed', 'auth', 'Password changed using a 6-digit reset code.');

                if (filter_var($user['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
                    $name = htmlspecialchars($user['first_name']);
                    send_email(
                        $user['email'],
                        $user['first_name'],
                        'Your GabayMed password was changed',
                        "<p>Hi {$name},</p><p>Your GabayMed password was just changed. If this wasn't you, please contact the hospital administrator right away.</p><p>- GabayMed</p>"
                    );
                }

                unset($_SESSION['reset_identifier'], $_SESSION['reset_tries'], $_SESSION['reset_ok'],
                    $_SESSION['reset_fallback'], $_SESSION['reset_offer_email'], $_SESSION['reset_sent_at'], $_SESSION['reset_last_for']);
                $_SESSION['login_flash'] = ['message' => 'Your password has been reset. You can now sign in with your new password.'];
                header('Location: login.php');
                exit;
            }
        }
    }
}

$resendWait = max(0, RESET_RESEND_SECONDS - (time() - (int) ($_SESSION['reset_sent_at'] ?? 0)));
$offerEmail = !empty($_SESSION['reset_offer_email']);
// Seconds the emailed/texted code has left (it lives RESET_CODE_MINUTES from
// the send), for the live 'Code expires in 9:59' line. Only when this browser
// asked for the code.
$codeLeft = !empty($_SESSION['reset_sent_at'])
    ? max(0, RESET_CODE_MINUTES * 60 - (time() - (int) $_SESSION['reset_sent_at'])) : null;
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Reset Password - GabayMed</title>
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

    <?php // 2026-12-14: one card (approved design); the forms and their rules are unchanged. ?>
    <main class="auth-wrapper">

        <div class="auth-form-panel">
            <a href="forgot-password.php" class="auth-back-link">&larr; Back</a>

            <div class="auth-form-container">

                <?php if ($notice !== ''): ?>
                    <div class="success-banner"><?= htmlspecialchars($notice) ?></div>
                <?php endif; ?>

                <?php if (!empty($errors)): ?>
                    <div class="error-banner">
                        <?php foreach ($errors as $error): ?>
                            <div><?= htmlspecialchars($error) ?></div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <?php if (!$ok): ?>
                    <!-- Screen A: the code. No account details here. -->
                    <h1 class="auth-title">Enter your code</h1>
                    <p class="auth-description">Enter the 6-digit code from your text message or email.</p>

                    <form method="POST" action="reset-password.php" autocomplete="off">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="check_code">

                        <?php if ($identifier === ''): ?>
                            <div class="form-group">
                                <label for="identifier">Username, mobile number or email</label>
                                <input type="text" id="identifier" name="identifier" placeholder="juan.delacruz, 0917 123 4567 or you@gmail.com" required>
                            </div>
                        <?php endif; ?>

                        <div class="form-group">
                            <label for="code">6-digit verification code</label>
                            <input type="text" id="code" name="code" class="num" placeholder="e.g., 123456" inputmode="numeric"
                                pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required data-ff-msg="Please enter the 6-digit code we sent you." <?= $identifier !== '' ? 'autofocus' : '' ?>>
                            <?php if ($codeLeft !== null && $identifier !== ''): ?>
                                <p class="code-timer<?= $codeLeft <= 0 ? ' is-expired' : ($codeLeft <= 60 ? ' is-soon' : '') ?>" data-expires-in="<?= (int) $codeLeft ?>"><?= $codeLeft > 0 ? 'Code expires in <span class="num">' . intdiv($codeLeft, 60) . ':' . str_pad((string) ($codeLeft % 60), 2, '0', STR_PAD_LEFT) . '</span>' : 'This code has expired. Send a new code below.' ?></p>
                            <?php endif; ?>
                        </div>

                        <button type="submit" class="btn-primary">Continue</button>
                    </form>

                    <?php if ($identifier !== ''): ?>
                        <form method="POST" action="forgot-password.php" id="resend-form" style="text-align:center;margin-top:16px;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="identifier" value="<?= htmlspecialchars($identifier) ?>">
                            <span style="font-size:14px;color:var(--text-muted);">Didn't get the code?</span>
                            <button type="submit" id="resend-btn" data-wait="<?= (int) $resendWait ?>" <?= $resendWait > 0 ? 'disabled' : '' ?> style="background:none;border:none;padding:0;margin-left:4px;font:inherit;font-size:14px;font-weight:600;color:var(--primary-text);cursor:pointer;">Resend code<?= $resendWait > 0 ? ' (in ' . (int) $resendWait . 's)' : '' ?></button>
                        </form>
                        <?php if ($offerEmail): ?>
                            <form method="POST" action="forgot-password.php" style="text-align:center;margin-top:8px;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="email_instead">
                                <span style="font-size:14px;color:var(--text-muted);">No text message?</span>
                                <button type="submit" style="background:none;border:none;padding:0;margin-left:4px;font:inherit;font-size:14px;font-weight:600;color:var(--primary-text);cursor:pointer;">Send the code by email instead</button>
                            </form>
                        <?php endif; ?>
                        <form method="POST" action="reset-password.php" style="text-align:center;margin-top:8px;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="start_over">
                            <button type="submit" style="background:none;border:none;padding:0;font:inherit;font-size:13px;color:var(--text-muted);text-decoration:underline;cursor:pointer;">Start over with a different username, number or email</button>
                        </form>
                    <?php endif; ?>

                <?php else: ?>
                    <!-- Screen B: new password, after a correct code. -->
                    <h1 class="auth-title">Choose a new password</h1>
                    <p class="auth-description">Code accepted.</p>
                    <?php if ($ok['username'] !== ''): ?>
                        <p style="margin: 0 0 16px;">
                            <span style="font-size:13px;color:var(--text-muted);">Account:</span>
                            <span style="display:inline-block;padding:6px 14px;border-radius:999px;background:rgb(var(--gm-primary-rgb) / .10);color:var(--primary-text);font-size:13px;font-weight:600;"><?= htmlspecialchars($ok['username']) ?></span>
                        </p>
                    <?php endif; ?>

                    <form method="POST" action="reset-password.php" autocomplete="off">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="set_password">

                        <div class="form-group">
                            <label for="password">New password</label>
                            <div class="password-field-wrapper">
                                <input type="password" id="password" name="password" placeholder="Create a strong password"
                                    oninput="checkStrength(this.value)" required autofocus autocomplete="new-password" data-ff-rule="password">
                                <button type="button" class="toggle-password" onclick="togglePassword('password', this)" aria-label="Show password">
                                    <svg class="eye-icon" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                                        <path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                                        <circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2" />
                                    </svg>
                                </button>
                            </div>
                            <div style="height:5px;border-radius:3px;background:var(--gm-n-200);margin-top:8px;overflow:hidden;">
                                <div id="strengthBar" style="height:100%;width:100%;transform:scaleX(0);transform-origin:left;transition:transform .2s,background .2s;"></div>
                            </div>
                            <p id="strengthLabel" style="font-size:12px;margin:4px 0 0;color:var(--text-muted);font-weight:500">
                                At least 8 characters with an uppercase letter, a number and a special character.
                            </p>
                        </div>

                        <div class="form-group">
                            <label for="confirm_password">Confirm new password</label>
                            <div class="password-field-wrapper">
                                <input type="password" id="confirm_password" name="confirm_password" placeholder="Re-enter your new password" required autocomplete="new-password">
                                <button type="button" class="toggle-password" onclick="togglePassword('confirm_password', this)" aria-label="Show password">
                                    <svg class="eye-icon" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                                        <path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                                        <circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2" />
                                    </svg>
                                </button>
                            </div>
                        </div>

                        <button type="submit" class="btn-primary">Reset password</button>
                    </form>

                    <form method="POST" action="reset-password.php" style="text-align:center;margin-top:12px;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="start_over">
                        <button type="submit" style="background:none;border:none;padding:0;font:inherit;font-size:13px;color:var(--text-muted);text-decoration:underline;cursor:pointer;">Not your account? Start over</button>
                    </form>
                <?php endif; ?>

                <p class="auth-footer-text">Remembered it? <a href="login.php" data-wipe="Log in">Log in</a></p>

            </div>
        </div>

    </main>

    <script>
        // "Resend code (in 45s)" counts down (one request a minute).
        (function() {
            const b = document.getElementById('resend-btn');
            if (!b || +b.dataset.wait <= 0) return;
            let left = +b.dataset.wait;
            const t = setInterval(function() {
                left--;
                if (left <= 0) {
                    clearInterval(t);
                    b.disabled = false;
                    b.textContent = 'Resend code';
                } else b.textContent = 'Resend code (in ' + left + 's)';
            }, 1000);
        })();

        // Only digits in the code box.
        (function() {
            const c = document.getElementById('code');
            if (c) c.addEventListener('input', function() {
                c.value = c.value.replace(/\D/g, '').slice(0, 6);
            });
        })();

        function togglePassword(fieldId, button) {
            const field = document.getElementById(fieldId);
            const isHidden = field.type === 'password';
            field.type = isHidden ? 'text' : 'password';
            button.classList.toggle('is-visible', isHidden);
            button.setAttribute('aria-label', isHidden ? 'Hide password' : 'Show password');
        }

        // Same four rules the server enforces (and register.php uses).
        function checkStrength(val) {
            let score = 0;
            if (val.length >= 8) score++;
            if (/[A-Z]/.test(val)) score++;
            if (/[0-9]/.test(val)) score++;
            if (/[^A-Za-z0-9]/.test(val)) score++;
            const levels = [{
                    pct: '0%',
                    color: 'transparent',
                    text: 'At least 8 characters with an uppercase letter, a number and a special character.'
                },
                {
                    pct: '25%',
                    color: 'var(--gm-red)',
                    text: 'Weak'
                },
                {
                    pct: '50%',
                    color: 'var(--gm-amber)',
                    text: 'Fair'
                },
                {
                    pct: '75%',
                    color: 'var(--gm-amber-400)',
                    text: 'Good'
                },
                {
                    pct: '100%',
                    color: 'var(--gm-green)',
                    text: 'Strong'
                }
            ];
            const lvl = val.length === 0 ? levels[0] : levels[score];
            document.getElementById('strengthBar').style.transform = 'scaleX(' + parseFloat(lvl.pct) / 100 + ')'; // transform only
            document.getElementById('strengthBar').style.background = lvl.color;
            document.getElementById('strengthLabel').textContent = lvl.text;
        }
    </script>
    <!-- Red outline on empty / invalid fields (2026-09-30). -->
    <script>window.formFieldErrors = <?= json_encode($field_errors ?: new stdClass()) ?>;</script><!-- errors per field (2026-12-12) -->
    <script src="assets/js/form-feedback.js?v=<?= @filemtime(__DIR__ . '/assets/js/form-feedback.js') ?>" defer></script><!-- shake / sliding message (2026-12-12) -->
    <script src="assets/js/form-validate.js?v=<?= @filemtime(__DIR__ . '/assets/js/form-validate.js') ?>" defer></script>
    <script src="assets/js/code-timer.js?v=<?= @filemtime(__DIR__ . '/assets/js/code-timer.js') ?>" defer></script>
    <!-- No zoom-in on phone inputs (2026-10-18). -->
    <script src="assets/js/responsive-fixes.js?v=<?= @filemtime(__DIR__ . '/assets/js/responsive-fixes.js') ?>" defer></script>
    <!-- "Re-enter password" must match (2026-10-15). -->
    <script src="assets/js/input-guard.js"></script>
<?php require_once __DIR__ . '/includes/analytics.php'; render_analytics('public'); // PostHog for testing (masked; off unless POSTHOG_KEY is set) ?>
</body>

</html>

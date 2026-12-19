<?php
// login.php
// ONE login form for everyone — Patient, Doctor, Admin/Pharmacist.
// After checking the password, we look at the user's `role` column
// and redirect them to the right dashboard.
//
// SIGN-IN ID (2026-09-27, panel revision): USERNAME or EMAIL in one box,
// no longer the mobile number. find_login_user() (includes/username.php)
// looks the account up by email when the text contains "@" (usernames
// can't), otherwise by username. See 040_usernames.sql.
//
// SIGN-UPS IN PROGRESS (2026-10-14, includes/registration.php): an online
// sign-up isn't an account until the front desk approves its valid ID. If
// the username / email belongs to such a sign-up AND the password is right,
// the person is told where it stands (email code not entered -> sent to
// register-verify.php; waiting for the ID check -> told so) instead of
// "No account found". A wrong password gets the normal message, so this
// can't be used to find out who signed up.

require_once __DIR__ . '/includes/error_handler.php'; // crash page + error reference (2026-12-17)
require_once __DIR__ . '/includes/session.php'; // HttpOnly + SameSite cookie (2026-12-15)
gm_session_start(); // starts/resumes the session so we can store "who is logged in"
require_once 'config/db.php';
require_once 'includes/csrf.php';
require_once 'includes/audit_log.php';
require_once 'includes/system_settings.php';
require_once 'includes/username.php';
require_once 'includes/login_throttle.php';
require_once 'includes/registration.php';

// FORMERLY hardcoded literals (3 attempts / 60 seconds) — now
// admin-editable via admin/system-settings.php (system_settings table,
// category 'security'). 30 seconds since 2026-09-29 (panel revision).
//
// DEVICE LOCKOUT (2026-09-29, includes/login_throttle.php): the same rule
// also applies per DEVICE, counting every failed attempt from it - wrong
// password, unknown username, any account - so a new tab, an incognito
// window or trying another username doesn't reset it. The page shows the
// countdown even when simply reopened during the wait.
$max_failed_attempts = get_setting_int($conn, 'login_max_failed_attempts', 3);
$lockout_duration_seconds = get_setting_int($conn, 'login_lockout_seconds', 30);
$device_key = login_device_key();

$errors = [];
$field_errors = []; // which box an error belongs to (2026-12-12, form-validate.js)

$login_success = null;
if (!empty($_SESSION['login_flash'])) {
    $login_success = $_SESSION['login_flash']['message'];
    unset($_SESSION['login_flash']);
}

$lockout_seconds_remaining = 0; // used to drive the JS countdown, 0 = not locked out

// This device still waiting out a lockout? Show it even on a plain page load.
$device_wait = login_device_wait_seconds($conn, $device_key);
if ($device_wait > 0 && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $lockout_seconds_remaining = $device_wait;
    $errors[] = "Too many failed attempts. Please try again in " . $device_wait . " seconds.";
}

if (!empty($_SESSION['csrf_flash'])) {
    $errors[] = $_SESSION['csrf_flash']['message'];
    unset($_SESSION['csrf_flash']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    require_csrf('login.php');

    $login_id = trim($_POST['login_id'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($login_id === '') {
        $errors[] = $field_errors['login_id'] = "Enter your username or email.";
    }
    if ($password === '') {
        $errors[] = $field_errors['password'] = "Password is required.";
    }

    if (empty($errors) && $device_wait > 0) {
        // This device is in its wait - don't even look the account up.
        $lockout_seconds_remaining = $device_wait;
        $errors[] = "Too many failed attempts. Please try again in " . $device_wait . " seconds.";
    } elseif (empty($errors)) {
        // Look up the account by username, or by email if it has an "@".
        $user = find_login_user($conn, $login_id);

        $pendingSignup = (!$user || $user['account_status'] === 'guest') ? reg_login_message($conn, $login_id, $password) : null;
        if ($pendingSignup === 'email_pending') {
            header('Location: register-verify.php');
            exit;
        }
        if ($pendingSignup !== null) {
            $errors[] = $pendingSignup;
        } elseif (!$user) {
            // Unknown username/email still counts against the device.
            // 2026-12-18: says WHICH box is wrong again (the owner's choice,
            // for clarity). Trade-off: the page now confirms whether a
            // username exists; the attempt limit and lockouts below still
            // slow down anyone guessing.
            $device = login_device_record_failure($conn, $device_key, $max_failed_attempts, $lockout_duration_seconds);
            if ($device['locked'] > 0) {
                $lockout_seconds_remaining = $device['locked'];
                $errors[] = "Too many failed attempts. Please try again in " . $device['locked'] . " seconds.";
            } else {
                $field_errors['login_id'] = "No account uses this username or email.";
                $errors[] = "We couldn't find that username or email. " . $device['remaining'] . " attempt" . ($device['remaining'] === 1 ? "" : "s") . " remaining before a short wait.";
            }
        } elseif ($user['account_status'] === 'guest') {
            // Guest accounts (created by staff for a walk-in patient) have no
            // real password yet - `password` is NULL until the patient signs
            // up themselves via register.php using this same phone number,
            // which links to this record instead of creating a duplicate.
            // Checking this BEFORE password_verify() avoids passing a null
            // hash to it and gives the person a message that actually
            // explains their situation.
            $errors[] = "This account hasn't been set up for online access yet. You can create one at any time on the registration page, using the mobile number you gave the hospital.";
        } elseif ($user['lockout_until'] !== null && strtotime($user['lockout_until']) > time()) {
            // Account is currently locked out — calculate how many seconds remain
            $seconds_left = strtotime($user['lockout_until']) - time();
            $lockout_seconds_remaining = $seconds_left;
            $errors[] = "Too many failed attempts. Please try again in " . $seconds_left . " seconds.";
        } elseif (!password_verify($password, $user['password'])) {
            // Wrong password on an account that DOES exist (2026-12-18: named
            // as the password, see the unknown-username branch above).
            $new_attempts = $user['failed_attempts'] + 1;
            $device = login_device_record_failure($conn, $device_key, $max_failed_attempts, $lockout_duration_seconds);

            if ($new_attempts >= $max_failed_attempts || $device['locked'] > 0) {
                // Lock the account and reset the counter
                // (Either count reaching the limit locks both: the account,
                // and - via login_device_record_failure() - the device.)
                $wait = $lockout_duration_seconds;
                if ($new_attempts >= $max_failed_attempts) {
                    // Longer wait when this account was already locked in the
                    // last hour (security audit 2026-12-15): the first lockout
                    // stays short for someone who mistyped, but guessing in
                    // rounds slows to 15 minutes a round. lockout_until keeps
                    // the last lockout's end until a successful sign-in.
                    $lockedRecently = $user['lockout_until'] !== null && strtotime($user['lockout_until']) > time() - 3600;
                    if ($lockedRecently) {
                        $wait = max($lockout_duration_seconds, 900);
                    }
                    $lockout_time = date('Y-m-d H:i:s', time() + $wait);
                    $stmt = $conn->prepare("UPDATE users SET failed_attempts = 0, lockout_until = ? WHERE user_id = ?");
                    $stmt->bind_param("si", $lockout_time, $user['user_id']);
                    $stmt->execute();
                    $stmt->close();
                } else {
                    $stmt = $conn->prepare("UPDATE users SET failed_attempts = ? WHERE user_id = ?");
                    $stmt->bind_param("ii", $new_attempts, $user['user_id']);
                    $stmt->execute();
                    $stmt->close();
                }

                $lockout_seconds_remaining = $wait;
                $errors[] = "Too many failed attempts. Please try again in " . $wait . " seconds.";
            } else {
                $stmt = $conn->prepare("UPDATE users SET failed_attempts = ? WHERE user_id = ?");
                $stmt->bind_param("ii", $new_attempts, $user['user_id']);
                $stmt->execute();
                $stmt->close();

                $remaining = min($max_failed_attempts - $new_attempts, $device['remaining']);
                $field_errors['password'] = "Incorrect password.";
                $errors[] = "The password is incorrect. " . $remaining . " attempt" . ($remaining === 1 ? "" : "s") . " remaining before a short wait.";
            }
        } elseif (!empty($user['archived_at'])) {
            // Archived (2026-12-06): by an admin, or a patient's approved
            // "Close my account" request (includes/account_closure.php). The
            // records are kept; only the sign-in is closed. Before this the
            // archive did not stop sign-in at all.
            // Checked only after the password matches (security audit
            // 2026-12-15), so the status isn't shown to someone guessing.
            $errors[] = "This account has been closed. Your records are kept by the hospital. Please contact the hospital if you need it opened again.";
        } elseif (!$user['is_active']) {
            $errors[] = "This account has been deactivated. Please contact the hospital administrator.";
        } elseif ($user['role'] === 'staff' && !in_array($user['staff_type'], ['front_desk', 'inventory', 'storage_inspector'], true)) {
            // Right password, but the staff account has no (known) account
            // type (2026-10-15): it used to sign in and land on a page that
            // sent it straight back here with no message. Say why instead.
            $errors[] = "This staff account has no account type set (Front Desk, Inventory or Storage Inspector). Ask the admin to set it in User Management.";
        } else {
            // SUCCESS — reset failed attempts (account and device) and store session info
            login_device_reset($conn, $device_key);
            $stmt = $conn->prepare("UPDATE users SET failed_attempts = 0, lockout_until = NULL WHERE user_id = ?");
            $stmt->bind_param("i", $user['user_id']);
            $stmt->execute();
            $stmt->close();

            // Regenerate the session ID now that the user has proven who they
            // are. This is a privilege change (anonymous -> authenticated),
            // so the session ID issued before login should never remain valid
            // afterward - otherwise a session ID fixed/known before login
            // (e.g. shared via a link, or set before the user ever logged in)
            // would silently become a valid authenticated session once they
            // log in. true = also destroy the old session data on the server.
            session_regenerate_id(true);
            // A new sign-in shows the critical-stock pop-up once again
            // (2026-10-15, includes/critical_stock.php) - even when someone
            // signs in without signing out first.
            unset($_SESSION['critical_stock_shown'], $_SESSION['critical_stock_seen']);

            $_SESSION['user_id']    = $user['user_id'];
            $_SESSION['role']       = $user['role'];
            $_SESSION['staff_type'] = $user['staff_type']; // null for every non-staff role, harmless
            $_SESSION['first_name'] = $user['first_name'];
            $_SESSION['last_name']  = $user['last_name'];

            // Audit trail entry for the admin portal's activity feeds
            // (see includes/audit_log.php). Best-effort and non-blocking,
            // same as every other write_audit_log call in the app.
            write_audit_log($conn, $user['user_id'], $user['role'], 'login', 'auth', 'Signed in.');

            // Temporary password from an admin (Add User / Reset Password,
            // 2026-12-05): set a new one before anything else. auth_guard's
            // require_password_changed() keeps every other page closed
            // until change-password.php clears this.
            if (!empty($user['must_change_password'])) {
                $_SESSION['must_change_password'] = true;
                header("Location: change-password.php");
                exit;
            }
            unset($_SESSION['must_change_password']);

            // Redirect based on role to the correct dashboard
            switch ($user['role']) {
                case 'patient':
                    header("Location: patient/dashboard.php");
                    break;
                case 'doctor':
                    header("Location: doctor/dashboard.php");
                    break;
                case 'admin':
                    header("Location: admin/dashboard.php");
                    break;
                case 'pharmacist':
                    header("Location: pharmacist/dashboard.php");
                    break;
                case 'laboratory':
                    // Own role/portal since 2026-09-23 (035/036) - it
                    // used to be staff_type='laboratory' under 'staff'
                    // (that branch was removed from the 'staff' case below
                    // in 037). No dashboard: the queue is the landing
                    // page.
                    header("Location: laboratory/queue.php");
                    break;
                case 'staff':
                    // Two unrelated jobs share the 'staff' role (see
                    // 013_staff_subtype.sql) — land each on their own
                    // portal's actual landing page instead of always
                    // sending inventory-counting staff to the front-desk
                    // check-in screen they have no reason to be on.
                    // (Laboratory was a third staff_type until it became
                    // its own role - see the 'laboratory' case above.)
                    if ($user['staff_type'] === 'inventory') {
                        header("Location: staff/dashboard.php");
                    } elseif ($user['staff_type'] === 'storage_inspector') {
                        // Storage Inspector (2026-10-07): own Home.
                        header("Location: staff/inspector-dashboard.php");
                    } else {
                        // Front desk lands on its own dashboard since
                        // 2026-09-25 (staff/front-desk-dashboard.php).
                        header("Location: staff/front-desk-dashboard.php");
                    }
                    break;
                default:
                    header("Location: index.php");
            }
            exit; // always exit immediately after a header() redirect
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Log in - GabayMed</title>
    <meta name="theme-color" content="#0B8FAC">
    <link rel="icon" type="image/png" href="logo-icon.png">
    <link rel="stylesheet" href="assets/css/fonts.css?v=<?= @filemtime(__DIR__ . '/assets/css/fonts.css') ?>">
    <link rel="stylesheet" href="assets/css/auth.css?v=<?= @filemtime(__DIR__ . '/assets/css/auth.css') ?>">
    <!-- The card over the Mindoro picture (2026-12-14, approved design). -->
    <link rel="stylesheet" href="assets/css/auth-card.css?v=<?= @filemtime(__DIR__ . '/assets/css/auth-card.css') ?>">
    <!-- In the head: a page reached through the side wipe starts covered. -->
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

    <?php // 2026-12-14: one card (approved design docs/landing-draft); the form, its checks and messages are unchanged. 
    ?>
    <main class="ac-page">
        <div class="ac-card">
            <a href="index.php" class="ac-back" data-wipe="GabayMed" data-wipe-dir="left">&larr; Back to home</a>

            <div class="auth-form-container">

                <h1 class="auth-title">Welcome back</h1>

                <?php if (!empty($login_success)): ?>
                    <div class="success-banner" role="status">
                        <div><?= htmlspecialchars($login_success) ?></div>
                    </div>
                <?php endif; ?>

                <?php if (!empty($errors)): ?>
                    <div class="error-banner">
                        <?php foreach ($errors as $error): ?>
                            <div>
                                <?php if ($lockout_seconds_remaining > 0 && strpos($error, 'seconds') !== false): ?>
                                    Too many failed attempts. Please try again in <span id="countdown" class="num"><?= $lockout_seconds_remaining ?></span> seconds.
                                <?php else: ?>
                                    <?= htmlspecialchars($error) ?>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <form method="POST" action="login.php" id="login-form">
                    <?= csrf_field() ?>

                    <div class="form-group">
                        <label for="login_id">Username or Email</label>
                        <input type="text" id="login_id" name="login_id" placeholder="e.g. juan.delacruz or juan@email.com"
                            value="<?= htmlspecialchars($_POST['login_id'] ?? '') ?>" required autofocus
                            autocomplete="username" autocapitalize="none" spellcheck="false"
                            <?= $lockout_seconds_remaining > 0 ? 'disabled' : '' ?>>
                    </div>

                    <div class="form-group">
                        <label for="password">Password</label>
                        <div class="password-field-wrapper">
                            <input type="password" id="password" name="password" placeholder="Enter your password" required
                                <?= $lockout_seconds_remaining > 0 ? 'disabled' : '' ?>>
                            <button type="button" class="toggle-password" onclick="togglePassword('password', this)" aria-label="Show password">
                                <svg class="eye-icon" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                                    <path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                                    <circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2" />
                                </svg>
                            </button>
                        </div>
                    </div>

                    <div class="ac-row">
                        <a href="forgot-password.php">Forgot password?</a>
                    </div>

                    <button type="submit" class="btn-primary" id="submit-btn" <?= $lockout_seconds_remaining > 0 ? 'disabled' : '' ?>>
                        <?= $lockout_seconds_remaining > 0 ? 'Please wait...' : 'Log in' ?>
                    </button>
                </form>

                <p class="auth-footer-text">New to GabayMed? <a href="register.php" data-wipe="Create account">Create an account</a></p>

            </div>
        </div>
    </main>

    <script>
        function togglePassword(fieldId, button) {
            const field = document.getElementById(fieldId);
            const isHidden = field.type === 'password';
            field.type = isHidden ? 'text' : 'password';
            button.classList.toggle('is-visible', isHidden);
            button.setAttribute('aria-label', isHidden ? 'Hide password' : 'Show password');
        }

        // Live countdown for the lockout message.
        // PHP tells us how many seconds remain when the page loads;
        // this just ticks it down visually and re-enables the form at 0.
        let secondsLeft = <?= $lockout_seconds_remaining ?>;

        if (secondsLeft > 0) {
            const countdownEl = document.getElementById('countdown');
            const submitBtn = document.getElementById('submit-btn');
            const loginField = document.getElementById('login_id');
            const passwordField = document.getElementById('password');

            const timer = setInterval(() => {
                secondsLeft--;

                if (countdownEl) {
                    countdownEl.textContent = secondsLeft;
                }

                if (secondsLeft <= 0) {
                    clearInterval(timer);

                    // Re-enable the form so the user can try again immediately,
                    // without needing to manually refresh the page.
                    submitBtn.disabled = false;
                    submitBtn.textContent = 'Log in';
                    loginField.disabled = false;
                    passwordField.disabled = false;

                    // Replace the lockout message with a friendlier prompt
                    const banner = document.querySelector('.error-banner');
                    if (banner) {
                        banner.textContent = 'You can now try signing in again.';
                        banner.classList.remove('error-banner');
                        banner.classList.add('success-banner');
                    }
                }
            }, 1000);
        }
    </script>

    <!-- Red outline on empty / invalid fields (2026-09-30). -->
    <script>
        window.formFieldErrors = <?= json_encode($field_errors ?: new stdClass()) ?>;
    </script><!-- errors per field (2026-12-12) -->
    <script src="assets/js/form-feedback.js?v=<?= @filemtime(__DIR__ . '/assets/js/form-feedback.js') ?>" defer></script><!-- shake / sliding message (2026-12-12) -->
    <script src="assets/js/form-validate.js?v=<?= @filemtime(__DIR__ . '/assets/js/form-validate.js') ?>" defer></script>
    <!-- No zoom-in on phone inputs (2026-10-18). -->
    <script src="assets/js/responsive-fixes.js?v=<?= @filemtime(__DIR__ . '/assets/js/responsive-fixes.js') ?>" defer></script>
    <!-- Shared public footer (2026-12-06, includes/public_footer.php). -->
    <?php require_once __DIR__ . '/includes/public_footer.php';
    render_public_footer(); ?>
</body>

</html>
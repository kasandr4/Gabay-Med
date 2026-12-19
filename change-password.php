<?php
// change-password.php
// Forced password change at first sign-in (2026-12-05,
// sql/must_change_password_2026-12-05.sql).
//
// An admin gives an account a TEMPORARY password (User Management: Add User
// or Reset Password - admin/user-management-actions.php) and sets
// users.must_change_password = 1. login.php sends that user here with
// $_SESSION['must_change_password'] set, and includes/auth_guard.php
// (require_password_changed) keeps every other page closed until this page
// saves a new password. Same rules as sign-up (password_rule_issues), and the
// temporary password itself can't be reused.
//
// This page does NOT call require_role() - it would redirect back here.

require_once __DIR__ . '/includes/error_handler.php'; // crash page + error reference (2026-12-17)
require_once __DIR__ . '/includes/session.php'; // HttpOnly + SameSite cookie (2026-12-15)
gm_session_start();
require_once 'config/db.php';
require_once 'includes/csrf.php';
require_once 'includes/audit_log.php';
require_once 'includes/password_reset.php';

if (empty($_SESSION['user_id']) || empty($_SESSION['role'])) {
    header('Location: login.php');
    exit;
}
$userId = (int) $_SESSION['user_id'];

// Same landing pages as login.php's role switch.
function change_password_home(string $role, ?string $staffType): string
{
    switch ($role) {
        case 'patient':
            return 'patient/dashboard.php';
        case 'doctor':
            return 'doctor/dashboard.php';
        case 'admin':
            return 'admin/dashboard.php';
        case 'pharmacist':
            return 'pharmacist/dashboard.php';
        case 'laboratory':
            return 'laboratory/queue.php';
        case 'staff':
            if ($staffType === 'inventory') return 'staff/dashboard.php';
            if ($staffType === 'storage_inspector') return 'staff/inspector-dashboard.php';
            return 'staff/front-desk-dashboard.php';
    }
    return 'index.php';
}

$stmt = $conn->prepare("SELECT password, must_change_password, first_name FROM users WHERE user_id = ? LIMIT 1");
$stmt->bind_param('i', $userId);
$stmt->execute();
$me = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$me) {
    header('Location: logout.php');
    exit;
}
$home = change_password_home((string) $_SESSION['role'], $_SESSION['staff_type'] ?? null);

// Nothing to do (already changed, or the flag was cleared): carry on.
if (empty($_SESSION['must_change_password']) && !(int) $me['must_change_password']) {
    header('Location: ' . $home);
    exit;
}

$errors = [];
$field_errors = []; // which box an error belongs to (2026-12-12, form-validate.js)
if (!empty($_SESSION['csrf_flash'])) {
    $errors[] = $_SESSION['csrf_flash']['message'];
    unset($_SESSION['csrf_flash']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf('change-password.php');
    $password = (string) ($_POST['password'] ?? '');
    $confirm = (string) ($_POST['confirm_password'] ?? '');

    if ($issues = password_rule_issues($password)) {
        $errors[] = $field_errors['password'] = 'Password must contain ' . implode(', ', $issues) . '.';
    } elseif ($password !== $confirm) {
        $errors[] = $field_errors['confirm_password'] = 'The two passwords do not match.';
    } elseif ($me['password'] && password_verify($password, $me['password'])) {
        $errors[] = $field_errors['password'] = 'Choose a new password - not the temporary one you were given.';
    }

    if (!$errors) {
        $hash = password_hash($password, PASSWORD_BCRYPT);
        $stmt = $conn->prepare("UPDATE users SET password = ?, must_change_password = 0, failed_attempts = 0, lockout_until = NULL WHERE user_id = ?");
        $stmt->bind_param('si', $hash, $userId);
        $stmt->execute();
        $stmt->close();
        unset($_SESSION['must_change_password']);
        session_regenerate_id(true);
        write_audit_log($conn, $userId, (string) $_SESSION['role'], 'password_changed', 'auth', 'Set a new password after signing in with a temporary one.');
        header('Location: ' . $home);
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Set a New Password - GabayMed</title>
    <link rel="stylesheet" href="assets/css/auth.css">
    <noscript>
        <style>
            body {
                opacity: 1 !important;
            }
        </style>
    </noscript>
</head>

<body>

    <div class="auth-wrapper">

        <div class="auth-brand-panel">
            <div class="auth-logo">
                <img src="logo-icon.png" alt="GabayMed logo">
                GabayMed
            </div>

            <h1 class="auth-headline">Set your own <span>password.</span></h1>
            <p class="auth-subtext">
                You signed in with a temporary password. Choose a new one that
                only you know before you continue.
            </p>
        </div>

        <div class="auth-form-panel">
            <a href="logout.php" class="auth-back-link">&larr; Log out</a>

            <div class="auth-form-container">

                <h2 class="auth-title">Set a new password</h2>
                <p class="auth-description">Hi <?= htmlspecialchars((string) $me['first_name']) ?>, your account was given a temporary password. Set your own to continue.</p>

                <?php if (!empty($errors)): ?>
                    <div class="error-banner" role="alert">
                        <?php foreach ($errors as $error): ?>
                            <div><?= htmlspecialchars($error) ?></div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <form method="POST" action="change-password.php" autocomplete="off">
                    <?= csrf_field() ?>

                    <div class="form-group">
                        <label for="password">New password</label>
                        <div class="password-field-wrapper">
                            <input type="password" id="password" name="password" placeholder="Create a strong password"
                                autocomplete="new-password" maxlength="72" oninput="checkStrength(this.value)" required autofocus data-ff-rule="password">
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
                            <input type="password" id="confirm_password" name="confirm_password" placeholder="Re-enter your new password"
                                autocomplete="new-password" maxlength="72" required>
                            <button type="button" class="toggle-password" onclick="togglePassword('confirm_password', this)" aria-label="Show password">
                                <svg class="eye-icon" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                                    <path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                                    <circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2" />
                                </svg>
                            </button>
                        </div>
                    </div>

                    <button type="submit" class="btn-primary">Save and continue</button>
                </form>

                <p class="auth-footer-text">Not you? <a href="logout.php">Log out</a></p>

            </div>
        </div>

    </div>

    <script src="assets/js/page-transitions.js"></script>
    <!-- Red field + message + shake, server errors per field (2026-12-12). -->
    <script>window.formFieldErrors = <?= json_encode($field_errors ?: new stdClass()) ?>;</script>
    <script src="assets/js/form-feedback.js?v=<?= @filemtime(__DIR__ . '/assets/js/form-feedback.js') ?>" defer></script>
    <script src="assets/js/form-validate.js?v=<?= @filemtime(__DIR__ . '/assets/js/form-validate.js') ?>" defer></script>
    <script>
        function togglePassword(fieldId, button) {
            const field = document.getElementById(fieldId);
            const isHidden = field.type === 'password';
            field.type = isHidden ? 'text' : 'password';
            button.classList.toggle('is-visible', isHidden);
            button.setAttribute('aria-label', isHidden ? 'Hide password' : 'Show password');
        }

        // Same four rules the server enforces (password_rule_issues).
        function checkStrength(val) {
            let score = 0;
            if (val.length >= 8) score++;
            if (/[A-Z]/.test(val)) score++;
            if (/[0-9]/.test(val)) score++;
            if (/[^A-Za-z0-9]/.test(val)) score++;
            const levels = [
                { pct: '0%', color: 'transparent', text: 'At least 8 characters with an uppercase letter, a number and a special character.' },
                { pct: '25%', color: 'var(--gm-red)', text: 'Weak' },
                { pct: '50%', color: 'var(--gm-amber)', text: 'Fair' },
                { pct: '75%', color: 'var(--gm-amber-400)', text: 'Good' },
                { pct: '100%', color: 'var(--gm-green)', text: 'Strong' }
            ];
            const lvl = val.length === 0 ? levels[0] : levels[score];
            document.getElementById('strengthBar').style.transform = 'scaleX(' + parseFloat(lvl.pct) / 100 + ')'; // transform only
            document.getElementById('strengthBar').style.background = lvl.color;
            document.getElementById('strengthLabel').textContent = lvl.text;
        }
    </script>
</body>

</html>

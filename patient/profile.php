<?php
require_once '../includes/auth_guard.php';
require_role('patient');
require_once '../config/db.php';
require_active_patient($conn);
require_once '../includes/csrf.php';
require_once '../includes/address.php';
require_once '../includes/family.php';
require_once '../includes/input_rules.php';

require_once '../includes/my_account.php';
// Profile photo (2026-12-05, sql/profile_photos_2026-12-05.sql): shown in the
// header; "Change photo" sends a request (patient/profile-photo-actions.php)
// that the front desk reviews - the current photo stays until then. The camera
// button opens the camera pop-up on every device (assets/js/photo-capture.js).
require_once '../includes/profile_photos.php';

$active_page = 'profile';

// Close my account (2026-12-06, includes/account_closure.php): the patient
// asks, an admin approves or rejects in User Management. Only the login is
// closed (archived); the medical records are never deleted. Normal form POST
// with its own flash, like Change Password below.
require_once '../includes/account_closure.php';
require_once '../includes/audit_log.php';
// PhilHealth (2026-12-08, includes/philhealth.php): the number is NOT part of
// the profile form any more. It is shown with its status (Verified / Pending
// verification) and changed in its own "PhilHealth" card: new number + a new
// card or MDR, sent to patient/philhealth-actions.php -> "pending
// verification" until the front desk checks it (ID Verification >
// PhilHealth changes).
require_once '../includes/philhealth.php';
$phFlash = $_SESSION['ph_flash'] ?? null;
unset($_SESSION['ph_flash']);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['closure_action'])) {
    require_csrf('profile.php#close-account', 'ac_flash');
    $acUid = (int) $_SESSION['user_id'];
    $acBack = function (string $type, string $msg, array $old = []) {
        $_SESSION['ac_flash'] = ['type' => $type, 'message' => $msg, 'old' => $old];
        header('Location: profile.php#close-account');
        exit;
    };
    if ($_POST['closure_action'] === 'cancel') {
        if (ac_cancel($conn, $acUid)) {
            write_audit_log($conn, $acUid, 'patient', 'closure_cancelled', 'accounts', 'Cancelled their account closure request.', $acUid);
            $acBack('success', 'Your request was cancelled. Your account stays open.');
        }
        $acBack('error', 'There was no pending request to cancel.');
    }
    if ($_POST['closure_action'] === 'request') {
        $acReason = (string) ($_POST['closure_reason'] ?? '');
        $acNote = trim((string) ($_POST['closure_note'] ?? ''));
        $acOld = ['reason' => $acReason, 'note' => mb_substr($acNote, 0, AC_NOTE_MAX)];
        // Wrong passwords: 5 tries, then a 5-minute wait (this session).
        $acTries = $_SESSION['ac_pw_tries'] ?? ['n' => 0, 'until' => 0];
        if ($acTries['until'] > time()) {
            $acBack('error', 'Too many wrong passwords. Please wait ' . ceil(($acTries['until'] - time()) / 60) . ' minute(s) and try again.', $acOld);
        }
        $pwStmt = $conn->prepare("SELECT password FROM users WHERE user_id = ?");
        $pwStmt->bind_param('i', $acUid);
        $pwStmt->execute();
        $acHash = (string) ($pwStmt->get_result()->fetch_row()[0] ?? '');
        $pwStmt->close();
        if ($acHash === '' || !password_verify((string) ($_POST['closure_password'] ?? ''), $acHash)) {
            $acTries['n']++;
            if ($acTries['n'] >= 5) {
                $acTries = ['n' => 0, 'until' => time() + 300];
            }
            $_SESSION['ac_pw_tries'] = $acTries;
            $acBack('error', 'The password is not correct.', $acOld + ['field' => 'password']);
        }
        unset($_SESSION['ac_pw_tries']);
        if ($acErr = ac_request($conn, $acUid, $acReason, $acNote)) {
            $acBack('error', $acErr, $acOld);
        }
        write_audit_log($conn, $acUid, 'patient', 'closure_requested', 'accounts', 'Asked for their account to be closed (' . (AC_REASONS[$acReason] ?? $acReason) . ').', $acUid);
        $acBack('success', 'Your request was sent. An administrator will review it, and you will get an email with the result.');
    }
    $acBack('error', 'Unknown request.');
}
$acFlash = $_SESSION['ac_flash'] ?? null;
unset($_SESSION['ac_flash']);
// Change password + recent account activity (2026-10-15, includes/my_account.php -
// the same as every staff-side profile page). Normal form POST, not the AJAX
// profile save below.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ma_action'])) {
    $_POST['ma_action'] = 'change_password'; // patients edit contact details in the form above
    my_account_handle_post($conn, (int) $_SESSION['user_id'], 'profile.php', false);
}
$maFlash = my_account_take_flash();
$ppFlash = $_SESSION['pp_flash'] ?? null;
unset($_SESSION['pp_flash']);

// ─── AJAX: Handle profile update (POST via fetch) ──────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_profile') {
    // Discard any accidental output (warnings, whitespace, stray echoes from includes)
    // so the response body is guaranteed to be pure JSON.
    if (ob_get_level()) {
        ob_clean();
    }
    ob_start();
    header('Content-Type: application/json');

    // This is a JSON endpoint, not a normal form redirect, so we verify the
    // token inline (rather than require_csrf(), which redirects) and fail
    // with JSON - matching what profile.js's fetch() call expects back.
    $submittedToken = $_POST['csrf_token'] ?? '';
    if (!hash_equals(csrf_token(), $submittedToken)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Your session expired. Please refresh the page and try again.']);
        exit;
    }

    $user_id       = $_SESSION['user_id'];
    $first_name    = trim($_POST['first_name'] ?? '');
    $middle_name   = trim($_POST['middle_name'] ?? ''); // optional (043_middle_name.sql)
    $last_name     = trim($_POST['last_name'] ?? '');
    $phone_number  = trim($_POST['phone_number'] ?? '');
    // EMAIL LOCKED (2026-10-16, panel revision): the email was verified with
    // a code when the account was made, and it signs in and receives
    // password-reset links - so it can't be changed from this page any
    // more (the field has no name, and anything posted is ignored). The
    // admin changes it in User Management if a patient really needs to.
    // (The optional backup email was removed on 2026-12-09: one email per
    // account. users.backup_email is left in the database, unused.)
    $emStmt = $conn->prepare("SELECT email FROM users WHERE user_id = ?");
    $emStmt->bind_param('i', $user_id);
    $emStmt->execute();
    $email = (string) ($emStmt->get_result()->fetch_assoc()['email'] ?? '');
    $emStmt->close();
    $birthdate     = trim($_POST['birthdate'] ?? '');
    $sex           = trim($_POST['sex'] ?? '');
    // PhilHealth is changed in its own card now (2026-12-08); anything
    // posted here is ignored.
    // Address (2026-09-30): picked from the PSGC lists like Create Account,
    // checked by the shared rules in includes/address.php. The page only
    // sends it when the patient changed something in the address editor -
    // otherwise it is left exactly as it is (an older account with a typed
    // address can still save a phone-number change).
    $addressInput   = address_from_request($_POST);
    $addressChanged = !address_is_blank($addressInput['parts']);

    // ── Medical & Emergency Information ──
    $blood_type               = trim($_POST['blood_type'] ?? '');
    $civil_status              = trim($_POST['civil_status'] ?? '');
    $emergency_contact_name   = trim($_POST['emergency_contact_name'] ?? '');
    $emergency_contact_number = trim($_POST['emergency_contact_number'] ?? '');

    // Basic validation
    $errors = [];
    $fieldErrs = []; // same messages, per field (shown under each field)
    // Names letters only; mobile in +63 format, saved as +639XXXXXXXXX
    // (2026-10-15, includes/input_rules.php).
    foreach ([[$first_name, 'First name', true, 'first_name'], [$middle_name, 'Middle name', false, 'middle_name'], [$last_name, 'Last name', true, 'last_name']] as [$nv, $nl, $nr, $nk]) {
        if ($np = name_error($nv, $nl, $nr)) $errors[] = $fieldErrs[$nk] = $np;
    }
    if ($pp = phone_error($phone_number)) {
        $errors[] = $fieldErrs['phone_number'] = $pp;
    } else {
        $phone_number = phone_normalize($phone_number);
    }
    if ($emergency_contact_name !== '' && ($np = name_error($emergency_contact_name, 'Emergency contact name', false, 100))) {
        $errors[] = $fieldErrs['emergency_contact_name'] = $np;
    }
    // (Email is no longer checked here - it isn't edited on this page.)
    // Sex is required (2026-10-10) - it decides which concerns (e.g.
    // pregnancy / OB-GYN) can be booked.
    // Date of birth (2026-10-12): 18 or older, never today or a future
    // date - same rule as Create Account (includes/family.php).
    // An existing under-18 account (from before this rule) can still save
    // other changes as long as the birthdate itself isn't changed.
    $bdStmt = $conn->prepare("SELECT birthdate FROM users WHERE user_id = ?");
    $bdStmt->bind_param('i', $user_id);
    $bdStmt->execute();
    $storedBirthdate = (string) ($bdStmt->get_result()->fetch_row()[0] ?? '');
    $bdStmt->close();
    if ($birthdate !== $storedBirthdate && ($birthError = validate_adult_birthdate($birthdate, 'self'))) {
        $errors[] = $fieldErrs['birthdate'] = $birthError;
    }
    if (!in_array($sex, ['male', 'female'], true)) {
        $errors[] = $fieldErrs['sex'] = 'Please select your sex.';
    }
    if ($blood_type !== '' && !in_array($blood_type, ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-', 'Unknown'], true)) {
        $errors[] = $fieldErrs['blood_type'] = 'Please select a valid blood type.';
    }
    if ($civil_status !== '' && !in_array($civil_status, ['Single', 'Married', 'Widowed', 'Divorced', 'Separated'], true)) {
        $errors[] = $fieldErrs['civil_status'] = 'Please select a valid civil status.';
    }
    if ($emergency_contact_number !== '') {
        if ($ep = phone_error($emergency_contact_number, false)) {
            $errors[] = $fieldErrs['emergency_contact_number'] = str_replace('Enter a valid PH mobile number', 'Enter a valid emergency contact mobile number', $ep);
        } else {
            $emergency_contact_number = phone_normalize($emergency_contact_number);
        }
    }

    $addressFieldErrors = [];
    // Address is required (2026-10-10): an account with no address yet
    // has to fill it in on the next save.
    if (!$addressChanged) {
        $hasAddr = $conn->prepare("SELECT COALESCE(address, '') FROM users WHERE user_id = ?");
        $hasAddr->bind_param('i', $_SESSION['user_id']);
        $hasAddr->execute();
        if (trim((string) ($hasAddr->get_result()->fetch_row()[0] ?? '')) === '') {
            $errors[] = 'Address is required - please fill in your address.';
        }
        $hasAddr->close();
    }
    if ($addressChanged) {
        $addressFieldErrors = address_errors($addressInput['parts']);
        if (isset($addressFieldErrors['summary'])) {
            $errors[] = str_replace('the address', 'your address', $addressFieldErrors['summary']);
        }
        foreach ($addressFieldErrors as $field => $message) {
            if ($field !== 'summary' && $message !== 'Required.') {
                $errors[] = $message;
            }
        }
        unset($addressFieldErrors['summary']);
    }

    if (!empty($errors)) {
        ob_end_clean();
        echo json_encode(['success' => false, 'message' => implode(' ', $errors), 'field_errors' => $fieldErrs + $addressFieldErrors]);
        exit;
    }

    // ── users: personal info only (medical/emergency fields live in patient_profiles) ──
    // phone_number and email both have real UNIQUE constraints (login is
    // by phone_number system-wide). Wrapped in try/catch because this
    // environment's mysqli throws mysqli_sql_exception on a constraint
    // violation (PHP 8.1+ default, confirmed live in this project by an
    // earlier "Table doesn't exist" crash reaching the browser as a raw
    // fatal error) rather than having execute() just return false - the
    // $usersOk/$profileOk checks further down were written as if the
    // latter were still true, so they'd never even be reached for this
    // specific failure; the exception would crash the request first.
    $usersOk = false;
    $middle_value = $middle_name !== '' ? $middle_name : null;
    try {
        $stmt = $conn->prepare("
            UPDATE users
            SET
                first_name = ?,
                middle_name = ?,
                last_name = ?,
                phone_number = ?,
                email = ?,
                birthdate = ?,
                sex = ?
            WHERE user_id = ?
        ");
        $stmt->bind_param(
            "sssssssi",
            $first_name,
            $middle_value,
            $last_name,
            $phone_number,
            $email,
            $birthdate,
            $sex,
            $user_id
        );
        $usersOk = $stmt->execute();
        $stmt->close();

        // Address: only when it was changed (see above).
        if ($usersOk && $addressChanged) {
            $cols = address_columns($addressInput);
            $stmt = $conn->prepare(
                "UPDATE users SET " . implode(', ', array_map(fn($c) => "$c = ?", array_keys($cols))) . " WHERE user_id = ?"
            );
            $vals = array_values($cols);
            $vals[] = $user_id;
            $stmt->bind_param(str_repeat('s', count($cols)) . 'i', ...$vals);
            $usersOk = $stmt->execute();
            $stmt->close();
        }
    } catch (mysqli_sql_exception $e) {
        if ($e->getCode() === 1062) {
            ob_end_clean();
            $dupField = (strpos($e->getMessage(), 'email') !== false) ? 'email address' : 'phone number';
            echo json_encode(['success' => false, 'message' => "That {$dupField} is already registered to another account."]);
            exit;
        }
        // Some other constraint/DB error - not something the patient can
        // fix by changing their input, so fall through to the generic
        // "something went wrong" message below rather than exposing
        // database internals.
    }

    // ── patient_profiles: upsert (creates the row automatically the first
    // time this patient saves, updates it on every save after that) ──
    $stmt = $conn->prepare("
        INSERT INTO patient_profiles
            (patient_id, blood_type, civil_status, emergency_contact_name, emergency_contact_number)
        VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            blood_type = VALUES(blood_type),
            civil_status = VALUES(civil_status),
            emergency_contact_name = VALUES(emergency_contact_name),
            emergency_contact_number = VALUES(emergency_contact_number)
    ");
    $stmt->bind_param(
        "issss",
        $user_id,
        $blood_type,
        $civil_status,
        $emergency_contact_name,
        $emergency_contact_number
    );
    $profileOk = $stmt->execute();
    $stmt->close();

    if ($usersOk && $profileOk) {
        $stmt = $conn->prepare("SELECT address FROM users WHERE user_id = ?");
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $address = (string) ($stmt->get_result()->fetch_assoc()['address'] ?? '');
        $stmt->close();
        ob_end_clean();
        echo json_encode([
            'success' => true,
            'message' => 'Profile updated successfully.',
            'data' => [
                'first_name'    => htmlspecialchars($first_name),
                'last_name'     => htmlspecialchars($last_name),
                'phone_number'  => htmlspecialchars($phone_number),
                'email'         => htmlspecialchars($email),
                'birthdate'     => htmlspecialchars($birthdate),
                'sex'           => htmlspecialchars($sex),
                'address'       => htmlspecialchars($address),
                'blood_type'               => htmlspecialchars($blood_type),
                'civil_status'             => htmlspecialchars($civil_status),
                'emergency_contact_name'   => htmlspecialchars($emergency_contact_name),
                'emergency_contact_number' => htmlspecialchars($emergency_contact_number),
                'initials'      => strtoupper(substr($first_name, 0, 1) . substr($last_name, 0, 1)),
                'full_name'     => htmlspecialchars(trim(preg_replace('/\s+/', ' ', $first_name . ' ' . $middle_name . ' ' . $last_name))),
            ]
        ]);
    } else {
        ob_end_clean();
        echo json_encode(['success' => false, 'message' => 'Something went wrong while saving. Please try again.']);
    }

    exit;
}

// ─── Normal page load: pull patient's current info ─────────────────────────
$stmt = $conn->prepare("
    SELECT u.first_name, u.middle_name, u.last_name, u.username, u.phone_number, u.email, u.birthdate, u.sex, u.address, u.philhealth_id,
           u.philhealth_status, u.philhealth_doc_type, u.philhealth_submitted_at, u.philhealth_reject_reason, u.philhealth_membership,
           u.address_street, u.address_barangay, u.address_city, u.address_province, u.address_region, u.address_postal_code, u.address_psgc_code,
           pp.blood_type, pp.civil_status, pp.emergency_contact_name, pp.emergency_contact_number
    FROM users u
    LEFT JOIN patient_profiles pp ON pp.patient_id = u.user_id
    WHERE u.user_id = ?
");
$stmt->bind_param("i", $_SESSION['user_id']);
$stmt->execute();
$patient = $stmt->get_result()->fetch_assoc();
$stmt->close();

// Helper: return value for input fields
function val(string $value = null): string
{
    return htmlspecialchars(trim($value ?? ''));
}

// Helper: return value or styled "Not provided" for display spans
function displayVal(string $value = null): string
{
    $v = trim($value ?? '');
    return $v === '' ? '<span class="empty">Not provided</span>' : htmlspecialchars($v);
}

// Member since / last sign-in for the header (2026-10-15, same as the staff profiles).
$metaStmt = $conn->prepare("SELECT u.created_at, (SELECT MAX(logged_at) FROM audit_log WHERE user_id = u.user_id AND action = 'login') AS last_login FROM users u WHERE u.user_id = ?");
$metaStmt->bind_param('i', $_SESSION['user_id']);
$metaStmt->execute();
$accountMeta = $metaStmt->get_result()->fetch_assoc() ?: [];
$metaStmt->close();

// PhilHealth number shown as 12-345678901-2 (saved as 12 digits, 2026-12-08).
$philhealthShown = ph_format($patient['philhealth_id'] ?? '');
$phStatus = (string) ($patient['philhealth_status'] ?? 'not_verified');

// Generate initials for avatar (up to 2 characters)
$initials = strtoupper(
    substr($patient['first_name'], 0, 1) .
        substr($patient['last_name'],  0, 1)
);

// Profile photo (2026-12-05): the current one, a pending change, or the
// reason the last change was rejected.
$ppMe = pp_patient($conn, (int) $_SESSION['user_id']);
$ppHas = $ppMe && $ppMe['profile_photo_path'] && pp_path($ppMe['profile_photo_path']) !== null;
$ppSrc = $ppHas ? 'my-photo.php?v=' . strtotime((string) $ppMe['profile_photo_set_at']) : null;
$ppReq = pp_latest_request($conn, (int) $_SESSION['user_id']);
$ppPending = $ppReq && $ppReq['status'] === 'pending' ? $ppReq : null;
// A rejection is shown until the patient sends another photo.
$ppRejected = $ppReq && $ppReq['status'] === 'rejected' ? $ppReq : null;

// Close my account card: a pending request, what blocks closing now, and
// the last rejection (shown until the patient asks again).
$acPending = ac_pending($conn, (int) $_SESSION['user_id']);
$acBlockers = $acPending ? [] : ac_blockers($conn, (int) $_SESSION['user_id']);
$acLast = $acPending ? null : ac_latest_decided($conn, (int) $_SESSION['user_id']);
$acRejected = ($acLast && $acLast['status'] === 'rejected') ? $acLast : null;
$acOld = $acFlash['old'] ?? [];

// Full name
$full_name = htmlspecialchars(trim(preg_replace('/\s+/', ' ', $patient['first_name'] . ' ' . ($patient['middle_name'] ?? '') . ' ' . $patient['last_name'])));
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>My Profile - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/profile.css?v=<?= @filemtime(__DIR__ . '/../assets/css/profile.css') ?>">
    <link rel="stylesheet" href="../assets/css/philhealth.css?v=<?= @filemtime(__DIR__ . '/../assets/css/philhealth.css') ?>">
    <link rel="stylesheet" href="../assets/css/photo-capture.css?v=<?= @filemtime(__DIR__ . '/../assets/css/photo-capture.css') ?>">
    <link rel="stylesheet" href="../assets/css/address-picker.css">
    <link rel="stylesheet" href="../assets/css/my-account.css?v=<?= @filemtime(__DIR__ . '/../assets/css/my-account.css') ?>">
    <style>
        .profile-address-text {
            margin: 4px 0 0;
            font-size: 15px;
            line-height: 1.5;
        }

        .profile-address-note {
            margin: 10px 0 0;
            font-size: 12.5px;
            color: var(--text-muted, var(--gm-n-600));
            font-weight: 500;
        }

        /* 2026-10-15: empty fields read "Not set"; phone numbers read +63 917 123 4567 */
        .profile-header-meta {
            margin: 6px 0 0;
            font-size: 12.5px;
            color: var(--text-muted, var(--gm-n-600));
        }

        .profile-header-meta b {
            color: var(--text-dark, var(--gm-n-900));
            font-weight: 600;
        }

        .pf-view {
            display: block;
            padding: 10px 2px;
            font-size: 15px;
        }

        .pf-view .empty,
        .profile-input:disabled::placeholder {
            color: var(--gm-n-600);
            font-style: italic;
            opacity: 1;
        }

        .pf-viewing .ig-phone {
            display: none !important;
        }

        body:not(.pf-viewing) .pf-view {
            display: none;
        }

        /* Close my account (2026-12-06) */
        .ac-text {
            margin: 0 0 14px;
            font-size: 14px;
            color: var(--text-dark, var(--gm-n-900));
        }

        .ac-form {
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .ac-select,
        .ac-note-field textarea {
            border: 1px solid var(--gm-n-300);
            border-radius: 9px;
            padding: 0 11px;
            font: inherit;
            font-size: 14px;
            font-weight: 400;
            width: 100%;
            background: var(--gm-white);
        }

        .ac-select {
            height: 40px;
        }

        .ac-note-field textarea {
            padding: 9px 11px;
            resize: vertical;
            min-height: 70px;
        }

        .ac-select:focus,
        .ac-note-field textarea:focus {
            outline: none;
            border-color: var(--teal);
            box-shadow: 0 0 0 3px rgb(var(--gm-primary-rgb) / .12);
        }

        .ac-btn-danger,
        .ac-btn-secondary {
            align-self: flex-start;
            border-radius: 9px;
            padding: 10px 18px;
            font-weight: 600;
            cursor: pointer;
        }

        .ac-btn-danger {
            background: var(--gm-white);
            color: var(--gm-red-700);
            border: 1px solid var(--gm-red-200);
        }

        .ac-btn-danger:hover {
            background: var(--gm-red-50);
        }

        .ac-btn-secondary {
            background: var(--gm-white);
            color: var(--gm-n-800);
            border: 1px solid var(--gm-n-300);
        }

        .ac-btn-secondary:hover {
            background: var(--gm-n-50);
        }

        .ac-pending,
        .ac-blocked,
        .ac-note-box {
            border-radius: 11px;
            padding: 12px 14px;
            font-size: 13.5px;
            line-height: 1.5;
            margin: 0 0 14px;
        }

        .ac-pending {
            background: var(--gm-amber-50);
            border: 1px solid var(--gm-amber-200);
            color: var(--gm-amber-900);
        }

        .ac-pending p {
            margin: 0 0 10px;
        }

        .ac-blocked {
            background: var(--gm-n-50);
            border: 1px solid var(--gm-n-200);
            color: var(--gm-n-800);
        }

        .ac-blocked p,
        .ac-blocked ul {
            margin: 0;
        }

        .ac-blocked ul {
            padding-left: 18px;
            margin-top: 6px;
        }

        .ac-note-box {
            background: var(--gm-red-50);
            border: 1px solid var(--gm-red-200);
            color: var(--gm-red-700);
        }

        @media (max-width: 640px) {
            .ac-card .ma-g2 {
                grid-template-columns: 1fr;
            }
        }
        /* Profile photo (2026-12-05) */
        .profile-avatar.has-photo { padding: 0; overflow: hidden; background: var(--gm-sage-50); }
        .profile-avatar.has-photo img { width: 100%; height: 100%; object-fit: cover; display: block; }
        .pp-grid { display: grid; grid-template-columns: 180px minmax(0, 1fr); gap: 22px; align-items: start; margin-top: 6px; }
        .pp-photo { width: 180px; aspect-ratio: 1; border-radius: 50%; overflow: hidden; border: 3px solid var(--gm-n-200); background: var(--gm-sage-50); }
        .pp-photo img { width: 100%; height: 100%; object-fit: cover; display: block; }
        .pp-photo-none { border-style: dashed; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 4px; color: var(--text-muted, var(--gm-n-600)); font-size: 13px; }
        .pp-photo-none b { font-size: 40px; color: var(--gm-primary-700); }
        .pp-ok, .pp-none, .pp-rejected, .pp-pending { border-radius: 12px; padding: 10px 12px; font-size: 13.5px; line-height: 1.5; }
        .pp-ok { background: var(--gm-sage-50); color: var(--gm-primary-700); font-weight: 600; }
        .pp-none { background: var(--gm-n-75); color: var(--gm-n-700); }
        .pp-rejected { background: var(--gm-red-50); color: var(--gm-red-700); }
        .pp-pending { display: flex; gap: 12px; align-items: flex-start; background: var(--gm-amber-50); color: var(--gm-amber-700); }
        .pp-mini { width: 56px; height: 56px; flex: none; border-radius: 50%; overflow: hidden; background: var(--gm-sage-50); }
        .pp-mini img { width: 100%; height: 100%; object-fit: cover; display: block; }
        .pp-cancel { margin-top: 8px; }
        .pp-form { margin-top: 12px; }
        .pp-pick { display: flex; flex-wrap: wrap; gap: 8px; }
        .pp-btn { display: inline-flex; align-items: center; justify-content: center; padding: 9px 16px; border-radius: 9px; font: inherit; font-size: 14px; font-weight: 600; cursor: pointer; width: auto; }
        .pp-btn[disabled] { opacity: .5; cursor: not-allowed; }
        .pp-input { position: absolute; width: 1px; height: 1px; opacity: 0; overflow: hidden; clip: rect(0 0 0 0); }
        .pp-input:focus-visible + label { outline: 2px solid var(--gm-primary-700); outline-offset: 2px; }
        .pp-chosen { display: flex; gap: 12px; align-items: center; margin-top: 10px; font-size: 13.5px; }
        .pp-chosen[hidden] { display: none; }
        .pp-cam-msg { margin: 8px 0 0; font-size: 14px; /* was 13px - body text min 14px (WCAG, 2026-12-06) */ color: var(--gm-red-700); }
        .pp-cam-msg[hidden] { display: none; }
        .pp-chosen .bad { color: var(--gm-red-700); }
        .pp-rules, .pp-who { margin: 10px 0; padding-left: 18px; font-size: 13px; color: var(--text-muted, var(--gm-n-600)); }
        .pp-rules li, .pp-who li { margin: 3px 0; }
        .pp-consent { display: flex; gap: 8px; align-items: flex-start; font-size: 13.5px; margin: 8px 0 12px; }
        .pp-consent input { margin-top: 3px; }
        @media (max-width: 700px) {
            .pp-grid { grid-template-columns: 1fr; }
            .pp-photo { width: 150px; margin: 0 auto; }
        }
    </style>
</head>

<body>
    <div class="app-layout">
        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content">

            <div class="page-header">
                <h1 class="page-title">My Profile</h1>
                <p class="page-subtitle">Your personal information on record.</p>
            </div>

            <!-- Toast notification for save feedback -->
            <div id="profileToast" class="profile-toast" role="status" aria-live="polite"></div>

            <div class="profile-wrapper">

                <!-- ── Header Card ────────────────────────────────────────── -->
                <div class="profile-card profile-header-card">
                    <div class="profile-avatar<?= $ppSrc ? ' has-photo' : '' ?>" id="profileAvatar" aria-hidden="true">
                        <?php if ($ppSrc): ?><img src="<?= htmlspecialchars($ppSrc) ?>" alt="Photo of <?= $full_name ?>"><?php else: ?><?= htmlspecialchars($initials) ?><?php endif; ?>
                    </div>
                    <div class="profile-header-info">
                        <p class="profile-header-name" id="profileFullName"><?= $full_name ?></p>
                        <p class="profile-header-role">Patient</p>
                        <p class="profile-header-location" id="profileHeaderAddress">
                            <?= displayVal($patient['address']) ?>
                        </p>
                        <p class="profile-header-meta">
                            Member since <b><?= htmlspecialchars(!empty($accountMeta['created_at']) ? date('F Y', strtotime($accountMeta['created_at'])) : '—') ?></b>
                            &middot; Last sign-in <b><?= htmlspecialchars(my_account_when($accountMeta['last_login'] ?? null)) ?></b>
                        </p>
                    </div>
                </div>

                <!-- ── Profile Photo Card (2026-12-05) ───────────────────────
                     Changing the photo needs front desk review; the current
                     photo stays until it is approved. -->
                <div class="profile-card profile-section-card" id="photo">
                    <div class="profile-section-header">
                        <h2 class="profile-section-title">Profile Photo</h2>
                    </div>
                    <?php if ($ppFlash): ?>
                        <div class="ma-flash <?= $ppFlash['type'] === 'error' ? 'is-error' : '' ?>" role="status"><?= htmlspecialchars($ppFlash['message']) ?></div>
                    <?php endif; ?>
                    <div class="pp-grid">
                        <div class="pp-current">
                            <div class="pp-photo<?= $ppSrc ? '' : ' pp-photo-none' ?>">
                                <?php if ($ppSrc): ?>
                                    <img src="<?= htmlspecialchars($ppSrc) ?>" alt="Photo of <?= $full_name ?> (your current profile photo)">
                                <?php else: ?>
                                    <b><?= htmlspecialchars($initials) ?></b><span>No photo yet</span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="pp-info">
                            <?php if ($ppPending): ?>
                                <div class="pp-pending">
                                    <div class="pp-mini"><img src="my-photo.php?pending=1&amp;v=<?= (int) $ppPending['request_id'] ?>" alt="Your new photo (waiting for review)"></div>
                                    <div>
                                        <b>New photo waiting for review.</b><br>
                                        Sent <?= htmlspecialchars(date('M j, Y g:i A', strtotime($ppPending['requested_at']))) ?>. Your current photo stays until the front desk approves it, usually at your next visit.
                                        <form method="POST" action="profile-photo-actions.php" class="pp-cancel">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="cancel">
                                            <button type="submit" class="btn-secondary pp-btn">Cancel request</button>
                                        </form>
                                    </div>
                                </div>
                            <?php else: ?>
                                <?php if ($ppRejected): ?>
                                    <div class="pp-rejected" role="status">Your new photo was not approved: &ldquo;<?= htmlspecialchars((string) $ppRejected['reject_reason']) ?>&rdquo;. Please send a photo that follows the rules below. Your current photo is unchanged.</div>
                                <?php elseif ($ppSrc): ?>
                                    <div class="pp-ok">Your photo is verified<?= $ppMe['profile_photo_set_at'] ? ' (since ' . htmlspecialchars(date('M j, Y', strtotime($ppMe['profile_photo_set_at']))) . ')' : '' ?>. Doctors and staff see it on your record.</div>
                                <?php else: ?>
                                    <div class="pp-none">You don&rsquo;t have a profile photo yet. Add one so doctors and staff can recognise you; the front desk checks it first.</div>
                                <?php endif; ?>
                                <form method="POST" action="profile-photo-actions.php" enctype="multipart/form-data" class="pp-form" id="ppForm">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="request">
                                    <div class="pp-pick">
                                        <button type="button" class="pp-btn btn-tint" id="ppTake"><?= $ppSrc ? 'Change photo' : 'Take photo' ?></button>
                                        <!-- Fallback when the browser has no camera API: opens the phone camera. -->
                                        <input type="file" id="ppCamera" name="photo_camera" class="pp-input" accept="image/jpeg,image/png" capture="user" tabindex="-1" aria-hidden="true">
                                        <input type="file" id="ppFile" name="photo" class="pp-input" accept="image/jpeg,image/png">
                                        <label for="ppFile" class="btn-secondary pp-btn">Upload a file</label>
                                    </div>
                                    <p class="pp-cam-msg" id="ppCamMsg" role="status" hidden></p>
                                    <div class="pp-chosen" id="ppChosen" hidden>
                                        <div class="pp-mini"><img id="ppPreview" alt="The photo you chose"></div>
                                        <span id="ppChosenText"></span>
                                    </div>
                                    <ul class="pp-rules">
                                        <?php foreach (PP_RULES as $rule): ?><li><?= htmlspecialchars($rule) ?></li><?php endforeach; ?>
                                    </ul>
                                    <label class="pp-consent"><input type="checkbox" name="photo_consent" value="1" required> <span>I agree. <?= htmlspecialchars(PP_CONSENT_TEXT) ?></span></label>
                                    <button type="submit" class="btn-primary pp-btn" id="ppSend" disabled>Send for review</button>
                                </form>
                            <?php endif; ?>
                            <ul class="pp-who">
                                <li>Only you (with front desk review) or the front desk, with you there in person, can change this photo.</li>
                                <li>Doctors and the admin can see it when they open your record, but can't change it.</li>
                            </ul>
                        </div>
                    </div>
                </div>

                <!-- ── Personal Information Card (editable form) ─────────── -->
                <form id="profileForm" class="profile-card profile-section-card" autocomplete="off">
                    <?= csrf_field() ?>

                    <div class="profile-section-header">
                        <h2 class="profile-section-title">Personal Information</h2>
                        <div class="profile-actions">
                            <button type="button" id="editBtn" class="btn btn-edit">
                                Edit Profile
                            </button>
                            <button type="submit" id="saveBtn" class="btn btn-save" hidden>
                                Save Changes
                            </button>
                            <button type="button" id="cancelBtn" class="btn btn-cancel" hidden>
                                Cancel
                            </button>
                        </div>
                    </div>

                    <div class="profile-info-grid">

                        <div class="profile-info-item">
                            <label class="profile-info-label" for="first_name">First Name</label>
                            <input
                                type="text"
                                id="first_name"
                                required data-ff-rule="name" data-ff-label="First name"
                                name="first_name"
                                class="profile-input"
                                value="<?= val($patient['first_name']) ?>"
                                disabled>
                        </div>

                        <div class="profile-info-item">
                            <label class="profile-info-label" for="middle_name">Middle Name <span style="font-weight:400;color:var(--text-muted);">(optional)</span></label>
                            <input
                                type="text"
                                id="middle_name"
                                data-ff-rule="name" data-ff-label="Middle name"
                                name="middle_name"
                                class="profile-input"
                                maxlength="50"
                                value="<?= val($patient['middle_name']) ?>"
                                disabled>
                        </div>

                        <div class="profile-info-item">
                            <label class="profile-info-label" for="last_name">Last Name</label>
                            <input
                                type="text"
                                id="last_name"
                                required data-ff-rule="name" data-ff-label="Last name"
                                name="last_name"
                                class="profile-input"
                                value="<?= val($patient['last_name']) ?>"
                                disabled>
                        </div>

                        <div class="profile-info-item">
                            <label class="profile-info-label" for="birthdate">Date of Birth</label>
                            <input
                                type="date"
                                id="birthdate"
                                name="birthdate"
                                max="<?= family_adult_max_birthdate() ?>"
                                class="profile-input"
                                value="<?= val($patient['birthdate']) ?>"
                                disabled>
                        </div>

                        <!-- Username (2026-09-27): shown, never edited here - no
                             name attribute (never submitted) and not in
                             profile.js's editableFields, so it stays locked.
                             Changing it is an admin task. -->
                        <div class="profile-info-item">
                            <label class="profile-info-label" for="username_display">Username</label>
                            <input
                                type="text"
                                id="username_display"
                                class="profile-input"
                                value="<?= val($patient['username']) ?>"
                                readonly
                                disabled
                                title="You sign in with your username or email. Ask the hospital to change it.">
                        </div>

                        <!-- Email (locked 2026-10-16): same as Username above - no name
                             attribute, never in profile.js's editable list. -->
                        <div class="profile-info-item">
                            <label class="profile-info-label" for="email_display">Email Address</label>
                            <input
                                type="email"
                                id="email_display"
                                class="profile-input"
                                value="<?= val($patient['email']) ?>"
                                readonly
                                disabled
                                title="Your email was verified when you signed up, and you sign in with it. Ask the hospital to change it.">
                            <span class="pf-lock-note">Verified at sign-up &middot; ask the hospital to change it</span>
                        </div>

                        <div class="profile-info-item">
                            <label class="profile-info-label" for="phone_number">Phone Number</label>
                            <input
                                type="text"
                                id="phone_number"
                                required data-ff-rule="mobile"
                                name="phone_number"
                                class="profile-input"
                                value="<?= val($patient['phone_number']) ?>"
                                disabled>
                            <span class="pf-view" data-for="phone_number"><?= $patient['phone_number'] ? htmlspecialchars(phone_display($patient['phone_number'])) : '<span class="empty">Not set</span>' ?></span>
                        </div>

                        <div class="profile-info-item">
                            <label class="profile-info-label" for="sex">Sex</label>
                            <select id="sex" name="sex" class="profile-input" required disabled>
                                <option value="" <?= val($patient['sex']) === '' ? 'selected' : '' ?> disabled>Select</option>
                                <option value="male" <?= val($patient['sex']) === 'male' ? 'selected' : '' ?>>Male</option>
                                <option value="female" <?= val($patient['sex']) === 'female' ? 'selected' : '' ?>>Female</option>
                            </select>
                        </div>

                        <!-- PhilHealth (2026-12-08): shown here, changed in its own card below. -->
                        <div class="profile-info-item">
                            <span class="profile-info-label">PhilHealth number</span>
                            <div class="profile-ph-value">
                                <span class="ph-pin"><?= $philhealthShown !== '' ? htmlspecialchars($philhealthShown) : '<span class="empty">Not provided</span>' ?></span>
                                <?= ph_badge($phStatus) ?>
                                <a href="#philhealth" class="profile-ph-link">Change</a>
                            </div>
                        </div>

                    </div>
                </form>

                <!-- ── PhilHealth (2026-12-08, includes/philhealth.php) ─────
                     A new number needs a new PhilHealth ID card (front + back)
                     or MDR (one page); it is "pending verification" until the
                     front desk checks it (ID Verification > PhilHealth changes).
                     The uploads stay off until the number has 12 digits. -->
                <div class="profile-card profile-section-card" id="philhealth">
                    <div class="profile-section-header">
                        <h2 class="profile-section-title">PhilHealth</h2>
                    </div>
                    <?php if ($phFlash): ?>
                        <div class="ma-flash <?= $phFlash['type'] === 'error' ? 'is-error' : '' ?>" role="status"><?= htmlspecialchars($phFlash['message']) ?></div>
                    <?php endif; ?>
                    <div class="profile-ph-current">
                        <span class="ph-pin profile-ph-big"><?= $philhealthShown !== '' ? htmlspecialchars($philhealthShown) : 'No number on file' ?></span>
                        <?= ph_badge($phStatus) ?>
                    </div>
                    <?php if ($phStatus === 'pending' && $patient['philhealth_submitted_at']): ?>
                        <p class="profile-ph-note">Sent <?= htmlspecialchars(date('M j, Y g:i A', strtotime($patient['philhealth_submitted_at']))) ?> with your <?= $patient['philhealth_doc_type'] === 'mdr' ? 'MDR' : 'PhilHealth ID card' ?>. The front desk will check it, usually at your next visit.</p>
                    <?php elseif ($phStatus === 'verified'): ?>
                        <p class="profile-ph-note">Checked by the front desk against your PhilHealth card or MDR.</p>
                    <?php elseif ($patient['philhealth_reject_reason']): ?>
                        <div class="pp-rejected" role="status">The front desk couldn&rsquo;t verify your PhilHealth number: &ldquo;<?= htmlspecialchars($patient['philhealth_reject_reason']) ?>&rdquo;. Please send it again with a clear card or MDR.</div>
                    <?php elseif ($philhealthShown !== ''): ?>
                        <p class="profile-ph-note">Not verified yet. Bring your PhilHealth card or MDR on your next visit, or send it below.</p>
                    <?php endif; ?>
                    <?php if ($philhealthShown === ''):
                        // PhilHealth answer (2026-12-20): no number on file - which one fits?
                        // Saved by philhealth-actions.php (action=membership).
                        $phAns = ph_membership($patient); ?>
                        <form method="POST" action="philhealth-actions.php" class="profile-ph-answer">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="membership">
                            <fieldset>
                                <legend class="profile-info-label">Which one fits you?<?= $phAns === null ? ' <span class="req">*</span>' : '' ?></legend>
                                <?php if ($phAns === null): ?><p class="profile-ph-note">You haven't answered yet. It helps the hospital know what to prepare for your visit.</p><?php endif; ?>
                                <?php foreach (['member_no_pin', 'not_member'] as $k): ?>
                                    <label class="profile-ph-opt"><input type="radio" name="ph_membership" value="<?= $k ?>" <?= $phAns === $k ? 'checked' : '' ?> required> <?= htmlspecialchars(PH_MEMBERSHIP_SELF[$k]) ?></label>
                                <?php endforeach; ?>
                            </fieldset>
                            <p class="profile-ph-hint">Bring on your visit: <?= htmlspecialchars(ph_bring_text($phAns)) ?>.</p>
                            <button type="submit" class="btn-secondary pp-btn">Save answer</button>
                        </form>
                    <?php endif; ?>
                    <details class="profile-ph-change" <?= $phFlash && $phFlash['type'] === 'error' ? 'open' : '' ?>>
                        <summary class="btn-secondary pp-btn"><?= $philhealthShown !== '' ? 'Change PhilHealth number' : 'Add your PhilHealth number' ?></summary>
                        <form method="POST" action="philhealth-actions.php" enctype="multipart/form-data" class="profile-ph-form" id="phForm">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="change">
                            <label class="profile-info-label" for="ph_new">PhilHealth number (PIN) <span class="req">*</span></label>
                            <input type="text" id="ph_new" name="philhealth_id" class="profile-input num" placeholder="12-345678901-2" maxlength="14" inputmode="numeric" autocomplete="off" required>
                            <small class="profile-ph-hint">12 digits, exactly as printed on your card or MDR.</small>
                            <fieldset class="profile-ph-docs" id="phDocs">
                                <legend class="profile-info-label">Upload your PhilHealth ID card (front and back) <b>or</b> your MDR (Member Data Record) <span class="req">*</span></legend>
                                <p class="profile-ph-gate" id="phGate">Enter your 12-digit PhilHealth number first.</p>
                                <?php foreach (PH_DOC_TYPES as $phKey => $phLabel): ?>
                                    <label class="profile-ph-opt"><input type="radio" name="ph_doc_type" value="<?= $phKey ?>" required> <?= htmlspecialchars($phLabel) ?></label>
                                <?php endforeach; ?>
                                <div data-ph-for="card" hidden>
                                    <label class="profile-info-label" for="ph_front">Card &mdash; front <span class="req">*</span></label>
                                    <input type="file" id="ph_front" name="ph_front" accept="image/jpeg,image/png,application/pdf">
                                    <label class="profile-info-label" for="ph_back">Card &mdash; back <span class="req">*</span></label>
                                    <input type="file" id="ph_back" name="ph_back" accept="image/jpeg,image/png,application/pdf">
                                </div>
                                <div data-ph-for="mdr" hidden>
                                    <label class="profile-info-label" for="ph_mdr">MDR &mdash; the page with your number <span class="req">*</span></label>
                                    <input type="file" id="ph_mdr" name="ph_mdr" accept="image/jpeg,image/png,application/pdf">
                                </div>
                                <small class="profile-ph-hint">JPG, PNG or PDF, up to 5 MB, the whole document readable.</small>
                            </fieldset>
                            <p class="profile-ph-hint">Your number shows as &ldquo;Pending verification&rdquo; until the front desk checks it.</p>
                            <button type="submit" class="btn-primary pp-btn">Send for verification</button>
                        </form>
                    </details>
                </div>

                <!-- ── Address Card (editable, tied to same form via JS) ──── -->
                <!-- Address (2026-09-30): the full address while viewing; the
                     PSGC picker (same as Create Account) while editing, opened
                     on the saved address. Fields belong to profileForm. -->
                <div class="profile-card profile-section-card">
                    <h2 class="profile-section-title">Address</h2>
                    <div class="profile-info-item" id="addressDisplay">
                        <span class="profile-info-label">Full Address</span>
                        <p class="profile-address-text" id="addressDisplayText"><?= $patient['address'] ? htmlspecialchars($patient['address']) : '<span class="empty">Not provided</span>' ?></p>
                    </div>
                    <div id="addressEditor" hidden>
                        <?php render_address_picker([
                            'street' => $patient['address_street'] ?? '',
                            'barangay' => $patient['address_barangay'] ?? '',
                            'city' => $patient['address_city'] ?? '',
                            'province' => $patient['address_province'] ?? '',
                            'region' => $patient['address_region'] ?? '',
                            'postal_code' => $patient['address_postal_code'] ?? '',
                            'psgc_code' => $patient['address_psgc_code'] ?? '',
                        ], ['form' => 'profileForm', 'defaults' => empty($patient['address_region']), 'finder' => 'full']); ?>
                        <?php if ($patient['address'] && empty($patient['address_region'])): ?>
                            <p class="profile-address-note">Your current address (<?= htmlspecialchars($patient['address']) ?>) was typed before addresses were picked from a list. Leave this as it is to keep it, or choose your address above to update it.</p>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- ── Medical & Emergency Information Card (editable, tied to same form) ── -->
                <div class="profile-card profile-section-card">
                    <h2 class="profile-section-title">Medical &amp; Emergency Information</h2>
                    <div class="profile-info-grid">

                        <div class="profile-info-item">
                            <label class="profile-info-label" for="blood_type">Blood Type</label>
                            <select id="blood_type" name="blood_type" form="profileForm" class="profile-input" disabled>
                                <option value="" <?= val($patient['blood_type']) === '' ? 'selected' : '' ?>>Select</option>
                                <?php foreach (['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-', 'Unknown'] as $bt): ?>
                                    <option value="<?= $bt ?>" <?= val($patient['blood_type']) === $bt ? 'selected' : '' ?>><?= $bt ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="profile-info-item">
                            <label class="profile-info-label" for="civil_status">Civil Status</label>
                            <select id="civil_status" name="civil_status" form="profileForm" class="profile-input" disabled>
                                <option value="" <?= val($patient['civil_status']) === '' ? 'selected' : '' ?>>Select</option>
                                <?php foreach (['Single', 'Married', 'Widowed', 'Divorced', 'Separated'] as $cs): ?>
                                    <option value="<?= $cs ?>" <?= val($patient['civil_status']) === $cs ? 'selected' : '' ?>><?= $cs ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="profile-info-item">
                            <label class="profile-info-label" for="emergency_contact_name">Emergency Contact Name</label>
                            <input
                                type="text"
                                id="emergency_contact_name"
                                data-ff-rule="name" data-ff-label="Emergency contact name" data-ff-max="100"
                                name="emergency_contact_name"
                                form="profileForm"
                                class="profile-input"
                                value="<?= val($patient['emergency_contact_name']) ?>"
                                disabled>
                        </div>

                        <div class="profile-info-item">
                            <label class="profile-info-label" for="emergency_contact_number">Emergency Contact Number</label>
                            <input
                                type="text"
                                id="emergency_contact_number"
                                data-ff-rule="mobile" data-ff-msg="Enter a valid emergency contact mobile number: +63 then 10 digits starting with 9 (e.g. +63 917 123 4567)."
                                name="emergency_contact_number"
                                form="profileForm"
                                class="profile-input"
                                value="<?= val($patient['emergency_contact_number']) ?>"
                                disabled>
                            <span class="pf-view" data-for="emergency_contact_number"><?= $patient['emergency_contact_number'] ? htmlspecialchars(phone_display($patient['emergency_contact_number'])) : '<span class="empty">Not set</span>' ?></span>
                        </div>

                    </div>
                </div>

                <!-- ── Password + account activity (2026-10-15) ───────────── -->
                <div class="profile-card profile-section-card" id="ma-password">
                    <div class="profile-section-header">
                        <h2 class="profile-section-title">Change Password</h2>
                    </div>
                    <?php if ($maFlash): ?>
                        <div class="ma-flash <?= $maFlash['type'] === 'error' ? 'is-error' : '' ?>"><?= htmlspecialchars($maFlash['message']) ?></div>
                    <?php endif; ?>
                    <form method="POST" action="profile.php#ma-password" class="ma-pw ma-pw-patient" autocomplete="off">
                        <?= csrf_field() ?>
                        <input type="hidden" name="ma_action" value="change_password">
                        <?php my_account_field_errors_script(); ?>
                        <div class="ma-g2">
                            <label class="ma-f">Current password<input type="password" name="current_password" autocomplete="new-password" readonly data-ma-noautofill required></label>
                            <span></span>
                            <label class="ma-f">New password<input type="password" name="new_password" id="maNewPw" data-ma-noautofill data-ff-rule="password" autocomplete="new-password" required></label>
                            <label class="ma-f">Re-enter new password<input type="password" name="confirm_password" autocomplete="new-password" required></label>
                        </div>
                        <ul class="ma-rules" id="maRules">
                            <li data-rule="len">8 or more characters</li>
                            <li data-rule="upper">An uppercase letter</li>
                            <li data-rule="num">A number</li>
                            <li data-rule="sym">A special character (@, #, !)</li>
                        </ul>
                        <button type="submit" class="btn btn-save ma-pw-btn">Update password</button>
                    </form>
                </div>

                <div class="profile-card profile-section-card">
                    <div class="profile-section-header">
                        <h2 class="profile-section-title">Recent Account Activity</h2>
                    </div>
                    <?php $maRows = my_account_activity($conn, (int) $_SESSION['user_id']); ?>
                    <?php if (!$maRows): ?>
                        <p class="ma-muted">Nothing recorded yet.</p>
                    <?php else: ?>
                        <ul class="ma-act">
                            <?php foreach ($maRows as $r): [$label, $kind] = MA_ACTIVITY[$r['action']] ?? [ucfirst(str_replace('_', ' ', $r['action'])), 'in']; ?>
                                <li><i class="ma-i-<?= $kind ?>" aria-hidden="true"><?= ['in' => '↪', 'key' => '🔑', 'edit' => '✎'][$kind] ?></i>
                                    <div><?= htmlspecialchars($label) ?><small><?= htmlspecialchars(my_account_when($r['logged_at'])) ?></small></div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>

                <!-- ── Close my account (2026-12-06) ───────────────────── -->
                <div class="profile-card profile-section-card ac-card" id="close-account">
                    <div class="profile-section-header">
                        <h2 class="profile-section-title">Close my account</h2>
                    </div>
                    <?php if ($acFlash): ?>
                        <div class="ma-flash <?= $acFlash['type'] === 'error' ? 'is-error' : '' ?>" role="<?= $acFlash['type'] === 'error' ? 'alert' : 'status' ?>"><?= htmlspecialchars($acFlash['message']) ?></div>
                    <?php endif; ?>
                    <p class="ac-text">Your login will be closed. Your medical records stay with the hospital as the law requires.</p>

                    <?php if ($acPending): ?>
                        <div class="ac-pending">
                            <p><strong>Request sent on <?= htmlspecialchars(date('F j, Y', strtotime($acPending['requested_at']))) ?>.</strong>
                                Reason: <?= htmlspecialchars(AC_REASONS[$acPending['reason']] ?? $acPending['reason']) ?>.
                                An administrator will review it, and you will get an email with the result.</p>
                            <form method="POST" action="profile.php#close-account">
                                <?= csrf_field() ?>
                                <input type="hidden" name="closure_action" value="cancel">
                                <button type="submit" class="btn ac-btn-secondary">Cancel request</button>
                            </form>
                        </div>
                    <?php else: ?>
                        <?php if ($acRejected): ?>
                            <p class="ac-note-box">Your request of <?= htmlspecialchars(date('F j, Y', strtotime($acRejected['requested_at']))) ?> was not approved<?= $acRejected['review_note'] ? ': ' . htmlspecialchars($acRejected['review_note']) : '.' ?></p>
                        <?php endif; ?>
                        <?php if ($acBlockers): ?>
                            <div class="ac-blocked" role="note">
                                <p><strong>You can't close your account right now.</strong></p>
                                <ul>
                                    <?php foreach ($acBlockers as $b): ?><li><?= htmlspecialchars($b) ?></li><?php endforeach; ?>
                                </ul>
                            </div>
                        <?php else: ?>
                            <form method="POST" action="profile.php#close-account" class="ac-form" autocomplete="off">
                                <?= csrf_field() ?>
                                <input type="hidden" name="closure_action" value="request">
                                <?php if (($acOld['field'] ?? '') === 'password'): ?><script>window.formFieldErrors = Object.assign(window.formFieldErrors || {}, <?= json_encode(['closure_password' => (string) ($acFlash['message'] ?? 'The password is not correct.')], JSON_HEX_TAG | JSON_HEX_AMP) ?>);</script><?php endif; ?>
                                <div class="ma-g2">
                                    <label class="ma-f">Reason
                                        <select name="closure_reason" class="ac-select" required>
                                            <option value="" disabled <?= empty($acOld['reason']) ? 'selected' : '' ?>>Choose a reason…</option>
                                            <?php foreach (AC_REASONS as $rk => $rl): ?>
                                                <option value="<?= htmlspecialchars($rk) ?>" <?= ($acOld['reason'] ?? '') === $rk ? 'selected' : '' ?>><?= htmlspecialchars($rl) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </label>
                                    <label class="ma-f">Your password
                                        <input type="password" name="closure_password" autocomplete="current-password" required <?= ($acOld['field'] ?? '') === 'password' ? 'class="is-invalid" aria-invalid="true" autofocus' : '' ?>>
                                    </label>
                                </div>
                                <label class="ma-f ac-note-field"><span>Note <em>(optional)</em></span>
                                    <textarea name="closure_note" rows="3" maxlength="<?= AC_NOTE_MAX ?>" placeholder="Anything you want the hospital to know"><?= htmlspecialchars($acOld['note'] ?? '') ?></textarea>
                                </label>
                                <button type="submit" class="btn ac-btn-danger">Send request</button>
                            </form>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>

            </div><!-- /.profile-wrapper -->
        </main>
    </div>

    <script src="../assets/js/address-picker.js"></script>
    <script src="../assets/js/location-finder.js"></script>
    <script src="../assets/js/input-guard.js"></script>
    <script src="../assets/js/profile.js?v=<?= @filemtime(__DIR__ . '/../assets/js/profile.js') ?>"></script>
    <script>
        // PhilHealth card (2026-12-08): the uploads stay off until the number
        // has 12 digits; "card" needs front + back, "MDR" one page.
        (function() {
            const num = document.getElementById('ph_new');
            const docs = document.getElementById('phDocs');
            if (!num || !docs) return;
            const gate = document.getElementById('phGate');

            function sync() {
                const open = /^\d{12}$/.test(num.value.replace(/[\s-]/g, '')) && /^[\d\s-]+$/.test(num.value);
                docs.disabled = !open;
                docs.classList.toggle('is-locked', !open);
                gate.hidden = open;
                const picked = docs.querySelector('input[name="ph_doc_type"]:checked');
                docs.querySelectorAll('[data-ph-for]').forEach(function(g) {
                    const on = !!picked && g.dataset.phFor === picked.value;
                    g.hidden = !on;
                    g.querySelectorAll('input[type=file]').forEach(function(f) {
                        f.disabled = !on || !open;
                        f.required = on && open;
                    });
                });
            }
            num.addEventListener('input', sync);
            docs.addEventListener('change', sync);
            sync();
        })();
    </script>
    <script src="../assets/js/my-account.js"></script>
    <script src="../assets/js/photo-capture.js?v=<?= @filemtime(__DIR__ . '/../assets/js/photo-capture.js') ?>"></script>
    <script src="../assets/js/password-eye.js?v=<?= @filemtime(__DIR__ . '/../assets/js/password-eye.js') ?>"></script>
    <script>
        // View mode (2026-10-15): empty fields read "Not set" instead of blank
        // or "Select", and phone numbers show as +63 917 123 4567. Edit mode
        // puts the normal hints back. Follows profile.js's own edit state
        // (the form gets .profile-form--editing).
        (function() {
            var form = document.getElementById('profileForm');
            if (!form) return;
            var fields = Array.prototype.slice.call(document.querySelectorAll('.profile-input'));
            fields.forEach(function(f) {
                if (f.tagName === 'INPUT') f.dataset.editPh = f.getAttribute('placeholder') || '';
                if (f.tagName === 'SELECT' && f.options.length && f.options[0].value === '') f.dataset.editPh = f.options[0].text;
            });

            function sync() {
                var editing = form.classList.contains('profile-form--editing');
                document.body.classList.toggle('pf-viewing', !editing);
                fields.forEach(function(f) {
                    if (f.tagName === 'INPUT' && f.type !== 'date') f.setAttribute('placeholder', editing ? f.dataset.editPh : 'Not set');
                    if (f.tagName === 'SELECT' && f.dataset.editPh !== undefined) f.options[0].text = editing ? f.dataset.editPh : 'Not set';
                });
                document.querySelectorAll('.pf-view').forEach(function(v) {
                    var i = document.getElementById(v.dataset.for);
                    if (editing || !i) return;
                    var d = (i.value || '').replace(/\D/g, '').slice(-10);
                    v.innerHTML = d.length === 10 ? '+63 ' + d.slice(0, 3) + ' ' + d.slice(3, 6) + ' ' + d.slice(6) : '<span class="empty">Not set</span>';
                });
            }
            new MutationObserver(sync).observe(form, {
                attributes: true,
                attributeFilter: ['class']
            });
            sync();
        })();
    </script>
    <script>
        // Profile photo picker (2026-12-05): one preview for the camera and
        // file buttons; picking one clears the other. Every photo is
        // quality-checked (PhotoCapture.checkFile: too small / too dark / too
        // bright / blurry); a rejected one is shown with its reason, is NOT
        // sent, and the button reads "Retake photo". "Send for review" stays
        // off until a photo passes. The server checks it again.
        (function() {
            const form = document.getElementById('ppForm');
            if (!form) return;
            const cam = document.getElementById('ppCamera');
            const file = document.getElementById('ppFile');
            const box = document.getElementById('ppChosen');
            const img = document.getElementById('ppPreview');
            const text = document.getElementById('ppChosenText');
            const send = document.getElementById('ppSend');
            const take = document.getElementById('ppTake');
            const camMsg = document.getElementById('ppCamMsg');
            const takeLabel = take.textContent;
            let url = null;
            let seq = 0;

            // state: none | checking | ok | bad
            function render(state, message) {
                box.hidden = state === 'none';
                img.parentNode.hidden = !url;
                text.textContent = message || '';
                text.className = state === 'bad' ? 'bad' : '';
                send.disabled = state !== 'ok';
                take.textContent = state === 'bad' ? 'Retake photo' : takeLabel;
            }

            function show() {
                const f = (cam.files && cam.files[0]) || (file.files && file.files[0]) || null;
                const my = ++seq;
                if (url) URL.revokeObjectURL(url);
                url = null;
                if (f) camMsg.hidden = true;
                if (!f) return render('none');
                let problem = '';
                if (['image/jpeg', 'image/png'].indexOf(f.type) === -1) problem = 'Must be a JPG or PNG picture.';
                else if (f.size > <?= PP_MAX_BYTES ?>) problem = 'Too large - up to 5 MB.';
                if (problem) {
                    cam.value = '';
                    file.value = '';
                    return render('bad', problem);
                }
                url = URL.createObjectURL(f);
                img.src = url;
                render('checking', 'Checking your photo…');
                window.PhotoCapture.checkFile(f).then(function(res) {
                    if (my !== seq) return; // a newer photo came in
                    if (res.ok) return render('ok', 'Ready to send. It will be cropped to a square.');
                    // Shown with its reason, but not sent.
                    cam.value = '';
                    file.value = '';
                    render('bad', res.message);
                });
            }
            cam.addEventListener('change', function() {
                if (cam.files.length) file.value = '';
                show();
            });
            file.addEventListener('change', function() {
                if (file.files.length) cam.value = '';
                show();
            });
            // Change / Take photo: the camera pop-up; the photo goes into the
            // normal file input, so the upload and server checks stay the same.
            take.addEventListener('click', function() {
                window.PhotoCapture.open({
                    title: 'Take your new photo',
                    onUse: function(photo) {
                        if (!window.PhotoCapture.putInInput(file, photo)) cam.click();
                        take.focus();
                    },
                    onError: function(message) {
                        camMsg.textContent = message;
                        camMsg.hidden = false;
                        take.focus();
                    },
                    onFallback: function() {
                        cam.click();
                    }
                });
            });
            form.addEventListener('submit', function() {
                send.disabled = true;
                send.textContent = 'Sending…';
            });
        })();
    </script>
</body>

</html>
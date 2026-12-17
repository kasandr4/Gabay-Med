<?php
// admin/user-management-actions.php
// JSON action endpoint backing the User Management module. Same pattern
// as admin/doctor-schedule-actions.php: single action-routed endpoint,
// CSRF-checked, prepared statements only.
//
// 2026-12-05: usernames and temporary passwords are made HERE, never taken
// from the form. Add User creates the username (username_for_patient /
// username_for_staff) and a strong temporary password
// (generate_temp_password); Reset Password makes a new temporary one. Both
// set users.must_change_password = 1 (the user picks their own password at
// next sign-in - change-password.php), return the login details ONCE for the
// "Account created" / "Password reset" pop-up, and email them when the user
// has an email. preview_username shows the admin what the username will be.
// Create / reset / archive / restore are written to the audit log.
// 2026-12-06: closure_approve / closure_reject decide a patient's "Close my
// account" request (includes/account_closure.php); approving archives the
// account with um_archive_user(), the same step as archive_user.

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once 'includes/user-management-data.php';
require_once '../includes/username.php';
require_once '../includes/family.php';
require_once '../includes/input_rules.php';
require_once '../includes/password_reset.php'; // password_rule_issues(), generate_temp_password()
require_once '../includes/mailer.php';
require_once '../includes/audit_log.php';
require_once '../includes/registration.php'; // reg_base_url() for the sign-in link in emails
require_once '../includes/account_closure.php'; // closure_approve / closure_reject

/**
 * The username a new account gets (2026-12-05): firstname.lastname for a
 * patient, role_NN for staff (includes/username.php) - always made by the
 * server; anything posted as "username" is ignored.
 */
function generatedUsername(mysqli $conn, string $role, ?string $staffType, string $firstName, string $lastName): string
{
    return $role === 'patient'
        ? username_for_patient($conn, $firstName, $lastName)
        : username_for_staff($conn, $role, $staffType);
}

/**
 * Emails the sign-in details (username + temporary password) to a user who
 * has an email. $kind is 'created' or 'reset'. Returns true when sent.
 */
function emailLoginDetails(array $user, string $username, string $tempPassword, string $kind): bool
{
    $email = trim((string) ($user['email'] ?? ''));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $name = htmlspecialchars((string) $user['first_name']);
    $login = htmlspecialchars(reg_base_url() . 'login.php');
    $intro = $kind === 'reset'
        ? 'An administrator reset the password of your GabayMed account.'
        : 'An administrator created a GabayMed account for you at Oriental Mindoro Central District Hospital.';
    $body = "<p>Hi {$name},</p>"
        . "<p>{$intro}</p>"
        . '<table style="border-collapse:collapse;margin:12px 0;font-size:15px;">'
        . '<tr><td style="padding:6px 14px 6px 0;color:#555;">Username</td><td style="padding:6px 0;"><b style="font-family:monospace;font-size:16px;">' . htmlspecialchars($username) . '</b></td></tr>'
        . '<tr><td style="padding:6px 14px 6px 0;color:#555;">Temporary password</td><td style="padding:6px 0;"><b style="font-family:monospace;font-size:16px;letter-spacing:1px;">' . htmlspecialchars($tempPassword) . '</b></td></tr>'
        . '</table>'
        . '<p>You will be asked to choose your own password the first time you sign in. Don\'t share this email; delete it once you have changed your password.</p>'
        . "<p><a href=\"{$login}\" style=\"display:inline-block;background:#0B8FAC;color:#fff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:bold;\">Sign in to GabayMed</a></p>"
        . '<p>If you did not expect this, please contact the hospital.</p>'
        . '<p>- GabayMed, Oriental Mindoro Central District Hospital</p>';
    $subject = $kind === 'reset' ? 'Your GabayMed password was reset' : 'Your GabayMed account';
    $fullName = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
    try {
        return send_email($email, $fullName, $subject, $body);
    } catch (Throwable $e) {
        error_log('user-management email failed: ' . $e->getMessage());
        return false;
    }
}
header('Content-Type: application/json');

// Belt-and-suspenders: PHP 8.1+ makes mysqli throw exceptions on query
// errors by default, and this file has no try/catch around any of its
// queries. Left alone, an uncaught exception (or any other fatal error)
// here ends the request with a 500 and an EMPTY body - res.json() on the
// JS side throws on that, and postAction()'s catch() reports it as a
// generic "Network error", hiding whatever actually went wrong. These two
// handlers guarantee this endpoint always answers with real JSON, even on
// a failure nobody anticipated.
set_exception_handler(function (Throwable $e) {
    error_log('user-management-actions.php: ' . $e->getMessage());
    http_response_code(500);
    if (!headers_sent()) {
        header('Content-Type: application/json');
    }
    echo json_encode(['success' => false, 'error' => 'Something went wrong on our end. Please try again.']);
    exit;
});

register_shutdown_function(function () {
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log('user-management-actions.php fatal: ' . $error['message']);
        http_response_code(500);
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode(['success' => false, 'error' => 'Something went wrong on our end. Please try again.']);
    }
});

function respond($data, $status = 200)
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['success' => false, 'error' => 'Invalid request method.'], 405);
}

$submittedToken = $_POST['csrf_token'] ?? '';
$expectedToken = $_SESSION['csrf_token'] ?? '';
if ($expectedToken === '' || !hash_equals($expectedToken, $submittedToken)) {
    respond(['success' => false, 'error' => 'Your session expired. Please refresh the page and try again.'], 403);
}

$action = $_POST['action'] ?? '';
$adminId = (int) $_SESSION['user_id'];
// 'capitol' (Provincial Capitol) was removed on 2026-10-18 - see
// database/migrations/064_remove_capitol.sql.
$validRoles = ['patient', 'doctor', 'pharmacist', 'admin', 'staff', 'laboratory'];
$validStatuses = ['active', 'blocked', 'confined', 'deceased'];

/**
 * Shared validation for create/update: required names, role, phone
 * format, email format if provided. Returns an array of error strings
 * (empty = valid), keyed by the form field each one is about (2026-12-12:
 * the page marks those fields red - see umFieldErrors()).
 */
function validateUserFields(string $firstName, string $lastName, string $phone, string $role, ?string $email, bool $phoneRequired = true): array
{
    global $validRoles;
    $errors = [];

    if ($firstName === '' || $lastName === '') {
        $errors[$firstName === '' ? 'first_name' : 'last_name'] = "Please provide a first and last name.";
    }
    // Letters only (2026-10-15, includes/input_rules.php).
    foreach ([[$firstName, 'First name', 'first_name'], [$lastName, 'Last name', 'last_name'], [trim((string) ($_POST['middle_name'] ?? '')), 'Middle name', 'middle_name']] as [$nv, $nl, $nk]) {
        if ($nv !== '' && ($np = name_error($nv, $nl, false))) {
            $errors[$nk] = $np;
        }
    }
    if (!in_array($role, $validRoles, true)) {
        $errors['role'] = "Please choose a valid role.";
    }
    // +63 format (2026-10-15): saved as +639XXXXXXXXX.
    if ($pe = phone_error($phone, $phoneRequired)) {
        $errors['phone'] = $pe;
    }
    if ($email !== null && $email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = "Please provide a valid email address, or leave it blank.";
    }

    return $errors;
}

/**
 * The same messages for the page, by field name (only the keyed ones),
 * for assets/js/form-validate.js's FormValidate.showErrors().
 */
function umFieldErrors(array $errors): array
{
    return array_filter($errors, 'is_string', ARRAY_FILTER_USE_KEY);
}

/** Which field a resolveLicense() message is about. */
function umLicenseField(string $msg): string
{
    return str_starts_with($msg, 'PTR') ? 'ptr_no' : 'prc_license_no';
}

/** Errors if phone/email is already used by a DIFFERENT user (or any user, on create). */
function findDuplicateUser(mysqli $conn, string $phone, ?string $email, ?int $excludeUserId): array
{
    $errors = [];

    // A blank mobile number (an existing incomplete account, 2026-12-08)
    // is saved as NULL and can't clash with anyone.
    if ($phone !== '') {
        $sql = "SELECT user_id FROM users WHERE phone_number = ?" . ($excludeUserId ? " AND user_id != ?" : "");
        $stmt = $conn->prepare($sql);
        if ($excludeUserId) {
            $stmt->bind_param("si", $phone, $excludeUserId);
        } else {
            $stmt->bind_param("s", $phone);
        }
        $stmt->execute();
        if ($stmt->get_result()->fetch_assoc()) {
            $errors['phone'] = "A user with that phone number already exists.";
        }
        $stmt->close();
    }

    if ($email !== null) {
        $sql = "SELECT user_id FROM users WHERE email = ?" . ($excludeUserId ? " AND user_id != ?" : "");
        $stmt = $conn->prepare($sql);
        if ($excludeUserId) {
            $stmt->bind_param("si", $email, $excludeUserId);
        } else {
            $stmt->bind_param("s", $email);
        }
        $stmt->execute();
        if ($stmt->get_result()->fetch_assoc()) {
            $errors['email'] = "A user with that email already exists.";
        }
        $stmt->close();
    }

    return $errors;
}

/**
 * Resolves the Lab Section picker for role=laboratory (035_laboratory_
 * role_and_sections.sql). Any other role always gets NULL, so switching
 * a tech to another role can't leave a stale section behind. For a lab
 * account, blank = unassigned (sees all sections); anything else must be
 * an existing, active section - checked here, not trusted from the form.
 *
 * Returns [section_id|null, error|null].
 */
/**
 * Doctors' license numbers (2026-10-01, 047_prescription_reseta.sql), printed
 * on the reseta. Returns [prc|null, ptr|null, error|null]. Doctors need a
 * 7-digit PRC License No. that no other account uses; PTR No. is optional.
 * Other roles have neither (cleared on save).
 */
function resolveLicense(mysqli $conn, string $role, string $prcRaw, string $ptrRaw, int $excludeUserId, bool $allowBlankPrc = false): array
{
    // Laboratory accounts need one too (2026-10-14, 056_lab_results.sql):
    // DOH AO 2021-0037 - every lab result carries the medical
    // technologist's and the pathologist's license numbers. No PTR.
    if ($role !== 'doctor' && $role !== 'laboratory') {
        return [null, null, null];
    }
    if ($role === 'laboratory') {
        $ptrRaw = '';
    }
    $prc = preg_replace('/\D/', '', $prcRaw);
    $ptr = trim($ptrRaw);
    if ($prc === '' && $allowBlankPrc) {
        // Existing account whose PRC No. was never on file (2026-12-08):
        // other changes can still be saved; PTR is still checked.
        if ($ptr !== '' && !preg_match('/^\d{1,20}$/', $ptr)) {
            return [null, null, 'PTR No. can only have numbers.'];
        }
        return [null, $ptr !== '' ? $ptr : null, null];
    }
    if ($prc === '') {
        return [null, null, $role === 'laboratory' ? 'PRC License No. is required for laboratory staff (it is printed on every lab result).' : 'PRC License No. is required for doctors.'];
    }
    if (!preg_match('/^\d{7}$/', $prc)) {
        return [null, null, 'PRC License No. must be 7 digits (e.g. 0123456).'];
    }
    if ($ptr !== '' && !preg_match('/^\d{1,20}$/', $ptr)) {
        return [null, null, 'PTR No. can only have numbers.']; // numbers only (2026-10-15)
    }
    $stmt = $conn->prepare("SELECT 1 FROM users WHERE prc_license_no = ? AND user_id <> ? LIMIT 1");
    $stmt->bind_param('si', $prc, $excludeUserId);
    $stmt->execute();
    $taken = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    if ($taken) {
        return [null, null, 'Another account already has that PRC License No.'];
    }
    return [$prc, $ptr !== '' ? $ptr : null, null];
}

/**
 * Doctor code (2026-12-08, users.short_code): the doctor's initials on the
 * duty calendar, e.g. JB. Doctors only (cleared for other roles); optional;
 * 2-4 letters, saved in capitals, unique. Returns [code|null, error|null].
 */
function resolveShortCode(mysqli $conn, string $role, string $raw, int $excludeUserId): array
{
    if ($role !== 'doctor') {
        return [null, null];
    }
    $code = strtoupper(trim($raw));
    if ($code === '') {
        return [null, null];
    }
    if (!preg_match('/^[A-Z]{2,4}$/', $code)) {
        return [null, 'Doctor code must be 2 to 4 letters (e.g. JB).'];
    }
    $stmt = $conn->prepare("SELECT 1 FROM users WHERE short_code = ? AND user_id <> ? LIMIT 1");
    $stmt->bind_param('si', $code, $excludeUserId);
    $stmt->execute();
    $taken = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    if ($taken) {
        return [null, "Another doctor already has the code {$code}."];
    }
    return [$code, null];
}

function saveShortCode(mysqli $conn, int $userId, ?string $code): void
{
    $stmt = $conn->prepare("UPDATE users SET short_code = ? WHERE user_id = ?");
    $stmt->bind_param('si', $code, $userId);
    $stmt->execute();
    $stmt->close();
}

function saveLicense(mysqli $conn, int $userId, ?string $prc, ?string $ptr): void
{
    $stmt = $conn->prepare("UPDATE users SET prc_license_no = ?, ptr_no = ? WHERE user_id = ?");
    $stmt->bind_param('ssi', $prc, $ptr, $userId);
    $stmt->execute();
    $stmt->close();
}

/**
 * Laboratory position (2026-10-14): 'medtech' or 'pathologist'; NULL for
 * every other role. Only a Pathologist can verify and release results.
 */
function saveLabPosition(mysqli $conn, int $userId, string $role, $rawValue): void
{
    $position = $role === 'laboratory' ? (($rawValue ?? '') === 'pathologist' ? 'pathologist' : 'medtech') : null;
    $stmt = $conn->prepare("UPDATE users SET lab_position = ? WHERE user_id = ?");
    $stmt->bind_param('si', $position, $userId);
    $stmt->execute();
    $stmt->close();
}

function resolveLabSection(mysqli $conn, string $role, $rawValue): array
{
    if ($role !== 'laboratory') {
        return [null, null];
    }
    $sectionId = (int) $rawValue;
    if ($sectionId <= 0) {
        return [null, null];
    }
    $stmt = $conn->prepare("SELECT section_id FROM lab_sections WHERE section_id = ? AND is_active = 1");
    $stmt->bind_param("i", $sectionId);
    $stmt->execute();
    $found = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$found) {
        return [null, "Please choose a valid lab section, or leave it as All Sections."];
    }
    return [$sectionId, null];
}

switch ($action) {

    // ------------------------------------------------------------
    // Username preview for the Add User form (2026-12-05). Read-only: the
    // final username is made again on save, so two admins adding users at
    // the same time still get different ones.
    // ------------------------------------------------------------
    case 'preview_username': {
            $role = $_POST['role'] ?? '';
            if (!in_array($role, $validRoles, true)) {
                respond(['success' => false, 'error' => 'Choose a role.'], 422);
            }
            $staffTypeRaw = $_POST['staff_type'] ?? '';
            $staffType = $role === 'staff' ? (in_array($staffTypeRaw, ['front_desk', 'inventory', 'storage_inspector'], true) ? $staffTypeRaw : 'front_desk') : null;
            $first = trim((string) ($_POST['first_name'] ?? ''));
            $last = trim((string) ($_POST['last_name'] ?? ''));
            if ($role === 'patient' && ($first === '' || $last === '')) {
                respond(['success' => true, 'username' => null, 'hint' => 'Type the first and last name to see the username.']);
            }
            respond(['success' => true, 'username' => generatedUsername($conn, $role, $staffType, mb_substr($first, 0, 50), mb_substr($last, 0, 50))]);
        }

    // ------------------------------------------------------------
    // Create a new user account
    // ------------------------------------------------------------
    case 'create_user': {
            $firstName = trim($_POST['first_name'] ?? '');
            $middleName = trim($_POST['middle_name'] ?? '');
            $middleValue = $middleName !== '' ? mb_substr($middleName, 0, 50) : null; // optional (043_middle_name.sql)
            $lastName = trim($_POST['last_name'] ?? '');
            $phone = trim($_POST['phone'] ?? '');
            $emailRaw = trim($_POST['email'] ?? '');
            $email = $emailRaw === '' ? null : $emailRaw;
            $role = $_POST['role'] ?? '';
            $departmentId = ((int) ($_POST['department_id'] ?? 0)) ?: null;
            // Department is for doctors only (2026-10-10).
            if (($_POST['role'] ?? '') !== 'doctor') {
                $departmentId = null;
            }
            // Only meaningful for role='staff' - see 013_staff_subtype.sql.
            // Defaults to front_desk for any non-staff role/missing value so
            // the column never silently ends up NULL for a staff account.
            // 'laboratory' is no longer accepted here: it's its own role
            // now (035/036), with lab_section_id below instead.
            $staffTypeRaw = $_POST['staff_type'] ?? '';
            $staffType = ($role === 'staff' && in_array($staffTypeRaw, ['front_desk', 'inventory', 'storage_inspector'], true)) ? $staffTypeRaw : ($role === 'staff' ? 'front_desk' : null);
            [$labSectionId, $labSectionError] = resolveLabSection($conn, $role, $_POST['lab_section_id'] ?? '');
            $sexRaw = $_POST['sex'] ?? '';
            $sex = in_array($sexRaw, ['male', 'female'], true) ? $sexRaw : null;
            $birthdateRaw = trim($_POST['birthdate'] ?? '');
            $birthdate = $birthdateRaw === '' ? null : $birthdateRaw;
            $addressRaw = trim($_POST['address'] ?? '');
            $address = $addressRaw === '' ? null : $addressRaw;
            // Temporary password made here (2026-12-05) - the form has no
            // password field; the user sets their own at first sign-in.
            $password = generate_temp_password();

            $errors = validateUserFields($firstName, $lastName, $phone, $role, $email);
            if ($sex === null) {
                $errors['sex'] = "Please select the user's sex."; // required (2026-10-10)
            }
            // Birthdate (optional here): when given, 18 or older and never
            // today or a future date (2026-10-12, includes/family.php).
            if ($birthdate !== null && ($birthError = validate_adult_birthdate($birthdate, 'admin'))) {
                $errors['birthdate'] = $birthError;
            }
            if ($role === 'doctor' && $departmentId === null) {
                $errors['department_id'] = "Please choose the doctor's department.";
            }
            // 2026-10-10: email and address are required; a new user's phone
            // number is 11 digits (09XXXXXXXXX) only.
            if ($email === null) {
                $errors['email'] = "Please provide the user's email address.";
            }
            if ($address === null) {
                $errors['address'] = "Please provide the user's address.";
            }
            $phone = phone_normalize($phone) ?? $phone; // +639XXXXXXXXX (2026-10-15)
            if ($labSectionError !== null) {
                $errors['lab_section_id'] = $labSectionError;
            }
            [$prcLicense, $ptrNo, $licenseError] = resolveLicense($conn, $role, (string) ($_POST['prc_license_no'] ?? ''), (string) ($_POST['ptr_no'] ?? ''), 0);
            if ($licenseError !== null) {
                $errors[umLicenseField($licenseError)] = $licenseError;
            }
            [$shortCode, $shortCodeError] = resolveShortCode($conn, $role, (string) ($_POST['short_code'] ?? ''), 0);
            if ($shortCodeError !== null) {
                $errors['short_code'] = $shortCodeError;
            }
            if (!empty($errors)) {
                respond(['success' => false, 'error' => implode(' ', $errors), 'fields' => umFieldErrors($errors)], 422);
            }

            $dupErrors = findDuplicateUser($conn, $phone, $email, null);
            if (!empty($dupErrors)) {
                respond(['success' => false, 'error' => implode(' ', $dupErrors), 'fields' => umFieldErrors($dupErrors)], 409);
            }

            $hashedPassword = password_hash($password, PASSWORD_BCRYPT);

            // The username is made at the moment of saving. The column is
            // UNIQUE (uq_users_username): if another admin took the same one
            // a split second earlier, make the next free one and try again.
            $newId = 0;
            $username = '';
            for ($try = 0; $try < 5 && $newId === 0; $try++) {
                $username = generatedUsername($conn, $role, $staffType, $firstName, $lastName);
                $stmt = $conn->prepare(
                    "INSERT INTO users
                        (role, staff_type, lab_section_id, username, department_id, phone_number, password, must_change_password, email, first_name, middle_name, last_name, sex, birthdate, address, status, is_active, account_status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, 'active', 1, 'active')"
                );
                // Params: role(s), staff_type(s), lab_section_id(i), username(s), department_id(i),
                // phone(s), password(s), email(s), first_name(s), middle_name(s), last_name(s),
                // sex(s), birthdate(s), address(s) = 14
                $stmt->bind_param(
                    "ssisisssssssss",
                    $role,
                    $staffType,
                    $labSectionId,
                    $username,
                    $departmentId,
                    $phone,
                    $hashedPassword,
                    $email,
                    $firstName,
                    $middleValue,
                    $lastName,
                    $sex,
                    $birthdate,
                    $address
                );
                try {
                    $stmt->execute();
                    $newId = (int) $stmt->insert_id;
                } catch (mysqli_sql_exception $e) {
                    $stmt->close();
                    if ($e->getCode() === 1062 && strpos($e->getMessage(), 'uq_users_username') !== false) {
                        continue; // username taken meanwhile - make the next one
                    }
                    if ($e->getCode() === 1062) {
                        respond(['success' => false, 'error' => 'Another account already uses that phone number or email.'], 409);
                    }
                    throw $e;
                }
                $stmt->close();
            }
            if ($newId === 0) {
                respond(['success' => false, 'error' => 'Could not create a free username. Please try again.'], 500);
            }

            saveLicense($conn, $newId, $prcLicense, $ptrNo);
            saveShortCode($conn, $newId, $shortCode);
            saveLabPosition($conn, (int) $newId, $role, $_POST['lab_position'] ?? null);
            write_audit_log($conn, $adminId, 'admin', 'user_created', 'accounts',
                'Created the ' . (UM_ROLE_LABELS[$role] ?? $role) . " account {$username} for " . trim($firstName . ' ' . $lastName) . ' with a temporary password.',
                $role === 'patient' ? $newId : null);
            $emailed = emailLoginDetails(['email' => $email, 'first_name' => $firstName, 'last_name' => $lastName], $username, $password, 'created');
            respond([
                'success'       => true,
                'message'       => 'User created. Username: ' . $username,
                'user_id'       => $newId,
                'username'      => $username,
                'full_name'     => trim($firstName . ' ' . $lastName),
                'role_label'    => UM_ROLE_LABELS[$role] ?? $role,
                // Shown ONCE in the "Account created" pop-up; never stored in plain text.
                'temp_password' => $password,
                'email'         => $email,
                'emailed'       => $emailed,
            ]);
        }
        // ------------------------------------------------------------
        // Edit an existing user's profile fields (not password/status -
        // those are separate actions below)
        // ------------------------------------------------------------
    case 'update_user': {
            $userId = (int) ($_POST['user_id'] ?? 0);
            $existing = um_fetch_user($conn, $userId);
            if (!$existing) {
                respond(['success' => false, 'error' => 'User not found.'], 404);
            }

            $firstName = trim($_POST['first_name'] ?? '');
            $middleName = trim($_POST['middle_name'] ?? '');
            $middleValue = $middleName !== '' ? mb_substr($middleName, 0, 50) : null; // optional (043_middle_name.sql)
            $lastName = trim($_POST['last_name'] ?? '');
            $phone = trim($_POST['phone'] ?? '');
            $emailRaw = trim($_POST['email'] ?? '');
            $email = $emailRaw === '' ? null : $emailRaw;
            $role = $_POST['role'] ?? '';
            $departmentId = ((int) ($_POST['department_id'] ?? 0)) ?: null;
            // Department is for doctors only (2026-10-10).
            if (($_POST['role'] ?? '') !== 'doctor') {
                $departmentId = null;
            }
            // Only meaningful for role='staff' - see 013_staff_subtype.sql.
            // 'laboratory' is its own role now (035/036), not a staff type.
            $staffTypeRaw = $_POST['staff_type'] ?? '';
            $staffType = ($role === 'staff' && in_array($staffTypeRaw, ['front_desk', 'inventory', 'storage_inspector'], true)) ? $staffTypeRaw : ($role === 'staff' ? 'front_desk' : null);
            [$labSectionId, $labSectionError] = resolveLabSection($conn, $role, $_POST['lab_section_id'] ?? '');
            $sexRaw = $_POST['sex'] ?? '';
            $sex = in_array($sexRaw, ['male', 'female'], true) ? $sexRaw : null;
            $birthdateRaw = trim($_POST['birthdate'] ?? '');
            $birthdate = $birthdateRaw === '' ? null : $birthdateRaw;
            $addressRaw = trim($_POST['address'] ?? '');
            $address = $addressRaw === '' ? null : $addressRaw;

            // INCOMPLETE PROFILES (2026-12-08): an account that never had an
            // email, mobile number, sex, address or PRC No. (e.g. a doctor
            // made by scripts/import-hospital-doctors.php) can still be
            // edited - department, code, name, status - with those left
            // blank. Only a field that is blank NOW may stay blank; one that
            // is on file can't be cleared. Anything typed in is still checked
            // (format, uniqueness). Add User still requires them all.
            $wasBlank = fn(string $k) => trim((string) ($existing[$k] ?? '')) === '';

            $errors = validateUserFields($firstName, $lastName, $phone, $role, $email, !$wasBlank('phone'));
            if ($sex === null && !$wasBlank('sex')) {
                $errors['sex'] = "Please select the user's sex."; // required (2026-10-10)
            }
            // Birthdate (optional here): when given, 18 or older and never
            // today or a future date (2026-10-12, includes/family.php).
            if ($birthdate !== null && ($birthError = validate_adult_birthdate($birthdate, 'admin'))) {
                $errors['birthdate'] = $birthError;
            }
            if ($role === 'doctor' && $departmentId === null) {
                $errors['department_id'] = "Please choose the doctor's department.";
            }
            // 2026-10-10: email and address are required; a changed phone
            // number must be 11 digits (09XXXXXXXXX).
            if ($email === null && !$wasBlank('email')) {
                $errors['email'] = "Please provide the user's email address.";
            }
            if ($address === null && !$wasBlank('address')) {
                $errors['address'] = "Please provide the user's address.";
            }
            $phone = phone_normalize($phone) ?? $phone; // +639XXXXXXXXX (2026-10-15)
            $phoneValue = $phone === '' ? null : $phone; // blank stays NULL (unique column)
            if ($labSectionError !== null) {
                $errors['lab_section_id'] = $labSectionError;
            }
            // The username can't be changed here (2026-12-05): it stays what
            // the server made; any posted value is ignored.
            $username = $existing['username'];
            [$prcLicense, $ptrNo, $licenseError] = resolveLicense($conn, $role, (string) ($_POST['prc_license_no'] ?? ''), (string) ($_POST['ptr_no'] ?? ''), $userId, $wasBlank('prc_license_no'));
            if ($licenseError !== null) {
                $errors[umLicenseField($licenseError)] = $licenseError;
            }
            [$shortCode, $shortCodeError] = resolveShortCode($conn, $role, (string) ($_POST['short_code'] ?? ''), $userId);
            if ($shortCodeError !== null) {
                $errors['short_code'] = $shortCodeError;
            }
            if (!empty($errors)) {
                respond(['success' => false, 'error' => implode(' ', $errors), 'fields' => umFieldErrors($errors)], 422);
            }

            $dupErrors = findDuplicateUser($conn, $phone, $email, $userId);
            if (!empty($dupErrors)) {
                respond(['success' => false, 'error' => implode(' ', $dupErrors), 'fields' => umFieldErrors($dupErrors)], 409);
            }

            $stmt = $conn->prepare(
                "UPDATE users
                 SET first_name = ?, middle_name = ?, last_name = ?, username = ?, phone_number = ?, email = ?, role = ?, staff_type = ?,
                     lab_section_id = ?, department_id = ?, sex = ?, birthdate = ?, address = ?
                 WHERE user_id = ?"
            );
            // Params: first_name(s), middle_name(s), last_name(s), username(s), phone(s),
            // email(s), role(s), staff_type(s), lab_section_id(i), department_id(i), sex(s),
            // birthdate(s), address(s), user_id(i) = 14
            $stmt->bind_param(
                "ssssssssiisssi",
                $firstName,
                $middleValue,
                $lastName,
                $username,
                $phoneValue,
                $email,
                $role,
                $staffType,
                $labSectionId,
                $departmentId,
                $sex,
                $birthdate,
                $address,
                $userId
            );
            $stmt->execute();
            $stmt->close();

            saveLicense($conn, $userId, $prcLicense, $ptrNo);
            saveShortCode($conn, $userId, $shortCode);
            saveLabPosition($conn, $userId, $role, $_POST['lab_position'] ?? null);
            respond(['success' => true, 'message' => 'User updated.']);
        }

        // ------------------------------------------------------------
        // Deactivate / Reactivate (flips is_active - the real login-gate
        // flag; see is_active check in login.php)
        // ------------------------------------------------------------
    case 'toggle_active': {
            $userId = (int) ($_POST['user_id'] ?? 0);
            $existing = um_fetch_user($conn, $userId);
            if (!$existing) {
                respond(['success' => false, 'error' => 'User not found.'], 404);
            }
            if ($userId === $adminId) {
                respond(['success' => false, 'error' => "You can't deactivate your own account."], 422);
            }

            $newIsActive = $existing['is_active'] ? 0 : 1;
            $stmt = $conn->prepare("UPDATE users SET is_active = ? WHERE user_id = ?");
            $stmt->bind_param("ii", $newIsActive, $userId);
            $stmt->execute();
            $stmt->close();

            respond(['success' => true, 'message' => $newIsActive ? 'User reactivated.' : 'User deactivated.', 'is_active' => $newIsActive]);
        }

        // ------------------------------------------------------------
        // Block / Unblock (sets the `status` column - separate from
        // is_active; a blocked user is still "active" in the account
        // sense, just flagged, e.g. for repeated missed appointments)
        // ------------------------------------------------------------
    case 'set_status': {
            $userId = (int) ($_POST['user_id'] ?? 0);
            $status = $_POST['status'] ?? '';
            $existing = um_fetch_user($conn, $userId);
            if (!$existing) {
                respond(['success' => false, 'error' => 'User not found.'], 404);
            }
            if (!in_array($status, $validStatuses, true)) {
                respond(['success' => false, 'error' => 'Please choose a valid status.'], 422);
            }
            if ($userId === $adminId && $status !== 'active') {
                respond(['success' => false, 'error' => "You can't change your own account's status."], 422);
            }

            $stmt = $conn->prepare("UPDATE users SET status = ? WHERE user_id = ?");
            $stmt->bind_param("si", $status, $userId);
            $stmt->execute();
            $stmt->close();

            respond(['success' => true, 'message' => 'Status updated.']);
        }

        // ------------------------------------------------------------
        // Reset password: generates a new random temporary password and
        // returns it once in this response so the admin can relay it to
        // the user directly (real accounts log in by phone number, and
        // email is optional/often unset, so an emailed reset link isn't a
        // reliable path here - a front-desk-relayed temp password is).
        // ------------------------------------------------------------
    case 'reset_password': {
            $userId = (int) ($_POST['user_id'] ?? 0);
            $existing = um_fetch_user($conn, $userId);
            if (!$existing) {
                respond(['success' => false, 'error' => 'User not found.'], 404);
            }

            // Same strong generator as Add User (2026-12-05; this used to be
            // a 10-character hex string that broke our own password rules).
            // The user must choose their own at next sign-in.
            $tempPassword = generate_temp_password();
            $hashedPassword = password_hash($tempPassword, PASSWORD_BCRYPT);

            $stmt = $conn->prepare("UPDATE users SET password = ?, must_change_password = 1, failed_attempts = 0, lockout_until = NULL WHERE user_id = ?");
            $stmt->bind_param("si", $hashedPassword, $userId);
            $stmt->execute();
            $stmt->close();

            write_audit_log($conn, $adminId, 'admin', 'password_reset', 'accounts',
                "Reset the password of {$existing['username']} (" . $existing['full_name'] . ') to a temporary one.',
                $existing['role'] === 'patient' ? $userId : null);
            $emailed = emailLoginDetails($existing, (string) $existing['username'], $tempPassword, 'reset');
            respond([
                'success'       => true,
                'message'       => 'Password reset.',
                'username'      => $existing['username'],
                'full_name'     => $existing['full_name'],
                'role_label'    => $existing['role_label'],
                'temp_password' => $tempPassword,
                'email'         => $existing['email'],
                'emailed'       => $emailed,
            ]);
        }

        // ------------------------------------------------------------
        // Archive a user - NOT a real DELETE. Sets archived_at instead,
        // which excludes them from the normal list (um_fetch_users()) while
        // keeping the row and everything that references it (appointments,
        // prescriptions, etc.) fully intact. Deleting user records outright
        // isn't something this system does.
        // ------------------------------------------------------------
    case 'archive_user': {
            // The archive step itself is um_archive_user()
            // (includes/user-management-data.php), shared with an approved
            // account-closure request below.
            $userId = (int) ($_POST['user_id'] ?? 0);
            $err = um_archive_user($conn, $userId, $adminId);
            if ($err !== null) {
                respond(['success' => false, 'error' => $err], $err === 'User not found.' ? 404 : 422);
            }
            respond(['success' => true, 'message' => 'User archived.']);
        }

        // ------------------------------------------------------------
        // Restore a previously archived user back into the normal list.
        // ------------------------------------------------------------
    case 'restore_user': {
            $userId = (int) ($_POST['user_id'] ?? 0);
            $existing = um_fetch_user($conn, $userId);
            if (!$existing) {
                respond(['success' => false, 'error' => 'User not found.'], 404);
            }
            if (empty($existing['archived_at'])) {
                respond(['success' => false, 'error' => 'This user is not archived.'], 422);
            }

            $stmt = $conn->prepare("UPDATE users SET archived_at = NULL WHERE user_id = ?");
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $stmt->close();

            write_audit_log($conn, $adminId, 'admin', 'user_restored', 'accounts', "Restored {$existing['username']} (" . $existing['full_name'] . ').', $existing['role'] === 'patient' ? $userId : null);
            respond(['success' => true, 'message' => 'User restored.']);
        }

        // ------------------------------------------------------------
        // Account closure requests (2026-12-06, includes/account_closure.php).
        // Approve = archive the login with um_archive_user() (records stay);
        // Reject = the account stays open, with a reason. The patient is
        // emailed either way. The request row is locked so two admins can't
        // decide the same request.
        // ------------------------------------------------------------
    case 'closure_approve':
    case 'closure_reject': {
            $requestId = (int) ($_POST['request_id'] ?? 0);
            $approve = $action === 'closure_approve';
            $reviewNote = trim((string) ($_POST['review_note'] ?? ''));
            if (mb_strlen($reviewNote) > AC_NOTE_MAX) {
                respond(['success' => false, 'error' => 'The reason can be at most ' . AC_NOTE_MAX . ' characters.'], 422);
            }
            if (!$approve && $reviewNote === '') {
                respond(['success' => false, 'error' => 'Please give the patient a reason for rejecting the request.'], 422);
            }

            $conn->begin_transaction();
            $stmt = $conn->prepare("SELECT status, user_id FROM account_closure_requests WHERE id = ? FOR UPDATE");
            $stmt->bind_param('i', $requestId);
            $stmt->execute();
            $locked = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if (!$locked) {
                $conn->rollback();
                respond(['success' => false, 'error' => 'Request not found.'], 404);
            }
            if ($locked['status'] !== 'pending') {
                $conn->rollback();
                respond(['success' => false, 'error' => 'This request was already ' . strtolower(AC_STATUS_LABELS[$locked['status']] ?? $locked['status']) . '. Refresh the page.'], 409);
            }
            $patientId = (int) $locked['user_id'];

            if ($approve) {
                // Checked again here: something may have been booked since the request.
                if ($blockers = ac_blockers($conn, $patientId)) {
                    $conn->rollback();
                    $msg = str_replace(['You have', 'You are', 'your account'], ['The patient has', 'The patient is', 'their account'], implode(' ', $blockers));
                    respond(['success' => false, 'error' => "Can't close this account yet. " . $msg], 422);
                }
                if ($err = um_archive_user($conn, $patientId, $adminId, 'account closure request #' . $requestId)) {
                    $conn->rollback();
                    respond(['success' => false, 'error' => $err], 422);
                }
            }

            $newStatus = $approve ? 'approved' : 'rejected';
            $noteVal = $reviewNote !== '' ? $reviewNote : null;
            $stmt = $conn->prepare("UPDATE account_closure_requests SET status = ?, reviewed_by = ?, reviewed_at = NOW(), review_note = ? WHERE id = ?");
            $stmt->bind_param('sisi', $newStatus, $adminId, $noteVal, $requestId);
            $stmt->execute();
            $stmt->close();
            if (!$approve) {
                write_audit_log($conn, $adminId, 'admin', 'closure_rejected', 'accounts', 'Rejected account closure request #' . $requestId . ': ' . $reviewNote, $patientId);
            }
            $conn->commit();

            $req = ac_load($conn, $requestId);
            $emailed = $req ? ac_email_result($req, $approve, $reviewNote) : false;
            $done = $approve ? 'Request approved - the account is archived.' : 'Request rejected - the account stays open.';
            respond([
                'success' => true,
                'message' => $done . ($emailed ? ' The patient was emailed.' : ' No email was sent (no email on file, or mail is not set up).'),
                'emailed' => $emailed,
            ]);
        }

    default:
        respond(['success' => false, 'error' => 'Unknown action.'], 400);
}

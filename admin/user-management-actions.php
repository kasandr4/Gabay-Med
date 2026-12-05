<?php
// admin/user-management-actions.php
// JSON action endpoint backing the User Management module. Same pattern
// as admin/doctor-schedule-actions.php: single action-routed endpoint,
// CSRF-checked, prepared statements only.

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once 'includes/user-management-data.php';
require_once '../includes/username.php';
require_once '../includes/family.php';
require_once '../includes/input_rules.php';
require_once '../includes/password_reset.php'; // password_rule_issues() - same rule as sign-up (2026-10-16)

/**
 * Username from the Add/Edit form (2026-09-27, 040_usernames.sql).
 * Returns [username|null, error|null]. Blank on create = generated
 * (role_NN for staff, firstname.lastname for patients); blank on edit =
 * keep the current one ($current). Typed ones must follow the rules and
 * be free.
 */
function resolveUsername(mysqli $conn, string $raw, string $role, ?string $staffType, string $firstName, string $lastName, int $excludeUserId, ?string $current): array
{
    $username = username_normalize($raw);
    if ($username === '') {
        if ($excludeUserId > 0) {
            return [$current, null];
        }
        $generated = $role === 'patient'
            ? username_for_patient($conn, $firstName, $lastName)
            : username_for_staff($conn, $role, $staffType);
        return [$generated, null];
    }
    $problem = username_rule_error($username);
    if ($problem !== null) {
        return [null, $problem];
    }
    if (username_taken($conn, $username, $excludeUserId)) {
        return [null, 'That username is already taken.'];
    }
    return [$username, null];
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
 * (empty = valid).
 */
function validateUserFields(string $firstName, string $lastName, string $phone, string $role, ?string $email): array
{
    global $validRoles;
    $errors = [];

    if ($firstName === '' || $lastName === '') {
        $errors[] = "Please provide a first and last name.";
    }
    // Letters only (2026-10-15, includes/input_rules.php).
    foreach ([[$firstName, 'First name'], [$lastName, 'Last name'], [trim((string) ($_POST['middle_name'] ?? '')), 'Middle name']] as [$nv, $nl]) {
        if ($nv !== '' && ($np = name_error($nv, $nl, false))) {
            $errors[] = $np;
        }
    }
    if (!in_array($role, $validRoles, true)) {
        $errors[] = "Please choose a valid role.";
    }
    // +63 format (2026-10-15): saved as +639XXXXXXXXX.
    if ($pe = phone_error($phone)) {
        $errors[] = $pe;
    }
    if ($email !== null && $email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Please provide a valid email address, or leave it blank.";
    }

    return $errors;
}

/** Errors if phone/email is already used by a DIFFERENT user (or any user, on create). */
function findDuplicateUser(mysqli $conn, string $phone, ?string $email, ?int $excludeUserId): array
{
    $errors = [];

    $sql = "SELECT user_id FROM users WHERE phone_number = ?" . ($excludeUserId ? " AND user_id != ?" : "");
    $stmt = $conn->prepare($sql);
    if ($excludeUserId) {
        $stmt->bind_param("si", $phone, $excludeUserId);
    } else {
        $stmt->bind_param("s", $phone);
    }
    $stmt->execute();
    if ($stmt->get_result()->fetch_assoc()) {
        $errors[] = "A user with that phone number already exists.";
    }
    $stmt->close();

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
            $errors[] = "A user with that email already exists.";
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
function resolveLicense(mysqli $conn, string $role, string $prcRaw, string $ptrRaw, int $excludeUserId): array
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
            $password = (string) ($_POST['password'] ?? '');

            $errors = validateUserFields($firstName, $lastName, $phone, $role, $email);
            if ($sex === null) {
                $errors[] = "Please select the user's sex."; // required (2026-10-10)
            }
            // Birthdate (optional here): when given, 18 or older and never
            // today or a future date (2026-10-12, includes/family.php).
            if ($birthdate !== null && ($birthError = validate_adult_birthdate($birthdate, 'admin'))) {
                $errors[] = $birthError;
            }
            if ($role === 'doctor' && $departmentId === null) {
                $errors[] = "Please choose the doctor's department.";
            }
            // 2026-10-10: email and address are required; a new user's phone
            // number is 11 digits (09XXXXXXXXX) only.
            if ($email === null) {
                $errors[] = "Please provide the user's email address.";
            }
            if ($address === null) {
                $errors[] = "Please provide the user's address.";
            }
            $phone = phone_normalize($phone) ?? $phone; // +639XXXXXXXXX (2026-10-15)
            // Same strength rule as Create Account and Change Password
            // (2026-10-16) - this used to accept any 6 characters, e.g. "123456".
            if ($pwIssues = password_rule_issues($password)) {
                $errors[] = "Password must contain " . implode(", ", $pwIssues) . ".";
            }
            if ($labSectionError !== null) {
                $errors[] = $labSectionError;
            }
            [$username, $usernameError] = resolveUsername($conn, (string) ($_POST['username'] ?? ''), $role, $staffType, $firstName, $lastName, 0, null);
            if ($usernameError !== null) {
                $errors[] = $usernameError;
            }
            [$prcLicense, $ptrNo, $licenseError] = resolveLicense($conn, $role, (string) ($_POST['prc_license_no'] ?? ''), (string) ($_POST['ptr_no'] ?? ''), 0);
            if ($licenseError !== null) {
                $errors[] = $licenseError;
            }
            if (!empty($errors)) {
                respond(['success' => false, 'error' => implode(' ', $errors)], 422);
            }

            $dupErrors = findDuplicateUser($conn, $phone, $email, null);
            if (!empty($dupErrors)) {
                respond(['success' => false, 'error' => implode(' ', $dupErrors)], 409);
            }

            $hashedPassword = password_hash($password, PASSWORD_BCRYPT);

            $stmt = $conn->prepare(
                "INSERT INTO users
                    (role, staff_type, lab_section_id, username, department_id, phone_number, password, email, first_name, middle_name, last_name, sex, birthdate, address, status, is_active, account_status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', 1, 'active')"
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
            $stmt->execute();
            $newId = $stmt->insert_id;
            $stmt->close();

            saveLicense($conn, $newId, $prcLicense, $ptrNo);
            saveLabPosition($conn, (int) $newId, $role, $_POST['lab_position'] ?? null);
            respond(['success' => true, 'message' => 'User created. Username: ' . $username, 'user_id' => $newId, 'username' => $username]);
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

            $errors = validateUserFields($firstName, $lastName, $phone, $role, $email);
            if ($sex === null) {
                $errors[] = "Please select the user's sex."; // required (2026-10-10)
            }
            // Birthdate (optional here): when given, 18 or older and never
            // today or a future date (2026-10-12, includes/family.php).
            if ($birthdate !== null && ($birthError = validate_adult_birthdate($birthdate, 'admin'))) {
                $errors[] = $birthError;
            }
            if ($role === 'doctor' && $departmentId === null) {
                $errors[] = "Please choose the doctor's department.";
            }
            // 2026-10-10: email and address are required; a changed phone
            // number must be 11 digits (09XXXXXXXXX).
            if ($email === null) {
                $errors[] = "Please provide the user's email address.";
            }
            if ($address === null) {
                $errors[] = "Please provide the user's address.";
            }
            $phone = phone_normalize($phone) ?? $phone; // +639XXXXXXXXX (2026-10-15)
            if ($labSectionError !== null) {
                $errors[] = $labSectionError;
            }
            [$username, $usernameError] = resolveUsername($conn, (string) ($_POST['username'] ?? ''), $role, $staffType, $firstName, $lastName, $userId, $existing['username'] ?? null);
            if ($usernameError !== null) {
                $errors[] = $usernameError;
            }
            [$prcLicense, $ptrNo, $licenseError] = resolveLicense($conn, $role, (string) ($_POST['prc_license_no'] ?? ''), (string) ($_POST['ptr_no'] ?? ''), $userId);
            if ($licenseError !== null) {
                $errors[] = $licenseError;
            }
            if (!empty($errors)) {
                respond(['success' => false, 'error' => implode(' ', $errors)], 422);
            }

            $dupErrors = findDuplicateUser($conn, $phone, $email, $userId);
            if (!empty($dupErrors)) {
                respond(['success' => false, 'error' => implode(' ', $dupErrors)], 409);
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
                $phone,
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

            $tempPassword = substr(bin2hex(random_bytes(6)), 0, 10);
            $hashedPassword = password_hash($tempPassword, PASSWORD_BCRYPT);

            $stmt = $conn->prepare("UPDATE users SET password = ?, failed_attempts = 0, lockout_until = NULL WHERE user_id = ?");
            $stmt->bind_param("si", $hashedPassword, $userId);
            $stmt->execute();
            $stmt->close();

            respond(['success' => true, 'message' => 'Password reset.', 'temp_password' => $tempPassword]);
        }

        // ------------------------------------------------------------
        // Archive a user - NOT a real DELETE. Sets archived_at instead,
        // which excludes them from the normal list (um_fetch_users()) while
        // keeping the row and everything that references it (appointments,
        // prescriptions, etc.) fully intact. Deleting user records outright
        // isn't something this system does.
        // ------------------------------------------------------------
    case 'archive_user': {
            $userId = (int) ($_POST['user_id'] ?? 0);
            $existing = um_fetch_user($conn, $userId);
            if (!$existing) {
                respond(['success' => false, 'error' => 'User not found.'], 404);
            }
            if ($userId === $adminId) {
                respond(['success' => false, 'error' => "You can't archive your own account."], 422);
            }
            if (!empty($existing['archived_at'])) {
                respond(['success' => false, 'error' => 'This user is already archived.'], 422);
            }

            $stmt = $conn->prepare("UPDATE users SET archived_at = NOW() WHERE user_id = ?");
            $stmt->bind_param("i", $userId);
            $stmt->execute();
            $stmt->close();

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

            respond(['success' => true, 'message' => 'User restored.']);
        }

    default:
        respond(['success' => false, 'error' => 'Unknown action.'], 400);
}

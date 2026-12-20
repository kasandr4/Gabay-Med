<?php
// includes/philhealth.php
// PhilHealth number (PIN) + its verification (2026-12-08,
// sql/philhealth_verification_2026-12-08.sql).
//
// PhilHealth is its own REQUIRED item at sign-up (register.php, Health
// section) - not a Valid ID type. The patient types the 12-digit PIN and
// uploads the PhilHealth ID card (front + back) or the MDR (Member Data
// Record, one page). The front desk checks the number against the document:
//   * at sign-up - staff/id-verification.php (approving marks it verified)
//   * after a change on My Profile - the "PhilHealth changes" tab there
//   * at check-in - "Mark PhilHealth verified" (staff/check-in.php), for
//     numbers that were on file before this existed ("not verified")
// "Correct number" (any of the three) saves the number from the document and
// logs the old and new LAST 4 digits only.
//
// STORAGE: 12 digits only. Shown as 12-345678901-2 (ph_format); lists and
// logs use ph_mask (12-3456•••-2). The full number is for staff, admins and
// doctors - and the patient's own profile.
//
// ANSWER (2026-12-20): the number is optional, but every patient picks one
// of three answers (PH_MEMBERSHIP_*, users.philhealth_membership): has a
// number / member without the number on hand / not a member yet. Saving a
// number always makes it 'has_pin'. ph_membership() reads it.

require_once __DIR__ . '/audit_log.php';

const PH_STATUS_LABELS = [
    'not_verified' => 'Not verified',
    'pending'      => 'Pending verification',
    'verified'     => 'Verified',
];
const PH_DOC_TYPES = [
    'card' => 'PhilHealth ID card (front and back)',
    'mdr'  => 'MDR (Member Data Record)',
];
const PH_FORMAT_ERROR = 'Enter the 12-digit PhilHealth number exactly as printed on your card or MDR.';
const PH_TAKEN_ERROR = 'This PhilHealth number is already registered. Visit the front desk if this is yours.';
// PhilHealth ANSWER (2026-12-20, sql/philhealth_membership_2026-12-20.sql):
// users.philhealth_membership. Booking never asks for the number; the number
// stays optional, but every patient gives one of these three answers (asked
// at Create Account, My Profile, Walk-In Booking and Patient Admission).
// Not the same as philhealth_status (that one is the number's verification).
// The patient's own words (sign-up, My Profile):
const PH_MEMBERSHIP_SELF = [
    'has_pin'       => 'I have my PhilHealth number (PIN)',
    'member_no_pin' => "I'm a member, but I don't have my number right now",
    'not_member'    => "I'm not a PhilHealth member yet",
];
// Staff words (walk-in, check-in, records, reports):
const PH_MEMBERSHIP_LABELS = [
    'has_pin'       => 'Has a PhilHealth number',
    'member_no_pin' => 'Member, no number on hand',
    'not_member'    => 'Not a PhilHealth member yet',
];
const PH_MEMBERSHIP_NONE = 'Not answered yet';
const PH_MEMBERSHIP_ERROR = 'Choose one of the three PhilHealth answers.';

const PH_CHANGE_REJECT_REASONS = [
    'unclear'  => "The PhilHealth document is unclear / the number doesn't match",
    'notyours' => "The document isn't in the patient's name",
    'other'    => 'Other reason',
];

/** Only the digits of what was typed (dashes / spaces dropped). */
function ph_digits(?string $value): string
{
    return preg_replace('/\D/', '', (string) $value);
}

/** Exactly 12 digits (after dropping dashes / spaces). */
function ph_valid(?string $value): bool
{
    return (bool) preg_match('/^\d{12}$/', ph_digits($value));
}

/**
 * The patient's PhilHealth answer: a saved 12-digit number always counts as
 * 'has_pin'; otherwise the saved answer, or null when they never answered.
 * $row needs philhealth_id and philhealth_membership.
 */
function ph_membership(array $row): ?string
{
    if (ph_valid($row['philhealth_id'] ?? '')) {
        return 'has_pin';
    }
    $m = (string) ($row['philhealth_membership'] ?? '');
    return in_array($m, ['member_no_pin', 'not_member'], true) ? $m : null;
}

/** A posted answer, or '' when it isn't one of the three. */
function ph_membership_posted(?string $value): string
{
    $v = trim((string) $value);
    return isset(PH_MEMBERSHIP_LABELS[$v]) ? $v : '';
}

/** Staff label of an answer (null = never answered). */
function ph_membership_label(?string $m): string
{
    return $m !== null && isset(PH_MEMBERSHIP_LABELS[$m]) ? PH_MEMBERSHIP_LABELS[$m] : PH_MEMBERSHIP_NONE;
}

/**
 * What the patient brings on visit day, by answer (dashboard "What to bring",
 * appointment details).
 */
function ph_bring_text(?string $m): string
{
    switch ($m) {
        case 'has_pin':
            return 'PhilHealth ID or MDR';
        case 'member_no_pin':
            return 'PhilHealth ID or MDR, so the front desk can add your number';
        case 'not_member':
            return 'Birth certificate (or marriage certificate), if you want the PhilHealth desk to help you register';
        default:
            return 'PhilHealth ID or MDR, if you have one';
    }
}

/** What the front desk does at Patient Admission, by answer ('' = nothing extra). */
function ph_staff_hint(?string $m): string
{
    switch ($m) {
        case 'member_no_pin':
            return 'If they brought their PhilHealth ID or MDR, type the number from it and mark it verified.';
        case 'not_member':
            return 'If they want to register, send them to the PhilHealth desk (Medical Social Service) with a birth or marriage certificate and a valid ID.';
        case null:
            return 'Ask the patient which one applies and save their answer.';
        default:
            return '';
    }
}

/** Saves an answer for a patient (never over a saved number: that stays has_pin). */
function ph_set_membership(mysqli $conn, int $patientId, string $m): bool
{
    if (!isset(PH_MEMBERSHIP_LABELS[$m])) {
        return false;
    }
    $stmt = $conn->prepare(
        "UPDATE users SET philhealth_membership = IF(philhealth_id IS NOT NULL AND TRIM(philhealth_id) <> '', 'has_pin', ?)
         WHERE user_id = ? AND role = 'patient'"
    );
    $stmt->bind_param('si', $m, $patientId);
    $stmt->execute();
    $ok = $stmt->affected_rows >= 0;
    $stmt->close();
    return $ok;
}

/** "123456789012" -> "12-345678901-2"; anything else is shown as it is. */
function ph_format(?string $value): string
{
    $d = ph_digits($value);
    if (strlen($d) !== 12) {
        return trim((string) $value);
    }
    return substr($d, 0, 2) . '-' . substr($d, 2, 9) . '-' . substr($d, 11, 1);
}

/** For lists and logs: "12-3456•••-2". */
function ph_mask(?string $value): string
{
    $d = ph_digits($value);
    if (strlen($d) !== 12) {
        return $d === '' ? '' : str_repeat('•', max(0, strlen($d) - 1)) . substr($d, -1);
    }
    return substr($d, 0, 2) . '-' . substr($d, 2, 4) . '•••-' . substr($d, 11, 1);
}

function ph_last4(?string $value): string
{
    $d = ph_digits($value);
    return $d === '' ? '(none)' : '••••' . substr($d, -4);
}

/** The "Verified" / "Pending verification" badge ('' for not verified: no badge). */
function ph_badge(?string $status): string
{
    if ($status === 'verified') {
        return '<span class="ph-badge ph-badge-ok" title="Checked against the PhilHealth card or MDR">&#10003; Verified</span>';
    }
    if ($status === 'pending') {
        return '<span class="ph-badge ph-badge-wait">Pending verification</span>';
    }
    return '';
}

/**
 * Is this PIN already on another patient record (not archived) or on a
 * sign-up still in progress? Compares digits, so numbers saved the old way
 * (with dashes) count too. Never says whose.
 */
function ph_taken(mysqli $conn, string $digits, int $exceptUserId = 0, int $exceptRequestId = 0): bool
{
    if ($digits === '') {
        return false;
    }
    $stmt = $conn->prepare(
        "SELECT 1 FROM users
         WHERE REPLACE(REPLACE(philhealth_id, '-', ''), ' ', '') = ? AND user_id <> ? AND archived_at IS NULL LIMIT 1"
    );
    $stmt->bind_param('si', $digits, $exceptUserId);
    $stmt->execute();
    $taken = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    if ($taken) {
        return true;
    }
    // Sign-ups in progress (same rule as reg_pending_holds: an unverified one
    // only holds it for 24 hours).
    $stmt = $conn->prepare(
        "SELECT 1 FROM registration_requests
         WHERE REPLACE(REPLACE(philhealth_id, '-', ''), ' ', '') = ? AND request_id <> ?
           AND (status = 'id_pending' OR (status = 'email_pending' AND created_at >= NOW() - INTERVAL 24 HOUR)) LIMIT 1"
    );
    $stmt->bind_param('si', $digits, $exceptRequestId);
    $stmt->execute();
    $taken = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    return $taken;
}

/**
 * Checks a PIN typed by STAFF from the document ("Correct number" / "Mark
 * PhilHealth verified"). Returns [digits, null] or [null, error].
 */
function ph_check_staff_number(mysqli $conn, string $typed, int $exceptUserId, int $exceptRequestId): array
{
    $d = ph_digits($typed);
    if (strlen($d) !== 12) {
        return [null, 'Type the 12-digit PhilHealth number exactly as printed on the card or MDR.'];
    }
    if (ph_taken($conn, $d, $exceptUserId, $exceptRequestId)) {
        return [null, 'That PhilHealth number is already on another patient record or sign-up. Check the document again, or ask an admin.'];
    }
    return [$d, null];
}

/** Audit log of a corrected number: old and new LAST 4 digits only. */
function ph_log_correction(mysqli $conn, int $staffId, string $where, string $old, string $new, ?int $patientId = null): void
{
    write_audit_log(
        $conn,
        $staffId,
        'staff',
        'philhealth_number_corrected',
        'accounts',
        "{$where}: PhilHealth number corrected from the document - " . ph_last4($old) . ' -> ' . ph_last4($new) . '.',
        $patientId
    );
}

/**
 * Marks a patient's number verified (check-in, or the PhilHealth changes
 * tab). $corrected = the number typed from the document, or '' to keep the
 * one on file. Returns ['ok' => bool, 'error' => string, 'corrected' => bool].
 */
function ph_mark_verified(mysqli $conn, int $patientId, int $staffId, string $corrected, string $where): array
{
    $stmt = $conn->prepare("SELECT user_id, first_name, last_name, philhealth_id, philhealth_status FROM users WHERE user_id = ? AND role = 'patient' AND archived_at IS NULL");
    $stmt->bind_param('i', $patientId);
    $stmt->execute();
    $p = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$p) {
        return ['ok' => false, 'error' => 'Patient not found.', 'corrected' => false];
    }
    $old = ph_digits($p['philhealth_id']);
    $new = $old;
    if (trim($corrected) !== '') {
        [$new, $err] = ph_check_staff_number($conn, $corrected, $patientId, 0);
        if ($err !== null) {
            return ['ok' => false, 'error' => $err, 'corrected' => false];
        }
    } elseif (strlen($old) !== 12) {
        return ['ok' => false, 'error' => 'There is no valid 12-digit PhilHealth number on file. Type the number from the card or MDR.', 'corrected' => false];
    }
    $stmt = $conn->prepare(
        "UPDATE users SET philhealth_id = ?, philhealth_status = 'verified', philhealth_verified_by = ?, philhealth_verified_at = NOW(),
                philhealth_reviewed_at = NOW(), philhealth_reject_reason = NULL, philhealth_membership = 'has_pin'
         WHERE user_id = ?"
    );
    $stmt->bind_param('sii', $new, $staffId, $patientId);
    $stmt->execute();
    $stmt->close();
    $who = trim($p['first_name'] . ' ' . $p['last_name']);
    if ($new !== $old) {
        ph_log_correction($conn, $staffId, "{$where} ({$who})", $old, $new, $patientId);
    }
    write_audit_log($conn, $staffId, 'staff', 'philhealth_verified', 'accounts', "{$where}: PhilHealth number " . ph_mask($new) . " of {$who} verified against the card / MDR.", $patientId);
    return ['ok' => true, 'error' => '', 'corrected' => $new !== $old, 'patient' => $p];
}

/** PhilHealth change sent from My Profile, not verified: reason shown to the patient. */
function ph_change_reject(mysqli $conn, int $patientId, int $staffId, string $reasonKey, string $note): array
{
    if (!isset(PH_CHANGE_REJECT_REASONS[$reasonKey])) {
        return ['ok' => false, 'error' => 'Choose a reason.'];
    }
    $note = trim(mb_substr($note, 0, 180));
    if ($reasonKey === 'other' && $note === '') {
        return ['ok' => false, 'error' => 'Type the reason for "Other reason".'];
    }
    $reason = $reasonKey === 'other' ? $note : PH_CHANGE_REJECT_REASONS[$reasonKey] . ($note !== '' ? ' - ' . $note : '');
    $stmt = $conn->prepare(
        "UPDATE users SET philhealth_status = 'not_verified', philhealth_reviewed_at = NOW(), philhealth_reject_reason = ?
         WHERE user_id = ? AND philhealth_status = 'pending'"
    );
    $stmt->bind_param('si', $reason, $patientId);
    $stmt->execute();
    $done = $stmt->affected_rows === 1;
    $stmt->close();
    return $done ? ['ok' => true, 'error' => '', 'reason' => $reason] : ['ok' => false, 'error' => 'This PhilHealth change is no longer waiting.'];
}

/**
 * The 30-day rule for documents sent from My Profile: deleted
 * REG_KEEP_ID_DAYS after the front desk's decision (called by reg_cleanup).
 */
function ph_cleanup_user_files(mysqli $conn, string $dir, int $days): void
{
    $res = $conn->query(
        "SELECT user_id, philhealth_front_path, philhealth_back_path FROM users
         WHERE philhealth_status <> 'pending' AND philhealth_reviewed_at < NOW() - INTERVAL {$days} DAY
           AND (philhealth_front_path IS NOT NULL OR philhealth_back_path IS NOT NULL)"
    );
    while ($res && ($r = $res->fetch_assoc())) {
        foreach (['philhealth_front_path', 'philhealth_back_path'] as $k) {
            if (!empty($r[$k]) && is_file($dir . '/' . basename($r[$k]))) {
                @unlink($dir . '/' . basename($r[$k]));
            }
        }
        $conn->query("UPDATE users SET philhealth_front_path = NULL, philhealth_front_mime = NULL, philhealth_back_path = NULL, philhealth_back_mime = NULL WHERE user_id = " . (int) $r['user_id']);
    }
}

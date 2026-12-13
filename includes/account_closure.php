<?php
// includes/account_closure.php
//
// "Close my account" (2026-12-06, sql/account_closure_2026-12-06.sql).
// A patient asks on patient/profile.php; an admin approves or rejects in
// User Management ("Closure requests" view, admin/includes/records/user-closures.php,
// actions in admin/user-management-actions.php).
//
// Approving ARCHIVES the login through um_archive_user() - the same thing
// the Archive button does. Nothing is deleted: appointments, consultations,
// prescriptions, lab results and confinements stay, as DOH record retention
// requires, and still show in Patient Records and the reports. An archived
// account can't sign in (login.php) and an open session is ended
// (require_active_patient(), includes/auth_guard.php).
//
// Closing is refused while the patient (or a child under their account)
// has an upcoming booked appointment or an active confinement - checked when
// the patient asks AND again when the admin approves.

const AC_REASONS = [
    'not_needed' => 'No longer needed',
    'moved_away' => 'Moved away',
    'privacy'    => 'Privacy concern',
    'other'      => 'Other',
];

const AC_STATUS_LABELS = [
    'pending'   => 'Pending',
    'approved'  => 'Approved',
    'rejected'  => 'Rejected',
    'cancelled' => 'Cancelled',
];

const AC_NOTE_MAX = 500;

/** The patient's pending request, or null. */
function ac_pending(mysqli $conn, int $userId): ?array
{
    $stmt = $conn->prepare("SELECT * FROM account_closure_requests WHERE user_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** The patient's most recent request that an admin decided (to show a rejection), or null. */
function ac_latest_decided(mysqli $conn, int $userId): ?array
{
    $stmt = $conn->prepare("SELECT * FROM account_closure_requests WHERE user_id = ? AND status IN ('approved', 'rejected') ORDER BY id DESC LIMIT 1");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/**
 * Reasons the account can't be closed right now (empty = it can).
 * Looks at the patient and the children under their account (family
 * members without a login of their own): an upcoming booked appointment
 * (pending / confirmed, not yet over) or a confinement not yet discharged.
 */
function ac_blockers(mysqli $conn, int $userId): array
{
    $ids = [$userId];
    $stmt = $conn->prepare("SELECT user_id FROM users WHERE guardian_id = ? AND password IS NULL AND archived_at IS NULL");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_NUM) as $r) {
        $ids[] = (int) $r[0];
    }
    $stmt->close();
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $types = str_repeat('i', count($ids));
    $out = [];

    $stmt = $conn->prepare(
        "SELECT a.patient_id, a.slot_start, d.department_name
         FROM appointments a
         LEFT JOIN departments d ON d.department_id = a.department_id
         WHERE a.patient_id IN ($marks) AND a.status IN ('pending', 'confirmed') AND a.slot_end >= NOW()
         ORDER BY a.slot_start"
    );
    $stmt->bind_param($types, ...$ids);
    $stmt->execute();
    $appts = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    if ($appts) {
        $first = $appts[0];
        $who = (int) $first['patient_id'] === $userId ? 'You have' : 'A family member under your account has';
        $more = count($appts) > 1 ? ' (and ' . (count($appts) - 1) . ' more)' : '';
        $out[] = $who . ' a booked appointment on ' . date('F j, Y \a\t g:i A', strtotime($first['slot_start']))
            . ($first['department_name'] ? ' (' . $first['department_name'] . ')' : '') . $more
            . '. Cancel it or wait until it is over, then ask again.';
    }

    $stmt = $conn->prepare("SELECT patient_id, date_confined FROM confinements WHERE patient_id IN ($marks) AND discharge_date IS NULL LIMIT 1");
    $stmt->bind_param($types, ...$ids);
    $stmt->execute();
    $conf = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($conf) {
        $who = (int) $conf['patient_id'] === $userId ? 'You are' : 'A family member under your account is';
        $out[] = $who . ' confined in the hospital (since ' . date('F j, Y', strtotime($conf['date_confined']))
            . '). The account can be closed after discharge.';
    }
    return $out;
}

/**
 * Sends a new request. Returns null on success or the message to show.
 * The password must already have been checked by the caller.
 */
function ac_request(mysqli $conn, int $userId, string $reason, string $note): ?string
{
    if (!isset(AC_REASONS[$reason])) {
        return 'Please choose a reason.';
    }
    $note = trim($note);
    if (mb_strlen($note) > AC_NOTE_MAX) {
        return 'The note can be at most ' . AC_NOTE_MAX . ' characters.';
    }
    if (ac_pending($conn, $userId)) {
        return 'You already sent a request. You can cancel it below.';
    }
    if ($b = ac_blockers($conn, $userId)) {
        return 'Your account can\'t be closed right now. ' . implode(' ', $b);
    }
    $noteVal = $note !== '' ? $note : null;
    try {
        $stmt = $conn->prepare("INSERT INTO account_closure_requests (user_id, reason, note) VALUES (?, ?, ?)");
        $stmt->bind_param('iss', $userId, $reason, $noteVal);
        $stmt->execute();
        $stmt->close();
    } catch (mysqli_sql_exception $e) {
        if ($e->getCode() === 1062) { // a second tab sent one at the same moment
            return 'You already sent a request. You can cancel it below.';
        }
        throw $e;
    }
    return null;
}

/** Cancels the patient's own pending request. True when one was cancelled. */
function ac_cancel(mysqli $conn, int $userId): bool
{
    $stmt = $conn->prepare("UPDATE account_closure_requests SET status = 'cancelled' WHERE user_id = ? AND status = 'pending'");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $n = $stmt->affected_rows;
    $stmt->close();
    return $n > 0;
}

/** One request with the patient's name and email, for the admin side. */
function ac_load(mysqli $conn, int $id): ?array
{
    $stmt = $conn->prepare(
        "SELECT r.*, u.first_name, u.last_name, u.email, u.username, u.archived_at
         FROM account_closure_requests r JOIN users u ON u.user_id = r.user_id
         WHERE r.id = ?"
    );
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/**
 * Emails the patient the admin's decision (existing mailer, includes/mailer.php).
 * Returns true when sent; a missing email or a mail failure just returns false.
 */
function ac_email_result(array $req, bool $approved, string $reviewNote = ''): bool
{
    require_once __DIR__ . '/mailer.php';
    require_once __DIR__ . '/hospital_info.php';
    $email = trim((string) ($req['email'] ?? ''));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $when = date('F j, Y', strtotime((string) $req['requested_at']));
    $contact = hospital_detail('phone');
    if ($approved) {
        $subject = 'Your GabayMed account has been closed';
        $body = '<p>Hi ' . $h($req['first_name']) . ',</p>'
            . '<p>Your request of ' . $h($when) . ' to close your GabayMed account was approved. You can no longer sign in.</p>'
            . '<p>Your medical records stay with the hospital as the law requires. You can still be seen at the hospital, and you can ask for copies of your records at the records section.</p>'
            . '<p>If you want your account opened again, please contact the hospital' . ($contact !== HOSPITAL_TBC ? ' at ' . $h($contact) : '') . '.</p>';
    } else {
        $subject = 'Your GabayMed account closure request';
        $body = '<p>Hi ' . $h($req['first_name']) . ',</p>'
            . '<p>Your request of ' . $h($when) . ' to close your GabayMed account was not approved, so your account stays open.</p>'
            . ($reviewNote !== '' ? '<p><b>Reason:</b> ' . nl2br($h($reviewNote)) . '</p>' : '')
            . '<p>You can sign in as usual and send a new request from your profile at any time.</p>';
    }
    $body .= '<p>- GabayMed, ' . $h(hospital_detail('name')) . '</p>';
    try {
        return send_email($email, trim($req['first_name'] . ' ' . $req['last_name']), $subject, $body);
    } catch (Throwable $e) {
        error_log('account closure email failed: ' . $e->getMessage());
        return false;
    }
}

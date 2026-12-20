<?php
// patient/philhealth-actions.php
// My Profile > PhilHealth (2026-12-08, includes/philhealth.php): a patient
// changes (or adds) their PhilHealth number. It needs a new PhilHealth ID card
// (front + back) or MDR (one page), with the same checks and folder as the
// sign-up ID scans (reg_store_id_file, uploads/valid_ids/). The number is
// saved as 12 digits with status "pending verification" and shows on the front
// desk's ID Verification > PhilHealth changes until they verify it (or not,
// with a reason the patient sees). A number on another record or sign-up is
// refused without saying whose. A document still waiting from an earlier
// change is replaced (and its files deleted).
//
// action=membership (2026-12-20): a patient with no number on file saves
// their PhilHealth answer ("I'm a member, but I don't have my number right
// now" / "I'm not a PhilHealth member yet"). Adding a number (action=change)
// makes it "has a number" by itself.

require_once '../includes/auth_guard.php';
require_role('patient');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/registration.php'; // reg_store_id_file, reg_delete_files, REG_ID_DIR
require_once '../includes/notifications.php';

$to = 'profile.php#philhealth';
$action = (string) ($_POST['action'] ?? '');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !in_array($action, ['change', 'membership'], true)) {
    header('Location: ' . $to);
    exit;
}
require_csrf($to, 'ph_flash');

function ph_done(string $type, string $message): void
{
    $_SESSION['ph_flash'] = ['type' => $type, 'message' => $message];
    header('Location: profile.php#philhealth');
    exit;
}

$userId = (int) $_SESSION['user_id'];

if ($action === 'membership') {
    $answer = ph_membership_posted($_POST['ph_membership'] ?? '');
    if (!in_array($answer, ['member_no_pin', 'not_member'], true)) {
        ph_done('error', PH_MEMBERSHIP_ERROR);
    }
    ph_set_membership($conn, $userId, $answer);
    write_audit_log($conn, $userId, 'patient', 'philhealth_answer_saved', 'accounts', 'PhilHealth answer saved on My Profile: ' . PH_MEMBERSHIP_LABELS[$answer] . '.', $userId);
    ph_done('success', 'Saved. You can add your PhilHealth number here any time.');
}

$typed = trim((string) ($_POST['philhealth_id'] ?? ''));
if (!ph_valid($typed) || !preg_match('/^[\d\s-]+$/', $typed)) {
    ph_done('error', PH_FORMAT_ERROR);
}
$pin = ph_digits($typed);
if (ph_taken($conn, $pin, $userId, 0)) {
    ph_done('error', PH_TAKEN_ERROR);
}
$docType = (string) ($_POST['ph_doc_type'] ?? '');
if (!isset(PH_DOC_TYPES[$docType])) {
    ph_done('error', 'Choose what you are uploading: your PhilHealth ID card or your MDR.');
}

// Files: card = front + back (both required), MDR = one page.
if ($docType === 'card') {
    $front = reg_store_id_file($_FILES['ph_front'] ?? null, true, 'front', 'your PhilHealth ID card');
    $back = is_string($front) ? null : reg_store_id_file($_FILES['ph_back'] ?? null, true, 'back', 'your PhilHealth ID card');
} else {
    $front = reg_store_id_file($_FILES['ph_mdr'] ?? null, true, 'page', 'your MDR');
    $back = null;
}
if (is_string($front) || is_string($back)) {
    if (is_array($front)) {
        reg_delete_files(['philhealth_front_path' => $front[0]]);
    }
    ph_done('error', is_string($front) ? $front : $back);
}

$stmt = $conn->prepare("SELECT first_name, last_name, philhealth_id, philhealth_front_path, philhealth_back_path FROM users WHERE user_id = ?");
$stmt->bind_param('i', $userId);
$stmt->execute();
$before = $stmt->get_result()->fetch_assoc();
$stmt->close();

$backName = $back[0] ?? null;
$backMime = $back[1] ?? null;
$stmt = $conn->prepare(
    "UPDATE users SET philhealth_id = ?, philhealth_status = 'pending', philhealth_verified_by = NULL, philhealth_verified_at = NULL,
            philhealth_doc_type = ?, philhealth_front_path = ?, philhealth_front_mime = ?, philhealth_back_path = ?, philhealth_back_mime = ?,
            philhealth_submitted_at = NOW(), philhealth_reviewed_at = NULL, philhealth_reject_reason = NULL,
            philhealth_membership = 'has_pin'
     WHERE user_id = ?"
);
$stmt->bind_param('ssssssi', $pin, $docType, $front[0], $front[1], $backName, $backMime, $userId);
if (!$stmt->execute()) {
    reg_delete_files(['philhealth_front_path' => $front[0], 'philhealth_back_path' => $backName]);
    ph_done('error', 'Something went wrong while saving. Please try again.');
}
$stmt->close();
// The previous document (if any) is no longer needed.
reg_delete_files(['philhealth_front_path' => $before['philhealth_front_path'] ?? null, 'philhealth_back_path' => $before['philhealth_back_path'] ?? null]);

$who = trim(($before['first_name'] ?? '') . ' ' . ($before['last_name'] ?? ''));
write_audit_log(
    $conn,
    $userId,
    'patient',
    'philhealth_change_requested',
    'accounts',
    "PhilHealth number changed on My Profile (" . ph_last4($before['philhealth_id'] ?? '') . ' -> ' . ph_last4($pin) . ") with a new " . ($docType === 'mdr' ? 'MDR' : 'PhilHealth ID card') . ' - pending verification.',
    $userId
);
$fd = $conn->query("SELECT user_id FROM users WHERE role = 'staff' AND staff_type = 'front_desk' AND is_active = 1");
while ($fd && ($r = $fd->fetch_row())) {
    create_notification($conn, (int) $r[0], "{$who} changed their PhilHealth number - please check the new card / MDR.", 'id-verification.php?tab=philhealth', 'info');
}
ph_done('success', 'Sent. Your PhilHealth number shows as "Pending verification" until the front desk checks it.');

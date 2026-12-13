<?php
// staff/id-verification-actions.php
// Front desk decision on an online sign-up (2026-10-14, 058_signup_verification.sql):
//   approve - creates the patient account (or links the walk-in record with
//             the same mobile number), optionally verifies a Senior / PWD
//             priority lane from the ID, and emails "your account is ready".
//   reject  - saves the reason and emails it; they sign up again.
// Logic in includes/registration.php (reg_approve / reg_reject).
//
// Photo changes tab (2026-12-05, includes/profile_photos.php):
//   photo_approve - the patient's requested photo replaces their current one
//   photo_reject  - with a reason the patient sees; the new photo is deleted
//
// PhilHealth (2026-12-08, includes/philhealth.php):
//   approve           - every check box must be posted ticked: real ID, selfie
//                       (when there is one), name and birthdate, ID number,
//                       PhilHealth number (when a document was uploaded).
//                       The browser keeps Approve off until then; this is the
//                       same rule on the server.
//   ph_correct        - "Correct number" on a sign-up waiting for review: the
//                       number from the card / MDR is saved at once, logged
//                       with the old and new LAST 4 digits; the PhilHealth
//                       check then counts as ticked.
//   ph_change_verify  - PhilHealth changes tab: verified (optionally with a
//                       corrected number, same log)
//   ph_change_reject  - PhilHealth changes tab: not verified, with a reason
//                       the patient sees on My Profile

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('front_desk');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/audit_log.php';
require_once '../includes/registration.php';
require_once '../includes/notifications.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: id-verification.php');
    exit;
}
$action = $_POST['action'] ?? '';
$tabFor = ['photo_approve' => 'photos', 'photo_reject' => 'photos', 'ph_change_verify' => 'philhealth', 'ph_change_reject' => 'philhealth'];
require_csrf(isset($tabFor[$action]) ? 'id-verification.php?tab=' . $tabFor[$action] : 'id-verification.php', 'idv_flash');

$staffId = (int) $_SESSION['user_id'];
$requestId = (int) ($_POST['request_id'] ?? 0);
$back = 'id-verification.php?id=' . $requestId . '#review';

function idv_done(string $type, string $message, string $to): void
{
    $_SESSION['idv_flash'] = ['type' => $type, 'message' => $message];
    header('Location: ' . $to);
    exit;
}

if ($action === 'approve') {
    // Every check, on the server too (2026-12-08).
    $req = reg_load($conn, $requestId);
    if (!$req || $req['status'] !== 'id_pending') {
        idv_done('error', 'This sign-up is no longer waiting for an ID check.', $back);
    }
    $must = ['chk_valid' => 'the ID is real and valid', 'chk_name' => 'name and birthdate match', 'chk_idnum' => 'the ID number matches the card'];
    if (!empty($req['selfie_path'])) {
        $must['chk_selfie'] = 'the selfie matches the ID photo';
    }
    if (!empty($req['philhealth_doc_type'])) {
        $must['chk_ph'] = 'the PhilHealth number matches the card / MDR';
    }
    $missing = array_values(array_filter($must, fn($label, $key) => ($_POST[$key] ?? '') !== '1', ARRAY_FILTER_USE_BOTH));
    if ($missing) {
        idv_done('error', 'Tick every check before approving - missing: ' . implode('; ', $missing) . '.', $back);
    }

    $res = reg_approve($conn, $requestId, $staffId, !empty($_POST['verify_priority']));
    if ($res['ok']) {
        $r = $res['request'];
        $who = trim($r['first_name'] . ' ' . $r['last_name']);
        write_audit_log(
            $conn,
            $staffId,
            'staff',
            'signup_approved',
            'accounts',
            "{$r['request_no']}: valid ID ({$r['id_type']}) checked - account " . ($res['linked'] ? 'linked to the walk-in record' : 'created') . " for {$who} ({$r['username']})."
                . ($res['philhealth_verified'] ? ' PhilHealth number ' . ph_mask($r['philhealth_id']) . ' verified against the ' . ($r['philhealth_doc_type'] === 'mdr' ? 'MDR' : 'card') . '.' : ''),
            $res['user_id']
        );
        idv_done('success', "{$r['request_no']} approved - {$who}'s account is " . ($res['linked'] ? 'linked to their walk-in record' : 'created') . '. They were emailed that they can sign in.', 'id-verification.php');
    }
    idv_done('error', $res['error'], $back);
}

if ($action === 'reject') {
    $res = reg_reject($conn, $requestId, $staffId, (string) ($_POST['reason'] ?? ''), (string) ($_POST['note'] ?? ''));
    if ($res['ok']) {
        $r = $res['request'];
        write_audit_log(
            $conn,
            $staffId,
            'staff',
            'signup_rejected',
            'accounts',
            "{$r['request_no']}: sign-up of {$r['first_name']} {$r['last_name']} rejected - {$res['reason']}."
        );
        idv_done('success', "{$r['request_no']} rejected. The reason was emailed to them.", 'id-verification.php');
    }
    idv_done('error', $res['error'], $back);
}

if ($action === 'ph_correct') {
    $req = reg_load($conn, $requestId);
    if (!$req || $req['status'] !== 'id_pending' || empty($req['philhealth_doc_type'])) {
        idv_done('error', 'This sign-up is no longer waiting for an ID check.', $back);
    }
    // The walk-in record this sign-up links to is the same person, so its number doesn't count as taken.
    [$new, $err] = ph_check_staff_number($conn, (string) ($_POST['philhealth_id'] ?? ''), (int) ($req['guest_user_id'] ?? 0), $requestId);
    if ($err !== null) {
        idv_done('error', $err, $back);
    }
    $old = ph_digits($req['philhealth_id']);
    $stmt = $conn->prepare(
        "UPDATE registration_requests SET philhealth_id = ?, philhealth_corrected_by = ?, philhealth_corrected_at = NOW()
         WHERE request_id = ? AND status = 'id_pending'"
    );
    $stmt->bind_param('sii', $new, $staffId, $requestId);
    $stmt->execute();
    $stmt->close();
    ph_log_correction($conn, $staffId, (string) $req['request_no'], $old, $new);
    idv_done('success', $new === $old
        ? 'The number is the same as the one typed - nothing changed; the PhilHealth check is ticked.'
        : 'PhilHealth number corrected (' . ph_last4($old) . ' to ' . ph_last4($new) . ') and logged. The PhilHealth check is ticked.', $back);
}

if ($action === 'ph_change_verify' || $action === 'ph_change_reject') {
    $patientId = (int) ($_POST['patient_id'] ?? 0);
    $to = 'id-verification.php?tab=philhealth';
    $stmt = $conn->prepare("SELECT first_name, last_name, philhealth_status FROM users WHERE user_id = ? AND role = 'patient'");
    $stmt->bind_param('i', $patientId);
    $stmt->execute();
    $p = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$p || $p['philhealth_status'] !== 'pending') {
        idv_done('error', 'This PhilHealth change is no longer waiting.', $to);
    }
    $who = trim($p['first_name'] . ' ' . $p['last_name']);
    if ($action === 'ph_change_verify') {
        $fixed = trim((string) ($_POST['philhealth_id'] ?? ''));
        if ($fixed === '' && ($_POST['chk_ph'] ?? '') !== '1') {
            idv_done('error', 'Tick "The PhilHealth number matches", or type the number from the document under "Correct number".', $to);
        }
        $res = ph_mark_verified($conn, $patientId, $staffId, $fixed, 'PhilHealth change (My Profile)');
        if (!$res['ok']) {
            idv_done('error', $res['error'], $to);
        }
        create_notification($conn, $patientId, 'The front desk verified your PhilHealth number.', 'profile.php', 'success');
        idv_done('success', "{$who}'s PhilHealth number is verified" . ($res['corrected'] ? ' (corrected from the document and logged)' : '') . '.', $to);
    }
    $res = ph_change_reject($conn, $patientId, $staffId, (string) ($_POST['reason'] ?? ''), (string) ($_POST['note'] ?? ''));
    if (!$res['ok']) {
        idv_done('error', $res['error'], $to);
    }
    write_audit_log($conn, $staffId, 'staff', 'philhealth_not_verified', 'accounts', "PhilHealth change of {$who} not verified - {$res['reason']}.", $patientId);
    create_notification($conn, $patientId, "Your PhilHealth number couldn't be verified: {$res['reason']}. Please upload your card or MDR again on My Profile.", 'profile.php', 'warning');
    idv_done('success', "{$who}'s PhilHealth change was marked not verified. They see the reason on My Profile.", $to);
}

if ($action === 'photo_approve' || $action === 'photo_reject') {
    $photoRequestId = (int) ($_POST['photo_request_id'] ?? 0);
    $res = $action === 'photo_approve'
        ? pp_request_approve($conn, $photoRequestId, $staffId)
        : pp_request_reject($conn, $photoRequestId, $staffId, (string) ($_POST['reason'] ?? ''), (string) ($_POST['note'] ?? ''));
    if ($res['ok']) {
        $patientId = (int) $res['request']['patient_id'];
        $p = pp_patient($conn, $patientId);
        $who = $p ? trim($p['first_name'] . ' ' . $p['last_name']) : "patient #{$patientId}";
        write_audit_log(
            $conn,
            $staffId,
            'staff',
            $action === 'photo_approve' ? 'profile_photo_change_approved' : 'profile_photo_change_rejected',
            'accounts',
            $action === 'photo_approve'
                ? "Approved {$who}'s new profile photo (request #{$photoRequestId})."
                : "Rejected {$who}'s new profile photo (request #{$photoRequestId}) - {$res['reason']}.",
            $patientId
        );
        $_SESSION['idv_flash'] = ['type' => 'success', 'message' => $action === 'photo_approve'
            ? "{$who}'s new photo is approved and now shows everywhere."
            : "{$who}'s new photo was rejected. They keep their current photo and see the reason."];
    } else {
        $_SESSION['idv_flash'] = ['type' => 'error', 'message' => $res['error']];
    }
    header('Location: id-verification.php?tab=photos');
    exit;
}

header('Location: id-verification.php');

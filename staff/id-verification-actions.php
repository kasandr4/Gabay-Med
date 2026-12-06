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

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('front_desk');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/audit_log.php';
require_once '../includes/registration.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: id-verification.php');
    exit;
}
require_csrf(($_POST['action'] ?? '') === 'photo_approve' || ($_POST['action'] ?? '') === 'photo_reject' ? 'id-verification.php?tab=photos' : 'id-verification.php', 'idv_flash');

$staffId = (int) $_SESSION['user_id'];
$requestId = (int) ($_POST['request_id'] ?? 0);
$action = $_POST['action'] ?? '';
$back = 'id-verification.php?id=' . $requestId . '#review';

if ($action === 'approve') {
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
            "{$r['request_no']}: valid ID ({$r['id_type']}) checked - account " . ($res['linked'] ? 'linked to the walk-in record' : 'created') . " for {$who} ({$r['username']}).",
            $res['user_id']
        );
        $_SESSION['idv_flash'] = ['type' => 'success', 'message' => "{$r['request_no']} approved - {$who}'s account is " . ($res['linked'] ? 'linked to their walk-in record' : 'created') . '. They were emailed that they can sign in.'];
        header('Location: id-verification.php');
        exit;
    }
    $_SESSION['idv_flash'] = ['type' => 'error', 'message' => $res['error']];
    header('Location: ' . $back);
    exit;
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
        $_SESSION['idv_flash'] = ['type' => 'success', 'message' => "{$r['request_no']} rejected. The reason was emailed to them."];
        header('Location: id-verification.php');
        exit;
    }
    $_SESSION['idv_flash'] = ['type' => 'error', 'message' => $res['error']];
    header('Location: ' . $back);
    exit;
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

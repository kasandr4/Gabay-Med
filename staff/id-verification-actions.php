<?php
// staff/id-verification-actions.php
// Front desk decision on an online sign-up (2026-10-14, 058_signup_verification.sql):
//   approve - creates the patient account (or links the walk-in record with
//             the same mobile number), optionally verifies a Senior / PWD
//             priority lane from the ID, and emails "your account is ready".
//   reject  - saves the reason and emails it; they sign up again.
// Logic in includes/registration.php (reg_approve / reg_reject).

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
require_csrf('id-verification.php');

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

header('Location: id-verification.php');

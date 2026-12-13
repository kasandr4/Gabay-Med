<?php
// patient/profile-photo-actions.php
// The patient asks for a new profile photo from My Profile, or cancels that
// request (2026-12-05, sql/profile_photos_2026-12-05.sql,
// includes/profile_photos.php). The current photo stays until the front
// desk approves the new one on ID Verification > Photo changes.
//
//   POST action=request + photo (file from the camera or file button) + consent
//   POST action=cancel
// Normal form posts; the result comes back as a flash on profile.php#photo.

require_once '../includes/auth_guard.php';
require_role('patient');
require_once '../config/db.php';
require_active_patient($conn);
require_once '../includes/csrf.php';
require_once '../includes/audit_log.php';
require_once '../includes/profile_photos.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: profile.php#photo');
    exit;
}
// A file larger than post_max_size arrives with an empty $_POST (no token).
if (empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $_SESSION['pp_flash'] = ['type' => 'error', 'message' => 'The photo is too large - up to 5 MB.'];
    header('Location: profile.php#photo');
    exit;
}
require_csrf('profile.php#photo', 'pp_flash');

$me = (int) $_SESSION['user_id'];
$action = (string) ($_POST['action'] ?? '');

if ($action === 'request') {
    if (empty($_POST['photo_consent'])) {
        $_SESSION['pp_flash'] = ['type' => 'error', 'message' => 'Please agree that your photo is kept with your hospital record.'];
        header('Location: profile.php#photo');
        exit;
    }
    // From the camera button or the file button, whichever was used.
    $file = $_FILES['photo'] ?? null;
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE && isset($_FILES['photo_camera'])) {
        $file = $_FILES['photo_camera'];
    }
    $res = pp_request_create($conn, $me, $file);
    if ($res['ok']) {
        write_audit_log($conn, $me, 'patient', 'profile_photo_change_requested', 'accounts', 'Asked to change their profile photo.', $me);
        $_SESSION['pp_flash'] = ['type' => 'success', 'message' => 'Your new photo was sent. The front desk will review it; your current photo stays until then.'];
    } else {
        $_SESSION['pp_flash'] = ['type' => 'error', 'message' => $res['error']];
    }
} elseif ($action === 'cancel') {
    if (pp_request_cancel($conn, $me)) {
        write_audit_log($conn, $me, 'patient', 'profile_photo_change_cancelled', 'accounts', 'Cancelled their profile photo change request.', $me);
        $_SESSION['pp_flash'] = ['type' => 'success', 'message' => 'Request cancelled. Your current photo stays.'];
    } else {
        $_SESSION['pp_flash'] = ['type' => 'error', 'message' => 'There is no photo change waiting to cancel.'];
    }
}

header('Location: profile.php#photo');
exit;

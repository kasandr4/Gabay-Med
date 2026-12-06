<?php
// admin/patient-photo-actions.php
// Admins can VIEW patient photos but not change them (2026-12-05 revision).
// This endpoint used to replace / remove a photo from the "Patient photo &
// ID" pop-up; it now refuses every request with 403, so an old page, a
// saved request or a hand-made POST can't change a photo.
//
// Who can change a photo instead (includes/profile_photos.php):
//   * the front desk, in person: add one, or take a new one with the
//     patient present (staff/walk-in.php, camera pop-up + quality checks)
//   * the patient: request a change on My Profile, approved by the front
//     desk on ID Verification -> Photo changes
// A photo is never deleted without a new one taking its place.
//
// Named *-actions.php so includes/auth_guard.php answers an expired session
// or another role with JSON too.

require_once '../includes/auth_guard.php';
require_role('admin');

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
http_response_code(403);
echo json_encode([
    'success' => false,
    'error'   => 'Admins can view patient photos but not change them.',
]);

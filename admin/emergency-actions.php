<?php
// admin/emergency-actions.php
// "Report emergency for this doctor" from Doctor Schedules (2026-12-12).
// Admin only. Logic: includes/doctor_emergency_endpoint.php.

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';

$DE_ACTOR = ['id' => (int) $_SESSION['user_id'], 'role' => 'admin'];
$DE_DOCTOR_ID = ctype_digit((string) ($_POST['doctor_id'] ?? '')) ? (int) $_POST['doctor_id'] : 0;
require '../includes/doctor_emergency_endpoint.php';

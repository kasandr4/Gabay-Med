<?php
// staff/emergency-actions.php
// "Report emergency for this doctor" from the front desk's Doctor
// Availability > View day panel (2026-12-12). Front desk only.
// Logic: includes/doctor_emergency_endpoint.php.

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('front_desk');
require_once '../config/db.php';

$DE_ACTOR = ['id' => (int) $_SESSION['user_id'], 'role' => 'staff'];
$DE_DOCTOR_ID = ctype_digit((string) ($_POST['doctor_id'] ?? '')) ? (int) $_POST['doctor_id'] : 0;
require '../includes/doctor_emergency_endpoint.php';

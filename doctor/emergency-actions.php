<?php
// doctor/emergency-actions.php
// "I can't attend today" (2026-12-12): the doctor reports an emergency for
// THEMSELVES - the doctor id always comes from the session, never from the
// request. Logic: includes/doctor_emergency_endpoint.php.

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';

$DE_ACTOR = ['id' => (int) $_SESSION['user_id'], 'role' => 'doctor'];
$DE_DOCTOR_ID = (int) $_SESSION['user_id'];
require '../includes/doctor_emergency_endpoint.php';

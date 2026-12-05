<?php
// doctor/recommended-dosing-actions.php
// Saves a medicine's recommended dose (2026-10-06: doctors only - moved from
// pharmacist/medicine-catalog-action.php). JSON. Each save records the
// reviewing doctor and goes to the audit trail.

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/audit_log.php';

header('Content-Type: application/json');

function respond($data, $status = 200)
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['success' => false, 'error' => 'Method not allowed.'], 405);
}
$submittedToken = (string) ($_POST['csrf_token'] ?? '');
$expectedToken = (string) ($_SESSION['csrf_token'] ?? '');
if ($expectedToken === '' || !hash_equals($expectedToken, $submittedToken)) {
    respond(['success' => false, 'error' => 'Your session expired. Please reload the page.'], 403);
}

$doctorId = (int) $_SESSION['user_id'];
$action = $_POST['action'] ?? '';

// Recommended dosing (2026-10-04, 048_medicine_dosing.sql): what the doctor's
// dosage dropdowns pre-fill. Saving = reviewed by this pharmacist. Everything
// blank = remove the recommendation.
if ($action === 'set_dosing') {
    $medicineId = (int) ($_POST['medicine_id'] ?? 0);
    $find = $conn->prepare("SELECT name FROM inventory_medicines WHERE medicine_id = ?");
    $find->bind_param('i', $medicineId);
    $find->execute();
    $medicine = $find->get_result()->fetch_assoc();
    $find->close();
    if (!$medicine) {
        respond(['success' => false, 'error' => 'Medicine not found.'], 404);
    }
    $num = function ($v, $min, $max) {
        $v = trim((string) $v);
        if ($v === '') return null;
        if (!is_numeric($v) || (float) $v < $min || (float) $v > $max) return false;
        return (float) $v;
    };
    $dose = $num($_POST['dose'] ?? '', 0.25, 1000);
    $days = $num($_POST['days'] ?? '', 1, 365);
    $max = $num($_POST['max_per_day'] ?? '', 0.25, 1000);
    if ($dose === false || $days === false || $max === false) {
        respond(['success' => false, 'error' => 'Dose, days and max per day must be sensible numbers.'], 422);
    }
    $freq = (string) ($_POST['frequency'] ?? '');
    if ($freq !== '' && !in_array($freq, ['1x', '2x', '3x', '4x', 'hs', 'q4', 'q6', 'q8', 'q12', 'prn', 'once'], true)) {
        respond(['success' => false, 'error' => 'Choose how often from the list.'], 422);
    }
    $food = (string) ($_POST['food'] ?? '');
    if (!in_array($food, ['', 'before meals', 'after meals', 'with meals', 'on an empty stomach'], true)) {
        $food = '';
    }
    $note = mb_substr(trim((string) ($_POST['note'] ?? '')), 0, 255);
    $peds = mb_substr(trim((string) ($_POST['peds_hint'] ?? '')), 0, 255);
    if (($dose === null) !== ($freq === '')) {
        respond(['success' => false, 'error' => 'For a pre-fill, give both the dose and how often (or leave both empty for text only).'], 422);
    }

    if ($dose === null && $freq === '' && $note === '' && $peds === '') {
        $del = $conn->prepare("DELETE FROM medicine_dosing WHERE medicine_id = ?");
        $del->bind_param('i', $medicineId);
        $del->execute();
        $del->close();
        write_audit_log($conn, $doctorId, 'doctor', 'medicine_dosing', 'dosing', 'Recommended dose removed for ' . $medicine['name'] . '.');
        respond(['success' => true, 'removed' => true, 'rec' => null]);
    }

    $freqValue = $freq !== '' ? $freq : null;
    $daysValue = $days !== null ? (int) $days : null;
    $up = $conn->prepare(
        "INSERT INTO medicine_dosing (medicine_id, dose, frequency, food, days, max_per_day, note, peds_hint, reviewed_by, reviewed_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE dose = VALUES(dose), frequency = VALUES(frequency), food = VALUES(food), days = VALUES(days),
             max_per_day = VALUES(max_per_day), note = VALUES(note), peds_hint = VALUES(peds_hint),
             reviewed_by = VALUES(reviewed_by), reviewed_at = VALUES(reviewed_at)"
    );
    $up->bind_param('idssidssi', $medicineId, $dose, $freqValue, $food, $daysValue, $max, $note, $peds, $doctorId);
    $up->execute();
    $up->close();
    write_audit_log($conn, $doctorId, 'doctor', 'medicine_dosing', 'dosing', 'Recommended dose reviewed for ' . $medicine['name'] . ': ' . ($note !== '' ? $note : $peds));
    $me = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
    respond([
        'success' => true,
        'removed' => false,
        'rec' => ['dose' => $dose, 'freq' => $freqValue, 'food' => $food, 'days' => $daysValue, 'max' => $max, 'note' => $note, 'peds' => $peds],
        'reviewed' => $me . ', ' . date('M j, Y'),
    ]);
}

respond(['success' => false, 'error' => 'Unknown action.'], 400);

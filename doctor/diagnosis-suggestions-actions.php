<?php
// doctor/diagnosis-suggestions-actions.php
// Saves the Diagnosis Suggestions editor (2026-10-05) - JSON. Shared logic:
// includes/diagnosis_editor.php. Only doctors may edit (require_role
// below); every save records which doctor and when, and goes to the audit
// trail.

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/diagnosis_editor.php';

header('Content-Type: application/json');

function dx_respond(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    dx_respond(['ok' => false, 'error' => 'Method not allowed.'], 405);
}
$submitted = (string) ($_POST['csrf_token'] ?? '');
$expected = (string) ($_SESSION['csrf_token'] ?? '');
if ($expected === '' || !hash_equals($expected, $submitted)) {
    dx_respond(['ok' => false, 'error' => 'Your session expired. Please reload the page.'], 403);
}

if (($_POST['action'] ?? '') === 'save_diagnosis') {
    $payload = json_decode((string) ($_POST['payload'] ?? ''), true);
    if (!is_array($payload)) {
        dx_respond(['ok' => false, 'error' => 'Nothing to save.'], 422);
    }
    $result = dx_editor_save($conn, (int) $_SESSION['user_id'], 'doctor', $payload);
    dx_respond($result, $result['ok'] ? 200 : 422);
}

// Switch off / switch back on (2026-10-16) - only the on/off flag changes.
if (($_POST['action'] ?? '') === 'set_active') {
    $id = (int) ($_POST['diagnosis_id'] ?? 0);
    if ($id <= 0) {
        dx_respond(['ok' => false, 'error' => 'Save this diagnosis first.'], 422);
    }
    $result = dx_editor_set_active($conn, (int) $_SESSION['user_id'], 'doctor', $id, ($_POST['active'] ?? '') === '1');
    dx_respond($result, $result['ok'] ? 200 : 422);
}

dx_respond(['ok' => false, 'error' => 'Unknown action.'], 400);

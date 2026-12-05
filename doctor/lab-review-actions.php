<?php
// doctor/lab-review-actions.php
// Confirming a lab request's interpretation (doctor/lab-results.php).
// Was "Mark reviewed" on the doctor's Results to review list (2026-10-05,
// includes/lab_review.php); since the result forms (2026-10-14,
// 056_lab_results.sql) the doctor writes the interpretation the patient
// sees and decides on each automated possible finding, and that
// confirmation is what marks the request reviewed.
//
// Only the ordering doctor, only once, and only when every test in the
// request has been released.

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/audit_log.php';
require_once '../includes/notifications.php';
require_once '../includes/lab_results.php';

$labRequestId = isset($_POST['lab_request_id']) ? (int) $_POST['lab_request_id'] : 0;
$back = 'lab-results.php?lab_request_id=' . $labRequestId;
require_csrf($back, 'lab_review_flash');

$doctorId = (int) $_SESSION['user_id'];

$stmt = $conn->prepare(
    "SELECT lr.request_no, lr.patient_id, SUM(lo.status <> 'completed') AS open_tests
     FROM lab_requests lr JOIN lab_orders lo ON lo.lab_request_id = lr.lab_request_id
     WHERE lr.lab_request_id = ? AND lr.doctor_id = ? AND lr.results_reviewed_at IS NULL
     GROUP BY lr.lab_request_id"
);
$stmt->bind_param('ii', $labRequestId, $doctorId);
$stmt->execute();
$req = $stmt->get_result()->fetch_assoc();
$stmt->close();

$interpretation = mb_substr(trim((string) ($_POST['interpretation'] ?? '')), 0, 4000);

if (!$req) {
    $_SESSION['lab_review_flash'] = ['type' => 'error', 'message' => 'That lab request is not waiting for your interpretation (already confirmed, or not yours).'];
} elseif ((int) $req['open_tests'] > 0) {
    $_SESSION['lab_review_flash'] = ['type' => 'error', 'message' => "Some results for {$req['request_no']} are not released yet."];
} elseif ($interpretation === '') {
    $_SESSION['lab_review_flash'] = ['type' => 'error', 'message' => 'Please write your interpretation before confirming.'];
} else {
    // The decision on each possible finding, stored with the finding's
    // text (findings are worked out from the saved values, so they can be
    // matched back by "lab_order_id:index").
    $posted = is_array($_POST['decisions'] ?? null) ? $_POST['decisions'] : [];
    $decisions = [];
    $res = $conn->query("SELECT lab_order_id FROM lab_orders WHERE lab_request_id = " . $labRequestId . " ORDER BY lab_order_id");
    while ($row = $res->fetch_assoc()) {
        $o = lab_load_order($conn, (int) $row['lab_order_id']);
        $rows = lab_order_results($conn, (int) $o['lab_order_id']);
        foreach ($rows ? lab_findings($o['test_code'], $rows, $o['test_name']) : [] as $i => $f) {
            $key = $o['lab_order_id'] . ':' . $i;
            $d = $posted[$key] ?? 'agree';
            $decisions[] = ['test' => $o['test_name'], 'text' => $f['text'], 'decision' => in_array($d, ['agree', 'changes', 'na'], true) ? $d : 'agree'];
        }
    }
    $json = json_encode($decisions, JSON_UNESCAPED_UNICODE);

    $stmt = $conn->prepare("UPDATE lab_requests SET results_reviewed_by = ?, results_reviewed_at = NOW(), interpretation = ?, findings_review = ? WHERE lab_request_id = ? AND results_reviewed_at IS NULL");
    $stmt->bind_param('issi', $doctorId, $interpretation, $json, $labRequestId);
    $stmt->execute();
    $stmt->close();
    write_audit_log($conn, $doctorId, 'doctor', 'lab_results_reviewed', 'laboratory', "Confirmed the interpretation of {$req['request_no']}.", (int) $req['patient_id']);
    create_notification(
        $conn,
        (int) $req['patient_id'],
        "Your doctor has reviewed your lab results ({$req['request_no']}). You can read the interpretation in Laboratory.",
        'lab-result.php?lab_request_id=' . $labRequestId
    );
    $_SESSION['lab_review_flash'] = ['type' => 'success', 'message' => "Interpretation for {$req['request_no']} confirmed — the patient can now see it."];
}

header('Location: ' . $back);
exit;

<?php
// doctor/confinement-lab-order-process.php
// Handles the "Order Lab Test" form on confinement-record.php. Mirrors
// consultation-process.php's lab order handling (same labTestName[]/
// labTestNotes[] field names, same static $labTestOptions list in
// confinement-record.php), but inserts with confinement_id set and
// consultation_id left NULL - see 022_confinement_orders_and_discharge.sql
// for why lab_orders now allows either.
//
// Only valid while the confinement is still ongoing, same rule as
// confinement-note-process.php.
//
// PHASE 4 (2026-09-23, lab rework): each submission now writes ONE
// lab_requests row (LR-####) with the selected tests as its children,
// each routed to a lab section (auto, or the doctor's override) - via
// includes/lab_requests.php, shared with consultation-process.php. A
// confinement can collect several requests over a stay; each "Order Lab
// Test" submit is its own request.

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/notifications.php';
require_once '../includes/lab_requests.php';

function backToRecord($confinementId, $type, $message, $extra = [])
{
    $_SESSION['confinement_record_flash'] = array_merge(
        ["type" => $type, "message" => $message],
        $extra
    );
    header("Location: confinement-record.php?confinement_id=" . (int) $confinementId);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: confined-patients.php");
    exit;
}

require_csrf('confined-patients.php', 'confinement_record_flash');

$doctorId = (int) $_SESSION['user_id'];
$confinementId = isset($_POST['confinement_id']) ? (int) $_POST['confinement_id'] : 0;

if ($confinementId <= 0) {
    header("Location: confined-patients.php");
    exit;
}

// Ownership + ongoing check, same pattern as confinement-note-process.php.
$stmt = $conn->prepare(
    "SELECT confinement_id, patient_id FROM confinements
     WHERE confinement_id = ? AND attending_doctor_id = ? AND discharge_date IS NULL LIMIT 1"
);
$stmt->bind_param("ii", $confinementId, $doctorId);
$stmt->execute();
$confinement = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$confinement) {
    backToRecord($confinementId, "error", "This confinement record is not available to update (it may already be discharged).");
}

$patientId = (int) $confinement['patient_id'];

// Same optional-multi-row handling as consultation-process.php: rows with
// no test selected are dropped; tests are checked against the active
// catalog and each section override against the active sections.
$labCollected = collect_lab_order_rows(
    $conn,
    (array) ($_POST['labTestName'] ?? []),
    (array) ($_POST['labTestNotes'] ?? []),
    (array) ($_POST['labTestSection'] ?? []),
    (string) ($_POST['labFasting'] ?? '') // Fasting / Non-fasting (OMCDH LF-001)
);
if ($labCollected['error'] !== null) {
    backToRecord($confinementId, "error", $labCollected['error']);
}
$labOrderRows = $labCollected['rows'];

if (empty($labOrderRows)) {
    backToRecord($confinementId, "error", "Select at least one test before ordering.");
}

// The request and its tests are all-or-nothing: a half-written request
// (LR number with only some of its tests) would be worse than none.
$conn->begin_transaction();
try {
    // LF-001: Admitting diagnosis / complaints - as typed, else from the
    // consultation that admitted the patient; Other tests / remarks.
    $labClinicalInfo = lab_request_text((string) ($_POST['labClinicalInfo'] ?? '')) ?? lab_confinement_clinical_info($conn, $confinementId);
    $labRequest = create_lab_request($conn, $patientId, $doctorId, null, $confinementId, $labOrderRows, $labCollected['fasting'],
        $labClinicalInfo, (string) ($_POST['labRemarks'] ?? ''));
    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    error_log('confinement-lab-order-process failed for confinement ' . $confinementId . ': ' . $e->getMessage());
    backToRecord($confinementId, "error", "Something went wrong while ordering the lab tests. Please try again.");
}
$insertedLabOrderIds = $labRequest['lab_order_ids'];

notify_lab_order_created(
    $conn,
    $patientId,
    $doctorId,
    array_column($labOrderRows, 'test_name'),
    $labRequest['request_no'],
    array_column($labOrderRows, 'section_id')
);

// Passed through so the "Print Lab Order" link on confinement-record.php
// prints exactly the tests just ordered in THIS submission, not every
// test ever ordered across the whole stay - a confinement can span many
// separate lab-order submissions over several days, unlike a consultation
// which is naturally one visit = one submission.
backToRecord($confinementId, "success", "Lab tests ordered ({$labRequest['request_no']}).", [
    "has_lab_order" => true,
    "confinement_id" => $confinementId,
    "lab_order_ids" => implode(',', $insertedLabOrderIds),
]);

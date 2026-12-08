<?php
// doctor/consultation-process.php
// Handles the POST from consultation.php: saves the consultation record,
// saves prescriptions (if discharging), updates the appointment status,
// then redirects back to the doctor.

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/notifications.php';
require_once '../includes/lab_requests.php';
require_once '../includes/audit_log.php';
require_once '../includes/vital_ranges.php';

// $fieldErrors: per-field vital-sign messages shown under each box.
// Whenever the doctor is sent back to the same consultation, what they
// typed in the Chief Complaint & Vital Signs card, Findings and Clinical
// Notes is kept (consultation.php puts it back) - 2026-12-07.
function backToConsultation($appointmentId, $type, $message, array $fieldErrors = [])
{
    $_SESSION['consultation_flash'] = ["type" => $type, "message" => $message];
    if ($appointmentId > 0 && $type === 'error') {
        $keep = [];
        foreach (['chief_complaint', 'temp_c', 'pulse_rate', 'resp_rate', 'bp_systolic', 'bp_diastolic', 'weight_kg', 'height_cm', 'o2_sat', 'findings', 'clinicalNotes'] as $k) {
            $keep[$k] = mb_substr((string) (is_scalar($_POST[$k] ?? null) ? $_POST[$k] : ''), 0, 5000);
        }
        foreach (['nt', 'nt_reason', 'nt_other'] as $k) {
            $keep[$k] = [];
            foreach ((array) ($_POST[$k] ?? []) as $field => $v) {
                if (in_array($field, ['temp_c', 'weight_kg', 'bp'], true) && is_scalar($v)) {
                    $keep[$k][$field] = mb_substr((string) $v, 0, 100);
                }
            }
        }
        $_SESSION['consultation_old'] = [
            "appointment_id" => (int) $appointmentId,
            "post" => $keep,
            "errors" => $fieldErrors,
        ];
    }
    $target = $appointmentId > 0
        ? "consultation.php?appointment_id=" . (int) $appointmentId
        : "todays-queue.php";
    header("Location: " . $target);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: todays-queue.php");
    exit;
}

require_csrf('todays-queue.php', 'consultation_flash');

$doctorId = (int) $_SESSION['user_id'];
$appointmentId = isset($_POST['appointment_id']) ? (int) $_POST['appointment_id'] : 0;
$patientId = isset($_POST['patient_id']) ? (int) $_POST['patient_id'] : 0;
$outcome = $_POST['outcome'] ?? '';
$findings = trim($_POST['findings'] ?? '');
$clinicalNotes = trim($_POST['clinicalNotes'] ?? '');
// Typed-length limits (2026-10-17; the page allows 5,000 characters each).
if (mb_strlen($findings) > 5000 || mb_strlen($clinicalNotes) > 5000) {
    backToConsultation($appointmentId, "error", "Findings and clinical notes can be up to 5,000 characters each.");
}

// --- Validation -----------------------------------------------------

if ($appointmentId <= 0 || $patientId <= 0) {
    backToConsultation(0, "error", "Missing appointment information. Please try again from Today's Queue.");
}

if ($findings === '') {
    backToConsultation($appointmentId, "error", "Consultation findings are required before saving.");
}

// These are the ONLY 4 outcomes a consultation can have. Note that none of
// them discharge a confined patient or touch the `confinements` table -
// that is exclusively the Confinement module's job, and only after the
// doctor has clicked "Discharge Patient" there and picked one of
// Recovered/Transferred/DAMA/Deceased.
$validOutcomes = ['consultation_only', 'prescribed', 'follow_up', 'admitted'];
if (!in_array($outcome, $validOutcomes, true)) {
    backToConsultation($appointmentId, "error", "Please choose an outcome for this consultation.");
}

// Re-check the appointment belongs to this doctor and is still open.
$stmt = $conn->prepare(
    "SELECT a.appointment_id, a.status, a.slot_start, a.checked_in_at, u.birthdate
     FROM appointments a JOIN users u ON u.user_id = a.patient_id
     WHERE a.appointment_id = ? AND a.doctor_id = ? AND a.patient_id = ? LIMIT 1"
);
$stmt->bind_param("iii", $appointmentId, $doctorId, $patientId);
$stmt->execute();
$appointment = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$appointment) {
    backToConsultation(0, "error", "That appointment could not be found for your account.");
}

if (in_array($appointment['status'], ['completed', 'cancelled'], true)) {
    backToConsultation(0, "error", "This appointment is already " . $appointment['status'] . " and can no longer be consulted on.");
}

// Never persist a consultation for a patient who hasn't been checked in
// by the front desk, even if the doctor posts here directly (bypassing
// the UI/consultation.php entirely). This is the authoritative check -
// the one in consultation.php only protects the form view.
if ($appointment['checked_in_at'] === null) {
    backToConsultation(0, "error", "The patient has not been admitted yet. Consultation cannot begin until the front desk admits them.");
}

// Chief Complaint & Vital Signs (2026-12-07). Same rules and limits as the
// page (includes/vital_ranges.php): chief complaint, temperature, weight
// and - from 18 years old on the appointment date - blood pressure are
// required (a value, or "Not taken" + a reason); every value must be
// plausible. Red-flag values are only a warning on the page, never refused.
$vitalAge = vital_age_on($appointment['birthdate'] ?? null, $appointment['slot_start']);
$vitals = vital_validate($_POST, $vitalAge);
if ($vitals['errors']) {
    backToConsultation(
        $appointmentId,
        "error",
        "Please check the Chief Complaint & Vital Signs below. Nothing was saved.",
        $vitals['errors']
    );
}
$vitalValues = $vitals['values'];
$vitalsNotTakenJson = $vitals['not_taken'] ? json_encode($vitals['not_taken'], JSON_UNESCAPED_UNICODE) : null;

// Collect prescription rows (only relevant when a prescription is issued).
// NOTE: this still only ever writes to `prescriptions` — it does not touch
// inventory_medicines.current_stock, and that's intentional. Prescribing
// is a clinical record of what a doctor ordered for one patient;
// inventory_medicines tracks BULK stock for procurement, supplier
// bidding, and reconciliation. Those remain two different concerns, but
// as of 022_link_prescriptions_to_dispense.sql they're now linked by a
// real medicine_id so staff/dispense-stock.php can pull up an exact,
// verifiable match when a patient later presents this prescription —
// see that file's header comment for the dispense side of this.
//
// LINKED TO INVENTORY (2026-09-05): the form now submits medicine_id[]
// (the catalog row the doctor picked from consultation.php's
// medicineOptions), not a free-typed name. The name stored in
// prescriptions.medicine_name is resolved from that id server-side just
// below — never trusted from the client — so the two columns can never
// disagree.
$medicineIdsRaw = $_POST['medicine_id'] ?? [];
$quantities = $_POST['quantity'] ?? [];
$instructions = $_POST['instructions'] ?? [];

$prescriptionRows = [];
if ($outcome === 'prescribed') {
    foreach ($medicineIdsRaw as $i => $rawId) {
        $medicineId = (int) $rawId;
        if ($medicineId <= 0) {
            continue;
        }
        $prescriptionRows[] = [
            "medicine_id" => $medicineId,
            "quantity" => trim($quantities[$i] ?? ''),
            "instructions" => trim($instructions[$i] ?? ''),
        ];
    }

    if (empty($prescriptionRows)) {
        backToConsultation($appointmentId, "error", "Add at least one medicine before issuing a prescription.");
    }
    // Quantity: a whole number from 1 to 9999, or left blank (2026-10-17).
    // The pharmacy reads it as the number of pieces / bottles to give.
    foreach ($prescriptionRows as $row) {
        if ($row['quantity'] !== '' && !preg_match('/^[1-9][0-9]{0,3}$/', $row['quantity'])) {
            backToConsultation($appointmentId, "error", "Each medicine's quantity must be a whole number from 1 to 9999.");
        }
        if (mb_strlen($row['instructions']) > 255) {
            backToConsultation($appointmentId, "error", "A medicine's instructions are too long (255 characters at most).");
        }
    }

    // Resolve every picked medicine_id to its current catalog name in one
    // query, and reject the whole submission if any id doesn't actually
    // exist (e.g. removed from the catalog between page load and submit).
    // This guarantees prescriptions.medicine_name always matches a real
    // inventory_medicines row at the moment it's saved.
    $idsToResolve = array_unique(array_column($prescriptionRows, 'medicine_id'));
    $placeholders = implode(',', array_fill(0, count($idsToResolve), '?'));
    $types = str_repeat('i', count($idsToResolve));
    $stmt = $conn->prepare("SELECT medicine_id, name FROM inventory_medicines WHERE medicine_id IN ($placeholders)");
    $stmt->bind_param($types, ...$idsToResolve);
    $stmt->execute();
    $resolvedNames = [];
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $resolvedNames[(int) $row['medicine_id']] = $row['name'];
    }
    $stmt->close();

    foreach ($prescriptionRows as $row) {
        if (!isset($resolvedNames[$row['medicine_id']])) {
            backToConsultation($appointmentId, "error", "One of the selected medicines is no longer available in the catalog. Please review the prescription.");
        }
    }
}

// Lab tests are optional and independent of $outcome - a doctor may order
// labs regardless of whether the visit ends in consultation_only,
// prescribed, follow_up, or admitted. Rows with no test selected are
// dropped, same handling as empty medicine rows above.
//
// PHASE 4 (2026-09-23): tests, catalog check and per-test section
// (auto or the doctor's override) are all resolved by
// collect_lab_order_rows() in includes/lab_requests.php - shared with
// confinement-lab-order-process.php.
$labCollected = collect_lab_order_rows(
    $conn,
    (array) ($_POST['labTestName'] ?? []),
    (array) ($_POST['labTestNotes'] ?? []),
    (array) ($_POST['labTestSection'] ?? []),
    (string) ($_POST['labFasting'] ?? '') // Fasting / Non-fasting (OMCDH LF-001)
);
if ($labCollected['error'] !== null) {
    backToConsultation($appointmentId, "error", $labCollected['error']);
}
$labOrderRows = $labCollected['rows'];
$labRequest = null;

// --- Save -------------------------------------------------------------

// outcome posted from the form maps 1:1 to the consultations.outcome enum now
// (consultation_only / prescribed / follow_up / admitted) - no translation needed.
$dbOutcome = $outcome;
$clinicalNotesValue = $clinicalNotes === '' ? null : $clinicalNotes;

$conn->begin_transaction();

try {
    // Atomic claim: only ONE request can flip this appointment out of
    // pending/confirmed. A double-click or a second tab racing this same
    // POST loses here (0 rows affected) instead of inserting a second
    // consultation (and duplicate prescriptions/lab orders) for the same
    // visit - the earlier status check above runs before the transaction
    // and can't stop that on its own.
    $stmt = $conn->prepare("UPDATE appointments SET status = 'completed' WHERE appointment_id = ? AND status IN ('pending', 'confirmed')");
    $stmt->bind_param("i", $appointmentId);
    $stmt->execute();
    $claimed = $stmt->affected_rows;
    $stmt->close();
    if ($claimed !== 1) {
        $conn->rollback();
        backToConsultation(0, "error", "This appointment was already completed.");
    }

    $stmt = $conn->prepare(
        "INSERT INTO consultations (appointment_id, patient_id, doctor_id, findings, clinical_notes, outcome,
                                    chief_complaint, temp_c, pulse_rate, resp_rate, bp_systolic, bp_diastolic,
                                    weight_kg, height_cm, o2_sat, vitals_not_taken, vitals_recorded_by, vitals_recorded_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())"
    );
    $stmt->bind_param(
        "iiisssssiiiissisi",
        $appointmentId, $patientId, $doctorId, $findings, $clinicalNotesValue, $dbOutcome,
        $vitalValues['chief_complaint'], $vitalValues['temp_c'], $vitalValues['pulse_rate'], $vitalValues['resp_rate'],
        $vitalValues['bp_systolic'], $vitalValues['bp_diastolic'], $vitalValues['weight_kg'], $vitalValues['height_cm'],
        $vitalValues['o2_sat'], $vitalsNotTakenJson, $doctorId
    );
    $stmt->execute();
    $consultationId = $stmt->insert_id;
    $stmt->close();

    // Diagnoses (2026-10-05, 049_diagnosis_suggestions.sql): from the
    // Diagnosis field - a listed one (diagnosis_ids[] = its id; the name and
    // ICD-10 code are copied from the list so the record keeps them even if
    // the list changes later) or text the doctor typed (id empty). Saved in
    // the same transaction as the consultation. Up to 10, duplicates dropped.
    $dxIds = $_POST['diagnosis_ids'] ?? [];
    $dxNames = $_POST['diagnosis_names'] ?? [];
    if (is_array($dxIds) && is_array($dxNames)) {
        $seenDx = [];
        $order = 0;
        $dxLookup = $conn->prepare("SELECT name, icd10 FROM diagnoses WHERE diagnosis_id = ?");
        $dxInsert = $conn->prepare(
            "INSERT INTO consultation_diagnoses (consultation_id, diagnosis_id, name, icd10, sort_order) VALUES (?, ?, ?, ?, ?)"
        );
        foreach ($dxIds as $i => $rawId) {
            if ($order >= 10) {
                break;
            }
            $dxId = (int) $rawId;
            $dxName = trim(mb_substr((string) ($dxNames[$i] ?? ''), 0, 150));
            $dxCode = null;
            if ($dxId > 0) {
                $dxLookup->bind_param('i', $dxId);
                $dxLookup->execute();
                $found = $dxLookup->get_result()->fetch_assoc();
                if ($found) {
                    $dxName = $found['name'];
                    $dxCode = $found['icd10'];
                } else {
                    $dxId = 0; // no longer in the list - keep it as typed text
                }
            }
            if ($dxName === '') {
                continue;
            }
            $key = $dxId > 0 ? 'id' . $dxId : 'tx' . mb_strtolower($dxName);
            if (isset($seenDx[$key])) {
                continue;
            }
            $seenDx[$key] = true;
            $dxIdValue = $dxId > 0 ? $dxId : null;
            $dxInsert->bind_param('iissi', $consultationId, $dxIdValue, $dxName, $dxCode, $order);
            $dxInsert->execute();
            $order++;
        }
        $dxLookup->close();
        $dxInsert->close();
    }

    if ($outcome === 'prescribed') {
        $stmt = $conn->prepare(
            "INSERT INTO prescriptions (consultation_id, patient_id, doctor_id, medicine_name, medicine_id, quantity, instructions)
             VALUES (?, ?, ?, ?, ?, ?, ?)"
        );
        foreach ($prescriptionRows as $row) {
            $medicineName = $resolvedNames[$row['medicine_id']];
            $quantityValue = $row['quantity'] === '' ? null : $row['quantity'];
            $instructionsValue = $row['instructions'] === '' ? null : $row['instructions'];
            $stmt->bind_param("iiisiss", $consultationId, $patientId, $doctorId, $medicineName, $row['medicine_id'], $quantityValue, $instructionsValue);
            $stmt->execute();
        }
        $stmt->close();
    }

    // One lab request (LR-####) for every test ordered in this visit,
    // inside the same transaction as the consultation itself.
    if (!empty($labOrderRows)) {
        // LF-001: Admitting diagnosis / complaints - as typed, else the
        // diagnoses, else the chief complaint; Other tests / remarks.
        $labClinicalInfo = lab_request_text((string) ($_POST['labClinicalInfo'] ?? ''))
            ?? lab_clinical_info_from((array) ($_POST['diagnosis_names'] ?? []), $vitalValues['chief_complaint'] ?? '');
        $labRequest = create_lab_request($conn, $patientId, $doctorId, $consultationId, null, $labOrderRows, $labCollected['fasting'],
            $labClinicalInfo, (string) ($_POST['labRemarks'] ?? ''));
        // Admission labs go to the Laboratory as Urgent (2026-10-05,
        // 050_lab_with_every_outcome.sql) - shown and sorted first there.
        if ($outcome === 'admitted') {
            $stmt = $conn->prepare("UPDATE lab_requests SET priority = 'urgent' WHERE lab_request_id = ?");
            $stmt->bind_param("i", $labRequest['lab_request_id']);
            $stmt->execute();
            $stmt->close();
        }
    }

    // The appointment/visit itself is always over once a consultation is
    // saved, regardless of outcome - including 'admitted'. Admitting a
    // patient does NOT create a confinement record here; that happens in
    // the Confinement module, which is a separate step the doctor takes
    // next. This file must never write to `confinements` or `users.status`.
    $stmt = $conn->prepare("UPDATE appointments SET status = 'completed' WHERE appointment_id = ?");
    $stmt->bind_param("i", $appointmentId);
    $stmt->execute();
    $stmt->close();

    $conn->commit();
} catch (Exception $e) {
    $conn->rollback();
    backToConsultation($appointmentId, "error", "Something went wrong while saving the consultation. Please try again.");
}

// Tell the patient and lab staff about newly ordered tests. Independent
// of $outcome - ordering labs never implies admission or any other outcome.
if (!empty($labOrderRows)) {
    notify_lab_order_created(
        $conn,
        $patientId,
        $doctorId,
        array_column($labOrderRows, 'test_name'),
        $labRequest['request_no'],
        array_column($labOrderRows, 'section_id')
    );
}

// Audit trail entry for prescribing activity (see includes/audit_log.php
// and pharmacist/audit-trail.php, which surfaces the 'prescribing' module
// alongside inventory/dispensing/reports - a pharmacist can now see which
// doctor prescribed what, not just who later dispensed it). Best-effort
// and non-blocking, same as every other write_audit_log call in the app:
// a logging failure must never undo an already-committed prescription.
if ($outcome === 'prescribed' && !empty($prescriptionRows)) {
    $rxDetails = array_map(
        static fn(array $row): string => $resolvedNames[$row['medicine_id']] . ($row['quantity'] !== '' ? " ({$row['quantity']})" : ''),
        $prescriptionRows
    );
    write_audit_log($conn, $doctorId, 'doctor', 'prescription_issued', 'prescribing', "Consultation #{$consultationId}: " . implode('; ', $rxDetails), $patientId);
}

// Notify the patient of the outcome. Skipped for 'admitted' - that
// notification fires from confine-patient-process.php instead, once the
// confinement record actually exists, so we don't tell a patient they've
// been admitted before the room assignment step is even done.
if ($outcome !== 'admitted') {
    $stmt = $conn->prepare("SELECT first_name, last_name FROM users WHERE user_id = ? LIMIT 1");
    $stmt->bind_param("i", $doctorId);
    $stmt->execute();
    $doctorRow = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $doctorName = $doctorRow ? "Dr. " . trim($doctorRow['first_name'] . ' ' . $doctorRow['last_name']) : "your doctor";

    $notificationMessages = [
        "consultation_only" => "Your consultation with {$doctorName} is complete.",
        "prescribed"        => "Your consultation with {$doctorName} is complete and a new prescription has been issued.",
        "follow_up"         => "Your consultation with {$doctorName} is complete. A follow-up visit will be scheduled soon.",
    ];
    $notificationLinks = [
        "consultation_only" => "appointment-history.php",
        "prescribed"        => "prescriptions.php",
        "follow_up"         => "appointment-history.php",
    ];

    create_notification($conn, $patientId, $notificationMessages[$outcome], $notificationLinks[$outcome]);
}

// --- Redirect -----------------------------------------------------------

$successMessages = [
    "consultation_only" => "Consultation saved.",
    "prescribed"        => "Consultation saved and prescription issued.",
    "follow_up"         => "Consultation saved. Follow-up recommended.",
    "admitted"          => "Consultation saved. Continue below to admit the patient to confinement.",
];

// Lab tests are independent of outcome, so this flag/consultation_id gets
// attached to whichever flash block below actually fires, regardless of
// which outcome the doctor picked. print-lab-order.php looks up its rows
// by consultation_id, the same way print-consultation.php already does.
$hasLabOrder = !empty($labOrderRows);
if ($hasLabOrder) {
    $successMessages = array_map(function ($msg) {
        return $msg . " Lab tests ordered.";
    }, $successMessages);
}

if ($outcome === 'admitted') {
    // confined-patients.php reads $_SESSION['confine_flash'], not
    // consultation_flash - using the wrong key here meant this message
    // (and, before this fix, the has_lab_order/consultation_id data) was
    // silently dropped: never shown, and left sitting in the session to
    // leak onto whatever page next happened to read consultation_flash
    // (e.g. dashboard.php, on the doctor's next visit there).
    $_SESSION['confine_flash'] = [
        "type" => "success",
        "message" => $successMessages[$outcome],
        "consultation_id" => $hasLabOrder ? $consultationId : null,
        "has_lab_order" => $hasLabOrder,
    ];
    // This only starts the Confinement module's admission form (room
    // assignment, etc.) - it does not itself confine or discharge anyone.
    // (Was "confine-patient.php", which doesn't exist - the admission form
    // lives at confined-patients.php.)
    header("Location: confined-patients.php?patient_id=" . $patientId . "&appointment_id=" . $appointmentId);
    exit;
}

if ($outcome === 'follow_up') {
    // follow-up.php reads $_SESSION['followup_flash'], not
    // consultation_flash - same mismatch/leak as the 'admitted' branch
    // above, fixed the same way.
    $_SESSION['followup_flash'] = [
        "type" => "success",
        "message" => $successMessages[$outcome] . " Set a date below to finish scheduling it.",
        "consultation_id" => $hasLabOrder ? $consultationId : null,
        "has_lab_order" => $hasLabOrder,
    ];
    // Look up the patient's name to prefill the Schedule Follow-Up form -
    // this redirect only pre-fills fields, it does not itself create a
    // follow_ups row. The doctor still confirms date/time/reason on
    // follow-up.php and follow-up-process.php does the actual insert.
    $stmt = $conn->prepare("SELECT first_name, last_name FROM users WHERE user_id = ? LIMIT 1");
    $stmt->bind_param("i", $patientId);
    $stmt->execute();
    $patient = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $patientName = $patient ? trim($patient['first_name'] . ' ' . $patient['last_name']) : '';
    $originalVisitDate = $appointment['slot_start'] ? date('Y-m-d', strtotime($appointment['slot_start'])) : '';

    // Labs ordered with the follow-up: the follow-up is to review their
    // results (2026-10-05) - the form pre-fills the reason and keeps the link.
    header("Location: follow-up.php?prefill=1"
        . "&appointment_id=" . $appointmentId
        . "&patient_name=" . urlencode($patientName)
        . "&original_visit=" . urlencode($originalVisitDate)
        . (!empty($labRequest['lab_request_id'])
            ? "&lab_request_id=" . (int) $labRequest['lab_request_id'] . "&lab_request_no=" . urlencode($labRequest['request_no'])
            : ""));
    exit;
}

$_SESSION['consultation_flash'] = [
    "type" => "success",
    "message" => $successMessages[$outcome],
    // dashboard.php can check for this to show a "Print Summary" link -
    // see doctor/print-consultation.php?consultation_id=... The patient
    // may decline account activation, so a printed handout is the
    // universal fallback regardless of that choice.
    "consultation_id" => $consultationId,
    "has_lab_order" => $hasLabOrder,
    // Separate from has_lab_order: dashboard.php uses this to show a
    // "Print Pharmacy Slip" link (print-pharmacy-slip.php) alongside the
    // Visit Summary one, only when there's actually something to hand to
    // the pharmacy counter.
    "has_prescription" => !empty($prescriptionRows),
];
header("Location: dashboard.php");
exit;

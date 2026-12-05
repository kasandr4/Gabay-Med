<?php
// patient/print-lab-order.php
// Patient-facing reprint of doctor/print-lab-order.php's laboratory slip.
// Same content/layout, scoped by the patient's own session ID instead of
// doctor ownership - lets a patient who lost their original paper
// self-serve a reprint instead of returning to the doctor's office.
//
// ?lab_request_id=  (lab rework Phase 5, 2026-09-23) - one lab request
//   (LR-####), i.e. exactly the tests of one doctor order. This is what
//   patient/lab-orders.php's Print link uses now. The request's own
//   consultation/confinement is looked up (scoped to this patient) and
//   the matching path below prints only that request's tests.
//
// Same two entry points as the doctor version, still used for older
// tests that have no lab request number:
// ?consultation_id=  - one outpatient visit's tests.
// ?confinement_id=   - every test ordered across a whole inpatient stay
//   (patient/lab-orders.php already groups confinement-based orders this
//   way - "whole stay", not per-submission - so no ids= filter is used
//   here; a patient reprinting from that page always wants everything in
//   that group).
//
// Shows the lab request number(s) (LR-####) and each test's lab section
// since the lab rework (Phase 4, 2026-09-23).

require_once '../includes/auth_guard.php';
require_role('patient');
require_once '../config/db.php';
require_once '../includes/reference_number.php';

$patientId = (int) $_SESSION['user_id'];
// Family members (2026-10-12): the parent may also print for a child in
// My Family. Ownership = this account OR one of its linked children.
require_once '../includes/family.php';
$familyIdsSql = family_ids_sql(family_people($conn, $patientId));
$consultationId = isset($_GET['consultation_id']) ? (int) $_GET['consultation_id'] : 0;
$confinementId = isset($_GET['confinement_id']) ? (int) $_GET['confinement_id'] : 0;
$labRequestId = isset($_GET['lab_request_id']) ? (int) $_GET['lab_request_id'] : 0;

if ($labRequestId > 0) {
    // Ownership first: a request that isn't this patient's is a 404, the
    // same answer as a request that doesn't exist.
    $stmt = $conn->prepare(
        "SELECT consultation_id, confinement_id, created_at FROM lab_requests
         WHERE lab_request_id = ? AND patient_id IN ($familyIdsSql) LIMIT 1"
    );
    $stmt->bind_param("i", $labRequestId);
    $stmt->execute();
    $labRequest = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$labRequest) {
        http_response_code(404);
        exit('Lab request not found, or does not belong to you.');
    }
    $consultationId = (int) ($labRequest['consultation_id'] ?? 0);
    $confinementId = (int) ($labRequest['confinement_id'] ?? 0);
}

if ($consultationId <= 0 && $confinementId <= 0) {
    http_response_code(400);
    exit('Missing lab_request_id, consultation_id or confinement_id.');
}

// When printing one request, only its tests are listed; the two queries
// below add this condition (always true when no request was asked for).
$requestFilterSql = $labRequestId > 0 ? " AND lo.lab_request_id = ?" : "";

if ($confinementId > 0) {
    // --- Confinement path ---------------------------------------------
    $stmt = $conn->prepare(
        "SELECT c.confinement_id, c.date_confined, c.room_location,
                pat.first_name AS patient_first, pat.last_name AS patient_last, pat.birthdate, pat.sex, pat.user_id AS pat_user_id,
                doc.first_name AS doctor_first, doc.last_name AS doctor_last, doc.prc_license_no AS doctor_prc
         FROM confinements c
         LEFT JOIN users pat ON pat.user_id = c.patient_id
         LEFT JOIN users doc ON doc.user_id = c.attending_doctor_id
         WHERE c.confinement_id = ? AND c.patient_id IN ($familyIdsSql)
         LIMIT 1"
    );
    $stmt->bind_param("i", $confinementId);
    $stmt->execute();
    $record = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$record) {
        http_response_code(404);
        exit('Confinement record not found, or does not belong to you.');
    }

    $stmt = $conn->prepare(
        "SELECT lo.test_name, lo.notes, lr.request_no, ls.name AS section_name
             FROM lab_orders lo
             LEFT JOIN lab_requests lr ON lr.lab_request_id = lo.lab_request_id
             LEFT JOIN lab_sections ls ON ls.section_id = lo.section_id
            WHERE lo.confinement_id = ?{$requestFilterSql} ORDER BY lo.lab_order_id ASC"
    );
    if ($labRequestId > 0) {
        $stmt->bind_param("ii", $confinementId, $labRequestId);
    } else {
        $stmt->bind_param("i", $confinementId);
    }
    $stmt->execute();
    $labOrders = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    if (empty($labOrders)) {
        http_response_code(404);
        exit('No lab tests were ordered for this confinement.');
    }

    $referenceNumber = 'CONF-' . str_pad((string) $confinementId, 6, '0', STR_PAD_LEFT);
    $age = $record['birthdate'] ? floor((time() - strtotime($record['birthdate'])) / 31556926) : null;
    $patientName = trim(($record['patient_first'] ?? '') . ' ' . ($record['patient_last'] ?? ''));
    if ($patientName === '') {
        $patientName = 'Patient record unavailable';
    }
    $orderedDate = date("M j, Y", strtotime($record['date_confined']));
    $departmentOrRoom = 'Inpatient' . ($record['room_location'] ? ' — ' . $record['room_location'] : '');
    $doctorFirst = $record['doctor_first'];
    $doctorLast = $record['doctor_last'];
    $doctorPrc = $record['doctor_prc'] ?? null;
} else {
    // --- Consultation path ----------------------------------------------
    $stmt = $conn->prepare(
        "SELECT c.consultation_id, c.created_at AS consultation_created_at,
                a.appointment_id, a.created_at AS appointment_created_at, a.slot_start,
                pat.first_name AS patient_first, pat.last_name AS patient_last, pat.birthdate, pat.sex, pat.user_id AS pat_user_id,
                doc.first_name AS doctor_first, doc.last_name AS doctor_last, doc.prc_license_no AS doctor_prc,
                d.department_name
         FROM consultations c
         JOIN appointments a ON a.appointment_id = c.appointment_id
         LEFT JOIN users pat ON pat.user_id = c.patient_id
         LEFT JOIN users doc ON doc.user_id = c.doctor_id
         JOIN departments d ON d.department_id = a.department_id
         WHERE c.consultation_id = ? AND c.patient_id IN ($familyIdsSql)
         LIMIT 1"
    );
    $stmt->bind_param("i", $consultationId);
    $stmt->execute();
    $record = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$record) {
        http_response_code(404);
        exit('Consultation not found, or does not belong to you.');
    }

    $stmt = $conn->prepare(
        "SELECT lo.test_name, lo.notes, lr.request_no, ls.name AS section_name
             FROM lab_orders lo
             LEFT JOIN lab_requests lr ON lr.lab_request_id = lo.lab_request_id
             LEFT JOIN lab_sections ls ON ls.section_id = lo.section_id
            WHERE lo.consultation_id = ?{$requestFilterSql} ORDER BY lo.lab_order_id ASC"
    );
    if ($labRequestId > 0) {
        $stmt->bind_param("ii", $consultationId, $labRequestId);
    } else {
        $stmt->bind_param("i", $consultationId);
    }
    $stmt->execute();
    $labOrders = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    if (empty($labOrders)) {
        http_response_code(404);
        exit('No lab tests were ordered for this consultation.');
    }

    $referenceNumber = format_appointment_reference($record['appointment_id'], $record['appointment_created_at']);
    $age = $record['birthdate'] ? floor((time() - strtotime($record['birthdate'])) / 31556926) : null;
    $patientName = trim(($record['patient_first'] ?? '') . ' ' . ($record['patient_last'] ?? ''));
    if ($patientName === '') {
        $patientName = 'Patient record unavailable';
    }
    $orderedDate = date("M j, Y", strtotime($record['slot_start']));
    $departmentOrRoom = $record['department_name'];
    $doctorFirst = $record['doctor_first'];
    $doctorLast = $record['doctor_last'];
    $doctorPrc = $record['doctor_prc'] ?? null;
}

// One request printed on its own: "Date Ordered" is that order's date,
// not the admission date the whole-stay confinement slip uses.
if ($labRequestId > 0) {
    $orderedDate = date("M j, Y", strtotime($labRequest['created_at']));
}

// LR-#### + section on the slip (lab rework Phase 4). A slip normally
// covers one lab request; "Print All" on a confinement, or older orders
// placed before LR numbers existed, can cover several (or none) - then
// the numbers are listed in the header AND an LR No. column tells the
// lab which test belongs to which request.
$slipRequestNos = array_values(array_unique(array_filter(array_column($labOrders, 'request_no'))));
$slipShowRequestColumn = count(array_unique(array_map(fn($r) => $r['request_no'] ?? '', $labOrders))) > 1;
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Laboratory Order - <?php echo htmlspecialchars($patientName); ?></title>
    <style>
        * {
            box-sizing: border-box;
        }

        body {
            font-family: Georgia, 'Times New Roman', serif;
            color: #1a1a1a;
            max-width: 720px;
            margin: 0 auto;
            padding: 40px 32px;
            line-height: 1.5;
        }

        header.doc-header {
            border-bottom: 2px solid #1a1a1a;
            padding-bottom: 16px;
            margin-bottom: 24px;
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
        }

        header.doc-header h1 {
            margin: 0;
            font-size: 22px;
        }

        header.doc-header .ref {
            font-family: 'Courier New', monospace;
            font-size: 13px;
            text-align: right;
        }

        .meta-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 6px 24px;
            font-size: 14px;
            margin-bottom: 28px;
        }

        .meta-grid .label {
            color: #555;
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.03em;
        }

        section {
            margin-bottom: 24px;
        }

        section h2 {
            font-size: 15px;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            border-bottom: 1px solid #ccc;
            padding-bottom: 4px;
            margin-bottom: 10px;
        }

        .lab-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 14px;
        }

        .lab-table th,
        .lab-table td {
            text-align: left;
            padding: 6px 8px;
            border-bottom: 1px solid #eee;
        }

        .lab-table th {
            font-size: 12px;
            text-transform: uppercase;
            color: #555;
        }

        .signature-block {
            margin-top: 40px;
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 24px;
        }

        .signature-line {
            border-top: 1px solid #1a1a1a;
            padding-top: 6px;
            font-size: 12px;
            color: #555;
        }

        footer.doc-footer {
            margin-top: 48px;
            padding-top: 16px;
            border-top: 1px solid #ccc;
            font-size: 12px;
            color: #777;
        }

        .reprint-note {
            background: #FFF7E6;
            border: 1px solid #F0C36D;
            border-radius: 8px;
            padding: 10px 14px;
            font-size: 12.5px;
            margin-bottom: 24px;
            font-family: Georgia, serif;
        }

        @media print {
            body {
                padding: 0;
            }

            .reprint-note {
                display: none;
            }
        }
    </style>
</head>

<body>

    <div class="reprint-note">
        This is a reprint of your laboratory order, generated from your GabayMed account.
    </div>

    <header class="doc-header">
        <div>
            <h1>OMCDH</h1>
            <div style="font-size: 13px; color: #555;">Laboratory Order</div>
        </div>
        <div class="ref">
            Ref: <?php echo htmlspecialchars($referenceNumber); ?><br>
            <?php if (!empty($slipRequestNos)): ?>
                <?php echo count($slipRequestNos) === 1 ? 'Lab Request' : 'Lab Requests'; ?>: <?php echo htmlspecialchars(implode(', ', $slipRequestNos)); ?><br>
            <?php endif; ?>
            <?php echo htmlspecialchars($orderedDate); ?>
        </div>
    </header>

    <div class="meta-grid">
        <div>
            <div class="label">Patient</div>
            <?php echo htmlspecialchars($patientName); ?>
            <?php if ($age !== null): ?> (<?php echo (int) $age; ?> y/o<?php echo !empty($record['sex']) ? ', ' . ucfirst($record['sex']) : ''; ?>)<?php endif; ?>
                <?php $labGuardian = !empty($record['pat_user_id']) ? family_guardian_of($conn, (int) $record['pat_user_id']) : null; ?>
                <?php if ($labGuardian): ?>
                    <div style="font-size:12px;">Parent / guardian: <?php echo htmlspecialchars(trim($labGuardian['first_name'] . ' ' . $labGuardian['last_name'])); ?></div>
                <?php endif; ?>
        </div>
        <div>
            <div class="label">Ordering Physician</div>
            Dr. <?php echo htmlspecialchars(trim(($doctorFirst ?? '') . ' ' . ($doctorLast ?? ''))); ?>
            <?php if (!empty($doctorPrc)): ?><br><span style="font-size: 12px; color: #555;">PRC Lic. No. <?php echo htmlspecialchars((string) $doctorPrc); ?></span><?php endif; ?>
        </div>
        <div>
            <div class="label"><?php echo $confinementId > 0 ? 'Room / Location' : 'Department'; ?></div>
            <?php echo htmlspecialchars($departmentOrRoom); ?>
        </div>
        <div>
            <div class="label">Date Ordered</div>
            <?php echo htmlspecialchars($orderedDate); ?>
        </div>
    </div>

    <section>
        <h2>Tests Requested</h2>
        <table class="lab-table">
            <thead>
                <tr>
                    <?php if ($slipShowRequestColumn): ?>
                        <th>LR No.</th>
                    <?php endif; ?>
                    <th>Test</th>
                    <th>Section</th>
                    <th>Notes</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($labOrders as $t): ?>
                    <tr>
                        <?php if ($slipShowRequestColumn): ?>
                            <td><?php echo htmlspecialchars($t['request_no'] ?? '—'); ?></td>
                        <?php endif; ?>
                        <td><?php echo htmlspecialchars($t['test_name']); ?></td>
                        <td><?php echo htmlspecialchars($t['section_name'] ?? 'To be assigned by the lab'); ?></td>
                        <td><?php echo htmlspecialchars($t['notes'] ?? ''); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </section>

    <p style="font-size: 13px; color: #555;">
        Please present this slip at the Laboratory. Results should be returned to the ordering physician above.
    </p>

    <div class="signature-block">
        <div class="signature-line">Physician's Signature</div>
        <div class="signature-line">Date Received by Laboratory</div>
    </div>

    <footer class="doc-footer">
        <span>Reprinted <?php echo date("M j, Y g:i A"); ?></span>
    </footer>

    <script>
        window.addEventListener('load', function() {
            window.print();
        });
    </script>

</body>

</html>
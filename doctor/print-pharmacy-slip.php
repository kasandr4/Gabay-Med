<?php
// doctor/print-pharmacy-slip.php
// Pharmacy counter Rx slip - a second, narrower print output alongside
// print-consultation.php's Visit Summary. Modeled on the hospital's real
// paper Pharmacy Rx slip (NAME/AGE/DATE header, "Rx" list of items,
// "Prepared by" signature line - since 2026-10-01 the doctor's signature
// block with name, department, PRC Lic. No. and PTR No.; the Rx symbol
// marks only prescription-only medicines, inventory_medicines.requires_rx) rather than the Visit Summary's letter
// format, since that's the physical form staff actually hand across the
// pharmacy counter. Deliberately does NOT include Findings/Clinical
// Notes/Follow-up - the pharmacy slip only ever needs the medicine list.
//
// Same auth/ownership pattern as print-consultation.php / print-confinement-
// discharge.php: scoped to the logged-in doctor's own records only.
// Supports two sources, same "one shared presentation, two data sources"
// pattern as patient/prescriptions.php's $prescriptionGroups/$dischargeGroups
// merge - an outpatient consultation (?consultation_id=) or a confinement's
// take-home discharge medications (?confinement_id=). Exactly one must be
// given.

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/reference_number.php';
require_once '../includes/report_header.php'; // address + email lines (2026-12-08)

$doctorId = (int) $_SESSION['user_id'];
$consultationId = isset($_GET['consultation_id']) ? (int) $_GET['consultation_id'] : 0;
$confinementId = isset($_GET['confinement_id']) ? (int) $_GET['confinement_id'] : 0;

if ($consultationId <= 0 && $confinementId <= 0) {
    http_response_code(400);
    exit('Missing consultation_id or confinement_id.');
}

if ($confinementId > 0) {
    $stmt = $conn->prepare(
        "SELECT c.confinement_id, c.created_at, c.discharge_date,
                pat.first_name AS patient_first, pat.last_name AS patient_last, pat.birthdate, pat.sex,
                doc.first_name AS doctor_first, doc.last_name AS doctor_last,
                doc.prc_license_no AS doctor_prc, doc.ptr_no AS doctor_ptr,
                (SELECT department_name FROM departments WHERE department_id = doc.department_id) AS doctor_department
         FROM confinements c
         LEFT JOIN users pat ON pat.user_id = c.patient_id
         LEFT JOIN users doc ON doc.user_id = c.attending_doctor_id
         WHERE c.confinement_id = ? AND c.attending_doctor_id = ?
         LIMIT 1"
    );
    $stmt->bind_param("ii", $confinementId, $doctorId);
    $stmt->execute();
    $record = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$record) {
        http_response_code(404);
        exit('Confinement not found, or does not belong to you.');
    }

    if ($record['discharge_date'] === null) {
        http_response_code(409);
        exit('This patient has not been discharged yet — there is nothing to print until discharge is completed.');
    }

    $stmt = $conn->prepare(
        "SELECT dm.medicine_name, dm.quantity, dm.instructions, COALESCE(im.requires_rx, 1) AS requires_rx
         FROM confinement_discharge_medications dm
         LEFT JOIN inventory_medicines im ON im.medicine_id = dm.medicine_id
         WHERE dm.confinement_id = ? ORDER BY dm.discharge_medication_id ASC"
    );
    $stmt->bind_param("i", $confinementId);
    $stmt->execute();
    $prescriptions = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    if (count($prescriptions) === 0) {
        http_response_code(404);
        exit('No discharge medications were recorded for this confinement.');
    }

    $referenceNumber = format_confinement_reference($record['confinement_id'], $record['created_at']);
    $slipDate = $record['discharge_date'];
} else {
    $stmt = $conn->prepare(
        "SELECT c.consultation_id, a.appointment_id, a.created_at AS appointment_created_at, a.slot_start,
                pat.first_name AS patient_first, pat.last_name AS patient_last, pat.birthdate, pat.sex,
                doc.first_name AS doctor_first, doc.last_name AS doctor_last,
                doc.prc_license_no AS doctor_prc, doc.ptr_no AS doctor_ptr,
                (SELECT department_name FROM departments WHERE department_id = doc.department_id) AS doctor_department
         FROM consultations c
         JOIN appointments a ON a.appointment_id = c.appointment_id
         LEFT JOIN users pat ON pat.user_id = c.patient_id
         LEFT JOIN users doc ON doc.user_id = c.doctor_id
         WHERE c.consultation_id = ? AND c.doctor_id = ?
         LIMIT 1"
    );
    $stmt->bind_param("ii", $consultationId, $doctorId);
    $stmt->execute();
    $record = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$record) {
        http_response_code(404);
        exit('Consultation not found, or does not belong to you.');
    }

    $stmt = $conn->prepare(
        "SELECT p.medicine_name, p.quantity, p.instructions, COALESCE(im.requires_rx, 1) AS requires_rx
         FROM prescriptions p
         LEFT JOIN inventory_medicines im ON im.medicine_id = p.medicine_id
         WHERE p.consultation_id = ?"
    );
    $stmt->bind_param("i", $consultationId);
    $stmt->execute();
    $prescriptions = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    if (count($prescriptions) === 0) {
        http_response_code(404);
        exit('No prescription was issued for this consultation.');
    }

    $referenceNumber = format_appointment_reference($record['appointment_id'], $record['appointment_created_at']);
    $slipDate = $record['slot_start'];
}

$age = $record['birthdate'] ? floor((time() - strtotime($record['birthdate'])) / 31556926) : null;
$patientName = trim(($record['patient_first'] ?? '') . ' ' . ($record['patient_last'] ?? ''));
if ($patientName === '') {
    $patientName = 'Patient record unavailable';
}
$doctorName = trim(($record['doctor_first'] ?? '') . ' ' . ($record['doctor_last'] ?? ''));

// Laboratory tests ordered at the same visit (2026-10-05): the slip tells the
// patient to proceed to the laboratory with this request number.
$slipLabRequest = null;
if ($consultationId > 0) {
    $stmt = $conn->prepare(
        "SELECT lr.request_no, COUNT(lo.lab_order_id) AS tests, lr.priority
         FROM lab_requests lr JOIN lab_orders lo ON lo.lab_request_id = lr.lab_request_id
         WHERE lr.consultation_id = ? GROUP BY lr.lab_request_id ORDER BY lr.lab_request_id DESC LIMIT 1"
    );
    $stmt->bind_param("i", $consultationId);
    $stmt->execute();
    $slipLabRequest = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Pharmacy Slip - <?php echo htmlspecialchars($patientName); ?></title>
    <style>
        * {
            box-sizing: border-box;
        }

        body {
            font-family: 'Courier New', monospace;
            color: #1a1a1a;
            max-width: 480px;
            margin: 0 auto;
            padding: 32px 28px;
            line-height: 1.5;
        }

        header.slip-header {
            text-align: center;
            border-bottom: 2px solid #1a1a1a;
            padding-bottom: 10px;
            margin-bottom: 18px;
        }

        header.slip-header h1 {
            margin: 0;
            font-size: 17px;
            letter-spacing: 0.02em;
        }

        header.slip-header .subtitle {
            font-size: 12px;
            color: #555;
            margin-top: 2px;
        }

        /* Address and email lines, as on every report letterhead (2026-12-08) */
        header.slip-header .contact {
            font-size: 11px;
            color: #444;
        }

        .patient-fields {
            font-size: 13px;
            margin-bottom: 4px;
        }

        .patient-fields div {
            margin-bottom: 6px;
            border-bottom: 1px dotted #999;
            padding-bottom: 3px;
        }

        .patient-fields span.label {
            font-weight: bold;
            margin-right: 6px;
        }

        .pharmacy-label {
            text-align: center;
            font-weight: bold;
            letter-spacing: 0.15em;
            font-size: 13px;
            margin: 18px 0 6px;
        }

        .rx-mark {
            font-size: 22px;
            font-weight: bold;
            margin: 10px 0 10px;
        }

        ol.rx-list {
            list-style: none;
            counter-reset: rx;
            margin: 0 0 24px;
            padding: 0;
            font-size: 14px;
        }

        ol.rx-list li {
            counter-increment: rx;
            display: flex;
            align-items: baseline;
            gap: 6px;
            padding: 5px 0;
            border-bottom: 1px dotted #ccc;
        }

        ol.rx-list li::before {
            content: counter(rx) ".";
            flex: 0 0 auto;
        }

        ol.rx-list li .rx-item-name {
            flex: 1 1 auto;
        }

        ol.rx-list li .rx-item-instructions {
            display: block;
            font-size: 11.5px;
            color: #555;
            font-family: Georgia, serif;
        }

        ol.rx-list li .rx-item-qty {
            flex: 0 0 auto;
            min-width: 32px;
            text-align: right;
            border-bottom: 1px solid #1a1a1a;
        }

        ol.rx-list li .rx-item-mark {
            flex: 0 0 16px;
            font-weight: bold;
            font-size: 15px;
        }

        .lab-line {
            margin: -8px 0 20px;
            padding: 8px 10px;
            border: 1px dashed #1a1a1a;
            font-size: 12px;
        }

        .rx-legend {
            margin: -14px 0 20px;
            font-size: 10.5px;
            color: #555;
        }

        .sig-block {
            margin-left: auto;
            width: 240px;
            text-align: center;
            font-size: 12.5px;
            line-height: 1.45;
        }

        .sig-block .sig-line {
            border-bottom: 1px solid #1a1a1a;
            height: 34px;
            margin-bottom: 4px;
        }

        .sig-block .sig-name {
            font-weight: bold;
        }

        .sig-block .sig-meta {
            font-size: 11.5px;
        }

        .sig-block .sig-value {
            display: inline-block;
            min-width: 90px;
            border-bottom: 1px solid #1a1a1a;
        }

        footer.slip-footer {
            margin-top: 40px;
            font-size: 13px;
        }

        footer.slip-footer .signature-line {
            display: inline-block;
            border-bottom: 1px solid #1a1a1a;
            min-width: 220px;
            margin-left: 6px;
        }

        .ref-note {
            margin-top: 28px;
            font-size: 11px;
            color: #767676;
            text-align: right;
        }

        @media print {
            body {
                padding: 0;
            }
        }
    </style>
</head>

<body>

    <header class="slip-header">
        <h1>OMCDH</h1>
        <?php $lh = report_letterhead_lines(); ?>
        <?php if ($lh['address'] !== ''): ?><div class="contact"><?php echo htmlspecialchars($lh['address']); ?></div><?php endif; ?>
        <?php if ($lh['email'] !== ''): ?><div class="contact"><?php echo htmlspecialchars($lh['email']); ?></div><?php endif; ?>
        <div class="subtitle">Pharmacy Prescription Slip</div>
    </header>

    <div class="patient-fields">
        <div><span class="label">NAME:</span> <?php echo htmlspecialchars($patientName); ?></div>
        <div><span class="label">AGE:</span> <?php echo $age !== null ? (int) $age : ''; ?><?php echo $record['sex'] ? ' / ' . ucfirst($record['sex']) : ''; ?>
        </div>
        <div><span class="label">DATE:</span> <?php echo htmlspecialchars(date("M j, Y", strtotime($slipDate))); ?></div>
    </div>

    <div class="pharmacy-label">PHARMACY</div>
    <?php $anyRx = (bool) array_filter($prescriptions, fn($p) => (int) $p['requires_rx'] === 1); ?>

    <ol class="rx-list">
        <?php foreach ($prescriptions as $p): ?>
            <li>
                <span class="rx-item-mark" title="<?php echo (int) $p['requires_rx'] === 1 ? 'Prescription medicine' : 'Over-the-counter'; ?>"><?php echo (int) $p['requires_rx'] === 1 ? '℞' : ''; ?></span>
                <span class="rx-item-name">
                    <?php echo htmlspecialchars($p['medicine_name']); ?>
                    <?php if (!empty($p['instructions'])): ?>
                        <span class="rx-item-instructions"><?php echo htmlspecialchars($p['instructions']); ?></span>
                    <?php endif; ?>
                </span>
                <span class="rx-item-qty"><?php echo trim((string) ($p['quantity'] ?? '')) !== '' ? '#' . htmlspecialchars($p['quantity']) : '&nbsp;'; ?></span>
            </li>
        <?php endforeach; ?>
    </ol>
    <?php if ($anyRx): ?>
        <div class="rx-legend">℞ = prescription medicine (needs this signed reseta)</div>
    <?php endif; ?>
    <?php if ($slipLabRequest): ?>
        <div class="lab-line">
            LABORATORY: <strong><?php echo htmlspecialchars($slipLabRequest['request_no']); ?></strong>
            &mdash; <?php echo (int) $slipLabRequest['tests']; ?> test<?php echo (int) $slipLabRequest['tests'] === 1 ? '' : 's'; ?> ordered. Please proceed to the Laboratory.
        </div>
    <?php endif; ?>

    <footer class="slip-footer">
        <!-- Doctor's signature block (2026-10-01, panel revision: doctor's
             name and license, not "Prepared by"). PRC / PTR from
             users.prc_license_no / ptr_no (047_prescription_reseta.sql);
             a blank line when not on file yet, to write in by hand. -->
        <div class="sig-block">
            <div class="sig-line"></div>
            <div class="sig-name"><?php echo htmlspecialchars($doctorName !== '' ? 'Dr. ' . $doctorName : ''); ?></div>
            <?php if (!empty($record['doctor_department'])): ?>
                <div class="sig-meta"><?php echo htmlspecialchars($record['doctor_department']); ?></div>
            <?php endif; ?>
            <div class="sig-meta">PRC Lic. No. <span class="sig-value"><?php echo $record['doctor_prc'] ? htmlspecialchars($record['doctor_prc']) : '&nbsp;'; ?></span></div>
            <div class="sig-meta">PTR No. <span class="sig-value"><?php echo $record['doctor_ptr'] ? htmlspecialchars($record['doctor_ptr']) : '&nbsp;'; ?></span></div>
        </div>
    </footer>

    <div class="ref-note">Ref: <?php echo htmlspecialchars($referenceNumber); ?></div>

    <script>
        window.addEventListener('load', function() {
            window.print();
        });
    </script>

</body>

</html>
<?php
// patient/prescriptions.php
//
// REDESIGN 2026-10-15 (panel revisions): clickable panels with icons (To
// pick up / Released / Out of stock - not available / All, ?show=) and one
// card per prescription listing every medicine with its own status, the
// doctor's notes - the old table + View Details
// pop-up (assets/js/prescriptions.js) is no longer used here.

require_once '../includes/auth_guard.php';
require_role('patient');
require_once '../config/db.php';
require_once '../includes/status_labels.php';
require_once '../includes/reference_number.php'; // pharmacy QR (2026-10-16)
require_active_patient($conn);

$active_page = 'prescriptions';

// The logged-in patient's ID comes only from the session - never from the
// query string or a form field - so a patient can never view someone
// else's prescriptions by guessing an ID.
$patientId = (int) $_SESSION['user_id'];

// Family members (2026-10-12): also the children in My Family; ?person=
// picks one person, 0 / none = everyone.
require_once '../includes/family.php';
$family = family_people($conn, $patientId);
$person = family_selected_person($family);
$familyIdsSql = family_ids_sql($family, $person);
$show_patient_col = count($family) > 1 && $person === 0;

/**
 * Format a MySQL datetime/timestamp string for display.
 */
function formatRxDate($datetime)
{
    $timestamp = strtotime($datetime);
    return $timestamp ? date("M j, Y", $timestamp) : $datetime;
}

/**
 * Turn the consultations.outcome value into a display label. Not used for
 * the table's Status column anymore (see fill_status below), but kept
 * around in case another page still needs the same outcome vocabulary.
 */
function formatRxStatus($outcome)
{
    $map = [
        "discharged" => "Discharged",
        "confined"   => "Confined",
    ];
    return $map[$outcome] ?? ucfirst(str_replace('_', ' ', $outcome));
}

/**
 * Roll up the per-medicine dispense statuses (pending/dispensed/void) for
 * a prescription group into a single status to show in the table. Applies
 * equally to outpatient consultation groups and confinement discharge
 * groups (2026-09-07) - both are just "a group of medicines" from the
 * patient's point of view. Priority: if ANY medicine is still pending,
 * the whole group reads as "Pending" (there's still something
 * actionable). Otherwise, if any medicine was actually dispensed, it
 * reads as "Dispensed". Only when every medicine was voided does it read
 * as "Void".
 */
function computeFillStatus($medicines)
{
    // 'out_of_stock' (2026-09-27) is a pending line with no stock left -
    // see rx_display_status(). A group with something still dispensable
    // reads Pending; if everything left is out of stock, Out of Stock.
    //
    // 2026-10-15 (060_rx_out_of_stock.sql): the pharmacy can also MARK a line
    // Out of Stock (stored, closed - the patient buys it outside). Those
    // count like Not Available here: a visit where the rest was given reads
    // "Dispensed" (the medicine itself still shows "Out of Stock").
    $statuses = array_column($medicines, 'dispense_status');
    $waiting = array_map(fn($m) => ($m['stored_status'] ?? $m['dispense_status']) === 'pending' ? $m['dispense_status'] : null, $medicines);

    if (in_array('pending', $waiting, true)) {
        return 'pending';
    }
    if (in_array('out_of_stock', $waiting, true)) {
        return 'out_of_stock';
    }
    if (in_array('dispensed', $statuses, true)) {
        return 'dispensed';
    }
    if (in_array('out_of_stock', $statuses, true)) {
        return 'out_of_stock';
    }
    return 'void';
}

function formatFillStatus($fillStatus)
{
    // Same labels as everywhere else (includes/status_labels.php):
    // void = "Not Available", out_of_stock = "Out of Stock".
    $map = get_rx_status_labels();
    return $map[$fillStatus] ?? ucfirst($fillStatus);
}

// One row per prescribed medicine, joined back to the consultation it was
// issued under and the doctor who issued it. Scoped to this patient only
// via the WHERE clause (prepared statement, no string concatenation).
$sql = "SELECT
            c.consultation_id,
            p.patient_id    AS rx_patient_id,
            c.created_at    AS consultation_date,
            a.appointment_id,
            a.created_at    AS appointment_created_at,
            c.findings      AS diagnosis,
            c.clinical_notes,
            c.outcome,
            u.first_name    AS doctor_first_name,
            u.last_name     AS doctor_last_name,
            p.prescription_id,
            p.medicine_name,
            p.quantity,
            p.instructions,
            p.status        AS dispense_status,
            p.medicine_id,
            im.current_stock
        FROM prescriptions p
        INNER JOIN consultations c ON c.consultation_id = p.consultation_id
        LEFT JOIN appointments a ON a.appointment_id = c.appointment_id
        LEFT JOIN inventory_medicines im ON im.medicine_id = p.medicine_id
        INNER JOIN users u ON u.user_id = p.doctor_id
        WHERE p.patient_id IN ($familyIdsSql)
        ORDER BY c.created_at DESC, p.prescription_id ASC";

$stmt = $conn->prepare($sql);
$stmt->execute();
$result = $stmt->get_result();

// Group the flat medicine rows into one entry per consultation, since a
// single consultation can carry several prescribed medicines. "source"/
// "id"/"sort_ts" (2026-09-07) identify this group across the merge with
// confinement discharge medications below - kept as generic names rather
// than reusing "consultation_id" for both, since a confinement group has
// no consultation_id at all.
$prescriptionGroups = [];
while ($row = $result->fetch_assoc()) {
    $cid = $row['consultation_id'];

    if (!isset($prescriptionGroups[$cid])) {
        $prescriptionGroups[$cid] = [
            "source"          => "consultation",
            "id"              => (int) $cid,
            "patient_id"      => (int) $row['rx_patient_id'],
            "consultation_id" => $cid,
            // The visit's reference no. - what the pharmacy's Dispense
            // Medicines page scans or types to find this prescription.
            "reference"       => $row['appointment_id'] ? format_appointment_reference((int) $row['appointment_id'], $row['appointment_created_at']) : null,
            "date"            => formatRxDate($row['consultation_date']),
            "sort_ts"         => strtotime($row['consultation_date']),
            "doctor_name"     => "Dr. " . trim($row['doctor_first_name'] . " " . $row['doctor_last_name']),
            "diagnosis"       => $row['diagnosis'] !== '' ? $row['diagnosis'] : null,
            "notes"           => $row['clinical_notes'],
            "medicines"       => [],
        ];
    }

    $prescriptionGroups[$cid]['medicines'][] = [
        "name"         => $row['medicine_name'],
        "quantity"     => $row['quantity'],
        "instructions" => $row['instructions'],
        // Per-medicine fill status (see 022_link_prescriptions_to_dispense.sql
        // and staff/dispense-stock.php, which is what flips this to
        // 'dispensed'). Legacy rows created before that migration default
        // to 'pending' at the DB level even though they can never actually
        // be dispensed through that screen (no medicine_id link) - shown
        // as "Pending" here too, since that's still an accurate statement
        // of what has/hasn't happened to the medicine itself.
        "dispense_status" => rx_display_status($row['dispense_status'], $row['medicine_id'], $row['current_stock']),
        "stored_status"   => $row['dispense_status'],
    ];
}
$stmt->close();

// Discharge ("Medications to Continue") lines, added 2026-09-07 - these
// live in their own table (confinement_discharge_medications, see
// 023_confinement_discharge_medications.sql) because they're written by
// doctor/confinement-discharge-process.php at discharge time, not by the
// same consultation/prescriptions flow above. Before this, a patient's
// take-home discharge medicines only ever showed up on the "My
// Confinement" page's past-confinement history, never here - even though
// staff/dispense-stock.php already treats them as an equal, dispensable
// counterpart to a regular prescription. Folding them into this same page
// (and the same View Details / Print pattern, same fill-status rollup) is
// that fix.
$dischargeSql = "SELECT
            cf.confinement_id,
            cf.patient_id     AS rx_patient_id,
            cf.discharge_date,
            cf.created_at     AS confinement_created_at,
            cf.final_diagnosis,
            cf.discharge_medications AS notes,
            doc.first_name    AS doctor_first_name,
            doc.last_name     AS doctor_last_name,
            cdm.discharge_medication_id,
            cdm.medicine_name,
            cdm.quantity,
            cdm.instructions,
            cdm.status        AS dispense_status,
            cdm.medicine_id,
            im.current_stock
        FROM confinement_discharge_medications cdm
        INNER JOIN confinements cf ON cf.confinement_id = cdm.confinement_id
        LEFT JOIN inventory_medicines im ON im.medicine_id = cdm.medicine_id
        INNER JOIN users doc ON doc.user_id = cf.attending_doctor_id
        WHERE cf.patient_id IN ($familyIdsSql)
        ORDER BY cf.discharge_date DESC, cdm.discharge_medication_id ASC";

$stmt = $conn->prepare($dischargeSql);
$stmt->execute();
$result = $stmt->get_result();

$dischargeGroups = [];
while ($row = $result->fetch_assoc()) {
    $fid = $row['confinement_id'];

    if (!isset($dischargeGroups[$fid])) {
        $dischargeGroups[$fid] = [
            "source"          => "confinement",
            "id"              => (int) $fid,
            "patient_id"      => (int) $row['rx_patient_id'],
            "confinement_id"  => $fid,
            "reference"       => format_confinement_reference((int) $fid, $row['confinement_created_at']),
            "date"            => formatRxDate($row['discharge_date']),
            "sort_ts"         => strtotime($row['discharge_date']),
            "doctor_name"     => "Dr. " . trim($row['doctor_first_name'] . " " . $row['doctor_last_name']),
            "diagnosis"       => $row['final_diagnosis'] !== null && $row['final_diagnosis'] !== '' ? $row['final_diagnosis'] : null,
            "notes"           => $row['notes'],
            "medicines"       => [],
        ];
    }

    $dischargeGroups[$fid]['medicines'][] = [
        "name"             => $row['medicine_name'],
        "quantity"         => $row['quantity'],
        "instructions"     => $row['instructions'],
        "dispense_status"  => rx_display_status($row['dispense_status'], $row['medicine_id'], $row['current_stock']),
        "stored_status"    => $row['dispense_status'],
    ];
}
$stmt->close();

// Merge both sources into one list, newest first - a patient looking for
// "my prescriptions" shouldn't have to know or care which table a
// particular medicine came from.
$prescriptions = array_merge(array_values($prescriptionGroups), array_values($dischargeGroups));
usort($prescriptions, function ($a, $b) {
    return $b['sort_ts'] <=> $a['sort_ts'];
});

// Now that each group (from either source) has its full medicine list,
// roll up a single fill status (pending/dispensed/void) for the table's
// STATUS column. Applied uniformly across both sources so a discharge
// group with, say, one dispensed and one still-pending medicine reads
// exactly the same way an outpatient prescription would.
foreach ($prescriptions as &$rx) {
    $rx['fill_status']       = computeFillStatus($rx['medicines']);
    $rx['fill_status_label'] = formatFillStatus($rx['fill_status']);
}
unset($rx);

// Panels (2026-10-15 redesign): what's waiting at the pharmacy, what was
// given, and what the pharmacy couldn't give (Out of Stock / Not
// Available - buy it outside). ?show= picks one; the default is all.
require_once 'includes/portal_ui.php';
$rx_bucket = function (string $fill): string {
    if ($fill === 'pending') return 'pending';
    if ($fill === 'dispensed') return 'dispensed';
    return 'unavailable';
};
$rx_counts = ['pending' => 0, 'dispensed' => 0, 'unavailable' => 0];
foreach ($prescriptions as $rx) {
    $rx_counts[$rx_bucket($rx['fill_status'])]++;
}
$show = pp_show(['pending', 'dispensed', 'unavailable']);
$shown = $show === '' ? $prescriptions : array_values(array_filter($prescriptions, fn($rx) => $rx_bucket($rx['fill_status']) === $show));
$rx_pill = ['pending' => 'is-amber', 'dispensed' => 'is-green', 'out_of_stock' => 'is-red', 'void' => 'is-red'];
$rx_labels = get_rx_status_labels();
$show_titles = ['' => 'All prescriptions', 'pending' => 'To pick up', 'dispensed' => 'Released', 'unavailable' => 'Not given by the pharmacy'];
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Prescriptions - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/family.css?v=<?= @filemtime(__DIR__ . '/../assets/css/family.css') ?>">
    <link rel="stylesheet" href="../assets/css/patient-portal.css?v=<?= @filemtime(__DIR__ . '/../assets/css/patient-portal.css') ?>">
    <style>
        /* Pharmacy QR on prescriptions waiting to be claimed (2026-10-16) */
        .pp-rxqr {
            display: flex;
            align-items: center;
            gap: 16px;
            margin-top: 12px;
            padding: 12px 14px;
            border: 1px solid var(--border-color);
            border-radius: 12px;
            background: var(--gm-n-25);
        }

        .pp-rxqr-code {
            width: 110px;
            height: 110px;
            flex-shrink: 0;
            background: var(--gm-white);
        }

        .pp-rxqr-code img,
        .pp-rxqr-code canvas {
            display: block;
            width: 110px;
            height: 110px;
        }

        .pp-rxqr-text {
            display: flex;
            flex-direction: column;
            gap: 4px;
            font-size: 14px; /* was 13px - body text min 14px (WCAG, 2026-12-06) */
            color: var(--text-muted);
            min-width: 0;
        }

        .pp-rxqr-text b {
            color: var(--text-dark);
            font-size: 14px;
        }

        .pp-rxqr-text .pp-ref {
            margin-top: 2px;
            font-size: 14px; /* was 13px - body text min 14px (WCAG, 2026-12-06) */
            overflow-wrap: anywhere;
        }

        @media (max-width: 480px) {
            .pp-rxqr {
                align-items: flex-start;
            }

            .pp-rxqr-code,
            .pp-rxqr-code img,
            .pp-rxqr-code canvas {
                width: 92px;
                height: 92px;
            }
        }
    </style>
</head>

<body>
    <div class="app-layout">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content pp-page">
            <div class="page-header">
                <h1 class="page-title">Prescriptions</h1>
                <p class="page-subtitle"><?= count($family) > 1 ? 'Medicines prescribed to you and your family, and what the pharmacy has released.' : 'Medicines your doctor prescribed, and what the pharmacy has released.' ?></p>
            </div>

            <?php family_render_person_filter($family, $person); ?>

            <div class="pp-stats">
                <?= stat_panel(pp_panel_href('pending', $show), 'amber', 'clock', $rx_counts['pending'], 'To pick up', $show === 'pending') ?>
                <?= stat_panel(pp_panel_href('dispensed', $show), 'green', 'check', $rx_counts['dispensed'], 'Released', $show === 'dispensed') ?>
                <?= stat_panel(pp_panel_href('unavailable', $show), 'red', 'alert', $rx_counts['unavailable'], 'Out of stock / not available', $show === 'unavailable') ?>
                <?= stat_panel(pp_panel_href('', $show), 'teal', 'pill', count($prescriptions), 'All prescriptions', $show === '') ?>
            </div>

            <?php if (empty($prescriptions)): ?>
                <section class="pp-card">
                    <div class="pp-empty">
                        <div class="pp-empty-ic"><?= pp_icon('pill', 24) ?></div>
                        <h3>No prescriptions yet</h3>
                        <p>Medicines your doctor prescribes at a visit, or when you go home from a confinement, will show here.</p>
                        <a href="dashboard.php" class="pp-btn">Back to Home</a>
                    </div>
                </section>
            <?php else: ?>
                <?php pp_toolbar($show_titles[$show], 'rxList', 'Search medicine, doctor, diagnosis…', $show, 'Show all', ['doctor' => 'All doctors', 'type' => 'All types'], true); ?>

                <div class="pp-list" id="rxList">
                    <?php if (!$shown): ?>
                        <div class="pp-nomatch">Nothing here right now.</div>
                    <?php endif; ?>
                    <?php foreach ($shown as $rx):
                        $isDischarge = $rx['source'] === 'confinement';
                    ?>
                        <article class="pp-item" data-f-doctor="<?= htmlspecialchars($rx['doctor_name']) ?>" data-f-type="<?= $isDischarge ? 'Take-home after confinement' : 'Outpatient visit' ?>" data-date="<?= date('Y-m-d', $rx['sort_ts']) ?>">
                            <div class="pp-row">
                                <?= pp_dateblk($rx['sort_ts']) ?>
                                <div class="pp-main">
                                    <div class="pp-title">
                                        <?= $rx['diagnosis'] !== null ? htmlspecialchars($rx['diagnosis']) : 'Prescription' ?>
                                        <span class="pp-tag <?= $isDischarge ? 'is-vio' : '' ?>"><?= $isDischarge ? 'Take-home after confinement' : 'Outpatient visit' ?></span>
                                        <?php if ($show_patient_col): ?><?= family_person_tag($family, (int) ($rx['patient_id'] ?? 0)) ?><?php endif; ?>
                                    </div>
                                    <div class="pp-meta">
                                        <span><?= pp_icon('user', 13) ?><?= htmlspecialchars($rx['doctor_name']) ?></span>
                                        <span><?= pp_icon('pill', 13) ?><?= count($rx['medicines']) ?> medicine<?= count($rx['medicines']) === 1 ? '' : 's' ?></span>
                                    </div>
                                </div>
                                <div class="pp-side">
                                    <span class="pp-pill <?= $rx_pill[$rx['fill_status']] ?? '' ?>"><?= htmlspecialchars($rx['fill_status_label']) ?></span>
                                </div>
                            </div>
                            <div class="pp-body">
                                <?php foreach ($rx['medicines'] as $m): ?>
                                    <div class="pp-line">
                                        <span class="pp-line-ic"><?= pp_icon('pill', 15) ?></span>
                                        <div class="pp-line-main">
                                            <b><?= htmlspecialchars($m['name']) ?></b>
                                            <?php if (!empty($m['instructions'])): ?><small><?= htmlspecialchars($m['instructions']) ?></small><?php endif; ?>
                                        </div>
                                        <?php if ($m['quantity'] !== null && $m['quantity'] !== ''): ?><span class="pp-qty"><span class="num"><?= htmlspecialchars($m['quantity']) ?></span><?= is_numeric($m['quantity']) ? ' pcs' : '' ?></span><?php endif; ?>
                                        <span class="pp-pill is-sm <?= $rx_pill[$m['dispense_status']] ?? '' ?>"><?= htmlspecialchars($rx_labels[$m['dispense_status']] ?? ucfirst($m['dispense_status'])) ?></span>
                                    </div>
                                <?php endforeach; ?>
                                <?php if (!empty($rx['notes'])): ?>
                                    <div class="pp-note"><b><?= $isDischarge ? 'Discharge notes' : "Doctor's notes" ?></b><?= nl2br(htmlspecialchars($rx['notes'])) ?></div>
                                <?php endif; ?>
                                <?php if ($rx['fill_status'] === 'pending' && !empty($rx['reference'])): ?>
                                    <!-- Pharmacy QR (2026-10-16): the pharmacy's Dispense Medicines
                                         page scans this to open the prescription. -->
                                    <div class="pp-rxqr">
                                        <div class="pp-rxqr-code" data-qr="<?= htmlspecialchars($rx['reference']) ?>" aria-label="QR code for <?= htmlspecialchars($rx['reference']) ?>"></div>
                                        <div class="pp-rxqr-text">
                                            <b>Show this at the hospital pharmacy</b>
                                            <span>The pharmacy scans it to find your medicines. You can also give the reference no.</span>
                                            <span class="pp-ref"><?= htmlspecialchars($rx['reference']) ?></span>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="pp-foot">
                                <?php if ($rx['fill_status'] === 'pending'): ?>
                                    <span class="pp-foot-note is-amber"><?= pp_icon('info', 14) ?> Ready to claim at the hospital pharmacy — show the QR above or give your name.</span>
                                <?php elseif ($rx_bucket($rx['fill_status']) === 'unavailable'): ?>
                                    <span class="pp-foot-note"><?= pp_icon('info', 14) ?> The hospital pharmacy couldn't give this — you may buy it outside.</span>
                                <?php else: ?>
                                    <span class="pp-foot-note"><?= pp_icon('check-s', 14) ?> Released by the pharmacy.</span>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </main>
    </div>

    <script src="../assets/js/patient-portal.js?v=<?= @filemtime(__DIR__ . '/../assets/js/patient-portal.js') ?>"></script>
    <script src="../assets/js/qrcode.min.js"></script>
    <script>
        // Draw each pharmacy QR (same library and colours as the appointment QR on Home).
        document.querySelectorAll('.pp-rxqr-code[data-qr]').forEach(function(el) {
            // The QR is drawn on a canvas, which can't read var(): pass the real colours.
            var tokens = getComputedStyle(document.documentElement);
            new QRCode(el, {
                text: el.dataset.qr,
                width: 220,
                height: 220,
                colorDark: tokens.getPropertyValue('--gm-dark-800').trim() || 'black',
                colorLight: tokens.getPropertyValue('--gm-white').trim() || 'white',
                correctLevel: QRCode.CorrectLevel.M
            });
        });
    </script>
</body>

</html>
<?php
// staff/prescription-queue.php - "Dispense Medicines" (Inventory staff)
//
// REDESIGN (2026-10-15, panel revision): Prescription Queue and the old
// reference-number page (staff/dispense-stock.php, which now just sends
// people here) are ONE page:
//   * panels on top in the same format as every other module
//     (includes/stat_icons.php stat_panel()), and clickable: Waiting (all) /
//     Outpatient / Discharge medicines / Can't release yet
//   * the waiting list on the left, oldest first (FIFO); the picked
//     prescription opens on the right - no pop-up. After Release the next one
//     opens by itself
//   * search by patient name or reference no. (GM-... / GMC-...), or scan a QR
//     with the camera / a USB scanner (the QR holds the signed reference no.)
//   * amounts in boxes + pcs (includes/pack_units.php; strips removed 2026-12-03)
//   * STOCK NUMBERS HIDDEN (2026-10-16, panel revisions): the counter only
//     sees whether a medicine is Available / Low / Not enough for the full
//     amount - never how many are left. The pharmacist still sees stock
//     before -> after in the Audit Trail.
//   * BLIND COUNTS (2026-12-06): Pharmacy Staff count stock blind, so the
//     page source carries no stock number either - no max= / data-stock= on
//     the PCS box, no stock text in the line data, and a short line keeps
//     the prescribed amount (the staff types what they really hand over).
//     More than is in stock is refused by dispense-actions.php with a
//     message that has no number.
//   * "Mark Out of Stock" for a medicine in the catalog with none left
//     (060_rx_out_of_stock.sql), so the rest of the prescription can be given
//     now; "Mark Not Available" stays for a medicine not in the catalog
//   * "Released today" tab: who got what, and by whom
//
// The page only reads. Release / Mark ... go to staff/dispense-actions.php,
// which re-verifies the signed reference number and re-reads everything
// server-side before writing (assets/js/prescription-queue.js).

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('inventory');
require_once '../config/db.php';
require_once '../includes/expiry_sweep.php';
// Expired batches out of stock before this page reads any stock numbers.
run_expiry_sweep($conn);
require_once '../includes/reference_number.php';
require_once '../includes/rx_stock_log.php';
require_once '../includes/pack_units.php';
require_once '../includes/stat_icons.php';
require_once '../includes/family.php';
require_once '../includes/csrf.php';

$current_page = 'prescription-queue';
$h = fn($v) => htmlspecialchars((string) $v);

const DM_PRIORITY = ['senior' => 'Senior Citizen', 'pwd' => 'PWD', 'ip' => 'IP'];

/** "6 min", "1 h 20 min", "3 days" */
function dm_waited(string $since): string
{
    $m = max(0, intdiv(time() - strtotime($since), 60));
    if ($m < 60) {
        return $m . ' min';
    }
    if ($m < 1440) {
        return intdiv($m, 60) . ' h' . ($m % 60 ? ' ' . ($m % 60) . ' min' : '');
    }
    $d = intdiv($m, 1440);
    return $d . ' day' . ($d === 1 ? '' : 's');
}

// ------------------------------------------------------------------
// "Why isn't this reference waiting?" - for a typed / scanned reference
// that isn't in the list. Read only.
// ------------------------------------------------------------------
if (isset($_GET['why'])) {
    header('Content-Type: application/json');
    $ref = strtoupper(trim((string) $_GET['why']));
    $msg = 'No visit has that reference no. Check it and try again.';
    if (($aid = parse_appointment_reference($ref)) !== null) {
        $st = $conn->prepare("SELECT a.appointment_id, a.created_at, a.status, u.first_name, u.last_name FROM appointments a JOIN users u ON u.user_id = a.patient_id WHERE a.appointment_id = ?");
        $st->bind_param('i', $aid);
        $st->execute();
        $a = $st->get_result()->fetch_assoc();
        $st->close();
        if ($a && verify_appointment_reference($ref, $a['appointment_id'], $a['created_at'])) {
            $name = trim($a['first_name'] . ' ' . $a['last_name']);
            $st = $conn->prepare("SELECT p.status, COUNT(*) n FROM prescriptions p JOIN consultations c ON c.consultation_id = p.consultation_id WHERE c.appointment_id = ? GROUP BY p.status");
            $st->bind_param('i', $aid);
            $st->execute();
            $by = array_column($st->get_result()->fetch_all(MYSQLI_ASSOC), 'n', 'status');
            $st->close();
            $msg = !$by
                ? ($a['status'] === 'completed' ? "{$name}'s doctor didn't prescribe any medicine on this visit." : "{$name} hasn't been seen by the doctor yet - no prescription.")
                : "{$name}'s medicines for this visit were already given" . (isset($by['out_of_stock']) || isset($by['void']) ? ' or marked Out of Stock / Not Available.' : '.');
        }
    } elseif (($cid = parse_confinement_reference($ref)) !== null) {
        $st = $conn->prepare("SELECT c.confinement_id, c.created_at, u.first_name, u.last_name FROM confinements c JOIN users u ON u.user_id = c.patient_id WHERE c.confinement_id = ?");
        $st->bind_param('i', $cid);
        $st->execute();
        $c = $st->get_result()->fetch_assoc();
        $st->close();
        if ($c && verify_confinement_reference($ref, $c['confinement_id'], $c['created_at'])) {
            $st = $conn->prepare("SELECT COUNT(*) FROM confinement_discharge_medications WHERE confinement_id = ?");
            $st->bind_param('i', $cid);
            $st->execute();
            $n = (int) $st->get_result()->fetch_row()[0];
            $st->close();
            $name = trim($c['first_name'] . ' ' . $c['last_name']);
            $msg = $n ? "{$name}'s discharge medicines were already given or marked." : "No discharge medicines were ordered for {$name} yet.";
        }
    }
    echo json_encode(['message' => $msg]);
    exit;
}

// ------------------------------------------------------------------
// Everything waiting: outpatient prescriptions (one group per
// consultation) + confinement discharge medicines (one per confinement).
// ------------------------------------------------------------------
$groups = [];
$addLine = function (array $row, string $kind) use (&$groups, $conn) {
    $key = $kind === 'prescription' ? 'rx-' . $row['consultation_id'] : 'cf-' . $row['confinement_id'];
    if (!isset($groups[$key])) {
        $groups[$key] = [
            'key' => $key,
            'type' => $kind === 'prescription' ? 'outpatient' : 'discharge',
            'reference' => $kind === 'prescription'
                ? format_appointment_reference((int) $row['appointment_id'], $row['visit_created_at'])
                : format_confinement_reference((int) $row['confinement_id'], $row['visit_created_at']),
            'appointment_id' => (int) ($row['appointment_id'] ?? 0),
            'consultation_id' => (int) ($row['consultation_id'] ?? 0),
            'confinement_id' => (int) ($row['confinement_id'] ?? 0),
            'patient_id' => (int) $row['patient_id'],
            'patient' => trim($row['patient_first'] . ' ' . $row['patient_last']),
            'sex' => $row['sex'],
            'birthdate' => $row['birthdate'],
            'priority' => $row['priority_type'] ?? 'regular',
            'guardian' => $row['g_first'] ? trim($row['g_first'] . ' ' . $row['g_last']) : null,
            'doctor' => 'Dr. ' . trim($row['doctor_first'] . ' ' . $row['doctor_last']),
            'prc' => $row['prc_license_no'],
            'department' => $row['department_name'],
            'diagnosis' => trim((string) $row['diagnosis']) !== '' ? $row['diagnosis'] : '—',
            'date' => $row['prescribed_at'],
            'lines' => [],
            'n_out' => 0,
            'n_cat' => 0,
        ];
    }
    $linked = $row['medicine_id'] !== null;
    $stock = $linked ? (int) $row['current_stock'] : null;
    $pack = pack_of($row);
    $blocked = !$linked ? 'catalog' : ($stock <= 0 ? 'stock' : null);
    $lineId = (int) $row['line_id'];
    $groups[$key]['lines'][] = [
        'line_id' => $lineId,
        'medicine_id' => $linked ? (int) $row['medicine_id'] : null,
        'name' => $row['medicine_name'],
        'quantity' => trim((string) $row['quantity']) !== '' ? $row['quantity'] : '—',
        'parsed_qty' => preg_match('/^\d+$/', trim((string) $row['quantity'])) ? (int) $row['quantity'] : null,
        'instructions' => $row['instructions'],
        'stock' => $stock,
        'low' => $linked && $stock > 0 && $stock <= (int) $row['minimum_stock'],
        'pack' => $pack,
        'pack_text' => $linked ? pack_description($pack) : '',
        'blocked' => $blocked,
        // Recorded once in the audit trail the first time it's found blocked.
        'blocked_text' => $blocked === 'catalog'
            ? 'Not in the pharmacy catalog — it can’t be given here.'
            : ($blocked === 'stock'
                ? rx_out_of_stock_text(rx_log_out_of_stock_once($conn, (int) $_SESSION['user_id'], 'staff', $kind, $lineId, (int) $row['medicine_id'], (string) $row['medicine_name'], (int) $row['patient_id']))
                : null),
    ];
    if ($blocked === 'stock') {
        $groups[$key]['n_out']++;
    }
    if ($blocked === 'catalog') {
        $groups[$key]['n_cat']++;
    }
};

$medCols = "im.unit, im.current_stock, im.minimum_stock, im.units_per_box, im.box_label";
$patCols = "pat.user_id AS patient_id, pat.first_name AS patient_first, pat.last_name AS patient_last, pat.sex, pat.birthdate, pat.priority_type,
            g.first_name AS g_first, g.last_name AS g_last,
            doc.first_name AS doctor_first, doc.last_name AS doctor_last, doc.prc_license_no, dep.department_name";

$res = $conn->query(
    "SELECT c.consultation_id, c.created_at AS prescribed_at, c.findings AS diagnosis, a.appointment_id, a.created_at AS visit_created_at,
            p.prescription_id AS line_id, p.medicine_name, p.medicine_id, p.quantity, p.instructions, $medCols, $patCols
     FROM prescriptions p
     JOIN consultations c ON c.consultation_id = p.consultation_id
     JOIN appointments a ON a.appointment_id = c.appointment_id
     JOIN users pat ON pat.user_id = p.patient_id
     LEFT JOIN users g ON g.user_id = pat.guardian_id
     JOIN users doc ON doc.user_id = p.doctor_id
     LEFT JOIN departments dep ON dep.department_id = doc.department_id
     LEFT JOIN inventory_medicines im ON im.medicine_id = p.medicine_id
     WHERE p.status = 'pending'
     ORDER BY c.created_at ASC, p.prescription_id ASC"
);
foreach ($res->fetch_all(MYSQLI_ASSOC) as $row) {
    $addLine($row, 'prescription');
}
$res = $conn->query(
    // prescribed_at: when the discharge medicines were written (cdm.created_at).
    // discharge_date is a DATE only, so it read as 12:00 AM - the patient
    // looked like they had waited since midnight and always jumped to the
    // top of the oldest-first list (2026-10-16).
    "SELECT cf.confinement_id, COALESCE(cdm.created_at, cf.discharge_date, cf.created_at) AS prescribed_at, cf.final_diagnosis AS diagnosis, cf.created_at AS visit_created_at,
            cdm.discharge_medication_id AS line_id, cdm.medicine_name, cdm.medicine_id, cdm.quantity, cdm.instructions, $medCols, $patCols
     FROM confinement_discharge_medications cdm
     JOIN confinements cf ON cf.confinement_id = cdm.confinement_id
     JOIN users pat ON pat.user_id = cf.patient_id
     LEFT JOIN users g ON g.user_id = pat.guardian_id
     JOIN users doc ON doc.user_id = cf.attending_doctor_id
     LEFT JOIN departments dep ON dep.department_id = doc.department_id
     LEFT JOIN inventory_medicines im ON im.medicine_id = cdm.medicine_id
     WHERE cdm.status = 'pending'
     ORDER BY cf.created_at ASC, cdm.discharge_medication_id ASC"
);
foreach ($res->fetch_all(MYSQLI_ASSOC) as $row) {
    $addLine($row, 'discharge');
}
$groups = array_values($groups);
usort($groups, fn($a, $b) => [strtotime($a['date']), $a['key']] <=> [strtotime($b['date']), $b['key']]);
foreach ($groups as $i => &$g) {
    $g['no'] = $i + 1;
    $g['blocked'] = $g['n_out'] + $g['n_cat'] > 0;
}
unset($g);

$count = [
    'all' => count($groups),
    'outpatient' => count(array_filter($groups, fn($g) => $g['type'] === 'outpatient')),
    'discharge' => count(array_filter($groups, fn($g) => $g['type'] === 'discharge')),
    'blocked' => count(array_filter($groups, fn($g) => $g['blocked'])),
];

$tab = ($_GET['tab'] ?? '') === 'released' ? 'released' : 'waiting';
$show = in_array($_GET['show'] ?? '', ['outpatient', 'discharge', 'blocked'], true) ? $_GET['show'] : 'all';
$q = trim((string) ($_GET['q'] ?? ''));

$shown = array_values(array_filter($groups, fn($g) => $show === 'all' || ($show === 'blocked' ? $g['blocked'] : $g['type'] === $show)));
$selKey = $_GET['rx'] ?? '';
$selected = null;
foreach ($groups as $g) {
    if ($g['key'] === $selKey) {
        $selected = $g;
    }
}
if (!$selected && $q !== '') {
    $qq = mb_strtolower($q);
    foreach ($shown as $g) {
        if (str_contains(mb_strtolower($g['patient']), $qq) || str_contains(mb_strtolower($g['reference']), $qq)) {
            $selected = $g;
            break;
        }
    }
}
if (!$selected && $q === '') {
    $selected = $shown[0] ?? null;
}

// ------------------------------------------------------------------
// Released today: every medicine given + every line marked today.
// ------------------------------------------------------------------
$released = [];
$res = $conn->query(
    "SELECT mel.scanned_at AS at, im.name AS medicine, im.unit, im.units_per_box, im.box_label,
            mel.units_deducted, mel.boxes_scanned,
            CONCAT(u.first_name, ' ', u.last_name) AS staff_name,
            COALESCE(pat.first_name, cpat.first_name) AS pf, COALESCE(pat.last_name, cpat.last_name) AS pl,
            a.appointment_id, a.created_at AS a_created, cf.confinement_id, cf.created_at AS cf_created
     FROM medicine_exit_log mel
     JOIN inventory_medicines im ON im.medicine_id = mel.medicine_id
     JOIN users u ON u.user_id = mel.staff_id
     LEFT JOIN prescriptions p ON p.prescription_id = mel.prescription_id
     LEFT JOIN consultations c ON c.consultation_id = p.consultation_id
     LEFT JOIN appointments a ON a.appointment_id = c.appointment_id
     LEFT JOIN users pat ON pat.user_id = p.patient_id
     LEFT JOIN confinement_discharge_medications cdm ON cdm.discharge_medication_id = mel.confinement_discharge_medication_id
     LEFT JOIN confinements cf ON cf.confinement_id = cdm.confinement_id
     LEFT JOIN users cpat ON cpat.user_id = cf.patient_id
     WHERE mel.scanned_at >= CURDATE()
     ORDER BY mel.scanned_at DESC, mel.log_id DESC"
);
foreach ($res ? $res->fetch_all(MYSQLI_ASSOC) : [] as $r) {
    $pieces = (int) ($r['units_deducted'] ?: $r['boxes_scanned']);
    $pack = pack_of($r);
    $released[] = [
        'kind' => 'given',
        'at' => $r['at'],
        'patient' => $r['pf'] ? trim($r['pf'] . ' ' . $r['pl']) : '—',
        'ref' => $r['appointment_id'] ? format_appointment_reference((int) $r['appointment_id'], $r['a_created'])
            : ($r['confinement_id'] ? format_confinement_reference((int) $r['confinement_id'], $r['cf_created']) : ''),
        'medicine' => $r['medicine'],
        'given' => number_format($pieces) . ' ' . pack_unit_word($pieces, $pack['unit']),
        'given_pack' => $pack['box'] ? pack_breakdown($pieces, $pack) : '',
        'by' => $r['staff_name'],
    ];
}
$res = $conn->query(
    "SELECT al.logged_at AS at, al.action, al.details, CONCAT(u.first_name, ' ', u.last_name) AS staff_name, CONCAT(pat.first_name, ' ', pat.last_name) AS patient
     FROM audit_log al LEFT JOIN users u ON u.user_id = al.user_id LEFT JOIN users pat ON pat.user_id = al.patient_id
     WHERE al.logged_at >= CURDATE() AND al.action IN ('prescription_line_marked_out_of_stock', 'prescription_line_voided')"
);
foreach ($res ? $res->fetch_all(MYSQLI_ASSOC) : [] as $r) {
    $released[] = [
        'kind' => $r['action'] === 'prescription_line_voided' ? 'na' : 'out',
        'at' => $r['at'],
        'patient' => $r['patient'] ?: '—',
        'medicine' => preg_match('/^[^(]*\((.*)\) marked/u', (string) $r['details'], $m) ? $m[1] : '',
        'by' => $r['staff_name'],
    ];
}
usort($released, fn($a, $b) => strcmp($b['at'], $a['at']));
$givenToday = count(array_filter($released, fn($r) => $r['kind'] === 'given'));

$panelHref = fn(string $s) => 'prescription-queue.php' . ($s === 'all' ? '' : '?show=' . $s);
$keep = fn(array $extra = []) => 'prescription-queue.php?' . http_build_query(array_filter(['show' => $show !== 'all' ? $show : null, 'q' => $q !== '' ? $q : null] + $extra));
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Dispense Medicines - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/inspector.css">
    <link rel="stylesheet" href="../assets/css/dispense.css?v=<?= @filemtime(__DIR__ . '/../assets/css/dispense.css') ?>">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content dm-page">
            <header class="page-header">
                <div>
                    <h1>Dispense Medicines</h1>
                    <p class="page-subtitle">Prescriptions and discharge medicines waiting to be given out — oldest first.</p>
                </div>
                <div class="header-actions"><span class="header-date"><?= $h(date('F j, Y')) ?></span></div>
            </header>

            <section class="stats-grid stats-4i">
                <?= stat_panel($panelHref('all'), 'amber', 'clock', $count['all'], 'Waiting', $tab === 'waiting' && $show === 'all') ?>
                <?= stat_panel($panelHref('outpatient'), 'blue', 'clipboard', $count['outpatient'], 'Outpatient', $tab === 'waiting' && $show === 'outpatient') ?>
                <?= stat_panel($panelHref('discharge'), 'teal', 'pill', $count['discharge'], 'Discharge medicines', $tab === 'waiting' && $show === 'discharge') ?>
                <?= stat_panel($panelHref('blocked'), 'red', 'alert', $count['blocked'], "Can't release yet", $tab === 'waiting' && $show === 'blocked') ?>
            </section>

            <nav class="dm-tabs" aria-label="Views">
                <a href="prescription-queue.php" class="<?= $tab === 'waiting' ? 'on' : '' ?>">Waiting <em><?= $count['all'] ?></em></a>
                <a href="prescription-queue.php?tab=released" class="<?= $tab === 'released' ? 'on' : '' ?>">Released today <em><?= $givenToday ?></em></a>
            </nav>

            <?php if ($tab === 'released'): ?>
                <!-- ============ Released today ============ -->
                <section class="card dm-card">
                    <div class="dm-search" style="max-width:420px">
                        <input type="text" data-search-box id="dmHistSearch" placeholder="Patient, medicine or reference no." aria-label="Search released today">
                    </div>
                    <?php if (!$released): ?>
                        <div class="dm-empty">Nothing released yet today.</div>
                    <?php else: ?>
                        <div class="table-wrap">
                            <table class="dm-table" id="dmHist">
                                <thead>
                                    <tr>
                                        <th>Time</th>
                                        <th>Patient</th>
                                        <th>Medicine</th>
                                        <th>Given</th>
                                        <th>By</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($released as $r): ?>
                                        <?php if ($r['kind'] === 'given'): ?>
                                            <tr data-search="<?= $h(mb_strtolower($r['patient'] . ' ' . $r['medicine'] . ' ' . $r['ref'])) ?>">
                                                <td><span class="num"><?= $h(date('g:i A', strtotime($r['at']))) ?></span></td>
                                                <td><b><?= $h($r['patient']) ?></b><span class="dm-s dm-mono"><?= $h($r['ref']) ?></span></td>
                                                <td><?= $h($r['medicine']) ?></td>
                                                <td><b><?= $h($r['given']) ?></b><?php if ($r['given_pack']): ?><span class="dm-s"><?= $h($r['given_pack']) ?></span><?php endif; ?></td>
                                                <td><?= $h($r['by']) ?></td>
                                            </tr>
                                        <?php else: ?>
                                            <tr class="dm-marked" data-search="<?= $h(mb_strtolower($r['patient'] . ' ' . $r['medicine'])) ?>">
                                                <td><span class="num"><?= $h(date('g:i A', strtotime($r['at']))) ?></span></td>
                                                <td><b><?= $h($r['patient']) ?></b></td>
                                                <td><?= $h($r['medicine']) ?></td>
                                                <td><span class="insp-pill <?= $r['kind'] === 'out' ? 'warn' : 'gray' ?>"><?= $r['kind'] === 'out' ? 'Marked Out of Stock' : 'Marked Not Available' ?></span></td>
                                                <td><?= $h($r['by']) ?></td>
                                            </tr>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>

            <?php else: ?>
                <!-- ============ Waiting ============ -->
                <div class="dm-split">
                    <section class="card dm-card dm-list" aria-label="Waiting list">
                        <div id="dmScan" class="dm-scan" hidden>
                            <div id="dmCamView" class="dm-cam"></div>
                            <p>Point the camera at the QR. <button type="button" class="dm-link" id="dmScanStop">Stop camera</button></p>
                        </div>
                        <form class="dm-search" method="GET" action="prescription-queue.php" id="dmSearchForm">
                            <?php if ($show !== 'all'): ?><input type="hidden" name="show" value="<?= $h($show) ?>"><?php endif; ?>
                            <input type="text" data-search-box name="q" id="dmSearch" value="<?= $h($q) ?>" placeholder="Patient name or reference no." aria-label="Search waiting list" autocomplete="off">
                            <button type="button" class="btn btn-secondary dm-scan-btn" id="dmScanBtn" title="Scan a QR with the camera">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                                    <path d="M3 7V5a2 2 0 0 1 2-2h2M17 3h2a2 2 0 0 1 2 2v2M21 17v2a2 2 0 0 1-2 2h-2M7 21H5a2 2 0 0 1-2-2v-2" />
                                    <rect x="7" y="7" width="10" height="10" rx="1" />
                                </svg>Scan
                            </button>
                        </form>
                        <p class="dm-lhint" id="dmListHint">
                            <?php if ($show !== 'all'): ?>Showing <?= count($shown) ?> <?= $show === 'blocked' ? "that can't be released yet" : ($show === 'outpatient' ? 'outpatient' : 'discharge') ?> · <a href="prescription-queue.php">Show all</a>
                            <?php else: ?>Oldest first. The top one is next.<?php endif; ?>
                        </p>
                        <p class="dm-why" id="dmWhy" hidden></p>
                        <?php if (!$shown): ?>
                            <div class="dm-empty"><?= $count['all'] ? 'Nothing here — ' . '<a href="prescription-queue.php">show all</a>.' : 'Nothing waiting right now.' ?></div>
                        <?php endif; ?>
                        <div class="dm-items" id="dmItems">
                            <?php foreach ($shown as $g): $on = $selected && $selected['key'] === $g['key']; ?>
                                <a class="dm-it<?= $on ? ' on' : '' ?>" href="<?= $h($keep(['rx' => $g['key']])) ?>"
                                    data-search="<?= $h(mb_strtolower($g['patient'] . ' ' . $g['reference'] . ' ' . $g['doctor'])) ?>" data-ref="<?= $h($g['reference']) ?>" <?= $on ? ' aria-current="true"' : '' ?>>
                                    <span class="dm-no"><?= $g['no'] ?></span>
                                    <span class="dm-r1"><b><?= $h($g['patient']) ?></b><span class="dm-w"><?= $h(dm_waited($g['date'])) ?></span></span>
                                    <span class="dm-r2"><?= $h($g['doctor']) ?><span class="dm-sep"> · </span><span class="dm-mono"><?= $h($g['reference']) ?></span></span>
                                    <span class="dm-r3">
                                        <span class="insp-pill <?= $g['type'] === 'discharge' ? 'vio' : 'blue' ?>"><?= $g['type'] === 'discharge' ? 'Discharge medicines' : 'Outpatient' ?></span>
                                        <span class="insp-pill gray"><?= count($g['lines']) ?> medicine<?= count($g['lines']) === 1 ? '' : 's' ?></span>
                                        <?php if ($g['n_out']): ?><span class="insp-pill warn"><?= $g['n_out'] ?> out of stock</span><?php endif; ?>
                                        <?php if ($g['n_cat']): ?><span class="insp-pill bad"><?= $g['n_cat'] ?> not in catalog</span><?php endif; ?>
                                    </span>
                                </a>
                            <?php endforeach; ?>
                        </div>
                        <p class="dm-empty" id="dmNoMatch" hidden>No one waiting matches that.</p>
                    </section>

                    <?php if (!$selected): ?>
                        <section class="card dm-card dm-pick">
                            <p><?= $count['all'] ? 'Pick a patient on the left, or scan their QR.' : 'Nothing waiting right now. New prescriptions show up here as soon as the doctor saves them.' ?></p>
                            <?php if ($count['all']): ?><small>A reference no. that isn't waiting says why — already given, not prescribed yet, or not found.</small><?php endif; ?>
                        </section>
                    <?php else:
                        $g = $selected;
                        $age = family_age($g['birthdate']);
                        $dispensable = array_filter($g['lines'], fn($l) => !$l['blocked']);
                        $who = implode(' · ', array_filter([ucfirst((string) $g['sex']), $age !== null ? $age . ' yrs' : null, DM_PRIORITY[$g['priority']] ?? null, $g['guardian'] ? 'Child of ' . $g['guardian'] : null])); ?>
                        <section class="card dm-card dm-detail" id="dmDetail">
                            <div class="dm-dh">
                                <div>
                                    <h2><?= $h($g['patient']) ?></h2>
                                    <div class="dm-ref"><?= $h($g['reference']) ?> · <?= $g['type'] === 'discharge' ? 'Discharge medicines' : 'Outpatient' ?></div>
                                </div>
                                <span class="insp-pill gray">Waiting <?= $h(dm_waited($g['date'])) ?></span>
                            </div>
                            <div class="dm-kv">
                                <div><small><?= $g['type'] === 'discharge' ? 'Attending doctor' : 'Doctor' ?></small><b><?= $h($g['doctor']) ?></b><span><?= $h(implode(' · ', array_filter([$g['prc'] ? 'PRC ' . $g['prc'] : null, $g['department']]))) ?></span></div>
                                <div><small><?= $g['type'] === 'discharge' ? 'Discharged' : 'Prescribed' ?></small><b><?= $h(date('Y-m-d', strtotime($g['date'])) === date('Y-m-d') ? 'Today, ' . date('g:i A', strtotime($g['date'])) : date('M j, Y g:i A', strtotime($g['date']))) ?></b><span><?= $h(date('l', strtotime($g['date']))) ?></span></div>
                                <div class="dm-kv-wide"><small>Diagnosis</small><b><?= $h($g['diagnosis']) ?></b><span><?= $h($who) ?></span></div>
                            </div>

                            <div class="table-wrap">
                                <table class="dm-table dm-lines">
                                    <thead>
                                        <tr>
                                            <th>Medicine</th>
                                            <th>Prescribed</th>
                                            <th>Stock</th>
                                            <th><span class="unit-lc">pcs</span> to give</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($g['lines'] as $l): ?>
                                            <tr class="<?= $l['blocked'] ? 'dm-na' : '' ?>">
                                                <td><b><?= $h($l['name']) ?></b><span class="dm-s"><?= $l['medicine_id'] === null ? 'Not in the catalog' : $h(implode(' · ', array_filter([$l['pack']['unit'], $l['pack_text'] ?: 'no box size']))) ?></span></td>
                                                <td><?= $h($l['parsed_qty'] !== null && $l['medicine_id'] !== null ? number_format($l['parsed_qty']) . ' ' . pack_unit_word($l['parsed_qty'], $l['pack']['unit']) : $l['quantity']) ?><?php if ($l['instructions']): ?><span class="dm-s"><?= $h($l['instructions']) ?></span><?php endif; ?></td>
                                                <?php if ($l['blocked']): ?>
                                                    <td colspan="2">
                                                        <div class="dm-bl<?= $l['blocked'] === 'catalog' ? ' gray' : '' ?>"><?= $h($l['blocked_text']) ?></div>
                                                        <button type="button" class="btn btn-sm dm-mark" data-mark="<?= $l['blocked'] === 'catalog' ? 'na' : 'out' ?>" data-line="<?= $l['line_id'] ?>" data-name="<?= $h($l['name']) ?>">
                                                            <?= $l['blocked'] === 'catalog' ? 'Mark Not Available' : 'Mark Out of Stock' ?></button>
                                                        <span class="dm-s dm-inline">the patient buys it outside; the rest can still be given</span>
                                                    </td>
                                                <?php else: ?>
                                                    <?php $short = $l['parsed_qty'] !== null && $l['parsed_qty'] > $l['stock']; /* no numbers shown (2026-10-16) */ ?>
                                                    <td><span class="insp-pill <?= $short ? 'bad' : ($l['low'] ? 'warn' : 'ok') ?>"><?= $short ? 'Not enough' : ($l['low'] ? 'Low' : 'Available') ?></span></td>
                                                    <td>
                                                        <div class="dm-give">
                                                            <?php /* Blind (2026-12-06): no max= / data-stock=, and the box keeps the PRESCRIBED amount even when stock is short - never the stock figure. dispense-actions.php refuses more than is in stock, without a number. */ ?>
                                                            <input type="number" min="1" step="1" class="dm-pcs" value="<?= $l['parsed_qty'] !== null ? (int) $l['parsed_qty'] : '' ?>"
                                                                data-line="<?= (int) $l['line_id'] ?>" data-medicine="<?= (int) $l['medicine_id'] ?>"
                                                                data-pack="<?= $h(json_encode($l['pack'])) ?>" aria-label="pcs of <?= $h($l['name']) ?> to give" required>
                                                            <em class="dm-pack-out"></em>
                                                        </div>
                                                        <?php if ($short): ?><span class="dm-s dm-warn-t">Not enough in stock. Dispense only what is on the shelf.</span><?php endif; ?>
                                                    </td>
                                                <?php endif; ?>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>

                            <?php if ($g['blocked']): ?>
                                <div class="dm-notice">Can't release yet:
                                    <?= $h(implode(', ', array_map(fn($l) => $l['name'] . ($l['blocked'] === 'stock' ? ' is out of stock' : ' isn\'t in the catalog'), array_filter($g['lines'], fn($l) => $l['blocked'])))) ?>.
                                    Mark <?= $g['n_out'] && $g['n_cat'] ? 'them' : 'it' ?> <b><?= $g['n_out'] ? 'Out of Stock' : '' ?><?= $g['n_out'] && $g['n_cat'] ? ' / ' : '' ?><?= $g['n_cat'] ? 'Not Available' : '' ?></b><?= $dispensable ? ' to give the rest now' : '' ?><?= $g['n_out'] ? ' — or wait for a restock' : '' ?>.</div>
                            <?php endif; ?>
                            <p class="dm-err" id="dmErr" role="alert" hidden></p>
                            <div class="dm-foot">
                                <span class="dm-s">Stock is taken from the batch that expires first.</span>
                                <?php if ($dispensable): ?>
                                    <button type="button" class="btn btn-primary" id="dmRelease" <?= $g['blocked'] ? 'disabled' : '' ?>>✓ Release <?= count($dispensable) ?> medicine<?= count($dispensable) === 1 ? '' : 's' ?></button>
                                <?php endif; ?>
                            </div>
                        </section>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </main>
    </div>

    <!-- Confirm "Mark Out of Stock" / "Mark Not Available" -->
    <div class="dm-modal" id="dmModal" hidden>
        <div class="dm-modal-box" role="dialog" aria-modal="true" aria-labelledby="dmModalTitle">
            <h3 id="dmModalTitle"></h3>
            <p id="dmModalText"></p>
            <p class="dm-err" id="dmModalErr" hidden></p>
            <div class="dm-modal-acts">
                <button type="button" class="btn btn-secondary" id="dmModalCancel">Cancel</button>
                <button type="button" class="btn btn-primary dm-danger" id="dmModalOk"></button>
            </div>
        </div>
    </div>
    <div class="dm-toast" id="dmToast" role="status" hidden></div>

    <script>
        window.dmData = <?= json_encode([
                            'csrf' => csrf_token(),
                            'group' => $selected && $tab === 'waiting' ? [
                                'key' => $selected['key'],
                                'type' => $selected['type'],
                                'reference' => $selected['reference'],
                                'appointment_id' => $selected['appointment_id'],
                                'consultation_id' => $selected['consultation_id'],
                                'confinement_id' => $selected['confinement_id'],
                                'patient' => $selected['patient'],
                            ] : null,
                            'next' => $keep(),
                            'here' => $selected ? $keep(['rx' => $selected['key']]) : $keep(),
                        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    </script>
    <script src="../assets/js/doctor-dashboard.js"></script>
    <script src="../assets/js/html5-qrcode.min.js"></script>
    <script src="../assets/js/prescription-queue.js?v=<?= @filemtime(__DIR__ . '/../assets/js/prescription-queue.js') ?>"></script>
</body>

</html>
<?php
// patient/lab-orders.php
// Read-only view of lab tests ordered for this patient: one row per lab
// order, with a "View Details" modal (each test's status and notes) and
// a Print link for the slip. Same pattern as prescriptions.php.
//
// GROUPED BY LAB REQUEST (2026-09-23, lab rework Phase 5): one row per
// LR-#### - one doctor order - instead of the old ad hoc grouping (one
// row per consultation, or ONE row for a whole inpatient stay no matter
// how many separate orders were placed during it). A stay with three
// separate orders now shows three rows, each with its own number,
// matching the slip the patient was handed and what the lab sees.
//
// Tests ordered before lab request numbers existed and never backfilled
// have no lab_request_id; they're still shown, grouped the old way
// (per consultation / per confinement) with no request number, so
// nothing already ordered disappears from the patient's history.
//
// Status per test (pending / accepted / completed, from the Laboratory
// portal's Accept/Complete - laboratory/queue.php) is shown in the
// modal; nothing here is actionable by the patient.
//
// RESULTS (2026-10-14, 056_lab_results.sql): a request with at least one
// released test gets a "Results" button -> lab-result.php (values once the
// laboratory releases them; the doctor's interpretation once confirmed).
//
// REDESIGN 2026-10-15 (panel revisions): clickable panels with icons
// (Waiting for results / Some results ready / Results ready / All, ?show=)
// and one card per request listing each test with its status - the old
// table + View Details pop-up (assets/js/lab-orders.js) is no longer used.

require_once '../includes/auth_guard.php';
require_role('patient');
require_once '../config/db.php';
require_once '../includes/lab_catalog.php';
require_once '../includes/slot_grid.php';
require_once '../includes/status_labels.php';
require_active_patient($conn);

$active_page = 'lab-orders';

// The logged-in patient's ID comes only from the session - never from the
// query string or a form field - same guarantee as prescriptions.php.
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
function formatLabDate($datetime)
{
    $timestamp = strtotime($datetime);
    return $timestamp ? date("M j, Y", $timestamp) : $datetime;
}

// One query for every test this patient has, with whatever request,
// visit and section it belongs to. Department comes from the appointment
// for an outpatient visit; a confinement has no department of its own,
// so it's resolved through the doctor below, same as before.
$sql = "SELECT
            lo.lab_order_id, lo.lab_request_id, lo.consultation_id, lo.confinement_id, lo.patient_id,
            lo.test_name, lo.notes, lo.status, lo.created_at AS order_created_at, lo.price,
            lr.request_no, lr.created_at AS request_created_at, lr.fasting,
            ls.name AS section_name,
            c.created_at AS consultation_date,
            dep.department_name AS visit_department,
            cf.date_confined, cf.attending_doctor_id,
            lo.doctor_id,
            u.first_name AS doctor_first_name, u.last_name AS doctor_last_name,
            att.first_name AS attending_first_name, att.last_name AS attending_last_name
        FROM lab_orders lo
        LEFT JOIN lab_requests lr ON lr.lab_request_id = lo.lab_request_id
        LEFT JOIN lab_sections ls ON ls.section_id = lo.section_id
        LEFT JOIN consultations c ON c.consultation_id = lo.consultation_id
        LEFT JOIN appointments a ON a.appointment_id = c.appointment_id
        LEFT JOIN departments dep ON dep.department_id = a.department_id
        LEFT JOIN confinements cf ON cf.confinement_id = lo.confinement_id
        LEFT JOIN users att ON att.user_id = cf.attending_doctor_id
        INNER JOIN users u ON u.user_id = lo.doctor_id
        WHERE lo.patient_id IN ($familyIdsSql)
          AND (lo.consultation_id IS NOT NULL OR lo.confinement_id IS NOT NULL)
        ORDER BY lo.lab_order_id ASC";

$stmt = $conn->prepare($sql);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$departmentNameCache = [];
$doctorDepartment = function (int $doctorId) use ($conn, &$departmentNameCache): ?string {
    if (!array_key_exists($doctorId, $departmentNameCache)) {
        $departmentNameCache[$doctorId] = null;
        $deptId = get_doctor_department_id($conn, $doctorId);
        if ($deptId !== null) {
            $deptStmt = $conn->prepare("SELECT department_name FROM departments WHERE department_id = ? LIMIT 1");
            $deptStmt->bind_param("i", $deptId);
            $deptStmt->execute();
            $deptRow = $deptStmt->get_result()->fetch_assoc();
            $deptStmt->close();
            $departmentNameCache[$doctorId] = $deptRow['department_name'] ?? null;
        }
    }
    return $departmentNameCache[$doctorId];
};

$labOrderGroups = [];
foreach ($rows as $row) {
    $isInpatient = $row['confinement_id'] !== null;

    if ($row['lab_request_id'] !== null) {
        // One doctor order = one row. Doctor is whoever placed THIS order.
        $key = 'request-' . $row['lab_request_id'];
        $sortAt = $row['request_created_at'];
        $dateLabel = 'Ordered';
        $doctorId = (int) $row['doctor_id'];
        $doctorName = trim($row['doctor_first_name'] . ' ' . $row['doctor_last_name']);
        $printUrl = 'print-lab-order.php?lab_request_id=' . (int) $row['lab_request_id'];
    } elseif (!$isInpatient) {
        // No LR number: the old per-consultation grouping.
        $key = 'consultation-' . $row['consultation_id'];
        $sortAt = $row['consultation_date'];
        $dateLabel = 'Ordered';
        $doctorId = (int) $row['doctor_id'];
        $doctorName = trim($row['doctor_first_name'] . ' ' . $row['doctor_last_name']);
        $printUrl = 'print-lab-order.php?consultation_id=' . (int) $row['consultation_id'];
    } else {
        // No LR number: the old whole-stay grouping, under the attending doctor.
        $key = 'confinement-' . $row['confinement_id'];
        $sortAt = $row['date_confined'];
        $dateLabel = 'Admitted';
        $doctorId = (int) $row['attending_doctor_id'];
        $doctorName = trim($row['attending_first_name'] . ' ' . $row['attending_last_name']);
        $printUrl = 'print-lab-order.php?confinement_id=' . (int) $row['confinement_id'];
    }

    if (!isset($labOrderGroups[$key])) {
        $department = $isInpatient
            ? ($doctorDepartment($doctorId) ?? 'Inpatient')
            : $row['visit_department'];

        $labOrderGroups[$key] = [
            "group_key"   => $key,
            "patient_id"  => (int) $row['patient_id'],
            "first_order" => (int) $row['lab_order_id'],
            "request_no"  => $row['request_no'],
            "fasting"     => lab_fasting_label($row['fasting']), // OMCDH LF-001
            "type"        => $isInpatient ? 'Inpatient Stay' : 'Outpatient Visit',
            "sort_at"     => $sortAt,
            "date"        => formatLabDate($sortAt),
            "date_label"  => $dateLabel,
            "doctor_name" => "Dr. " . $doctorName,
            "department"  => $department,
            "print_url"   => $printUrl,
            "results_url" => null,
            "tests"       => [],
        ];
    }
    if ($row['status'] === 'completed' && $row['lab_request_id'] !== null) {
        $labOrderGroups[$key]['results_url'] = 'lab-result.php?lab_request_id=' . (int) $row['lab_request_id'];
    }
    $labOrderGroups[$key]['tests'][] = [
        "name"    => $row['test_name'],
        "notes"   => $row['notes'],
        "status"  => $row['status'],
        "section" => $row['section_name'],
        "price"   => $row['price'] !== null ? lab_peso($row['price']) : '', // information only
    ];
}

// Newest first; two orders at the same moment fall back to the later
// one (higher lab_order_id) first.
usort($labOrderGroups, function ($a, $b) {
    return [strtotime($b['sort_at']), $b['first_order']] <=> [strtotime($a['sort_at']), $a['first_order']];
});
$labOrders = array_values($labOrderGroups);

// Panels (2026-10-15 redesign): ?show=waiting (no result yet), partial
// (some tests released), ready (every test released), default all.
require_once 'includes/portal_ui.php';
$lab_bucket = function (array $lo): string {
    $done = count(array_filter($lo['tests'], fn($t) => $t['status'] === 'completed'));
    if ($done === 0) return 'waiting';
    return $done === count($lo['tests']) ? 'ready' : 'partial';
};
$lab_counts = ['waiting' => 0, 'partial' => 0, 'ready' => 0];
foreach ($labOrders as $lo) {
    $lab_counts[$lab_bucket($lo)]++;
}
$show = pp_show(['waiting', 'partial', 'ready']);
$shown = $show === '' ? $labOrders : array_values(array_filter($labOrders, fn($lo) => $lab_bucket($lo) === $show));
$lab_labels = get_lab_status_labels();
$lab_pill = ['pending' => 'is-amber', 'accepted' => 'is-blue', 'for_verification' => 'is-vio', 'referred' => 'is-teal', 'completed' => 'is-green'];
$bucket_pill = ['waiting' => ['is-amber', 'Waiting for results'], 'partial' => ['is-blue', 'Some results ready'], 'ready' => ['is-green', 'Results ready']];
$show_titles = ['' => 'All lab requests', 'waiting' => 'Waiting for results', 'partial' => 'Some results ready', 'ready' => 'Results ready'];
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Laboratory - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/family.css?v=<?= @filemtime(__DIR__ . '/../assets/css/family.css') ?>">
    <link rel="stylesheet" href="../assets/css/patient-portal.css?v=<?= @filemtime(__DIR__ . '/../assets/css/patient-portal.css') ?>">
</head>

<body>
    <div class="app-layout">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content pp-page">
            <div class="page-header">
                <h1 class="page-title">Laboratory</h1>
                <p class="page-subtitle"><?= count($family) > 1 ? 'Laboratory tests ordered for you and your family, and their results.' : 'Laboratory tests your doctor ordered, and their results.' ?></p>
            </div>

            <?php family_render_person_filter($family, $person); ?>

            <div class="pp-stats">
                <?= stat_panel(pp_panel_href('waiting', $show), 'amber', 'clock', $lab_counts['waiting'], 'Waiting for results', $show === 'waiting') ?>
                <?= stat_panel(pp_panel_href('partial', $show), 'blue', 'split', $lab_counts['partial'], 'Some results ready', $show === 'partial') ?>
                <?= stat_panel(pp_panel_href('ready', $show), 'green', 'check', $lab_counts['ready'], 'Results ready', $show === 'ready') ?>
                <?= stat_panel(pp_panel_href('', $show), 'teal', 'flask', count($labOrders), 'All lab requests', $show === '') ?>
            </div>

            <?php if (empty($labOrders)): ?>
                <section class="pp-card">
                    <div class="pp-empty">
                        <div class="pp-empty-ic"><?= pp_icon('flask', 24) ?></div>
                        <h3>No lab requests yet</h3>
                        <p>When your doctor orders a laboratory test, the request and later its results will show here.</p>
                        <a href="dashboard.php" class="pp-btn">Back to Home</a>
                    </div>
                </section>
            <?php else: ?>
                <?php pp_toolbar($show_titles[$show], 'labList', 'Search test, request no., doctor…', $show, 'Show all', ['doctor' => 'All doctors', 'dept' => 'All departments', 'type' => 'All types'], true); ?>

                <div class="pp-list" id="labList">
                    <?php if (!$shown): ?>
                        <div class="pp-nomatch">Nothing here right now.</div>
                    <?php endif; ?>
                    <?php foreach ($shown as $lo):
                        $b = $lab_bucket($lo);
                        $done = count(array_filter($lo['tests'], fn($t) => $t['status'] === 'completed'));
                    ?>
                        <article class="pp-item" data-f-doctor="<?= htmlspecialchars($lo['doctor_name']) ?>" data-f-dept="<?= htmlspecialchars((string) $lo['department']) ?>" data-f-type="<?= $lo['type'] === 'Inpatient Stay' ? 'Inpatient' : 'Outpatient' ?>" data-date="<?= date('Y-m-d', strtotime($lo['sort_at'])) ?>">
                            <div class="pp-row">
                                <?= pp_dateblk($lo['sort_at']) ?>
                                <div class="pp-main">
                                    <div class="pp-title">
                                        <?= $lo['request_no'] ? htmlspecialchars($lo['request_no']) : 'Lab request' ?>
                                        <span class="pp-tag <?= $lo['type'] === 'Inpatient Stay' ? 'is-vio' : '' ?>"><?= $lo['type'] === 'Inpatient Stay' ? 'Inpatient' : 'Outpatient' ?></span>
                                        <?php if ($show_patient_col): ?><?= family_person_tag($family, $lo['patient_id']) ?><?php endif; ?>
                                    </div>
                                    <div class="pp-meta">
                                        <span><?= pp_icon('user', 13) ?><?= htmlspecialchars($lo['doctor_name']) ?></span>
                                        <?php if ($lo['department']): ?><span><?= pp_icon('building', 13) ?><?= htmlspecialchars($lo['department']) ?></span><?php endif; ?>
                                        <span><?= pp_icon('flask', 13) ?><?= $done ?> of <?= count($lo['tests']) ?> test<?= count($lo['tests']) === 1 ? '' : 's' ?> released</span>
                                        <?php if ($lo['fasting']): ?><span><?= pp_icon('info', 13) ?><?= htmlspecialchars($lo['fasting']) ?></span><?php endif; ?>
                                    </div>
                                </div>
                                <div class="pp-side">
                                    <span class="pp-pill <?= $bucket_pill[$b][0] ?>"><?= $bucket_pill[$b][1] ?></span>
                                </div>
                            </div>
                            <div class="pp-body">
                                <?php foreach ($lo['tests'] as $t): ?>
                                    <div class="pp-line">
                                        <span class="pp-line-ic"><?= pp_icon('flask', 15) ?></span>
                                        <div class="pp-line-main">
                                            <b><?= htmlspecialchars($t['name']) ?></b>
                                            <?php if ($t['section'] || $t['notes'] || $t['price']): ?><small><?= htmlspecialchars(implode(' · ', array_filter([$t['section'], $t['price'], $t['notes']]))) ?></small><?php endif; ?>
                                        </div>
                                        <span class="pp-pill is-sm <?= $lab_pill[$t['status']] ?? '' ?>"><?= htmlspecialchars($lab_labels[$t['status']] ?? ucfirst($t['status'])) ?></span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <div class="pp-foot">
                                <?php if ($b === 'waiting'): ?>
                                    <span class="pp-foot-note is-amber"><?= pp_icon('info', 14) ?> Bring the printed lab request to the Laboratory.<?= $lo['fasting'] === 'Fasting' ? ' ' . htmlspecialchars(LAB_FASTING_NOTE) . '.' : '' ?> Results show here once released.</span>
                                <?php elseif ($b === 'partial'): ?>
                                    <span class="pp-foot-note"><?= pp_icon('info', 14) ?> The other tests are still being processed.</span>
                                <?php else: ?>
                                    <span class="pp-foot-note"><?= pp_icon('check-s', 14) ?> All results released — your doctor will explain them.</span>
                                <?php endif; ?>
                                <div class="pp-actions">
                                    <a class="pp-btn" href="<?= htmlspecialchars($lo['print_url']) ?>" target="_blank"><?= pp_icon('printer', 14) ?> Lab request</a>
                                    <?php if ($lo['results_url']): ?>
                                        <a class="pp-btn is-primary" href="<?= htmlspecialchars($lo['results_url']) ?>"><?= pp_icon('file', 14) ?> View results</a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </main>
    </div>

    <script src="../assets/js/patient-portal.js?v=<?= @filemtime(__DIR__ . '/../assets/js/patient-portal.js') ?>"></script>
</body>

</html>
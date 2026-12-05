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

require_once '../includes/auth_guard.php';
require_role('patient');
require_once '../config/db.php';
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
            lo.test_name, lo.notes, lo.status, lo.created_at AS order_created_at,
            lr.request_no, lr.created_at AS request_created_at,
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
    ];
}

// Newest first; two orders at the same moment fall back to the later
// one (higher lab_order_id) first.
usort($labOrderGroups, function ($a, $b) {
    return [strtotime($b['sort_at']), $b['first_order']] <=> [strtotime($a['sort_at']), $a['first_order']];
});
$labOrders = array_values($labOrderGroups);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Lab Orders - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/prescriptions.css">
    <link rel="stylesheet" href="../assets/css/family.css?v=<?= @filemtime(__DIR__ . '/../assets/css/family.css') ?>">
</head>

<body>
    <div class="app-layout">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <div class="page-header">
                <h1 class="page-title">Laboratory</h1>
                <p class="page-subtitle"><?php echo count($family) > 1 ? 'Laboratory tests ordered for you and your family.' : 'View the laboratory tests your doctor has ordered.'; ?></p>
            </div>

            <?php family_render_person_filter($family, $person); ?>

            <div class="card">
                <?php if (empty($labOrders)): ?>
                    <div class="empty-state">
                        <p class="empty-state-text">No lab orders found.</p>
                        <a href="dashboard.php" class="btn btn-secondary">Back to Home</a>
                    </div>
                <?php else: ?>
                    <div class="table-wrap">
                        <div class="list-search">
                            <input type="search" data-list-search="#labOrdersTable" placeholder="Search test, request no., doctor or status..." aria-label="Search test, request no., doctor or status">
                        </div>
                        <table class="rx-table" id="labOrdersTable">
                            <thead>
                                <tr>
                                    <?php if ($show_patient_col): ?><th>Patient</th><?php endif; ?>
                                    <th>Request No.</th>
                                    <th data-filter-date>Date</th>
                                    <th data-filter="All Types">Type</th>
                                    <th data-filter="All Doctors">Doctor</th>
                                    <th data-filter="All Departments">Department</th>
                                    <th>Tests</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($labOrders as $lo): ?>
                                    <tr>
                                        <?php if ($show_patient_col): ?><td><?php echo family_person_tag($family, $lo['patient_id']); ?></td><?php endif; ?>
                                        <td><?php echo htmlspecialchars($lo['request_no'] ?? '—'); ?></td>
                                        <td><?php echo htmlspecialchars($lo['date']); ?></td>
                                        <td><?php echo htmlspecialchars($lo['type']); ?></td>
                                        <td><?php echo htmlspecialchars($lo['doctor_name']); ?></td>
                                        <td><?php echo htmlspecialchars($lo['department']); ?></td>
                                        <td><?php echo count($lo['tests']); ?> test<?php echo count($lo['tests']) === 1 ? '' : 's'; ?></td>
                                        <td>
                                            <button
                                                type="button"
                                                class="btn-view-rx"
                                                data-group-key="<?php echo htmlspecialchars($lo['group_key']); ?>">
                                                View Details
                                            </button>
                                            <a
                                                href="<?php echo htmlspecialchars($lo['print_url']); ?>"
                                                target="_blank"
                                                class="btn-view-rx"
                                                style="margin-left: 8px; display: inline-block; text-decoration: none;">
                                                Print
                                            </a>
                                            <?php if ($lo['results_url']): ?>
                                                <a
                                                    href="<?php echo htmlspecialchars($lo['results_url']); ?>"
                                                    class="btn-view-rx"
                                                    style="margin-left: 8px; display: inline-block; text-decoration: none; background: #14b8a6; color: #fff; border-color: #14b8a6;">
                                                    Results
                                                </a>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </main>
    </div>

    <!-- Lab Order Details Modal (single instance, populated via JS) -->
    <div class="rx-modal-overlay" id="rxModalOverlay">
        <div class="rx-modal" role="dialog" aria-modal="true" aria-labelledby="rxModalTitle">
            <div class="rx-modal-header">
                <div class="rx-modal-header-title">
                    <span class="rx-modal-header-icon">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M9 2v6.5L4 20a1 1 0 0 0 1 2h14a1 1 0 0 0 1-2l-5-11.5V2"></path>
                            <path d="M8.5 2h7"></path>
                            <path d="M6 15h12"></path>
                        </svg>
                    </span>
                    <h2 id="rxModalTitle">Lab Order Details</h2>
                </div>
                <button type="button" class="rx-modal-close" id="rxModalClose" aria-label="Close">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <line x1="18" y1="6" x2="6" y2="18"></line>
                        <line x1="6" y1="6" x2="18" y2="18"></line>
                    </svg>
                </button>
            </div>

            <div class="rx-modal-body">

                <!-- Doctor / Date / Department metadata -->
                <div class="rx-meta-grid">
                    <div class="rx-meta-item">
                        <span class="rx-meta-icon">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                                <circle cx="12" cy="7" r="4"></circle>
                            </svg>
                        </span>
                        <div class="rx-meta-text">
                            <span class="rx-detail-label">Doctor</span>
                            <span class="rx-detail-value" id="rxDetailDoctor">—</span>
                        </div>
                    </div>
                    <div class="rx-meta-item">
                        <span class="rx-meta-icon">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <rect x="3" y="4" width="18" height="18" rx="2"></rect>
                                <line x1="16" y1="2" x2="16" y2="6"></line>
                                <line x1="8" y1="2" x2="8" y2="6"></line>
                                <line x1="3" y1="10" x2="21" y2="10"></line>
                            </svg>
                        </span>
                        <div class="rx-meta-text">
                            <span class="rx-detail-label" id="rxDetailDateLabel">Date</span>
                            <span class="rx-detail-value" id="rxDetailDate">—</span>
                        </div>
                    </div>
                    <div class="rx-meta-item">
                        <span class="rx-meta-icon">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M3 21h18"></path>
                                <path d="M5 21V7l8-4v18"></path>
                                <path d="M19 21V11l-6-4"></path>
                            </svg>
                        </span>
                        <div class="rx-meta-text">
                            <span class="rx-detail-label">Department</span>
                            <span class="rx-detail-value" id="rxDetailDepartment">—</span>
                        </div>
                    </div>
                </div>

                <!-- Tests Ordered -->
                <div class="rx-medicines-section">
                    <h3 class="rx-section-title">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M9 2v6.5L4 20a1 1 0 0 0 1 2h14a1 1 0 0 0 1-2l-5-11.5V2"></path>
                            <path d="M8.5 2h7"></path>
                            <path d="M6 15h12"></path>
                        </svg>
                        Tests Ordered
                    </h3>
                    <div id="rxMedicinesList" class="rx-medicines-list">
                        <!-- Populated via JS -->
                    </div>
                </div>

                <p style="margin: 16px 0 0; font-size: 12.5px; color: var(--text-muted, #888);">
                    A printed copy of this order was given to you at your visit to bring to the Laboratory.
                </p>
            </div>
        </div>
    </div>

    <!-- Lab order data for this patient only, already scoped server-side -->
    <script>
        var labOrdersData = <?php echo json_encode($labOrders, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        // Single source of truth for these labels is includes/status_labels.php
        // (get_lab_status_labels()) - see lab-orders.js's own header comment.
        var labStatusLabels = <?php echo json_encode(get_lab_status_labels(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    </script>
    <script src="../assets/js/lab-orders.js"></script>
    <script src="../assets/js/list-search.js"></script>
</body>

</html>
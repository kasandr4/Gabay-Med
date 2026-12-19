<?php
// laboratory/released.php
// Released Results (2026-10-14, 056_lab_results.sql): results released in
// the last 90 days (this tech's section, or every section for a
// Pathologist / unassigned tech), newest first, with View and Print.
// Older ones are in Admin > Laboratory Records.

require_once '../includes/auth_guard.php';
require_role('laboratory');
require_once '../config/db.php';
require_once '../includes/lab_results.php';

$current_page = 'released';
$staffId = (int) $_SESSION['user_id'];
$isPathologist = lab_user_position($conn, $staffId) === 'pathologist';
$mySection = $isPathologist ? null : (get_lab_user_section($conn, $staffId)['section_id'] ?? null);

$sql = "SELECT lo.lab_order_id, lo.test_name, lo.completed_at, lo.referred_at, lo.referred_to,
               lr.request_no, ls.name AS section_name, t.is_confidential,
               p.first_name, p.last_name,
               d.first_name AS d_first, d.last_name AS d_last,
               rel.first_name AS rel_first, rel.last_name AS rel_last,
               (SELECT COUNT(*) FROM lab_results r WHERE r.lab_order_id = lo.lab_order_id AND r.flag <> '') AS flagged,
               EXISTS(SELECT 1 FROM lab_results r WHERE r.lab_order_id = lo.lab_order_id) AS has_results
        FROM lab_orders lo
        LEFT JOIN lab_requests lr ON lr.lab_request_id = lo.lab_request_id
        LEFT JOIN lab_sections ls ON ls.section_id = lo.section_id
        LEFT JOIN lab_tests t ON t.lab_test_id = lo.lab_test_id
        JOIN users p ON p.user_id = lo.patient_id
        JOIN users d ON d.user_id = lo.doctor_id
        LEFT JOIN users rel ON rel.user_id = lo.completed_by
        WHERE lo.status = 'completed' AND lo.completed_at >= (NOW() - INTERVAL 90 DAY)"
    . ($mySection !== null ? ' AND lo.section_id = ' . (int) $mySection : '') . "
        ORDER BY lo.completed_at DESC LIMIT 500";
$rows = $conn->query($sql)->fetch_all(MYSQLI_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Released Results - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/pharmacist-dashboard.css">
    <link rel="stylesheet" href="../assets/css/lab-results.css?v=<?= @filemtime(__DIR__ . '/../assets/css/lab-results.css') ?>">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content lab-wrap">
            <div class="page-header">
                <div>
                    <h1>Released Results</h1>
                    <p>Released in the last 90 days, newest first. Older results are in the hospital's Laboratory Records.</p>
                </div>
            </div>
            <div class="lab-card">
                <?php if (!$rows): ?>
                    <div class="lab-empty">No results released in the last 90 days.</div>
                <?php else: ?>
                    <div class="list-search" style="margin-bottom:10px;">
                        <input type="text" data-search-box data-list-search="#labReleasedTable" placeholder="Search request no., patient, test or doctor..." aria-label="Search released results" style="width:100%;max-width:420px;">
                    </div>
                    <div class="lab-table-scroll">
                        <table id="labReleasedTable">
                            <thead>
                                <tr>
                                    <th>Request</th>
                                    <th>Patient</th>
                                    <th>Test</th>
                                    <th>Ordered by</th>
                                    <th>Released</th>
                                    <th>Flags</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $r): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($r['request_no'] ?? '—'); ?></td>
                                        <td><?php echo htmlspecialchars(trim($r['first_name'] . ' ' . $r['last_name'])); ?></td>
                                        <td><?php echo htmlspecialchars($r['test_name']); ?><?php echo (int) $r['is_confidential'] ? ' 🔒' : ''; ?><span class="lab-test-sub"><?php echo htmlspecialchars($r['section_name'] ?? 'Unassigned'); ?><?php echo $r['referred_at'] ? ' · referred to ' . htmlspecialchars($r['referred_to']) : ''; ?></span></td>
                                        <td>Dr. <?php echo htmlspecialchars(trim($r['d_first'] . ' ' . $r['d_last'])); ?></td>
                                        <td><span class="num"><?php echo date('M j, Y g:i A', strtotime($r['completed_at'])); ?></span><span class="lab-test-sub"><?php echo htmlspecialchars(trim(($r['rel_first'] ?? '') . ' ' . ($r['rel_last'] ?? ''))); ?></span></td>
                                        <td><?php echo (int) $r['flagged'] > 0 ? '<span class="lab-flag lab-flag-h">' . (int) $r['flagged'] . ' flagged</span>' : '<span class="lab-muted">' . ($r['has_results'] ? '—' : 'paper') . '</span>'; ?></td>
                                        <td style="text-align:right;white-space:nowrap;">
                                            <a class="lab-btn sm" href="result.php?id=<?php echo (int) $r['lab_order_id']; ?>">View</a>
                                            <a class="lab-btn sm" href="print-result.php?id=<?php echo (int) $r['lab_order_id']; ?>" target="_blank">Print</a>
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
    <script src="../assets/js/list-search.js"></script>
</body>

</html>
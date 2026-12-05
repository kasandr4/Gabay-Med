<?php
// patient/lab-result.php?lab_request_id=ID
// The patient's own lab results for one request (2026-10-14,
// 056_lab_results.sql) - also a child's, from the parent's account
// (My Family, includes/family.php).
//
//   - values appear only once the laboratory has RELEASED a test (after the
//     pathologist's verification);
//   - the interpretation appears only once the doctor has CONFIRMED it -
//     the system's automated possible findings are never shown here.

require_once '../includes/auth_guard.php';
require_role('patient');
require_once '../config/db.php';
require_once '../includes/not_found.php'; // friendly not-found page (2026-10-16)
require_once '../includes/family.php';
require_once '../includes/status_labels.php';
require_once '../includes/lab_results.php';
require_active_patient($conn);

$active_page = 'lab-orders';
$userId = (int) $_SESSION['user_id'];
$requestId = (int) ($_GET['lab_request_id'] ?? 0);

$stmt = $conn->prepare(
    "SELECT lr.*, p.first_name, p.last_name, d.first_name AS d_first, d.last_name AS d_last,
            rv.first_name AS rv_first, rv.last_name AS rv_last
     FROM lab_requests lr
     JOIN users p ON p.user_id = lr.patient_id
     JOIN users d ON d.user_id = lr.doctor_id
     LEFT JOIN users rv ON rv.user_id = lr.results_reviewed_by
     WHERE lr.lab_request_id = ?"
);
$stmt->bind_param('i', $requestId);
$stmt->execute();
$req = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$req || !family_can_act_for($conn, $userId, (int) $req['patient_id'])) {
    gm_not_found('Lab results not found', 'We couldn\'t find these lab results for you or your family. Open them again from the Laboratory page.', [['Go to Laboratory', 'lab-orders.php'], ['Back to Home', 'dashboard.php']]);
}
$isChild = (int) $req['patient_id'] !== $userId;
$statusLabels = get_lab_status_labels();

$orders = [];
$res = $conn->query("SELECT lab_order_id FROM lab_orders WHERE lab_request_id = {$requestId} ORDER BY lab_order_id");
while ($row = $res->fetch_assoc()) {
    $o = lab_load_order($conn, (int) $row['lab_order_id']);
    $o['rows'] = $o['status'] === 'completed' ? lab_order_results($conn, (int) $o['lab_order_id']) : [];
    $orders[] = $o;
}
$released = array_filter($orders, fn($o) => $o['status'] === 'completed');
$hasInterp = $req['results_reviewed_at'] !== null && trim((string) $req['interpretation']) !== '';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Lab results <?php echo htmlspecialchars($req['request_no'] ?? ''); ?> - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/lab-results.css?v=<?= @filemtime(__DIR__ . '/../assets/css/lab-results.css') ?>">
</head>

<body>
    <div class="app-layout">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content lab-wrap">
            <div class="page-header">
                <h1 class="page-title">Lab results — <?php echo htmlspecialchars($req['request_no'] ?? ''); ?></h1>
                <p class="page-subtitle"><?php echo $isChild ? htmlspecialchars(trim($req['first_name'] . ' ' . $req['last_name'])) . "'s results · " : ''; ?>Ordered <?php echo date('M j, Y', strtotime($req['created_at'])); ?> by Dr. <?php echo htmlspecialchars(trim($req['d_first'] . ' ' . $req['d_last'])); ?></p>
            </div>

            <?php if ($hasInterp): ?>
                <div class="lab-interp" style="margin:0 0 16px;">
                    <h3>Doctor's interpretation</h3>
                    <?php echo nl2br(htmlspecialchars($req['interpretation'])); ?><br>
                    <small>— <?php echo $req['rv_first'] ? 'Dr. ' . htmlspecialchars(trim($req['rv_first'] . ' ' . $req['rv_last'])) : 'Your doctor'; ?>, <?php echo date('M j, Y g:i A', strtotime($req['results_reviewed_at'])); ?></small>
                </div>
            <?php elseif ($released): ?>
                <div class="lab-note" style="margin:0 0 16px;">Your doctor hasn't written an interpretation yet. Please don't worry about a flagged value on its own — your doctor will explain what the results mean.</div>
            <?php endif; ?>

            <?php foreach ($orders as $o): ?>
                <div class="lab-card">
                    <div class="lab-row between" style="margin-bottom:8px;">
                        <h2><?php echo htmlspecialchars($o['test_name']); ?></h2>
                        <span class="lab-pill <?php echo $o['status'] === 'completed' ? 'lab-pill-done' : 'lab-pill-ver'; ?>"><?php echo htmlspecialchars($o['status'] === 'completed' ? 'Released' : ($statusLabels[$o['status']] ?? 'Being processed')); ?></span>
                    </div>
                    <?php if ($o['status'] !== 'completed'): ?>
                        <p class="lab-hint" style="margin:0;"><?php echo $o['status'] === 'referred'
                                                                    ? 'This test was sent to another laboratory. The result shows here once it comes back.'
                                                                    : 'Your result shows here once the laboratory has checked and released it.'; ?></p>
                    <?php else: ?>
                        <?php if ($o['rows']): ?>
                            <div class="lab-table-scroll"><?php echo lab_results_table_html($o['rows'], 'patient'); ?></div>
                        <?php elseif (empty($o['attachment_path'])): ?>
                            <p class="lab-hint" style="margin:0;">Your result was given to you on paper by the laboratory.</p>
                        <?php endif; ?>
                        <?php if (!empty($o['result_remarks'])): ?>
                            <div class="lab-note"><b>Laboratory remarks:</b> <?php echo nl2br(htmlspecialchars($o['result_remarks'])); ?></div>
                        <?php endif; ?>
                        <?php if (!empty($o['attachment_path'])): ?>
                            <p style="margin:12px 0 0;"><a class="lab-file-link" href="lab-file.php?id=<?php echo (int) $o['lab_order_id']; ?>" target="_blank">📎 <?php echo htmlspecialchars($o['attachment_name'] ?: 'Attached result'); ?></a></p>
                        <?php endif; ?>
                        <p class="lab-legend">Released <?php echo date('M j, Y g:i A', strtotime($o['completed_at'])); ?><?php echo $o['released_name'] && (int) $o['needs_verification'] === 1 && empty($o['referred_at']) ? ' · Verified by ' . htmlspecialchars($o['released_name']) . ' (Pathologist)' : ''; ?></p>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>

            <div class="lab-row">
                <a class="lab-btn" href="lab-orders.php">Back to Laboratory</a>
                <?php if ($released): ?>
                    <a class="lab-btn primary" href="print-lab-result.php?lab_request_id=<?php echo $requestId; ?>" target="_blank">Print / Save as PDF</a>
                <?php endif; ?>
            </div>
        </main>
    </div>
</body>

</html>
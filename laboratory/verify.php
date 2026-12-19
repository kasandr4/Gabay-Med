<?php
// laboratory/verify.php
// "To Verify" (2026-10-14, 056_lab_results.sql): every result waiting for
// the pathologist, STAT first, then oldest first. Every lab account can see
// the list (so a medical technologist knows what's pending); only a
// Pathologist can open one and Verify & release / Return it, and never a
// result they entered themselves.

require_once '../includes/auth_guard.php';
require_role('laboratory');
require_once '../config/db.php';
require_once '../includes/lab_results.php';

$current_page = 'verify';
$staffId = (int) $_SESSION['user_id'];
$isPathologist = lab_user_position($conn, $staffId) === 'pathologist';
$mySection = $isPathologist ? null : (get_lab_user_section($conn, $staffId)['section_id'] ?? null);

$sql = "SELECT lo.lab_order_id, lo.test_name, lo.entered_at, lo.entered_by, lo.critical_notified_at, lo.section_id,
               lr.request_no, lr.priority, ls.name AS section_name,
               p.first_name, p.last_name, p.birthdate, p.sex,
               en.first_name AS en_first, en.last_name AS en_last,
               (SELECT COUNT(*) FROM lab_results r WHERE r.lab_order_id = lo.lab_order_id AND r.flag <> '') AS flagged
        FROM lab_orders lo
        LEFT JOIN lab_requests lr ON lr.lab_request_id = lo.lab_request_id
        LEFT JOIN lab_sections ls ON ls.section_id = lo.section_id
        JOIN users p ON p.user_id = lo.patient_id
        LEFT JOIN users en ON en.user_id = lo.entered_by
        WHERE lo.status = 'for_verification'" . ($mySection !== null ? ' AND lo.section_id = ' . (int) $mySection : '') . "
        ORDER BY (lr.priority = 'urgent') DESC, lo.entered_at ASC";
$rows = $conn->query($sql)->fetch_all(MYSQLI_ASSOC);

$flash = $_SESSION['lab_flash'] ?? null;
unset($_SESSION['lab_flash']);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>To Verify - GabayMed</title>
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
                    <h1>To Verify</h1>
                    <p><?php echo $isPathologist
                            ? 'Results waiting for your verification. Check each against the machine printout, then verify & release or return it.'
                            : 'Results waiting for the pathologist. Only a Pathologist can verify and release them.'; ?></p>
                </div>
            </div>
            <?php if ($flash): ?>
                <div class="lab-flash <?php echo $flash['type'] === 'success' ? 'ok' : 'err'; ?>"><?php echo htmlspecialchars($flash['message']); ?></div>
            <?php endif; ?>
            <div class="lab-card">
                <?php if (!$rows): ?>
                    <div class="lab-empty">Nothing waiting for verification.</div>
                <?php else: ?>
                    <div class="lab-table-scroll">
                        <table>
                            <thead>
                                <tr>
                                    <th>Request</th>
                                    <th>Patient</th>
                                    <th>Test</th>
                                    <th>Entered by</th>
                                    <th>Submitted</th>
                                    <th>Flags</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $r): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($r['request_no'] ?? '—'); ?><?php if ($r['priority'] === 'urgent'): ?> <span class="lab-pill lab-pill-stat">STAT</span><?php endif; ?></td>
                                        <td><b><?php echo htmlspecialchars(trim($r['first_name'] . ' ' . $r['last_name'])); ?></b><span class="lab-test-sub"><?php echo htmlspecialchars(lab_age_sex_label($r['birthdate'], $r['sex'])); ?></span></td>
                                        <td><?php echo htmlspecialchars($r['test_name']); ?><span class="lab-test-sub"><?php echo htmlspecialchars($r['section_name'] ?? 'Unassigned'); ?></span></td>
                                        <td><?php echo htmlspecialchars(trim(($r['en_first'] ?? '') . ' ' . ($r['en_last'] ?? '')) ?: '—'); ?></td>
                                        <td><?php echo $r['entered_at'] ? date('M j, g:i A', strtotime($r['entered_at'])) : '—'; ?></td>
                                        <td><?php if ($r['critical_notified_at']): ?><span class="lab-flag lab-flag-c">! critical</span><?php elseif ((int) $r['flagged'] > 0): ?><span class="lab-flag lab-flag-h"><?php echo (int) $r['flagged']; ?> flagged</span><?php else: ?><span class="lab-muted">—</span><?php endif; ?></td>
                                        <td style="text-align:right;">
                                            <a class="lab-btn sm <?php echo $isPathologist && (int) $r['entered_by'] !== $staffId ? 'primary' : ''; ?>" href="result.php?id=<?php echo (int) $r['lab_order_id']; ?>"><?php echo $isPathologist && (int) $r['entered_by'] !== $staffId ? 'Verify' : 'View'; ?></a>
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
</body>

</html>
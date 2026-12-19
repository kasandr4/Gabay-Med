<?php
// staff/inspector-dashboard.php
// Storage Inspector Home (2026-10-07): what to inspect, what's with the
// pharmacist, returned inspections to fix.

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('storage_inspector');
require_once '../config/db.php';
require_once '../includes/inspections.php';
require_once '../includes/stat_icons.php';

$inspectorId = (int) $_SESSION['user_id'];
$tracker = inspection_tracker_rows($conn);
$toInspect = array_values(array_filter($tracker, fn($r) => in_array($r['stage'], ['awaiting', 'partial'], true)));

$stats = $conn->query(
    "SELECT SUM(status = 'waiting') AS waiting,
            SUM(status = 'confirmed' AND inspected_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')) AS month_count,
            SUM(status IN ('waiting','confirmed') AND result = 'partial' AND inspected_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')) AS month_partial
     FROM inspections"
)->fetch_assoc();

$returned = $conn->query(
    "SELECT inspection_id, iar_no, return_note FROM inspections WHERE status = 'returned' ORDER BY returned_at DESC"
)->fetch_all(MYSQLI_ASSOC);

$recent = $conn->query(
    "SELECT inspection_id, iar_no, type, COALESCE(supplier_name, donor_name) AS who, status
     FROM inspections WHERE status <> 'draft' ORDER BY COALESCE(inspected_at, created_at) DESC LIMIT 6"
)->fetch_all(MYSQLI_ASSOC);

$current_page = 'inspector-dashboard';
$firstName = $_SESSION['first_name'] ?? '';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Home - Storage Inspector - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/inspector.css">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1>Welcome back<?php echo $firstName !== '' ? ', ' . htmlspecialchars($firstName) : ''; ?></h1>
                    <p class="page-subtitle">Inspect purchase-order deliveries and donations: was everything really delivered, in good condition?</p>
                </div>
            </header>

            <?php foreach ($returned as $r): ?>
                <div class="insp-alert">&#8617; <strong><span class="num"><?php echo htmlspecialchars($r['iar_no']); ?></span> was returned</strong> by the pharmacist<?php echo $r['return_note'] ? ': "' . htmlspecialchars($r['return_note']) . '"' : ''; ?>
                    <a class="btn btn-secondary btn-sm" href="inspect-deliveries.php?inspection_id=<?php echo (int) $r['inspection_id']; ?>">Fix it</a>
                </div>
            <?php endforeach; ?>

            <section class="stats-grid stats-4i">
                <?php echo stat_panel('inspect-deliveries.php', 'teal', 'truck', count($toInspect), 'Deliveries to inspect'); ?>
                <?php echo stat_panel('inspection-history.php?status=waiting', 'amber', 'clock', (int) $stats['waiting'], 'Waiting for pharmacist'); ?>
                <?php echo stat_panel('inspection-history.php?status=confirmed', 'green', 'check', (int) $stats['month_count'], 'Confirmed this month'); ?>
                <?php echo stat_panel('inspection-reports.php?result=partial', 'red', 'alert', (int) $stats['month_partial'], 'With discrepancies this month'); ?>
            </section>

            <div class="insp-grid">
                <section class="card">
                    <div class="card-header">
                        <div>
                            <h2>Next deliveries</h2><span class="card-subtitle">Approved purchase orders, oldest first.</span>
                        </div>
                    </div>
                    <?php if (!$toInspect): ?>
                        <p class="insp-empty">No deliveries to inspect right now.</p>
                    <?php else: ?>
                        <table class="insp-table">
                            <thead>
                                <tr>
                                    <th>PO</th>
                                    <th>Supplier</th>
                                    <th>Stage</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach (array_slice($toInspect, 0, 6) as $r): [$label, $tone] = INSPECTION_STAGE[$r['stage']]; ?>
                                    <tr>
                                        <td><strong><span class="num"><?php echo htmlspecialchars($r['po_no']); ?></span></strong></td>
                                        <td><?php echo htmlspecialchars($r['supplier'] ?? '—'); ?></td>
                                        <td><span class="insp-pill <?php echo $tone; ?>"><?php echo $label; ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </section>
                <section class="card">
                    <div class="card-header">
                        <div>
                            <h2>Recent inspections</h2><span class="card-subtitle">Stock goes in once the pharmacist confirms.</span>
                        </div>
                    </div>
                    <?php if (!$recent): ?>
                        <p class="insp-empty">No inspections yet.</p>
                    <?php else: ?>
                        <table class="insp-table">
                            <thead>
                                <tr>
                                    <th>IAR</th>
                                    <th>From</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recent as $r): [$label, $tone] = INSPECTION_STATUS[$r['status']]; ?>
                                    <tr>
                                        <td><strong><span class="num"><?php echo htmlspecialchars($r['iar_no']); ?></span></strong></td>
                                        <td><?php echo htmlspecialchars($r['who'] ?? '—'); ?><?php echo $r['type'] === 'donation' ? ' <small>(donation)</small>' : ''; ?></td>
                                        <td><span class="insp-pill <?php echo $tone; ?>"><?php echo $label; ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </section>
            </div>
            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>
</body>

</html>
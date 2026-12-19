<?php
// pharmacist/dashboard.php
// Module 3.2 — Pharmacist Dashboard.
//
// PIVOT (2026-07-17): the original 3.2 spec centered this page on a
// "Pending Prescriptions" queue feeding into Dispense Medicine. That's
// gone now — the portal tracks box-level stock movement, not per-patient
// dispensing. This page now centers on:
//   - The same persistent low-stock / near-expiry alert banner as before
//     (still just as relevant to box-level stock).
//   - Stat cards reflecting today's stock movement.
//   - A Recent Activity feed of stock-batch and dispense events, most recent
//     first.
//
// PIVOT (2026-07-26): Storage Exit Scan removed — the "Boxes Scanned Out
// Today" stat and its Recent Activity branch were briefly gone.
//
// PIVOT (2026-07-26, later same day): Dispense Stock added back as a
// manual (non-barcode), cart-based replacement, writing to the same
// medicine_exit_log table Storage Exit Scan used — so the stat card and
// Recent Activity branch are restored here too. Unlike the old scan
// feature (and unlike Delivery Receiving), this is piece-level, not
// box-level — see dispense-actions.php's header comment.
//
// BENTO LAYOUT (2026-12-13, approved design docs/bento-dashboards-draft.html):
// the same numbers and links as before, drawn as bento cards with charts
// (assets/css/bento-dashboard.css + assets/js/bento-charts.js). A few small
// queries were added for the charts (pcs dispensed per day, units recorded
// today by source, stock status, top dispensed, open purchase requests);
// each runs through bn_try(), so if one fails its card shows "—".

require_once '../includes/auth_guard.php';
require_once '../config/db.php'; // provides $conn (mysqli connection)
require_once '../includes/pack_units.php'; // pack_unit_word(): "31 pcs", "399 Bottles" (2026-10-16)
require_once '../includes/expiry_sweep.php';
// Expired batches out of stock before this page reads any stock numbers
// (2026-09-27, includes/expiry_sweep.php).
run_expiry_sweep($conn);
require_once '../includes/system_settings.php';
require_once '../includes/bento_helpers.php';
require_role('pharmacist');

$pharmacistFirstName = $_SESSION['first_name'] ?? 'Head Pharmacist';
$pharmacistId = (int) $_SESSION['user_id'];
$today = date("F j, Y");
$todaySql = date("Y-m-d");

$totalMedicines = bn_try(fn() => (int) $conn->query(
    "SELECT COUNT(*) c FROM inventory_medicines"
)->fetch_assoc()['c']);

// CLICKABLE CARDS: each stat card links to the list behind its number
// (added by Kasandra; destinations aligned 2026-09-24 so the number on the
// card is the number of rows you land on):
//   Low Stock   -> Inventory View, at or below minimum (incl. out of stock)
//   Near Expiry -> Inventory View, medicines with stock expiring within the
//                  window or already expired (?near_expiry=yes) - the card
//                  counts MEDICINES, so it can't point at Expiry Tracking,
//                  which lists batches
//   PCS Dispensed Today -> Stock Issued limited to today (the card sums
//                  pieces; the list shows the issues that make it up)
$lowStockCount = bn_try(fn() => (int) $conn->query(
    "SELECT COUNT(*) c FROM inventory_medicines WHERE current_stock <= minimum_stock"
)->fetch_assoc()['c']);

// Inventory count KPIs use the current calendar month as the dashboard period.
// DEDUPLICATED (2026-08-29): this block and the "Nearly Expiring" query
// below it were each accidentally duplicated further down the file.
// Consolidated to one copy each.
$countMetrics = bn_try(function () use ($conn, $pharmacistId) {
    $countMetricsStmt = $conn->prepare(
        "SELECT COUNT(*) AS total_assigned,
                SUM(CASE WHEN icb.submitted_at IS NOT NULL AND icb.submitted_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01') THEN 1 ELSE 0 END) AS submitted_count,
                SUM(CASE WHEN icb.status = 'submitted' AND icb.assigned_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01') THEN 1 ELSE 0 END) AS review_count,
                SUM(CASE WHEN icb.status = 'confirmed' AND icb.assigned_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01') THEN 1 ELSE 0 END) AS confirmed_count
         FROM inventory_count_batches icb
         WHERE icb.assigned_by = ? AND icb.assigned_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')"
    );
    $countMetricsStmt->bind_param('i', $pharmacistId);
    $countMetricsStmt->execute();
    $row = $countMetricsStmt->get_result()->fetch_assoc() ?: [];
    $countMetricsStmt->close();
    return $row;
});

$totalAssigned  = $countMetrics === null ? null : (int) ($countMetrics['total_assigned'] ?? 0);
$submittedCount = $countMetrics === null ? null : (int) ($countMetrics['submitted_count'] ?? 0);
$reviewCount    = $countMetrics === null ? null : (int) ($countMetrics['review_count'] ?? 0);
$confirmedCount = $countMetrics === null ? null : (int) ($countMetrics['confirmed_count'] ?? 0);
$countPercent = static function (?int $value) use ($totalAssigned): int {
    return $totalAssigned > 0 ? (int) round(((int) $value / $totalAssigned) * 100) : 0;
};

$variance = bn_try(function () use ($conn, $pharmacistId) {
    $varianceStmt = $conn->prepare(
        "SELECT
                SUM(CASE WHEN ici.final_count = ici.system_count THEN 1 ELSE 0 END) AS match_count,
                SUM(CASE WHEN ici.final_count < ici.system_count THEN 1 ELSE 0 END) AS short_count,
                SUM(CASE WHEN ici.final_count > ici.system_count THEN 1 ELSE 0 END) AS over_count
         FROM inventory_count_batches icb
         JOIN inventory_count_items ici ON ici.batch_id = icb.batch_id
         WHERE icb.assigned_by = ? AND icb.status = 'confirmed'
           AND icb.confirmed_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')"
    );
    $varianceStmt->bind_param('i', $pharmacistId);
    $varianceStmt->execute();
    $row = $varianceStmt->get_result()->fetch_assoc() ?: [];
    $varianceStmt->close();
    return $row;
});

$matchCount = (int) ($variance['match_count'] ?? 0);
$shortCount = (int) ($variance['short_count'] ?? 0);
$overCount = (int) ($variance['over_count'] ?? 0);
$reviewedLines = $matchCount + $shortCount + $overCount;
$variancePercent = static function (int $value) use ($reviewedLines): int {
    return $reviewedLines > 0 ? (int) round(($value / $reviewedLines) * 100) : 0;
};

// CATEGORY RETIRED: this used to exclude Medical Supplies items
// (gloves, syringes) from the medicines-expiry widget. Those were
// leftover demo rows — the pharmacy only stocks medicine.
$nearlyExpiring = bn_try(function () use ($conn) {
    $rows = [];
    $expiryStmt = $conn->prepare(
        "SELECT im.name AS medicine, mb.batch_no, mb.batch_id, mb.expiry_date,
                mb.units_remaining AS quantity_on_hand,
                DATEDIFF(mb.expiry_date, CURDATE()) AS days_remaining,
                im.unit
         FROM medicine_batches mb
         JOIN inventory_medicines im ON im.medicine_id = mb.medicine_id
         WHERE mb.units_remaining > 0
           AND mb.expiry_date >= CURDATE()
           AND mb.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY)
         ORDER BY mb.expiry_date ASC, mb.batch_id ASC"
    );
    $expiryStmt->execute();
    $expiryRows = $expiryStmt->get_result();
    while ($row = $expiryRows->fetch_assoc()) {
        $rows[] = $row;
    }
    $expiryStmt->close();
    return $rows;
}, []);

// Near Expiry: distinct medicines with an open batch expiring within the
// admin's Expiry Warning setting (System Settings > Inventory; default 30
// days) - the same window Expiry Tracking and Inventory View use.
$nearExpiryDays = get_setting_int($conn, 'expiry_warning_days', 30);
$nearExpiryCount = bn_try(function () use ($conn, $nearExpiryDays) {
    $nearExpiryStmt = $conn->prepare(
        "SELECT COUNT(DISTINCT medicine_id) c FROM medicine_batches
         WHERE units_remaining > 0 AND expiry_date IS NOT NULL
           AND expiry_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY)"
    );
    $nearExpiryStmt->bind_param('i', $nearExpiryDays);
    $nearExpiryStmt->execute();
    $c = (int) $nearExpiryStmt->get_result()->fetch_assoc()['c'];
    $nearExpiryStmt->close();
    return $c;
});

$unitsReceivedToday = bn_try(fn() => (int) $conn->query(
    "SELECT COALESCE(SUM(units_received), 0) c FROM medicine_batches
    WHERE created_by IS NOT NULL AND DATE(received_at) = CURDATE()"
)->fetch_assoc()['c']);

// UNIT CHANGE (2026-07-26): dispensing is piece-level now, not box-level.
// boxes_scanned holds the piece count directly for every row, so summing it
// here gives pieces dispensed today, not boxes.
$piecesDispensedToday = bn_try(fn() => (int) $conn->query(
    "SELECT COALESCE(SUM(boxes_scanned), 0) c FROM medicine_exit_log
     WHERE DATE(scanned_at) = CURDATE()"
)->fetch_assoc()['c']);

// ===================== RECENT ACTIVITY =====================
// UNION of recent manually recorded medicine_batches and medicine_exit_log
// rows (dispense-actions.php's dispense_stock writes), most recent first.
$activityResult = bn_try(fn() => $conn->query(
    "(SELECT 'stock_received' AS type,
             im.name AS medicine,
             mb.units_received AS qty,
             COALESCE(CONCAT(u.first_name, ' ', u.last_name), 'Unknown') AS actor,
             mb.received_at AS event_time
      FROM medicine_batches mb
      JOIN inventory_medicines im ON im.medicine_id = mb.medicine_id
      LEFT JOIN users u ON u.user_id = mb.created_by
    WHERE mb.created_by IS NOT NULL
      ORDER BY mb.received_at DESC, mb.batch_id DESC LIMIT 8)
     UNION ALL
     (SELECT 'dispense' AS type,
             im.name AS medicine,
             mel.boxes_scanned AS qty,
             CONCAT(u.first_name, ' ', u.last_name) AS actor,
             mel.scanned_at AS event_time
      FROM medicine_exit_log mel
      JOIN inventory_medicines im ON im.medicine_id = mel.medicine_id
      JOIN users u ON u.user_id = mel.staff_id
      ORDER BY mel.scanned_at DESC LIMIT 8)
     ORDER BY event_time DESC
     LIMIT 8"
));

$recentActivity = [];
if ($activityResult) {
    while ($row = $activityResult->fetch_assoc()) {
        if ($row['type'] === 'stock_received') {
            $unit = (int) $row['qty'] === 1 ? 'unit' : 'units';
            $detail = $row['qty'] . " {$unit} recorded by " . $row['actor'];
        } else {
            $detail = $row['qty'] . " pcs dispensed by " . $row['actor'];
        }
        $recentActivity[] = [
            "type"     => $row['type'],
            "medicine" => $row['medicine'],
            "detail"   => $detail,
            "time"     => date("g:i A", strtotime($row['event_time'])),
            "day"      => date('Y-m-d', strtotime($row['event_time'])),
        ];
    }
}

// ===================== CHART DATA (2026-12-13) =====================
// pcs dispensed per day, last 14 days (+ change vs yesterday).
$days14 = bn_days(14);
$dispenseSeries = bn_try(function () use ($conn, $days14) {
    $st = $conn->prepare(
        "SELECT DATE(scanned_at) d, COALESCE(SUM(boxes_scanned), 0) c FROM medicine_exit_log
         WHERE scanned_at >= ? GROUP BY DATE(scanned_at)"
    );
    $st->bind_param('s', $days14[0]);
    $st->execute();
    $series = bn_series(bn_by_date($st->get_result()), $days14);
    $st->close();
    return $series;
}, []);
$dispensedYesterday = $dispenseSeries ? $dispenseSeries[count($dispenseSeries) - 2] : null;
$dispenseChange = bn_change($piecesDispensedToday, $dispensedYesterday, 'vs yesterday');

// Units recorded today: from deliveries vs donations (same rows as the number above).
$unitsSplit = bn_try(fn() => $conn->query(
    "SELECT COUNT(*) batches,
            COALESCE(SUM(CASE WHEN source = 'donated' THEN units_received END), 0) donated,
            COALESCE(SUM(CASE WHEN source <> 'donated' THEN units_received END), 0) delivered
     FROM medicine_batches
     WHERE created_by IS NOT NULL AND DATE(received_at) = CURDATE()"
)->fetch_assoc());

// Stock status: OK / low (still has stock, at or below minimum) / out.
// Low + out = the Low Stock Medicines number above.
$stockStatus = bn_try(fn() => $conn->query(
    "SELECT SUM(current_stock > minimum_stock) ok_count,
            SUM(current_stock > 0 AND current_stock <= minimum_stock) low_count,
            SUM(current_stock <= 0) out_count
     FROM inventory_medicines"
)->fetch_assoc());

// Top 3 dispensed this month (pieces).
$topDispensed = bn_try(function () use ($conn) {
    $from = date('Y-m-01');
    $st = $conn->prepare(
        "SELECT im.name, SUM(mel.boxes_scanned) pcs
         FROM medicine_exit_log mel JOIN inventory_medicines im ON im.medicine_id = mel.medicine_id
         WHERE mel.scanned_at >= ?
         GROUP BY mel.medicine_id ORDER BY pcs DESC LIMIT 3"
    );
    $st->bind_param('s', $from);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return $rows;
}, []);
$topMax = $topDispensed ? max(1, (int) $topDispensed[0]['pcs']) : 1;

// Purchase requests waiting for review (same count as the sidebar badge).
$prOpen = bn_try(fn() => (int) $conn->query("SELECT COUNT(*) FROM purchase_requests WHERE status = 'open'")->fetch_row()[0]);

$current_page = 'dashboard';
$v = static fn(string $f) => @filemtime(__DIR__ . '/../' . $f) ?: time();
$countRingPct = $countPercent($submittedCount);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Home - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/pharmacist-dashboard.css">
    <link rel="stylesheet" href="../assets/css/fonts.css?v=<?= $v('assets/css/fonts.css') ?>">
    <link rel="stylesheet" href="../assets/css/bento-dashboard.css?v=<?= $v('assets/css/bento-dashboard.css') ?>">
</head>

<body class="bn-body">

    <div class="app-shell">

        <?php include 'includes/sidebar.php'; ?>

        <!-- Main content -->
        <main class="main-content bn-page">

            <header class="bn-top">
                <div>
                    <h1>Welcome back, <?php echo htmlspecialchars($pharmacistFirstName); ?></h1>
                    <p>Here's today's stock, counts and dispensing at a glance.</p>
                </div>
                <span class="bn-date"><?php echo htmlspecialchars($today); ?></span>
            </header>

            <!-- Persistent low-stock / near-expiry alert banner.
                 Not dismissible on purpose — it stays visible until the
                 underlying stock issue is actually resolved. -->
            <?php if ($lowStockCount > 0 || $nearExpiryCount > 0): ?>
                <a href="inventory.php?filter=flagged" class="bn-banner">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path>
                        <line x1="12" y1="9" x2="12" y2="13"></line>
                        <line x1="12" y1="17" x2="12.01" y2="17"></line>
                    </svg>
                    <span>
                        <?php if ($lowStockCount > 0): ?>
                            <b><?php echo $lowStockCount; ?></b> medicine<?php echo $lowStockCount === 1 ? '' : 's'; ?> below the low-stock threshold
                        <?php endif; ?>
                        <?php if ($lowStockCount > 0 && $nearExpiryCount > 0): ?>
                            &nbsp;&middot;&nbsp;
                        <?php endif; ?>
                        <?php if ($nearExpiryCount > 0): ?>
                            <b><?php echo $nearExpiryCount; ?></b> near expiry (within <?php echo (int) $nearExpiryDays; ?> days)
                        <?php endif; ?>
                    </span>
                    <span class="bn-banner-go">View inventory &rarr;</span>
                </a>
            <?php endif; ?>

            <section class="bn-grid" aria-label="Pharmacy overview">

                <!-- pcs dispensed today + last 14 days -->
                <a class="bn-c bn-s5 bn-m3" href="dispense-log.php?<?php echo htmlspecialchars(http_build_query(['range' => 'custom', 'from' => $todaySql, 'to' => $todaySql])); ?>" style="animation-delay:.00s;--o:2" title="View today's dispensing">
                    <div class="bn-row" style="align-items:flex-start">
                        <div>
                            <div class="bn-big bn-40"<?= bn_count_attr($piecesDispensedToday) ?>><?= bn_n($piecesDispensedToday) ?></div>
                            <div class="bn-sub">pcs dispensed today</div>
                        </div>
                        <div class="bn-sp"></div>
                        <?php if ($dispenseChange): ?><span class="bn-pill bn-pill-corner <?= $dispenseChange['tone'] ?>"><?= htmlspecialchars($dispenseChange['text']) ?></span><?php endif; ?>
                    </div>
                    <div class="bn-area bn-chart" style="margin-top:10px" data-title="pcs dispensed, last 14 days" data-values="<?= bn_json($dispenseSeries) ?>" data-labels="<?= bn_json(bn_day_labels($days14)) ?>" data-color="var(--gm-primary)" data-h="90" data-unit="pcs" data-empty="Nothing dispensed in the last 14 days."></div>
                    <div class="bn-sub" style="margin-top:4px">Last 14 days</div>
                </a>

                <!-- Units recorded today -->
                <a class="bn-c bn-s4 bn-m3" href="receipts-to-confirm.php" style="animation-delay:.05s;--o:3" title="Open Incoming Stock">
                    <div class="bn-lbl">Units recorded today</div>
                    <div class="bn-row">
                        <div class="bn-big"<?= bn_count_attr($unitsReceivedToday) ?>><?= bn_n($unitsReceivedToday) ?></div>
                        <?php if ($unitsSplit): ?><span class="bn-pill bn-up"><?= (int) $unitsSplit['batches'] ?> batch<?= (int) $unitsSplit['batches'] === 1 ? '' : 'es' ?></span><?php endif; ?>
                    </div>
                    <div class="bn-minis">
                        <div class="bn-mini bn-mini-sm"><div class="bn-sub">Deliveries</div><b><?= $unitsSplit ? number_format((int) $unitsSplit['delivered']) : '—' ?></b></div>
                        <div class="bn-mini bn-mini-sm"><div class="bn-sub">Donations</div><b><?= $unitsSplit ? number_format((int) $unitsSplit['donated']) : '—' ?></b></div>
                    </div>
                </a>

                <!-- Count progress (blind count, this month) -->
                <div class="bn-c bn-warm bn-s3 bn-m3 bn-r2" style="animation-delay:.10s;--o:6">
                    <div class="bn-lbl">Count progress</div>
                    <div class="bn-sub">Blind count · this month</div>
                    <?php if ($totalAssigned): ?>
                        <div class="bn-ring-wrap"><div class="bn-ring bn-chart" data-pct="<?= $countRingPct ?>" data-label="submitted" data-color="var(--gm-primary)" data-size="150"></div></div>
                    <?php else: ?>
                        <p class="bn-empty" style="margin:16px 0">No counts assigned yet this month.</p>
                    <?php endif; ?>
                    <?php foreach ([
                        ['Assigned', $totalAssigned, 'var(--bn-sage)', 100],
                        ['Submitted', $submittedCount, 'var(--bn-primary)', $countPercent($submittedCount)],
                        ['Waiting for review', $reviewCount, 'var(--bn-amber)', $countPercent($reviewCount)],
                        ['Confirmed', $confirmedCount, 'var(--bn-green)', $countPercent($confirmedCount)],
                    ] as [$label, $val, $fill, $w]): ?>
                        <div class="bn-hbar">
                            <div class="bn-t"><span><?= $label ?></span><b><?= bn_n($val) ?></b></div>
                            <div class="bn-track"><div class="bn-fill" style="width:<?= $totalAssigned ? $w : 0 ?>%;background:<?= $fill ?>"></div></div>
                        </div>
                    <?php endforeach; ?>
                    <div class="bn-push"></div>
                    <a class="bn-sub bn-tlink" href="inventory-count.php"><?= bn_n($totalMedicines) ?> medicines in the catalog</a>
                </div>

                <!-- Stock health -->
                <div class="bn-c bn-sage bn-s6 bn-m6 bn-r2" style="animation-delay:.15s;--o:4">
                    <div class="bn-row">
                        <div class="bn-lbl">Stock health</div>
                        <div class="bn-sp"></div>
                        <span class="bn-sub"><?= bn_n($totalMedicines) ?> medicines</span>
                    </div>
                    <div class="bn-split">
                        <div class="bn-mini" style="flex:1;display:flex;flex-direction:column;align-items:center;justify-content:center;min-width:0">
                            <?php $ok = $stockStatus ? (int) $stockStatus['ok_count'] : 0; $lo = $stockStatus ? (int) $stockStatus['low_count'] : 0; $ou = $stockStatus ? (int) $stockStatus['out_count'] : 0; ?>
                            <div class="bn-donut bn-chart" data-size="180" data-parts="<?= bn_json([[$ok, 'var(--gm-primary)', 'OK'], [$lo, 'var(--gm-amber)', 'Low stock'], [$ou, 'var(--gm-red)', 'Out of stock']]) ?>" data-empty="No medicines in the catalog yet."></div>
                            <?php if ($stockStatus): ?>
                                <div class="bn-legend">
                                    <span><span class="bn-dot" style="background:var(--bn-primary)"></span>OK <?= number_format($ok) ?></span>
                                    <span><span class="bn-dot" style="background:var(--bn-amber)"></span>Low <?= number_format($lo) ?></span>
                                    <span><span class="bn-dot" style="background:var(--bn-red)"></span>Out <?= number_format($ou) ?></span>
                                </div>
                            <?php endif; ?>
                        </div>
                        <div style="flex:1.1;display:flex;flex-direction:column;gap:14px;min-width:0">
                            <a class="bn-mini" href="inventory.php?filter=low_stock" title="View low stock medicines">
                                <div class="bn-lbl" style="font-size:13px">Low stock medicines</div>
                                <div class="bn-mid"<?= bn_count_attr($lowStockCount) ?>><?= bn_n($lowStockCount) ?></div>
                                <div class="bn-sub">At or below minimum, incl. out of stock</div>
                            </a>
                            <div class="bn-mini" style="flex:1">
                                <div class="bn-lbl" style="font-size:13px">Top dispensed · this month</div>
                                <?php if (!$topDispensed): ?>
                                    <p class="bn-empty">Nothing dispensed yet this month.</p>
                                <?php else: foreach ($topDispensed as $t): ?>
                                    <div class="bn-hbar" data-cut data-t="<?= htmlspecialchars($t['name'] . ' · ' . number_format((int) $t['pcs']) . ' pcs') ?>">
                                        <div class="bn-t"><span class="bn-cut"><?= htmlspecialchars($t['name']) ?></span><b><?= number_format((int) $t['pcs']) ?> pcs</b></div>
                                        <div class="bn-track"><div class="bn-fill" style="width:<?= round((int) $t['pcs'] / $topMax * 100, 1) ?>%"></div></div>
                                    </div>
                                <?php endforeach; endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Near expiry: the number is medicines within the System
                     Settings window (links to Inventory View, as the old card
                     did); the list is the open batches in the next 90 days. -->
                <div class="bn-c bn-s3 bn-m3 bn-r2" style="animation-delay:.20s;--o:1">
                    <a href="inventory.php?near_expiry=yes" title="View medicines near expiry">
                        <div class="bn-lbl">Near expiry</div>
                        <div class="bn-sub">Medicines within <?= (int) $nearExpiryDays ?> days</div>
                        <div class="bn-row">
                            <div class="bn-big"<?= bn_count_attr($nearExpiryCount) ?>><?= bn_n($nearExpiryCount) ?></div>
                            <span class="bn-pill bn-warn">Use first (FEFO)</span>
                        </div>
                    </a>
                    <div class="bn-sub" style="margin-top:8px">Open batches · next 90 days</div>
                    <?php if (!$nearlyExpiring): ?>
                        <p class="bn-empty">No open batches expire in the next 90 days.</p>
                    <?php else: ?>
                        <ul class="bn-list">
                            <?php foreach (array_slice($nearlyExpiring, 0, 4) as $e):
                                $d = (int) $e['days_remaining'];
                                $tone = $d <= 14 ? 'bn-tag-red' : ($d <= 60 ? 'bn-tag-amber' : 'bn-tag-ok');
                                $full = $e['medicine'] . ' · ' . ($e['batch_no'] ?: 'Batch-' . $e['batch_id']) . ' · ' . number_format((int) $e['quantity_on_hand']) . ' ' . pack_unit_word((int) $e['quantity_on_hand'], (string) $e['unit']) . ' · expires ' . date('M j, Y', strtotime($e['expiry_date'])); ?>
                                <li>
                                    <span class="bn-txt" tabindex="0" data-t="<?= htmlspecialchars($full) ?>"><?= htmlspecialchars($e['medicine']) ?></span>
                                    <span class="bn-tag <?= $tone ?>"><?= $d ?> day<?= $d === 1 ? '' : 's' ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <div class="bn-push"></div>
                    <a class="bn-btn bn-ghost" href="expiry-tracking.php">See all <?= count($nearlyExpiring) ?> batch<?= count($nearlyExpiring) === 1 ? '' : 'es' ?></a>
                </div>

                <!-- Reviewed variance (confirmed count lines this month) -->
                <div class="bn-c bn-s3 bn-m3" style="animation-delay:.25s;--o:7">
                    <div class="bn-lbl">Reviewed variance</div>
                    <div class="bn-sub">Confirmed lines this month · <?= number_format($reviewedLines) ?> in all</div>
                    <?php if ($variance === null): ?>
                        <p class="bn-empty">—</p>
                    <?php elseif ($reviewedLines === 0): ?>
                        <p class="bn-empty">No confirmed count lines yet this month.</p>
                    <?php else: ?>
                        <div style="margin-top:auto">
                            <?php foreach ([['Match', $matchCount, 'var(--bn-primary)', 'var(--bn-primary-dark)'], ['Short', $shortCount, 'var(--bn-red)', 'var(--bn-red-text)'], ['Over', $overCount, 'var(--bn-amber)', 'var(--bn-amber-text)']] as [$label, $val, $fill, $txt]): ?>
                                <div class="bn-hbar" style="margin:7px 0">
                                    <div class="bn-t"><span><?= $label ?></span><b style="color:<?= $txt ?>"><?= number_format($val) ?> · <?= $variancePercent($val) ?>%</b></div>
                                    <div class="bn-track"><div class="bn-fill" style="width:<?= $variancePercent($val) ?>%;background:<?= $fill ?>"></div></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Recent activity — stock batches and dispenses, most recent first -->
                <div class="bn-c bn-s9 bn-m6 bn-last" style="animation-delay:.30s;--o:8">
                    <div class="bn-row">
                        <h2 class="bn-lbl" style="margin:0">Recent activity</h2>
                        <div class="bn-sp"></div><span class="bn-sub">Stock batches and dispenses</span>
                    </div>
                    <?php if (empty($recentActivity)): ?>
                        <p class="bn-empty">No stock movement logged yet.</p>
                    <?php else: ?>
                        <ul class="bn-list">
                            <?php foreach ($recentActivity as $event):
                                $line = ($event['type'] === 'stock_received' ? 'Stock received: ' : 'Dispensed: ') . $event['medicine'] . ' · ' . $event['detail']; ?>
                                <li>
                                    <span class="bn-dot" style="background:<?= $event['type'] === 'stock_received' ? 'var(--bn-green)' : 'var(--bn-primary)' ?>"></span>
                                    <span class="bn-txt" data-cut data-t="<?= htmlspecialchars($line) ?>"><?= htmlspecialchars($line) ?></span>
                                    <span class="bn-sub"><?= $event['day'] === $todaySql ? '' : htmlspecialchars(date('M j', strtotime($event['day']))) . ', ' ?><?= htmlspecialchars($event['time']) ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>

                <!-- Restock: purchase requests waiting for the head pharmacist -->
                <div class="bn-c bn-dark bn-s3 bn-m3" style="animation-delay:.35s;--o:5">
                    <div class="bn-lbl">Restock</div>
                    <div class="bn-row" style="margin-top:4px">
                        <div class="bn-big" style="color:var(--gm-white)"<?= bn_count_attr($prOpen) ?>><?= bn_n($prOpen) ?></div>
                        <span class="bn-sub">purchase request<?= $prOpen === 1 ? '' : 's' ?> waiting for review</span>
                    </div>
                    <div class="bn-push"></div>
                    <a class="bn-btn" href="purchase-requests.php">Review purchase requests</a>
                </div>
            </section>

            <footer class="page-footer">
                <p>&copy; <?php echo date("Y"); ?> GabayMed Hospital Management System</p>
            </footer>

        </main>
    </div>

    <script src="../assets/js/bento-charts.js?v=<?= $v('assets/js/bento-charts.js') ?>" defer></script>
</body>

</html>

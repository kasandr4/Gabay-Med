<?php
// pharmacist/medicine-price-update.php
//
// Bulk medicine price revision, restricted to the months the admin has
// ticked in System Settings > Medicine Pricing (default June and
// October), once per month - see includes/price_update_helpers.php for the
// eligibility rule, enforced again server-side by
// medicine-price-update-actions.php regardless of what this page shows or
// disables. (Hard-wired June/October alternation until 2026-09-24.)
//
// The Medicine Catalog (medicine-catalog.php) stays exactly as it was —
// batch-level, view-only for price. This page reads/writes the separate
// medicine_current_prices table instead (the pharmacist-controlled
// "official" price), so nothing here touches batch cost history.

require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/unit_label.php'; // 'PCS' shown as 'pcs' (2026-12-06)
require_once 'includes/price_update_helpers.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$eligibility = mpu_eligibility($conn);
$schedule = $eligibility['schedule'];
$monthsLabel = mpu_months_label($eligibility['months']);
$nextLabel = mpu_month_label($eligibility['next_month']) . ' ' . $eligibility['next_year'];

// REDESIGN 2026-10-16 (panel revisions): clickable panels (Priced / Not
// yet priced / Changed in the last update / Next update), a year strip of
// the update months, tabs (Prices / Update history), and each medicine's
// last change (old -> new price, up or down). medicine_price_history and
// medicine_price_update_runs already recorded all of this; nothing showed it.
require_once '../includes/stat_icons.php';
$medicines = [];
$result = $conn->query(
    "SELECT im.medicine_id, im.name, im.strength, im.unit,
            mcp.unit_price, mcp.selling_price, mcp.last_updated_at,
            h.previous_unit_price, h.new_unit_price
     FROM inventory_medicines im
     LEFT JOIN medicine_current_prices mcp ON mcp.medicine_id = im.medicine_id
     LEFT JOIN medicine_price_history h ON h.history_id = (
         SELECT MAX(h2.history_id) FROM medicine_price_history h2 WHERE h2.medicine_id = im.medicine_id)
     ORDER BY im.name ASC"
);
if ($result) {
    $medicines = $result->fetch_all(MYSQLI_ASSOC);
}
$runs = $conn->query(
    "SELECT r.*, CONCAT(COALESCE(u.first_name,''), ' ', COALESCE(u.last_name,'')) AS performed_by_name
     FROM medicine_price_update_runs r LEFT JOIN users u ON u.user_id = r.performed_by
     ORDER BY r.performed_at DESC"
)->fetch_all(MYSQLI_ASSOC);
$lastRun = $runs[0] ?? null;

$mpuBucket = function (array $m) use ($lastRun): string {
    if ($m['unit_price'] === null) return 'unpriced';
    return 'priced';
};
$changedIds = [];
if ($lastRun) {
    $res = $conn->query("SELECT medicine_id FROM medicine_price_history WHERE run_id = " . (int) $lastRun['run_id'] . " AND (previous_unit_price IS NULL OR previous_unit_price <> new_unit_price)");
    foreach ($res->fetch_all(MYSQLI_NUM) as $r) {
        $changedIds[(int) $r[0]] = true;
    }
}
$counts = ['priced' => 0, 'unpriced' => 0, 'changed' => count($changedIds)];
foreach ($medicines as $m) {
    $counts[$mpuBucket($m)]++;
}
$show = in_array($_GET['show'] ?? '', ['priced', 'unpriced', 'changed'], true) ? $_GET['show'] : '';
$tab = ($_GET['tab'] ?? '') === 'history' ? 'history' : 'prices';
$shownMeds = array_values(array_filter($medicines, function ($m) use ($show, $mpuBucket, $changedIds) {
    if ($show === '') return true;
    if ($show === 'changed') return isset($changedIds[(int) $m['medicine_id']]);
    return $mpuBucket($m) === $show;
}));
$panelHref = fn(string $v) => '?' . ($show === $v ? '' : 'show=' . $v);
$showTitles = ['' => 'All medicines', 'priced' => 'Priced', 'unpriced' => 'Not yet priced', 'changed' => 'Changed in the last update'];

// Year strip: every month of this year, update months marked done / now / next.
$doneMonths = [];
foreach ($runs as $r) {
    if ((int) $r['update_year'] === (int) $eligibility['year']) {
        $doneMonths[(int) $r['update_month']] = $r['performed_at'];
    }
}

$current_page = 'medicine-price-update';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Medicine Price Update - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/pharmacist-dashboard.css">
    <link rel="stylesheet" href="../assets/css/inventory-count.css">
    <link rel="stylesheet" href="../assets/css/procurement.css">
    <style>
        .main-content {
            padding: 28px 30px 32px;
        }

        .mpu-period-banner {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
            padding: 16px 20px;
            border-radius: var(--radius-md);
            margin-bottom: 20px;
        }

        .mpu-period-banner.active {
            background: var(--green-light);
            color: var(--green-text, var(--gm-green-700));
        }

        .mpu-period-banner.locked {
            background: var(--bg);
            color: var(--text-secondary);
            border: 1px solid var(--border);
        }

        .mpu-period-title {
            font-weight: 700;
            font-size: 15px;
            margin-bottom: 4px;
        }

        .mpu-period-detail {
            font-size: 13px;
            color: inherit;
            opacity: 0.9;
        }

        .mpu-toolbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
            margin-bottom: 14px;
        }

        .mpu-search {
            padding: 9px 14px;
            border: 1px solid var(--border);
            border-radius: var(--radius-sm);
            font-size: 13.5px;
            min-width: 240px;
        }

        .mpu-status-priced {
            background: var(--green-light);
            color: var(--green-text, var(--gm-green-700));
        }

        .mpu-status-unpriced {
            background: var(--amber-light);
            color: var(--amber-text, var(--gm-amber-700));
        }

        .rsb-drop-wrap {
            padding: 8px 4px 4px;
        }

        .rsb-drop-wrap .po-dropzone {
            padding: 40px 16px;
            min-height: 160px;
        }

        .rsb-drop-wrap .po-dropzone.is-busy {
            cursor: progress;
            opacity: 0.7;
        }

        .rsb-drop-wrap .po-dropzone-hint.is-error {
            color: var(--gm-red-700);
            font-weight: 600;
        }

        .mpu-template-link {
            display: inline-block;
            margin-top: 12px;
            font-size: 13px;
            font-weight: 600;
            color: var(--teal-dark);
        }

        .f-price {
            width: 100px;
        }

        /* Redesign 2026-10-16 */
        .mpu-stats {
            margin-bottom: 20px;
        }

        .stat-green .stat-icon {
            background: var(--gm-green-50);
            color: var(--gm-green-700);
        }

        .mpu-next-val {
            font-size: 20px;
        }

        .mpu-period {
            margin-bottom: 20px;
        }

        .mpu-period.active {
            border: 2px solid var(--teal);
        }

        .mpu-period-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
            flex-wrap: wrap;
        }

        .mpu-period-title.is-open {
            color: var(--teal-dark, var(--gm-primary-700));
        }

        .mpu-period-detail {
            color: var(--text-secondary);
            opacity: 1;
        }

        .mpu-year {
            display: grid;
            grid-template-columns: repeat(12, minmax(0, 1fr));
            gap: 6px;
            margin-top: 16px;
        }

        .mpu-mo {
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 8px 4px;
            text-align: center;
            background: var(--gm-n-25);
            color: var(--text-secondary);
            min-width: 0;
        }

        .mpu-mo b {
            display: block;
            font-size: 13px;
        }

        .mpu-mo small {
            display: block;
            font-size:12px;
            min-height: 13px;
            /* 2026-12-15: wrap instead of cutting "Not done" / "Done Sep 25" */
            white-space: normal;
            overflow-wrap: anywhere;
            line-height: 1.25;
            font-weight: 500;
        }

        .mpu-mo.is-upd {
            background: var(--gm-primary-50);
            border-color: var(--gm-blue-200);
            color: var(--gm-blue-700);
        }

        .mpu-mo.is-done {
            background: var(--gm-green-50);
            border-color: var(--gm-green-200);
            color: var(--gm-green-900);
        }

        .mpu-mo.is-now {
            background: var(--teal);
            border-color: var(--teal);
            color: var(--gm-white);
        }

        .mpu-mo.is-missed {
            background: var(--gm-red-50);
            border-color: var(--gm-red-200);
            color: var(--gm-red-700);
        }

        .mpu-mo.is-current {
            box-shadow: 0 0 0 2px var(--text-primary) inset;
        }

        .mpu-tabs-card {
            padding: 0 0 8px;
        }

        .mpu-tabs {
            padding: 0 18px;
        }

        .mpu-tab-count {
            display: inline-block;
            min-width: 22px;
            padding: 1px 7px;
            margin-left: 4px;
            border-radius: 999px;
            background: var(--bg, var(--gm-n-75));
            font-size: 12px;
            font-weight: 700;
            text-align: center;
        }

        .mpu-tab-body {
            padding: 18px 24px 8px;
        }

        .mpu-toolbar h2 {
            margin: 0 0 2px;
            font-size: 18px;
        }

        .mpu-toolbar a,
        .mpu-hint a {
            color: var(--teal-dark, var(--gm-primary-700));
            font-weight: 700;
        }

        .mpu-hint {
            margin: 0 0 12px;
            font-size: 13.5px;
            color: var(--text-secondary);
        }

        .mpu-sub {
            display: block;
            font-size: 12px;
            color: var(--text-secondary);
            font-weight: 400;
        }

        .mpu-id {
            display: block;
            font-size:12px;
            color: var(--text-muted, var(--gm-n-600));
            font-family: Consolas, monospace;
            font-weight: 500;
        }

        .mpu-muted {
            color: var(--text-muted, var(--gm-n-600));
        }

        .mpu-chg {
            font-size: 12.5px;
            font-weight: 700;
            color: var(--text-secondary);
        }

        .mpu-chg.is-up {
            color: var(--gm-red-700);
        }

        .mpu-chg.is-down {
            color: var(--gm-green-700);
        }

        .mpu-chg.is-new {
            color: var(--gm-blue-700);
        }

        #mpuTable th.num,
        #mpuTable td.num,
        .mpu-tab-body td.num,
        .mpu-tab-body th.num {
            text-align: right;
        }

        @media (max-width: 900px) {
            .mpu-year {
                grid-template-columns: repeat(6, minmax(0, 1fr));
            }

            .mpu-tab-body {
                padding: 14px;
            }
        }

        /* 2026-12-15: six months per row cut "Not done" / "Done Sep 25" on phones. */
        @media (max-width: 560px) {
            .mpu-year {
                grid-template-columns: repeat(4, minmax(0, 1fr));
            }
        }
    </style>
</head>

<body>
    <input type="hidden" id="mpuCsrfToken" value="<?php echo htmlspecialchars($csrfToken); ?>">
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1>Medicine Price Update</h1>
                    <p class="page-subtitle">Bulk-revise medicine prices during the scheduled update months (<?php echo htmlspecialchars($monthsLabel); ?>).</p>
                </div>
            </header>

            <section class="stats-grid mpu-stats">
                <?php echo stat_panel($panelHref('priced') . '#mpuList', 'green', 'check', $counts['priced'], 'Priced', $show === 'priced'); ?>
                <?php echo stat_panel($panelHref('unpriced') . '#mpuList', 'amber', 'alert', $counts['unpriced'], 'Not yet priced', $show === 'unpriced'); ?>
                <?php echo stat_panel($panelHref('changed') . '#mpuList', 'blue', 'trending', $counts['changed'], 'Changed in the last update', $show === 'changed'); ?>
                <?php echo stat_panel('?tab=history', 'teal', 'clock', $eligibility['status'] === 'active' ? 'Now' : mpu_month_label($eligibility['next_month']) . ' ' . $eligibility['next_year'], 'Next price update', $tab === 'history', 'mpu-next-val'); ?>
            </section>

            <section class="card mpu-period <?php echo $eligibility['status']; ?>">
                <div class="mpu-period-top">
                    <div>
                        <?php if ($eligibility['status'] === 'active'): ?>
                            <div class="mpu-period-title is-open">Price update is open</div>
                            <div class="mpu-period-detail"><?php echo htmlspecialchars(mpu_month_label($eligibility['current_month']) . ' ' . $eligibility['year']); ?> — upload the new prices once this month.</div>
                        <?php elseif ($eligibility['status'] === 'locked_completed'): ?>
                            <div class="mpu-period-title">&check; <?php echo htmlspecialchars(mpu_month_label($eligibility['current_month'])); ?> price update done</div>
                            <div class="mpu-period-detail">Next update: <?php echo htmlspecialchars($nextLabel); ?>.</div>
                        <?php else: ?>
                            <div class="mpu-period-title">Price update is closed this month</div>
                            <div class="mpu-period-detail">Updates open in <?php echo htmlspecialchars($monthsLabel); ?> (set by the admin in System Settings). Next: <b><?php echo htmlspecialchars($nextLabel); ?></b>.</div>
                        <?php endif; ?>
                    </div>
                    <?php if ($eligibility['status'] === 'active'): ?>
                        <button class="btn btn-primary" type="button" id="openUploadBtn">Update Prices</button>
                    <?php else: ?>
                        <button class="btn btn-secondary" type="button" disabled title="Price updates can only be done during <?php echo htmlspecialchars($monthsLabel); ?>, once per month.">Update Prices &#128274;</button>
                    <?php endif; ?>
                </div>
                <div class="mpu-year" aria-label="Price update months in <?php echo (int) $eligibility['year']; ?>">
                    <?php for ($mo = 1; $mo <= 12; $mo++):
                        $isUpd = in_array($mo, $eligibility['months'], true);
                        $cls = $isUpd ? 'is-upd' : '';
                        $note = $isUpd ? 'Update month' : '';
                        if (isset($doneMonths[$mo])) {
                            $cls .= ' is-done';
                            $note = 'Done ' . date('M j', strtotime($doneMonths[$mo]));
                        } elseif ($isUpd && $mo === $eligibility['current_month']) {
                            $cls .= ' is-now';
                            $note = 'Open now';
                        } elseif ($isUpd && $mo < $eligibility['current_month']) {
                            $cls .= ' is-missed';
                            $note = 'Not done';
                        }
                        if ($mo === $eligibility['current_month']) {
                            $cls .= ' is-current';
                        }
                    ?>
                        <div class="mpu-mo <?php echo trim($cls); ?>"><b><?php echo substr(mpu_month_label($mo), 0, 3); ?></b><small><?php echo htmlspecialchars($note); ?></small></div>
                    <?php endfor; ?>
                </div>
            </section>

            <section class="card mpu-tabs-card" id="mpuList">
                <nav class="tabs-nav mpu-tabs">
                    <a class="tab-btn<?php echo $tab === 'prices' ? ' active' : ''; ?>" href="?">Prices</a>
                    <a class="tab-btn<?php echo $tab === 'history' ? ' active' : ''; ?>" href="?tab=history">Update history <span class="mpu-tab-count"><?php echo count($runs); ?></span></a>
                </nav>
                <div class="mpu-tab-body">
                    <?php if ($tab === 'prices'): ?>
                        <div class="mpu-toolbar">
                            <div>
                                <h2><?php echo $showTitles[$show]; ?></h2>
                                <span class="card-subtitle"><?php echo count($shownMeds); ?> of <?php echo count($medicines); ?> medicines<?php if ($show !== ''): ?> · <a href="?#mpuList">Show all</a><?php endif; ?></span>
                            </div>
                            <input aria-label="Search medicine name" class="mpu-search" id="mpuSearch" type="text" data-search-box placeholder="Search medicine name">
                        </div>
                        <?php if (empty($shownMeds)): ?>
                            <div class="empty-state">
                                <p><?php echo $medicines ? 'No medicines here.' : 'No medicines in the catalog yet.'; ?></p>
                            </div>
                        <?php else: ?>
                            <div class="table-wrap">
                                <table class="data-table" id="mpuTable">
                                    <thead>
                                        <tr>
                                            <th>Medicine</th>
                                            <th>Unit</th>
                                            <th class="num">Unit Price</th>
                                            <th class="num">Selling Price</th>
                                            <th>Last Change</th>
                                            <th>Last Update</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($shownMeds as $medicine):
                                            $prev = $medicine['previous_unit_price'] !== null ? (float) $medicine['previous_unit_price'] : null;
                                            $new = $medicine['new_unit_price'] !== null ? (float) $medicine['new_unit_price'] : null;
                                        ?>
                                            <tr>
                                                <td><strong><?php echo htmlspecialchars($medicine['name']); ?></strong><?php if ($medicine['strength']): ?> <span class="mpu-sub"><?php echo htmlspecialchars($medicine['strength']); ?></span><?php endif; ?><span class="mpu-id">ID <?php echo (int) $medicine['medicine_id']; ?></span></td>
                                                <td><?php echo htmlspecialchars(unit_label($medicine['unit'])); ?></td>
                                                <td class="num"><?php echo $medicine['unit_price'] !== null ? '₱' . number_format((float) $medicine['unit_price'], 2) : '—'; ?></td>
                                                <td class="num"><?php echo $medicine['selling_price'] !== null ? '₱' . number_format((float) $medicine['selling_price'], 2) : '—'; ?></td>
                                                <td>
                                                    <?php if ($new === null): ?>
                                                        <span class="mpu-muted">—</span>
                                                    <?php elseif ($prev === null): ?>
                                                        <span class="mpu-chg is-new">First price</span>
                                                    <?php elseif (abs($new - $prev) < 0.005): ?>
                                                        <span class="mpu-chg">No change</span>
                                                    <?php else: $pct = $prev > 0 ? ($new - $prev) / $prev * 100 : 0; ?>
                                                        <span class="mpu-chg <?php echo $new > $prev ? 'is-up' : 'is-down'; ?>"><?php echo $new > $prev ? '▲' : '▼'; ?> <?php echo number_format(abs($pct), 1); ?>%</span>
                                                        <span class="mpu-sub"><span class="num">₱<?php echo number_format($prev, 2); ?></span> → <span class="num">₱<?php echo number_format($new, 2); ?></span></span>
                                                    <?php endif; ?>
                                                </td>
                                                <td><?php echo $medicine['last_updated_at'] ? htmlspecialchars(date('M j, Y', strtotime($medicine['last_updated_at']))) : '—'; ?></td>
                                                <td>
                                                    <?php if ($medicine['unit_price'] !== null): ?>
                                                        <span class="status-pill mpu-status-priced">Priced</span>
                                                    <?php else: ?>
                                                        <span class="status-pill mpu-status-unpriced">Not yet priced</span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    <?php else: ?>
                        <p class="mpu-hint">Every bulk price update, newest first. Each one is allowed once in an update month.</p>
                        <?php if (!$runs): ?>
                            <div class="empty-state">
                                <p>No price updates yet.</p>
                            </div>
                        <?php else: ?>
                            <div class="table-wrap">
                                <table class="data-table">
                                    <thead>
                                        <tr>
                                            <th>Update period</th>
                                            <th>Done on</th>
                                            <th>By</th>
                                            <th class="num">Rows in file</th>
                                            <th class="num">Updated</th>
                                            <th class="num">No change</th>
                                            <th class="num">Skipped (invalid)</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($runs as $r): ?>
                                            <tr>
                                                <td><strong><?php echo htmlspecialchars(mpu_month_label((int) $r['update_month']) . ' ' . $r['update_year']); ?></strong></td>
                                                <td><span class="num"><?php echo htmlspecialchars(date('M j, Y g:i A', strtotime($r['performed_at']))); ?></span></td>
                                                <td><?php echo htmlspecialchars(trim($r['performed_by_name']) ?: 'Unknown'); ?></td>
                                                <td class="num"><?php echo (int) $r['total_rows']; ?></td>
                                                <td class="num"><b><?php echo (int) $r['updated_count']; ?></b></td>
                                                <td class="num"><?php echo (int) $r['unchanged_count']; ?></td>
                                                <td class="num"><?php echo (int) $r['invalid_count']; ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </section>
        </main>
    </div>

    <!-- Upload modal (opened by "Update Prices") -->
    <div class="modal-backdrop" id="uploadModal" aria-hidden="true">
        <div class="modal-box dr-modal-box" role="dialog" aria-modal="true" aria-labelledby="uploadModalTitle">
            <div class="dr-modal-header">
                <h3 id="uploadModalTitle">Update Prices — <?php echo htmlspecialchars(mpu_month_label($eligibility['current_month']) . ' ' . $eligibility['year']); ?></h3>
                <button type="button" class="dr-modal-close" data-close-modal="uploadModal" aria-label="Close">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <line x1="18" y1="6" x2="6" y2="18"></line>
                        <line x1="6" y1="6" x2="18" y2="18"></line>
                    </svg>
                </button>
            </div>
            <div class="dr-modal-body">
                <div class="rsb-drop-wrap">
                    <label class="po-dropzone" id="priceDropzone">
                        <svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M4 14.899A7 7 0 1 1 15.71 8h1.79a4.5 4.5 0 0 1 2.5 8.242"></path>
                            <path d="M12 12v9"></path>
                            <path d="m16 16-4-4-4 4"></path>
                        </svg>
                        <span class="po-dropzone-title" id="priceDzTitle">Drag &amp; drop price file here, or click to browse</span>
                        <span class="po-dropzone-hint" id="priceDzMsg">Accepted: .csv, .xlsx</span>
                        <input type="file" id="priceFileInput" accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet">
                    </label>
                    <a href="medicine-price-update-actions.php?action=download_template" class="mpu-template-link">Download Price Template</a>
                </div>
            </div>
        </div>
    </div>

    <!-- Review modal (opened once a file is read) -->
    <div class="modal-backdrop" id="reviewModal" aria-hidden="true">
        <div class="modal-box dr-modal-box" role="dialog" aria-modal="true" aria-labelledby="reviewModalTitle">
            <div class="dr-modal-header">
                <h3 id="reviewModalTitle">Price Update Review</h3>
                <button type="button" class="dr-modal-close" data-close-modal="reviewModal" aria-label="Close">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <line x1="18" y1="6" x2="6" y2="18"></line>
                        <line x1="6" y1="6" x2="18" y2="18"></line>
                    </svg>
                </button>
            </div>
            <div class="dr-modal-body">
                <p id="reviewSummary" class="po-review-banner info"></p>
                <div class="po-grid-wrap">
                    <table class="po-grid" id="reviewGrid">
                        <thead>
                            <tr>
                                <th style="width:34px;"><input type="checkbox" id="reviewCheckAll" aria-label="Select all valid rows" checked></th>
                                <th>Row</th>
                                <th style="min-width:160px;">Medicine</th>
                                <th>Current Price</th>
                                <th style="min-width:100px;">New Price</th>
                                <th>New Selling Price</th>
                                <th style="min-width:150px;">Status / Note</th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                </div>
                <p id="reviewError" class="form-error" role="alert" hidden></p>
            </div>
            <div class="dr-modal-actions">
                <button type="button" class="btn btn-secondary" data-close-modal="reviewModal">Cancel</button>
                <button type="button" class="btn btn-primary" id="applyChangesBtn" disabled>Apply Price Changes</button>
            </div>
        </div>
    </div>

    <script>
        (function() {
            'use strict';
            const csrf = document.getElementById('mpuCsrfToken').value;

            // ---- Medicine table search (client-side, same pattern as Medicine Catalog) ----
            const search = document.getElementById('mpuSearch');
            const rows = document.querySelectorAll('#mpuTable tbody tr');
            if (search) {
                search.addEventListener('input', function() {
                    const query = search.value.trim().toLowerCase();
                    rows.forEach(function(row) {
                        row.hidden = !row.textContent.toLowerCase().includes(query);
                    });
                });
            }

            // ---- Modal open/close plumbing ----
            function openModal(modal) {
                modal.classList.add('active');
                document.body.classList.add('modal-open');
            }

            function closeModal(modal) {
                modal.classList.remove('active');
                document.body.classList.remove('modal-open');
            }

            document.querySelectorAll('[data-close-modal]').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    closeModal(document.getElementById(btn.dataset.closeModal));
                });
            });
            document.querySelectorAll('.modal-backdrop').forEach(function(modal) {
                modal.addEventListener('click', function(e) {
                    if (e.target === modal) closeModal(modal);
                });
            });
            document.addEventListener('keydown', function(e) {
                if (e.key !== 'Escape') return;
                document.querySelectorAll('.modal-backdrop.active').forEach(closeModal);
            });

            const openUploadBtn = document.getElementById('openUploadBtn');
            const uploadModal = document.getElementById('uploadModal');
            if (openUploadBtn) {
                openUploadBtn.addEventListener('click', function() {
                    openModal(uploadModal);
                });
            }

            // ---- Drag-and-drop price file -> preview ----
            const dropzone = document.getElementById('priceDropzone');
            const fileInput = document.getElementById('priceFileInput');
            const dzTitle = document.getElementById('priceDzTitle');
            const dzMsg = document.getElementById('priceDzMsg');
            const DZ_TITLE = 'Drag & drop price file here, or click to browse';
            const DZ_HINT = 'Accepted: .csv, .xlsx';

            const reviewModal = document.getElementById('reviewModal');
            const reviewSummary = document.getElementById('reviewSummary');
            const reviewError = document.getElementById('reviewError');
            const gridBody = document.querySelector('#reviewGrid tbody');
            const checkAll = document.getElementById('reviewCheckAll');
            const applyBtn = document.getElementById('applyChangesBtn');
            let items = [];

            function peso(value) {
                return value === null || value === undefined || value === '' ? '\u2014' : '\u20b1' + Number(value).toFixed(2);
            }

            function cell(tr, content, className) {
                const td = document.createElement('td');
                if (className) td.className = className;
                if (content instanceof Node) {
                    td.appendChild(content);
                } else if (content !== null && content !== undefined) {
                    td.textContent = content;
                }
                tr.appendChild(td);
                return td;
            }

            function note(text) {
                const span = document.createElement('span');
                span.className = 'imp-note';
                span.textContent = text;
                return span;
            }

            function renderRows() {
                gridBody.innerHTML = '';
                items.forEach(function(item, index) {
                    const tr = document.createElement('tr');
                    tr.dataset.index = String(index);
                    const editable = item.medicine_id !== null && !item.duplicate;
                    if (item.status === 'invalid') tr.className = 'imp-skipped';

                    const check = document.createElement('input');
                    check.type = 'checkbox';
                    check.className = 'f-include';
                    check.checked = item.status === 'valid';
                    check.disabled = !editable || item.status === 'invalid';
                    check.setAttribute('aria-label', 'Apply row ' + item.line);
                    cell(tr, check);

                    cell(tr, String(item.line), 'imp-num');

                    const medCell = cell(tr, null);
                    if (item.medicine_id !== null) {
                        const strong = document.createElement('strong');
                        strong.textContent = item.medicine_name;
                        medCell.appendChild(strong);
                        medCell.appendChild(note('ID ' + item.medicine_id + (item.unit ? ' \u00b7 ' + (/^(pcs|piece)$/i.test(item.unit) ? 'pcs' : item.unit) : '')));
                    } else {
                        medCell.appendChild(note(item.file_name || 'Not matched'));
                    }

                    cell(tr, peso(item.current_unit_price), 'imp-num');

                    if (editable) {
                        const priceInput = document.createElement('input');
                        priceInput.type = 'number';
                        priceInput.min = '0.01';
                        priceInput.step = '0.01';
                        priceInput.className = 'f-price';
                        priceInput.value = item.new_unit_price !== null ? item.new_unit_price : '';
                        cell(tr, priceInput);
                    } else {
                        cell(tr, '\u2014', 'imp-num');
                    }

                    const sellingCell = cell(tr, null, 'imp-num f-selling');
                    sellingCell.textContent = peso(item.new_selling_price);

                    const statusCell = cell(tr, null);
                    const badge = document.createElement('span');
                    badge.className = 'status-pill ' + (item.status === 'valid' ? 'mpu-status-priced' : (item.status === 'unchanged' ? 'mpu-status-unpriced' : 'status-expired'));
                    badge.textContent = item.status === 'valid' ? 'Ready' : (item.status === 'unchanged' ? 'No change' : 'Invalid');
                    statusCell.appendChild(badge);
                    if (item.note) statusCell.appendChild(note(item.note));

                    gridBody.appendChild(tr);
                });
            }

            // Recompute the New Selling Price cell live as the New Price input changes (display only — the server always recomputes authoritatively).
            gridBody.addEventListener('input', function(e) {
                if (!e.target.classList.contains('f-price')) return;
                const tr = e.target.closest('tr');
                const sellingCell = tr.querySelector('.f-selling');
                const value = parseFloat(e.target.value);
                sellingCell.textContent = (!isNaN(value) && value > 0) ? peso(Math.round(value * 1.3 * 100) / 100) : '\u2014';
                refreshSummary();
            });

            function chosenRows() {
                const chosen = [];
                let problem = '';
                gridBody.querySelectorAll('tr').forEach(function(tr) {
                    const check = tr.querySelector('.f-include');
                    if (!check || check.disabled || !check.checked) return;
                    const item = items[Number(tr.dataset.index)];
                    const priceInput = tr.querySelector('.f-price');
                    const priceValue = priceInput ? priceInput.value.trim() : '';
                    const parsed = parseFloat(priceValue);
                    if (priceValue === '' || isNaN(parsed) || parsed <= 0) {
                        if (!problem) problem = 'Row ' + item.line + ': enter a New Unit Price above 0, or untick the row.';
                        return;
                    }
                    chosen.push({
                        medicine_id: item.medicine_id,
                        new_unit_price: priceValue
                    });
                });
                return {
                    rows: chosen,
                    problem: problem
                };
            }

            function refreshSummary() {
                const chosen = chosenRows();
                const invalidCount = items.filter(function(i) {
                    return i.status === 'invalid';
                }).length;
                let text = chosen.rows.length + ' of ' + items.length + ' row' + (items.length === 1 ? '' : 's') + ' will be applied.';
                if (invalidCount) text += ' ' + invalidCount + ' invalid row' + (invalidCount === 1 ? '' : 's') + ' will be left out.';
                reviewSummary.textContent = text;
                reviewSummary.className = 'po-review-banner ' + (invalidCount ? 'warning' : 'info');
                applyBtn.disabled = chosen.rows.length === 0;
                reviewError.hidden = true;
            }

            gridBody.addEventListener('change', refreshSummary);
            checkAll.addEventListener('change', function() {
                gridBody.querySelectorAll('.f-include:not(:disabled)').forEach(function(c) {
                    c.checked = checkAll.checked;
                });
                refreshSummary();
            });

            function dzReset() {
                dropzone.classList.remove('is-busy');
                dzTitle.textContent = DZ_TITLE;
                dzMsg.textContent = DZ_HINT;
                dzMsg.classList.remove('is-error');
            }

            function dzError(text) {
                dropzone.classList.remove('is-busy');
                dzTitle.textContent = DZ_TITLE;
                dzMsg.textContent = text;
                dzMsg.classList.add('is-error');
            }

            async function readFile(file) {
                if (!file) return;
                dzMsg.classList.remove('is-error');
                if (!/\.(csv|xlsx|txt)$/i.test(file.name)) {
                    dzError('Please choose a .csv or .xlsx file.');
                    return;
                }
                dropzone.classList.add('is-busy');
                dzTitle.textContent = 'Reading ' + file.name + '\u2026';
                dzMsg.textContent = 'Matching it to the catalog';

                const formData = new FormData();
                formData.append('import_file', file);
                formData.append('csrf_token', csrf);
                formData.append('action', 'parse_upload');
                try {
                    const res = await fetch('medicine-price-update-actions.php', {
                        method: 'POST',
                        body: formData
                    });
                    const result = await res.json();
                    if (!res.ok || !result.success) {
                        throw new Error(result.error || 'Could not read that file.');
                    }
                    items = result.items;
                    reviewModal.querySelector('#reviewModalTitle').textContent = 'Price Update Review \u2014 ' + file.name;
                    checkAll.checked = true;
                    renderRows();
                    refreshSummary();
                    dzReset();
                    fileInput.value = '';
                    closeModal(uploadModal);
                    openModal(reviewModal);
                } catch (err) {
                    dzError(err.message || 'Could not read that file.');
                    fileInput.value = '';
                }
            }

            ['dragenter', 'dragover'].forEach(function(evt) {
                dropzone.addEventListener(evt, function(e) {
                    e.preventDefault();
                    dropzone.classList.add('dragover');
                });
            });
            ['dragleave', 'drop'].forEach(function(evt) {
                dropzone.addEventListener(evt, function(e) {
                    e.preventDefault();
                    dropzone.classList.remove('dragover');
                });
            });
            dropzone.addEventListener('drop', function(e) {
                if (e.dataTransfer && e.dataTransfer.files.length) readFile(e.dataTransfer.files[0]);
            });
            fileInput.addEventListener('change', function() {
                if (fileInput.files.length) readFile(fileInput.files[0]);
            });

            applyBtn.addEventListener('click', async function() {
                reviewError.hidden = true;
                const chosen = chosenRows();
                if (chosen.problem) {
                    reviewError.textContent = chosen.problem;
                    reviewError.hidden = false;
                    return;
                }
                if (chosen.rows.length === 0) return;
                if (!window.confirm('Apply price changes to ' + chosen.rows.length + ' medicine(s)? Selling price is recalculated automatically (unit price \u00d7 1.30). This cannot be undone from this screen.')) {
                    return;
                }
                applyBtn.disabled = true;
                try {
                    const res = await fetch('medicine-price-update-actions.php', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json'
                        },
                        body: JSON.stringify({
                            action: 'confirm',
                            csrf_token: csrf,
                            items: chosen.rows
                        })
                    });
                    const result = await res.json();
                    if (!res.ok || !result.success) {
                        throw new Error(result.error || 'Could not apply this price update.');
                    }
                    alert('Updated ' + result.updated + ' medicine price(s). Next scheduled update: ' + result.next_month + '.');
                    window.location.reload();
                } catch (err) {
                    reviewError.textContent = err.message || 'Could not apply this price update.';
                    reviewError.hidden = false;
                    applyBtn.disabled = false;
                }
            });
        })();
    </script>
</body>

</html>
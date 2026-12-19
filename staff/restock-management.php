<?php
// staff/restock-management.php
// Restock Management for inventory-type Staff: two side-by-side panels.
//   Left  - Restock Needs: the medicines that need restocking, in three
//           tabs (Out of Stock / Critical, Fast-Moving, Near Expiry), with
//           a checkbox on the far right and a Select All / Deselect All
//           control. (There used to be an "All" tab listing every
//           medicine; it was removed so staff only request what the
//           reorder logic flags.)
//   Right - New Purchase Request: only the medicines ticked on the left,
//           each with its unit and an editable Requested Qty - one plain
//           number in that unit since 2026-12-06, no boxes box (pre-filled
//           from the existing reorder logic - see restock_defaults.php).
// Ticking, unticking, removing from the right panel and Select All all
// keep the two panels in sync, and a medicine can only ever appear once.
//
// Submitting hands the PR to the Pharmacist (status 'open', shown as
// "Submitted") via restock-actions.php. Inventory is NOT changed here.
//
// Restock Needs does NOT show each medicine's on-hand stock: inventory
// staff work from blind counts and never see system quantities (same rule
// as inventory-count). current_stock is still read above, but only
// server-side; it is never printed. Since 2026-12-06 the notes and the
// pre-filled Requested Qty are blind too (includes/restock_defaults.php,
// $blind = true): no on-hand / minimum / expiring numbers, and quantities
// are the plain reorder or minimum amount, so stock can't be worked out.
//
// PHASE 5: once the Pharmacist has stocked in an approved PR, My Purchase
// Requests shows it as "Received" (purchase_requests.received_at). Its
// status stays 'approved', so Print / Export CSV keep working.
//
// TWO VIEWS (2026-12-06): layout and navigation only - the purchase-request
// logic, the blind-count rules and the database are unchanged.
//   View 1 (default, the sidebar link): restock-management.php
//           My Purchase Requests only, with a "+ New Purchase Request" button.
//   View 2: restock-management.php?view=new
//           Restock Needs + New Purchase Request side by side, a "Back to My
//           Purchase Requests" link and a breadcrumb. &from=warning (the
//           critical-stock pop-up and inventory staff's critical-stock bell
//           notifications) adds a yellow note above the cards.
// Parameters are whitelisted: view only 'new' (anything else = view 1),
// from only 'warning' (and only on view 2). Only the active view's HTML -
// and only the data it needs - is produced. A successful submit returns to
// view 1 on the "With the pharmacist" tab (?pr=pharmacist) with the success
// message; a failed submit stays on view 2 with the selection kept (the
// submit is a fetch, so the page never reloads on an error).

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('inventory');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/restock_defaults.php';
require_once '../includes/pr_units.php';
require_once '../includes/unit_label.php'; // 'PCS' shown as 'pcs' (2026-12-06)
require_once '../includes/stat_icons.php'; // My Purchase Requests panels (2026-10-16)

$staffId = (int) $_SESSION['user_id'];

// Which view (whitelisted - see header comment).
$view = (($_GET['view'] ?? '') === 'new') ? 'new' : 'list';
$fromWarning = $view === 'new' && (($_GET['from'] ?? '') === 'warning');

if ($view === 'new') {
$medicines = [];
$medResult = $conn->query(
    "SELECT im.medicine_id, im.name, im.unit, im.current_stock, im.minimum_stock, im.units_per_box, im.box_label,
            mcp.unit_price
     FROM inventory_medicines im
     LEFT JOIN medicine_current_prices mcp ON mcp.medicine_id = im.medicine_id
     ORDER BY im.name ASC"
);
if ($medResult) {
    while ($row = $medResult->fetch_assoc()) {
        $medicines[] = $row;
    }
}
$defaultQty = restock_default_quantities($conn, $medicines, true); // blind (2026-12-06)

// The same three Restock Needs categories the Pharmacist sees.
$needsByCategory = restock_needs_by_category($conn, $medicines, true); // blind: no numbers in notes or quantities
$medicinesById = [];
foreach ($medicines as $m) {
    $medicinesById[(int) $m['medicine_id']] = $m;
}
// A medicine can be flagged in more than one category; the most severe one
// wins for the pre-filled quantity: critical > fast-moving > near-expiry.
$reasonById = [];
foreach (['critical', 'fast-moving', 'near-expiry'] as $catKey) {
    foreach ($needsByCategory[$catKey] as $entry) {
        $mid = $entry['medicine_id'];
        if (!isset($reasonById[$mid])) {
            $reasonById[$mid] = $entry;
        }
    }
}
$tabDefs = [
    'critical' => 'Out of Stock / Critical',
    'fast-moving' => 'Fast-Moving',
    'near-expiry' => 'Near Expiry',
];
$tabEmpty = [
    'critical' => 'Nothing out of stock or critically low right now.',
    'fast-moving' => 'No fast-movers below their reorder point right now.',
    'near-expiry' => 'No near-expiry batches that would drop stock below minimum.',
];
$tabRows = [];
foreach (['critical', 'fast-moving', 'near-expiry'] as $catKey) {
    $tabRows[$catKey] = [];
    foreach ($needsByCategory[$catKey] as $entry) {
        $tabRows[$catKey][] = ['id' => $entry['medicine_id'], 'note' => $entry['note']];
    }
}
$firstTab = array_key_first($tabDefs); // the tab shown when the page opens
// Distinct medicines flagged across the tabs (one can sit in several).
$flaggedCount = count($reasonById);

// The PR itself is only ever written in Piece or Bottle (see
// includes/pr_units.php) - the medicine's actual catalog unit (Capsule,
// Tablet, Tube...) is folded into the displayed name instead, e.g.
// "Amoxicillin 500mg (Capsule)" with unit "Piece", so nothing is lost.
$jsMedicines = [];
foreach ($medicines as $m) {
    $jsMedicines[(int) $m['medicine_id']] = [
        'name' => pr_display_name_with_form($m['name'], $m['unit']),
        'unit' => unit_label(pr_unit_of_issue($m['unit'])), // shown only ('pcs'); the server sets the saved unit
        'unit_price' => $m['unit_price'] !== null ? (float) $m['unit_price'] : null,
        'qty' => (isset($reasonById[(int) $m['medicine_id']]) && $reasonById[(int) $m['medicine_id']]['suggested_qty'] !== null)
            ? (int) $reasonById[(int) $m['medicine_id']]['suggested_qty']
            : ($defaultQty[(int) $m['medicine_id']] ?? 1),
    ];
    // Suggestions are rounded UP to whole boxes - suppliers deliver boxes.
    // (The form itself is a plain quantity since 2026-12-06 - no boxes box.)
    $perBox = (int) ($m['units_per_box'] ?? 1) > 1 ? (int) $m['units_per_box'] : 0;
    if ($perBox > 0) {
        $jsMedicines[(int) $m['medicine_id']]['qty'] = (int) (ceil(max(1, $jsMedicines[(int) $m['medicine_id']]['qty']) / $perBox) * $perBox);
    }
}
} // end view 'new' data

if ($view === 'list') {
// This staff member's own PRs, read-only. 'open' is what the pharmacist
// side calls an unreviewed PR - to Staff it simply means "Submitted".
//
// TABS (2026-10-16, panel revision): the list is split the same way as the
// pharmacist's Purchase Requests page, from this staff member's side:
//   With the pharmacist  - submitted, not reviewed yet ('open')
//   Waiting for delivery - approved, not received yet
//   Received             - delivered, inspected and confirmed
//   Returned             - sent back with a reason (submit a new one)
//   All
// Panels at the top of the card are the same tabs (?pr=...#my-requests).
// Cancelled requests (from before cancelling was removed) are left out,
// like on the pharmacist's page. No 50-row limit any more.
$myRequests = [];
$reqStmt = $conn->prepare(
    "SELECT pr.pr_id, pr.pr_no, pr.status, pr.created_at, pr.rejection_reason, pr.received_at,
            (SELECT COUNT(*) FROM purchase_request_items pri WHERE pri.pr_id = pr.pr_id) AS item_count
     FROM purchase_requests pr
     WHERE pr.requested_by = ? AND pr.status <> 'cancelled'
     ORDER BY pr.created_at DESC, pr.pr_id DESC"
);
$reqStmt->bind_param('i', $staffId);
$reqStmt->execute();
$reqResult = $reqStmt->get_result();
while ($row = $reqResult->fetch_assoc()) {
    $myRequests[] = $row;
}
$reqStmt->close();

$myTabOf = function (array $r): string {
    if ($r['status'] === 'open') return 'pharmacist';
    if ($r['status'] === 'rejected') return 'returned';
    return $r['received_at'] !== null ? 'received' : 'delivery';
};
$myTabs = [
    'pharmacist' => ['With the pharmacist', 'amber', 'clock'],
    'delivery'   => ['Waiting for delivery', 'blue', 'truck'],
    'received'   => ['Received', 'green', 'check'],
    'returned'   => ['Returned to you', 'red', 'return'],
    'all'        => ['All', 'teal', 'list'],
];
$myCounts = array_fill_keys(array_keys($myTabs), 0);
foreach ($myRequests as $r) {
    $myCounts[$myTabOf($r)]++;
}
$myCounts['all'] = count($myRequests);
$myTab = (string) ($_GET['pr'] ?? '');
if (!isset($myTabs[$myTab])) {
    // Open where something needs the staff member's attention first.
    $myTab = $myCounts['returned'] > 0 ? 'returned' : ($myCounts['pharmacist'] > 0 ? 'pharmacist' : 'all');
}
$myShown = $myTab === 'all' ? $myRequests : array_values(array_filter($myRequests, fn($r) => $myTabOf($r) === $myTab));
$myTabHint = [
    'pharmacist' => 'Submitted and waiting for the Head Pharmacist to review. You can\'t change a request once it is submitted.',
    'delivery'   => 'Approved by the pharmacist. Print or export it for forwarding; the Storage Inspector checks the delivery when it arrives.',
    'received'   => 'Delivered, inspected and confirmed - the stock is in.',
    'returned'   => 'Sent back to you with a reason. Fix what the pharmacist asked and submit a new request.',
    'all'        => 'Every request you submitted, newest first.',
];
} // end view 'list' data

function restock_status_label(string $status): string
{
    $labels = [
        'open' => 'Submitted',
        'approved' => 'Waiting for delivery',
        'rejected' => 'Returned',

    ];
    return $labels[$status] ?? ucfirst($status);
}

$submittedNo = '';
if ($view === 'list' && isset($_GET['submitted']) && preg_match('/^PR-\d{4}-\d{4}$/', (string) $_GET['submitted'])) {
    $submittedNo = (string) $_GET['submitted'];
}

$current_page = 'restock-management';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Restock Management - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/procurement.css">
    <link rel="stylesheet" href="../assets/css/staff-restock.css">
    <style>
        /* My Purchase Requests tabs (2026-10-16) */
        .my-pr-panels {
            margin: 4px 24px 16px;
        }

        .my-pr-tabs {
            display: flex;
            flex-wrap: wrap;
            gap: 4px;
            padding: 0 24px;
            border-bottom: 1px solid var(--border);
        }

        .my-pr-tabs a {
            padding: 11px 14px;
            font-size: 14px;
            font-weight: 600;
            color: var(--text-secondary);
            text-decoration: none;
            border-bottom: 2px solid transparent;
            margin-bottom: -1px;
        }

        .my-pr-tabs a:hover {
            color: var(--text-primary);
        }

        .my-pr-tabs a.active {
            color: var(--teal-dark, var(--gm-primary-700));
            border-bottom-color: var(--teal, var(--gm-primary));
        }

        .my-pr-tabs a span {
            display: inline-block;
            min-width: 22px;
            padding: 1px 7px;
            margin-left: 4px;
            border-radius: 999px;
            background: var(--gm-n-75);
            font-size: 12px;
            font-weight: 700;
            text-align: center;
        }

        .my-pr-tabs a.active span {
            background: var(--gm-primary-50);
            color: var(--gm-primary-700);
        }

        .my-pr-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            margin: 14px 24px 6px;
        }

        .my-pr-bar p {
            margin: 0;
            font-size: 14px; /* was 13px - body text min 14px (WCAG, 2026-12-06) */
            color: var(--text-secondary);
            flex: 1 1 320px;
        }

        .my-pr-bar input {
            height: 38px;
            width: 220px;
            max-width: 100%;
            padding: 0 12px;
            border: 1px solid var(--border);
            border-radius: 10px;
            font: inherit;
            font-size: 14px; /* was 13.5px - body text min 14px (WCAG, 2026-12-06) */
        }

        .my-pr .table-wrap {
            padding: 0 24px 12px;
        }

        .my-pr .empty-state {
            margin: 10px 24px 18px;
        }

        .my-pr .stat-green .stat-icon {
            background: var(--gm-green-50);
            color: var(--gm-green-700);
        }

        .my-badge {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 999px;
            font-size:12px;
            font-weight: 700;
            white-space: nowrap;
        }

        .my-badge-pharmacist {
            background: var(--gm-amber-50);
            color: var(--gm-amber-700);
        }

        .my-badge-delivery {
            background: var(--gm-blue-50);
            color: var(--gm-primary-800);
        }

        .my-badge-received {
            background: var(--gm-green-50);
            color: var(--gm-green-700);
        }

        .my-badge-returned {
            background: var(--gm-red-50);
            color: var(--gm-red-700);
        }

        .my-pr td:first-child,
        .my-pr td:nth-child(3) {
            white-space: nowrap;
        }

        .my-pr-nomatch {
            margin: 10px 0;
            font-size: 13px;
            color: var(--text-muted);
            text-align: center;
        }

        /* Phone: every tab visible as a 2-column grid, no sideways scrolling. */
        @media (max-width: 640px) {
            .my-pr-panels {
                margin: 4px 16px 14px;
                grid-template-columns: 1fr 1fr;
                gap: 10px;
            }

            .my-pr-panels .stat-card {
                padding: 14px;
                gap: 10px;
            }

            .my-pr-panels .stat-icon {
                width: 38px;
                height: 38px;
            }

            .my-pr-tabs {
                display: grid;
                grid-template-columns: 1fr 1fr;
                gap: 6px;
                padding: 10px 16px;
                border-bottom: 0;
            }

            .my-pr-tabs a {
                border: 1px solid var(--border);
                border-radius: 10px;
                margin: 0;
                padding: 9px 10px;
                font-size: 13px;
                text-align: center;
            }

            .my-pr-tabs a.active {
                border-color: var(--teal, var(--gm-primary));
                background: var(--gm-primary-50);
            }

            .my-pr-tabs a:last-child:nth-child(odd) {
                grid-column: 1 / -1;
            }

            .my-pr-bar,
            .my-pr .table-wrap {
                margin-left: 16px;
                margin-right: 16px;
                padding-left: 0;
                padding-right: 0;
            }

            .my-pr-bar input {
                width: 100%;
            }

            /* Rows become small cards, so nothing is cut off at the side. */
            .my-pr .table-wrap {
                overflow: visible;
            }

            .my-pr table,
            .my-pr tbody {
                display: block;
                width: 100%;
            }

            .my-pr thead {
                display: none;
            }

            .my-pr tbody tr {
                display: grid;
                grid-template-columns: 1fr 1fr;
                gap: 6px 12px;
                padding: 12px 0;
                border-bottom: 1px solid var(--border);
            }

            .my-pr tbody tr[hidden] {
                display: none;
            }

            .my-pr tbody td {
                display: block;
                padding: 0;
                border: 0;
            }

            .my-pr tbody td::before {
                content: attr(data-label);
                display: block;
                font-size:12px;
                font-weight: 700;
                letter-spacing: .04em;
                text-transform: uppercase;
                color: var(--text-muted);
                margin-bottom: 2px;
            }

            .my-pr tbody td:last-child {
                grid-column: 1 / -1;
                display: flex;
                gap: 8px;
            }

            .my-pr tbody td:last-child::before {
                content: none;
            }

            .my-pr tbody td:last-child .btn {
                flex: 1;
                text-align: center;
            }

            .my-pr tbody td:last-child:empty {
                display: none;
            }
        }

        /* Two views (2026-12-06) */
        .my-pr .card-header {
            align-items: flex-start;
            gap: 16px;
            flex-wrap: wrap;
        }

        .my-pr .card-header > div {
            flex: 1 1 320px;
            min-width: 0;
        }

        .my-pr .card-header .btn {
            flex-shrink: 0;
            white-space: nowrap;
        }

        .rm-crumb {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 6px;
        }

        .rm-crumb a {
            color: var(--teal-dark, var(--gm-primary-700));
            text-decoration: none;
        }

        .rm-crumb a:hover {
            text-decoration: underline;
        }

        .rm-back {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            margin: 0 0 14px;
            font-size: 14px;
            font-weight: 600;
            color: var(--teal-dark, var(--gm-primary-700));
            text-decoration: none;
        }

        .rm-back:hover {
            text-decoration: underline;
        }

        .rm-banner-warn {
            background: var(--gm-amber-50);
            border: 1px solid var(--gm-amber-200);
            color: var(--gm-amber-700);
        }

        @media (max-width: 640px) {
            .my-pr .card-header .btn {
                width: 100%;
                justify-content: center;
                text-align: center;
            }
        }

        /* This page's two-panel layout benefits from more width than the
           shared 1320px content cap (doctor-dashboard.css) allows — widened
           here only, so other pages using that shared cap are unaffected. */
        .main-content {
            max-width: 1600px;
        }
    </style>
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1>Restock Management</h1>
                    <?php if ($view === 'new'): ?>
                        <nav aria-label="Breadcrumb">
                            <p class="page-subtitle rm-crumb"><a href="restock-management.php">My Purchase Requests</a> <span aria-hidden="true">›</span> <span aria-current="page">New Purchase Request</span></p>
                        </nav>
                    <?php else: ?>
                        <p class="page-subtitle">My Purchase Requests</p>
                    <?php endif; ?>
                </div>
            </header>

            <?php if ($view === 'new'): ?>
            <a class="rm-back" href="restock-management.php"><span aria-hidden="true">←</span> Back to My Purchase Requests</a>

            <?php if ($fromWarning): ?>
                <p class="rm-banner rm-banner-warn" role="status"><span aria-hidden="true">⚠️</span> Opened from the critical-stock warning. Medicines that need restocking are listed below.</p>
            <?php endif; ?>

            <div class="rm-grid">
                <!-- LEFT: Restock Needs -->
                <section class="card rm-panel" id="needsPanel">
                    <div class="rm-panel-head">
                        <div>
                            <h2>Restock Needs</h2>
                            <span class="card-subtitle"><?php echo $flaggedCount; ?> medicine<?php echo $flaggedCount === 1 ? '' : 's'; ?> need restocking</span>
                        </div>
                        <button type="button" class="btn btn-secondary" id="selectAllBtn">Select All</button>
                    </div>
                    <input type="text" data-search-box id="needsSearch" class="rm-search" placeholder="Search medicines..." aria-label="Search medicines">

                    <div class="restock-tabs" role="tablist">
                        <?php foreach ($tabDefs as $tabKey => $tabLabel): ?>
                            <button type="button" class="restock-tab<?php echo $tabKey === $firstTab ? ' is-active' : ''; ?>" data-restock-panel="<?php echo $tabKey; ?>"><span class="rt-long"><?php echo htmlspecialchars($tabLabel); ?></span><span class="rt-short" aria-hidden="true"><?php echo htmlspecialchars(['critical' => 'Critical', 'fast-moving' => 'Fast-moving', 'near-expiry' => 'Near expiry'][$tabKey] ?? $tabLabel); ?></span><span class="count-pill"><?php echo count($tabRows[$tabKey]); ?></span></button>
                        <?php endforeach; ?>
                    </div>

                    <?php foreach ($tabRows as $tabKey => $rows): ?>
                        <div class="restock-list" data-restock-list="<?php echo $tabKey; ?>" <?php echo $tabKey !== $firstTab ? 'hidden' : ''; ?>>
                            <?php if (empty($rows)): ?>
                                <div class="restock-empty"><?php echo htmlspecialchars($tabEmpty[$tabKey]); ?></div>
                            <?php else: ?>
                                <?php foreach ($rows as $r):
                                    $m = $medicinesById[$r['id']];
                                ?>
                                    <label class="restock-row" data-medicine-id="<?php echo (int) $m['medicine_id']; ?>" data-search="<?php echo htmlspecialchars(strtolower($m['name'])); ?>">
                                        <div class="restock-row-info">
                                            <div class="restock-row-name"><?php echo htmlspecialchars($m['name']); ?></div>
                                            <?php if ($r['note'] !== ''): ?>
                                                <div class="restock-row-note"><?php echo htmlspecialchars($r['note']); ?></div>
                                            <?php endif; ?>
                                        </div>
                                        <span class="restock-row-price"><?php echo $m['unit_price'] !== null ? '₱' . number_format((float) $m['unit_price'], 2) . ' est.' : 'No price yet'; ?></span>
                                        <input type="checkbox" class="rm-need-check" aria-label="Select <?php echo htmlspecialchars($m['name']); ?>">
                                        <span class="rm-add-pill" aria-hidden="true"></span>
                                    </label>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    <p class="restock-empty" id="needsNoMatch" hidden>No medicines match your search.</p>
                </section>

                <!-- RIGHT: New Purchase Request -->
                <section class="card rm-panel" id="prPanel">
                    <div class="rm-panel-head">
                        <div>
                            <h2>New Purchase Request</h2>
                            <span class="card-subtitle" id="prCount">0 selected</span>
                        </div>
                    </div>
                    <div class="rm-list" id="prList">
                        <div class="rm-pr-header">
                            <span class="rm-pr-col-name">Medicine</span><span class="rm-pr-col-unit">Unit</span><span class="rm-pr-col-qty">Qty</span><span class="rm-pr-col-money rm-pr-col-uc">Unit Cost</span><span class="rm-pr-col-money rm-pr-col-lc">Est. Cost</span><span class="rm-pr-col-x" aria-hidden="true"></span>
                        </div>
                        <div id="prRows"></div>
                        <p class="rm-empty" id="prEmpty">Nothing selected yet. Tick a medicine on the left to add it here.</p>
                    </div>
                    <p id="prError" class="form-error" role="alert" hidden></p>
                    <div class="rm-submit-bar">
                        <?= csrf_field() ?>
                        <span class="rm-total-cost">Total Estimated Cost: <span id="prTotalCost">₱0.00</span></span>
                        <button type="button" class="btn btn-primary" id="submitPrBtn" disabled>Submit Purchase Request</button>
                    </div>
                </section>
            </div>
            <!-- Phones (2026-12-19, assets/css/phone-ui.css): what's picked and
                 the estimated cost, above the tab bar, until the New Purchase
                 Request card itself is on screen. -->
            <div class="rm-cartbar" id="rmCartBar" hidden>
                <span class="rm-cartbar-ic" aria-hidden="true">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="20" r="1.5"></circle><circle cx="18" cy="20" r="1.5"></circle><path d="M2 3h3l2.7 12.4a2 2 0 0 0 2 1.6h8.6a2 2 0 0 0 2-1.6L22 7H6"></path></svg>
                    <span class="rm-cartbar-n" id="rmCartN">0</span>
                </span>
                <span class="rm-cartbar-txt" aria-live="polite"><b id="rmCartLbl">0 medicines</b><span>Est. <span class="num" id="rmCartTotal">₱0.00</span></span></span>
                <button type="button" class="rm-cartbar-go" id="rmCartGo">Review &amp; send</button>
            </div>
            <?php else: /* view 1: My Purchase Requests */ ?>

            <?php if ($submittedNo !== ''): ?>
                <p class="rm-banner rm-banner-success" role="status"><?php echo htmlspecialchars($submittedNo); ?> was submitted to the Head Pharmacist. Stock levels are unchanged until the delivery is received.</p>
            <?php endif; ?>

            <section class="card my-pr" id="my-requests">
                <div class="card-header">
                    <div>
                        <h2>My Purchase Requests</h2>
                        <span class="card-subtitle">Once submitted, a request is handled by the Head Pharmacist. Approved requests can be printed or exported for manual forwarding.</span>
                    </div>
                    <a class="btn btn-primary" href="restock-management.php?view=new"><span aria-hidden="true">+</span> New Purchase Request</a>
                </div>
                <?php if (!empty($myRequests)): ?>
                    <div class="stats-grid my-pr-panels">
                        <?php foreach (['pharmacist', 'delivery', 'received', 'returned'] as $k): [$lbl, $tone, $icon] = $myTabs[$k]; ?>
                            <?php echo stat_panel('?pr=' . $k . '#my-requests', $tone, $icon, $myCounts[$k], $lbl, $myTab === $k); ?>
                        <?php endforeach; ?>
                    </div>
                    <nav class="my-pr-tabs" aria-label="My purchase requests by status">
                        <?php foreach ($myTabs as $k => [$lbl]): ?>
                            <a href="?pr=<?php echo $k; ?>#my-requests" class="<?php echo $myTab === $k ? 'active' : ''; ?>" <?php echo $myTab === $k ? ' aria-current="page"' : ''; ?>><?php echo htmlspecialchars($lbl); ?> <span><?php echo (int) $myCounts[$k]; ?></span></a>
                        <?php endforeach; ?>
                    </nav>
                    <div class="my-pr-bar">
                        <p><?php echo htmlspecialchars($myTabHint[$myTab]); ?></p>
                        <input type="text" data-search-box id="myPrSearch" placeholder="Search PR no." aria-label="Search my purchase requests">
                    </div>
                <?php endif; ?>
                <?php if (empty($myRequests)): ?>
                    <div class="empty-state">
                        <p>You haven't submitted any purchase requests yet.</p>
                    </div>
                <?php elseif (empty($myShown)): ?>
                    <div class="empty-state">
                        <p>No purchase requests here.</p>
                    </div>
                <?php else: ?>
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>PR No.</th>
                                    <th>Items</th>
                                    <th>Date</th>
                                    <th>Status</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody id="myPrBody">
                                <?php foreach ($myShown as $req): ?>
                                    <tr data-search="<?php echo htmlspecialchars(strtolower($req['pr_no'])); ?>">
                                        <td data-label="PR No."><strong><span class="num"><?php echo htmlspecialchars($req['pr_no']); ?></span></strong></td>
                                        <td data-label="Items"><?php echo (int) $req['item_count']; ?></td>
                                        <td data-label="Date"><span class="num"><?php echo htmlspecialchars(date('M j, Y', strtotime($req['created_at']))); ?></span></td>
                                        <td data-label="Status">
                                            <?php $reqTab = $myTabOf($req); /* badge = the tab it sits in (2026-10-16) */ ?>
                                            <span class="my-badge my-badge-<?php echo $reqTab; ?>"><?php echo htmlspecialchars($myTabs[$reqTab][0]); ?></span>
                                            <?php if ($reqTab === 'received'): ?>
                                                <div class="pr-status-note">Stocked on <?php echo htmlspecialchars(date('M j, Y', strtotime($req['received_at']))); ?></div>
                                            <?php endif; ?>
                                            <?php if ($req['status'] === 'rejected' && !empty($req['rejection_reason'])): ?>
                                                <div class="pr-status-note pr-status-note-warn">Reason: <?php echo htmlspecialchars($req['rejection_reason']); ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($req['status'] === 'approved'): ?>
                                                <a href="../pharmacist/print-purchase-request.php?pr_id=<?php echo (int) $req['pr_id']; ?>" target="_blank" class="btn btn-secondary" style="padding:6px 10px;font-size:12px;">Print</a>
                                                <a href="../pharmacist/export-purchase-request.php?pr_id=<?php echo (int) $req['pr_id']; ?>" class="btn btn-primary" style="padding:6px 10px;font-size:12px;">Export CSV</a>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <p class="my-pr-nomatch" id="myPrNoMatch" hidden>No request matches that PR no.</p>
                    </div>
                <?php endif; ?>
            </section>
            <?php endif; /* end view switch */ ?>
        </main>
    </div>
    <script src="../assets/js/doctor-dashboard.js"></script>
    <?php if ($view === 'list'): ?>
    <script>
        // My Purchase Requests: search the open tab by PR no. (2026-10-16)
        (function() {
            const box = document.getElementById('myPrSearch');
            const body = document.getElementById('myPrBody');
            if (!box || !body) return;
            box.addEventListener('input', function() {
                const q = box.value.trim().toLowerCase();
                let shown = 0;
                body.querySelectorAll('tr').forEach(function(tr) {
                    const on = !q || tr.dataset.search.includes(q);
                    tr.hidden = !on;
                    if (on) shown++;
                });
                document.getElementById('myPrNoMatch').hidden = shown > 0;
            });
        })();
    </script>
    <?php else: /* view 2 scripts */ ?>
    <script>
        (function() {
            const medicines = <?php echo json_encode($jsMedicines); ?>;
            const selected = new Map(); // medicine_id (string) -> qty (string, as typed)

            const needsPanel = document.getElementById('needsPanel');
            const needTabs = Array.from(needsPanel.querySelectorAll('.restock-tab'));
            const needLists = Array.from(needsPanel.querySelectorAll('[data-restock-list]'));
            // A medicine can appear in several tabs (e.g. Out of Stock and
            // Near Expiry), so every row/checkbox for the same medicine is
            // kept in sync.
            const needRows = Array.from(needsPanel.querySelectorAll('.restock-row'));
            const prRows = document.getElementById('prRows');
            const prEmpty = document.getElementById('prEmpty');
            const prCount = document.getElementById('prCount');
            const prError = document.getElementById('prError');
            const submitBtn = document.getElementById('submitPrBtn');
            const selectAllBtn = document.getElementById('selectAllBtn');
            const searchInput = document.getElementById('needsSearch');
            const noMatch = document.getElementById('needsNoMatch');

            function activeList() {
                return needLists.find(function(l) {
                    return !l.hidden;
                });
            }

            // Rows currently shown: in the active tab and not filtered out by search.
            // Used for refreshNoMatch (the "no matches" message is tab-specific).
            function visibleRowsInActiveTab() {
                const list = activeList();
                return needRows.filter(function(r) {
                    return list.contains(r) && !r.hidden;
                });
            }

            // Rows matching the current search across ALL tabs, regardless of
            // which tab is open — this is the scope Select All acts on (spec:
            // "select medicines from all categories at once"), not just
            // whichever tab happens to be showing.
            function allVisibleRows() {
                return needRows.filter(function(r) {
                    return !r.hidden;
                });
            }

            function refreshNoMatch() {
                const list = activeList();
                const hasRows = list.querySelector('.restock-row') !== null;
                noMatch.hidden = !(hasRows && visibleRowsInActiveTab().length === 0);
            }

            // One place that redraws the right panel and every dependent
            // control from `selected`, so the checkboxes, the PR list, the
            // counter and the Select All label can never drift apart.
            // Money in this card: peso sign + thousands commas + 2 decimals
            // (3,335.60); no price -> a dash.
            const pesoFmt = new Intl.NumberFormat('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            function peso(value) {
                return value === null || value === undefined || isNaN(Number(value)) ? '\u2014' : '\u20b1' + pesoFmt.format(Number(value));
            }

            // One grid cell of a PR row: a small label (shown on phones only,
            // where the header row is hidden) + the value.
            function prCell(cls, label, content) {
                const cell = document.createElement('div');
                cell.className = cls;
                const lbl = document.createElement('span');
                lbl.className = 'rm-pr-lbl';
                lbl.setAttribute('aria-hidden', 'true');
                lbl.textContent = label;
                cell.appendChild(lbl);
                cell.appendChild(content);
                return cell;
            }
            function textSpan(text) {
                const s = document.createElement('span');
                s.textContent = text;
                return s;
            }

            // Recomputes the footer total from the line-cost cells already on
            // screen, without rebuilding the rows — called on every qty edit
            // so the total stays live while typing without losing focus.
            function recalcTotal() {
                let total = 0;
                // Each row's line cost is kept as a plain number in data-value,
                // never parsed back out of the formatted text.
                prRows.querySelectorAll('.rm-pr-row .rm-pr-col-lc').forEach(function(cell) {
                    const value = parseFloat(cell.dataset.value);
                    if (!isNaN(value)) total += value;
                });
                document.getElementById('prTotalCost').textContent = peso(total);
                updateCartBar();
            }

            // Phones (2026-12-19): "Add all N" / "Remove all" instead of
            // Select All / Deselect All (same scope: every medicine the search
            // matches, in all tabs), and the cart bar (#rmCartBar). Desktop is
            // unchanged.
            const phoneMq = window.matchMedia('(max-width: 900px)');
            const isPhoneUi = function() {
                return document.documentElement.classList.contains('gm-phone-ui') && phoneMq.matches;
            };
            const cartBar = document.getElementById('rmCartBar');
            const prPanel = document.getElementById('prPanel');
            let prPanelOnScreen = false;

            function updateCartBar() {
                if (!cartBar) return;
                const n = selected.size;
                document.getElementById('rmCartN').textContent = n;
                document.getElementById('rmCartLbl').textContent = n === 1 ? '1 medicine' : n + ' medicines';
                document.getElementById('rmCartTotal').textContent = document.getElementById('prTotalCost').textContent;
                const show = isPhoneUi() && n > 0 && !prPanelOnScreen;
                cartBar.hidden = !show;
                document.body.classList.toggle('rm-cart-on', show);
            }

            if (cartBar && 'IntersectionObserver' in window) {
                new IntersectionObserver(function(entries) {
                    prPanelOnScreen = entries[0].isIntersecting;
                    updateCartBar();
                }, { threshold: 0.15 }).observe(prPanel);
            }
            if (cartBar) {
                document.getElementById('rmCartGo').addEventListener('click', function() {
                    prPanel.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
                });
                phoneMq.addEventListener('change', function() { render(); });
            }

            function render() {
                prRows.innerHTML = '';
                let totalCost = 0;
                selected.forEach(function(qty, id) {
                    const med = medicines[id];
                    const row = document.createElement('div');
                    row.className = 'rm-pr-row' + (med.unit_price === null ? ' rm-noprice' : '');
                    row.dataset.medicineId = id;

                    const name = document.createElement('span');
                    name.className = 'rm-pr-name rm-pr-col-name';
                    name.textContent = med.name;

                    const unit = prCell('rm-pr-col-unit', 'Unit', textSpan(med.unit));

                    const input = document.createElement('input');
                    input.type = 'number';
                    input.min = '1';
                    input.step = '1';
                    input.value = qty;
                    input.placeholder = 'Qty';
                    input.className = 'rm-qty-input';
                    input.setAttribute('aria-label', 'Requested quantity for ' + med.name);

                    const qtyCell = prCell('rm-pr-col-qty', 'Qty', input);

                    const unitCost = prCell('rm-pr-col-money rm-pr-col-uc', 'Unit Cost', textSpan(peso(med.unit_price)));

                    const lineCostValue = textSpan('');
                    const lineCost = prCell('rm-pr-col-money rm-pr-col-lc', 'Est. Cost', lineCostValue);

                    function updateLine() {
                        const qtyNum = parseInt(input.value, 10);
                        const lineTotal = (med.unit_price !== null && !isNaN(qtyNum) && qtyNum > 0) ? Number(med.unit_price) * qtyNum : null;
                        lineCostValue.textContent = peso(lineTotal);
                        lineCost.dataset.value = lineTotal === null ? '' : String(lineTotal);
                        return lineTotal;
                    }

                    input.addEventListener('input', function() {
                        selected.set(id, input.value);
                        updateLine();
                        recalcTotal();
                    });

                    const lineTotal = updateLine();
                    if (lineTotal !== null) totalCost += lineTotal;

                    const remove = document.createElement('button');
                    remove.type = 'button';
                    remove.className = 'rm-remove rm-pr-col-x';
                    remove.title = 'Remove';
                    remove.setAttribute('aria-label', 'Remove ' + med.name);
                    remove.textContent = '\u00d7';
                    remove.addEventListener('click', function() {
                        selected.delete(id);
                        render();
                    });

                    // Plain quantity (2026-12-06): one number in the medicine's own
                    // unit (the Unit column) - no boxes box, no "= N pcs" line.
                    // Cells in --pr-cols order: Unit | Requested Qty | Est. Unit
                    // Cost | Est. Cost | x (name on its own line above).
                    row.append(name, unit, qtyCell, unitCost, lineCost, remove);
                    prRows.appendChild(row);
                });

                document.getElementById('prTotalCost').textContent = peso(totalCost);

                needRows.forEach(function(r) {
                    r.querySelector('.rm-need-check').checked = selected.has(r.dataset.medicineId);
                });

                prEmpty.hidden = selected.size > 0;
                prCount.textContent = selected.size + ' selected';
                submitBtn.disabled = selected.size === 0;

                const vis = allVisibleRows();
                const allVisibleSelected = vis.length > 0 && vis.every(function(r) {
                    return selected.has(r.dataset.medicineId);
                });
                if (isPhoneUi()) {
                    const shownMeds = new Set(vis.map(function(r) { return r.dataset.medicineId; })).size;
                    selectAllBtn.textContent = allVisibleSelected ? 'Remove all' : 'Add all ' + shownMeds;
                    selectAllBtn.classList.toggle('rm-add-all', !allVisibleSelected && shownMeds > 0);
                } else {
                    selectAllBtn.textContent = allVisibleSelected ? 'Deselect All' : 'Select All';
                    selectAllBtn.classList.remove('rm-add-all');
                }
                updateCartBar();
            }

            function select(id) {
                if (!selected.has(id) && medicines[id]) {
                    selected.set(id, String(medicines[id].qty));
                }
            }

            needRows.forEach(function(r) {
                r.querySelector('.rm-need-check').addEventListener('change', function(e) {
                    const id = r.dataset.medicineId;
                    if (e.target.checked) {
                        select(id);
                    } else {
                        selected.delete(id);
                    }
                    render();
                });
            });

            // Select All acts across every tab/category at once (not just the
            // tab currently open), restricted to whatever the search box
            // currently matches — so with no search text it selects every
            // flagged medicine in Out of Stock, Fast-Moving, and Near Expiry
            // together.
            selectAllBtn.addEventListener('click', function() {
                const vis = allVisibleRows();
                const allVisibleSelected = vis.length > 0 && vis.every(function(r) {
                    return selected.has(r.dataset.medicineId);
                });
                vis.forEach(function(r) {
                    if (allVisibleSelected) {
                        selected.delete(r.dataset.medicineId);
                    } else {
                        select(r.dataset.medicineId);
                    }
                });
                render();
            });

            searchInput.addEventListener('input', function() {
                const q = searchInput.value.trim().toLowerCase();
                let shown = 0;
                needRows.forEach(function(r) {
                    const match = q === '' || r.dataset.search.indexOf(q) !== -1;
                    r.hidden = !match;
                    if (match) shown++;
                });
                refreshNoMatch();
                render();
            });

            needTabs.forEach(function(tab) {
                tab.addEventListener('click', function() {
                    needTabs.forEach(function(t) {
                        t.classList.toggle('is-active', t === tab);
                    });
                    needLists.forEach(function(l) {
                        l.hidden = l.dataset.restockList !== tab.dataset.restockPanel;
                    });
                    refreshNoMatch();
                    render();
                });
            });

            submitBtn.addEventListener('click', async function() {
                prError.hidden = true;
                const items = [];
                for (const entry of selected) {
                    const id = entry[0];
                    const qty = parseInt(entry[1], 10);
                    if (!/^\d+$/.test(String(entry[1]).trim()) || qty <= 0) {
                        prError.textContent = 'Enter a whole-number quantity greater than zero for ' + medicines[id].name + '.';
                        prError.hidden = false;
                        return;
                    }
                    items.push({
                        medicine_id: parseInt(id, 10),
                        qty: qty
                    });
                }
                if (items.length === 0) {
                    prError.textContent = 'Select at least one medicine.';
                    prError.hidden = false;
                    return;
                }

                submitBtn.disabled = true;
                try {
                    const res = await fetch('restock-actions.php', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json'
                        },
                        body: JSON.stringify({
                            action: 'submit',
                            csrf_token: document.querySelector('#prPanel [name="csrf_token"]').value,
                            items: items
                        })
                    });
                    const result = await res.json();
                    if (!res.ok || !result.success) {
                        throw new Error(result.error || 'Could not submit this purchase request.');
                    }
                    // Back to view 1 on the "With the pharmacist" tab (2026-12-06).
                    window.location.href = 'restock-management.php?pr=pharmacist&submitted=' + encodeURIComponent(result.pr_no) + '#my-requests';
                } catch (err) {
                    prError.textContent = err.message || 'Could not submit this purchase request.';
                    prError.hidden = false;
                    submitBtn.disabled = false;
                }
            });

            render();
        })();
    </script>
    <?php endif; ?>
</body>

</html>
<?php
// pharmacist/purchase-requests.php
//
// Head Pharmacist review of Purchase Requests. Staff (inventory) submit
// them from Restock Management; the pharmacist can View, Modify (while
// it is still 'open', shown as "Submitted"), then Approve or Reject.
// Approving locks the PR: no further edits by anyone, and it can be
// printed or exported as CSV. GabayMed does not send it anywhere -
// the printed/CSV PR is forwarded manually, outside the system - and
// stock only changes later, at Receiving.
//
// PHASE 5 (2026-09): Receiving now happens against the approved PR
// itself. An approved PR that hasn't been received (and isn't already on
// a Purchase Order) gets a "Receive Stock" button that opens the
// "From Approved PR" tab on record-stock-batch.php; once stocked in, the
// row shows "Received {date}" and links to the read-only record. The
// status stays 'approved' on purpose so received PRs remain printable and
// exportable - "received" is purchase_requests.received_at IS NOT NULL.
//
// PHASE 5b (2026-09): the pharmacist no longer creates purchase requests
// here. There is no "New Purchase Request" button, no "Import from file"
// and no Restock Needs panel - requests come from the inventory staff's
// Restock Management page. What is left is review: View / Print, Modify
// (rows can still be added, changed or removed on a request that is
// still 'open'), Approve, Return, Cancel, and Receive Stock. The Modify
// form is the same item grid the old create form used.
//
// UPDATED 2026-09-23 (one-line item rows): Strength now sits in the row
// itself, right after the medicine name (the name box is a little
// shorter to make room), for the row being added and for every item
// already in the request alike. The expand/collapse chevron and the
// hidden detail panel under each row are gone - with Notes removed,
// Strength was the only thing in it. Each row is now:
//   Medicine name | Strength | Unit | Qty | remove
//
// UPDATED 2026-09-23 (item Notes removed): each item row's expanded
// detail now holds only Strength - the per-item Notes box is gone from the
// Modify form. The request-level Notes field at the top is unchanged. An
// item that already had notes (e.g. typed by staff when submitting) keeps
// them: the value rides along on the row unseen and is sent back on save,
// so modifying a request never wipes them. New items save with no notes.
//
// UPDATED 2026-09-23 (duplicates + save notice): a medicine that is
// already in the request can't be added a second time - the existing row
// is highlighted and a warning notification says to change its quantity
// instead. Same check runs on Save Changes for a finished-but-not-added
// row. After a successful save the page reloads (as before) and shows
// "<PR No.> was successfully modified." at the top right; the message is
// carried across that reload in sessionStorage.
//
// UPDATED 2026-09-23 (Add Item flow): "+ Add Item" now opens the new
// medicine's row at the TOP of the list, right under the button, instead
// of at the bottom. Only one new row can be open at a time: while it is
// empty or incomplete (no medicine name, or no valid quantity), clicking
// "+ Add Item" again doesn't add a second blank row - it points at the
// missing field instead. Once the row is complete, clicking "+ Add Item"
// (or pressing Enter in the row) adds it: the row collapses into the list
// and a "successfully added" notification shows at the top right. This is
// client-side only - nothing is saved until "Save Changes", exactly as
// before - and the save still sends the request's original items first,
// then the new ones in the order they were added, so the printed PR keeps
// its order even though the screen shows the newest addition on top.
//
// FIXED 2026-09-23: the Cancel button was missing from the Pending rows
// even though purchase-request-actions.php still exposes the 'cancel'
// action, so there was no way to close a request that should never have
// been raised. Restored, with a confirmation modal. Return and Cancel do
// different jobs on purpose: Return sends the PR back to staff with a
// reason so they can submit a corrected one, Cancel closes it outright.
//
// FIXED 2026-09-21: restored from an uploaded copy of the live file
// after this session's working copy was found to be missing the entire
// "Restock Needs" panel below (root cause not conclusively identified -
// see chat history). This version is the uploaded live file, with only
// the return workflow changes applied on top (the Reopen button and
// removing the stale "Convert to PO" link) - nothing else was touched.
// 2026-10-18: the Provincial Capitol columns were dropped
// (064_remove_capitol.sql) and are no longer selected.

require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/pr_units.php';
require_once 'includes/pr_status_helpers.php';
require_once '../includes/stat_icons.php';

$pharmacistId = (int) $_SESSION['user_id'];

// Catalog lookup for the medicine-name datalist + auto-fill on the client.
// CATEGORY RETIRED: the equipment/supplies exclusion here was based on
// medicine_names.category; the pharmacy only manages medicine stock (no
// equipment/supplies in the real inventory), so that column and this
// filter were both removed — see the migration dropping
// medicine_categories / medicine_names.category.
$catalog = [];
$catalogResult = $conn->query(
    "SELECT im.medicine_id, im.name, mn.name AS generic_name, im.strength, im.unit, im.units_per_box, im.box_label,
            im.current_stock, im.minimum_stock
     FROM inventory_medicines im
     JOIN medicine_names mn ON mn.generic_id = im.generic_id
     ORDER BY im.name ASC"
);
if ($catalogResult) {
    while ($row = $catalogResult->fetch_assoc()) {
        $catalog[] = [
            'id' => (int) $row['medicine_id'],
            'name' => $row['name'],
            // generic_name here is medicine_names.name (e.g. "Amoxicillin") -
            // deliberately NOT the same as 'name' above (im.name, e.g.
            // "Amoxicillin 500mg").
            'generic_name' => $row['generic_name'],
            'strength' => $row['strength'],
            // 'unit' is the catalog dispensing form (Tablet, Capsule...);
            // 'unit_of_issue' is what the PR itself is fixed to (Piece or
            // Bottle - see includes/pr_units.php). Modify can't set the
            // unit at all, so a newly added row always takes this.
            'unit' => $row['unit'],
            'unit_of_issue' => pr_unit_of_issue($row['unit']),
            'units_per_box' => $row['units_per_box'] !== null ? (int) $row['units_per_box'] : null,
            // Requests are made in boxes (2026-10-06, 051): Box / Case / Pack.
            'box_label' => $row['box_label'] ?? 'Box',
            'current_stock' => (int) $row['current_stock'],
            'minimum_stock' => (int) $row['minimum_stock'],
        ];
    }
}

// pr_status_label() lives in includes/pr_status_helpers.php — shared
// with purchase-orders.php's Approved Purchase Requests list.

$requests = [];
$listQuery = $conn->query(
    "SELECT pr.pr_id, pr.pr_no, pr.purpose, pr.status, pr.created_at,
            pr.approved_by_name, pr.approved_at, pr.rejected_at, pr.rejection_reason,
            pr.received_at,
            (SELECT po.po_no FROM purchase_orders po
              WHERE po.pr_id = pr.pr_id AND po.status <> 'cancelled'
              ORDER BY po.po_id DESC LIMIT 1) AS linked_po_no,
            CONCAT(COALESCE(u.first_name,''), ' ', COALESCE(u.last_name,'')) AS requested_by_name,
            (SELECT COUNT(*) FROM purchase_request_items pri WHERE pri.pr_id = pr.pr_id) AS item_count,
            (SELECT SUM(pri.unit_price_estimated * pri.qty_requested) FROM purchase_request_items pri
              WHERE pri.pr_id = pr.pr_id AND pri.unit_price_estimated IS NOT NULL) AS estimated_total
     FROM purchase_requests pr
     LEFT JOIN users u ON u.user_id = pr.requested_by
     ORDER BY pr.created_at DESC, pr.pr_id DESC
     LIMIT 100"
);
if ($listQuery) {
    while ($row = $listQuery->fetch_assoc()) {
        $requests[] = $row;
    }
}

// TABS (2026-10-16, panel revisions): Purchase Requests and Purchase Orders
// are now ONE page. Every request sits in exactly one tab:
//   review    - 'open', waiting for the pharmacist (Modify/Approve/Return -
//               Cancel was removed 2026-10-16)
//   inspector - approved, not received yet: with the Storage Inspector
//   received  - approved and received (received_at set)
//   returned  - 'rejected', sent back to staff with a reason
// Requests cancelled before Cancel was removed are not shown at all
// (2026-10-16) - there is no Cancelled tab, and All leaves them out.
// The panels at the top are the same tabs (clickable, ?tab=). The old
// purchase-orders.php now redirects to ?tab=inspector.
$pr_tab_of = function (array $req): string {
    if ($req['status'] === 'open') return 'review';
    if ($req['status'] === 'rejected') return 'returned';
    return $req['received_at'] !== null ? 'received' : 'inspector';
};
$prTabs = [
    'review'    => ['To review', 'amber', 'clock'],
    'inspector' => ['With the Storage Inspector', 'blue', 'truck'],
    'received'  => ['Received', 'green', 'check'],
    'returned'  => ['Returned to staff', 'red', 'return'],
    'all'       => ['All', 'teal', 'list'],
];
$requests = array_values(array_filter($requests, fn($r) => $r['status'] !== 'cancelled'));
$prCounts = array_fill_keys(array_keys($prTabs), 0);
foreach ($requests as $req) {
    $prCounts[$pr_tab_of($req)]++;
}
$prCounts['all'] = count($requests);
$tab = (string) ($_GET['tab'] ?? '');
if (!isset($prTabs[$tab])) {
    $tab = $prCounts['review'] > 0 ? 'review' : 'inspector';
}
$tabRequests = $tab === 'all' ? $requests : array_values(array_filter($requests, fn($r) => $pr_tab_of($r) === $tab));
$prTabHint = [
    'review'    => 'Submitted by inventory staff and waiting for you. Modify, approve or return to staff. Most recent first.',
    'inspector' => 'Approved by you. The Storage Inspector checks the delivery when it arrives; you confirm it in Incoming Stock.',
    'received'  => 'Delivered, inspected and confirmed - the stock is in. Print or export for records.',
    'returned'  => 'Sent back to staff with a reason - done from your side; they submit a corrected request.',
    'all'       => 'Every purchase request, most recent first.',
];

// Pre-load purpose/notes/items for PRs the pharmacist can still Modify
// (status 'open'), so the Modify button can fill the form without an
// extra round-trip.
$openPrData = [];
$openPrIds = [];
foreach ($requests as $req) {
    if ($req['status'] === 'open') {
        $openPrIds[] = (int) $req['pr_id'];
    }
}
if (!empty($openPrIds)) {
    $idList = implode(',', $openPrIds);
    $hdrRes = $conn->query("SELECT pr_id, purpose, notes FROM purchase_requests WHERE pr_id IN ($idList)");
    if ($hdrRes) {
        while ($h = $hdrRes->fetch_assoc()) {
            $openPrData[(int) $h['pr_id']] = ['purpose' => $h['purpose'] ?? '', 'notes' => $h['notes'] ?? '', 'items' => []];
        }
    }
    $itemRes = $conn->query(
        "SELECT pr_id, medicine_id, generic_name, brand, strength, unit, units_per_box, qty_requested,
                unit_price_estimated, notes
         FROM purchase_request_items WHERE pr_id IN ($idList) ORDER BY pri_id ASC"
    );
    if ($itemRes) {
        while ($it = $itemRes->fetch_assoc()) {
            $openPrData[(int) $it['pr_id']]['items'][] = $it;
        }
    }
}

$current_page = 'purchase-requests';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Purchase Requests - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/pharmacist-dashboard.css">
    <link rel="stylesheet" href="../assets/css/inventory-count.css">
    <link rel="stylesheet" href="../assets/css/procurement.css">
    <style>
        .main-content {
            padding: 28px 30px 32px;
        }


        /* One-line item rows: Medicine | Strength | Unit | Qty | remove.
           No expandable detail panel (Notes removed, Strength moved inline).
           Funding source is not a field - every PR line is Purchase Order,
           set by purchase-request-actions.php. Page-local, so the staff
           Restock Management form (same procurement.css) is unaffected. */
        #prForm .po-item-row-head .f-name {
            flex: 1 1 auto;
        }

        /* Most strengths are 4-10 characters ("500mg", "40mg/ml"); this
           fits ~16, and a longer one scrolls inside the box (full value on
           hover). */
        #prForm .po-item-row-head .f-strength {
            flex: none;
            width: 140px;
            border: 1px solid var(--border);
            border-radius: 7px;
            padding: 7px 9px;
            font: inherit;
            font-size: 12.5px;
        }

        /* The medicine currently being added (always the top row, right
           under "+ Add Item"). Kept page-local so the staff Restock
           Management form, which shares procurement.css, is unaffected. */
        #prForm .po-item-row.po-item-row-draft {
            background: var(--teal-light, #e6f6f5);
        }

        #prForm .po-item-row input.po-field-missing {
            border-color: var(--red, #ef4444);
            box-shadow: 0 0 0 2px rgba(239, 68, 68, 0.15);
        }

        /* The row a duplicate points at - briefly highlighted. */
        #prForm .po-item-row.po-item-row-dup {
            background: var(--amber-light, #fef3e0);
            transition: background 0.3s ease;
        }

        #prForm .po-draft-hint {
            margin: 0;
            padding: 0 12px 10px 12px;
            font-size: 12px;
            color: var(--red-text, #c62828);
        }

        /* Tabs (2026-10-16): panels + one tab bar instead of separate
           Pending / Returned cards and a separate Purchase Orders page. */
        .pr-panels {
            margin-bottom: 20px;
        }

        .pr-tabs-card {
            padding: 0 0 6px;
        }

        .pr-tabs {
            padding: 0 18px;
        }

        .pr-tabs .tab-btn {
            padding: 14px 16px;
        }

        .pr-tab-count {
            display: inline-block;
            min-width: 22px;
            padding: 1px 7px;
            margin-left: 4px;
            border-radius: 999px;
            background: var(--bg, #f1f5f6);
            font-size: 12px;
            font-weight: 700;
            color: var(--text-secondary);
            text-align: center;
        }

        .pr-tabs .tab-btn.active .pr-tab-count {
            background: var(--teal-light, #e6f6f5);
            color: var(--teal-dark, #0f766e);
        }

        .pr-tab-hint {
            margin: 14px 24px 4px;
            font-size: 13px;
            color: var(--text-secondary);
        }

        .pr-tabs-card .table-wrap {
            padding: 0 24px 12px;
        }

        .pr-tabs-card .po-empty {
            margin: 10px 24px 18px;
        }

        .pr-actions {
            white-space: nowrap;
        }

        .pr-actions .btn {
            padding: 6px 10px;
            font-size: 12px;
            margin: 2px 0;
        }

        .stat-gray .stat-icon {
            background: #eef2f2;
            color: #5b6b6b;
        }

        @media (max-width: 900px) {
            .pr-tabs {
                overflow-x: auto;
                flex-wrap: nowrap;
            }

            .pr-tabs .tab-btn {
                white-space: nowrap;
            }
        }

        /* Phone (2026-10-16): every tab visible as a 2-column grid, no sideways scrolling. */
        @media (max-width: 640px) {
            .pr-tabs {
                display: grid;
                grid-template-columns: 1fr 1fr;
                gap: 6px;
                padding: 10px 16px;
                overflow: visible;
                border-bottom: 0;
            }

            .pr-tabs .tab-btn {
                white-space: normal;
                border: 1px solid var(--border);
                border-radius: 10px;
                padding: 9px 10px;
                text-align: center;
                font-size: 13px;
            }

            .pr-tabs .tab-btn.active {
                border-color: var(--teal, #14b8a6);
                background: #e6f6f5;
            }

            .pr-tabs .tab-btn:last-child:nth-child(odd) {
                grid-column: 1 / -1;
            }
        }

        /* Warning variant of the shared .scan-toast (pharmacist-dashboard.css). */
        .scan-toast.scan-toast-warn {
            border-left-color: var(--amber, #f59e0b);
        }
    </style>
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header po-page-header">
                <div>

                    <h1>Purchase Requests</h1>
                    <p class="page-subtitle">Requests from inventory staff, from review to delivery. Stock only changes once the Storage Inspector's delivery is confirmed in Incoming Stock.</p>
                </div>
            </header>

            <section class="card" id="createPrCard" hidden>
                <div class="card-header">
                    <div>
                        <h2 id="createPrTitle">Modify Purchase Request</h2>
                        <span class="card-subtitle">Add, change or remove items. A request can only be modified until it is approved.</span>
                    </div>
                </div>
                <div style="padding: 18px 20px;">
                    <form id="prForm">
                        <?= csrf_field() ?>
                        <div class="po-field-row">
                            <div class="po-field" style="grid-column: span 2;">
                                <label for="prPurpose">Purpose (Optional)</label>
                                <input id="prPurpose" name="purpose" maxlength="255" placeholder="e.g. Monthly restock - antibiotics">
                            </div>
                            <div class="po-field">
                                <label for="prNotes">Notes (Optional)</label>
                                <input id="prNotes" name="notes" maxlength="255">
                            </div>
                        </div>

                        <button type="button" class="btn btn-secondary" id="addRowBtn">+ Add Item</button>
                        <!-- New medicines open at the TOP of this list, directly under
                             "+ Add Item" (see addDraftRow() in the script below). -->

                        <div class="po-item-rows" id="itemGridBody"></div>
                        <p id="gridEmptyMsg" class="po-empty">No items yet. Click "+ Add Item".</p>

                        <p id="prError" class="form-error" role="alert" hidden></p>
                        <div class="modal-actions rsb-actions-bar" style="margin-top:16px;">
                            <span class="rsb-required-note">Only a medicine name and quantity are required here. Unit can be left blank for now.</span>
                            <div class="rsb-actions-buttons">
                                <button type="button" class="btn btn-secondary" id="cancelPrBtn">Cancel</button>
                                <button type="submit" class="btn btn-primary">Save Changes</button>
                            </div>
                        </div>
                    </form>
                </div>
            </section>

            <div id="allPrSection">
                <section class="stats-grid pr-panels">
                    <?php foreach (['review', 'inspector', 'received', 'returned'] as $k): [$lbl, $tone, $icon] = $prTabs[$k]; ?>
                        <?php echo stat_panel('?tab=' . $k, $tone, $icon, $prCounts[$k], $lbl, $tab === $k); ?>
                    <?php endforeach; ?>
                </section>

                <section class="card pr-tabs-card">
                    <nav class="tabs-nav pr-tabs" aria-label="Purchase request status">
                        <?php foreach ($prTabs as $k => [$lbl]): ?>
                            <a class="tab-btn<?php echo $tab === $k ? ' active' : ''; ?>" href="?tab=<?php echo $k; ?>" <?php echo $tab === $k ? ' aria-current="page"' : ''; ?>><?php echo htmlspecialchars($lbl); ?> <span class="pr-tab-count"><?php echo (int) $prCounts[$k]; ?></span></a>
                        <?php endforeach; ?>
                    </nav>
                    <p class="pr-tab-hint"><?php echo htmlspecialchars($prTabHint[$tab]); ?></p>

                    <?php if (empty($tabRequests)): ?>
                        <div class="po-empty">No purchase requests here.</div>
                    <?php else: ?>
                        <div class="table-wrap">
                            <div class="list-search">
                                <input type="search" data-list-search="#prTable" placeholder="Search PR number, purpose, requester or date..." aria-label="Search PR number, purpose, requester or date">
                            </div>
                            <table class="data-table" id="prTable">
                                <thead>
                                    <tr>
                                        <th>PR No.</th>
                                        <th>Purpose</th>
                                        <th>Items</th>
                                        <th>Est. Total</th>
                                        <th data-filter="All Requesters">Requested By</th>
                                        <th data-filter-date>Date</th>
                                        <th<?php echo $tab === 'all' ? ' data-filter="All Statuses"' : ''; ?>>Status</th>
                                            <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($tabRequests as $req): $rt = $pr_tab_of($req); ?>
                                        <tr>
                                            <td><b><?php echo htmlspecialchars($req['pr_no']); ?></b></td>
                                            <td><?php echo htmlspecialchars($req['purpose'] ?: '—'); ?></td>
                                            <td><?php echo (int) $req['item_count']; ?></td>
                                            <td><?php echo $req['estimated_total'] !== null ? '₱' . number_format((float) $req['estimated_total'], 2) : '—'; ?></td>
                                            <td><?php echo htmlspecialchars(trim($req['requested_by_name']) ?: 'Unknown'); ?></td>
                                            <td><?php echo htmlspecialchars(date('M j, Y', strtotime($req['created_at']))); ?></td>
                                            <td>
                                                <?php if ($rt === 'received'): ?>
                                                    <span class="po-status-badge received">Received</span>
                                                    <div class="pr-status-note">Received <?php echo htmlspecialchars(date('M j, Y', strtotime($req['received_at']))); ?></div>
                                                <?php elseif ($rt === 'inspector'): ?>
                                                    <span class="po-status-badge approved">Approved</span>
                                                    <div class="pr-status-note"><?php echo !empty($req['linked_po_no']) ? 'On ' . htmlspecialchars($req['linked_po_no']) : 'With the Storage Inspector'; ?></div>
                                                <?php else: ?>
                                                    <span class="po-status-badge <?php echo htmlspecialchars($req['status']); ?>"><?php echo htmlspecialchars(pr_status_label($req['status'])); ?></span>
                                                <?php endif; ?>
                                                <?php if (in_array($rt, ['inspector', 'received'], true) && $req['approved_by_name']): ?>
                                                    <div class="pr-status-note">Approved by <?php echo htmlspecialchars($req['approved_by_name']); ?><?php echo $req['approved_at'] ? ', ' . htmlspecialchars(date('M j, Y', strtotime($req['approved_at']))) : ''; ?></div>
                                                <?php endif; ?>
                                                <?php if ($rt === 'returned' && $req['rejection_reason']): ?>
                                                    <div class="pr-status-note pr-status-note-warn">Reason: <?php echo htmlspecialchars($req['rejection_reason']); ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td class="pr-actions">
                                                <?php if ($rt === 'review'): ?>
                                                    <button type="button" class="btn btn-secondary modify-pr-btn" data-pr-id="<?php echo (int) $req['pr_id']; ?>" data-pr-no="<?php echo htmlspecialchars($req['pr_no']); ?>">Modify</button>
                                                    <button type="button" class="btn btn-primary approve-pr-btn" data-pr-id="<?php echo (int) $req['pr_id']; ?>">Approve</button>
                                                    <button type="button" class="btn btn-secondary reject-pr-btn" data-pr-id="<?php echo (int) $req['pr_id']; ?>">Return</button>
                                                <?php else: ?>
                                                    <a href="print-purchase-request.php?pr_id=<?php echo (int) $req['pr_id']; ?>" target="_blank" class="btn btn-secondary"><?php echo in_array($rt, ['inspector', 'received'], true) ? 'Print' : 'View'; ?></a>
                                                    <?php if (in_array($rt, ['inspector', 'received'], true)): ?>
                                                        <a href="export-purchase-request.php?pr_id=<?php echo (int) $req['pr_id']; ?>" class="btn btn-primary">Export CSV</a>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>
            </div>
        </main>
    </div>

    <!-- Approve modal -->
    <div class="modal-backdrop" id="approvePrModal" aria-hidden="true">
        <div class="modal-box dr-modal-box" role="dialog" aria-modal="true" aria-labelledby="approvePrModalTitle">
            <div class="dr-modal-header">
                <h3 id="approvePrModalTitle">Approve Purchase Request</h3>
                <button type="button" class="dr-modal-close" data-close-modal="approvePrModal" aria-label="Close">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <line x1="18" y1="6" x2="6" y2="18"></line>
                        <line x1="6" y1="6" x2="18" y2="18"></line>
                    </svg>
                </button>
            </div>
            <form id="approvePrForm">
                <div class="dr-modal-body">
                    <p class="resubmit-admin-note">Approving locks this request: it can no longer be modified, and it becomes available to print or export as CSV. The approval is recorded under your name.</p>
                    <p id="approvePrError" class="form-error" role="alert" hidden></p>
                </div>
                <div class="dr-modal-actions">
                    <button type="button" class="btn btn-secondary" data-close-modal="approvePrModal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Approve</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Return modal: sends the PR back to the requesting staff with a reason; they submit a fresh PR afterward. -->
    <div class="modal-backdrop" id="rejectPrModal" aria-hidden="true">
        <div class="modal-box dr-modal-box" role="dialog" aria-modal="true" aria-labelledby="rejectPrModalTitle">
            <div class="dr-modal-header">
                <h3 id="rejectPrModalTitle">Return Purchase Request</h3>
                <button type="button" class="dr-modal-close" data-close-modal="rejectPrModal" aria-label="Close">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <line x1="18" y1="6" x2="6" y2="18"></line>
                        <line x1="6" y1="6" x2="18" y2="18"></line>
                    </svg>
                </button>
            </div>
            <form id="rejectPrForm">
                <div class="dr-modal-body">
                    <p class="resubmit-admin-note">This sends the request back to the staff member who submitted it. They'll need to submit a new Purchase Request — this one is closed.</p>
                    <div class="dr-field">
                        <label for="rejectionReason">Reason</label>
                        <textarea id="rejectionReason" rows="3" maxlength="255" required></textarea>
                    </div>
                    <p id="rejectPrError" class="form-error" role="alert" hidden></p>
                </div>
                <div class="dr-modal-actions">
                    <button type="button" class="btn btn-secondary" data-close-modal="rejectPrModal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Return to Staff</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Top-right notifications (shared .scan-toast styles, pharmacist-dashboard.css). -->
    <div id="prToastHost" class="scan-toast-host" aria-live="polite"></div>

    <script src="../assets/js/pack-qty.js"></script>
    <script>
        (function() {
            const catalog = <?php echo json_encode($catalog); ?>;
            const openPrData = <?php echo json_encode($openPrData); ?>;
            let editingPrId = null; // set while the form is editing an existing PR (Modify)
            let editingPrNo = ''; // its PR No., for the "successfully modified" notice

            // Lets a medicine picked from the name suggestions link back to its
            // catalog entry (and pull its strength) - see the name field's
            // change handler in addRow().
            const catalogByName = {};
            catalog.forEach(function(m) {
                catalogByName[m.name.toLowerCase()] = m;
            });

            const createCard = document.getElementById('createPrCard');
            const cancelPrBtn = document.getElementById('cancelPrBtn');
            const allPrSection = document.getElementById('allPrSection');
            const gridBody = document.getElementById('itemGridBody');
            const gridEmptyMsg = document.getElementById('gridEmptyMsg');
            const addRowBtn = document.getElementById('addRowBtn');
            const prForm = document.getElementById('prForm');
            const prError = document.getElementById('prError');

            // Modify: open the item form pre-filled with the PR's saved items;
            // submit calls the 'update' action for that request. The
            // Pending/Returned list is hidden while this is open (restored by
            // cancelPrBtn below, or naturally on the page reload a save
            // triggers).
            function setEditMode(prId) {
                editingPrId = prId;
            }
            document.querySelectorAll('.modify-pr-btn').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const data = openPrData[btn.dataset.prId];
                    if (!data) return;
                    gridBody.innerHTML = '';
                    prForm.reset();
                    prError.hidden = true;
                    setEditMode(parseInt(btn.dataset.prId, 10));
                    editingPrNo = btn.dataset.prNo || '';
                    addedSeq = 0;
                    document.getElementById('prPurpose').value = data.purpose || '';
                    document.getElementById('prNotes').value = data.notes || '';
                    data.items.forEach(function(item) {
                        addRow(item, false);
                    });
                    allPrSection.hidden = true;
                    createCard.hidden = false;
                    createCard.scrollIntoView({
                        behavior: 'smooth',
                        block: 'start'
                    });
                });
            });
            cancelPrBtn.addEventListener('click', function() {
                setEditMode(null);
                addedSeq = 0;
                createCard.hidden = true;
                allPrSection.hidden = false;
                gridBody.innerHTML = '';
                prForm.reset();
                refreshEmptyState();
            });

            // Pulls the strength out of a medicine name, e.g.
            //   "Acetylcysteine 200mg (Powder for oral solution) Sachet" -> "200mg"
            //   "Gentamycin sulfate 40mg/ml, 2ml (Ampule)"               -> "40mg/ml, 2ml"
            // Parenthetical dosage forms are ignored, a trailing "- MRP ..."
            // price note is dropped, and trailing form words ("... 60ml
            // Suspension") are trimmed off. Returns '' when the name has no
            // number-plus-unit (e.g. "Insulin Regular (Humulin R)"). Only
            // ever used to pre-fill an EMPTY Strength box - the pharmacist
            // can always overwrite it. Checked against all 426 medicine names
            // in the catalog: 414 give a strength, the other 12 have none.
            function extractStrength(name) {
                let text = String(name || '').replace(/\s+-\s+MRP\b.*$/i, '').replace(/\([^()]*\)/g, ' ');
                const unitPattern = 'mcg|mg|µg|ug|kg|grams?|g|ml|l|m?\\s?i\\.?u\\.?|lsu|meq|mmol|doses?|%';
                const m = text.match(new RegExp('(?:^|\\s)(\\d[\\d.,/]*\\s?(?:' + unitPattern + ')(?![a-z]).*)$', 'i'));
                if (!m) return '';
                const unitLike = new RegExp('^(?:[\\d.,/]+\\s*)?(?:' + unitPattern + ')', 'i');
                const tokens = m[1].trim().split(/\s+/);
                while (tokens.length > 1) {
                    const last = tokens[tokens.length - 1];
                    if (/\d/.test(last) || unitLike.test(last) || /^[\/+,.-]+$/.test(last)) break;
                    tokens.pop();
                }
                return tokens.join(' ').replace(/[\s,]+$/, '').slice(0, 50);
            }

            // Keeps the medicine name and the Strength box from repeating each
            // other. Strength is filled from the name (only while the box is
            // empty or still holds an earlier auto-fill - never over a value
            // typed by hand or taken from the catalog), and whatever strength
            // the box then holds is TAKEN OUT of the name:
            //   name "Aluminum hydroxide/Magnesium hydroxide 200/100mg/5ml, 120ml (Suspension)"
            //   -> name "Aluminum hydroxide/Magnesium hydroxide (Suspension)"
            //      strength "200/100mg/5ml, 120ml"
            // Left alone: a strength that sits inside brackets (the catalog's
            // "Insulin Regular (Humulin R)" has strength "Humulin R"), and any
            // case where removing it would empty the name.
            function splitStrengthFromName(row) {
                const nameBox = row.querySelector('.f-name');
                const box = row.querySelector('.f-strength');
                if (box.value.trim() === '' || box.value === box.dataset.auto) {
                    const guess = extractStrength(nameBox.value);
                    // FIXED 2026-09-23: once the strength has been moved out
                    // of the name, the name no longer contains it, so a
                    // second pass (the name box's change event fires again
                    // on blur) used to "re-guess" an empty strength and wipe
                    // the box. An empty guess never clears an auto-filled
                    // value now.
                    if (guess !== '' || box.value.trim() === '') {
                        box.value = guess;
                        box.dataset.auto = guess;
                    }
                }
                const strength = box.value.trim();
                if (strength === '') return;

                // Tolerant of extra spaces between the strength's words.
                const pattern = strength.split(/\s+/).map(function(t) {
                    return t.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
                }).join('\\s+');
                const name = nameBox.value;
                let last = null;
                const re = new RegExp(pattern, 'gi');
                let hit;
                while ((hit = re.exec(name)) !== null) {
                    last = hit;
                    if (hit[0].length === 0) re.lastIndex++;
                }
                if (!last) return;
                const before = name.slice(0, last.index);
                if ((before.match(/\(/g) || []).length !== (before.match(/\)/g) || []).length) return; // inside brackets
                const cleaned = (before + ' ' + name.slice(last.index + last[0].length))
                    .replace(/\s+/g, ' ')
                    .replace(/\s+([,;])/g, '$1')
                    .trim();
                if (cleaned !== '') nameBox.value = cleaned;
            }

            function escapeHtml(str) {
                const div = document.createElement('div');
                div.textContent = str == null ? '' : String(str);
                return div.innerHTML;
            }

            const trashSvg = '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>';

            // Request in boxes (2026-10-06, assets/js/pack-qty.js): for a
            // medicine with a box size, the Qty field gets a linked Boxes box -
            // type 6 boxes and Qty shows 600, or type 600 and Boxes shows 6; a
            // quantity that isn't whole boxes offers "Round up". What's saved is
            // still Qty in pieces. Swapped when the row's medicine changes.
            function attachBoxes(row, match) {
                if (!window.GabayPack) return;
                const head = row.querySelector('.po-item-row-head');
                const qty = row.querySelector('.f-qty');
                const old = head.querySelector('.pq');
                if (old) {
                    head.insertBefore(qty, old);
                    old.remove();
                    delete head.dataset.pq;
                }
                if (match && match.units_per_box > 1) {
                    window.GabayPack.linked(head, qty, {
                        box: match.units_per_box,
                        strip: 0,
                        boxLabel: match.box_label || 'Box',
                        stripLabel: 'Strip',
                        unit: match.unit_of_issue || match.unit
                    });
                }
            }

            // Every row - one being added or one already in the request - is a
            // single line: Medicine | Strength | Unit | Qty | remove.
            function addRow(data, atTop) {
                data = data || {};
                const row = document.createElement('div');
                row.className = 'po-item-row';
                row.innerHTML = `
                    <div class="po-item-row-head">
                        <input type="text" class="f-name" list="catalogNames" maxlength="150" placeholder="Medicine (generic name)" aria-label="Medicine" value="${escapeHtml(data.generic_name)}">
                        <input type="text" class="f-strength" maxlength="50" placeholder="Strength" aria-label="Strength" value="${escapeHtml(data.strength)}">
                        <input type="text" class="f-unit" readonly tabindex="-1" aria-label="Unit" value="${escapeHtml(data.unit || '')}">
                        <input type="number" class="f-qty" min="1" step="1" placeholder="Qty" aria-label="Quantity" value="${escapeHtml(data.qty_requested)}">
                        <button type="button" class="po-remove-row" title="Remove row">${trashSvg}</button>
                    </div>
                `;
                row.dataset.medicineId = data.medicine_id || '';
                // Boxes <-> pieces for an item already in the request.
                if (data.medicine_id) {
                    attachBoxes(row, Object.values(catalogByName).find(function(m) {
                        return String(m.id) === String(data.medicine_id);
                    }));
                }
                // No Notes box any more; an existing item's saved notes are
                // kept here and sent back unchanged on save.
                row.dataset.notes = data.notes || '';
                const nameInput = row.querySelector('.f-name');
                splitStrengthFromName(row);
                nameInput.addEventListener('change', function() {
                    const match = catalogByName[nameInput.value.trim().toLowerCase()];
                    if (match) {
                        row.dataset.medicineId = match.id;
                        row.querySelector('.f-strength').value = match.strength || '';
                        // Unit is fixed, not chosen - always the medicine's
                        // Piece/Bottle unit of issue (see includes/pr_units.php).
                        row.querySelector('.f-unit').value = match.unit_of_issue;
                        attachBoxes(row, match);
                    } else {
                        row.dataset.medicineId = '';
                        attachBoxes(row, null);
                    }
                    splitStrengthFromName(row);
                });
                // The Strength box is narrow; show the full value on hover.
                const strengthInput = row.querySelector('.f-strength');
                const syncStrengthTitle = function() {
                    strengthInput.title = strengthInput.value;
                };
                strengthInput.addEventListener('input', syncStrengthTitle);
                nameInput.addEventListener('change', syncStrengthTitle);
                syncStrengthTitle();
                row.querySelector('.po-remove-row').addEventListener('click', function(e) {
                    e.stopPropagation();
                    row.remove();
                    refreshEmptyState();
                });

                // Typing into a field that was flagged as missing clears the flag.
                row.querySelectorAll('.f-name, .f-qty').forEach(function(input) {
                    input.addEventListener('input', function() {
                        input.classList.remove('po-field-missing');
                        if (!row.querySelector('.po-field-missing')) {
                            const hint = row.querySelector('.po-draft-hint');
                            if (hint) hint.remove();
                        }
                    });
                });

                if (atTop) {
                    gridBody.insertBefore(row, gridBody.firstChild);
                } else {
                    gridBody.appendChild(row);
                }
                refreshEmptyState();
                return row;
            }

            // ---- Adding a medicine -----------------------------------
            // One "draft" row at a time, always at the top of the list.
            let addedSeq = 0; // order new medicines were added in (for saving)

            function getDraftRow() {
                return gridBody.querySelector('.po-item-row-draft');
            }

            function rowIsBlank(row) {
                return row.querySelector('.f-name').value.trim() === '' &&
                    row.querySelector('.f-qty').value.trim() === '' &&
                    row.querySelector('.f-strength').value.trim() === '';
            }

            // Same rule the server applies (purchase-request-actions.php):
            // a medicine name and a whole-number quantity of at least 1.
            function missingFields(row) {
                const missing = [];
                const nameInput = row.querySelector('.f-name');
                const qtyInput = row.querySelector('.f-qty');
                const qty = qtyInput.value.trim();
                if (nameInput.value.trim() === '') missing.push(nameInput);
                if (!/^\d+$/.test(qty) || parseInt(qty, 10) < 1) missing.push(qtyInput);
                return missing;
            }

            // Highlights what's missing on the draft and focuses it.
            function flagIncomplete(row, missing) {
                missing.forEach(function(input) {
                    input.classList.add('po-field-missing');
                });
                if (!row.querySelector('.po-draft-hint')) {
                    const hint = document.createElement('p');
                    hint.className = 'po-draft-hint';
                    hint.textContent = 'Enter a medicine name and a quantity (1 or more) before adding another item.';
                    row.querySelector('.po-item-row-head').after(hint);
                }
                missing[0].focus();
            }

            // Turns the complete draft into a normal row of the list.
            function commitDraft(row) {
                row.classList.remove('po-item-row-draft');
                row.dataset.addedSeq = String(++addedSeq);
                const hint = row.querySelector('.po-draft-hint');
                if (hint) hint.remove();
                const name = row.querySelector('.f-name').value.trim();
                showToast(name + ' was successfully added.');
            }

            function addDraftRow() {
                const row = addRow({}, true);
                row.classList.add('po-item-row-draft');
                // Enter inside the draft adds it (and never submits the whole
                // form by accident).
                row.addEventListener('keydown', function(e) {
                    if (e.key !== 'Enter' || !row.classList.contains('po-item-row-draft')) return;
                    e.preventDefault();
                    // Enter on a filled-in name (e.g. right after picking a
                    // suggestion) just moves on to Quantity, no warning yet.
                    const qtyInput = row.querySelector('.f-qty');
                    if (e.target.classList.contains('f-name') && e.target.value.trim() !== '' &&
                        qtyInput.value.trim() === '') {
                        qtyInput.focus();
                        return;
                    }
                    tryCommitDraft();
                });
                row.querySelector('.f-name').focus();
                return row;
            }

            // ---- Duplicate check ------------------------------------
            // Two rows are the same medicine when they point at the same
            // catalog entry, or - for free-typed rows with no catalog match -
            // when both the name and the strength match (ignoring case and
            // extra spaces). Same generic name with a DIFFERENT strength
            // (e.g. Amoxicillin 250mg vs 500mg) is a different medicine.
            function norm(v) {
                return String(v || '').trim().replace(/\s+/g, ' ').toLowerCase();
            }

            function findDuplicate(row) {
                const id = row.dataset.medicineId || '';
                const name = norm(row.querySelector('.f-name').value);
                const strength = norm(row.querySelector('.f-strength').value);
                const others = Array.from(gridBody.querySelectorAll('.po-item-row'));
                for (let i = 0; i < others.length; i++) {
                    const other = others[i];
                    if (other === row) continue;
                    const otherId = other.dataset.medicineId || '';
                    if (id !== '' && otherId !== '') {
                        if (id === otherId) return other;
                        continue; // both linked to the catalog, different entries
                    }
                    if (name !== '' && name === norm(other.querySelector('.f-name').value) &&
                        strength === norm(other.querySelector('.f-strength').value)) {
                        return other;
                    }
                }
                return null;
            }

            function displayName(row) {
                const name = row.querySelector('.f-name').value.trim();
                const strength = row.querySelector('.f-strength').value.trim();
                return strength ? name + ' ' + strength : name;
            }

            // Points at the existing row and warns; the draft stays open.
            function flagDuplicate(draft, existing) {
                existing.classList.add('po-item-row-dup');
                existing.scrollIntoView({
                    behavior: 'smooth',
                    block: 'center'
                });
                setTimeout(function() {
                    existing.classList.remove('po-item-row-dup');
                }, 2500);
                draft.querySelector('.f-name').classList.add('po-field-missing');
                showToast(displayName(draft) + ' is already in this request. Change its quantity instead of adding it again.', true);
            }

            // 'ok' when there is no longer an unfinished draft (none, or it
            // was just added); otherwise 'incomplete' or 'duplicate'.
            function tryCommitDraft() {
                const draft = getDraftRow();
                if (!draft) return 'ok';
                const missing = missingFields(draft);
                if (missing.length) {
                    flagIncomplete(draft, missing);
                    return 'incomplete';
                }
                const existing = findDuplicate(draft);
                if (existing) {
                    flagDuplicate(draft, existing);
                    return 'duplicate';
                }
                commitDraft(draft);
                return 'ok';
            }

            function showToast(message, isWarning) {
                const host = document.getElementById('prToastHost');
                const toast = document.createElement('div');
                toast.className = 'scan-toast' + (isWarning ? ' scan-toast-warn' : '');
                toast.setAttribute('role', 'status');
                toast.textContent = message;
                host.appendChild(toast);
                requestAnimationFrame(function() {
                    toast.classList.add('scan-toast-show');
                });
                setTimeout(function() {
                    toast.classList.remove('scan-toast-show');
                    setTimeout(function() {
                        toast.remove();
                    }, 250);
                }, 2600);
            }

            function refreshEmptyState() {
                gridEmptyMsg.hidden = gridBody.children.length > 0;
            }

            // Flash message left by a successful Save Changes before its reload.
            try {
                const flash = sessionStorage.getItem('prFlash');
                if (flash) {
                    sessionStorage.removeItem('prFlash');
                    showToast(flash);
                }
            } catch (e) {
                /* storage unavailable - nothing to show */
            }

            // "+ Add Item": no draft -> open one at the top. Draft still
            // empty/incomplete -> don't add a second one, point at what's
            // missing. Draft complete -> add it (notification) and open a
            // fresh one at the top.
            addRowBtn.addEventListener('click', function() {
                const result = tryCommitDraft();
                if (result === 'incomplete') {
                    showToast('Finish the medicine you are adding first.', true);
                    return;
                }
                if (result === 'duplicate') return; // its own warning already shown
                addDraftRow();
            });

            prForm.addEventListener('submit', async function(event) {
                event.preventDefault();
                prError.hidden = true;

                // An untouched blank draft is simply ignored; a half-filled
                // one has to be finished (or removed) first; a complete one
                // is saved like any other row.
                const draft = getDraftRow();
                if (draft) {
                    if (rowIsBlank(draft)) {
                        draft.remove();
                        refreshEmptyState();
                    } else {
                        const missing = missingFields(draft);
                        if (missing.length) {
                            flagIncomplete(draft, missing);
                            prError.textContent = 'Finish the medicine you are adding (name and quantity), or remove it, before saving.';
                            prError.hidden = false;
                            return;
                        }
                        const existing = findDuplicate(draft);
                        if (existing) {
                            flagDuplicate(draft, existing);
                            prError.textContent = 'That medicine is already in this request. Change the existing row\'s quantity, or remove the new row, before saving.';
                            prError.hidden = false;
                            return;
                        }
                        draft.classList.remove('po-item-row-draft');
                        draft.dataset.addedSeq = String(++addedSeq);
                    }
                }

                // Saved order: the request's original items first, then new
                // medicines in the order they were added - the screen shows
                // the newest on top, but the printed PR keeps its order.
                const allRows = Array.from(gridBody.querySelectorAll('.po-item-row'));
                const rows = allRows.filter(function(r) {
                    return !r.dataset.addedSeq;
                }).concat(allRows.filter(function(r) {
                    return !!r.dataset.addedSeq;
                }).sort(function(a, b) {
                    return parseInt(a.dataset.addedSeq, 10) - parseInt(b.dataset.addedSeq, 10);
                }));
                if (rows.length === 0) {
                    prError.textContent = 'Add at least one item.';
                    prError.hidden = false;
                    return;
                }
                const items = rows.map(function(row) {
                    return {
                        medicine_id: row.dataset.medicineId || null,
                        generic_name: row.querySelector('.f-name').value.trim(),
                        strength: row.querySelector('.f-strength').value.trim(),
                        unit: row.querySelector('.f-unit').value,
                        qty_requested: row.querySelector('.f-qty').value,
                        notes: row.dataset.notes || '',
                    };
                });

                const submitBtn = prForm.querySelector('button[type="submit"]');
                submitBtn.disabled = true;
                try {
                    const res = await fetch('purchase-request-actions.php', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json'
                        },
                        body: JSON.stringify({
                            action: 'update',
                            pr_id: editingPrId,
                            csrf_token: document.querySelector('#prForm [name="csrf_token"]').value,
                            purpose: document.getElementById('prPurpose').value.trim(),
                            notes: document.getElementById('prNotes').value.trim(),
                            items: items
                        })
                    });
                    const result = await res.json();
                    if (!res.ok || !result.success) {
                        throw new Error(result.error || 'Could not save this purchase request.');
                    }
                    // Shown after the reload (see the flash reader below).
                    try {
                        sessionStorage.setItem('prFlash', (editingPrNo || 'The purchase request') + ' was successfully modified.');
                    } catch (e) {
                        /* storage unavailable - the save still worked */
                    }
                    window.location.reload();
                } catch (err) {
                    prError.textContent = err.message || 'Could not save this purchase request.';
                    prError.hidden = false;
                } finally {
                    submitBtn.disabled = false;
                }
            });

            // --- Approve / Reject modals -----------------------------
            // Same modal shell (.modal-backdrop/.modal-box from
            // pharmacist-dashboard.css) already used elsewhere in this
            // portal.
            const csrfToken = '<?php echo csrf_token(); ?>';

            function wireModal(modalId, onClose) {
                const modal = document.getElementById(modalId);

                function close() {
                    modal.classList.remove('active');
                    document.body.classList.remove('modal-open');
                    if (onClose) onClose();
                }
                modal.querySelectorAll('[data-close-modal="' + modalId + '"]').forEach(function(btn) {
                    btn.addEventListener('click', close);
                });
                modal.addEventListener('click', function(e) {
                    if (e.target === modal) close();
                });
                return modal;
            }

            function openModal(modal) {
                modal.classList.add('active');
                document.body.classList.add('modal-open');
            }

            async function submitPrAction(action, extraFields, errorEl) {
                const res = await fetch('purchase-request-actions.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json'
                    },
                    body: JSON.stringify(Object.assign({
                        action: action,
                        csrf_token: csrfToken
                    }, extraFields))
                });
                const result = await res.json();
                if (!res.ok || !result.success) {
                    throw new Error(result.error || 'Something went wrong. Please try again.');
                }
                window.location.reload();
            }

            let activePrId = null;

            // Approve
            const approveModal = wireModal('approvePrModal');
            const approveForm = document.getElementById('approvePrForm');
            const approvePrError = document.getElementById('approvePrError');
            document.querySelectorAll('.approve-pr-btn').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    activePrId = btn.dataset.prId;
                    approveForm.reset();
                    approvePrError.hidden = true;
                    openModal(approveModal);
                });
            });
            approveForm.addEventListener('submit', async function(event) {
                event.preventDefault();
                approvePrError.hidden = true;
                const submitBtn = approveForm.querySelector('button[type="submit"]');
                submitBtn.disabled = true;
                try {
                    await submitPrAction('approve', {
                        pr_id: activePrId
                    });
                } catch (err) {
                    approvePrError.textContent = err.message;
                    approvePrError.hidden = false;
                    submitBtn.disabled = false;
                }
            });

            // Return (formerly "Log Rejection" — same backend action,
            // relabeled for the staff-facing "return for a new PR" framing).
            // The Pending/Returned list hides while this is open, same as
            // Modify, and comes back when the modal closes any way other
            // than a successful submit (which reloads the page anyway).
            const rejectModal = wireModal('rejectPrModal', function() {
                allPrSection.hidden = false;
            });
            const rejectForm = document.getElementById('rejectPrForm');
            const rejectPrError = document.getElementById('rejectPrError');
            document.querySelectorAll('.reject-pr-btn').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    activePrId = btn.dataset.prId;
                    rejectForm.reset();
                    rejectPrError.hidden = true;
                    allPrSection.hidden = true;
                    openModal(rejectModal);
                });
            });
            rejectForm.addEventListener('submit', async function(event) {
                event.preventDefault();
                rejectPrError.hidden = true;
                const submitBtn = rejectForm.querySelector('button[type="submit"]');
                submitBtn.disabled = true;
                try {
                    await submitPrAction('reject', {
                        pr_id: activePrId,
                        rejection_reason: document.getElementById('rejectionReason').value.trim()
                    });
                } catch (err) {
                    rejectPrError.textContent = err.message;
                    rejectPrError.hidden = false;
                    submitBtn.disabled = false;
                }
            });

            // Cancel was removed from this page (2026-10-16, panel revisions):
            // a request is approved or returned to staff, never cancelled here.
        })();
    </script>
    <datalist id="catalogNames">
        <?php foreach ($catalog as $m): ?>
            <option value="<?php echo htmlspecialchars($m['name']); ?>">
            <?php endforeach; ?>
    </datalist>
    <script src="../assets/js/list-search.js"></script>
</body>

</html>
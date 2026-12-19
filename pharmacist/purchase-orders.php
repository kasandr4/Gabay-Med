<?php
// pharmacist/purchase-orders.php
//
// APPROVED PURCHASE REQUESTS: staff Purchase Requests the pharmacist has
// already approved. Kept off purchase-requests.php (that page is only
// the Pending/Returned working queue) so a decided PR still has
// Print/Receive Stock/Export CSV somewhere reachable.
//
// The Purchase Orders list that used to sit below this was removed at
// Kasandra's request, and the Provincial Capitol portal that created
// those orders was removed on 2026-10-18 (064_remove_capitol.sql).

require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once 'includes/pr_status_helpers.php';

$pharmacistId = (int) $_SESSION['user_id'];

$approvedRequests = [];
$prListQuery = $conn->query(
    "SELECT pr.pr_id, pr.pr_no, pr.purpose, pr.status, pr.created_at,
            pr.approved_by_name, pr.approved_at, pr.received_at,
            (SELECT po.po_no FROM purchase_orders po
              WHERE po.pr_id = pr.pr_id AND po.status <> 'cancelled'
              ORDER BY po.po_id DESC LIMIT 1) AS linked_po_no,
            CONCAT(COALESCE(u.first_name,''), ' ', COALESCE(u.last_name,'')) AS requested_by_name,
            (SELECT COUNT(*) FROM purchase_request_items pri WHERE pri.pr_id = pr.pr_id) AS item_count,
            (SELECT SUM(pri.unit_price_estimated * pri.qty_requested) FROM purchase_request_items pri
              WHERE pri.pr_id = pr.pr_id AND pri.unit_price_estimated IS NOT NULL) AS estimated_total
     FROM purchase_requests pr
     LEFT JOIN users u ON u.user_id = pr.requested_by
     WHERE pr.status = 'approved'
     ORDER BY pr.approved_at DESC, pr.pr_id DESC
     LIMIT 100"
);
if ($prListQuery) {
    while ($row = $prListQuery->fetch_assoc()) {
        $approvedRequests[] = $row;
    }
}

$current_page = 'purchase-orders';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Purchase Orders - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/pharmacist-dashboard.css">
    <link rel="stylesheet" href="../assets/css/inventory-count.css">
    <link rel="stylesheet" href="../assets/css/procurement.css">
    <style>
        .main-content {
            padding: 28px 30px 32px;
        }
    </style>
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header po-page-header">
                <div>
                    <h1>Purchase Orders</h1>
                    <p class="page-subtitle">Approved Purchase Requests, ready to receive, print, or export.</p>
                </div>
            </header>

            <section class="card">
                <div class="card-header">
                    <div>
                        <h2>Approved Purchase Requests</h2>
                        <span class="card-subtitle">Decided by you — ready to receive, print, or export. Most recent first.</span>
                    </div>
                </div>
                <?php if (empty($approvedRequests)): ?>
                    <div class="po-empty">No approved purchase requests yet.</div>
                <?php else: ?>
                    <div class="table-wrap">
                        <div class="list-search">
                            <input type="text" data-search-box data-list-search="#approvedPrTable" placeholder="Search PR number, requester or date..." aria-label="Search PR number, requester or date">
                        </div>
                        <table class="data-table" id="approvedPrTable">
                            <thead>
                                <tr>
                                    <th>PR No.</th>
                                    <th>Purpose</th>
                                    <th>Items</th>
                                    <th>Est. Total</th>
                                    <th data-filter="All Requesters">Requested By</th>
                                    <th data-filter-date>Date</th>
                                    <th data-filter="All Statuses">Status</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($approvedRequests as $req): ?>
                                    <tr>
                                        <td><span class="num"><?php echo htmlspecialchars($req['pr_no']); ?></span></td>
                                        <td><?php echo htmlspecialchars($req['purpose'] ?: '—'); ?></td>
                                        <td><?php echo (int) $req['item_count']; ?></td>
                                        <td><?php echo $req['estimated_total'] !== null ? '₱' . number_format((float) $req['estimated_total'], 2) : '—'; ?></td>
                                        <td><?php echo htmlspecialchars(trim($req['requested_by_name']) ?: 'Unknown'); ?></td>
                                        <td><span class="num"><?php echo htmlspecialchars(date('M j, Y', strtotime($req['created_at']))); ?></span></td>
                                        <td>
                                            <?php $isReceived = $req['status'] === 'approved' && $req['received_at'] !== null; ?>
                                            <span class="po-status-badge <?php echo $isReceived ? 'received' : htmlspecialchars($req['status']); ?>"><?php echo $isReceived ? 'Received' : htmlspecialchars(pr_status_label($req['status'])); ?></span>
                                            <?php if ($isReceived): ?>
                                                <div class="pr-status-note">Received <?php echo htmlspecialchars(date('M j, Y', strtotime($req['received_at']))); ?></div>
                                            <?php endif; ?>
                                            <?php if ($req['approved_by_name']): ?>
                                                <div class="pr-status-note">Approved by <?php echo htmlspecialchars($req['approved_by_name']); ?><?php echo $req['approved_at'] ? ', ' . htmlspecialchars(date('M j, Y', strtotime($req['approved_at']))) : ''; ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <a href="print-purchase-request.php?pr_id=<?php echo (int) $req['pr_id']; ?>" target="_blank" class="btn btn-secondary" style="padding:6px 10px;font-size:12px;">Print</a>
                                            <?php if ($req['status'] === 'approved' && $req['received_at'] === null && empty($req['linked_po_no'])): ?>
                                                <?php /* Deliveries are inspected by the Storage Inspector and confirmed in Receipts to Confirm (2026-10-07). */ ?>
                                                <span class="pr-status-note">With the Storage Inspector</span>
                                            <?php elseif (!empty($req['linked_po_no'])): ?>
                                                <span class="pr-status-note" title="This request already has a Purchase Order — receive it from the Receiving screen instead.">On <?php echo htmlspecialchars($req['linked_po_no']); ?></span>
                                            <?php endif; ?>
                                            <a href="export-purchase-request.php?pr_id=<?php echo (int) $req['pr_id']; ?>" class="btn btn-primary" style="padding:6px 10px;font-size:12px;">Export CSV</a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        </main>
    </div>
    <script src="../assets/js/list-search.js"></script>
</body>

</html>
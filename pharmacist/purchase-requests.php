<?php
// pharmacist/purchase-requests.php
//
// Head Pharmacist review of Purchase Requests. Staff (inventory) submit
// them from Restock Management; the Head Pharmacist can View them, then
// Approve, or Return them to staff with a reason.
//
// UPDATED 2026-12-17 (Modify removed): the Head Pharmacist no longer
// changes a request's items. She approves what the staff submitted or
// returns it with a reason, and the staff send a corrected request. The
// Modify button, its item form and its script are gone from this page, and
// purchase-request-actions.php refuses 'update' (and 'create' /
// 'parse_upload'). The notes below about the Modify form are history.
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
//   review    - 'open', waiting for the pharmacist (Approve/Return -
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
    'review'    => 'Submitted by inventory staff and waiting for you. Approve, or return to staff with a reason. Most recent first.',
    'inspector' => 'Approved by you. The Storage Inspector checks the delivery when it arrives; you confirm it in Incoming Stock.',
    'received'  => 'Delivered, inspected and confirmed - the stock is in. Print or export for records.',
    'returned'  => 'Sent back to staff with a reason - done from your side; they submit a corrected request.',
    'all'       => 'Every purchase request, most recent first.',
];

$current_page = 'purchase-requests';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Purchase Requests - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/pharmacist-dashboard.css">
    <link rel="stylesheet" href="../assets/css/inventory-count.css">
    <link rel="stylesheet" href="../assets/css/procurement.css">
    <style>
        .main-content {
            padding: 28px 30px 32px;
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
            background: var(--bg, var(--gm-n-75));
            font-size: 12px;
            font-weight: 700;
            color: var(--text-secondary);
            text-align: center;
        }

        .pr-tabs .tab-btn.active .pr-tab-count {
            background: var(--teal-light, var(--gm-primary-50));
            color: var(--teal-dark, var(--gm-primary-700));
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
            font-weight: 500;
        }

        .stat-gray .stat-icon {
            background: var(--gm-n-75);
            color: var(--gm-n-700);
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

        /* Phone (2026-10-16): every tab visible, no sideways scrolling. One full-width
           column (2026-12-14) so a long tab name never wraps. */
        @media (max-width: 640px) {
            .pr-tabs {
                display: grid;
                grid-template-columns: minmax(0, 1fr);
                gap: 6px;
                padding: 10px 16px;
                overflow: visible;
                border-bottom: 0;
            }

            .pr-tabs .tab-btn {
                white-space: nowrap;
                border: 1px solid var(--border);
                border-radius: 10px;
                padding: 9px 10px;
                text-align: center;
                font-size: 13px;
            }

            .pr-tabs .tab-btn.active {
                border-color: var(--teal, var(--gm-primary));
                background: var(--gm-primary-50);
            }

            .pr-tabs .tab-btn:last-child:nth-child(odd) {
                grid-column: 1 / -1;
            }
        }

        /* Warning variant of the shared .scan-toast (pharmacist-dashboard.css). */
        .scan-toast.scan-toast-warn {
            border-left-color: var(--amber, var(--gm-amber-400));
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
                                <input type="text" data-search-box data-list-search="#prTable" placeholder="Search PR number, purpose, requester or date..." aria-label="Search PR number, purpose, requester or date">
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
                                            <td><b><span class="num"><?php echo htmlspecialchars($req['pr_no']); ?></span></b></td>
                                            <td><?php echo htmlspecialchars($req['purpose'] ?: '—'); ?></td>
                                            <td><?php echo (int) $req['item_count']; ?></td>
                                            <td><?php echo $req['estimated_total'] !== null ? '₱' . number_format((float) $req['estimated_total'], 2) : '—'; ?></td>
                                            <td><?php echo htmlspecialchars(trim($req['requested_by_name']) ?: 'Unknown'); ?></td>
                                            <td><span class="num"><?php echo htmlspecialchars(date('M j, Y', strtotime($req['created_at']))); ?></span></td>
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

    <script>
        (function() {
            // The Pending/Returned list hides while the Approve or Return pop-up is open.
            const allPrSection = document.getElementById('allPrSection');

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
                    // Mark the box the server named (form-validate.js, 2026-12-12).
                    if (result.fields && window.FormValidate && FormValidate.showErrors) FormValidate.showErrors(result.fields);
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
            // The Pending/Returned list hides while this is open, and comes back when the modal closes any way other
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
    <script src="../assets/js/list-search.js"></script>
</body>

</html>
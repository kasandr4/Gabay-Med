<?php
require_once __DIR__ . '/../../../includes/unit_label.php'; // 'PCS' shown as 'pcs' (2026-12-06)
// admin/includes/records/restock-requests.php
// Restock Requests module (PURCHASE REQUEST LEVEL) for the shared admin
// records engine - CHECKPOINT 6, 2026-09-22.
//
// The procurement half of the plan's Inventory phase. Read-only: inventory
// staff submit PRs from staff/restock-management.php and the pharmacist
// reviews them; nothing is approved or rejected from here.
//
// WHY THERE IS NO PURCHASE ORDER PAGE. The PO step no longer exists in the
// OMCDH workflow: an approved PR is printed and forwarded manually, and
// the stock that comes back is imported through Record Stock Batch, where
// it lands as a medicine_batches row with source 'purchase_order'. The
// purchase_orders table still exists with one legacy row from the old
// two-document flow, so reporting on it would show a number that means
// nothing today. DELIVERIES are therefore reported from the Stock Batches
// page (source = Purchase Order), which is where the real data is.
//
// SCHEMA NOTES:
//   * purchase_requests.status: open | approved | rejected | cancelled.
//     (The Provincial Capitol values 'sent_to_capitol' / 'converted' were
//     removed on 2026-10-18 - 064_remove_capitol.sql.)
//
//   * LABELS ARE NOT DEFINED HERE. pharmacist/includes/pr_status_helpers.php
//     owns the status -> wording mapping the pharmacist portal shows, so
//     this page reuses it rather than keeping a second copy that could
//     drift. What that means on screen:
//       'open'     -> "Pending"  (awaiting the pharmacist's review)
//       'rejected' -> "Returned" (sent back to staff to submit a fresh PR;
//                     the stored enum value is still 'rejected')
//     The staff portal deliberately says "Submitted" rather than "Pending"
//     for the same 'open' status, because it is the requester's own view -
//     that is staff/restock-management.php's own label set and is left
//     alone.
//   * approved_by_name is a free-text name captured on the form, separate
//     from approved_by (a user id) - both are shown when present.
//   * purchase_request_items carries qty_requested and a received side
//     (qty_received / variance) left over from the old PO receiving flow;
//     every row currently has qty_received NULL, so the received columns
//     are NOT reported on here.

require_once __DIR__ . '/../../../pharmacist/includes/pr_status_helpers.php';

// Tones only - every label comes from pr_status_label().
$prStatusPills = [];
foreach (
    [
        'open' => 'amber',
        'approved' => 'green',
        'rejected' => 'blue',
        'cancelled' => 'gray'
    ] as $value => $tone
) {
    $prStatusPills[$value] = [pr_status_label($value), $tone];
}

return [
    'key'      => 'restock-requests',
    'title'    => 'Restock Requests',
    'singular' => 'Restock Request',
    'page'     => 'restock-requests.php',

    'from' => 'purchase_requests pr
               LEFT JOIN users req ON req.user_id = pr.requested_by
               LEFT JOIN users app ON app.user_id = pr.approved_by',
    'base_where' => [],
    'id_column'  => 'pr.pr_id',

    'date_column' => 'pr.created_at',
    'date_label'  => 'Date Created',

    'search' => [
        'cols' => [
            'pr.pr_no',
            'pr.purpose',
            'pr.notes',
            "CONCAT(req.first_name, ' ', req.last_name)",
            'pr.approved_by_name',
            // Find a PR by a medicine on it.
            '(SELECT GROUP_CONCAT(DISTINCT pri.generic_name) FROM purchase_request_items pri WHERE pri.pr_id = pr.pr_id)',
        ],
        'id_column'   => 'pr.pr_id',
        'placeholder' => 'Search PR number, requester, purpose or medicine...',
    ],

    'filters' => [
        'status' => [
            'label'     => 'Status',
            'all_label' => 'All Statuses',
            'type'      => 'select',
            'options'   => [
                'open'      => pr_status_label('open'),
                'approved'  => pr_status_label('approved'),
                'rejected'  => pr_status_label('rejected'),
                'cancelled' => pr_status_label('cancelled'),
            ],
            'where' => fn($v) => ['pr.status = ?', 's', [$v]],
        ],

        'requester' => [
            'label'     => 'Requested By',
            'all_label' => 'All Requesters',
            'type'      => 'select',
            'options_fn' => function (mysqli $conn) {
                $out = [];
                $res = $conn->query(
                    "SELECT DISTINCT u.user_id, u.first_name, u.last_name
                     FROM purchase_requests pr JOIN users u ON u.user_id = pr.requested_by
                     ORDER BY u.last_name, u.first_name"
                );
                while ($r = $res->fetch_assoc()) {
                    $out[(string) $r['user_id']] = $r['first_name'] . ' ' . $r['last_name'];
                }
                return $out;
            },
            'where' => fn($v) => ['pr.requested_by = ?', 'i', [(int) $v]],
        ],

        'medicine' => [
            'label'       => 'Medicine',
            'type'        => 'text',
            'placeholder' => 'Medicine on the request...',
            'where'       => function ($v) {
                $like = '%' . al_like_escape($v) . '%';
                return ['EXISTS (SELECT 1 FROM purchase_request_items pri
                                  WHERE pri.pr_id = pr.pr_id AND pri.generic_name LIKE ?)', 's', [$like]];
            },
        ],
    ],

    'columns' => [
        ['key' => 'pr_no',     'label' => 'PR No',     'sql' => 'pr.pr_no'],
        ['key' => 'created',   'label' => 'Created',   'sql' => 'pr.created_at', 'type' => 'date'],
        ['key' => 'requester', 'label' => 'Requested By', 'sql' => "CONCAT(req.first_name, ' ', req.last_name)"],
        [
            'key' => 'items',
            'label' => 'Items',
            'type' => 'number',
            'sql' => '(SELECT COUNT(*) FROM purchase_request_items pri WHERE pri.pr_id = pr.pr_id)'
        ],
        [
            'key' => 'qty',
            'label' => 'Total Qty',
            'type' => 'number',
            'sql' => '(SELECT COALESCE(SUM(pri.qty_requested), 0) FROM purchase_request_items pri WHERE pri.pr_id = pr.pr_id)'
        ],
        [
            'key' => 'approver',
            'label' => 'Approved By',
            'sql' => "COALESCE(pr.approved_by_name, CONCAT(app.first_name, ' ', app.last_name))"
        ],
        [
            'key' => 'status',
            'label' => 'Status',
            'sql' => 'pr.status',
            'type' => 'pill',
            'pill_map' => $prStatusPills
        ],
    ],

    'default_sort' => 'pr.created_at DESC, pr.pr_id DESC',
    'sorts' => [
        'oldest' => ['label' => 'Oldest first', 'sql' => 'pr.created_at ASC, pr.pr_id ASC'],
        'pr_no'  => ['label' => 'PR number',    'sql' => 'pr.pr_no ASC'],
    ],

    'metrics' => [
        ['key' => 'total',    'label' => 'Restock Requests', 'preset' => [], 'accent' => 'teal', 'icon' => 'file'],
        ['key' => 'open',     'label' => 'Pending Review', 'preset' => ['status' => 'open'], 'accent' => 'amber', 'icon' => 'clock'],
        ['key' => 'approved', 'label' => 'Approved', 'preset' => ['status' => 'approved'], 'accent' => 'green', 'icon' => 'check'],
        ['key' => 'rejected', 'label' => 'Returned to Staff', 'preset' => ['status' => 'rejected'], 'accent' => 'blue', 'icon' => 'file'],
        ['key' => 'cancelled', 'label' => 'Cancelled', 'preset' => ['status' => 'cancelled'], 'accent' => 'purple', 'icon' => 'x'],
    ],

    'summary_groups' => [
        [
            'label' => 'By Status',
            'sql' => 'pr.status',
            'labels' => array_map(fn($p) => $p[0], $prStatusPills)
        ],
        ['label' => 'By Requester', 'sql' => "CONCAT(req.first_name, ' ', req.last_name)"],
    ],

    // ------------------------------------------------------------------
    // Detail panel: the request and every line on it.
    // ------------------------------------------------------------------
    'detail' => function (mysqli $conn, int $id) use ($prStatusPills): ?array {
        $stmt = $conn->prepare(
            "SELECT pr.*,
                    CONCAT(req.first_name, ' ', req.last_name) AS requester,
                    CONCAT(app.first_name, ' ', app.last_name) AS approver_account
             FROM purchase_requests pr
             LEFT JOIN users req ON req.user_id = pr.requested_by
             LEFT JOIN users app ON app.user_id = pr.approved_by
             WHERE pr.pr_id = ? LIMIT 1"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $pr = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$pr) return null;

        $dt = fn($v) => $v ? date('M j, Y g:i A', strtotime($v)) : null;

        $items = [];
        $totalQty = 0;
        $stmt = $conn->prepare(
            "SELECT generic_name, brand, strength, unit, qty_requested, notes
             FROM purchase_request_items WHERE pr_id = ?
             ORDER BY pri_id ASC"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $totalQty += (int) $r['qty_requested'];
            $items[] = [
                $r['generic_name'],
                $r['brand'],
                $r['strength'],
                (string) (int) $r['qty_requested'] . ' ' . unit_label($r['unit']),
                $r['notes'],
            ];
        }
        $stmt->close();

        $timeline = [
            ['Created', $dt($pr['created_at'])],
            ['Submitted', $dt($pr['submitted_at'])],
            ['Approved', $dt($pr['approved_at'])],
            ['Returned to staff', $dt($pr['rejected_at'])],
        ];
        if ($pr['rejection_reason']) {
            $timeline[] = ['Reason returned', $pr['rejection_reason']];
        }
        if ($pr['modified_at']) {
            $timeline[] = ['Last modified', $dt($pr['modified_at'])];
        }

        return [
            'title'    => $pr['pr_no'],
            'subtitle' => count($items) . ' item' . (count($items) === 1 ? '' : 's')
                . ' · ' . number_format($totalQty) . ' units requested',
            'badge'    => [
                'label' => $prStatusPills[$pr['status']][0] ?? $pr['status'],
                'tone'  => $prStatusPills[$pr['status']][1] ?? 'gray'
            ],
            'facts'    => [
                ['Items', (string) count($items)],
                ['Units', number_format($totalQty)],
                ['Requested by', $pr['requester']],
                ['Created', $dt($pr['created_at'])],
            ],
            'sections' => [
                ['title' => 'Request', 'rows' => [
                    ['PR number', $pr['pr_no']],
                    ['Requested by', $pr['requester']],
                    ['Purpose', $pr['purpose']],
                    ['Notes', $pr['notes']],
                    ['Approved by', $pr['approved_by_name'] ?: $pr['approver_account']],
                ]],
                ['title' => 'Timeline', 'rows' => $timeline],
                [
                    'title' => 'Requested Items',
                    'empty' => 'This request has no line items.',
                    'table' => ['headers' => ['Medicine', 'Brand', 'Strength', 'Qty', 'Notes'], 'rows' => $items]
                ],
            ],
        ];
    },
];

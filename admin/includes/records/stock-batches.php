<?php
// admin/includes/records/stock-batches.php
// Stock Batches module (BATCH LEVEL) for the shared admin records engine
// - CHECKPOINT 6, 2026-09-22.
//
// The batch-grain half of inventory: one row per medicine_batches record.
// This is where the plan's Stock Received, Expired, Expiring Soon and
// Deliveries reports come from, because those are all facts about a
// BATCH (its expiry date, its funding source, when it arrived), not about
// a medicine. Medicine-level stock levels live on inventory.php.
//
// SCHEMA NOTES:
//   * `source` is a funding source, not a supplier: MAIP / PhilHealth /
//     PHO / Purchase Order / Donated / Count adjustment. There is no
//     supplier table in this schema, so "supplier" filtering is this.
//   * DELIVERIES = batches with source 'purchase_order'. Since the PO step
//     was removed from the OMCDH workflow, stock received against an
//     approved PR is imported through the pharmacist's Record Stock Batch
//     "From Approved PO" tab and lands here.
//   * ADJUSTMENTS = batches with source 'count_adjustment', written by
//     inventory-count reconciliation. Currently 0 rows - a real empty
//     state, not a missing feature.
//   * batch_no is populated on 7 of 715 rows and brand on 708; both are
//     searchable, neither is required.
//   * There is no damaged-stock concept anywhere in the schema, so no
//     Damaged Items report exists.
//
// 2026-10-14 (057_expiry_from_box.sql): Batch No is GabayMed's own number
// (PR-2026-0009-01 for deliveries, STK-##### for donations); the new Lot No
// is the manufacturer's, read from the box. "Expiry From" says where the
// expiry came from: Scanned (the box's 2D code), Picked from label (month /
// year), or Typed (recorded before this change, or by hand elsewhere).
//
// Expiry buckets use the admin-configurable system_settings thresholds
// (expiry_critical_days, expiry_warning_days), the same ones
// pharmacist/expiry-tracking.php uses.

require_once __DIR__ . '/../../../includes/system_settings.php';
require_once __DIR__ . '/../../../includes/unit_label.php'; // 'PCS' shown as 'pcs' (2026-12-06)

function batches_expiry_days(mysqli $conn): array
{
    static $days = null;
    if ($days === null) {
        $days = [
            'critical' => get_setting_int($conn, 'expiry_critical_days', 7),
            'warning'  => get_setting_int($conn, 'expiry_warning_days', 30),
        ];
    }
    return $days;
}

$sourceLabels = [
    'maip'             => 'MAIP',
    'philhealth'       => 'PhilHealth',
    'pho'              => 'PHO',
    'purchase_order'   => 'Purchase Order (delivery)',
    'donated'          => 'Donated',
    'count_adjustment' => 'Count adjustment',
];

return [
    'key'      => 'stock-batches',
    'title'    => 'Stock Batches',
    'singular' => 'Stock Batch',
    'page'     => 'stock-batches.php',

    'from' => 'medicine_batches b
               JOIN inventory_medicines im ON im.medicine_id = b.medicine_id
               LEFT JOIN medicine_names mn ON mn.generic_id = im.generic_id
               LEFT JOIN users u ON u.user_id = b.created_by',
    'base_where' => [],
    'id_column'  => 'b.batch_id',

    'date_column' => 'b.received_at',
    'date_label'  => 'Date Received',

    'search' => [
        'cols' => ['im.name', 'mn.name', 'b.brand', 'b.batch_no', 'b.lot_no', 'b.donor_notes'],
        'id_column'   => 'b.batch_id',
        'placeholder' => 'Search medicine, brand, batch no, lot no or batch ID...',
    ],

    'filters' => [
        'source' => [
            'label'      => 'Funding Source',
            'all_label'  => 'All Funding Sources',
            'type'       => 'select',
            'options'    => $sourceLabels,
            'where'      => fn($v) => ['b.source = ?', 's', [$v]],
        ],

        'expiry' => [
            'label'     => 'Expiration',
            'all_label' => 'Any Expiration',
            'type'      => 'select',
            'options'   => [
                'expired'  => 'Expired',
                'critical' => 'Critical (expiring very soon)',
                'soon'     => 'Expiring soon',
                'ok'       => 'Not expiring soon',
                'none'     => 'No expiry date recorded',
            ],
            'where' => function ($v, mysqli $conn) {
                $d = batches_expiry_days($conn);
                switch ($v) {
                    case 'expired':
                        return ['b.expiry_date IS NOT NULL AND b.expiry_date < CURDATE()', '', []];
                    case 'critical':
                        return ['b.expiry_date IS NOT NULL AND b.expiry_date >= CURDATE()
                                 AND b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY)', 'i', [$d['critical']]];
                    case 'soon':
                        return ['b.expiry_date IS NOT NULL AND b.expiry_date >= CURDATE()
                                 AND b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY)', 'i', [$d['warning']]];
                    case 'ok':
                        return ['b.expiry_date IS NOT NULL
                                 AND b.expiry_date > DATE_ADD(CURDATE(), INTERVAL ? DAY)', 'i', [$d['warning']]];
                    default:
                        return ['b.expiry_date IS NULL', '', []];
                }
            },
        ],

        'remaining' => [
            'label'     => 'Units Remaining',
            'all_label' => 'Any Quantity',
            'type'      => 'select',
            'options'   => ['has' => 'Still has stock', 'depleted' => 'Depleted (0 remaining)'],
            'where'     => fn($v) => [$v === 'has' ? 'b.units_remaining > 0' : 'b.units_remaining = 0', '', []],
        ],

        'medicine' => [
            'label'       => 'Medicine',
            'type'        => 'text',
            'placeholder' => 'Medicine name contains...',
            'where'       => fn($v) => ['im.name LIKE ?', 's', ['%' . al_like_escape($v) . '%']],
        ],

        'brand' => [
            'label'       => 'Brand',
            'type'        => 'text',
            'placeholder' => 'Brand contains...',
            'where'       => fn($v) => ['b.brand LIKE ?', 's', ['%' . al_like_escape($v) . '%']],
        ],

        'batch_no' => [
            'label'       => 'Batch No',
            'type'        => 'text',
            'placeholder' => 'Batch number...',
            'where'       => fn($v) => ['b.batch_no LIKE ?', 's', ['%' . al_like_escape($v) . '%']],
        ],
    ],

    'columns' => [
        ['key' => 'batch_id',  'label' => 'Batch',    'sql' => 'b.batch_id'],
        ['key' => 'received',  'label' => 'Received', 'sql' => 'b.received_at', 'type' => 'date'],
        ['key' => 'medicine',  'label' => 'Medicine', 'sql' => 'im.name'],
        ['key' => 'brand',     'label' => 'Brand',    'sql' => 'b.brand'],
        ['key' => 'batch_no',  'label' => 'Batch No', 'sql' => 'b.batch_no'],
        ['key' => 'lot_no',    'label' => 'Lot No', 'sql' => 'b.lot_no'],
        [
            'key' => 'source',
            'label' => 'Funding Source',
            'sql' => 'b.source',
            'type' => 'pill',
            'pill_map' => [
                'maip' => ['MAIP', 'blue'],
                'philhealth' => ['PhilHealth', 'teal'],
                'pho' => ['PHO', 'purple'],
                'purchase_order' => ['Purchase Order', 'green'],
                'donated' => ['Donated', 'amber'],
                'count_adjustment' => ['Adjustment', 'gray'],
            ]
        ],
        ['key' => 'received_units', 'label' => 'Received', 'sql' => 'b.units_received', 'type' => 'number'],
        ['key' => 'remaining', 'label' => 'Remaining', 'sql' => 'b.units_remaining', 'type' => 'number'],
        ['key' => 'expiry',    'label' => 'Expiry',   'sql' => 'b.expiry_date', 'type' => 'date'],
        [
            'key' => 'expiry_source',
            'label' => 'Expiry From',
            'type' => 'pill',
            'sql' => "CASE WHEN b.expiry_date IS NULL THEN NULL ELSE COALESCE(b.expiry_source, 'typed') END",
            'pill_map' => [
                'scanned' => ['Scanned', 'blue'],
                'label'   => ['Picked from label', 'teal'],
                'typed'   => ['Typed', 'gray'],
            ]
        ],
        [
            'key' => 'expiry_state',
            'label' => 'Expiry Status',
            'type' => 'pill',
            'sql' => "CASE
                        WHEN b.expiry_date IS NULL THEN 'none'
                        WHEN b.expiry_date < CURDATE() THEN 'expired'
                        WHEN b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL
                             (SELECT CAST(setting_value AS UNSIGNED) FROM system_settings
                              WHERE setting_key = 'expiry_critical_days') DAY) THEN 'critical'
                        WHEN b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL
                             (SELECT CAST(setting_value AS UNSIGNED) FROM system_settings
                              WHERE setting_key = 'expiry_warning_days') DAY) THEN 'soon'
                        ELSE 'ok' END",
            'pill_map' => [
                'expired'  => ['Expired', 'red'],
                'critical' => ['Critical', 'red'],
                'soon'     => ['Expiring soon', 'amber'],
                'ok'       => ['OK', 'green'],
                'none'     => ['No expiry', 'gray'],
            ]
        ],
        ['key' => 'recorded_by', 'label' => 'Recorded By', 'sql' => "CONCAT(u.first_name, ' ', u.last_name)"],
    ],

    'default_sort' => 'b.received_at DESC, b.batch_id DESC',
    'sorts' => [
        'expiry_asc' => ['label' => 'Soonest expiry first', 'sql' => 'b.expiry_date IS NULL, b.expiry_date ASC'],
        'oldest'     => ['label' => 'Oldest received first', 'sql' => 'b.received_at ASC, b.batch_id ASC'],
        'medicine'   => ['label' => 'Medicine (A–Z)', 'sql' => 'im.name ASC, b.expiry_date ASC'],
    ],

    'metrics' => [
        ['key' => 'total',    'label' => 'Stock Batches', 'preset' => [], 'accent' => 'teal', 'icon' => 'box'],
        [
            'key' => 'expired',
            'label' => 'Expired Batches',
            'preset' => ['expiry' => 'expired', 'remaining' => 'has'],
            'accent' => 'red',
            'icon' => 'alert'
        ],
        [
            'key' => 'soon',
            'label' => 'Expiring Soon',
            'preset' => ['expiry' => 'soon', 'remaining' => 'has'],
            'accent' => 'amber',
            'icon' => 'clock'
        ],
        [
            'key' => 'deliveries',
            'label' => 'Deliveries (Purchase Order)',
            'preset' => ['source' => 'purchase_order'],
            'accent' => 'green',
            'icon' => 'download'
        ],
        [
            'key' => 'adjustments',
            'label' => 'Count Adjustments',
            'preset' => ['source' => 'count_adjustment'],
            'accent' => 'purple',
            'icon' => 'box'
        ],
    ],

    'summary_groups' => [
        ['label' => 'By Funding Source', 'sql' => 'b.source', 'labels' => $sourceLabels],
        ['label' => 'By Expiry Status', 'sql' =>
        "CASE
               WHEN b.expiry_date IS NULL THEN 'No expiry recorded'
               WHEN b.expiry_date < CURDATE() THEN 'Expired'
               WHEN b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL
                    (SELECT CAST(setting_value AS UNSIGNED) FROM system_settings
                     WHERE setting_key = 'expiry_warning_days') DAY) THEN 'Expiring soon'
               ELSE 'Not expiring soon' END"],
        ['label' => 'By Medicine', 'sql' => 'im.name'],
    ],

    // ------------------------------------------------------------------
    // Detail panel: one batch, plus where its medicine stands.
    // ------------------------------------------------------------------
    'detail' => function (mysqli $conn, int $id) use ($sourceLabels): ?array {
        $stmt = $conn->prepare(
            "SELECT b.*, im.name AS medicine, im.unit, im.current_stock, im.minimum_stock,
                    mn.name AS generic_name,
                    CONCAT(u.first_name, ' ', u.last_name) AS recorded_by
             FROM medicine_batches b
             JOIN inventory_medicines im ON im.medicine_id = b.medicine_id
             LEFT JOIN medicine_names mn ON mn.generic_id = im.generic_id
             LEFT JOIN users u ON u.user_id = b.created_by
             WHERE b.batch_id = ? LIMIT 1"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $b = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$b) return null;

        $d = batches_expiry_days($conn);
        $state = ['No expiry recorded', 'gray'];
        if ($b['expiry_date']) {
            $daysLeft = (int) floor((strtotime($b['expiry_date']) - strtotime(date('Y-m-d'))) / 86400);
            if ($daysLeft < 0)            $state = ['Expired ' . abs($daysLeft) . ' days ago', 'red'];
            elseif ($daysLeft <= $d['critical']) $state = ['Critical · ' . $daysLeft . ' days left', 'red'];
            elseif ($daysLeft <= $d['warning'])  $state = ['Expiring soon · ' . $daysLeft . ' days left', 'amber'];
            else                          $state = ['OK · ' . $daysLeft . ' days left', 'green'];
        }

        // The other batches of the same medicine, for context.
        $siblings = [];
        $stmt = $conn->prepare(
            "SELECT batch_id, batch_no, brand, source, units_remaining, expiry_date
             FROM medicine_batches WHERE medicine_id = ? AND batch_id <> ?
             ORDER BY expiry_date IS NULL, expiry_date ASC LIMIT 8"
        );
        $medId = (int) $b['medicine_id'];
        $stmt->bind_param('ii', $medId, $id);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $siblings[] = [
                '#' . $r['batch_id'],
                $r['batch_no'] ?: '—',
                $r['brand'],
                $sourceLabels[$r['source']] ?? $r['source'],
                (string) (int) $r['units_remaining'],
                $r['expiry_date'] ? date('M j, Y', strtotime($r['expiry_date'])) : 'No expiry',
            ];
        }
        $stmt->close();

        $used = (int) $b['units_received'] - (int) $b['units_remaining'];

        return [
            'title'    => $b['medicine'],
            'subtitle' => 'Batch #' . $b['batch_id'] . ($b['batch_no'] ? ' · ' . $b['batch_no'] : ''),
            'badge'    => ['label' => $state[0], 'tone' => $state[1]],
            'facts'    => [
                ['Expiry', $b['expiry_date'] ? date('M j, Y', strtotime($b['expiry_date'])) : null],
                ['Remaining', number_format((int) $b['units_remaining']) . ' of ' . number_format((int) $b['units_received'])],
                ['Funding', $sourceLabels[$b['source']] ?? $b['source']],
                ['Received', date('M j, Y', strtotime($b['received_at']))],
            ],
            'sections' => [
                ['title' => 'Batch', 'rows' => [
                    ['Received', date('M j, Y g:i A', strtotime($b['received_at']))],
                    ['Funding source', $sourceLabels[$b['source']] ?? $b['source']],
                    ['Brand', $b['brand']],
                    ['Batch number', $b['batch_no']],
                    ['Lot number (manufacturer)', $b['lot_no']],
                    ['Expiry date', $b['expiry_date'] ? date('M j, Y', strtotime($b['expiry_date'])) : null],
                    ['Expiry from', $b['expiry_date'] ? (['scanned' => 'Scanned from the box', 'label' => 'Picked from the label (month / year)'][$b['expiry_source'] ?? ''] ?? 'Typed') : null],
                    ['Recorded by', $b['recorded_by']],
                    ['Donor notes', $b['donor_notes']],
                ]],
                ['title' => 'Quantities', 'rows' => [
                    ['Units received', number_format((int) $b['units_received']) . ' ' . unit_label($b['unit'])],
                    ['Units remaining', number_format((int) $b['units_remaining'])],
                    ['Units used', number_format($used)],
                ]],
                ['title' => 'Cost', 'rows' => [
                    ['Unit price', $b['unit_price'] !== null ? '₱' . number_format((float) $b['unit_price'], 2) : null],
                    ['Selling price', $b['selling_price'] !== null ? '₱' . number_format((float) $b['selling_price'], 2) : null],
                    ['Batch value (remaining)', $b['unit_price'] !== null
                        ? '₱' . number_format((float) $b['unit_price'] * (int) $b['units_remaining'], 2) : null],
                ]],
                ['title' => 'Medicine', 'rows' => [
                    ['Medicine', $b['medicine']],
                    ['Generic', $b['generic_name']],
                    ['Total stock on hand', number_format((int) $b['current_stock']) . ' ' . unit_label($b['unit'])],
                    ['Minimum level', number_format((int) $b['minimum_stock'])],
                ]],
                [
                    'title' => 'Other Batches of This Medicine',
                    'empty' => 'This is the only batch on record.',
                    'table' => ['headers' => ['Batch', 'Batch No', 'Brand', 'Source', 'Remaining', 'Expiry'], 'rows' => $siblings]
                ],
            ],
        ];
    },
];

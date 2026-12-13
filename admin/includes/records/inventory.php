<?php
require_once __DIR__ . '/../../../includes/pack_units.php'; // loads unit_label.php too
// admin/includes/records/inventory.php
// Inventory module definition (MEDICINE / STOCK LEVEL) for the shared
// admin records engine - CHECKPOINT 6, 2026-09-22.
//
// Read-only. Stock is written by the pharmacist (Record Stock Batch) and
// by dispensing; this page is the hospital-wide stock record: search,
// filters, metrics, detail panel, reports.
//
// WHAT THIS SCHEMA DOES AND DOESN'T HAVE (Checkpoint 0 audit). Several
// items in the implementation plan have no data model behind them and are
// deliberately NOT faked here:
//
//   * NO CATEGORIES. The pharmacy manages medicines only - equipment and
//     supplies were dropped from this project on purpose. There is no
//     category column and no Medicines/Supplies/Equipment split.
//   * NO SKU and NO SUPPLIER ENTITY. inventory_medicines has a barcode
//     (populated on 6 of 426 rows) but no SKU; medicine_batches has a
//     funding `source` enum (MAIP / PhilHealth / PHO / Purchase Order /
//     Donated) rather than a supplier table. "Supplier" filtering is
//     therefore funding source, and it lives on the Stock Batches page
//     where the source actually is.
//   * NO DAMAGED-ITEM TRACKING anywhere in the schema.
//
// WHAT LIVES WHERE. Stock is two different grains, so it is two pages
// rather than one page that mixes them:
//   this page  - one row per medicine: current stock, low/out status,
//                whether it has expired or expiring batches behind it.
//   Stock Batches (records/stock-batches.php) - one row per batch:
//                exact expiry dates, batch numbers, brands, funding
//                source, units remaining.
// An "expired" medicine here means it HAS at least one expired batch
// still holding units; the exact expired batches are the Stock Batches
// page, which is where an Expired report should be generated from.
//
// LOW STOCK (decided with Kasandra at Checkpoint 0):
//   low      = current_stock > 0 AND current_stock <= minimum_stock
//   out      = current_stock = 0
// These no longer overlap. NOTE: 419 of 426 medicines still have
// minimum_stock = 0, so "Low Stock" is small until reorder points are
// filled in - that is real data, not a bug.
//
// Expiry thresholds come from system_settings (expiry_warning_days,
// expiry_critical_days), the same values pharmacist/expiry-tracking.php
// uses, so the two pages can't disagree.

require_once __DIR__ . '/../../../includes/system_settings.php';

/** Warning-window days, read once per request. */
function inventory_expiry_warning_days(mysqli $conn): int
{
    static $days = null;
    if ($days === null) {
        $days = get_setting_int($conn, 'expiry_warning_days', 30);
    }
    return $days;
}

return [
    'key'      => 'inventory',
    'title'    => 'Medicines',
    'singular' => 'Medicine',
    'page'     => 'inventory.php',

    'from' => 'inventory_medicines im
               LEFT JOIN medicine_names mn ON mn.generic_id = im.generic_id
               LEFT JOIN medicine_current_prices mcp ON mcp.medicine_id = im.medicine_id',
    'base_where' => [],
    'id_column'  => 'im.medicine_id',

    'date_column' => 'im.created_at',
    'date_label'  => 'Date Added',

    'search' => [
        'cols' => [
            'im.name',
            'mn.name',
            'mn.manufacturer',
            'im.strength',
            'im.barcode',
            // Brand and batch number live on the batches, so a search for
            // either still finds the medicine they belong to.
            '(SELECT GROUP_CONCAT(DISTINCT b.brand) FROM medicine_batches b WHERE b.medicine_id = im.medicine_id)',
            '(SELECT GROUP_CONCAT(DISTINCT b.batch_no) FROM medicine_batches b WHERE b.medicine_id = im.medicine_id)',
        ],
        'id_column'   => 'im.medicine_id',
        'placeholder' => 'Search medicine, generic, brand, barcode or batch no...',
    ],

    'filters' => [
        'stock' => [
            'label'     => 'Stock Status',
            'all_label' => 'All Stock Levels',
            'type'      => 'select',
            'options'   => [
                'out'      => 'Out of stock',
                'low'      => 'Low stock',
                'ok'       => 'In stock',
                'at_or_below' => 'At or below minimum (low + out)',
            ],
            'where' => function ($v) {
                switch ($v) {
                    case 'out':
                        return ['im.current_stock = 0', '', []];
                    case 'low':
                        return ['im.current_stock > 0 AND im.current_stock <= im.minimum_stock', '', []];
                    case 'ok':
                        return ['im.current_stock > im.minimum_stock', '', []];
                    default:
                        return ['im.current_stock <= im.minimum_stock', '', []];
                }
            },
        ],

        'expiry' => [
            'label'     => 'Expiration',
            'all_label' => 'Any Expiration',
            'type'      => 'select',
            'options'   => [
                'expired'  => 'Has expired stock',
                'soon'     => 'Has stock expiring soon',
                'none'     => 'No expired or expiring stock',
            ],
            'where' => function ($v, mysqli $conn) {
                $days = inventory_expiry_warning_days($conn);
                $expired = "EXISTS (SELECT 1 FROM medicine_batches b
                                    WHERE b.medicine_id = im.medicine_id AND b.units_remaining > 0
                                      AND b.expiry_date IS NOT NULL AND b.expiry_date < CURDATE())";
                $soon = "EXISTS (SELECT 1 FROM medicine_batches b
                                 WHERE b.medicine_id = im.medicine_id AND b.units_remaining > 0
                                   AND b.expiry_date IS NOT NULL
                                   AND b.expiry_date >= CURDATE()
                                   AND b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY))";
                switch ($v) {
                    case 'expired':
                        return [$expired, '', []];
                    case 'soon':
                        return [$soon, 'i', [$days]];
                    default:
                        return ["NOT ($expired) AND NOT ($soon)", 'i', [$days]];
                }
            },
        ],

        // Funding source of the stock a medicine actually holds. Named
        // "Funding Source" rather than "Supplier" because that is what the
        // column is - there is no supplier entity in this schema.
        'source' => [
            'label'     => 'Funding Source',
            'all_label' => 'Any Funding Source',
            'type'      => 'select',
            'options'   => [
                'maip'           => 'MAIP',
                'philhealth'     => 'PhilHealth',
                'pho'            => 'PHO',
                'purchase_order' => 'Purchase Order',
                'donated'        => 'Donated',
                'count_adjustment' => 'Count adjustment',
            ],
            'where' => fn($v) => [
                'EXISTS (SELECT 1 FROM medicine_batches b
                          WHERE b.medicine_id = im.medicine_id AND b.source = ?)',
                's',
                [$v],
            ],
        ],

        'barcode' => [
            'label'     => 'Barcode',
            'all_label' => 'Any Barcode',
            'type'      => 'select',
            'options'   => ['yes' => 'Has barcode', 'no' => 'No barcode'],
            'where'     => fn($v) => $v === 'yes'
                ? ["im.barcode IS NOT NULL AND im.barcode <> ''", '', []]
                : ["im.barcode IS NULL OR im.barcode = ''", '', []],
        ],

        'generic' => [
            'label'       => 'Generic Name',
            'type'        => 'text',
            'placeholder' => 'Generic name contains...',
            'where'       => fn($v) => ['mn.name LIKE ?', 's', ['%' . al_like_escape($v) . '%']],
        ],
    ],

    'columns' => [
        ['key' => 'medicine',  'label' => 'Medicine', 'sql' => 'im.name'],
        ['key' => 'generic',   'label' => 'Generic',  'sql' => 'mn.name'],
        // In Stock as three columns (2026-10-06, panel request; strips removed
        // 2026-12-03): PCS per box from Medicine Catalog > Packaging ('—' when
        // not set), the PCS left, and how many WHOLE boxes that makes
        // (1,000 PCS per box and 300,000 PCS left = 300 boxes). Loose PCS
        // beyond the whole boxes show in the detail drawer.
        [
            'key' => 'pcs_per_box',
            'label' => 'pcs / Box', // header: 'pcs' kept lower case (unit_lc_html)
            'type' => 'number',
            'sql' => 'CASE WHEN im.units_per_box > 1 THEN im.units_per_box END'
        ],
        [
            'key' => 'stock',
            'label' => 'pcs Left',
            'sql' => "CONCAT(FORMAT(im.current_stock, 0), IF(im.unit = 'PCS', '', CONCAT(' ', im.unit, IF(im.current_stock = 1, '', 's'))))"
        ],
        [
            'key' => 'boxes_left',
            'label' => 'Boxes Left',
            'type' => 'number',
            'sql' => 'CASE WHEN im.units_per_box > 1 THEN im.current_stock DIV im.units_per_box END'
        ],
        // Usage-based reorder point - the same number Reorder Insights uses.
        [
            'key' => 'reorder_level',
            'label' => 'Reorder Level',
            'compute' => function (mysqli $conn, array $row): ?string {
                require_once __DIR__ . '/../../../includes/reorder_point.php';
                $rp = compute_reorder_point_for_medicine($conn, (int) ($row['_id'] ?? 0));
                return isset($rp['reorder_point']) ? number_format((int) $rp['reorder_point']) : null;
            }
        ],
        [
            'key' => 'stock_state',
            'label' => 'Status',
            'type' => 'pill',
            'sql' => "CASE WHEN im.current_stock = 0 THEN 'out'
                           WHEN im.current_stock <= im.minimum_stock THEN 'low'
                           ELSE 'ok' END",
            'pill_map' => ['out' => ['Out of stock', 'red'], 'low' => ['Low stock', 'amber'], 'ok' => ['In stock', 'green']]
        ],
        // Nearest expiry of the stock on hand, with the time left (2026-10-06).
        [
            'key' => 'nearest_expiry',
            'label' => 'Nearest Expiry',
            'sql' => "(SELECT CASE WHEN MIN(b.expiry_date) IS NULL THEN NULL
                              WHEN MIN(b.expiry_date) < CURDATE() THEN CONCAT(DATE_FORMAT(MIN(b.expiry_date), '%b %e, %Y'), ' · expired')
                              WHEN DATEDIFF(MIN(b.expiry_date), CURDATE()) < 60 THEN CONCAT(DATE_FORMAT(MIN(b.expiry_date), '%b %e, %Y'), ' · ', DATEDIFF(MIN(b.expiry_date), CURDATE()), ' days left')
                              ELSE CONCAT(DATE_FORMAT(MIN(b.expiry_date), '%b %e, %Y'), ' · ', TIMESTAMPDIFF(MONTH, CURDATE(), MIN(b.expiry_date)), ' months left') END
                      FROM medicine_batches b WHERE b.medicine_id = im.medicine_id AND b.units_remaining > 0)"
        ],
    ],

    'default_sort' => 'im.name ASC',
    'sorts' => [
        'stock_asc'  => ['label' => 'Lowest stock first', 'sql' => 'im.current_stock ASC, im.name ASC'],
        'stock_desc' => ['label' => 'Highest stock first', 'sql' => 'im.current_stock DESC, im.name ASC'],
        'name_desc'  => ['label' => 'Medicine (Z–A)', 'sql' => 'im.name DESC'],
    ],

    'metrics' => [
        ['key' => 'total',   'label' => 'Total Medicines', 'preset' => [], 'accent' => 'teal', 'icon' => 'box'],
        ['key' => 'low',     'label' => 'Low Stock',       'preset' => ['stock' => 'low'], 'accent' => 'amber', 'icon' => 'alert'],
        ['key' => 'out',     'label' => 'Out of Stock',    'preset' => ['stock' => 'out'], 'accent' => 'red', 'icon' => 'x'],
        ['key' => 'expired', 'label' => 'Expired Medicines', 'preset' => ['expiry' => 'expired'], 'accent' => 'red', 'icon' => 'alert'],
        ['key' => 'soon',    'label' => 'Expiring Soon',   'preset' => ['expiry' => 'soon'], 'accent' => 'purple', 'icon' => 'clock'],
    ],

    'summary_groups' => [
        ['label' => 'By Stock Status', 'sql' =>
        "CASE WHEN im.current_stock = 0 THEN 'Out of stock'
                  WHEN im.current_stock <= im.minimum_stock THEN 'Low stock'
                  ELSE 'In stock' END"],
        ['label' => 'By Expiration', 'sql' =>
        "CASE
               WHEN EXISTS (SELECT 1 FROM medicine_batches b WHERE b.medicine_id = im.medicine_id
                             AND b.units_remaining > 0 AND b.expiry_date IS NOT NULL
                             AND b.expiry_date < CURDATE()) THEN 'Has expired stock'
               WHEN EXISTS (SELECT 1 FROM medicine_batches b WHERE b.medicine_id = im.medicine_id
                             AND b.units_remaining > 0 AND b.expiry_date IS NOT NULL
                             AND b.expiry_date >= CURDATE()
                             AND b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL
                                 (SELECT CAST(setting_value AS UNSIGNED) FROM system_settings
                                  WHERE setting_key = 'expiry_warning_days') DAY)) THEN 'Expiring soon'
               ELSE 'No expiry concern' END"],
    ],

    // ------------------------------------------------------------------
    // Detail panel: one medicine, its batches, movement and price.
    // ------------------------------------------------------------------
    'detail' => function (mysqli $conn, int $id): ?array {
        $stmt = $conn->prepare(
            "SELECT im.*, mn.name AS generic_name, mn.manufacturer,
                    mcp.unit_price, mcp.selling_price, mcp.last_updated_at
             FROM inventory_medicines im
             LEFT JOIN medicine_names mn ON mn.generic_id = im.generic_id
             LEFT JOIN medicine_current_prices mcp ON mcp.medicine_id = im.medicine_id
             WHERE im.medicine_id = ? LIMIT 1"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $med = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$med) return null;

        $warnDays = inventory_expiry_warning_days($conn);
        $sourceLabels = [
            'maip' => 'MAIP',
            'philhealth' => 'PhilHealth',
            'pho' => 'PHO',
            'purchase_order' => 'Purchase Order',
            'donated' => 'Donated',
            'count_adjustment' => 'Count adjustment',
        ];

        // Batches still holding units, soonest expiry first (FEFO order).
        $batches = [];
        $expired = 0;
        $expiringSoon = 0;
        $stmt = $conn->prepare(
            "SELECT batch_no, brand, source, units_received, units_remaining, expiry_date, received_at
             FROM medicine_batches WHERE medicine_id = ?
             ORDER BY (units_remaining = 0), expiry_date IS NULL, expiry_date ASC, received_at ASC"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $state = 'OK';
            if ($r['expiry_date'] && (int) $r['units_remaining'] > 0) {
                $daysLeft = (int) floor((strtotime($r['expiry_date']) - strtotime(date('Y-m-d'))) / 86400);
                if ($daysLeft < 0) {
                    $state = 'Expired';
                    $expired += (int) $r['units_remaining'];
                } elseif ($daysLeft <= $warnDays) {
                    $state = 'Expires in ' . $daysLeft . ' day' . ($daysLeft === 1 ? '' : 's');
                    $expiringSoon += (int) $r['units_remaining'];
                }
            }
            if ((int) $r['units_remaining'] === 0) {
                $state = 'Depleted';
            }
            $batches[] = [
                $r['batch_no'] ?: '—',
                $r['brand'],
                $sourceLabels[$r['source']] ?? $r['source'],
                (string) (int) $r['units_remaining'] . ' / ' . (int) $r['units_received'],
                $r['expiry_date'] ? date('M j, Y', strtotime($r['expiry_date'])) : 'No expiry',
                $state,
            ];
        }
        $stmt->close();

        // Recent stock out (dispensing / discharge medication), with the
        // medicine's stock before and after each one (2026-09-29, from
        // 046_dispense_stock_before_after.sql; "-" for older records) - the
        // same numbers the pharmacist's Audit Trail shows.
        $exits = [];
        $stmt = $conn->prepare(
            "SELECT l.scanned_at, l.units_deducted, l.stock_before, l.stock_after,
                    CONCAT(u.first_name, ' ', u.last_name) AS staff,
                    CASE WHEN l.prescription_id IS NOT NULL THEN 'Prescription'
                         WHEN l.confinement_discharge_medication_id IS NOT NULL THEN 'Discharge medication'
                         ELSE 'Manual' END AS reason
             FROM medicine_exit_log l
             LEFT JOIN users u ON u.user_id = l.staff_id
             WHERE l.medicine_id = ?
             ORDER BY l.scanned_at DESC, l.log_id DESC LIMIT 8"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $exits[] = [
                date('M j, Y', strtotime($r['scanned_at'])),
                $r['stock_before'] !== null ? number_format((int) $r['stock_before']) : '—',
                '−' . (int) $r['units_deducted'],
                $r['stock_after'] !== null ? number_format((int) $r['stock_after']) : '—',
                $r['reason'],
                $r['staff'],
            ];
        }
        $stmt->close();

        // Open restock requests naming this medicine.
        $requests = [];
        $stmt = $conn->prepare(
            "SELECT pr.pr_no, pr.status, pri.qty_requested, pr.created_at
             FROM purchase_request_items pri
             JOIN purchase_requests pr ON pr.pr_id = pri.pr_id
             WHERE pri.medicine_id = ?
             ORDER BY pr.created_at DESC LIMIT 5"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $requests[] = [
                $r['pr_no'],
                ucfirst(str_replace('_', ' ', $r['status'])),
                (string) (int) $r['qty_requested'],
                date('M j, Y', strtotime($r['created_at']))
            ];
        }
        $stmt->close();

        // Strips are no longer used - boxes + PCS only.
        $med['units_per_strip'] = null;

        $stockState = (int) $med['current_stock'] === 0
            ? ['Out of stock', 'red']
            : ((int) $med['current_stock'] <= (int) $med['minimum_stock'] ? ['Low stock', 'amber'] : ['In stock', 'green']);

        return [
            'title'    => $med['name'],
            'subtitle' => trim(($med['generic_name'] ? $med['generic_name'] . ' · ' : '') . ($med['strength'] ?: '')),
            'badge'    => ['label' => $stockState[0], 'tone' => $stockState[1]],
            'facts'    => [
                ['On hand', number_format((int) $med['current_stock']) . ' ' . unit_label($med['unit'])],
                ['Boxes left', pack_of($med)['box'] ? pack_breakdown((int) $med['current_stock'], pack_of($med)) : null],
                ['Minimum level', number_format((int) $med['minimum_stock'])],
                ['Expiring in ' . $warnDays . ' days', number_format($expiringSoon)],
            ],
            'sections' => [
                ['title' => 'Stock', 'rows' => [
                    ['On hand', number_format((int) $med['current_stock']) . ' ' . unit_label($med['unit'])],
                    // Boxes + loose PCS (no strips since 2026-12-03).
                    ['Boxes left', ($pk = pack_of($med))['box'] ? pack_breakdown((int) $med['current_stock'], $pk) : '—'],
                    ['Packaging', $pk['box'] ? pack_description($pk) : 'No box size set (pieces only)'],
                    ['Minimum level', number_format((int) $med['minimum_stock'])],
                    ['Expired units still held', number_format($expired)],
                    ['Units expiring within ' . $warnDays . ' days', number_format($expiringSoon)],
                ]],
                ['title' => 'Medicine', 'rows' => [
                    ['Generic', $med['generic_name']],
                    ['Manufacturer', $med['manufacturer']],
                    ['Strength', $med['strength']],
                    ['Unit', unit_label($med['unit'])],
                    ['Barcode', $med['barcode']],
                    ['Added', date('M j, Y', strtotime($med['created_at']))],
                ]],
                ['title' => 'Current Price', 'rows' => [
                    ['Unit price', $med['unit_price'] !== null ? '₱' . number_format((float) $med['unit_price'], 2) : null],
                    ['Selling price', $med['selling_price'] !== null ? '₱' . number_format((float) $med['selling_price'], 2) : null],
                    ['Last updated', $med['last_updated_at'] ? date('M j, Y', strtotime($med['last_updated_at'])) : null],
                ]],
                [
                    'title' => 'Batches',
                    'empty' => 'No stock batches recorded for this medicine.',
                    'table' => ['headers' => ['Batch No', 'Brand', 'Source', 'Remaining / Received', 'Expiry', 'State'], 'rows' => $batches]
                ],
                [
                    'title' => 'Recent Stock Out',
                    'empty' => 'No dispensing recorded for this medicine.',
                    'table' => ['headers' => ['Date', 'Stock Before', 'Units Out', 'Stock After', 'Reason', 'Staff'], 'rows' => $exits]
                ],
                [
                    'title' => 'Restock Requests',
                    'empty' => 'Never included in a restock request.',
                    'table' => ['headers' => ['PR No', 'Status', 'Qty Requested', 'Created'], 'rows' => $requests]
                ],
            ],
        ];
    },
];

<?php
// pharmacist/includes/records/expired-medicines.php
require_once __DIR__ . '/../../../includes/unit_label.php'; // 'PCS' shown as 'pcs' (2026-12-06)
// Expired Medicines module for the PHARMACIST portal (2026-09-27, panel
// revision: expired medicine moves to its own module, out of stock).
//
// Every batch that has expired: includes/expiry_sweep.php moved its
// remaining quantity from units_remaining to expired_units (so it is no
// longer in stock and can't be dispensed) - this page lists those
// batches with the quantity that expired and the expiry date. When it was
// taken out of stock is shown in the drawer (the table column was removed
// 2026-09-28). Expiry Tracking shows only batches that haven't
// expired.
//
// Built on the admin portal's Stock Batches module (same joins, funding
// source filter, drawer), like Expiry Tracking is.

$def = require __DIR__ . '/../../../admin/includes/records/stock-batches.php';

$def['key'] = 'expired-medicines';
$def['title'] = 'Expired Batches';
$def['singular'] = 'Expired Batch';
$def['page'] = 'expired-medicines.php';
$def['report_name'] = 'Expired Medicines'; // My Reports tab + "Expired Medicines as of ..." (2026-12-08)

$def['base_where'] = ['b.expired_units > 0'];
$def['date_column'] = 'b.expiry_date';
$def['date_label'] = 'Expiry Date';

unset($def['filters']['remaining'], $def['filters']['expiry'], $def['filters']['batch_no']);

$stk = "CONCAT('STK-', LPAD(b.batch_id, 5, '0'))";
$daysAgo = 'DATEDIFF(CURDATE(), b.expiry_date)';

$def['columns'] = [
    ['key' => 'batch_number', 'label' => 'Batch Number', 'sql' => $stk],
    ['key' => 'medicine',     'label' => 'Medicine', 'sql' => 'im.name'],
    ['key' => 'brand',        'label' => 'Brand', 'sql' => 'b.brand'],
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
    ['key' => 'expired_qty',  'label' => 'Qty Expired', 'sql' => "CONCAT(FORMAT(b.expired_units, 0), ' ', IF(im.unit = 'PCS', 'pcs', im.unit), IF(im.unit = 'PCS' OR b.expired_units = 1, '', 's'))"],
    ['key' => 'expiry',       'label' => 'Expiry Date', 'sql' => 'b.expiry_date', 'type' => 'date'],
    ['key' => 'days_ago',     'label' => 'Expired', 'sql' => "CASE WHEN {$daysAgo} <= 0 THEN 'Today'
                                                               WHEN {$daysAgo} = 1 THEN '1 day ago'
                                                               ELSE CONCAT({$daysAgo}, ' days ago') END"],
];

$def['search']['cols'][] = $stk;
$def['search']['placeholder'] = 'Search medicine, brand, batch number or batch ID...';

$def['default_sort'] = 'b.expiry_date DESC, b.batch_id DESC';
$def['sorts'] = [
    'oldest'   => ['label' => 'Oldest expiry first', 'sql' => 'b.expiry_date ASC, b.batch_id ASC'],
    'quantity' => ['label' => 'Largest quantity first', 'sql' => 'b.expired_units DESC, b.expiry_date DESC'],
    'medicine' => ['label' => 'Medicine (A–Z)', 'sql' => 'im.name ASC, b.expiry_date DESC'],
];

$def['metrics'] = [
    ['key' => 'total', 'label' => 'Expired Batches', 'preset' => [], 'accent' => 'red', 'icon' => 'x'],
    ['key' => 'month', 'label' => 'Expired This Month', 'preset' => ['range' => 'month', 'month' => date('Y-m')], 'accent' => 'amber', 'icon' => 'clock'],
];

$def['summary_groups'] = [
    ['label' => 'By Funding Source', 'sql' => 'b.source'],
    ['label' => 'By Medicine', 'sql' => 'im.name'],
];

// Drawer: STK-##### reference, how much expired and when it left stock.
$adminDetail = $def['detail'];
$def['detail'] = function (mysqli $conn, int $id) use ($adminDetail): ?array {
    $stmt = $conn->prepare(
        "SELECT b.expired_units, b.expired_at, im.unit FROM medicine_batches b
         JOIN inventory_medicines im ON im.medicine_id = b.medicine_id
         WHERE b.batch_id = ? AND b.expired_units > 0"
    );
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $expired = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$expired) {
        return null;
    }
    $detail = $adminDetail($conn, $id);
    if ($detail === null) {
        return null;
    }
    $detail['subtitle'] = 'STK-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT) . ' · Expired';
    // Chips under the title lead with what expired (floating panel, 2026-12-05).
    $detail['facts'] = array_merge(
        [['Quantity expired', number_format((int) $expired['expired_units']) . ' ' . unit_label($expired['unit'])]],
        array_values(array_filter($detail['facts'] ?? [], fn($f) => $f[0] !== 'Remaining'))
    );
    foreach ($detail['sections'] as &$section) {
        if (isset($section['rows'])) {
            $section['rows'] = array_values(array_filter($section['rows'], fn($row) => $row[0] !== 'Batch number'));
            if (($section['title'] ?? '') === 'Batch') {
                array_unshift(
                    $section['rows'],
                    ['Quantity expired', $expired['expired_units'] . ' ' . unit_label($expired['unit']) . ((strcasecmp((string) $expired['unit'], 'PCS') === 0 || (int) $expired['expired_units'] === 1) ? '' : 's')],
                    ['Removed from stock', $expired['expired_at'] ? date('M j, Y g:i A', strtotime($expired['expired_at'])) : '—']
                );
            }
        }
        if (isset($section['table']['headers'][1]) && $section['table']['headers'][1] === 'Batch No') {
            array_splice($section['table']['headers'], 1, 1);
            foreach ($section['table']['rows'] as &$tableRow) {
                array_splice($tableRow, 1, 1);
                $tableRow[0] = 'STK-' . str_pad(ltrim((string) $tableRow[0], '#'), 5, '0', STR_PAD_LEFT);
            }
            unset($tableRow);
        }
    }
    unset($section);
    return $detail;
};

return $def;

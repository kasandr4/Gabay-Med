<?php
// pharmacist/includes/records/stock-batches.php
// Expiry Tracking module for the PHARMACIST portal - 2026-09-24.
//
// pharmacist/expiry-tracking.php is rebuilt on the shared records engine.
// This wraps the admin portal's Stock Batches module
// (admin/includes/records/stock-batches.php) and reshapes it into what
// Expiry Tracking always showed:
//
//   * Only batches still holding stock (units_remaining > 0) - enforced
//     in base_where, so every list, card and report is limited to them.
//   * The four risk bands Expiry Tracking used, from the admin's Expiry
//     Alert settings: Expired (past), Critical (0 to critical days),
//     Warning (after that, up to warning days), Safe (beyond). Note the
//     admin module's "Expiring soon" INCLUDES critical batches; Warning
//     here does not, exactly like the old page's cards. Batches with no
//     expiry date recorded are their own group.
//   * Batch Number = the automatic STK-##### reference.
//   * No lot number (2026-09-25): the Lot No. column, the "Batch No" text
//     filter (it searched lot numbers, not STK references) and the lot
//     number in the detail drawer are removed. The pharmacy's inventory
//     record carries no lot numbers - under 1% of batches have one - so
//     the column was almost entirely blank. Lot numbers stay in the
//     database and in the admin portal's Stock Batches page.
//   * Days Remaining, and soonest-expiring first by default.
//   * 2026-10-14 (057_expiry_from_box.sql): Batch Number is GabayMed's own
//     batch no. (PR-2026-0009-01 for deliveries, STK-##### for donations;
//     STK-##### from the batch ID when none was given). The manufacturer's
//     Lot No. is back as its own column - the new medicine_batches.lot_no,
//     read from the box when it is scanned - with Expiry From (Scanned /
//     Picked from label / Typed). No shelf-life % is shown.
//
// The FEFO Dispense Order and Expiry Alert Rules sections are not list
// data; expiry-tracking.php renders them below the engine's table.

$def = require __DIR__ . '/../../../admin/includes/records/stock-batches.php';

$def['title'] = 'Tracked Batches';
$def['singular'] = 'Tracked Batch';
$def['page'] = 'expiry-tracking.php';

$def['base_where'][] = 'b.units_remaining > 0';
// Not expired (2026-09-27): expired batches have their own page, Expired
// Medicines (pharmacist/includes/records/expired-medicines.php), and are
// taken out of stock by includes/expiry_sweep.php - this condition only
// matters for the moment before a sweep has run.
$def['base_where'][] = '(b.expiry_date IS NULL OR b.expiry_date >= CURDATE())';
unset($def['filters']['remaining'], $def['filters']['batch_no']);

$daysLeft = 'DATEDIFF(b.expiry_date, CURDATE())';
$batchNoSql = "COALESCE(NULLIF(b.batch_no, ''), CONCAT('STK-', LPAD(b.batch_id, 5, '0')))";

// Days Remaining as text (2026-09-27, panel revision "remove negative (-)
// days remaining"): an expired batch shows "Expired", not "-12"; today's
// shows "Expires today". Text only for display - no sort uses this column
// (they sort on b.expiry_date), and the Expired / Critical / Warning bands
// below still use the number.
$daysLeftLabel = "CASE
                    WHEN b.expiry_date IS NULL THEN NULL
                    WHEN {$daysLeft} < 0 THEN 'Expired'
                    WHEN {$daysLeft} = 0 THEN 'Expires today'
                    WHEN {$daysLeft} = 1 THEN '1 day'
                    ELSE CONCAT({$daysLeft}, ' days')
                  END";
$criticalDays = "(SELECT CAST(setting_value AS SIGNED) FROM system_settings WHERE setting_key = 'expiry_critical_days')";
$warningDays = "(SELECT CAST(setting_value AS SIGNED) FROM system_settings WHERE setting_key = 'expiry_warning_days')";
$bandSql = "CASE
              WHEN b.expiry_date IS NULL THEN 'none'
              WHEN {$daysLeft} < 0 THEN 'expired'
              WHEN {$daysLeft} <= {$criticalDays} THEN 'critical'
              WHEN {$daysLeft} <= {$warningDays} THEN 'warning'
              ELSE 'safe' END";
$bandLabels = [
    'critical' => 'Critical',
    'warning'  => 'Warning',
    'safe'     => 'Safe',
    'none'     => 'No expiry date recorded',
];

$def['filters']['expiry'] = [
    'label'     => 'Expiry Status',
    'all_label' => 'Any Expiry Status',
    'type'      => 'select',
    'options'   => $bandLabels,
    'where'     => fn($v) => ["({$bandSql}) = ?", 's', [$v]],
];

$def['columns'] = [
    ['key' => 'batch_number', 'label' => 'Batch Number', 'sql' => $batchNoSql],
    ['key' => 'medicine',     'label' => 'Medicine', 'sql' => 'im.name'],
    ['key' => 'brand',        'label' => 'Brand', 'sql' => 'b.brand'],
    ['key' => 'lot_no',       'label' => 'Lot No.', 'sql' => 'b.lot_no'],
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
    ['key' => 'remaining',    'label' => 'Quantity', 'sql' => 'b.units_remaining', 'type' => 'number'],
    ['key' => 'expiry',       'label' => 'Expiry Date', 'sql' => 'b.expiry_date', 'type' => 'date'],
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
    ['key' => 'days_left',    'label' => 'Days Remaining', 'sql' => $daysLeftLabel],
    [
        'key' => 'expiry_state',
        'label' => 'Status',
        'type' => 'pill',
        'sql' => $bandSql,
        'pill_map' => [
            'expired'  => ['Expired', 'red'],
            'critical' => ['Critical', 'red'],
            'warning'  => ['Warning', 'amber'],
            'safe'     => ['Safe', 'green'],
            'none'     => ['No expiry', 'gray'],
        ]
    ],
];

$def['default_sort'] = 'b.expiry_date IS NULL, b.expiry_date ASC, b.batch_id ASC';
$def['sorts'] = [
    'received' => ['label' => 'Most recently received', 'sql' => 'b.received_at DESC, b.batch_id DESC'],
    'medicine' => ['label' => 'Medicine (A–Z)', 'sql' => 'im.name ASC, b.expiry_date ASC'],
    'quantity' => ['label' => 'Largest quantity first', 'sql' => 'b.units_remaining DESC, b.expiry_date ASC'],
];

$def['search']['cols'][] = "CONCAT('STK-', LPAD(b.batch_id, 5, '0'))";
$def['search']['placeholder'] = 'Search medicine, brand, batch no., lot no. or batch ID...';

$def['metrics'] = [
    ['key' => 'total',    'label' => 'Batches in Stock', 'preset' => [], 'accent' => 'teal', 'icon' => 'box'],
    ['key' => 'critical', 'label' => 'Critical', 'preset' => ['expiry' => 'critical'], 'accent' => 'red', 'icon' => 'alert'],
    ['key' => 'warning',  'label' => 'Warning', 'preset' => ['expiry' => 'warning'], 'accent' => 'amber', 'icon' => 'clock'],
    ['key' => 'safe',     'label' => 'Safe', 'preset' => ['expiry' => 'safe'], 'accent' => 'green', 'icon' => 'check'],
];

$def['summary_groups'] = [
    ['label' => 'By Expiry Status', 'sql' => $bandSql, 'labels' => $bandLabels],
    ['label' => 'By Medicine', 'sql' => 'im.name'],
];

// Detail drawer: identify batches by their batch no. (STK-##### when none).
$adminDetail = $def['detail'];
$def['detail'] = function (mysqli $conn, int $id) use ($adminDetail): ?array {
    $detail = $adminDetail($conn, $id);
    if ($detail === null) {
        return null;
    }
    $own = (string) ($conn->query('SELECT batch_no FROM medicine_batches WHERE batch_id = ' . $id)->fetch_row()[0] ?? '');
    $detail['subtitle'] = $own !== '' ? $own : 'STK-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT);
    foreach ($detail['sections'] as &$section) {
        if (isset($section['rows'])) {
            $section['rows'] = array_values(array_filter($section['rows'], fn($row) => $row[0] !== 'Batch number'));
        }
        // "Other Batches": columns are Batch, Batch No, Brand, Source,
        // Remaining, Expiry - drop Batch No and show Batch as STK-#####.
        if (isset($section['table']['headers'][1]) && $section['table']['headers'][1] === 'Batch No') {
            array_splice($section['table']['headers'], 1, 1);
            foreach ($section['table']['rows'] as &$tableRow) {
                $own = $tableRow[1] !== '—' ? $tableRow[1] : null;
                array_splice($tableRow, 1, 1);
                $tableRow[0] = $own ?? 'STK-' . str_pad(ltrim((string) $tableRow[0], '#'), 5, '0', STR_PAD_LEFT);
            }
            unset($tableRow);
        }
    }
    unset($section);
    return $detail;
};

return $def;

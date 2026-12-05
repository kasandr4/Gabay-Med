<?php
// pharmacist/includes/records/inventory.php
// Inventory View module for the PHARMACIST portal - 2026-09-24.
//
// pharmacist/inventory.php is rebuilt on the shared records engine
// (search, filters, sort, detail drawer, Generate Report / Export PDF).
// This wraps the admin portal's Medicines module
// (admin/includes/records/inventory.php, reused as-is) and adds what the
// old hand-built Inventory View had that the admin module doesn't:
//
//   * Medicine ID as the first column - the pharmacist looks IDs up here
//     when preparing a Medicine Price Update file (the template matches
//     rows by this ID). Exact-ID search already works (id_column).
//   * Batch Number - the automatic STK-##### reference of the medicine's
//     soonest-expiring open batch, same as the old page (stock_ref():
//     'STK-' + batch_id padded to 5), also searchable.
//   * A "Needs attention" filter + card: at or below minimum stock OR an
//     open batch expiring within the admin's Expiry Warning window
//     (expired ones included). That's exactly the union of the two counts
//     on the Pharmacist Dashboard's alert banner, which links here.
//   * A "Near expiry" filter: an open batch expiring within that window or
//     already expired - exactly what the Dashboard's Near Expiry card
//     counts (medicines, not batches), so the card links here.
//
// GENERIC / STRENGTH (2026-09-25):
//   * The Generic column, its "Generic Name" filter and the drawer's
//     Generic row are removed here. In this catalog the generic name is
//     the full medicine name repeated (the inventory import made one
//     medicine_names row per medicine), so the column only duplicated
//     Medicine. Search still matches it, harmlessly.
//   * Strength was blank for nearly every medicine because the strength
//     lives inside the name. The column (list, printed report and drawer)
//     now shows medicine_strength(): the stored strength if one was
//     entered, otherwise the dose read from the name - see
//     includes/medicine_strength.php. Nothing in the catalog is changed.
//   * The admin portal's own Medicines page is untouched.
//
// STATUS RULES now follow the engine / admin portal instead of the old
// page's own: low stock is "at or below minimum" (the old page used
// "below", which disagreed with the dashboard), and "expiring soon" uses
// the admin's Expiry Warning setting instead of a hard-coded 30 days.
//
// No scope restriction: inventory is hospital-wide and every pharmacist
// sees all of it, so nothing is added to base_where.

require_once __DIR__ . '/../../../includes/medicine_strength.php';

$def = require __DIR__ . '/../../../admin/includes/records/inventory.php';

$def['page'] = 'inventory.php';

// ---- Columns: drop Generic, compute Strength --------------------------
$def['columns'] = array_values(array_filter($def['columns'], fn($c) => $c['key'] !== 'generic'));
foreach ($def['columns'] as &$column) {
    if ($column['key'] === 'strength') {
        // 'medicine' (im.name) is selected on every row, and _id is the
        // medicine_id, so both halves of medicine_strength() are available.
        $column['compute'] = function (mysqli $conn, array $row): ?string {
            $stored = medicine_stored_strengths($conn)[(int) ($row['_id'] ?? 0)] ?? null;
            return medicine_strength($stored, $row['medicine'] ?? null);
        };
    }
}
unset($column);

$stkOfSoonestBatch = "(SELECT CONCAT('STK-', LPAD(b.batch_id, 5, '0')) FROM medicine_batches b
                       WHERE b.medicine_id = im.medicine_id AND b.units_remaining > 0
                       ORDER BY (b.expiry_date IS NULL), b.expiry_date ASC, b.batch_id ASC LIMIT 1)";

// Medicine ID is no longer a column (still searchable); the batch column is
// the batch FEFO dispenses next, with how many are left and its lot no.
// (2026-10-06, Inventory View v2).
$nextBatchOut = "(SELECT CONCAT('STK-', LPAD(b.batch_id, 5, '0'), ' · ', b.units_remaining, ' left',
                         IF(b.batch_no IS NULL OR b.batch_no = '', '', CONCAT(' · Lot ', b.batch_no)))
                  FROM medicine_batches b
                  WHERE b.medicine_id = im.medicine_id AND b.units_remaining > 0
                  ORDER BY (b.expiry_date IS NULL), b.expiry_date ASC, b.batch_id ASC LIMIT 1)";
$def['columns'][] = ['key' => 'batch_number', 'label' => 'Next Batch Out', 'sql' => $nextBatchOut];

$def['search']['cols'][] = "(SELECT GROUP_CONCAT(CONCAT('STK-', LPAD(b.batch_id, 5, '0'))) FROM medicine_batches b WHERE b.medicine_id = im.medicine_id)";
$def['search']['placeholder'] = 'Search medicine, brand, barcode, batch number or medicine ID...';

// ---- Filters: drop "Generic Name", add attention / near expiry -------
unset($def['filters']['generic']);

$def['filters'] = ['attention' => [
    'label'     => 'Needs Attention',
    'all_label' => 'All Medicines',
    'type'      => 'select',
    'options'   => ['yes' => 'Low stock or near expiry'],
    'where'     => function ($v, mysqli $conn) {
        return [
            "(im.current_stock <= im.minimum_stock
              OR EXISTS (SELECT 1 FROM medicine_batches b
                         WHERE b.medicine_id = im.medicine_id AND b.units_remaining > 0
                           AND b.expiry_date IS NOT NULL
                           AND b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY)))",
            'i',
            [inventory_expiry_warning_days($conn)],
        ];
    },
]] + ['near_expiry' => [
    'label'     => 'Near Expiry',
    'all_label' => 'Any Expiry Date',
    'type'      => 'select',
    'options'   => ['yes' => 'Expiring within the warning window, or expired'],
    'where'     => function ($v, mysqli $conn) {
        return [
            "EXISTS (SELECT 1 FROM medicine_batches b
                     WHERE b.medicine_id = im.medicine_id AND b.units_remaining > 0
                       AND b.expiry_date IS NOT NULL
                       AND b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY))",
            'i',
            [inventory_expiry_warning_days($conn)],
        ];
    },
]] + $def['filters'];

// "Needs Attention" card right after the total.
array_splice($def['metrics'], 1, 0, [[
    'key' => 'attention',
    'label' => 'Needs Attention',
    'preset' => ['attention' => 'yes'],
    'accent' => 'amber',
    'icon' => 'alert',
]]);

// ---- Detail drawer: no Generic, same Strength as the list ------------
$adminDetail = $def['detail'];
$def['detail'] = function (mysqli $conn, int $id) use ($adminDetail): ?array {
    $detail = $adminDetail($conn, $id);
    if ($detail === null) {
        return null;
    }
    $stored = medicine_stored_strengths($conn)[$id] ?? null;
    $strength = medicine_strength($stored, $detail['title'] ?? null);

    $detail['subtitle'] = $strength ?? '';
    foreach ($detail['sections'] as &$section) {
        if (($section['title'] ?? '') !== 'Medicine' || !isset($section['rows'])) {
            continue;
        }
        $rows = [];
        foreach ($section['rows'] as $row) {
            if ($row[0] === 'Generic') {
                continue;
            }
            if ($row[0] === 'Strength') {
                $row[1] = $strength;
            }
            $rows[] = $row;
        }
        $section['rows'] = $rows;
    }
    unset($section);
    return $detail;
};

return $def;

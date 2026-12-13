<?php
// pharmacist/includes/records/stock-issued.php
// Stock Issued module for the PHARMACIST portal - 2026-09-24.
//
// pharmacist/dispense-log.php is rebuilt on the shared records engine.
// This reuses the admin portal's Stock Issues module
// (admin/includes/records/stock-issued.php) - already a superset of the
// old Dispense Log (search, date range, reason and staff filters, batch
// info; paginated instead of the old 500-row cap) - pointing it at the
// pharmacist page and adding the automatic STK-##### Batch Number of the
// batch each issue drew from (blank for older log rows that predate batch
// tracking). No scope restriction: every pharmacist oversees all issues.

$def = require __DIR__ . '/../../../admin/includes/records/stock-issued.php';

$def['page'] = 'dispense-log.php';
$def['report_name'] = 'Stock Issued'; // My Reports tab + "Stock Issued as of ..." (2026-12-08)

$def['columns'][] = [
    'key' => 'batch_number',
    'label' => 'Batch Number',
    'sql' => "CASE WHEN l.batch_id IS NULL THEN NULL ELSE CONCAT('STK-', LPAD(l.batch_id, 5, '0')) END",
];
$def['search']['cols'][] = "CONCAT('STK-', LPAD(l.batch_id, 5, '0'))";

return $def;

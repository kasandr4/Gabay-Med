<?php
// pharmacist/record-stock-batch-actions.php
//
// RETIRED 2026-10-16 (panel revisions - "all stock enters through the
// Storage Inspector"): see record-stock-batch.php. Adding stock here would
// skip the inspection, so every request is refused and nothing is written.

require_once '../includes/auth_guard.php';
require_role('pharmacist');

http_response_code(410);
header('Content-Type: application/json');
echo json_encode([
    'success' => false,
    'error' => 'Stock can no longer be added here. Deliveries and donations are inspected by the Storage Inspector, then confirmed in Incoming Stock.',
]);
exit;

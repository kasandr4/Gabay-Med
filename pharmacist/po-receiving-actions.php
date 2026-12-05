<?php
// pharmacist/po-receiving-actions.php
//
// RETIRED (2026-09-24, Phase 4 of the receiving rework). This backend
// stocked in deliveries against a GabayMed Purchase Order record. Deliveries are
// now received ONLY through Record Stock Batch -> From Approved PO
// ("Use This Form" -> pr-stock-in-actions.php, or "Import File" ->
// stock-import-actions.php), so every request here - template download,
// upload parsing and confirm alike - is refused and nothing is written.
// Kept as a stub rather than deleted so a stale page or script calling it
// gets a clear answer instead of a 404. The previous implementation is in
// git history if it's ever needed.

require_once '../includes/auth_guard.php';
require_role('pharmacist');

http_response_code(410);
header('Content-Type: application/json');
echo json_encode([
    'success' => false,
    'error' => 'Receiving against a Purchase Order has been retired. Receive deliveries from Record Stock Batch > From Approved PO.',
]);
exit;

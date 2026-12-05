<?php
// pharmacist/backup-restore-actions.php
//
// REMOVED 2026-10-16 (panel revisions) together with the Backup & Archive
// page - see backup-restore.php. Archiving (and restoring) pharmacy data is
// no longer allowed, so every request is refused - even one sent directly,
// without the page.

require_once '../includes/auth_guard.php';
require_role('pharmacist');

header('Content-Type: application/json');
http_response_code(410);
echo json_encode(['success' => false, 'error' => 'Backup & Archive has been removed. Pharmacy data can no longer be archived.']);
exit;

<?php
// pharmacist/backup-export.php
//
// REMOVED 2026-10-16 (panel revisions) together with the Backup & Archive
// page - see backup-restore.php. Kept only as a redirect.

require_once '../includes/auth_guard.php';
require_role('pharmacist');

header('Location: dashboard.php');
exit;

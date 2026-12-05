<?php
// pharmacist/backup-restore.php
//
// REMOVED 2026-10-16 (panel revisions): the Backup & Archive page is gone.
// Inventory counts, the dispensing log and stock batches are still used by
// Inventory, FIFO / expiry tracking, the Consumption Report, Reorder
// Insights and the Audit Trail, so archiving them away (or resetting stock to
// zero) is no longer offered anywhere. Kept only as a redirect so an old
// bookmark lands on Home instead of an error. Safe to delete together with
// backup-export.php, backup-restore-actions.php and
// assets/css/pharmacist-backup-restore.css.

require_once '../includes/auth_guard.php';
require_role('pharmacist');

header('Location: dashboard.php');
exit;

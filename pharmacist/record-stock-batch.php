<?php
// pharmacist/record-stock-batch.php
//
// RETIRED 2026-10-16 (panel revisions - "all stock enters through the
// Storage Inspector"). This page let the pharmacist add stock by hand
// (Manual Stock), receive an approved purchase request (Use This Form) or
// import a delivery file - all WITHOUT an inspection. It was already out of
// the sidebar, but the page and its backends still worked if opened directly.
// Stock now enters only one way:
//   Storage Inspector -> inspects the delivery / donation (staff portal)
//   Pharmacist        -> confirms it in Incoming Stock (receipts-to-confirm.php)
// Old links land on Incoming Stock. The backends (record-stock-batch-
// actions.php, stock-import-actions.php, pr-stock-in-actions.php) refuse
// every request. Safe to delete all four together with po-receiving.php,
// po-receiving-actions.php and po-stock-in-actions.php.

require_once '../includes/auth_guard.php';
require_role('pharmacist');

header('Location: receipts-to-confirm.php');
exit;

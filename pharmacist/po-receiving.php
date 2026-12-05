<?php
// pharmacist/po-receiving.php
//
// RETIRED (2026-09-24, Phase 4 of the receiving rework). This was the
// standalone "receive a Purchase Order" page. Deliveries are now
// received ONLY through Record Stock Batch -> From Approved PO:
//   * Use This Form - receive an approved purchase request against the
//                     hardcopy PO / delivery invoice (pr-stock-in-actions.php)
//   * Import File   - the generic delivery-list drop zone
// No Purchase Orders are created in GabayMed any more (the Provincial
// Capitol role was removed - 064_remove_capitol.sql).
//
// Old links and bookmarks land on the right place instead of a dead page.
// The previous implementation is in git history if it's ever needed.

require_once '../includes/auth_guard.php';
require_role('pharmacist');

header('Location: receipts-to-confirm.php'); // 2026-10-16: Record Stock Batch retired too
exit;

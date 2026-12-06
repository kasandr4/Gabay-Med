<?php
// pharmacist/monthly-report-export.php
//
// RETIRED (2026-09-24). This exported the Monthly Inventory Report tab
// (Excel / print), which was removed when Reports was redesigned as a
// single overview page (reports.php). Monthly activity is now the Stock
// Movement section's "Monthly Summary - last 6 months" there. Old links
// and bookmarks land on it instead of a dead page. The previous
// implementation is in git history if it's ever needed.
// includes/monthly_report_helpers.php, used only by this export and the
// old tab, can be deleted.

require_once '../includes/auth_guard.php';
require_role('pharmacist');

header('Location: reports.php#stock-movement');
exit;

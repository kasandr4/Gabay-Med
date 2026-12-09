<?php
// pharmacist/monthly-report-export.php
//
// RETIRED (2026-09-24). This exported the Monthly Inventory Report tab
// (Excel / print), which was removed when Reports was redesigned as a
// single overview page (reports.php). Old links and bookmarks land on My
// Reports' Stock Issued tab (2026-12-08: the "Monthly Summary - last 6
// months" section it used to open was removed with the hub layout; Stock
// Issued opens on the current month). The previous implementation is in
// git history if it's ever needed.
// includes/monthly_report_helpers.php, used only by this export and the
// old tab, can be deleted.

require_once '../includes/auth_guard.php';
require_role('pharmacist');

header('Location: reports.php?tab=issued');
exit;

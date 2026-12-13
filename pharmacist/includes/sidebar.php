<?php
// pharmacist/includes/sidebar.php
// Reusable sidebar component for the Pharmacist Portal — mirrors
// admin/includes/sidebar.php (which itself mirrors doctor/includes/sidebar.php
// and patient/includes/sidebar.php), so all portals read as one application.
//
// REAL BACKEND (2026-07-27): the notification bell was UI-only (static
// placeholder count + hardcoded sample dropdown data) until now — same
// gap admin/includes/sidebar.php had, fixed the same way:
// get_unread_notification_count() for the badge here, and
// includes/notifications_api.php (new, mirrors admin's/doctor's) for the
// dropdown's list/mark-read/count actions below.
//
// login.php now routes role = 'pharmacist' to pharmacist/dashboard.php.
//
// COLLAPSIBLE (2026-09): on desktop widths the sidebar collapses to a slim
// icon rail with the panel button at its top (choice remembered per
// browser). Since 2026-12-13 the markup, CSS and JS are shared by every
// portal: includes/portal_sidebar.php (folding groups, scrolling menu, flyout).
//
// Usage: Set $current_page before including this file
// Example: $current_page = 'dashboard'; include 'includes/sidebar.php';

require_once __DIR__ . '/../../includes/notifications.php';
require_once __DIR__ . '/../../includes/sidebar_collapse.php';
require_once __DIR__ . '/../../includes/portal_sidebar.php';

// $conn is expected to already be available (every page including this
// sidebar also includes config/db.php first).
// Expired batches out of usable stock (2026-09-27, includes/expiry_sweep.php).
// Runs here so it happens on every page of this portal; at most once per
// request, and a single indexed lookup when nothing has expired.
require_once __DIR__ . '/../../includes/expiry_sweep.php';
if (isset($conn) && $conn instanceof mysqli) {
    run_expiry_sweep($conn);
}

$unread_count = 0;
if (isset($conn) && isset($_SESSION['user_id'])) {
    $unread_count = get_unread_notification_count($conn, $_SESSION['user_id']);
}

$pharmacistFirstName = $_SESSION['first_name'] ?? 'Head Pharmacist';
$pharmacistLastName  = $_SESSION['last_name'] ?? 'User';
$pharmacistFullName  = trim($pharmacistFirstName . ' ' . $pharmacistLastName);
$pharmacistInitial   = strtoupper(substr($pharmacistFirstName, 0, 1));
$pharmacistRoleLabel = $_SESSION['role_label'] ?? 'Head Pharmacist';

// Navigation grouped into titled sections, mirroring the Admin Portal
// sidebar's Main / Operations / Reports / Management layout — grouped here
// around the pharmacist's actual daily workflow instead.
//
// PIVOT (2026-07-17): Dispense Medicine removed — the portal tracks box-level
// stock movement, not per-patient/per-prescription dispensing.
//
// PIVOT (2026-07-26): Storage Exit Scan ("Stock Release") removed — the
// barcode-scan stock-out step is no longer part of the portal.
//
// Dispense Stock is handled by inventory-counting staff. Pharmacists retain
// read-only visibility through the Dispense Log below.
// Receipts waiting for the pharmacist (Storage Inspector, 2026-10-07).
$receiptsWaiting = 0;
if (isset($conn) && $conn instanceof mysqli) {
    $rwRes = @$conn->query("SELECT COUNT(*) FROM inspections WHERE status = 'waiting'");
    $receiptsWaiting = $rwRes ? (int) $rwRes->fetch_row()[0] : 0;
}

// Purchase requests waiting for review (2026-10-16 - Purchase Orders is now
// a tab on the same page).
$prWaiting = 0;
if (isset($conn) && $conn instanceof mysqli) {
    $pwRes = @$conn->query("SELECT COUNT(*) FROM purchase_requests WHERE status = 'open'");
    $prWaiting = $pwRes ? (int) $pwRes->fetch_row()[0] : 0;
}

$navigation = [
    [
        'title' => 'Main',
        'items' => [
            ['key' => 'dashboard', 'label' => 'Dashboard', 'href' => 'dashboard.php', 'icon' => 'dashboard'],
        ],
    ],
    [
        'title' => 'Stock Movement',
        'icon' => 'download',
        'items' => [
            // Inspected deliveries/donations waiting for confirmation (2026-10-07).
            ['key' => 'receipts-to-confirm', 'label' => 'Incoming Stock', 'href' => 'receipts-to-confirm.php', 'icon' => 'package', 'badge' => $receiptsWaiting],
            ['key' => 'medicine-catalog', 'label' => 'Medicine Catalog',       'href' => 'medicine-catalog.php', 'icon' => 'pill'],
            ['key' => 'medicine-price-update', 'label' => 'Medicine Price Update', 'href' => 'medicine-price-update.php', 'icon' => 'trending-up'],
        ],
    ],
    [
        'title' => 'Inventory',
        'icon' => 'box',
        'items' => [
            ['key' => 'inventory', 'label' => 'Inventory View', 'href' => 'inventory.php', 'icon' => 'box'],
            ['key' => 'expiry-tracking', 'label' => 'Expiry Tracking', 'href' => 'expiry-tracking.php', 'icon' => 'calendar'],
            ['key' => 'expired-medicines', 'label' => 'Expired Medicines', 'href' => 'expired-medicines.php', 'icon' => 'archive'],
            ['key' => 'reorder-insights', 'label' => 'Reorder Insights', 'href' => 'reorder-insights.php', 'icon' => 'trending-up'],
        ],
    ],
    [
        'title' => 'Procurement',
        'items' => [
            // One page with tabs (To review / With the Storage Inspector /
            // Received / Returned / Cancelled) - the separate Purchase
            // Orders item is gone (2026-10-16).
            ['key' => 'purchase-requests', 'label' => 'Purchase Requests', 'href' => 'purchase-requests.php', 'icon' => 'file-text', 'badge' => $prWaiting],
        ],
    ],
    [
        'title' => 'Inventory Count',
        'icon' => 'check-square',
        'items' => [
            ['key' => 'inventory-count', 'label' => 'Inventory Count', 'href' => 'inventory-count.php', 'icon' => 'check-square'],
            ['key' => 'inventory-count-history', 'label' => 'Assignment History', 'href' => 'inventory-count-history.php', 'icon' => 'history'],
        ],
    ],
    [
        'title' => 'Reports',
        'icon' => 'chart',
        'items' => [
            ['key' => 'reports', 'label' => 'My Reports', 'href' => 'reports.php', 'icon' => 'file-text'],
            ['key' => 'consumption-report', 'label' => 'Consumption Report', 'href' => 'consumption-report.php', 'icon' => 'trending-up'],
            ['key' => 'audit-trail', 'label' => 'Audit Trail', 'href' => 'audit-trail.php', 'icon' => 'history'],
            // Backup & Archive was removed (2026-10-16, panel revisions):
            // inventory counts, reports and stock batches stay in use, so
            // they are never archived away from the pages that read them.
        ],
    ],
];

// SVG icon templates (same stroke-based icon style used across every
// portal's sidebar, so icons look consistent even though 'pill', 'scan'
// and 'truck' are new to this portal).
$icons = [
    // Group icons for the folding menu (2026-12-13).
    'download'     => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><path d="M7 10l5 5 5-5"></path><path d="M12 15V3"></path>',
    'chart'        => '<path d="M3 3v18h18"></path><path d="M18 17V9"></path><path d="M13 17V5"></path><path d="M8 17v-3"></path>',
    'archive' => '<rect x="2" y="3" width="20" height="5" rx="1"></rect><path d="M4 8v11a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8"></path><line x1="10" y1="12" x2="14" y2="12"></line>',
    'dashboard'    => '<rect x="3" y="3" width="7" height="9"></rect><rect x="14" y="3" width="7" height="5"></rect><rect x="14" y="12" width="7" height="9"></rect><rect x="3" y="16" width="7" height="5"></rect>',
    'scan'         => '<path d="M3 7V5a2 2 0 0 1 2-2h2"></path><path d="M17 3h2a2 2 0 0 1 2 2v2"></path><path d="M21 17v2a2 2 0 0 1-2 2h-2"></path><path d="M7 21H5a2 2 0 0 1-2-2v-2"></path><line x1="7" y1="12" x2="17" y2="12"></line>',
    'box'          => '<path d="M21 8v13H3V8"></path><path d="M1 3h22v5H1z"></path><path d="M10 12h4"></path>',
    'truck'        => '<path d="M10 17h4V5H2v12h3"></path><path d="M20 17h2v-3.34a4 4 0 0 0-1.17-2.83L19 9h-5v8h1"></path><circle cx="7.5" cy="17.5" r="2.5"></circle><circle cx="17.5" cy="17.5" r="2.5"></circle>',
    'check-square' => '<polyline points="9 11 12 14 22 4"></polyline><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"></path>',
    'calendar'     => '<rect x="3" y="4" width="18" height="18" rx="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line>',
    'trending-up'  => '<polyline points="23 6 13.5 15.5 8.5 10.5 1 18"></polyline><polyline points="17 6 23 6 23 12"></polyline>',
    'history'      => '<path d="M3 12a9 9 0 1 0 3-6.7"></path><polyline points="3 3 3 9 9 9"></polyline><polyline points="12 7 12 12 15 14"></polyline>',
    'package'      => '<path d="M12 2 3 7l9 5 9-5-9-5Z"></path><path d="M3 7v10l9 5 9-5V7"></path><path d="M12 12v10"></path>',
    'pill'         => '<path d="M10.5 20.5 20.5 10.5a4.95 4.95 0 0 0-7-7l-10 10a4.95 4.95 0 0 0 7 7Z"></path><path d="m8.5 8.5 7 7"></path>',
    'file-text'    => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line>',
];
?>
<?php
// Current module for the highlight (also what stays visible when the sidebar is collapsed).
$sbActive = sidebar_active_key(sidebar_nav_keys($navigation), $current_page ?? '', ['dispense-log' => 'inventory', 'purchase-orders' => 'purchase-requests', 'record-stock-batch' => 'receipts-to-confirm', 'po-receiving' => 'receipts-to-confirm']);
// The sidebar itself: one shared renderer for every portal (2026-12-13,
// includes/portal_sidebar.php). This file only holds the menu data.
render_portal_sidebar([
    'family'       => 'portal',
    'portal_name'  => 'Head Pharmacist Portal',
    'navigation'   => $navigation,
    'icons'        => $icons,
    'active'       => $sbActive,
    'unread'       => $unread_count,
    'user'         => [
        'name'           => $pharmacistFullName,
        'initial'        => $pharmacistInitial,
        'role'           => $pharmacistRoleLabel,
        'profile_href'   => 'profile.php',
        'profile_active' => ($current_page ?? '') === 'profile',
    ],
]);
?>


<?php
// Critical-stock pop-up: REMOVED for the pharmacist (2026-10-16, panel
// revisions). The inventory staff raise the purchase requests, so the pop-up
// stays on their side (staff/includes/sidebar.php). The pharmacist still sees
// the "medicines below the reorder point" banner on Home, gets a bell
// notification when a medicine becomes critical, and reviews the staff's
// requests in Purchase Requests.
?>

<!-- Red outline on empty / invalid fields in every form (2026-09-30). -->
<script src="../assets/js/form-feedback.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/form-feedback.js') ?>" defer></script><!-- shake / sliding message / summary bar (2026-12-12) -->
<script src="../assets/js/search-clear.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/search-clear.js') ?>" defer></script><!-- search box X + dissolve (2026-12-13) -->
<script src="../assets/js/form-validate.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/form-validate.js') ?>" defer></script>
<!-- Phone / tablet layout fixes: wide tables scroll inside their card, no zoom-in on inputs (2026-10-18). -->
<script src="../assets/js/responsive-fixes.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/responsive-fixes.js') ?>" defer></script>
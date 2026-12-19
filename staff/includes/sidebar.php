<?php
// staff/includes/sidebar.php
// Reusable sidebar component for the Staff module, mirroring
// doctor/includes/sidebar.php's structure and CSS classes so it's visually
// consistent with the rest of GabayMed (staff pages already load
// doctor-dashboard.css for exactly this reason - no new styles needed here).
// COLLAPSIBLE (2026-09): on desktop widths the sidebar collapses to a slim
// icon rail with the panel button at its top (choice remembered per
// browser). Since 2026-12-13 the markup, CSS and JS are shared by every
// portal: includes/portal_sidebar.php (folding groups, scrolling menu, flyout).
//
// Usage: Set $current_page before including this file
// Example: $current_page = 'check-in'; include 'includes/sidebar.php';

require_once __DIR__ . '/../../includes/notifications.php';
require_once __DIR__ . '/../../includes/sidebar_collapse.php';
require_once __DIR__ . '/../../includes/portal_sidebar.php';
require_once __DIR__ . '/../../includes/schedule_conflicts.php';

// Fetch unread notification count for the bell badge.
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
$conflict_count = 0;
$idv_waiting = 0;
if (isset($conn) && isset($_SESSION['user_id'])) {
    $unread_count = get_unread_notification_count($conn, $_SESSION['user_id']);
    $conflict_count = count_schedule_conflicts($conn);
    // Online sign-ups waiting for the front desk's ID check (2026-10-14,
    // 058_signup_verification.sql) - the ID Verification badge.
    if (($_SESSION['staff_type'] ?? 'front_desk') === 'front_desk') {
        $idvRes = @$conn->query("SELECT COUNT(*) FROM registration_requests WHERE status = 'id_pending'");
        $idv_waiting = $idvRes ? (int) $idvRes->fetch_row()[0] : 0;
    }
}

// Ensure session variables are available
$staffFirstName = $_SESSION['first_name'] ?? '';
$staffLastName  = $_SESSION['last_name'] ?? '';
$staffFullName  = trim($staffFirstName . " " . $staffLastName);
$staffInitial   = strtoupper(substr($staffFirstName, 0, 1));

// Two unrelated jobs share the 'staff' role — see 013_staff_subtype.sql
// and includes/auth_guard.php's require_staff_type(). Each account only
// ever sees the nav section for their own job; the other job's pages are
// also blocked server-side by require_staff_type() on those pages
// themselves, so this isn't just a cosmetic hide — an account really
// can't reach the other section's pages even by typing the URL.
$staffType = $_SESSION['staff_type'] ?? 'front_desk';

$navigation = [];

if ($staffType === 'inventory') {
    // Dispense Medicines badge (2026-10-15): prescriptions / discharges with
    // at least one medicine still waiting to be given.
    $rxWaiting = 0;
    if (isset($conn) && $conn instanceof mysqli) {
        $rxRes = @$conn->query("SELECT (SELECT COUNT(DISTINCT consultation_id) FROM prescriptions WHERE status = 'pending')
                                     + (SELECT COUNT(DISTINCT confinement_id) FROM confinement_discharge_medications WHERE status = 'pending')");
        $rxWaiting = $rxRes ? (int) $rxRes->fetch_row()[0] : 0;
    }
    // Home sits in its own Main section (2026-12-13), like every other portal.
    $navigation['main'] = [
        'title' => 'Main',
        'items' => [
            ['key' => 'staff-dashboard', 'label' => 'Home', 'href' => 'dashboard.php', 'icon' => 'dashboard'],
        ],
    ];
    $navigation['inventory'] = [
        'title' => 'Inventory',
        'icon' => 'package',
        'items' => [
            ['key' => 'inventory-count', 'label' => 'Inventory Count', 'href' => 'inventory-count.php', 'icon' => 'check-square'],
            ['key' => 'submitted-inventory', 'label' => 'Submitted Inventory', 'href' => 'submitted-inventory.php', 'icon' => 'file-text'],
            ['key' => 'prescription-queue', 'label' => 'Dispense Medicines', 'href' => 'prescription-queue.php', 'icon' => 'pill', 'badge' => $rxWaiting],
            ['key' => 'restock-management', 'label' => 'Restock Management', 'href' => 'restock-management.php', 'icon' => 'file-text'],
        ],
    ];
} elseif ($staffType === 'storage_inspector') {
    // Storage Inspector (2026-10-07, 052_storage_inspector.sql): inspects
    // PO deliveries and donations, reports on them. Nothing else.
    $inspectWaiting = 0;
    if (isset($conn) && $conn instanceof mysqli) {
        require_once __DIR__ . '/../../includes/inspections.php';
        $inspectWaiting = count(inspection_tracker_rows($conn, true));
    }
    $navigation['main'] = [
        'title' => 'Main',
        'items' => [
            ['key' => 'inspector-dashboard', 'label' => 'Home', 'href' => 'inspector-dashboard.php', 'icon' => 'dashboard'],
        ],
    ];
    $navigation['inspection'] = [
        'title' => 'Inspection',
        'icon' => 'check-square',
        'items' => [
            ['key' => 'inspect-deliveries', 'label' => 'Inspect Deliveries', 'href' => 'inspect-deliveries.php', 'icon' => 'check-square', 'badge' => $inspectWaiting],
            ['key' => 'receive-donations', 'label' => 'Receive Donations', 'href' => 'receive-donations.php', 'icon' => 'user-plus'],
            ['key' => 'packaging', 'label' => 'Packaging', 'href' => 'packaging.php', 'icon' => 'package'],
            ['key' => 'inspection-history', 'label' => 'Inspection History', 'href' => 'inspection-history.php', 'icon' => 'file-text'],
            ['key' => 'inspection-reports', 'label' => 'Inspection Reports', 'href' => 'inspection-reports.php', 'icon' => 'file-text'],
        ],
    ];
} else {
    $navigation['main'] = [
        'title' => 'Main',
        'items' => [
            ['key' => 'front-desk-dashboard', 'label' => 'Home', 'href' => 'front-desk-dashboard.php', 'icon' => 'dashboard'],
            ['key' => 'check-in', 'label' => 'Patient Admission', 'href' => 'check-in.php', 'icon' => 'clock'],
            ['key' => 'walk-in', 'label' => 'Walk-In Booking', 'href' => 'walk-in.php', 'icon' => 'user-plus'],
            ['key' => 'id-verification', 'label' => 'ID Verification', 'href' => 'id-verification.php', 'icon' => 'check-square', 'badge' => $idv_waiting],
            // Renamed "Doctor Availability" (2026-10-15): it shows who's on duty, read-only.
            ['key' => 'schedule-conflicts', 'label' => 'Doctor Availability', 'href' => 'schedule-conflicts.php', 'icon' => 'clock'],
        ],
    ];
}
$navigation['common'] = [
    'title' => 'Account',
    'items' => [
        ['key' => 'my-info', 'label' => 'My Info', 'href' => 'my-info.php', 'icon' => 'user'],
    ],
];
// SVG icon templates
$icons = [
    'dashboard' => '<rect x="3" y="3" width="7" height="9"></rect><rect x="14" y="3" width="7" height="5"></rect><rect x="14" y="12" width="7" height="9"></rect><rect x="3" y="16" width="7" height="5"></rect>',
    'clock' => '<circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline>',
    'alert-triangle' => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line>',
    'user-plus' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><line x1="19" y1="8" x2="19" y2="14"></line><line x1="22" y1="11" x2="16" y2="11"></line>',
    'star' => '<polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"></polygon>',
    'package' => '<line x1="16.5" y1="9.4" x2="7.5" y2="4.21"></line><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"></path><polyline points="3.27 6.96 12 12.01 20.73 6.96"></polyline><line x1="12" y1="22.08" x2="12" y2="12"></line>',
    'check-square' => '<polyline points="9 11 12 14 22 4"></polyline><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"></path>',
    'scan' => '<path d="M3 7V5a2 2 0 0 1 2-2h2"></path><path d="M17 3h2a2 2 0 0 1 2 2v2"></path><path d="M21 17v2a2 2 0 0 1-2 2h-2"></path><path d="M7 21H5a2 2 0 0 1-2-2v-2"></path><line x1="7" y1="12" x2="17" y2="12"></line>',
    'user' => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle>',
    'pill' => '<path d="M10.5 20.5 3.5 13.5a4.95 4.95 0 1 1 7-7l7 7a4.95 4.95 0 1 1-7 7z"></path><line x1="8.5" y1="8.5" x2="15.5" y2="15.5"></line>',
    'file-text' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line>',
];
?>
<?php
// Current module for the highlight (also what stays visible when the sidebar is collapsed).
$sbActive = sidebar_active_key(sidebar_nav_keys($navigation), $current_page ?? '', ['dashboard' => 'staff-dashboard']);
// The sidebar itself: one shared renderer for every portal (2026-12-13,
// includes/portal_sidebar.php). This file only holds the menu data.
render_portal_sidebar([
    'family'       => 'portal',
    'portal_name'  => 'Staff Portal',
    'navigation'   => $navigation,
    'icons'        => $icons,
    'active'       => $sbActive,
    'unread'       => $unread_count,
    // Phone tab bar + phone layouts (2026-12-19), every staff job. The
    // rest of each menu is under More.
    'phone_tabs'   => $staffType === 'inventory'
        ? ['staff-dashboard' => 'Home', 'inventory-count' => 'Count', 'prescription-queue' => 'Dispense', 'restock-management' => 'Restock']
        : ($staffType === 'storage_inspector'
            ? ['inspector-dashboard' => 'Home', 'inspect-deliveries' => 'Inspect', 'receive-donations' => 'Donations', 'inspection-history' => 'History']
            : ['front-desk-dashboard' => 'Home', 'check-in' => 'Admission', 'walk-in' => 'Walk-in', 'id-verification' => 'ID check']),
    'user'         => [
        'name'    => $staffFullName,
        'initial' => $staffInitial,
        'role'    => $staffType === 'inventory' ? 'Pharmacy Staff' : ($staffType === 'storage_inspector' ? 'Storage Inspector' : 'Front Desk Staff'),
    ],
]);
?>


<?php
// Critical-stock pop-up for INVENTORY staff only (2026-09-29,
// includes/critical_stock.php) - they raise the purchase requests.
if ($staffType === 'inventory' && isset($conn) && $conn instanceof mysqli) {
    require_once __DIR__ . '/../../includes/critical_stock.php';
    $critWasShown = !empty($_SESSION['critical_stock_shown']);
    render_critical_stock_popup($conn, 'restock-management.php?view=new&from=warning', 'Go to Restock Management', true); // blind: no quantities; opens New Purchase Request (2026-12-06)
    // Inventory-count due-date reminder (2026-10-17, includes/count_due_reminder.php).
    // Waits for the next page when the critical-stock pop-up just opened.
    require_once __DIR__ . '/../../includes/count_due_reminder.php';
    render_count_due_popup($conn, (int) $_SESSION['user_id'], !$critWasShown && !empty($_SESSION['critical_stock_shown']));
}
?>

<!-- Red outline on empty / invalid fields in every form (2026-09-30). -->
<script src="../assets/js/form-feedback.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/form-feedback.js') ?>" defer></script><!-- shake / sliding message / summary bar (2026-12-12) -->
<script src="../assets/js/search-clear.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/search-clear.js') ?>" defer></script><!-- search box X + dissolve (2026-12-13) -->
<script src="../assets/js/form-validate.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/form-validate.js') ?>" defer></script>
<!-- Phone / tablet layout fixes: wide tables scroll inside their card, no zoom-in on inputs (2026-10-18). -->
<script src="../assets/js/responsive-fixes.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/responsive-fixes.js') ?>" defer></script>
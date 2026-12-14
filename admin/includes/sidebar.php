<?php
// admin/includes/sidebar.php
// Reusable sidebar component for the Admin/Pharmacist portal — mirrors the
// structure of doctor/includes/sidebar.php and patient/includes/sidebar.php
// so the three portals read as one application.
//
// REAL BACKEND (2026-07-27): the notification bell was UI-only (static
// placeholder count + hardcoded sample dropdown data) until now. Wired up
// the same way doctor/includes/sidebar.php already does it —
// get_unread_notification_count() for the badge here, and
// includes/notifications_api.php (new, mirrors doctor's) for the
// dropdown's list/mark-read/count actions below. Admin name still comes
// from $_SESSION as before.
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

// Unread landing-page messages (2026-12-14, includes/contact_messages.php).
require_once __DIR__ . '/../../includes/contact_messages.php';
$unreadMessages = (isset($conn) && $conn instanceof mysqli) ? cm_unread_count($conn) : 0;

$adminFirstName = $_SESSION['first_name'] ?? 'Admin';
$adminLastName  = $_SESSION['last_name'] ?? 'User';
$adminFullName  = trim($adminFirstName . ' ' . $adminLastName);
$adminInitial   = strtoupper(substr($adminFirstName, 0, 1));
$adminRoleLabel = $_SESSION['role_label'] ?? 'Administrator';

// Navigation grouped into titled sections, mirroring the Doctor Portal
// sidebar's MAIN / PATIENT CARE / FOLLOW-UP / REPORTS / ACCOUNT layout.
$navigation = [
    [
        'title' => 'Main',
        'items' => [
            ['key' => 'dashboard', 'label' => 'Dashboard', 'href' => 'dashboard.php', 'icon' => 'dashboard'],
            // Questions from the landing page's "Send a message" form (2026-12-14).
            ['key' => 'messages', 'label' => 'Messages', 'href' => 'messages.php', 'icon' => 'mail', 'badge' => $unreadMessages],
        ],
    ],
    // Records: the searchable/filterable/reportable module pages built on
    // the shared records engine (includes/admin_list.php). Added one per
    // checkpoint - Patients first (Checkpoint 2, 2026-09-22).
    [
        'title' => 'Records',
        'icon' => 'users',
        'items' => [
            ['key' => 'patients',               'label' => 'Patient Records',         'href' => 'patients.php',               'icon' => 'users'],
            ['key' => 'doctors',                'label' => 'Doctor Records',          'href' => 'doctors.php',                'icon' => 'doctor'],
            ['key' => 'appointments',           'label' => 'Appointment Records',     'href' => 'appointments.php',           'icon' => 'calendar'],
            ['key' => 'laboratory',             'label' => 'Laboratory Records',      'href' => 'laboratory.php',             'icon' => 'flask'],
        ],
    ],
    // Inventory spans four grains (medicine, batch, issue, request), each
    // with its own page - see admin/includes/records/inventory.php.
    [
        'title' => 'Inventory',
        'icon' => 'box',
        'items' => [
            ['key' => 'inventory',              'label' => 'Medicine Stock',          'href' => 'inventory.php',              'icon' => 'box'],
            ['key' => 'stock-batches',          'label' => 'Stock Batches',           'href' => 'stock-batches.php',          'icon' => 'box'],
            ['key' => 'stock-issued',           'label' => 'Stock Issued',            'href' => 'stock-issued.php',           'icon' => 'download'],
            ['key' => 'restock-requests',       'label' => 'Restock Requests',        'href' => 'restock-requests.php',       'icon' => 'file'],
        ],
    ],
    [
        'title' => 'Reports',
        'items' => [
            ['key' => 'reports', 'label' => 'Reports', 'href' => 'reports.php', 'icon' => 'chart'],
        ],
    ],
    [
        'title' => 'Management',
        'icon' => 'settings',
        'items' => [
            ['key' => 'user-management',  'label' => 'User Management',  'href' => 'user-management.php',  'icon' => 'users'],
            ['key' => 'doctor-schedule',  'label' => 'Doctor Schedules', 'href' => 'doctor-schedule.php',  'icon' => 'calendar'],
            // Lab test catalog, result-form fields and normal ranges (2026-10-14).
            ['key' => 'lab-tests',        'label' => 'Lab Tests',        'href' => 'lab-tests.php',        'icon' => 'flask'],
            ['key' => 'system-settings',  'label' => 'System Settings',  'href' => 'system-settings.php',  'icon' => 'settings'],
        ],
    ],
];

// SVG icon templates (same stroke-based icon style used across every
// portal's sidebar, so icons look consistent even though this set is new).
$icons = [
    'mail'         => '<rect x="2" y="4" width="20" height="16" rx="2"></rect><path d="m22 6-10 7L2 6"></path>',
    'dashboard'    => '<rect x="3" y="3" width="7" height="9"></rect><rect x="14" y="3" width="7" height="5"></rect><rect x="14" y="12" width="7" height="9"></rect><rect x="3" y="16" width="7" height="5"></rect>',
    'bed'          => '<path d="M2 4v16"></path><path d="M2 8h18a2 2 0 0 1 2 2v10"></path><path d="M2 17h20"></path><path d="M6 8v9"></path>',
    'box'          => '<path d="M21 8v13H3V8"></path><path d="M1 3h22v5H1z"></path><path d="M10 12h4"></path>',
    'truck'        => '<path d="M10 17h4V5H2v12h3"></path><path d="M20 17h2v-3.34a4 4 0 0 0-1.17-2.83L19 9h-5v8h1"></path><circle cx="7.5" cy="17.5" r="2.5"></circle><circle cx="17.5" cy="17.5" r="2.5"></circle>',
    'chart'        => '<path d="M3 3v18h18"></path><path d="M18 17V9"></path><path d="M13 17V5"></path><path d="M8 17v-3"></path>',
    'users'        => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path>',
    'user'         => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle>',
    // Doctor Records (Checkpoint 3): same stroke style as the rest of this set.
    // Laboratory Records (Checkpoint 5).
    // Inventory pages (Checkpoint 6).
    'download'     => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><path d="M7 10l5 5 5-5"></path><path d="M12 15V3"></path>',
    'file'         => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line>',
    'flask'        => '<path d="M9 2h6"></path><path d="M10 2v7L4 20a1 1 0 0 0 .9 1.5h14.2A1 1 0 0 0 20 20L14 9V2"></path>',
    'doctor'       => '<path d="M19 8v3a7 7 0 0 1-14 0V8"></path><line x1="12" y1="18" x2="12" y2="22"></line><line x1="8" y1="22" x2="16" y2="22"></line><path d="M12 2a3 3 0 0 0-3 3v3a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3z"></path>',
    'calendar'     => '<rect x="3" y="4" width="18" height="18" rx="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line>',
    'cancel-circle' => '<circle cx="12" cy="12" r="10"></circle><line x1="15" y1="9" x2="9" y2="15"></line><line x1="9" y1="9" x2="15" y2="15"></line>',
    'settings'     => '<circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path>',
];
?>
<?php
// Current module for the highlight (also what stays visible when the sidebar is collapsed).
$sbActive = sidebar_active_key(sidebar_nav_keys($navigation), $current_page ?? '', ['reschedule-history' => 'appointments', 'hospital-census' => 'reports', 'hospital-reports' => 'reports', 'inventory-reports' => 'reports']);
// The sidebar itself: one shared renderer for every portal (2026-12-13,
// includes/portal_sidebar.php). This file only holds the menu data.
render_portal_sidebar([
    'family'       => 'portal',
    'portal_name'  => 'Admin Portal',
    'navigation'   => $navigation,
    'icons'        => $icons,
    'active'       => $sbActive,
    'unread'       => $unread_count,
    'user'         => [
        'name'           => $adminFullName,
        'initial'        => $adminInitial,
        'role'           => $adminRoleLabel,
        'profile_href'   => 'profile.php',
        'profile_active' => ($current_page ?? '') === 'profile',
    ],
]);
?>


<!-- Red outline on empty / invalid fields in every form (2026-09-30). -->
<script src="../assets/js/form-feedback.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/form-feedback.js') ?>" defer></script><!-- shake / sliding message / summary bar (2026-12-12) -->
<script src="../assets/js/search-clear.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/search-clear.js') ?>" defer></script><!-- search box X + dissolve (2026-12-13) -->
<script src="../assets/js/form-validate.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/form-validate.js') ?>" defer></script>
<!-- Phone / tablet layout fixes: wide tables scroll inside their card, no zoom-in on inputs (2026-10-18). -->
<script src="../assets/js/responsive-fixes.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/responsive-fixes.js') ?>" defer></script>
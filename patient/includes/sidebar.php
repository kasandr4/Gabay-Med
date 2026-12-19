<?php
// patient/includes/sidebar.php
//
// Shared sidebar navigation for ALL patient-facing pages.
// Include this AFTER auth_guard.php has already run require_role('patient').
//
// COLLAPSIBLE (2026-09): on desktop widths the sidebar collapses to a slim
// icon rail with the panel button at its top (choice remembered per
// browser). Since 2026-12-13 the markup, CSS and JS are shared by every
// portal: includes/portal_sidebar.php (folding groups, scrolling menu, flyout).
//
// USAGE: set $active_page before including this file, so the matching
// nav item gets highlighted. Example:
//   $active_page = 'dashboard';
//   include 'includes/sidebar.php';

require_once __DIR__ . '/../../includes/notifications.php';
require_once __DIR__ . '/../../includes/sidebar_collapse.php';
require_once __DIR__ . '/../../includes/portal_sidebar.php';

if (!isset($active_page)) {
    $active_page = '';
}

// Fetch unread notification count for the bell badge.
// $conn is expected to already be available (every page including this
// sidebar also includes config/db.php first).
$unread_count = 0;
if (isset($conn) && isset($_SESSION['user_id'])) {
    $unread_count = get_unread_notification_count($conn, $_SESSION['user_id']);
}

// Confined patients shouldn't land on the normal Dashboard or start a new
// booking (dashboard.php and book-appointment.php both already enforce this
// server-side as a safety net). Here we just need to know the status so the
// sidebar can show a warning panel instead of letting those links navigate
// away — the actual page-level redirects stay in place for direct URL access.
$patient_confined = false;
if (isset($conn) && isset($_SESSION['user_id'])) {
    $stmt = $conn->prepare("SELECT status FROM users WHERE user_id = ?");
    $stmt->bind_param("i", $_SESSION['user_id']);
    $stmt->execute();
    $status_row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $patient_confined = ($status_row && $status_row['status'] === 'confined');
}
$restricted_while_confined = ['dashboard', 'book-appointment'];

// Each nav item: [label, link, page_key, icon]
// page_key is compared against $active_page to apply the "active" highlight.
// The icon (a key into $nav_icons below) is what stays visible when the
// sidebar is collapsed to its icon rail.
$nav_items = [
    ['Home',                'dashboard.php',         'dashboard',           'dashboard'],
    ['Book Appointment',    'book-appointment.php',  'book-appointment',    'calendar-plus'],
    ['Appointment History', 'appointment-history.php', 'appointment-history', 'history'],
    ['Prescriptions',       'prescriptions.php',     'prescriptions',       'pill'],
    ['Laboratory',          'lab-orders.php',        'lab-orders',          'flask'],
    ['My Confinement',      'confinement-dashboard.php', 'confinement',     'bed'],
    // Children under 18 booked for by this account (2026-10-12).
    ['My Family',           'family.php',            'family',              'users'],
    ['My Profile',          'profile.php',           'profile',             'user'],
];

// Stroke icons in the same style the staff portals' sidebars use.
$nav_icons = [
    'dashboard'     => '<rect x="3" y="3" width="7" height="9"></rect><rect x="14" y="3" width="7" height="5"></rect><rect x="14" y="12" width="7" height="9"></rect><rect x="3" y="16" width="7" height="5"></rect>',
    'calendar-plus' => '<rect x="3" y="4" width="18" height="18" rx="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line><line x1="12" y1="14" x2="12" y2="18"></line><line x1="10" y1="16" x2="14" y2="16"></line>',
    'history'       => '<path d="M3 12a9 9 0 1 0 3-6.7"></path><polyline points="3 3 3 9 9 9"></polyline><polyline points="12 7 12 12 15 14"></polyline>',
    'pill'          => '<path d="M10.5 20.5 20.5 10.5a4.95 4.95 0 0 0-7-7l-10 10a4.95 4.95 0 0 0 7 7Z"></path><path d="m8.5 8.5 7 7"></path>',
    'flask'         => '<path d="M9 3h6"></path><path d="M10 3v6L4.5 19a1.5 1.5 0 0 0 1.3 2.2h12.4a1.5 1.5 0 0 0 1.3-2.2L14 9V3"></path><line x1="7.5" y1="14" x2="16.5" y2="14"></line>',
    'bed'           => '<path d="M3 20v-8a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v8"></path><path d="M3 16h18"></path><path d="M6 10V7a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v3"></path>',
    'users'         => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path>',
    'user'          => '<circle cx="12" cy="8" r="4"></circle><path d="M4 21v-1a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v1"></path>',
];
?>
<?php
// Current module for the highlight (also what stays visible when the sidebar is collapsed).
$sbNavKeys = [];
foreach ($nav_items as $sbItem) {
    $sbNavKeys[$sbItem[2]] = $sbItem[1];
}
$sbActive = sidebar_active_key($sbNavKeys, $active_page ?? '', ['appointment-detail' => 'appointment-history', 'lab-result' => 'lab-orders', 'confinement-dashboard' => 'confinement']);
// The sidebar itself: one shared renderer for every portal (2026-12-13,
// includes/portal_sidebar.php). The patient menu stays a plain list of
// links ('flat'); a confined patient's Home / Book Appointment show the
// warning panel below instead of navigating.
$sbNav = [['title' => '', 'items' => []]];
foreach ($nav_items as [$label, $link, $key, $icon]) {
    $item = ['key' => $key, 'label' => $label, 'href' => $link, 'icon' => $icon];
    if ($patient_confined && in_array($key, $restricted_while_confined, true)) {
        $item['attrs'] = ['onclick' => "return showConfinedWarning(event, '" . addslashes($label) . "')"];
    }
    $sbNav[0]['items'][] = $item;
}
render_portal_sidebar([
    'family'       => 'patient',
    'portal_name'  => 'GabayMed',
    'mobile_title' => 'GabayMed',
    'navigation'   => $sbNav,
    'icons'        => $nav_icons,
    'active'       => $sbActive,
    'unread'       => $unread_count,
    'flat'         => true,
    // Phone tab bar + phone layouts (2026-12-19). A confined patient can't
    // book, so their bar leads with My Confinement instead.
    'phone_tabs'   => $patient_confined
        ? ['confinement' => 'My stay', 'appointment-history' => 'Visits', 'prescriptions' => 'Medicines', 'lab-orders' => 'Lab']
        : ['dashboard' => 'Home', 'book-appointment' => 'Book', 'appointment-history' => 'Visits', 'prescriptions' => 'Medicines'],
    'user'         => [
        'name'    => $_SESSION['first_name'] . ' ' . $_SESSION['last_name'],
        'initial' => strtoupper(substr($_SESSION['first_name'], 0, 1)),
        'role'    => 'Patient',
    ],
]);
?>

<?php if ($patient_confined): ?>
    <!-- Warning panel shown instead of navigating, when a confined patient
         clicks Dashboard or Book Appointment from the sidebar. -->
    <div class="confined-warning-backdrop" id="confined-warning-backdrop">
        <div class="confined-warning-panel">
            <svg class="confined-warning-icon" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                <circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="2" />
                <path d="M12 8v4m0 4h.01" stroke="currentColor" stroke-width="2" stroke-linecap="round" />
            </svg>
            <div class="confined-warning-title" id="confined-warning-title">Not available right now</div>
            <p class="confined-warning-text">
                You're currently confined, so this section isn't available while you're admitted.
                Check <strong>My Confinement</strong> for your room, attending doctor, and progress notes.
            </p>
            <div class="confined-warning-actions">
                <button type="button" class="btn btn-secondary" onclick="closeConfinedWarning()">Cancel</button>
                <a href="confinement-dashboard.php" class="btn btn-primary">Go to My Confinement</a>
            </div>
        </div>
    </div>
    <style>
        .confined-warning-backdrop {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.45);
            align-items: center;
            justify-content: center;
            z-index: 1000;
        }

        .confined-warning-backdrop.panel-visible {
            display: flex;
        }

        .confined-warning-panel {
            background: var(--white);
            border-radius: 14px;
            padding: 32px;
            max-width: 400px;
            width: 90%;
            text-align: center;
        }

        .confined-warning-icon {
            width: 40px;
            height: 40px;
            margin: 0 auto 14px;
            color: var(--amber-text, var(--gm-amber-700));
        }

        .confined-warning-title {
            font-size: 18px;
            font-weight: 800;
            color: var(--text-dark);
            margin-bottom: 10px;
        }

        .confined-warning-text {
            font-size: 14px;
            color: var(--text-muted);
            line-height: 1.6;
            margin-bottom: 22px;
        }

        .confined-warning-actions {
            display: flex;
            gap: 10px;
            justify-content: center;
        }
    </style>
<?php endif; ?>

<script>
    <?php if ($patient_confined): ?>

        function showConfinedWarning(event, label) {
            event.preventDefault();
            document.getElementById('confined-warning-title').textContent = label + " isn't available right now";
            document.getElementById('confined-warning-backdrop').classList.add('panel-visible');
            return false;
        }

        function closeConfinedWarning() {
            document.getElementById('confined-warning-backdrop').classList.remove('panel-visible');
        }
    <?php endif; ?>
</script>

<?php // The phone menu toggle lives in assets/js/portal-sidebar.js (window.toggleSidebar kept for old callers). ?>

<!-- Red outline on empty / invalid fields in every form (2026-09-30). -->
<script src="../assets/js/form-feedback.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/form-feedback.js') ?>" defer></script><!-- shake / sliding message / summary bar (2026-12-12) -->
<script src="../assets/js/search-clear.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/search-clear.js') ?>" defer></script><!-- search box X + dissolve (2026-12-13) -->
<script src="../assets/js/form-validate.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/form-validate.js') ?>" defer></script>
<!-- Phone / tablet layout fixes: wide tables scroll inside their card, no zoom-in on inputs (2026-10-18). -->
<script src="../assets/js/responsive-fixes.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/responsive-fixes.js') ?>" defer></script>
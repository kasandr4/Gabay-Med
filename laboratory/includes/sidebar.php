<?php
// laboratory/includes/sidebar.php
// Sidebar for the Laboratory portal (2026-09-23). Laboratory used to be a
// third staff_type squeezed into the Staff portal (025_lab_order_queue_
// and_lab_staff_type.sql); it's its own role now (035/036), so it gets
// its own folder and sidebar.
//
// Built from staff/includes/sidebar.php, so it keeps the collapsible rail (includes/sidebar_collapse.php) that
// every current portal has. Differences from the staff one: no schedule-
// conflict badge query (front-desk only - lab has no reason to run it on
// every page load) and the user card shows the tech's assigned section.
//
// Usage: set $current_page before including this file.
//
// RESULT FORMS (2026-10-14, 056_lab_results.sql): "To Verify" (results
// waiting for the pathologist - with a count badge for pathologists, who
// are the only ones who can verify) and "Released Results". The user card
// shows the position (Medical Technologist / Pathologist) as well.

require_once __DIR__ . '/../../includes/notifications.php';
require_once __DIR__ . '/../../includes/sidebar_collapse.php';
require_once __DIR__ . '/../../includes/lab_sections.php';
require_once __DIR__ . '/../../includes/lab_results.php';

$unread_count = 0;
$labSectionName = null;
$labPosition = 'medtech';
$toVerifyCount = 0;
if (isset($conn) && isset($_SESSION['user_id'])) {
    $unread_count = get_unread_notification_count($conn, $_SESSION['user_id']);

    // Same lookup the queue uses (includes/lab_sections.php), read fresh
    // every page so an admin reassignment shows straight away, and so the
    // label can never disagree with what the queue is actually filtering
    // on (e.g. a deactivated section falls back to All Sections in both).
    $labSection = get_lab_user_section($conn, (int) $_SESSION['user_id']);
    $labSectionName = $labSection['name'] ?? null;

    $labPosition = lab_user_position($conn, (int) $_SESSION['user_id']);
    if ($labPosition === 'pathologist') {
        $toVerifyCount = (int) $conn->query("SELECT COUNT(*) FROM lab_orders WHERE status = 'for_verification'")->fetch_row()[0];
    }
}

$staffFirstName = $_SESSION['first_name'] ?? '';
$staffLastName  = $_SESSION['last_name'] ?? '';
$staffFullName  = trim($staffFirstName . " " . $staffLastName);
$staffInitial   = strtoupper(substr($staffFirstName, 0, 1));
$staffRoleLabel = lab_position_label($labPosition) . ' · ' . ($labPosition === 'pathologist' ? 'All Sections' : ($labSectionName ?? 'All Sections'));

$navigation = [
    'laboratory' => [
        'title' => 'Laboratory',
        'items' => [
            ['key' => 'queue', 'label' => 'Lab Queue', 'href' => 'queue.php', 'icon' => 'file-text'],
            ['key' => 'verify', 'label' => 'To Verify', 'href' => 'verify.php', 'icon' => 'check', 'badge' => $toVerifyCount],
            ['key' => 'released', 'label' => 'Released Results', 'href' => 'released.php', 'icon' => 'flask'],
        ],
    ],
    'common' => [
        'title' => 'Account',
        'items' => [
            ['key' => 'my-info', 'label' => 'My Info', 'href' => 'my-info.php', 'icon' => 'user'],
        ],
    ],
];

// SVG icon templates
$icons = [
    'user' => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle>',
    'check' => '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline>',
    'flask' => '<path d="M9 2h6"></path><path d="M10 2v7L4 20a1 1 0 0 0 .9 1.5h14.2A1 1 0 0 0 20 20L14 9V2"></path>',
    'file-text' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line>',
];
?>
<?php
// Current module for the highlight (also what stays visible when the sidebar is collapsed).
$sbActive = sidebar_active_key(sidebar_nav_keys($navigation), $current_page ?? '', ['result' => 'queue', 'result-entry' => 'queue']);
sidebar_collapse_head('portal'); ?>
<!-- Mobile top navigation bar (hidden on desktop; shows hamburger + brand + notifications) -->
<header class="mobile-topbar" id="mobileTopbar">
    <button class="sidebar-toggle" id="sidebarToggle" type="button" aria-label="Open menu" aria-expanded="false" aria-controls="sidebar">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <line x1="3" y1="6" x2="21" y2="6"></line>
            <line x1="3" y1="12" x2="21" y2="12"></line>
            <line x1="3" y1="18" x2="21" y2="18"></line>
        </svg>
    </button>

    <div class="mobile-topbar-brand">
        <img src="../logo-icon.png" alt="GabayMed logo" class="mobile-topbar-logo">
        <span class="mobile-topbar-title">Laboratory Portal</span>
    </div>

    <button class="bell-btn" type="button" onclick="toggleNotifications()" aria-label="Notifications">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"></path>
            <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
        </svg>
        <?php if ($unread_count > 0): ?>
            <span class="bell-badge"><?= $unread_count > 9 ? '9+' : $unread_count ?></span>
        <?php endif; ?>
    </button>
</header>

<!-- Overlay shown behind the sidebar on mobile -->
<div class="sidebar-overlay" id="sidebarOverlay"></div>

<!-- Sidebar -->
<aside class="sidebar" id="sidebar">
    <?php sidebar_collapse_toggle(); ?>

    <div class="sidebar-top">
        <div class="brand">
            <img src="../logo-icon.png" alt="GabayMed logo" class="brand-logo">
            <span class="brand-name">Laboratory Portal</span>
        </div>
        <button class="bell-btn bell-btn-desktop" type="button" onclick="toggleNotifications()" aria-label="Notifications">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"></path>
                <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
            </svg>
            <?php if ($unread_count > 0): ?>
                <span class="bell-badge"><?= $unread_count > 9 ? '9+' : $unread_count ?></span>
            <?php endif; ?>
        </button>
    </div>

    <nav class="sidebar-nav">
        <?php foreach ($navigation as $section) : ?>
            <div class="nav-section-group">
                <div class="nav-section-title"><?php echo $section['title']; ?></div>
                <ul class="nav-section-list">
                    <?php foreach ($section['items'] as $item) : ?>
                        <?php $isActive = ($sbActive !== '' && $sbActive === $item['key']) ? 'active' : ''; ?>
                        <li>
                            <a href="<?php echo htmlspecialchars($item['href']); ?>" class="nav-link <?php echo $isActive; ?>" <?php echo $isActive ? ' aria-current="page"' : ''; ?> title="<?php echo htmlspecialchars($item['label']); ?>" aria-label="<?php echo htmlspecialchars($item['label']); ?>">
                                <svg class="nav-icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <?php echo $icons[$item['icon']] ?? ''; ?>
                                </svg>
                                <span class="nav-label"><?php echo htmlspecialchars($item['label']); ?></span>
                                <?php if (!empty($item['badge'])): ?>
                                    <span class="nav-badge"><?php echo $item['badge'] > 9 ? '9+' : (int) $item['badge']; ?></span>
                                <?php endif; ?>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endforeach; ?>
    </nav>

    <div class="sidebar-bottom">
        <div class="user-card" title="<?php echo htmlspecialchars($staffFullName); ?>">
            <div class="user-avatar"><?php echo htmlspecialchars($staffInitial); ?></div>
            <div class="user-info">
                <span class="user-name"><?php echo htmlspecialchars($staffFullName); ?></span>
                <span class="user-role"><?php echo htmlspecialchars($staffRoleLabel); ?></span>
            </div>
        </div>
        <a href="../logout.php" class="logout-btn" title="Log Out" aria-label="Log Out">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
                <polyline points="16 17 21 12 16 7"></polyline>
                <line x1="21" y1="12" x2="9" y2="12"></line>
            </svg>
            <span class="logout-label">Log Out</span>
        </a>
        <?php // Privacy Notice / Terms of Use line (2026-12-06).
        require_once __DIR__ . '/../../includes/legal_links.php';
        render_legal_links(); ?>
    </div>
</aside>

<?php
// Notification bell panel (2026-10-18 redesign) - shared by every portal:
// includes/notification_panel.php + assets/css/notifications.css.
require_once __DIR__ . '/../../includes/notification_panel.php';
render_notification_panel();
?>

<?php sidebar_collapse_script(); ?>


<!-- Red outline on empty / invalid fields in every form (2026-09-30). -->
<script src="../assets/js/form-feedback.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/form-feedback.js') ?>" defer></script><!-- shake / sliding message / summary bar (2026-12-12) -->
<script src="../assets/js/search-clear.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/search-clear.js') ?>" defer></script><!-- search box X + dissolve (2026-12-13) -->
<script src="../assets/js/form-validate.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/form-validate.js') ?>" defer></script>
<!-- Phone / tablet layout fixes: wide tables scroll inside their card, no zoom-in on inputs (2026-10-18). -->
<script src="../assets/js/responsive-fixes.js?v=<?= @filemtime(__DIR__ . '/../../assets/js/responsive-fixes.js') ?>" defer></script>
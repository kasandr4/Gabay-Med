<?php
// admin/user-management.php
// Module — User Management.
//
// 2026-12-05 redesign: the list runs on the shared records engine
// (includes/admin_list*.php) through the 'users' / 'users-archived' modules
// (admin/includes/user-management-module.php), so it has the same grid
// filter bar (Search + Reset / Apply, then Role, Department, Status, Date
// Registered with the month-name picker, Sort by), the same stat cards,
// pagination, Generate Report / Export PDF and the same floating details
// panel as Patient Records. Filtering happens on the server (GET), so every
// filtered view is a real URL.
//
// Kept from before: the role tabs, the Active / Archived choice (one dropdown
// at the end of the role-tab row since 2026-12-05, same ?view=archived), the table
// with its row menu, the Add / Edit / Set status / Deactivate / Archive /
// Restore pop-ups (assets/js/user-management.js), and the activity, role
// and status cards at the bottom. Every change goes through
// admin/user-management-actions.php.
//
// Add User: the username is made by the server from the name and role (the
// form shows a live preview) and the temporary password is generated on
// save; both are shown ONCE in the "Account created" pop-up and emailed when
// the user has an email. Reset Password works the same way. The user must
// choose their own password at next sign-in (change-password.php).
//
// Closure requests (2026-12-06): a third choice in the view dropdown
// (?view=closures, module 'user-closures', admin/includes/records/user-closures.php)
// lists patients' "Close my account" requests (includes/account_closure.php)
// with the same filter bar and floating panel. Approve archives the account
// with um_archive_user(); Reject keeps it open with a reason. The dropdown's
// number on that option is how many are pending.

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once 'includes/user-management-data.php';
require_once '../includes/admin_list_ui.php';
require_once '../includes/csrf.php';
require_once '../includes/registration.php';

// Old links (dashboard Quick Actions: ?tab=doctors&action=add) -> the role filter.
$tabToRole = ['patients' => 'patient', 'doctors' => 'doctor', 'pharmacists' => 'pharmacist', 'administrators' => 'admin', 'staff' => 'staff', 'laboratory' => 'laboratory'];
$get = $_GET;
if (isset($get['tab']) && !isset($get['role'])) {
    $get['role'] = $tabToRole[$get['tab']] ?? '';
}
unset($get['tab']);

$currentView = in_array($get['view'] ?? '', ['archived', 'closures'], true) ? $get['view'] : 'active';
$activeModule = al_load_module('users');
$module = ['active' => $activeModule, 'archived' => al_load_module('users-archived'), 'closures' => al_load_module('user-closures')][$currentView];
$isClosuresView = $currentView === 'closures';
if ($isClosuresView) {
    unset($get['role']); // closure requests are all patients
}
if (!$module || !$activeModule) {
    http_response_code(500);
    exit('The User Management module is not installed.');
}

$state = al_state($conn, $module, $get);
$total = al_count($conn, $module, $state);
$pages = max(1, (int) ceil($total / AL_PER_PAGE));
if ($state['page'] > $pages) {
    $state['page'] = $pages;
}
$pageRows = al_rows($conn, $module, $state, AL_PER_PAGE, ($state['page'] - 1) * AL_PER_PAGE);
// The closures view draws the engine's own table; the user views their own.
$users = $isClosuresView ? [] : um_fetch_users_by_ids($conn, array_column($pageRows, '_id'));

$csrfToken = csrf_token();
$today = date('F j, Y');

// Departments / lab sections for the Add / Edit form.
// Every department (2026-12-08): Surgery and Anesthesiology aren't bookable
// by patients (departments.is_active = 0) but still have doctors, so they
// must be choosable here - marked "not bookable".
$departments = $conn->query("SELECT department_id, department_name, is_active FROM departments ORDER BY department_name")->fetch_all(MYSQLI_ASSOC);
$labSections = $conn->query("SELECT section_id, name FROM lab_sections WHERE is_active = 1 ORDER BY sort_order, name")->fetch_all(MYSQLI_ASSOC);

// Role tabs: links that keep the other filters; counts use the same query.
$baseParams = $isClosuresView ? [] : al_state_params($state);
unset($baseParams['role']);
$tabs = [['role' => '', 'label' => 'All Users']];
foreach (['patient' => 'Patients', 'doctor' => 'Doctors', 'pharmacist' => 'Head Pharmacists', 'admin' => 'Administrators', 'staff' => 'Hospital Staff', 'laboratory' => 'Laboratory'] as $r => $l) {
    $tabs[] = ['role' => $r, 'label' => $l];
}
foreach ($tabs as &$t) {
    $params = $baseParams + ($t['role'] !== '' ? ['role' => $t['role']] : []);
    $tabModule = $isClosuresView ? $activeModule : $module;
    $t['href'] = al_page_url($tabModule, $params);
    $t['count'] = al_count($conn, $tabModule, al_state($conn, $tabModule, $params));
    $t['active'] = !$isClosuresView && ($state['filters']['role'] ?? '') === $t['role'];
}
unset($t);

// Active / Archived dropdown (2026-12-05): same ?view=archived parameter
// as the old tabs. Each option keeps the selected role tab, search and
// filters, and counts the current role tab (with those filters) in that view.
$archivedModule = al_load_module('users-archived');
$viewParams = $isClosuresView ? [] : al_state_params($state);
$viewOptions = [];
foreach (['active' => $activeModule, 'archived' => $archivedModule] as $vKey => $vModule) {
    $viewOptions[$vKey] = [
        'label' => $vKey === 'archived' ? 'Archived' : 'Active',
        'href'  => al_page_url($vModule, $viewParams),
        'count' => $vKey === $currentView ? $total : al_count($conn, $vModule, al_state($conn, $vModule, $viewParams)),
    ];
}
// Closure requests: opens on its own (no role / filters carried over);
// the number is the PENDING requests.
$closuresModule = al_load_module('user-closures');
if ($closuresModule) {
    $viewOptions['closures'] = [
        'label' => 'Closure requests',
        'href'  => al_page_url($closuresModule, []),
        'count' => al_count($conn, $closuresModule, al_state($conn, $closuresModule, ['status' => 'pending'])),
    ];
}
$isArchivedView = $currentView === 'archived';
// Archived view: the date column is when the account was archived.
$dateHeading = $isArchivedView ? 'Archived on' : 'Date Registered';

// ---- Bottom cards: always the active roster ----
$activeUsers = um_fetch_users($conn, false);
$totalUsers = count($activeUsers);
$countByRole = ['patient' => 0, 'doctor' => 0, 'pharmacist' => 0, 'admin' => 0, 'staff' => 0, 'laboratory' => 0];
$countByStatus = ['active' => 0, 'pending' => 0, 'blocked' => 0, 'confined' => 0, 'deceased' => 0, 'deactivated' => 0];
foreach ($activeUsers as $u) {
    $countByRole[$u['role']] = ($countByRole[$u['role']] ?? 0) + 1;
    $countByStatus[$u['status_key']] = ($countByStatus[$u['status_key']] ?? 0) + 1;
}
$roleDistribution = [];
foreach ($countByRole as $role => $count) {
    $roleDistribution[] = [
        'label' => UM_ROLE_LABELS[$role] ?? ucfirst($role),
        'pct'   => $totalUsers > 0 ? round(($count / $totalUsers) * 100) : 0,
    ];
}
$activePct = $totalUsers > 0 ? round(($countByStatus['active'] / $totalUsers) * 100) : 0;

// Recent sign-ins / sign-outs (audit_log, module 'auth').
$recentActivity = [];
$activityResult = $conn->query(
    "SELECT CONCAT(u.first_name, ' ', u.last_name) AS full_name, u.role, al.action, al.logged_at
     FROM audit_log al JOIN users u ON u.user_id = al.user_id
     WHERE al.module = 'auth' AND al.action IN ('login', 'logout')
     ORDER BY al.logged_at DESC LIMIT 8"
);
while ($row = $activityResult->fetch_assoc()) {
    $recentActivity[] = [
        'text' => $row['full_name'] . ' (' . (UM_ROLE_LABELS[$row['role']] ?? ucfirst($row['role'])) . ') ' . ($row['action'] === 'login' ? 'signed in' : 'signed out'),
        'time' => date('g:i A, M j', strtotime($row['logged_at'])),
    ];
}

$current_page = 'user-management';
$x = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>User Management - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-list.css?v=<?= @filemtime(__DIR__ . '/../assets/css/admin-list.css') ?>">
    <link rel="stylesheet" href="../assets/css/user-management.css?v=<?= @filemtime(__DIR__ . '/../assets/css/user-management.css') ?>">
</head>

<body>

    <input type="hidden" id="umCsrfToken" value="<?= $x($csrfToken) ?>">

    <div class="app-shell">

        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content">

            <header class="page-header">
                <div>
                    <h1>User Management</h1>
                    <p class="page-subtitle">Manage hospital users.</p>
                </div>
                <div class="header-actions um-header-actions">
                    <span class="header-date"><?= $x($today) ?></span>
                    <button class="btn btn-primary" type="button" id="umAddUserBtn">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                            <circle cx="8.5" cy="7" r="4"></circle>
                            <line x1="20" y1="8" x2="20" y2="14"></line>
                            <line x1="23" y1="11" x2="17" y2="11"></line>
                        </svg>
                        Add User
                    </button>
                </div>
            </header>

            <!-- Stat cards: the active roster, same cards as the other record pages. -->
            <?= al_render_metrics($conn, $activeModule, $currentView === 'active' ? $state : al_state($conn, $activeModule, [])) ?>

            <section class="card al-card">

                <div class="tabs-container um-tabs">
                    <?php if ($isClosuresView): ?>
                        <p class="um-closures-heading"><strong>Account closure requests</strong> &middot; patients who asked for their login to be closed. Approving archives the account; medical records are kept.</p>
                    <?php else: ?>
                    <nav class="tabs-nav" aria-label="Role">
                        <?php foreach ($tabs as $t): ?>
                            <a class="tab-btn<?= $t['active'] ? ' active' : '' ?>" href="<?= $x($t['href']) ?>" <?= $t['active'] ? 'aria-current="page"' : '' ?>>
                                <?= $x($t['label']) ?> <span class="um-tab-count"><?= (int) $t['count'] ?></span>
                            </a>
                        <?php endforeach; ?>
                    </nav>
                    <?php endif; ?>
                    <!-- Active / Archived. <details> opens without JS;
                         user-management.js adds Esc / click-outside / arrow keys. -->
                    <details class="um-view-dd um-view-<?= $x($currentView) ?>" id="umViewDd">
                        <summary class="um-view-dd-btn" aria-label="Show <?= $x($viewOptions[$currentView]['label']) ?> users (<?= (int) $viewOptions[$currentView]['count'] ?>). Change view">
                            <span class="um-view-dot" aria-hidden="true"></span>
                            <span><?= $x($viewOptions[$currentView]['label']) ?> &middot; <?= (int) $viewOptions[$currentView]['count'] ?></span>
                            <svg class="um-view-caret" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"></polyline></svg>
                        </summary>
                        <ul class="um-view-menu" role="menu" aria-label="Account view">
                            <?php foreach ($viewOptions as $vKey => $opt): ?>
                                <li role="none">
                                    <a role="menuitemradio" aria-checked="<?= $vKey === $currentView ? 'true' : 'false' ?>"
                                        class="um-view-item um-view-item-<?= $x($vKey) ?><?= $vKey === $currentView ? ' is-selected' : '' ?>"
                                        href="<?= $x($opt['href']) ?>">
                                        <span class="um-view-dot" aria-hidden="true"></span>
                                        <span class="um-view-item-label"><?= $x($opt['label']) ?></span>
                                        <span class="um-view-item-count"><?= (int) $opt['count'] ?></span>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </details>
                </div>

                <?php if (!$isClosuresView && !empty($viewOptions["closures"]["count"])): $pc = (int) $viewOptions["closures"]["count"]; ?>
                    <p class="um-closures-alert" role="status">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
                        <span><?= $pc ?> account closure request<?= $pc === 1 ? " is" : "s are" ?> waiting for review.</span>
                        <a href="<?= $x($viewOptions["closures"]["href"]) ?>">Review</a>
                    </p>
                <?php endif; ?>

                <?= al_render_toolbar_grid($conn, $module, $state) ?>
                <?= al_render_result_bar($conn, $module, $state, $total) ?>

                <?php if ($isArchivedView): ?>
                    <p class="um-archived-notice" role="note">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="21 8 21 21 3 21 3 8"></polyline><rect x="1" y="3" width="22" height="5"></rect><line x1="10" y1="12" x2="14" y2="12"></line></svg>
                        Showing archived users. They can&rsquo;t sign in. Open one to restore it.
                    </p>
                <?php endif; ?>

                <?php if ($isClosuresView): ?>
                    <?php if ($pageRows): ?>
                        <?= al_render_table($module, $pageRows) ?>
                    <?php else: ?>
                        <div class="empty-state al-empty">
                            <div class="empty-illustration"><?= al_icon('search', 36) ?></div>
                            <?php if (!$state['q'] && !$state['filters'] && $state['range']['mode'] === 'all'): ?>
                                <p>No account closure requests yet.</p>
                            <?php else: ?>
                                <p>No closure requests match your search or filters.</p>
                                <p class="al-empty-hint">Try a different search term, a wider date range, or clear the filters.</p>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                <?php elseif ($users): ?>
                    <div class="table-wrap um-table-wrap">
                        <table class="queue-table al-table" id="umUserTable">
                            <thead>
                                <tr>
                                    <th scope="col"><span class="sr-only">Profile</span></th>
                                    <th scope="col">Name</th>
                                    <th scope="col">Username</th>
                                    <th scope="col">Email</th>
                                    <th scope="col">Phone</th>
                                    <th scope="col">Role</th>
                                    <th scope="col">Department</th>
                                    <th scope="col">Status</th>
                                    <th scope="col"><?= $x($dateHeading) ?></th>
                                    <th scope="col" style="text-align:right;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($users as $u):
                                    $regTs = strtotime((string) ($isArchivedView ? $u['archived_at'] : $u['date_registered']));
                                ?>
                                    <tr class="um-row" tabindex="0" data-al-detail="<?= (int) $u['id'] ?>" data-user-id="<?= (int) $u['id'] ?>">
                                        <td data-label="Profile"><div class="um-avatar um-avatar-<?= $x($u['role']) ?>" aria-hidden="true"><?= $x($u['initials']) ?></div></td>
                                        <td data-label="Name">
                                            <div class="um-name-cell">
                                                <strong><?= $x($u['full_name']) ?></strong>
                                                <?php if ((int) ($u['children_count'] ?? 0) > 0): ?>
                                                    <a class="um-children-note" href="patients.php?guardian=<?= (int) $u['id'] ?>" title="Children added under this account (Patient Records)"><?= (int) $u['children_count'] ?> <?= (int) $u['children_count'] === 1 ? 'child' : 'children' ?></a>
                                                <?php endif; ?>
                                                <?php if (!empty($u['missing_fields'])): ?>
                                                    <span class="um-incomplete" title="Missing: <?= $x(implode(', ', $u['missing_fields'])) ?>">Incomplete profile</span>
                                                    <small class="um-incomplete-list">Missing: <?= $x(implode(', ', $u['missing_fields'])) ?></small>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td data-label="Username"><?= $x($u['username'] ?? '—') ?></td>
                                        <td data-label="Email"><?= $x($u['email'] ?: '—') ?></td>
                                        <td data-label="Phone"><?= $x($u['phone'] ?: '—') ?></td>
                                        <td data-label="Role"><?= $x($u['role_label']) ?></td>
                                        <td data-label="Department"><?= $x(!empty($u['department_id']) ? $u['department_name'] : '—') ?><?php if (!empty($u['short_code'])): ?> <span class="um-code" title="Doctor code"><?= $x($u['short_code']) ?></span><?php endif; ?></td>
                                        <td data-label="Status"><span class="status-pill um-status-pill status-um-<?= $x($u['status_key']) ?>"><?= $x($u['status_label']) ?></span></td>
                                        <td data-label="<?= $x($dateHeading) ?>"><?= $x($regTs ? date('M j, Y', $regTs) : '—') ?></td>
                                        <td>
                                            <div class="um-row-actions">
                                                <button type="button" class="btn-row-action" data-um-action="view">View</button>
                                                <?php if ($currentView === 'archived'): ?>
                                                    <button type="button" class="btn-row-action" data-um-action="restore">Restore</button>
                                                <?php else: ?>
                                                    <button type="button" class="btn-row-action" data-um-action="edit">Edit</button>
                                                    <div class="um-kebab-wrap">
                                                        <button type="button" class="um-kebab-btn" aria-label="More actions for <?= $x($u['full_name']) ?>" aria-haspopup="true">
                                                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                                <circle cx="12" cy="5" r="1"></circle>
                                                                <circle cx="12" cy="12" r="1"></circle>
                                                                <circle cx="12" cy="19" r="1"></circle>
                                                            </svg>
                                                        </button>
                                                        <div class="um-kebab-menu">
                                                            <button type="button" data-um-action="reset">Reset Password</button>
                                                            <button type="button" data-um-action="status" data-status-value="active">Mark Active</button>
                                                            <button type="button" data-um-action="status" data-status-value="blocked">Block User</button>
                                                            <button type="button" data-um-action="status" data-status-value="confined">Mark Confined</button>
                                                            <button type="button" data-um-action="status" data-status-value="deceased">Mark Deceased</button>
                                                            <button type="button" data-um-action="toggle-active"><?= $u['is_active'] ? 'Deactivate User' : 'Reactivate User' ?></button>
                                                            <hr>
                                                            <button type="button" class="um-danger" data-um-action="archive">Archive User</button>
                                                        </div>
                                                    </div>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="empty-state al-empty">
                        <div class="empty-illustration"><?= al_icon('search', 36) ?></div>
                        <?php if ($currentView === 'archived' && !$state['q'] && !array_diff_key($state['filters'], ['role' => 1]) && $state['range']['mode'] === 'all'): ?>
                            <p>No archived <?= $x(['patient' => 'patients', 'doctor' => 'doctors', 'pharmacist' => 'head pharmacists', 'admin' => 'administrators', 'staff' => 'hospital staff', 'laboratory' => 'laboratory staff'][$state['filters']['role'] ?? ''] ?? 'users') ?>.</p>
                        <?php else: ?>
                            <p>No users match your search or filters.</p>
                            <p class="al-empty-hint">Try a different search term, a wider date range, or clear the filters.</p>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?= al_render_pagination($module, $state, $total) ?>
            </section>

            <!-- Bottom: activity, role distribution, status overview (active roster) -->
            <section class="um-bottom-grid">
                <div class="card um-bottom-grid-full">
                    <div class="card-header">
                        <h2>Recent User Activity</h2>
                        <span class="card-subtitle">Sign-ins and sign-outs</span>
                    </div>
                    <ul class="activity-timeline">
                        <?php foreach ($recentActivity as $item): ?>
                            <li class="activity-item">
                                <span class="activity-dot"></span>
                                <div class="activity-body">
                                    <p><?= $x($item['text']) ?></p>
                                    <span class="activity-time"><?= $x($item['time']) ?></span>
                                </div>
                            </li>
                        <?php endforeach; ?>
                        <?php if (!$recentActivity): ?><li class="activity-item"><div class="activity-body"><p>No sign-ins yet.</p></div></li><?php endif; ?>
                    </ul>
                </div>

                <div class="card">
                    <div class="card-header">
                        <h2>Role Distribution</h2>
                        <span class="card-subtitle">Share of active roster</span>
                    </div>
                    <div class="mock-progress-list">
                        <?php foreach ($roleDistribution as $r): ?>
                            <div>
                                <span><?= $x($r['label']) ?></span>
                                <strong><?= (int) $r['pct'] ?>%</strong>
                                <i style="width:<?= (int) $r['pct'] ?>%"></i>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <h2>Account Status Overview</h2>
                        <span class="card-subtitle">Active vs. other statuses</span>
                    </div>
                    <div class="mock-donut-chart" style="background: conic-gradient(var(--teal) 0 <?= (int) $activePct ?>%, var(--blue-light) <?= (int) $activePct ?>% 100%);">
                        <span><?= (int) $activePct ?>%</span>
                    </div>
                    <div class="um-donut-legend">
                        <span><i style="background:var(--teal);"></i>Active (<?= (int) $countByStatus['active'] ?>)</span>
                        <span><i style="background:var(--amber);"></i>Pending (<?= (int) $countByStatus['pending'] ?>)</span>
                        <span><i style="background:var(--red);"></i>Blocked (<?= (int) $countByStatus['blocked'] ?>)</span>
                        <span><i style="background:var(--purple);"></i>Deactivated (<?= (int) $countByStatus['deactivated'] ?>)</span>
                        <span><i style="background:var(--gm-n-300);"></i>Confined (<?= (int) $countByStatus['confined'] ?>)</span>
                        <span><i style="background:var(--gm-n-500);"></i>Deceased (<?= (int) $countByStatus['deceased'] ?>)</span>
                    </div>
                </div>
            </section>

            <footer class="page-footer">
                <p>&copy; <?= date('Y') ?> GabayMed Hospital Management System</p>
            </footer>

        </main>
    </div>

    <!-- Floating details panel (shared with the record pages; filled by assets/js/admin-list.js). -->
    <?= al_render_drawer($module) ?>

    <!-- ===================== MODAL: Add / Edit User ===================== -->
    <div class="modal-backdrop" id="umUserModal" aria-hidden="true">
        <div class="modal-box um-modal-box" role="dialog" aria-modal="true" aria-labelledby="umUserModalTitle">
            <div class="um-modal-header">
                <h3 id="umUserModalTitle">Add User</h3>
                <button type="button" class="um-modal-close" data-close-modal="umUserModal" aria-label="Close">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <line x1="18" y1="6" x2="6" y2="18"></line>
                        <line x1="6" y1="6" x2="18" y2="18"></line>
                    </svg>
                </button>
            </div>
            <form id="umUserForm" class="um-form" novalidate data-ff>
                <input type="hidden" name="action" value="create_user">
                <input type="hidden" name="user_id" value="">
                <div class="um-form-error" id="umFormError" role="alert" hidden></div>

                <div class="um-form-section">
                    <p class="um-form-section-title">Personal Information</p>
                    <div class="um-form-row um-form-row-3">
                        <label class="um-field"><span>First Name</span><input type="text" name="first_name" placeholder="Juan" maxlength="50" required data-ff-rule="name" data-ff-label="First name"></label>
                        <label class="um-field"><span>Middle Name <small class="um-optional">(optional)</small></span><input type="text" name="middle_name" placeholder="Santos" maxlength="50" data-ff-rule="name" data-ff-label="Middle name"></label>
                        <label class="um-field"><span>Last Name</span><input type="text" name="last_name" placeholder="Dela Cruz" maxlength="50" required data-ff-rule="name" data-ff-label="Last name"></label>
                    </div>
                    <div class="um-form-row" style="margin-top:14px;">
                        <label class="um-field"><span>Sex</span>
                            <select name="sex" required>
                                <option value="" disabled selected>Select…</option>
                                <option value="male">Male</option>
                                <option value="female">Female</option>
                            </select>
                        </label>
                        <label class="um-field"><span>Birthdate</span><input type="date" name="birthdate" min="<?= (new DateTime('today'))->modify('-120 years')->format('Y-m-d') ?>" max="<?= (new DateTime('today'))->modify('-18 years')->format('Y-m-d') ?>" data-ff-rule="adult" data-ff-who="admin"></label>
                    </div>
                    <label class="um-field" style="margin-top:14px;"><span>Address</span><input type="text" name="address" maxlength="255" placeholder="e.g. Brgy. Lalud, Calapan City, Oriental Mindoro" required></label>
                </div>

                <div class="um-form-section">
                    <p class="um-form-section-title">Role &amp; Assignment</p>
                    <div class="um-form-row">
                        <label class="um-field"><span>Role</span>
                            <select name="role" required>
                                <?php foreach (UM_ROLE_LABELS as $rk => $rl): ?>
                                    <option value="<?= $x($rk) ?>"><?= $x($rl) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <!-- Department: doctors only (2026-10-10). -->
                        <label class="um-field um-field-department" hidden><span>Department</span>
                            <select name="department_id">
                                <option value="">Select department…</option>
                                <?php foreach ($departments as $dept): ?>
                                    <option value="<?= (int) $dept['department_id'] ?>"><?= $x($dept['department_name']) ?><?= (int) $dept['is_active'] ? '' : ' (not bookable)' ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <!-- Doctor code (2026-12-08): initials on the duty calendar, unique. -->
                        <label class="um-field um-field-shortcode" hidden><span>Doctor code <small class="um-optional">(e.g. JB)</small></span>
                            <input type="text" name="short_code" maxlength="4" pattern="[A-Za-z]{2,4}" autocapitalize="characters" placeholder="JB" title="2 to 4 letters: the doctor's initials">
                        </label>
                    </div>
                    <!-- role=staff: which job (013_staff_subtype.sql). -->
                    <div class="um-form-row um-form-row-staff-type" hidden>
                        <label class="um-field"><span>Staff Type</span>
                            <select name="staff_type">
                                <option value="front_desk">Front Desk</option>
                                <option value="inventory">Pharmacy Staff (dispensing, restock requests)</option>
                                <option value="storage_inspector">Storage Inspector (inspects deliveries &amp; donations)</option>
                            </select>
                        </label>
                    </div>
                    <!-- role=laboratory: position (only a Pathologist verifies results) and section. -->
                    <div class="um-form-row um-form-row-lab-section" hidden>
                        <label class="um-field"><span>Position</span>
                            <select name="lab_position">
                                <option value="medtech">Medical Technologist</option>
                                <option value="pathologist">Pathologist (verifies results)</option>
                            </select>
                        </label>
                        <label class="um-field"><span>Lab Section</span>
                            <select name="lab_section_id">
                                <option value="">All Sections (unassigned)</option>
                                <?php foreach ($labSections as $labSection): ?>
                                    <option value="<?= (int) $labSection['section_id'] ?>"><?= $x($labSection['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                    </div>
                    <!-- Doctors and Laboratory: PRC license (printed on the reseta / lab results). -->
                    <div class="um-form-row um-form-row-license" hidden>
                        <label class="um-field"><span>PRC License No.</span>
                            <input type="text" name="prc_license_no" maxlength="7" inputmode="numeric" pattern="\d{7}" placeholder="7 digits, e.g. 0123456" title="The 7-digit PRC license number">
                        </label>
                        <label class="um-field"><span>PTR No. <small class="um-optional">(optional)</small></span>
                            <input type="text" name="ptr_no" maxlength="20" inputmode="numeric" placeholder="e.g. 1234567">
                        </label>
                    </div>
                </div>

                <div class="um-form-section">
                    <p class="um-form-section-title">Account Information</p>
                    <!-- Username: made by the server (includes/username.php),
                         never typed. Add: a live preview from
                         user-management-actions.php?action=preview_username;
                         the final one is made on save. Edit: read-only. -->
                    <label class="um-field um-username-field"><span>Username</span>
                        <input type="text" id="umUsername" value="" readonly disabled aria-describedby="umUsernameHelp" placeholder="Type the name and pick the role">
                        <small class="um-help" id="umUsernameHelp">Created automatically from the name and role.</small>
                    </label>
                    <div class="um-form-row" style="margin-top:14px;">
                        <label class="um-field"><span>Email</span><input type="email" name="email" maxlength="150" placeholder="juan@example.com" required></label>
                        <label class="um-field"><span>Phone</span><input type="tel" name="phone" data-ff-rule="mobile" placeholder="917 123 4567" title="+63 then the 10 digits, starting with 9" required>
                            <small class="um-help">11 digits, e.g. 09171234567</small></label>
                    </div>
                    <p class="um-help um-password-note" id="umPasswordNote">A temporary password is created when you save. You&rsquo;ll see it once, and it is emailed to the user; they choose their own at first sign-in.</p>
                </div>

                <div class="um-modal-actions">
                    <button type="button" class="btn btn-secondary" data-close-modal="umUserModal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="umUserModalSubmitBtn">Create User</button>
                </div>
            </form>
        </div>
    </div>

    <!-- ===================== MODAL: Reset Password (confirm) ===================== -->
    <div class="modal-backdrop" id="umResetPasswordModal" aria-hidden="true">
        <div class="modal-box um-modal-box um-modal-box-sm" role="dialog" aria-modal="true" aria-labelledby="umResetTitle">
            <div class="um-modal-header">
                <h3 id="umResetTitle">Reset Password</h3>
                <button type="button" class="um-modal-close" data-close-modal="umResetPasswordModal" aria-label="Close">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <line x1="18" y1="6" x2="6" y2="18"></line>
                        <line x1="6" y1="6" x2="18" y2="18"></line>
                    </svg>
                </button>
            </div>
            <div class="um-confirm-body">
                <div class="um-confirm-icon um-confirm-warn">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <rect x="3" y="11" width="18" height="11" rx="2"></rect>
                        <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
                    </svg>
                </div>
                <p>Make a new temporary password for this user? Their current password stops working, and they must choose a new one at next sign-in.</p>
                <div class="um-confirm-user-box">
                    <div class="um-avatar um-confirm-user-avatar"></div>
                    <div>
                        <strong class="um-confirm-user-name"></strong>
                        <div class="um-confirm-user-sub"></div>
                    </div>
                </div>
            </div>
            <div class="um-modal-actions um-modal-actions-pad">
                <button type="button" class="btn btn-secondary" data-close-modal="umResetPasswordModal">Cancel</button>
                <button type="button" class="btn btn-primary" data-confirm-action="reset">Reset Password</button>
            </div>
        </div>
    </div>

    <!-- ===================== MODAL: one-time login details ===================== -->
    <!-- After Add User / Reset Password. The password is only ever in this
         pop-up (and the email); closing it reloads the page. -->
    <div class="modal-backdrop" id="umCredModal" aria-hidden="true">
        <div class="modal-box um-modal-box um-modal-box-sm" role="dialog" aria-modal="true" aria-labelledby="umCredTitle">
            <div class="um-modal-header">
                <h3 id="umCredTitle">Account created</h3>
            </div>
            <div class="um-confirm-body um-cred-body">
                <p class="um-cred-who" id="umCredWho"></p>
                <div class="um-cred-grid">
                    <span>Username</span><b class="um-cred-value" id="umCredUser"></b>
                    <span>Temporary password</span><b class="um-cred-value um-cred-pass" id="umCredPass"></b>
                </div>
                <p class="um-cred-warn"><strong>This password is shown only once.</strong> Give it to the user directly; they choose their own at first sign-in.</p>
                <p class="um-cred-mail" id="umCredMail"></p>
            </div>
            <div class="um-modal-actions um-modal-actions-pad">
                <button type="button" class="btn btn-secondary" id="umCredCopy">Copy</button>
                <button type="button" class="btn btn-secondary" id="umCredPrint">Print slip</button>
                <button type="button" class="btn btn-primary" id="umCredDone">Done</button>
            </div>
        </div>
    </div>

    <!-- Print slip (filled by JS with textContent, printed on its own). -->
    <div class="um-slip" id="umSlip" aria-hidden="true">
        <h2>GabayMed &mdash; Account sign-in details</h2>
        <p class="um-slip-sub">Oriental Mindoro Central District Hospital</p>
        <table>
            <tr><th>Name</th><td data-slip="name"></td></tr>
            <tr><th>Role</th><td data-slip="role"></td></tr>
            <tr><th>Username</th><td data-slip="user" class="um-slip-mono"></td></tr>
            <tr><th>Temporary password</th><td data-slip="pass" class="um-slip-mono"></td></tr>
            <tr><th>Issued</th><td data-slip="date"></td></tr>
        </table>
        <p>Sign in at <span data-slip="url"></span> with the username (or your email) and the temporary password. You will be asked to choose your own password right away. Keep this slip private and destroy it after you sign in.</p>
    </div>

    <!-- ===================== MODAL: Set Status ===================== -->
    <div class="modal-backdrop" id="umSetStatusModal" aria-hidden="true">
        <div class="modal-box um-modal-box um-modal-box-sm" role="dialog" aria-modal="true" aria-labelledby="umSetStatusTitle">
            <div class="um-modal-header">
                <h3 id="umSetStatusTitle">Update Status</h3>
                <button type="button" class="um-modal-close" data-close-modal="umSetStatusModal" aria-label="Close">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <line x1="18" y1="6" x2="6" y2="18"></line>
                        <line x1="6" y1="6" x2="18" y2="18"></line>
                    </svg>
                </button>
            </div>
            <div class="um-confirm-body">
                <div class="um-confirm-icon um-confirm-danger">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <circle cx="12" cy="12" r="10"></circle>
                        <line x1="4.93" y1="4.93" x2="19.07" y2="19.07"></line>
                    </svg>
                </div>
                <p id="umSetStatusCopy">Update this user's status:</p>
                <div class="um-confirm-user-box">
                    <div class="um-avatar um-confirm-user-avatar"></div>
                    <div>
                        <strong class="um-confirm-user-name"></strong>
                        <div class="um-confirm-user-sub"></div>
                    </div>
                </div>
            </div>
            <div class="um-modal-actions um-modal-actions-pad">
                <button type="button" class="btn btn-secondary" data-close-modal="umSetStatusModal">Cancel</button>
                <button type="button" class="btn btn-primary um-btn-danger" data-confirm-action="status">Confirm</button>
            </div>
        </div>
    </div>

    <!-- ===================== MODAL: Deactivate / Reactivate ===================== -->
    <div class="modal-backdrop" id="umDeactivateModal" aria-hidden="true">
        <div class="modal-box um-modal-box um-modal-box-sm" role="dialog" aria-modal="true" aria-labelledby="umDeactivateTitle">
            <div class="um-modal-header">
                <h3 id="umDeactivateTitle">Deactivate User</h3>
                <button type="button" class="um-modal-close" data-close-modal="umDeactivateModal" aria-label="Close">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <line x1="18" y1="6" x2="6" y2="18"></line>
                        <line x1="6" y1="6" x2="18" y2="18"></line>
                    </svg>
                </button>
            </div>
            <div class="um-confirm-body">
                <div class="um-confirm-icon um-confirm-warn">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <path d="M18.36 6.64a9 9 0 1 1-12.73 0"></path>
                        <line x1="12" y1="2" x2="12" y2="12"></line>
                    </svg>
                </div>
                <p id="umDeactivateCopy">The account will be marked deactivated and hidden from active rosters. Continue for:</p>
                <div class="um-confirm-user-box">
                    <div class="um-avatar um-confirm-user-avatar"></div>
                    <div>
                        <strong class="um-confirm-user-name"></strong>
                        <div class="um-confirm-user-sub"></div>
                    </div>
                </div>
            </div>
            <div class="um-modal-actions um-modal-actions-pad">
                <button type="button" class="btn btn-secondary" data-close-modal="umDeactivateModal">Cancel</button>
                <button type="button" class="btn btn-primary" id="umDeactivateConfirmBtn" data-confirm-action="toggle-active">Deactivate User</button>
            </div>
        </div>
    </div>

    <!-- ===================== MODAL: Archive ===================== -->
    <div class="modal-backdrop" id="umArchiveModal" aria-hidden="true">
        <div class="modal-box um-modal-box um-modal-box-sm" role="dialog" aria-modal="true" aria-labelledby="umArchiveTitle">
            <div class="um-modal-header">
                <h3 id="umArchiveTitle">Archive User</h3>
                <button type="button" class="um-modal-close" data-close-modal="umArchiveModal" aria-label="Close">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <line x1="18" y1="6" x2="6" y2="18"></line>
                        <line x1="6" y1="6" x2="18" y2="18"></line>
                    </svg>
                </button>
            </div>
            <div class="um-confirm-body">
                <div class="um-confirm-icon um-confirm-danger">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <polyline points="3 6 5 6 21 6"></polyline>
                        <path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"></path>
                        <path d="M10 11v6"></path>
                        <path d="M14 11v6"></path>
                    </svg>
                </div>
                <p>This hides the account from the active roster (their records are kept, and you can restore them later from the Archived view). Archive:</p>
                <div class="um-confirm-user-box">
                    <div class="um-avatar um-confirm-user-avatar"></div>
                    <div>
                        <strong class="um-confirm-user-name"></strong>
                        <div class="um-confirm-user-sub"></div>
                    </div>
                </div>
            </div>
            <div class="um-modal-actions um-modal-actions-pad">
                <button type="button" class="btn btn-secondary" data-close-modal="umArchiveModal">Cancel</button>
                <button type="button" class="btn btn-primary um-btn-danger" data-confirm-action="archive">Archive User</button>
            </div>
        </div>
    </div>

    <!-- ===================== MODAL: Restore ===================== -->
    <div class="modal-backdrop" id="umRestoreModal" aria-hidden="true">
        <div class="modal-box um-modal-box um-modal-box-sm" role="dialog" aria-modal="true" aria-labelledby="umRestoreTitle">
            <div class="um-modal-header">
                <h3 id="umRestoreTitle">Restore User</h3>
                <button type="button" class="um-modal-close" data-close-modal="umRestoreModal" aria-label="Close">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <line x1="18" y1="6" x2="6" y2="18"></line>
                        <line x1="6" y1="6" x2="18" y2="18"></line>
                    </svg>
                </button>
            </div>
            <div class="um-confirm-body">
                <p>Restore this user back into the active roster:</p>
                <div class="um-confirm-user-box">
                    <div class="um-avatar um-confirm-user-avatar"></div>
                    <div>
                        <strong class="um-confirm-user-name"></strong>
                        <div class="um-confirm-user-sub"></div>
                    </div>
                </div>
            </div>
            <div class="um-modal-actions um-modal-actions-pad">
                <button type="button" class="btn btn-secondary" data-close-modal="umRestoreModal">Cancel</button>
                <button type="button" class="btn btn-primary" data-confirm-action="restore">Restore User</button>
            </div>
        </div>
    </div>

    <!-- ===================== MODAL: Approve closure request ===================== -->
    <div class="modal-backdrop" id="umClosureApproveModal" aria-hidden="true">
        <div class="modal-box um-modal-box um-modal-box-sm" role="dialog" aria-modal="true" aria-labelledby="umClosureApproveTitle">
            <div class="um-modal-header">
                <h3 id="umClosureApproveTitle">Approve and close account</h3>
                <button type="button" class="um-modal-close" data-close-modal="umClosureApproveModal" aria-label="Close">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <line x1="18" y1="6" x2="6" y2="18"></line>
                        <line x1="6" y1="6" x2="18" y2="18"></line>
                    </svg>
                </button>
            </div>
            <div class="um-confirm-body">
                <p>The login of <strong class="um-closure-who"></strong> will be archived, so they can no longer sign in. Their medical records are kept and still show in Patient Records and the reports. You can restore the account later from the Archived view.</p>
                <p class="um-help">The patient is emailed that the account was closed.</p>
                <div class="um-form-error" id="umClosureApproveError" role="alert" hidden></div>
            </div>
            <div class="um-modal-actions um-modal-actions-pad">
                <button type="button" class="btn btn-secondary" data-close-modal="umClosureApproveModal">Cancel</button>
                <button type="button" class="btn btn-primary um-btn-danger" id="umClosureApproveBtn">Approve &amp; close account</button>
            </div>
        </div>
    </div>

    <!-- ===================== MODAL: Reject closure request ===================== -->
    <div class="modal-backdrop" id="umClosureRejectModal" aria-hidden="true">
        <div class="modal-box um-modal-box um-modal-box-sm" role="dialog" aria-modal="true" aria-labelledby="umClosureRejectTitle">
            <div class="um-modal-header">
                <h3 id="umClosureRejectTitle">Reject closure request</h3>
                <button type="button" class="um-modal-close" data-close-modal="umClosureRejectModal" aria-label="Close">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                        <line x1="18" y1="6" x2="6" y2="18"></line>
                        <line x1="6" y1="6" x2="18" y2="18"></line>
                    </svg>
                </button>
            </div>
            <div class="um-confirm-body">
                <p>The account of <strong class="um-closure-who"></strong> stays open. Tell the patient why; they see this in the email and on their profile.</p>
                <label class="um-field"><span>Reason</span>
                    <textarea id="umClosureRejectNote" rows="3" maxlength="500" placeholder="e.g. Please settle your pending laboratory request first." required></textarea>
                </label>
                <div class="um-form-error" id="umClosureRejectError" role="alert" hidden></div>
            </div>
            <div class="um-modal-actions um-modal-actions-pad">
                <button type="button" class="btn btn-secondary" data-close-modal="umClosureRejectModal">Cancel</button>
                <button type="button" class="btn btn-primary" id="umClosureRejectBtn">Reject request</button>
            </div>
        </div>
    </div>

    <script>
        // The users on this page (Edit form, confirm pop-ups). JSON_HEX_* keeps
        // a closing script tag or quotes in a name from breaking out of this tag.
        const umUsers = <?= json_encode((object) $users, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const umCurrentView = <?= json_encode($currentView) ?>;
        const umLoginUrl = <?= json_encode(reg_base_url() . 'login.php', JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) ?>;
    </script>
    <!-- +63 phone, letters-only names, numbers-only PRC / PTR (2026-10-15). -->
    <script src="../assets/js/input-guard.js"></script>
    <script src="../assets/js/admin-list.js?v=<?= @filemtime(__DIR__ . '/../assets/js/admin-list.js') ?>" defer></script>
    <script src="../assets/js/admin-filter-toast.js" defer></script>
    <script src="../assets/js/user-management.js?v=<?= @filemtime(__DIR__ . '/../assets/js/user-management.js') ?>" defer></script>
</body>

</html>

<?php
// staff/front-desk-dashboard.php
// Landing dashboard for FRONT DESK staff (staff_type = front_desk),
// 2026-09-25. (staff/dashboard.php is the Inventory Counting dashboard -
// a different job, blocked to front desk by require_staff_type().)
//
// Same building blocks as the Doctor dashboard: clickable stat cards,
// a main list, and a side column with Quick Actions + Recent Activity.
// Every number is real and every card opens the list it counts:
//
//   Not Checked In Yet  -> Check-In, "Not Checked In Yet" list
//   Ready to Check In   -> same list; the rows marked Open now / Late
//   Checked In Today    -> Check-In, "Checked In Today" list
//   Walk-Ins Today      -> Walk-In Booking
//
// Up Next and Recent Activity come from includes/front_desk.php, the same
// queries the Check-In page uses, so the two pages always agree. Recent
// Activity is today's real check-ins (latest first), not sample text.
//
// Runs the no-show sweep like check-in.php does, so nothing past its
// grace period is counted as "still expected".

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('front_desk');
require_once '../config/db.php';
require_once '../includes/no_show_policy.php';
require_once '../includes/schedule_conflicts.php';
require_once '../includes/front_desk.php';

run_no_show_sweep($conn);

$firstName = $_SESSION['first_name'] ?? 'Staff';
$today = date('l, F j, Y');
$current_page = 'front-desk-dashboard';

$notCheckedIn = fd_not_checked_in($conn);
$readyNow = array_values(array_filter($notCheckedIn, fn($r) => $r['can_check_in']));
$checkedIn = fd_checked_in_today($conn);

$walkInsToday = (int) $conn->query(
    "SELECT COUNT(*) AS c FROM appointments
     WHERE booking_source = 'walk_in'
       AND slot_start >= CURDATE() AND slot_start < CURDATE() + INTERVAL 1 DAY
       AND status <> 'cancelled'"
)->fetch_assoc()['c'];

$conflicts = count_schedule_conflicts($conn);

$upNext = array_slice($notCheckedIn, 0, 8);
$activity = array_slice($checkedIn, 0, 6);

$stats = [
    [
        'label' => 'Not Admitted Yet',
        'value' => count($notCheckedIn),
        'accent' => 'amber',
        'href' => 'check-in.php#not-checked-in',
        'icon' => '<circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline>',
    ],
    [
        'label' => 'Ready to Admit',
        'value' => count($readyNow),
        'accent' => 'blue',
        'href' => 'check-in.php#not-checked-in',
        'icon' => '<path d="M9 11l3 3L22 4"></path><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"></path>',
    ],
    [
        'label' => 'Admitted Today',
        'value' => count($checkedIn),
        'accent' => 'teal',
        'href' => 'check-in.php#checked-in-today',
        'icon' => '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline>',
    ],
    [
        'label' => 'Walk-Ins Today',
        'value' => $walkInsToday,
        'accent' => 'red',
        'href' => 'walk-in.php',
        'icon' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><line x1="19" y1="8" x2="19" y2="14"></line><line x1="22" y1="11" x2="16" y2="11"></line>',
    ],
];
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Home - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/front-desk.css">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1>Good day, <?php echo htmlspecialchars($firstName); ?>!</h1>
                    <p class="page-subtitle">Here's today at the front desk.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo htmlspecialchars($today); ?></span>
                </div>
            </header>

            <!-- Stats -->
            <section class="stats-grid">
                <?php foreach ($stats as $stat): ?>
                    <a class="stat-card stat-link stat-<?php echo htmlspecialchars($stat['accent']); ?>"
                        href="<?php echo htmlspecialchars($stat['href']); ?>"
                        title="View <?php echo htmlspecialchars(strtolower($stat['label'])); ?>">
                        <div class="stat-icon">
                            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><?php echo $stat['icon']; ?></svg>
                        </div>
                        <div class="stat-info">
                            <span class="stat-value"><?php echo (int) $stat['value']; ?></span>
                            <span class="stat-label"><?php echo htmlspecialchars($stat['label']); ?></span>
                        </div>
                    </a>
                <?php endforeach; ?>
            </section>

            <!-- Content grid -->
            <section class="content-grid">

                <!-- Up Next -->
                <div class="card queue-card">
                    <div class="card-header">
                        <h2>Up Next &mdash; Not Admitted Yet</h2>
                        <a class="fd-card-link" href="check-in.php#not-checked-in">View all (<?php echo count($notCheckedIn); ?>) &rarr;</a>
                    </div>

                    <?php if (count($upNext) > 0): ?>
                        <div class="table-wrap">
                            <table class="queue-table">
                                <thead>
                                    <tr>
                                        <th>Time</th>
                                        <th>Patient</th>
                                        <th>Doctor</th>
                                        <th>Admission</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($upNext as $row): ?>
                                        <tr>
                                            <td class="fd-time"><strong><span class="num"><?php echo htmlspecialchars(date('g:i A', strtotime($row['slot_start']))); ?></span></strong></td>
                                            <td>
                                                <div class="fd-person">
                                                    <span class="patient-avatar"><?php echo htmlspecialchars(strtoupper(substr($row['first_name'], 0, 1))); ?></span>
                                                    <span>
                                                        <?php echo htmlspecialchars($row['name']); ?>
                                                        <?php if ($row['priority_type'] !== 'regular'): ?>
                                                            <br><span class="priority-badge priority-<?php echo htmlspecialchars($row['priority_type']); ?>"><?php echo htmlspecialchars($row['priority_label']); ?></span>
                                                        <?php endif; ?>
                                                    </span>
                                                </div>
                                            </td>
                                            <td class="fd-doc">
                                                <?php echo htmlspecialchars($row['doctor']); ?>
                                                <span class="fd-meta"><?php echo htmlspecialchars($row['department_name']); ?></span>
                                            </td>
                                            <td>
                                                <div class="fd-window">
                                                    <span class="status-pill <?php echo $row['window_class']; ?>"><?php echo htmlspecialchars($row['window_label']); ?></span>
                                                    <?php if ($row['can_check_in']): ?>
                                                        <a class="btn-view-consult" href="<?php echo htmlspecialchars(fd_check_in_url($row['reference'])); ?>">Admit</a>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="empty-state">
                            <div class="empty-illustration">
                                <svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                                    <polyline points="22 4 12 14.01 9 11.01"></polyline>
                                </svg>
                            </div>
                            <p>Everyone booked for today has been admitted.</p>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Right column -->
                <div class="side-column">

                    <!-- Quick Actions -->
                    <div class="card quick-actions-card">
                        <div class="card-header">
                            <h2>Quick Actions</h2>
                        </div>
                        <div class="quick-actions-grid">
                            <button class="quick-action" type="button" data-href="check-in.php">
                                <span class="quick-action-icon">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M9 11l3 3L22 4"></path>
                                        <path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"></path>
                                    </svg>
                                </span>
                                Admit Patient
                            </button>
                            <button class="quick-action" type="button" data-href="walk-in.php">
                                <span class="quick-action-icon">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path>
                                        <circle cx="9" cy="7" r="4"></circle>
                                        <line x1="19" y1="8" x2="19" y2="14"></line>
                                        <line x1="22" y1="11" x2="16" y2="11"></line>
                                    </svg>
                                </span>
                                Walk-In Booking
                            </button>
                            <button class="quick-action" type="button" data-href="schedule-conflicts.php">
                                <span class="quick-action-icon">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <circle cx="12" cy="12" r="10"></circle>
                                        <polyline points="12 6 12 12 16 14"></polyline>
                                    </svg>
                                </span>
                                <span>Doctor Availability</span>
                            </button>
                            <button class="quick-action" type="button" data-href="my-info.php">
                                <span class="quick-action-icon">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                                        <circle cx="12" cy="7" r="4"></circle>
                                    </svg>
                                </span>
                                My Info
                            </button>
                        </div>
                    </div>

                    <!-- Recent Activity: today's real check-ins -->
                    <div class="card activity-card">
                        <div class="card-header">
                            <h2>Recent Activity</h2>
                        </div>
                        <?php if ($activity): ?>
                            <ul class="activity-timeline">
                                <?php foreach ($activity as $item): ?>
                                    <li class="activity-item">
                                        <span class="activity-dot"></span>
                                        <div class="activity-body">
                                            <p><?php echo htmlspecialchars($item['name']); ?> was admitted</p>
                                            <span class="activity-time"><?php echo htmlspecialchars(date('g:i A', strtotime($item['checked_in_at'])) . ' · ' . $item['doctor']); ?></span>
                                        </div>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php else: ?>
                            <p class="fd-empty-note">No admissions yet today.</p>
                        <?php endif; ?>
                    </div>

                </div>
            </section>

            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>

    <script src="../assets/js/doctor-dashboard.js"></script>
</body>

</html>
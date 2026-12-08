<?php
// admin/dashboard.php
// Module 1 — Admin Dashboard.
//
// REAL BACKEND (2026-07-22): stats and Recent Activities now pulled from
// $conn, same pattern as doctor/dashboard.php.
//
require_once '../includes/auth_guard.php';
require_once '../config/db.php'; // provides $conn (mysqli connection)
require_role('admin');
// CHECKPOINT 7 (2026-09-23): the stat cards are now computed by the same
// records engine the destination pages use, so a card's number and the
// list you land on after clicking it can never disagree - see the
// $cards block below.
require_once '../includes/admin_list.php';

$adminFirstName = $_SESSION['first_name'] ?? 'Admin';
$today = date("F j, Y");

// Canonical patient count (2026-09-22): every patient account that isn't
// archived - same definition Hospital Reports and User Management use.
// ===================== STAT CARDS =====================
// CHECKPOINT 7 (2026-09-23): every card below is defined as a MODULE +
// the exact filter preset its link carries. The number is produced by
// al_count() on that preset and the href is al_url() on the same preset,
// so the card and its destination are literally the same query - the
// "dashboard number and filtered result must come from compatible
// queries" rule from the implementation plan is structural here rather
// than something to keep in sync by hand.
//
// WHAT CHANGED, and why the numbers may differ from the old dashboard:
//   * Low Stock Medicines used to be current_stock <= minimum_stock,
//     which counted out-of-stock medicines twice (once as Low, once as
//     Out). It is now strictly "still has stock but at or below the
//     minimum", matching inventory.php. On the current data that moves
//     it from 12 to 2, with the other 10 in Out of Stock.
//   * Three cards from the implementation plan that had no dashboard
//     tile yet were added now that their modules exist: Appointments
//     Today, Pending Laboratory Requests, Expired Medicines.
//
// Active Staff is the one card with NO records module behind it (there
// is no staff module), so it keeps its own query and links to User
// Management instead. It is marked with 'module' => null.
$today = date('Y-m-d');
$cards = [
    [
        'label' => 'Total Patients',
        'module' => 'patients',
        'preset' => [],
        'icon' => 'users',
        'accent' => 'teal'
    ],
    [
        'label' => 'Confined Patients',
        'module' => 'patients',
        'preset' => ['confinement' => 'current'],
        'icon' => 'bed',
        'accent' => 'green'
    ],
    [
        'label' => 'Active Doctors',
        'module' => 'doctors',
        'preset' => ['status' => 'active'],
        'icon' => 'user-md',
        'accent' => 'blue'
    ],
    [
        'label' => 'Appointments Today',
        'module' => 'appointments',
        'preset' => ['range' => 'custom', 'from' => $today, 'to' => $today],
        'icon' => 'calendar',
        'accent' => 'teal'
    ],
    [
        'label' => 'Pending Lab Requests',
        'module' => 'laboratory',
        'preset' => ['status' => 'pending'],
        'icon' => 'flask',
        'accent' => 'amber'
    ],
    [
        'label' => 'Stock Batches Today',
        'module' => 'stock-batches',
        'preset' => ['range' => 'custom', 'from' => $today, 'to' => $today],
        'icon' => 'box',
        'accent' => 'purple'
    ],
    [
        'label' => 'Low Stock Medicines',
        'module' => 'inventory',
        'preset' => ['stock' => 'low'],
        'icon' => 'alert',
        'accent' => 'amber'
    ],
    [
        'label' => 'Out of Stock',
        'module' => 'inventory',
        'preset' => ['stock' => 'out'],
        'icon' => 'alert',
        'accent' => 'red'
    ],
    [
        'label' => 'Expired Medicines',
        'module' => 'inventory',
        'preset' => ['expiry' => 'expired'],
        'icon' => 'alert',
        'accent' => 'red'
    ],
    [
        'label' => 'Active Staff',
        'module' => null,
        'preset' => [],
        'href' => 'user-management.php',
        'icon' => 'user',
        'accent' => 'purple'
    ],
];

$stats = [];
foreach ($cards as $card) {
    if ($card['module'] === null) {
        // Active Staff: no records module exists for staff accounts, so
        // this stays its own query. FIXED 2026-09-22: it used to count
        // only admin + pharmacist, leaving out every role = 'staff'
        // account - the very accounts the label describes.
        // 2026-09-23: + 'laboratory', its own role since 035/036 - lab
        // techs were counted here as role='staff' before the split.
        $value = (int) $conn->query(
            "SELECT COUNT(*) c FROM users
             WHERE role IN ('admin','pharmacist','staff','laboratory') AND is_active = 1 AND archived_at IS NULL"
        )->fetch_assoc()['c'];
        $href = $card['href'];
    } else {
        $module = al_load_module($card['module']);
        if (!$module) {
            continue; // module file not installed - skip rather than show a broken tile
        }
        $value = al_count($conn, $module, al_state($conn, $module, $card['preset']));
        $href  = al_url($module['page'], $card['preset']);
    }
    $stats[] = [
        'label'  => $card['label'],
        'value'  => $value,
        'icon'   => $card['icon'],
        'accent' => $card['accent'],
        'href'   => $href,
    ];
}

// ===================== NEXT MONTH'S SCHEDULE REMINDER =====================
// 2026-12-08: the schedule is date-based (doctor_duty_days). From the 20th of
// the month, list active OPD doctors who have no duty dates next month - see
// dc_next_month_missing() in includes/duty_calendar.php (same reminder as on
// Doctor Schedules). Replaces the old weekly-schedule "coverage gaps" check.
require_once '../includes/duty_calendar.php';
$nextMonthMissing = dc_next_month_missing($conn);


// ===================== RECENT ACTIVITIES =====================
// UNION across the real events available: new hospital-staff accounts,
// manually recorded stock batches, and sign-in/sign-out events from
// audit_log (module = 'auth', written by login.php / logout.php). Most
// recent first, capped at 8.
$activityResult = $conn->query(
    "(SELECT 'user_added' AS type,
             CONCAT(u.first_name, ' ', u.last_name) AS subject,
             u.role AS extra,
             u.created_at AS event_time
      FROM users u
      WHERE u.role IN ('doctor','staff','laboratory','pharmacist','admin')
      ORDER BY u.created_at DESC LIMIT 8)
     UNION ALL
         (SELECT 'stock_received' AS type,
             im.name AS subject,
             CAST(mb.units_received AS CHAR) AS extra,
             mb.received_at AS event_time
          FROM medicine_batches mb
          JOIN inventory_medicines im ON im.medicine_id = mb.medicine_id
          WHERE mb.created_by IS NOT NULL
          ORDER BY mb.received_at DESC, mb.batch_id DESC LIMIT 8)
     UNION ALL
         (SELECT 'auth_event' AS type,
             CONCAT(u.first_name, ' ', u.last_name) AS subject,
             al.action AS extra,
             al.logged_at AS event_time
          FROM audit_log al
          JOIN users u ON u.user_id = al.user_id
          WHERE al.module = 'auth'
          ORDER BY al.logged_at DESC LIMIT 8)
     ORDER BY event_time DESC
     LIMIT 8"
);

$activity = [];
if ($activityResult) {
    while ($row = $activityResult->fetch_assoc()) {
        switch ($row['type']) {
            case 'user_added':
                $text = "New " . ($row['extra'] === 'pharmacist' ? 'Head Pharmacist' : ucfirst($row['extra'])) . " account created — " . $row['subject'];
                $icon = "user-plus";
                break;
            case 'stock_received':
                $text = "Stock recorded — " . $row['subject'] . " (" . $row['extra'] . " units)";
                $icon = "box";
                break;
            case 'auth_event':
                $text = $row['subject'] . ($row['extra'] === 'login' ? " signed in" : " signed out");
                $icon = $row['extra'] === 'login' ? "log-in" : "log-out";
                break;
            default:
                $text = "Recent activity — " . $row['subject'];
                $icon = "box";
                break;
        }
        $activity[] = [
            "text" => $text,
            "time" => date("g:i A, M j", strtotime($row['event_time'])),
            "icon" => $icon,
        ];
    }
}

$current_page = 'dashboard';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Home - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
    <style>
        /* Schedule Coverage Gaps banner (2026-09-20) - scoped here rather
           than added to admin-dashboard.css since this is the only page
           that uses it; matches the inline-<style> precedent already set
           by staff/prescription-queue.php and laboratory/queue.php for
           page-specific one-off additions. */
        .schedule-gap-banner {
            display: flex;
            gap: 12px;
            background: #FEF3E2;
            border: 1px solid #F0C36D;
            border-radius: 10px;
            padding: 16px 18px;
            margin-bottom: 20px;
            color: #8A5A00;
        }

        .schedule-gap-banner svg {
            flex-shrink: 0;
            margin-top: 2px;
        }

        .schedule-gap-body strong {
            display: block;
            margin-bottom: 4px;
            font-size: 14.5px;
        }

        .schedule-gap-body p {
            margin: 0 0 8px;
            font-size: 14px; /* was 13.5px - body text min 14px (WCAG, 2026-12-06) */
        }

        .schedule-gap-body ul {
            margin: 0 0 10px;
            padding-left: 20px;
            font-size: 14px; /* was 13.5px - body text min 14px (WCAG, 2026-12-06) */
        }

        .schedule-gap-body li {
            margin-bottom: 3px;
        }

        .schedule-gap-link {
            font-size: 13.5px;
            font-weight: 600;
            color: #8A5A00;
            text-decoration: underline;
        }
    </style>
</head>

<body>

    <div class="app-shell">

        <?php include 'includes/sidebar.php'; ?>

        <!-- Main content -->
        <main class="main-content">

            <header class="page-header">
                <div>
                    <h1>Welcome back, <?php echo htmlspecialchars($adminFirstName); ?></h1>
                    <p class="page-subtitle">Here's what's happening across the hospital today.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo htmlspecialchars($today); ?></span>
                </div>
            </header>

            <!-- Next month's schedule reminder (2026-12-08): from the 20th,
                 active OPD doctors with no duty dates next month
                 (dc_next_month_missing(), includes/duty_calendar.php). Only
                 rendered when there's something to flag. -->
            <?php if ($nextMonthMissing): ?>
                <div class="schedule-gap-banner">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path>
                        <line x1="12" y1="9" x2="12" y2="13"></line>
                        <line x1="12" y1="17" x2="12.01" y2="17"></line>
                    </svg>
                    <div class="schedule-gap-body">
                        <strong>Next month's schedule isn't set for: <?php echo htmlspecialchars(implode(', ', $nextMonthMissing['doctors'])); ?></strong>
                        <p>They have no duty dates in <?php echo htmlspecialchars($nextMonthMissing['label']); ?>, so patients see "No available dates yet" for them.</p>
                        <a href="doctor-schedule.php?tab=setup&amp;month=<?php echo htmlspecialchars($nextMonthMissing['month']); ?>" class="schedule-gap-link">Set up <?php echo htmlspecialchars($nextMonthMissing['label']); ?> in Doctor Schedules &rarr;</a>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Stats -->
            <section class="stats-grid-6">
                <?php foreach ($stats as $stat): ?>
                    <?php // Clickable: each card links to its module with its own filter applied. 
                    ?>
                    <a class="stat-card stat-link stat-<?php echo htmlspecialchars($stat['accent']); ?>"
                        href="<?php echo htmlspecialchars($stat['href']); ?>"
                        title="View <?php echo htmlspecialchars(strtolower($stat['label'])); ?>">
                        <div class="stat-icon">
                            <?php if ($stat['icon'] === 'users'): ?>
                                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                                    <circle cx="9" cy="7" r="4"></circle>
                                    <path d="M23 21v-2a4 4 0 0 0-3-3.87"></path>
                                    <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
                                </svg>
                            <?php elseif ($stat['icon'] === 'user-md'): ?>
                                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M19 8v3a7 7 0 0 1-14 0V8"></path>
                                    <line x1="12" y1="18" x2="12" y2="22"></line>
                                    <line x1="8" y1="22" x2="16" y2="22"></line>
                                    <path d="M12 2a3 3 0 0 0-3 3v3a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3z"></path>
                                </svg>
                            <?php elseif ($stat['icon'] === 'user'): ?>
                                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                                    <circle cx="12" cy="7" r="4"></circle>
                                </svg>
                            <?php elseif ($stat['icon'] === 'bed'): ?>
                                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M2 4v16"></path>
                                    <path d="M2 8h18a2 2 0 0 1 2 2v10"></path>
                                    <path d="M2 17h20"></path>
                                    <path d="M6 8v9"></path>
                                </svg>
                            <?php elseif ($stat['icon'] === 'calendar'): ?>
                                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <rect x="3" y="4" width="18" height="18" rx="2"></rect>
                                    <line x1="16" y1="2" x2="16" y2="6"></line>
                                    <line x1="8" y1="2" x2="8" y2="6"></line>
                                    <line x1="3" y1="10" x2="21" y2="10"></line>
                                </svg>
                            <?php elseif ($stat['icon'] === 'flask'): ?>
                                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M9 2h6"></path>
                                    <path d="M10 2v7L4 20a1 1 0 0 0 .9 1.5h14.2A1 1 0 0 0 20 20L14 9V2"></path>
                                </svg>
                            <?php elseif ($stat['icon'] === 'box'): ?>
                                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M21 8v13H3V8"></path>
                                    <path d="M1 3h22v5H1z"></path>
                                    <path d="M10 12h4"></path>
                                </svg>
                            <?php else: // alert 
                            ?>
                                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path>
                                    <line x1="12" y1="9" x2="12" y2="13"></line>
                                    <line x1="12" y1="17" x2="12.01" y2="17"></line>
                                </svg>
                            <?php endif; ?>
                        </div>
                        <div class="stat-info">
                            <span class="stat-value"><?php echo htmlspecialchars($stat['value']); ?></span>
                            <span class="stat-label"><?php echo htmlspecialchars($stat['label']); ?></span>
                        </div>
                    </a>
                <?php endforeach; ?>
            </section>

            <!-- Content grid -->
            <section class="content-grid">

                <!-- Recent Activities -->
                <div class="card activity-card">
                    <div class="card-header">
                        <h2>Recent Activities</h2>
                    </div>
                    <ul class="activity-timeline">
                        <?php foreach ($activity as $item): ?>
                            <li class="activity-item">
                                <span class="activity-dot"></span>
                                <div class="activity-body">
                                    <p><?php echo htmlspecialchars($item['text']); ?></p>
                                    <span class="activity-time"><?php echo htmlspecialchars($item['time']); ?></span>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>

                <!-- Right column -->
                <div class="side-column">

                    <!-- Quick Actions -->
                    <div class="card quick-actions-card">
                        <div class="card-header">
                            <h2>Quick Actions</h2>
                        </div>
                        <div class="quick-actions-grid">
                            <button class="quick-action" type="button" data-href="user-management.php?tab=doctors&action=add">
                                <span class="quick-action-icon">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                                        <circle cx="8.5" cy="7" r="4"></circle>
                                        <line x1="20" y1="8" x2="20" y2="14"></line>
                                        <line x1="23" y1="11" x2="17" y2="11"></line>
                                    </svg>
                                </span>
                                Add Doctor
                            </button>
                            <button class="quick-action" type="button" data-href="user-management.php?tab=staff&action=add">
                                <span class="quick-action-icon">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                                        <circle cx="8.5" cy="7" r="4"></circle>
                                        <line x1="20" y1="8" x2="20" y2="14"></line>
                                        <line x1="23" y1="11" x2="17" y2="11"></line>
                                    </svg>
                                </span>
                                Add Staff
                            </button>
                            <button class="quick-action" type="button" data-href="reports.php">
                                <span class="quick-action-icon">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M3 3v18h18"></path>
                                        <path d="M18 17V9"></path>
                                        <path d="M13 17V5"></path>
                                        <path d="M8 17v-3"></path>
                                    </svg>
                                </span>
                                View Reports
                            </button>
                            <!-- Was "medicine-catalog.php", which the admin portal doesn't have
                                 (404). Medicine Stock is the admin's medicine list (2026-10-16). -->
                            <button class="quick-action" type="button" data-href="inventory.php">
                                <span class="quick-action-icon">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M21 8v13H3V8"></path>
                                        <path d="M1 3h22v5H1z"></path>
                                        <path d="M10 12h4"></path>
                                    </svg>
                                </span>
                                Medicine Stock
                            </button>
                        </div>
                    </div>

                </div>
            </section>

            <footer class="page-footer">
                <p>&copy; <?php echo date("Y"); ?> GabayMed Hospital Management System</p>
            </footer>

        </main>
    </div>

    <script>
        // Quick action buttons -> navigate to their data-href.
        // (Small and self-contained here rather than pulling in
        // doctor-dashboard.js, which also wires up doctor-only queue/
        // follow-up filters that don't apply to this portal.)
        document.querySelectorAll('.quick-action').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var href = btn.getAttribute('data-href');
                if (href) window.location.href = href;
            });
        });
    </script>
</body>

</html>
<?php
// admin/reports.php
// Reports - Admin Portal (tabbed, 2026-12-04).
//
// One tab per record type, in two dropdowns - "Records" and "Inventory" - so
// eight tabs don't crowd the page (2026-12-05). Each tab is the SAME list the
// sidebar page shows (search, filters, table, View drawer, Generate Report,
// Export PDF), drawn by the shared records engine (includes/admin_list*.php)
// from the same module definition, so numbers and reports match the module's
// own page. The clickable stat cards are not shown here (hide_metrics).
//
// The engine builds its links and its filter form from $module['page']; here
// that is reports.php and $module['carry'] = ['tab' => ...] keeps every link
// and the form on the chosen tab (al_page_url()).
//
// The former all-modules report lives on, unchanged, at reports-combined.php
// (button "Combined report" below).

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once '../includes/admin_list_ui.php';

// group => key => [tab label, subtitle, extra header links [label, href]]
$groups = [
    'Records' => [
        'patients'     => ['Patient Records', 'Search, filter and report on every patient in the hospital.', [['Manage Accounts', 'user-management.php']]],
        'doctors'      => ['Doctor Records', "Search, filter and report on every doctor, including today's schedule.", [['Doctor Schedules', 'doctor-schedule.php']]],
        'appointments' => ['Appointment Records', 'Search, filter and report on every appointment in the hospital.', [['Doctor Schedules', 'doctor-schedule.php'], ['Reschedule History', 'reschedule-history.php']]],
        'laboratory'   => ['Laboratory Records', 'Search, filter and report on every laboratory request in the hospital.', []],
    ],
    'Inventory' => [
        'inventory'        => ['Medicine Stock', 'Search, filter and report on every medicine in the pharmacy.', []],
        'stock-batches'    => ['Stock Batches', 'Every stock batch received, with its funding source, expiry and units remaining.', []],
        'stock-issued'     => ['Stock Issued', 'Every unit of stock released from the pharmacy, and why.', []],
        'restock-requests' => ['Restock Requests', 'Purchase requests raised by inventory staff, and where each one stands.', []],
    ],
];

$tab = (string) ($_GET['tab'] ?? 'patients');
$info = null;
$tabGroup = '';
foreach ($groups as $groupName => $items) {
    if (isset($items[$tab])) {
        $info = $items[$tab];
        $tabGroup = $groupName;
    }
}
if (!$info) {
    $tab = 'patients';
    $info = $groups['Records']['patients'];
    $tabGroup = 'Records';
}

$module = al_load_module($tab);
if (!$module) {
    http_response_code(500);
    exit('This report module is not installed.');
}
$module['page'] = 'reports.php';
$module['carry'] = ['tab' => $tab];
$module['hide_metrics'] = true;

$state = al_state($conn, $module, $_GET);
$today = date('F j, Y');
$current_page = 'reports';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Reports - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-list.css">
    <style>
        .rp-bc {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 6px;
            margin: 0 0 8px;
            font-size: 13px;
            color: var(--gm-n-700);
        }

        .rp-bc a {
            color: var(--gm-primary-700);
            font-weight: 600;
            text-decoration: none;
        }

        .rp-bc a:hover {
            text-decoration: underline;
        }

        .rp-bc [aria-current] {
            color: var(--gm-dark-900);
            font-weight: 600;
        }

        /* Two dropdown "tabs": Records and Inventory. */
        .rp-tabs {
            display: flex;
            align-items: stretch;
            gap: 4px;
            margin: 0 0 18px;
            border-bottom: 1px solid var(--gm-n-200);
        }

        .rp-dd {
            position: relative;
        }

        .rp-dd>summary {
            list-style: none;
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 12px 16px;
            font-size: 14px;
            font-weight: 600;
            color: var(--gm-n-700);
            white-space: nowrap;
            border-bottom: 3px solid transparent;
            user-select: none;
        }

        .rp-dd>summary::-webkit-details-marker {
            display: none;
        }

        .rp-dd>summary::after {
            content: "";
            width: 7px;
            height: 7px;
            margin-top: -3px;
            border-right: 2px solid currentColor;
            border-bottom: 2px solid currentColor;
            transform: rotate(45deg);
            transition: transform .15s;
        }

        .rp-dd[open]>summary::after {
            margin-top: 3px;
            transform: rotate(-135deg);
        }

        .rp-dd>summary:hover,
        .rp-dd[open]>summary {
            color: var(--gm-primary-700);
        }

        .rp-dd.on>summary {
            color: var(--gm-primary-700);
            border-bottom-color: var(--gm-primary-700);
        }

        .rp-cur {
            font-weight: 500;
            color: var(--gm-dark-900);
        }

        .rp-menu {
            position: absolute;
            z-index: 30;
            top: 100%;
            left: 0;
            min-width: 220px;
            margin-top: 2px;
            padding: 6px;
            background: var(--gm-white);
            border: 1px solid var(--gm-n-200);
            border-radius: 12px;
            box-shadow: 0 12px 28px rgb(var(--gm-deep-rgb) / .14);
        }

        /* Phones: the last tab sits near the right edge, so its menu opens
           leftward instead of running off the screen. */
        @media (max-width: 600px) {
            .rp-dd:last-child .rp-menu {
                left: auto;
                right: 0;
            }

            .rp-menu {
                max-width: calc(100vw - 32px);
            }
        }

        .rp-item {
            display: block;
            padding: 10px 12px;
            border-radius: 8px;
            font-size: 14px;
            font-weight: 500;
            color: var(--gm-dark-900);
            text-decoration: none;
        }

        .rp-item:hover {
            background: var(--gm-n-75);
            color: var(--gm-primary-700);
        }

        .rp-item.on {
            background: var(--gm-green-50);
            color: var(--gm-primary-700);
            font-weight: 700;
        }
    </style>
</head>

<body>

    <div class="app-shell">

        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content">

            <header class="page-header">
                <div>
                    <nav class="rp-bc" aria-label="Breadcrumb">
                        <a href="dashboard.php">Home</a><span aria-hidden="true">&rsaquo;</span>
                        <a href="reports.php">Reports</a><span aria-hidden="true">&rsaquo;</span>
                        <span aria-current="page"><?php echo al_h($info[0]); ?></span>
                    </nav>
                    <h1>Reports</h1>
                    <p class="page-subtitle"><?php echo al_h($info[1]); ?></p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo al_h($today); ?></span>
                    <?php foreach ($info[2] as [$linkLabel, $linkHref]): ?>
                        <a class="btn btn-secondary" href="<?php echo al_h($linkHref); ?>"><?php echo al_h($linkLabel); ?></a>
                    <?php endforeach; ?>
                    <a class="btn btn-secondary" href="reports-combined.php">Combined report</a>
                </div>
            </header>

            <nav class="rp-tabs" aria-label="Report type">
                <?php foreach ($groups as $groupName => $items): ?>
                    <?php $here = $groupName === $tabGroup; ?>
                    <details class="rp-dd<?php echo $here ? ' on' : ''; ?>" name="rp-dd">
                        <summary>
                            <?php echo al_h($groupName); ?><?php if ($here): ?><span class="rp-cur">&middot; <?php echo al_h($items[$tab][0]); ?></span><?php endif; ?>
                        </summary>
                        <div class="rp-menu">
                            <?php foreach ($items as $key => $t): ?>
                                <a class="rp-item<?php echo $key === $tab ? ' on' : ''; ?>" href="reports.php?tab=<?php echo al_h($key); ?>" <?php echo $key === $tab ? 'aria-current="page"' : ''; ?>><?php echo al_h($t[0]); ?></a>
                            <?php endforeach; ?>
                        </div>
                    </details>
                <?php endforeach; ?>
            </nav>

            <?php echo al_render_module($conn, $module, $state); ?>

            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>

        </main>
    </div>

    <script>
        // Close an open dropdown on an outside click or Escape (one at a time).
        (function() {
            var dds = document.querySelectorAll('.rp-dd');
            document.addEventListener('click', function(e) {
                dds.forEach(function(d) {
                    if (d.open && !d.contains(e.target)) d.open = false;
                });
            });
            document.addEventListener('keydown', function(e) {
                if (e.key === 'Escape') dds.forEach(function(d) {
                    d.open = false;
                });
            });
            dds.forEach(function(d) {
                d.addEventListener('toggle', function() {
                    if (d.open) dds.forEach(function(o) {
                        if (o !== d) o.open = false;
                    });
                });
            });
        })();
    </script>
    <script src="../assets/js/admin-list.js" defer></script>
    <script src="../assets/js/admin-filter-toast.js" defer></script>
</body>

</html>
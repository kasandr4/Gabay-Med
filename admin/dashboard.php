<?php
// admin/dashboard.php
// Module 1 — Admin Dashboard.
//
// REAL BACKEND (2026-07-22): stats and Recent Activities now pulled from
// $conn, same pattern as doctor/dashboard.php.
//
// BENTO LAYOUT (2026-12-13, approved design docs/bento-dashboards-draft.html):
// the same numbers as before, drawn as bento cards with charts
// (assets/css/bento-dashboard.css + assets/js/bento-charts.js). The charts
// add a few small queries (visits per day, visits by department, lab orders
// still pending, staff by role, doctors on duty, ...). Each new query runs
// through bn_try(), so if one fails its card shows "—" and the page still loads.
require_once '../includes/auth_guard.php';
require_once '../config/db.php'; // provides $conn (mysqli connection)
require_role('admin');
// CHECKPOINT 7 (2026-09-23): the stat cards are now computed by the same
// records engine the destination pages use, so a card's number and the
// list you land on after clicking it can never disagree - see the
// $cards block below.
require_once '../includes/admin_list.php';
require_once '../includes/bento_helpers.php';

$adminFirstName = $_SESSION['first_name'] ?? 'Admin';
$todayLabel = date("F j, Y");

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
//     minimum", matching inventory.php.
//   * Three cards from the implementation plan that had no dashboard
//     tile yet were added now that their modules exist: Appointments
//     Today, Pending Laboratory Requests, Expired Medicines.
//
// Active Staff is the one card with NO records module behind it (there
// is no staff module), so it keeps its own query and links to User
// Management instead. It is marked with 'module' => null.
$today = date('Y-m-d');
$cards = [
    'patients'     => ['label' => 'Total Patients',       'module' => 'patients',      'preset' => []],
    'confined'     => ['label' => 'Confined Patients',    'module' => 'patients',      'preset' => ['confinement' => 'current']],
    'doctors'      => ['label' => 'Active Doctors',       'module' => 'doctors',       'preset' => ['status' => 'active']],
    'appts_today'  => ['label' => 'Appointments Today',   'module' => 'appointments',  'preset' => ['range' => 'custom', 'from' => $today, 'to' => $today]],
    'lab_pending'  => ['label' => 'Pending Lab Requests', 'module' => 'laboratory',    'preset' => ['status' => 'pending']],
    'batches'      => ['label' => 'Stock Batches Today',  'module' => 'stock-batches', 'preset' => ['range' => 'custom', 'from' => $today, 'to' => $today]],
    'low'          => ['label' => 'Low Stock Medicines',  'module' => 'inventory',     'preset' => ['stock' => 'low']],
    'out'          => ['label' => 'Out of Stock',         'module' => 'inventory',     'preset' => ['stock' => 'out']],
    'expired'      => ['label' => 'Expired Medicines',    'module' => 'inventory',     'preset' => ['expiry' => 'expired']],
    'staff'        => ['label' => 'Active Staff',         'module' => null,            'preset' => [], 'href' => 'user-management.php'],
];

// key => ['value' => int|null, 'href' => string]
$stats = [];
$modules = [];
foreach ($cards as $key => $card) {
    if ($card['module'] === null) {
        // Active Staff: no records module exists for staff accounts, so
        // this stays its own query. FIXED 2026-09-22: it used to count
        // only admin + pharmacist, leaving out every role = 'staff'
        // account - the very accounts the label describes.
        // 2026-09-23: + 'laboratory', its own role since 035/036 - lab
        // techs were counted here as role='staff' before the split.
        $value = bn_try(fn() => (int) $conn->query(
            "SELECT COUNT(*) c FROM users
             WHERE role IN ('admin','pharmacist','staff','laboratory') AND is_active = 1 AND archived_at IS NULL"
        )->fetch_assoc()['c']);
        $stats[$key] = ['value' => $value, 'href' => $card['href'], 'label' => $card['label']];
        continue;
    }
    $module = $modules[$card['module']] ??= al_load_module($card['module']);
    if (!$module) {
        $stats[$key] = ['value' => null, 'href' => '#', 'label' => $card['label']];
        continue; // module file not installed - show "—" rather than a broken tile
    }
    $stats[$key] = [
        'value' => bn_try(fn() => al_count($conn, $module, al_state($conn, $module, $card['preset']))),
        'href'  => al_url($module['page'], $card['preset']),
        'label' => $card['label'],
    ];
}

/** al_count() on a module + preset, and the link to the same list. */
$countOf = function (string $moduleKey, array $preset) use ($conn, &$modules): array {
    $module = $modules[$moduleKey] ??= al_load_module($moduleKey);
    if (!$module) {
        return ['value' => null, 'href' => '#'];
    }
    return [
        'value' => bn_try(fn() => al_count($conn, $module, al_state($conn, $module, $preset))),
        'href'  => al_url($module['page'], $preset),
    ];
};

// ===================== NEXT MONTH'S SCHEDULE REMINDER =====================
// 2026-12-08: the schedule is date-based (doctor_duty_days). From the 20th of
// the month, list active OPD doctors who have no duty dates next month - see
// dc_next_month_missing() in includes/duty_calendar.php (same reminder as on
// Doctor Schedules). Replaces the old weekly-schedule "coverage gaps" check.
require_once '../includes/duty_calendar.php';
$nextMonthMissing = bn_try(fn() => dc_next_month_missing($conn));
// 2026-12-14: when nothing is missing, the card says "All N OPD doctors have duty
// dates in <month>" - from dc_next_month_coverage(), the same OPD-doctor set
// dc_next_month_missing() checks, but without its day-20 gate. The line only
// shows when NO doctor is missing, so it is never a false "All" before the 20th.
$nextMonthCoverage = bn_try(fn() => dc_next_month_coverage($conn), null);
$nextMonthAllSet = !$nextMonthMissing && is_array($nextMonthCoverage)
    && $nextMonthCoverage['total'] > 0 && !$nextMonthCoverage['doctors'];


// ===================== RECENT ACTIVITIES =====================
// UNION across the real events available: new hospital-staff accounts,
// manually recorded stock batches, and sign-in/sign-out events from
// audit_log (module = 'auth', written by login.php / logout.php). Most
// recent first, capped at 8.
$activityResult = bn_try(fn() => $conn->query(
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
));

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

// ===================== CHART DATA (2026-12-13) =====================
// Small queries for the bento charts. Card numbers that have a records page
// use al_count() on the same preset as their link, like the stat cards above.

// Appointments today: admitted / cancelled / no-show (the ring).
$apptAdmitted  = $countOf('appointments', $cards['appts_today']['preset'] + ['checkin' => 'yes'])['value'];
$apptCancelled = $countOf('appointments', $cards['appts_today']['preset'] + ['status' => 'cancelled'])['value'];
$apptNoShow    = $countOf('appointments', $cards['appts_today']['preset'] + ['status' => 'no_show'])['value'];
$apptTotal     = $stats['appts_today']['value'];
$apptWaiting   = ($apptTotal === null || $apptAdmitted === null || $apptCancelled === null || $apptNoShow === null)
    ? null : max(0, $apptTotal - $apptAdmitted - $apptCancelled - $apptNoShow);
$apptPct = ($apptTotal && $apptAdmitted !== null) ? (int) round($apptAdmitted / $apptTotal * 100) : 0;

// Patient visits (= admitted appointments, by appointment date): last 30 days.
$days30   = bn_days(30);
$from30   = $days30[0];
$prevFrom = date('Y-m-d', strtotime('-59 day'));
$prevTo   = date('Y-m-d', strtotime('-30 day'));
$visits30 = $countOf('appointments', ['range' => 'custom', 'from' => $from30, 'to' => $today, 'checkin' => 'yes']);
$visitsPrev = $countOf('appointments', ['range' => 'custom', 'from' => $prevFrom, 'to' => $prevTo, 'checkin' => 'yes'])['value'];
$visitsChange = bn_change($visits30['value'], $visitsPrev, 'vs prior 30 days');
$visitsSeries = bn_try(function () use ($conn, $from30, $today, $days30) {
    $st = $conn->prepare(
        "SELECT DATE(a.slot_start) d, COUNT(*) c
         FROM appointments a
         JOIN users p ON p.user_id = a.patient_id
         JOIN users d ON d.user_id = a.doctor_id
         JOIN departments dep ON dep.department_id = a.department_id
         WHERE a.checked_in_at IS NOT NULL AND a.slot_start >= ? AND a.slot_start < DATE_ADD(?, INTERVAL 1 DAY)
         GROUP BY DATE(a.slot_start)"
    );
    $st->bind_param('ss', $from30, $today);
    $st->execute();
    $series = bn_series(bn_by_date($st->get_result()), $days30);
    $st->close();
    return $series;
}, []);

// Visits by department, this month (bars).
$monthStart = date('Y-m-01');
$deptVisits = bn_try(function () use ($conn, $monthStart, $today) {
    $st = $conn->prepare(
        "SELECT dep.department_name, COALESCE(NULLIF(dep.short_code, ''), dep.department_name) code, COUNT(*) c
         FROM appointments a
         JOIN users p ON p.user_id = a.patient_id
         JOIN users d ON d.user_id = a.doctor_id
         JOIN departments dep ON dep.department_id = a.department_id
         WHERE a.checked_in_at IS NOT NULL AND a.slot_start >= ? AND a.slot_start < DATE_ADD(?, INTERVAL 1 DAY)
         GROUP BY dep.department_id
         ORDER BY c DESC
         LIMIT 6"
    );
    $st->bind_param('ss', $monthStart, $today);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return $rows;
}, []);

// New patients in the last 7 days (pill on Total patients).
$newPatients = $countOf('patients', ['range' => 'custom', 'from' => date('Y-m-d', strtotime('-6 day')), 'to' => $today])['value'];

// Lab orders still pending, by the day they were ordered (last 7 days).
$days7 = bn_days(7);
$labSeries = bn_try(function () use ($conn, $days7) {
    $st = $conn->prepare(
        "SELECT DATE(created_at) d, COUNT(*) c FROM lab_orders
         WHERE status = 'pending' AND created_at >= ?
         GROUP BY DATE(created_at)"
    );
    $st->bind_param('s', $days7[0]);
    $st->execute();
    $series = bn_series(bn_by_date($st->get_result()), $days7);
    $st->close();
    return $series;
}, []);
$labLabels = array_map(static fn($d) => $d === date('Y-m-d') ? 'Today' : date('D', strtotime($d)), $days7);

// Stock batches today: deliveries (purchase orders) and donations.
$batchesDelivered = $countOf('stock-batches', $cards['batches']['preset'] + ['source' => 'purchase_order']);
$batchesDonated   = $countOf('stock-batches', $cards['batches']['preset'] + ['source' => 'donated']);

// Confined patients: admitted / discharged today, average stay so far.
$confineToday = bn_try(fn() => $conn->query(
    "SELECT SUM(date_confined = CURDATE()) admitted,
            SUM(discharge_date = CURDATE()) discharged,
            AVG(CASE WHEN discharge_date IS NULL THEN DATEDIFF(CURDATE(), date_confined) END) avg_stay
     FROM confinements
     WHERE date_confined = CURDATE() OR discharge_date = CURDATE() OR discharge_date IS NULL"
)->fetch_assoc());

// Active staff by role (same accounts as the Active Staff number).
$staffRoles = bn_try(function () use ($conn) {
    $res = $conn->query(
        "SELECT role, staff_type, COUNT(*) c FROM users
         WHERE role IN ('admin','pharmacist','staff','laboratory') AND is_active = 1 AND archived_at IS NULL
         GROUP BY role, staff_type"
    );
    $names = [
        'staff:front_desk' => 'Front desk', 'staff:inventory' => 'Pharmacy staff',
        'staff:storage_inspector' => 'Storage inspector', 'laboratory:' => 'Laboratory',
        'pharmacist:' => 'Head pharmacist', 'admin:' => 'Admin',
    ];
    $colors = ['Front desk' => 'var(--gm-primary)', 'Pharmacy staff' => 'var(--gm-sage)', 'Laboratory' => 'var(--gm-green)', 'Storage inspector' => 'var(--gm-amber)', 'Head pharmacist' => 'var(--gm-blue)', 'Admin' => 'var(--gm-n-900)'];
    $out = [];
    while ($r = $res->fetch_assoc()) {
        $k = $r['role'] . ':' . ($r['role'] === 'staff' ? ($r['staff_type'] ?: 'front_desk') : '');
        $name = $names[$k] ?? ucfirst($r['role']);
        $out[$name] = ($out[$name] ?? 0) + (int) $r['c'];
    }
    arsort($out);
    $parts = [];
    foreach ($out as $name => $c) {
        $parts[] = [$c, $colors[$name] ?? 'var(--gm-n-500)', $name];
    }
    return $parts;
}, []);

// Doctors on duty today (same set as Doctor Records > "Scheduled today").
$onDuty = $countOf('doctors', ['schedule' => 'today']);
$dutyDoctors = bn_try(function () use ($conn) {
    if (!function_exists('doctors_by_schedule_status')) {
        return [];
    }
    $ids = doctors_by_schedule_status($conn, ['available', 'half_day']);
    if (!$ids) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $st = $conn->prepare(
        "SELECT u.user_id, u.first_name, u.last_name, u.short_code, dep.department_name, dep.short_code dep_code
         FROM users u LEFT JOIN departments dep ON dep.department_id = u.department_id
         WHERE u.user_id IN ($ph) ORDER BY dep.department_name, u.last_name"
    );
    $st->bind_param(str_repeat('i', count($ids)), ...$ids);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return $rows;
}, []);
$avatarColors = ['var(--gm-primary)', 'var(--gm-green)', 'var(--gm-sage)', 'var(--gm-amber)', 'var(--gm-blue)', 'var(--gm-deep)'];
// 2026-12-14: one avatar code per on-duty doctor (shared by the avatars and
// the list rows), and today's duty time for the first 4 (the rows shown),
// from the same resolver Doctor Records uses. A half day with no times set
// shows no time.
$dutyRowsMax = 4;
foreach ($dutyDoctors as $i => $doc) {
    $code = trim((string) ($doc['short_code'] ?: ($doc['dep_code'] ?? '')));
    if ($code === '') {
        $code = strtoupper(mb_substr((string) $doc['first_name'], 0, 1) . mb_substr((string) $doc['last_name'], 0, 1));
    }
    $dutyDoctors[$i]['code'] = bn_short($code, 4);
    $dutyDoctors[$i]['name'] = 'Dr. ' . trim($doc['first_name'] . ' ' . $doc['last_name']);
    $dutyDoctors[$i]['time'] = '';
    if ($i < $dutyRowsMax && function_exists('resolve_effective_schedule')) {
        $eff = bn_try(fn() => resolve_effective_schedule($conn, (int) $doc['user_id'], date('Y-m-d')), null);
        if (!empty($eff['start']) && !empty($eff['end'])) {
            $dutyDoctors[$i]['time'] = date('g:i A', strtotime($eff['start'])) . ' – ' . date('g:i A', strtotime($eff['end']));
        }
    }
}

// Pharmacy alerts: bar widths relative to the three together.
$alertMax = max(1, (int) $stats['low']['value'] + (int) $stats['out']['value'] + (int) $stats['expired']['value']);

$activityDots = ['user-plus' => 'var(--bn-primary)', 'box' => 'var(--bn-green)', 'log-in' => 'var(--bn-sage)', 'log-out' => 'var(--gm-n-400)'];

$current_page = 'dashboard';
$v = static fn(string $f) => @filemtime(__DIR__ . '/../' . $f) ?: time();
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Home - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
    <link rel="stylesheet" href="../assets/css/fonts.css?v=<?= $v('assets/css/fonts.css') ?>">
    <link rel="stylesheet" href="../assets/css/bento-dashboard.css?v=<?= $v('assets/css/bento-dashboard.css') ?>">
</head>

<body class="bn-body">

    <div class="app-shell">

        <?php include 'includes/sidebar.php'; ?>

        <!-- Main content -->
        <main class="main-content bn-page">

            <header class="bn-top">
                <div>
                    <h1>Welcome back, <?php echo htmlspecialchars($adminFirstName); ?></h1>
                    <p>Here's what's happening across the hospital today.</p>
                </div>
                <span class="bn-date"><?php echo htmlspecialchars($todayLabel); ?></span>
            </header>

            <section class="bn-grid" aria-label="Hospital overview">

                <!-- Appointments today (ring: admitted share) -->
                <a class="bn-c bn-warm bn-s3 bn-m3 bn-r2" href="<?= htmlspecialchars($stats['appts_today']['href']) ?>" style="animation-delay:.00s;--o:1" title="View appointments today">
                    <div class="bn-lbl">Appointments today</div>
                    <div class="bn-sub">Admitted at the front desk</div>
                    <div class="bn-ring-wrap"><div class="bn-ring bn-chart" data-pct="<?= $apptPct ?>" data-label="admitted" data-color="var(--gm-primary)" data-size="170"></div></div>
                    <div style="text-align:center">
                        <div class="bn-big"<?= bn_count_attr($apptTotal) ?>><?= bn_n($apptTotal) ?></div>
                        <div class="bn-sub"><?= bn_n($apptAdmitted) ?> admitted · <?= bn_n($apptWaiting) ?> waiting · <?= bn_n($apptCancelled) ?> cancelled</div>
                    </div>
                </a>

                <!-- Patient visits, last 30 days -->
                <a class="bn-c bn-s5 bn-m3" href="<?= htmlspecialchars($visits30['href']) ?>" style="animation-delay:.05s;--o:6" title="View admitted appointments, last 30 days">
                    <div class="bn-big bn-40"<?= bn_count_attr($visits30['value']) ?>><?= bn_n($visits30['value']) ?></div>
                    <div class="bn-sub">Patient visits · last 30 days</div>
                    <div class="bn-row bn-vrow">
                        <?php if ($visitsChange): ?><span class="bn-pill <?= $visitsChange['tone'] ?>"><?= htmlspecialchars($visitsChange['text']) ?></span><?php endif; ?>
                        <div class="bn-sp"></div>
                        <div class="bn-area bn-chart bn-vchart" data-title="Patient visits, last 30 days" data-values="<?= bn_json($visitsSeries) ?>" data-labels="<?= bn_json(bn_day_labels($days30)) ?>" data-color="var(--gm-green)" data-h="80" data-unit="visits" data-empty="No visits in the last 30 days yet."></div>
                    </div>
                </a>

                <!-- Quick actions -->
                <div class="bn-c bn-dark bn-s4 bn-m3" style="animation-delay:.10s;--o:5">
                    <div class="bn-lbl">Quick actions</div>
                    <nav class="bn-qa" aria-label="Quick actions">
                        <a href="user-management.php?tab=doctors&amp;action=add"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="8.5" cy="7" r="4"></circle><line x1="20" y1="8" x2="20" y2="14"></line><line x1="23" y1="11" x2="17" y2="11"></line></svg>Add Doctor</a>
                        <a href="user-management.php?tab=staff&amp;action=add"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="8.5" cy="7" r="4"></circle><line x1="20" y1="8" x2="20" y2="14"></line><line x1="23" y1="11" x2="17" y2="11"></line></svg>Add Staff</a>
                        <a href="reports.php"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3v18h18"></path><path d="M18 17V9"></path><path d="M13 17V5"></path><path d="M8 17v-3"></path></svg>View Reports</a>
                        <!-- Was "medicine-catalog.php", which the admin portal doesn't have
                             (404). Medicine Stock is the admin's medicine list (2026-10-16). -->
                        <a href="inventory.php"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 8v13H3V8"></path><path d="M1 3h22v5H1z"></path><path d="M10 12h4"></path></svg>Medicine Stock</a>
                    </nav>
                </div>

                <!-- Hospital census, this month -->
                <div class="bn-c bn-sage bn-s6 bn-m6 bn-r2" style="animation-delay:.15s;--o:7">
                    <div class="bn-row">
                        <div class="bn-lbl">Hospital census · this month</div>
                        <div class="bn-sp"></div>
                        <span class="bn-sub">Outpatient visits by department</span>
                    </div>
                    <div class="bn-split">
                        <div style="flex:1.2;display:flex;flex-direction:column;gap:14px;min-width:0">
                            <a class="bn-mini" href="<?= htmlspecialchars($stats['patients']['href']) ?>" title="View all patients">
                                <div class="bn-sub">Total patients</div>
                                <div class="bn-mid"<?= bn_count_attr($stats['patients']['value']) ?>><?= bn_n($stats['patients']['value']) ?></div>
                                <?php if ($newPatients !== null): ?><span class="bn-pill <?= $newPatients > 0 ? 'bn-up' : 'bn-flat' ?>">+<?= number_format($newPatients) ?> new in 7 days</span><?php endif; ?>
                            </a>
                            <div class="bn-mini" style="flex:1;display:flex;flex-direction:column">
                                <div class="bn-sub">Visits this month, by department</div>
                                <div class="bn-barchart bn-chart" style="margin-top:auto;display:flex;flex-direction:column;flex:1"
                                    data-values="<?= bn_json(array_map(fn($r) => (int) $r['c'], $deptVisits)) ?>"
                                    data-labels="<?= bn_json(array_map(fn($r) => bn_short((string) $r['code'], 9), $deptVisits)) ?>"
                                    data-names="<?= bn_json(array_map(fn($r) => (string) $r['department_name'], $deptVisits)) ?>"
                                    data-unit="visits" data-empty="No visits yet this month."></div>
                            </div>
                        </div>
                        <div style="flex:1;display:flex;flex-direction:column;gap:14px;min-width:0">
                            <a class="bn-mini" href="<?= htmlspecialchars($stats['lab_pending']['href']) ?>" title="View pending lab requests">
                                <div class="bn-lbl" style="font-size:13px">Pending lab requests</div>
                                <div class="bn-mid"<?= bn_count_attr($stats['lab_pending']['value']) ?>><?= bn_n($stats['lab_pending']['value']) ?></div>
                                <div class="bn-sub">Still pending, by day ordered</div>
                                <div class="bn-area bn-chart" style="margin-top:6px" data-title="Lab orders still pending, by day ordered" data-values="<?= bn_json($labSeries) ?>" data-labels="<?= bn_json($labLabels) ?>" data-color="var(--gm-amber)" data-h="40" data-unit="pending" data-empty="Nothing ordered in the last 7 days is still pending."></div>
                            </a>
                            <a class="bn-mini" href="<?= htmlspecialchars($stats['batches']['href']) ?>" title="View stock batches recorded today">
                                <div class="bn-lbl" style="font-size:13px">Stock batches today</div>
                                <div class="bn-mid"<?= bn_count_attr($stats['batches']['value']) ?>><?= bn_n($stats['batches']['value']) ?></div>
                                <div class="bn-sub"><?= bn_n($batchesDelivered['value']) ?> from deliveries · <?= bn_n($batchesDonated['value']) ?> donated</div>
                            </a>
                        </div>
                    </div>
                </div>

                <!-- Doctors on duty today + next month's schedule reminder -->
                <div class="bn-c bn-s3 bn-m3 bn-r2" style="animation-delay:.20s;--o:<?= $nextMonthMissing ? 0 : 3 ?>">
                    <div class="bn-lbl">Doctors on duty today</div>
                    <?php if ($dutyDoctors): ?>
                        <div class="bn-avs" role="list" aria-label="Doctors on duty today">
                            <?php foreach (array_slice($dutyDoctors, 0, 5) as $i => $doc):
                                $tipText = $doc['name'] . ($doc['department_name'] ? ' · ' . $doc['department_name'] : ''); ?>
                                <span class="bn-av" role="listitem" tabindex="0" style="background:<?= $avatarColors[$i % count($avatarColors)] ?>" data-t="<?= htmlspecialchars($tipText) ?>" aria-label="<?= htmlspecialchars($tipText) ?>"><?= htmlspecialchars($doc['code']) ?></span>
                            <?php endforeach; ?>
                            <?php if (count($dutyDoctors) > 5): ?>
                                <span class="bn-av" role="listitem" style="background:var(--gm-n-900)" aria-label="and <?= count($dutyDoctors) - 5 ?> more">+<?= count($dutyDoctors) - 5 ?></span>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <p class="bn-empty" style="margin:10px 0 6px">No doctors on duty today.</p>
                    <?php endif; ?>
                    <?php if (!$nextMonthMissing && $dutyDoctors): ?>
                        <!-- 2026-12-14: who is on duty, with today's duty time (max 4
                             rows; the rest under Doctor Records > Scheduled today).
                             Rows tooltip and take keyboard focus like the avatars. -->
                        <ul class="bn-list bn-duty" aria-label="On duty today, with duty times">
                            <?php foreach (array_slice($dutyDoctors, 0, $dutyRowsMax) as $i => $doc):
                                $tipText = $doc['name'] . ($doc['department_name'] ? ' · ' . $doc['department_name'] : '') . ($doc['time'] !== '' ? ' · ' . $doc['time'] : ''); ?>
                                <li tabindex="0" data-t="<?= htmlspecialchars($tipText) ?>" aria-label="<?= htmlspecialchars($tipText) ?>">
                                    <span class="bn-av" style="background:<?= $avatarColors[$i % count($avatarColors)] ?>" aria-hidden="true"><?= htmlspecialchars($doc['code']) ?></span>
                                    <span class="bn-txt" aria-hidden="true"><b><?= htmlspecialchars($doc['name']) ?></b><?php if ($doc['department_name'] || $doc['time'] !== ''): ?><span class="bn-sub"><?= htmlspecialchars((string) $doc['department_name']) ?><?= $doc['department_name'] && $doc['time'] !== '' ? ' · ' : '' ?><?= htmlspecialchars($doc['time']) ?></span><?php endif; ?></span>
                                </li>
                            <?php endforeach; ?>
                            <?php if (count($dutyDoctors) > $dutyRowsMax): ?>
                                <li class="bn-more"><a class="bn-tlink" href="<?= htmlspecialchars($onDuty['href']) ?>" title="View all doctors scheduled today">+<?= count($dutyDoctors) - $dutyRowsMax ?> more</a></li>
                            <?php endif; ?>
                        </ul>
                    <?php endif; ?>
                    <!-- 2026-12-14: "Active doctors" + the number work like the other link
                         cards (hover tint + ↗, no underline). The whole block is the link;
                         the "on duty" pill stays its own link on top of it. -->
                    <div class="bn-stat">
                        <a class="bn-sub bn-stretch" href="<?= htmlspecialchars($stats['doctors']['href']) ?>" title="View active doctors">Active doctors</a>
                        <div class="bn-row">
                            <div class="bn-big"<?= bn_count_attr($stats['doctors']['value']) ?>><?= bn_n($stats['doctors']['value']) ?></div>
                            <a class="bn-pill bn-up" href="<?= htmlspecialchars($onDuty['href']) ?>" title="View doctors scheduled today"><?= bn_n($onDuty['value']) ?> on duty</a>
                        </div>
                    </div>
                    <?php if ($nextMonthMissing): ?>
                        <!-- Next month's schedule reminder (2026-12-08): from the 20th,
                             active OPD doctors with no duty dates next month
                             (dc_next_month_missing(), includes/duty_calendar.php). -->
                        <div class="bn-alert" role="status">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>
                            <span><b><?= count($nextMonthMissing['doctors']) ?> doctor<?= count($nextMonthMissing['doctors']) === 1 ? '' : 's' ?></b> ha<?= count($nextMonthMissing['doctors']) === 1 ? 's' : 've' ?> no duty dates in <?= htmlspecialchars($nextMonthMissing['label']) ?>, so patients see "No available dates yet": <?= htmlspecialchars(implode(', ', $nextMonthMissing['doctors'])) ?>.</span>
                        </div>
                        <div class="bn-push"></div><a class="bn-btn" href="doctor-schedule.php?tab=setup&amp;month=<?= htmlspecialchars($nextMonthMissing['month']) ?>">Set up <?= htmlspecialchars($nextMonthMissing['label']) ?></a>
                    <?php else: ?>
                        <div class="bn-push"></div>
                        <?php if ($nextMonthAllSet): ?>
                            <p class="bn-ok" role="status"><span aria-hidden="true">✓</span> All <?= (int) $nextMonthCoverage['total'] ?> OPD doctor<?= (int) $nextMonthCoverage['total'] === 1 ? ' has' : 's have' ?> duty dates in <?= htmlspecialchars($nextMonthCoverage['month_name']) ?></p>
                        <?php endif; ?>
                        <a class="bn-btn bn-ghost" href="doctor-schedule.php">Doctor schedules</a>
                    <?php endif; ?>
                </div>

                <!-- Pharmacy alerts: each row opens Medicine Stock with its filter -->
                <div class="bn-c bn-s3 bn-m3" style="animation-delay:.25s;--o:2">
                    <div class="bn-lbl">Pharmacy alerts</div>
                    <?php foreach ([['low', 'Low stock', 'var(--bn-amber)', 'var(--bn-amber-text)'], ['out', 'Out of stock', 'var(--bn-red)', 'var(--bn-red-text)'], ['expired', 'Expired', 'var(--bn-red)', 'var(--bn-red-text)']] as [$k, $label, $fill, $txt]): ?>
                        <a class="bn-hbar" href="<?= htmlspecialchars($stats[$k]['href']) ?>" title="View <?= strtolower($label) ?> medicines">
                            <div class="bn-t"><span><?= $label ?></span><b style="color:<?= $txt ?>"><?= bn_n($stats[$k]['value']) ?></b></div>
                            <div class="bn-track"><div class="bn-fill" style="width:<?= round((int) $stats[$k]['value'] / $alertMax * 100, 1) ?>%;background:<?= $fill ?>"></div></div>
                        </a>
                    <?php endforeach; ?>
                </div>

                <!-- Recent activities -->
                <div class="bn-c bn-s5 bn-m6 bn-last" style="animation-delay:.30s;--o:9">
                    <div class="bn-row">
                        <h2 class="bn-lbl" style="margin:0">Recent activities</h2>
                        <div class="bn-sp"></div><span class="bn-sub">Latest 8</span>
                    </div>
                    <?php if (!$activity): ?>
                        <p class="bn-empty">No activity yet.</p>
                    <?php else: ?>
                        <ul class="bn-list">
                            <?php foreach ($activity as $item): ?>
                                <li>
                                    <span class="bn-dot" style="background:<?= $activityDots[$item['icon']] ?? 'var(--bn-primary)' ?>"></span>
                                    <span class="bn-txt" data-cut data-t="<?= htmlspecialchars($item['text']) ?>"><?= htmlspecialchars($item['text']) ?></span>
                                    <span class="bn-sub"><?= htmlspecialchars($item['time']) ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>

                <!-- Confined patients -->
                <a class="bn-c bn-s4 bn-m6" href="<?= htmlspecialchars($stats['confined']['href']) ?>" style="animation-delay:.35s;--o:4" title="View confined patients">
                    <div class="bn-lbl">Confined patients</div>
                    <div class="bn-row" style="margin-top:4px">
                        <div class="bn-big"<?= bn_count_attr($stats['confined']['value']) ?>><?= bn_n($stats['confined']['value']) ?></div>
                        <?php if ($confineToday && (int) $confineToday['admitted'] > 0): ?><span class="bn-pill bn-up">+<?= (int) $confineToday['admitted'] ?> today</span><?php endif; ?>
                    </div>
                    <div class="bn-minis">
                        <div class="bn-mini bn-mini-sm"><div class="bn-sub">Admitted today</div><b><?= $confineToday ? (int) $confineToday['admitted'] : '—' ?></b></div>
                        <div class="bn-mini bn-mini-sm"><div class="bn-sub">Discharged today</div><b><?= $confineToday ? (int) $confineToday['discharged'] : '—' ?></b></div>
                        <div class="bn-mini bn-mini-sm"><div class="bn-sub">Avg stay so far</div><b><?= ($confineToday && $confineToday['avg_stay'] !== null) ? number_format((float) $confineToday['avg_stay'], 1) . ' d' : '—' ?></b></div>
                    </div>
                </a>

                <!-- Active staff by role -->
                <a class="bn-c bn-s3 bn-m3" href="<?= htmlspecialchars($stats['staff']['href']) ?>" style="animation-delay:.40s;--o:8" title="Open User Management">
                    <div class="bn-lbl">Active staff</div>
                    <div class="bn-row"><div class="bn-big"<?= bn_count_attr($stats['staff']['value']) ?>><?= bn_n($stats['staff']['value']) ?></div><span class="bn-sub">accounts</span></div>
                    <div class="bn-drow">
                        <div class="bn-donut bn-chart" data-size="110" data-parts="<?= bn_json($staffRoles) ?>" data-empty="No staff accounts yet."></div>
                        <?php if ($staffRoles): ?>
                            <ul class="bn-list bn-keys">
                                <?php foreach (array_slice($staffRoles, 0, 4) as [$c, $col, $name]): ?>
                                    <li><span class="bn-dot" style="background:<?= $col ?>"></span><span class="bn-txt"><?= htmlspecialchars($name) ?></span><b><?= (int) $c ?></b></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                </a>
            </section>

            <footer class="page-footer">
                <p>&copy; <?php echo date("Y"); ?> GabayMed Hospital Management System</p>
            </footer>

        </main>
    </div>

    <script src="../assets/js/bento-charts.js?v=<?= $v('assets/js/bento-charts.js') ?>" defer></script>
</body>

</html>

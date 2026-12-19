<?php
// staff/schedule-conflicts.php
// Front desk - DOCTOR AVAILABILITY (read-only). The file name / nav key stay
// "schedule-conflicts" so old links and notifications keep working; the page
// stopped being a conflicts queue long ago (rescheduling around a doctor's
// leave is the doctor's own job - doctor/my-schedule.php).
//
// REDESIGN (2026-10-15, panel revision; draft "doctor-availability-draft"):
//   * Icon panels - Available / Half day / On leave / Off duty on the chosen
//     day; clicking one filters the cards.
//   * Week strip - Mon..Sun of the chosen week, each with a small bar of who
//     is in; click a day to open it. Prev / Today / Next week.
//   * Department TABS (All + each department that has active doctors, with
//     "X of Y in"), then the legend, then one card per doctor:
//       status ("In now" when it's today and within their hours), hours,
//       patients booked vs. the day's limit (Full when reached), leave reason,
//       and when a doctor who isn't in is next in (looks 60 days ahead).
//   * Week view - every doctor x 7 days.
//   * Month view (2026-12-18, draft docs/doctor-availability-month-draft.html)
//     - a calendar of the chosen day's month (Mon..Sun rows). Each day: "x of
//     y in" and a chip per doctor on duty (surname, dot in the department
//     colour - the department tabs show the same dots; half day amber, on leave red and struck through;
//     off duty not listed; 4 chips then "+n more"). Clicking a day fills the
//     side panel: every doctor's hours, leave reason and "booked of limit",
//     plus who is off duty, and "Open this day" (the Day view). Department
//     tabs and the name search filter it. Prev / This month / Next month.
//     Phones: a list of the month's days.
//   * "View day" opens a FLOATING details panel (2026-12-07; same look as the
//     records panels, assets/css/admin-list.css): day summary, the doctor's
//     week, patients (with Check in) and time slots, loaded from
//     staff/doctor-day-ajax.php - assets/js/doctor-day-panel.js.
//     ?doctor=<id> in the address opens it on load (old links).
//   * Front desk sees only doctors of departments that take outpatient
//     bookings - the same rule as patient booking and walk-ins
//     (includes/doctor_day.php, is_outpatient_bookable()). Surgery doctors
//     appear nowhere here: no card, no tab, not in any "x of y in" count.
// Everything comes from resolve_effective_schedule() (includes/schedule_resolver.php)
// - the same source as booking and the admin's schedules - plus appointments.
// Departments are whatever is set up in Admin; a department only gets a tab
// while it has an active doctor.

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('front_desk');
require_once '../config/db.php';
require_once '../includes/no_show_policy.php';
require_once '../includes/schedule_resolver.php';
require_once '../includes/duty_calendar.php'; // dc_dept_style(): department colour + short label (month view)
require_once '../includes/slot_grid.php';
require_once '../includes/doctor_day.php'; // shared with the View day panel (2026-12-07)

run_no_show_sweep($conn);

$staffFirstName = $_SESSION['first_name'] ?? '';
$staffLastName  = $_SESSION['last_name'] ?? '';
$current_page = 'schedule-conflicts';

// ---- What is being looked at (all in the address bar) ----------------------
$g = fn(string $k): string => trim((string) ($_GET[$k] ?? ''));
$today = date('Y-m-d');
$date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $g('date')) && strtotime($g('date')) ? date('Y-m-d', strtotime($g('date'))) : $today;
$isToday = $date === $today;
$q = mb_substr($g('q'), 0, 60);
$view = in_array($g('view'), ['week', 'month'], true) ? $g('view') : 'day';
$show = in_array($g('show'), ['in', 'out'], true) ? $g('show') : '';
$st = in_array($g('st'), ['available', 'half_day', 'leave', 'off_duty'], true) ? $g('st') : '';
$dep = $g('dep') === '' ? 'all' : (ctype_digit($g('dep')) ? (int) $g('dep') : 'all');
$drawerId = ctype_digit($g('doctor')) ? (int) $g('doctor') : 0;

$base = array_filter([
    'date' => $date !== $today ? $date : null,
    'q' => $q ?: null,
    'view' => $view !== 'day' ? $view : null,
    'show' => $show ?: null,
    'st' => $st ?: null,
    'dep' => $dep !== 'all' ? $dep : null
], fn($v) => $v !== null);
$link = function (array $change = []) use ($base): string {
    $p = array_filter(array_merge($base, $change), fn($v) => $v !== null && $v !== '');
    return 'schedule-conflicts.php' . ($p ? '?' . http_build_query($p) : '');
};

// ---- The week of the chosen day (Mon..Sun) ---------------------------------
$weekStart = date('Y-m-d', strtotime($date . ' -' . ((int) date('N', strtotime($date)) - 1) . ' days'));
$week = [];
for ($i = 0; $i < 7; $i++) {
    $week[] = date('Y-m-d', strtotime($weekStart . " +$i days"));
}

// ---- Month view (2026-12-18): Monday of the week holding the 1st to the
// Sunday of the week holding the last day; one row of 7 days per week.
$monthFirst = date('Y-m-01', strtotime($date));
$monthLast = date('Y-m-t', strtotime($date));
$monthWeeks = [];
if ($view === 'month') {
    $d0 = date('Y-m-d', strtotime($monthFirst . ' -' . ((int) date('N', strtotime($monthFirst)) - 1) . ' days'));
    while ($d0 <= $monthLast) {
        $row = [];
        for ($i = 0; $i < 7; $i++) {
            $row[] = date('Y-m-d', strtotime($d0 . " +$i days"));
        }
        $monthWeeks[] = $row;
        $d0 = date('Y-m-d', strtotime($d0 . ' +7 days'));
    }
}

// ---- Doctors (active), name search ------------------------------------------
$sql = "SELECT u.user_id, u.first_name, u.last_name, u.department_id, d.department_name, d.short_code
        FROM users u LEFT JOIN departments d ON d.department_id = u.department_id
        WHERE u.role = 'doctor' AND u.is_active = 1";
if ($q !== '') {
    $sql .= " AND CONCAT(u.first_name, ' ', u.last_name) LIKE ?";
}
$stmt = $conn->prepare($sql . " ORDER BY d.department_name ASC, u.last_name ASC, u.first_name ASC");
if ($q !== '') {
    $like = '%' . $q . '%';
    $stmt->bind_param('s', $like);
}
$stmt->execute();
$doctors = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
// Only departments that take outpatient bookings (not Surgery) - same rule
// as patient booking / walk-ins. Doctors left out here are left out of every
// card, tab and count below.
$bookableDeptIds = bookable_department_ids($conn);
$doctors = array_values(array_filter($doctors, fn($d) => in_array((int) ($d['department_id'] ?? 0), $bookableDeptIds, true)));

// Schedules for the whole week (and, in the month view, every day shown).
$schedDays = array_values(array_unique(array_merge($week, ...($monthWeeks ?: [[]]))));
$sched = [];
foreach ($doctors as $doc) {
    foreach ($schedDays as $day) {
        $sched[(int) $doc['user_id']][$day] = resolve_effective_schedule($conn, (int) $doc['user_id'], $day);
    }
}
$isIn = fn(array $s): bool => da_is_in($s);

// Patients booked / admitted on the chosen day, per doctor.
$booked = $admitted = [];
$stmt = $conn->prepare(
    "SELECT doctor_id, COUNT(*) AS n, SUM(checked_in_at IS NOT NULL) AS a FROM appointments
     WHERE status IN ('pending','confirmed','completed') AND DATE(slot_start) = ? GROUP BY doctor_id"
);
$stmt->bind_param('s', $date);
$stmt->execute();
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
    $booked[(int) $r['doctor_id']] = (int) $r['n'];
    $admitted[(int) $r['doctor_id']] = (int) $r['a'];
}
$stmt->close();

/** When a doctor who isn't in on $from is next on duty (up to 60 days ahead). */
$nextIn = fn(int $doctorId, string $from): ?array => da_next_in($conn, $doctorId, $from);

// DA_STATUS, DA_LEAVE, DA_COLORS: includes/doctor_day.php

$fmtTime = fn(?string $t): string => $t ? date('g:i A', strtotime($t)) : '';
$hours = fn(array $s): string => $s['start'] && $s['end'] ? date('g:i A', strtotime($s['start'])) . ' – ' . date('g:i A', strtotime($s['end'])) : '';
$initials = fn(array $d): string => da_initials($d['first_name'], $d['last_name']);
$color = fn(int $id): string => da_color($id);
$leaveText = function (array $s): string {
    $kind = DA_LEAVE[$s['override_status'] ?? ''] ?? 'On leave';
    return $kind . ($s['reason'] ? ' — ' . $s['reason'] : '');
};
$nowIn = function (array $s) use ($isToday): bool {
    if (!$isToday || !$s['on_duty'] || !$s['start'] || !$s['end']) {
        return false;
    }
    $now = date('H:i:s');
    return $now >= $s['start'] && $now < $s['end'];
};

// ---- Departments (tabs) ----------------------------------------------------
$deps = [];
foreach ($doctors as $doc) {
    $key = (int) ($doc['department_id'] ?? 0);
    $deps[$key] ??= ['name' => $doc['department_name'] ?: 'No department', 'total' => 0, 'in' => 0];
    $deps[$key]['total']++;
    if ($isIn($sched[(int) $doc['user_id']][$date])) {
        $deps[$key]['in']++;
    }
}
uasort($deps, fn($a, $b) => strcmp($a['name'], $b['name']));
if ($dep !== 'all' && !isset($deps[$dep])) {
    $dep = 'all';
}
$inDep = fn(array $doc): bool => $dep === 'all' || (int) ($doc['department_id'] ?? 0) === $dep;

// ---- Panels (chosen day, chosen department) --------------------------------
$panel = ['available' => 0, 'half_day' => 0, 'leave' => 0, 'off_duty' => 0];
foreach ($doctors as $doc) {
    if ($inDep($doc)) {
        $panel[$sched[(int) $doc['user_id']][$date]['calendar_status']]++;
    }
}

// ---- Cards for the chosen day ----------------------------------------------
$cards = [];
foreach ($doctors as $doc) {
    $id = (int) $doc['user_id'];
    $s = $sched[$id][$date];
    if (!$inDep($doc)) continue;
    if ($st !== '' && $s['calendar_status'] !== $st) continue;
    if ($show === 'in' && !$isIn($s)) continue;
    if ($show === 'out' && $isIn($s)) continue;
    $doc['s'] = $s;
    $doc['booked'] = $booked[$id] ?? 0;
    $doc['next'] = $isIn($s) ? null : $nextIn($id, $date);
    $cards[] = $doc;
}
// In first, then by department and name.
usort($cards, fn($a, $b) => [!$isIn($a['s']), (string) $a['department_name'], $a['last_name']] <=> [!$isIn($b['s']), (string) $b['department_name'], $b['last_name']]);

// Nothing in for this filter: when is someone (of those shown) next in?
$emptyNext = null;
if (!$cards || !array_filter($cards, fn($c) => $isIn($c['s']))) {
    foreach ($doctors as $doc) {
        if (!$inDep($doc)) continue;
        $n = $nextIn((int) $doc['user_id'], $date);
        if ($n && (!$emptyNext || $n['date'] < $emptyNext['date'])) {
            $emptyNext = $n + ['doc' => $doc];
        }
    }
}

// ---- View day panel: ?doctor=<id> opens it on load, only for a doctor the
// front desk may see (anyone else is simply ignored here; the endpoint
// answers 404 for them too).
$openDoctor = $drawerId > 0 && da_front_desk_doctor($conn, $drawerId) ? $drawerId : 0;
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Doctor Availability - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-list.css"><!-- floating panel look (2026-12-07) -->
    <link rel="stylesheet" href="../assets/css/doctor-availability.css">
    <link rel="stylesheet" href="../assets/css/emergency-handover.css?v=<?= @filemtime(__DIR__ . '/../assets/css/emergency-handover.css') ?>"><!-- emergency hand-over (2026-12-12) -->
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content da-page">
            <header class="page-header">
                <div>
                    <h1>Doctor Availability</h1>
                    <p class="page-subtitle">Who's on duty, their hours and how full their day is &mdash; before booking a walk-in or answering a patient's call. Read-only; schedules are set in Admin &rsaquo; Doctor Schedules.</p>
                </div>
            </header>

            <!-- Icon panels: the chosen day (and department); click to filter. -->
            <section class="da-stats">
                <?php
                $panels = [
                    'available' => ['da-ic-av', '<polyline points="20 6 9 17 4 12"></polyline>', 'Available' . ($isToday ? ' today' : '')],
                    'half_day'  => ['da-ic-half', '<circle cx="12" cy="12" r="9"></circle><path d="M12 3a9 9 0 0 1 0 18z" fill="currentColor"></path>', 'Half day'],
                    'leave'     => ['da-ic-leave', '<rect x="3" y="4" width="18" height="17" rx="2"></rect><line x1="3" y1="9" x2="21" y2="9"></line><line x1="9" y1="13" x2="15" y2="19"></line><line x1="15" y1="13" x2="9" y2="19"></line>', 'On leave'],
                    'off_duty'  => ['da-ic-off', '<path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path>', 'Off duty'],
                ];
                foreach ($panels as $key => [$cls, $svg, $label]): ?>
                    <a class="da-stat<?php echo $st === $key ? ' on' : ''; ?>" href="<?php echo htmlspecialchars($link(['st' => $st === $key ? null : $key, 'view' => null, 'doctor' => null])); ?>">
                        <span class="da-stat-ic <?php echo $cls; ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><?php echo $svg; ?></svg></span>
                        <span><b><?php echo $panel[$key]; ?></b><small><?php echo $label; ?></small></span>
                    </a>
                <?php endforeach; ?>
            </section>

            <section class="card da-top">
                <div class="da-datebar">
                    <?php if ($view === 'month'): ?>
                        <h2><?php echo date('F Y', strtotime($monthFirst)); ?></h2>
                    <?php else: ?>
                        <h2><?php echo date('l, F j, Y', strtotime($date)); ?></h2>
                        <?php if ($isToday): ?><span class="da-today">Today</span><?php endif; ?>
                    <?php endif; ?>
                    <span class="da-grow"></span>
                    <form method="GET" class="da-jump">
                        <?php foreach (array_diff_key($base, ['date' => 1]) as $k => $v): ?><input type="hidden" name="<?php echo $k; ?>" value="<?php echo htmlspecialchars((string) $v); ?>"><?php endforeach; ?>
                        <input type="date" name="date" value="<?php echo $date; ?>" aria-label="Go to date" onchange="this.form.submit()">
                    </form>
                    <?php if ($view === 'month'):
                        // Prev / next month open on its 1st (or today, for this month).
                        $mPrev = date('Y-m-01', strtotime($monthFirst . ' -1 month'));
                        $mNext = date('Y-m-01', strtotime($monthFirst . ' +1 month'));
                        $mDate = fn(string $first): ?string => $first === date('Y-m-01', strtotime($today)) ? null : $first; ?>
                        <nav class="da-nav" aria-label="Month">
                            <a href="<?php echo htmlspecialchars($link(['date' => $mDate($mPrev), 'doctor' => null])); ?>">&lsaquo; <?php echo date('M', strtotime($mPrev)); ?></a>
                            <a href="<?php echo htmlspecialchars($link(['date' => null, 'doctor' => null])); ?>">This month</a>
                            <a href="<?php echo htmlspecialchars($link(['date' => $mDate($mNext), 'doctor' => null])); ?>"><?php echo date('M', strtotime($mNext)); ?> &rsaquo;</a>
                        </nav>
                    <?php else: ?>
                        <nav class="da-nav" aria-label="Week">
                            <a href="<?php echo htmlspecialchars($link(['date' => date('Y-m-d', strtotime($date . ' -7 days')), 'doctor' => null])); ?>">&lsaquo; Prev week</a>
                            <a href="<?php echo htmlspecialchars($link(['date' => null, 'doctor' => null])); ?>">Today</a>
                            <a href="<?php echo htmlspecialchars($link(['date' => date('Y-m-d', strtotime($date . ' +7 days')), 'doctor' => null])); ?>">Next week &rsaquo;</a>
                        </nav>
                    <?php endif; ?>
                </div>
                <div class="da-week"<?php echo $view === 'month' ? ' hidden' : ''; ?>>
                    <?php foreach ($week as $day):
                        $list = array_values(array_filter($doctors, $inDep));
                        $inN = count(array_filter($list, fn($d) => $isIn($sched[(int) $d['user_id']][$day]))); ?>
                        <a class="da-day<?php echo $day === $date ? ' on' : ''; ?>" href="<?php echo htmlspecialchars($link(['date' => $day === $today ? null : $day, 'doctor' => null])); ?>">
                            <small><?php echo date('D', strtotime($day)); ?><?php echo $day === $today ? ' · today' : ''; ?></small>
                            <b><?php echo date('M j', strtotime($day)); ?></b>
                            <span class="da-bar"><?php foreach ($list as $d): ?><i class="b-<?php echo DA_STATUS[$sched[(int) $d['user_id']][$day]['calendar_status']][1]; ?>"></i><?php endforeach; ?></span>
                            <span class="da-cnt"><?php echo $inN; ?> of <?php echo count($list); ?> in</span>
                        </a>
                    <?php endforeach; ?>
                </div>
                <form method="GET" class="da-filters" id="daFilters">
                    <?php foreach (['date' => $base['date'] ?? null, 'view' => $base['view'] ?? null, 'dep' => $base['dep'] ?? null, 'st' => $base['st'] ?? null] as $k => $v): if ($v === null) continue; ?>
                        <input type="hidden" name="<?php echo $k; ?>" value="<?php echo htmlspecialchars((string) $v); ?>">
                    <?php endforeach; ?>
                    <label>Doctor<input type="text" data-search-box name="q" value="<?php echo htmlspecialchars($q); ?>" placeholder="Search by name..."></label>
                    <label>Show<select name="show">
                            <option value="">Everyone</option>
                            <option value="in" <?php echo $show === 'in' ? ' selected' : ''; ?>>Available / half day only</option>
                            <option value="out" <?php echo $show === 'out' ? ' selected' : ''; ?>>Not in (leave, off duty)</option>
                        </select></label>
                    <div class="da-seg" role="group" aria-label="View">
                        <a class="<?php echo $view === 'day' ? 'on' : ''; ?>" href="<?php echo htmlspecialchars($link(['view' => null, 'doctor' => null])); ?>">Day</a>
                        <a class="<?php echo $view === 'week' ? 'on' : ''; ?>" href="<?php echo htmlspecialchars($link(['view' => 'week', 'doctor' => null])); ?>">Week</a>
                        <a class="<?php echo $view === 'month' ? 'on' : ''; ?>" href="<?php echo htmlspecialchars($link(['view' => 'month', 'doctor' => null])); ?>">Month</a>
                    </div>
                </form>
            </section>

            <!-- Department tabs + legend, then the doctors. -->
            <nav class="da-tabs" aria-label="Departments">
                <?php $allIn = array_sum(array_column($deps, 'in'));
                $allN = array_sum(array_column($deps, 'total')); ?>
                <a class="<?php echo $dep === 'all' ? 'on' : ''; ?>" href="<?php echo htmlspecialchars($link(['dep' => null, 'doctor' => null])); ?>">All departments <em class="<?php echo $allIn ? 'in' : 'none'; ?>"><?php echo $allIn; ?> of <?php echo $allN; ?> in</em></a>
                <?php foreach ($deps as $id => $d): ?>
                    <?php // Month view: the department's colour, as on the calendar chips.
                    $tabDot = '';
                    if ($view === 'month') {
                        foreach ($doctors as $dd) {
                            if ((int) $dd['department_id'] === (int) $id) {
                                $tabDot = '<b class="dm-dot" style="background:' . dc_dept_style((string) $dd['department_name'], $dd['short_code'] ?? null)[1] . '"></b>';
                                break;
                            }
                        }
                    } ?>
                    <a class="<?php echo $dep === $id ? 'on' : ''; ?>" href="<?php echo htmlspecialchars($link(['dep' => $id, 'doctor' => null])); ?>"><?php echo $tabDot . htmlspecialchars($d['name']); ?> <em class="<?php echo $d['in'] ? 'in' : 'none'; ?>"><?php echo $d['in']; ?> of <?php echo $d['total']; ?> in</em></a>
                <?php endforeach; ?>
            </nav>
            <div class="da-legend">
                <span><span class="da-pill p-av"><span class="da-dot"></span> In now</span> on duty and within hours right now (today only)</span>
                <span class="da-pill p-av">Available</span><span class="da-pill p-half">Half day</span><span class="da-pill p-leave">On leave</span><span class="da-pill p-off">Off duty</span>
                <span><?php echo $view !== 'day' ? 'Click a day to open it.' : 'Booked = appointments that day (not cancelled) out of the doctor\'s patient limit.'; ?></span>
            </div>

            <?php if ($view === 'day'): ?>
                <?php if (!$cards): ?>
                    <section class="card da-empty">
                        <b><?php echo $doctors ? 'No doctor matches' : 'No doctors found'; ?><?php echo $dep !== 'all' ? ' in ' . htmlspecialchars($deps[$dep]['name']) : ''; ?> on <?php echo date('l, M j', strtotime($date)); ?></b>
                        <?php if ($emptyNext): ?><p>Dr. <?php echo htmlspecialchars($emptyNext['doc']['first_name'] . ' ' . $emptyNext['doc']['last_name']); ?> is next in on <b><?php echo date('l, M j', strtotime($emptyNext['date'])); ?></b> (from <?php echo $fmtTime($emptyNext['start']); ?>).</p><?php endif; ?>
                        <p>
                            <?php if ($emptyNext): ?><a class="btn btn-secondary btn-sm" href="<?php echo htmlspecialchars($link(['date' => $emptyNext['date'], 'st' => null, 'show' => null])); ?>">Show <?php echo date('l, M j', strtotime($emptyNext['date'])); ?></a><?php endif; ?>
                            <a class="btn btn-secondary btn-sm" href="schedule-conflicts.php<?php echo $date !== $today ? '?date=' . $date : ''; ?>">Clear filters</a>
                        </p>
                    </section>
                <?php else: ?>
                    <?php if ($emptyNext && $st === '' && $show === ''): ?>
                        <div class="da-note">Nobody here is in on <?php echo date('l, M j', strtotime($date)); ?>. Dr. <?php echo htmlspecialchars($emptyNext['doc']['first_name'] . ' ' . $emptyNext['doc']['last_name']); ?> is next in on <b><?php echo date('l, M j', strtotime($emptyNext['date'])); ?></b>. <a href="<?php echo htmlspecialchars($link(['date' => $emptyNext['date']])); ?>">Show that day &rsaquo;</a></div>
                    <?php endif; ?>
                    <section class="da-grid">
                        <?php foreach ($cards as $c): $s = $c['s'];
                            [$label, $tone] = DA_STATUS[$s['calendar_status']];
                            $id = (int) $c['user_id'];
                            $max = (int) ($s['max_patients'] ?? 0);
                            $full = $max > 0 && $c['booked'] >= $max;
                            $pct = $max > 0 ? min(100, (int) round($c['booked'] / $max * 100)) : 0; ?>
                            <article class="da-doc st-<?php echo $tone; ?>">
                                <?php if ($nowIn($s)): ?><span class="da-pill p-av da-corner"><span class="da-dot"></span> In now</span>
                                <?php else: ?><span class="da-pill p-<?php echo $tone; ?> da-corner"><?php echo $label; ?></span><?php endif; ?>
                                <div class="da-doc-top">
                                    <span class="da-av" style="background:<?php echo $color($id); ?>"><?php echo htmlspecialchars($initials($c)); ?></span>
                                    <div>
                                        <div class="da-name">Dr. <?php echo htmlspecialchars($c['first_name'] . ' ' . $c['last_name']); ?></div>
                                        <div class="da-dep"><?php echo htmlspecialchars($c['department_name'] ?: 'No department'); ?></div>
                                    </div>
                                </div>
                                <?php if ($isIn($s)): ?>
                                    <div class="da-rows">
                                        <div><small>Hours</small><?php echo $hours($s); ?></div>
                                        <div><small>Booked</small><b><?php echo $c['booked']; ?></b><?php if ($max): ?> / <?php echo $max; ?> &middot; <?php echo $full ? '<span class="da-full">Full</span>' : ($max - $c['booked']) . ' left'; ?>
                                                <span class="da-load"><i class="<?php echo $full ? 'l-full' : ($pct >= 75 ? 'l-high' : ''); ?>" style="width:<?php echo $pct; ?>%"></i></span><?php endif; ?>
                                        </div>
                                    </div>
                                <?php elseif ($s['calendar_status'] === 'leave'): ?>
                                    <div class="da-reason"><?php echo htmlspecialchars($leaveText($s)); ?></div>
                                    <div class="da-next"><?php echo $c['next'] ? 'Back on <b>' . date('D, M j', strtotime($c['next']['date'])) . ' &middot; ' . $fmtTime($c['next']['start']) . '</b>' : 'Not scheduled in the next 60 days'; ?></div>
                                <?php else: ?>
                                    <div class="da-next">Not scheduled <?php echo $isToday ? 'today' : 'this day'; ?><?php echo $c['next'] ? ' &middot; next in <b>' . date('D, M j', strtotime($c['next']['date'])) . ' &middot; ' . $fmtTime($c['next']['start']) . '</b>' : ' &middot; nothing in the next 60 days'; ?></div>
                                <?php endif; ?>
                                <div class="da-acts">
                                    <button type="button" class="btn btn-secondary btn-sm" data-dv-open="<?php echo $id; ?>" data-dv-date="<?php echo $date; ?>" aria-haspopup="dialog">View day</button>
                                    <?php if ($isIn($s) && $date >= $today): ?>
                                        <?php if ($full): ?><span class="btn btn-primary btn-sm da-disabled" title="Fully booked this day">Book walk-in</span>
                                        <?php else: ?><a class="btn btn-primary btn-sm" href="walk-in.php">Book walk-in</a><?php endif; ?>
                                    <?php endif; ?>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </section>
                <?php endif; ?>
            <?php elseif ($view === 'month'): /* month calendar (2026-12-18) */ ?>
                <?php $rows = array_values(array_filter($doctors, $inDep));
                // Booked per doctor per day over the whole grid (same count as the Day view).
                $mBooked = [];
                $stmt = $conn->prepare("SELECT doctor_id, DATE(slot_start) AS d, COUNT(*) AS n FROM appointments
                                        WHERE status IN ('pending','confirmed','completed') AND slot_start >= ? AND slot_start < ? GROUP BY doctor_id, DATE(slot_start)");
                $gFrom = $monthWeeks[0][0];
                $gTo = date('Y-m-d', strtotime(end($monthWeeks)[6] . ' +1 day'));
                $stmt->bind_param('ss', $gFrom, $gTo);
                $stmt->execute();
                foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
                    $mBooked[(int) $r['doctor_id']][$r['d']] = (int) $r['n'];
                }
                $stmt->close();
                // What the side panel shows, per day (filled by the script below).
                $panelData = ['doctors' => [], 'days' => []];
                foreach ($rows as $d) {
                    [$abbr, $col] = dc_dept_style((string) $d['department_name'], $d['short_code'] ?? null);
                    $panelData['doctors'][] = ['name' => $d['first_name'] . ' ' . $d['last_name'], 'last' => $d['last_name'], 'dept' => (string) ($d['department_name'] ?: 'No department'), 'abbr' => $abbr, 'col' => $col];
                }
                $selDay = ($date >= $monthFirst && $date <= $monthLast) ? $date : $monthFirst;
                ?>
                <?php if (!$rows): ?>
                    <section class="card da-weekcard"><p class="da-muted">No doctors match.</p></section>
                <?php else: ?>
                <div class="dm-layout">
                    <section class="card dm-cal" aria-label="<?php echo date('F Y', strtotime($monthFirst)); ?>">
                        <div class="dm-dow" aria-hidden="true"><span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span><span>Sun</span></div>
                        <div class="dm-grid">
                            <?php foreach ($monthWeeks as $wk): foreach ($wk as $day):
                                $on = [];   // doctors with a status other than off duty
                                $inN = 0;
                                $pd = [];
                                foreach ($rows as $k => $d) {
                                    $id = (int) $d['user_id'];
                                    $sc = $sched[$id][$day];
                                    $stt = $sc['calendar_status'];
                                    $pd[] = [
                                        'st' => $stt,
                                        'hours' => $isIn($sc) ? $hours($sc) : '',
                                        'why' => $stt === 'leave' ? (DA_LEAVE[$sc['override_status']] ?? '') : '',
                                        'booked' => $mBooked[$id][$day] ?? 0,
                                        'limit' => $isIn($sc) && !empty($sc['max_patients']) ? (int) $sc['max_patients'] : null,
                                    ];
                                    if ($stt !== 'off_duty') {
                                        $on[] = [$k, $stt];
                                    }
                                    if ($isIn($sc)) {
                                        $inN++;
                                    }
                                }
                                $panelData['days'][$day] = $pd;
                                $out = $day < $monthFirst || $day > $monthLast;
                                $cls = 'dm-cell' . ($out ? ' out' : '') . ($day < $today ? ' past' : '') . ($day === $today ? ' today' : '') . ($day === $selDay ? ' sel' : ''); ?>
                                <button type="button" class="<?php echo $cls; ?>" data-day="<?php echo $day; ?>" aria-label="<?php echo date('l, F j', strtotime($day)) . ': ' . $inN . ' of ' . count($rows) . ' in'; ?>">
                                    <span class="dm-top"><span class="dm-num" data-dow="<?php echo date('D', strtotime($day)); ?>"><?php echo (int) date('j', strtotime($day)); ?></span><span class="dm-cnt<?php echo $inN ? '' : ' zero'; ?>"><?php echo $inN; ?> of <?php echo count($rows); ?> in</span></span>
                                    <span class="dm-chips">
                                        <?php foreach (array_slice($on, 0, 4) as [$k, $stt]): $doc = $panelData['doctors'][$k]; ?>
                                            <span class="dm-chip<?php echo $stt === 'half_day' ? ' half' : ($stt === 'leave' ? ' leave' : ''); ?>" title="Dr. <?php echo htmlspecialchars($doc['name'] . ' · ' . $doc['dept'] . ' · ' . DA_STATUS[$stt][0]); ?>"><b style="background:<?php echo $doc['col']; ?>"></b><span><?php echo htmlspecialchars($doc['last']); ?></span></span>
                                        <?php endforeach; ?>
                                        <?php if (count($on) > 4): ?><span class="dm-more">+<?php echo count($on) - 4; ?> more</span><?php endif; ?>
                                    </span>
                                </button>
                            <?php endforeach; endforeach; ?>
                        </div>
                    </section>
                    <aside class="card dm-panel" id="dmPanel" aria-live="polite"></aside>
                </div>
                <script type="application/json" id="dmData"><?php echo json_encode($panelData + ['today' => $today, 'sel' => $selDay, 'dep' => $dep !== 'all' ? ($deps[$dep]['name'] ?? '') : '', 'open' => $link(['date' => '__DAY__', 'view' => null, 'doctor' => null])], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?></script>
                <?php endif; ?>
            <?php else: /* week */ ?>
                <section class="card da-weekcard">
                    <?php $rows = array_values(array_filter($doctors, $inDep)); ?>
                    <?php if (!$rows): ?><p class="da-muted">No doctors match.</p><?php else: ?>
                        <table class="da-weektable" data-rv-keep="2">
                            <thead>
                                <tr>
                                    <th>Doctor</th>
                                    <?php foreach ($week as $day): ?><th class="<?php echo $day === $today ? 'today' : ''; ?><?php echo $day === $date ? ' sel' : ''; ?>"><a href="<?php echo htmlspecialchars($link(['date' => $day === $today ? null : $day, 'view' => null])); ?>"><?php echo date('D j', strtotime($day)); ?><?php echo $day === $today ? ' · today' : ''; ?></a></th><?php endforeach; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $d): $id = (int) $d['user_id']; ?>
                                    <tr>
                                        <td><b>Dr. <?php echo htmlspecialchars($d['first_name'] . ' ' . $d['last_name']); ?></b><small><?php echo htmlspecialchars($d['department_name'] ?: 'No department'); ?></small></td>
                                        <?php foreach ($week as $day): $s = $sched[$id][$day];
                                                                                            [$label, $tone] = DA_STATUS[$s['calendar_status']]; ?>
                                            <td><a class="da-cell c-<?php echo $tone; ?>" href="<?php echo htmlspecialchars($link(['date' => $day === $today ? null : $day, 'view' => null, 'doctor' => $id])); ?>"><?php echo $label; ?>
                                                    <span><?php echo $isIn($s) ? $hours($s) : ($s['calendar_status'] === 'leave' ? htmlspecialchars(DA_LEAVE[$s['override_status']] ?? '') : ''); ?></span></a></td>
                                        <?php endforeach; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>

    <!-- View day: floating details panel (filled by assets/js/doctor-day-panel.js) -->
    <div class="al-panel-backdrop dv-backdrop" id="dvPanel" hidden data-endpoint="doctor-day-ajax.php" data-checkin="check-in-process.php" data-open-doctor="<?php echo (int) $openDoctor; ?>" data-open-date="<?php echo htmlspecialchars($date); ?>">
        <div class="al-panel dv-panel" role="dialog" aria-modal="true" aria-labelledby="dvTitle">
            <header class="al-panel-head dv-head">
                <div class="al-avatar dv-avatar" id="dvAvatar" aria-hidden="true"></div>
                <div class="al-panel-headtext">
                    <h2 class="al-panel-title" id="dvTitle">Doctor's day</h2>
                    <div class="al-panel-sub" id="dvSub"></div>
                    <div class="al-facts" id="dvFacts" hidden></div>
                </div>
                <div class="al-panel-actions" id="dvActions"></div>
                <button type="button" class="al-panel-close" data-dv-close aria-label="Close"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg></button>
            </header>
            <div class="al-panel-body dv-body" id="dvBody" aria-live="polite"></div>
        </div>
    </div>
    <div class="dv-toast" id="dvToast" role="status" hidden></div>

    <script src="../assets/js/doctor-dashboard.js"></script>
    <script>
        // Filters apply as you type / pick (2026-10-15).
        (function() {
            const form = document.getElementById('daFilters');
            if (!form) return;
            const q = form.querySelector('[name=q]');
            let t = null;
            form.querySelector('[name=show]').addEventListener('change', function() {
                form.submit();
            });
            q.addEventListener('input', function() {
                clearTimeout(t);
                t = setTimeout(function() {
                    form.submit();
                }, 450);
            });
            q.addEventListener('keydown', function(e) {
                if (e.key === 'Escape') {
                    q.value = '';
                    form.submit();
                }
            });
            if (new URLSearchParams(location.search).has('q')) {
                q.focus();
                const v = q.value;
                q.value = '';
                q.value = v;
            }
        })();
    </script>
    <script>
        // Month view (2026-12-18): click a day -> the side panel lists every
        // doctor that day (hours, leave reason, booked of limit, off duty).
        (function() {
            const el = document.getElementById('dmData');
            if (!el) return;
            const D = JSON.parse(el.textContent);
            const panel = document.getElementById('dmPanel');
            const ST = { available: ['Available', 'av'], half_day: ['Half day', 'half'], leave: ['On leave', 'leave'], off_duty: ['Off duty', 'off'] };
            const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
            const nice = iso => new Date(iso + 'T00:00').toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric' });
            function show(day) {
                const list = D.days[day] || [];
                const on = [], off = [];
                list.forEach((s, i) => (s.st === 'off_duty' ? off : on).push([D.doctors[i], s]));
                const inN = list.filter(s => s.st === 'available' || s.st === 'half_day').length;
                panel.innerHTML = '<h3>' + nice(day) + (day === D.today ? ' · Today' : '') + '</h3>' +
                    '<p class="dm-ps">' + inN + ' of ' + list.length + ' doctors in' + (D.dep ? ' · ' + esc(D.dep) : '') + '</p>' +
                    (on.length ? on.map(([d, s]) => {
                        const pct = s.limit ? Math.min(100, Math.round(s.booked / s.limit * 100)) : 0;
                        return '<div class="dm-row"><div><b>Dr. ' + esc(d.name) + '</b><small>' + esc(d.dept) + (s.hours ? ' · ' + esc(s.hours) : '') + (s.why ? ' · ' + esc(s.why) : '') + '</small>' +
                            (s.limit ? '<small>' + s.booked + ' of ' + s.limit + ' booked' + (s.booked >= s.limit ? ' · Full' : '') + '</small><span class="dm-load"><i style="width:' + pct + '%"></i></span>' : '') +
                            '</div><span class="da-pill p-' + ST[s.st][1] + '">' + ST[s.st][0] + '</span></div>';
                    }).join('') : '<p class="dm-off">Nobody here is on duty this day.</p>') +
                    (off.length ? '<p class="dm-off">Off duty: ' + off.map(([d]) => 'Dr. ' + esc(d.last)).join(', ') + '</p>' : '') +
                    '<a class="btn btn-primary dm-open" href="' + esc(D.open.replace('__DAY__', day)) + '">Open this day</a>';
                document.querySelectorAll('.dm-cell.sel').forEach(c => c.classList.remove('sel'));
                const cell = document.querySelector('.dm-cell[data-day="' + day + '"]');
                if (cell) cell.classList.add('sel');
            }
            document.querySelector('.dm-grid').addEventListener('click', function(e) {
                const b = e.target.closest('[data-day]');
                if (!b) return;
                show(b.dataset.day);
                // Jump instead of gliding when the person has turned animations off.
                const still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                // Phones (2026-12-19): only scroll when the day's list is out of sight.
                if (window.innerWidth <= 1100 && panel.getBoundingClientRect().top > window.innerHeight * 0.7) panel.scrollIntoView({ behavior: still ? 'auto' : 'smooth', block: 'start' });
            });
            show(D.sel);
        })();
    </script>
    <script src="../assets/js/doctor-day-panel.js"></script>
    <script src="../assets/js/emergency-handover.js?v=<?= @filemtime(__DIR__ . '/../assets/js/emergency-handover.js') ?>"></script>
</body>

</html>
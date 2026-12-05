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
//   * "View day" opens a side panel: hours, booked / admitted, where the
//     schedule came from, the doctor's week, and the next free times today.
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
require_once '../includes/slot_grid.php';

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
$view = $g('view') === 'week' ? 'week' : 'day';
$show = in_array($g('show'), ['in', 'out'], true) ? $g('show') : '';
$st = in_array($g('st'), ['available', 'half_day', 'leave', 'off_duty'], true) ? $g('st') : '';
$dep = $g('dep') === '' ? 'all' : (ctype_digit($g('dep')) ? (int) $g('dep') : 'all');
$drawerId = ctype_digit($g('doctor')) ? (int) $g('doctor') : 0;

$base = array_filter([
    'date' => $date !== $today ? $date : null,
    'q' => $q ?: null,
    'view' => $view === 'week' ? 'week' : null,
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

// ---- Doctors (active), name search ------------------------------------------
$sql = "SELECT u.user_id, u.first_name, u.last_name, u.department_id, d.department_name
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

// Schedules for the whole week (and the chosen day, if outside it - never).
$sched = [];
foreach ($doctors as $doc) {
    foreach ($week as $day) {
        $sched[(int) $doc['user_id']][$day] = resolve_effective_schedule($conn, (int) $doc['user_id'], $day);
    }
}
$isIn = fn(array $s): bool => in_array($s['calendar_status'], ['available', 'half_day'], true);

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
$nextIn = function (int $doctorId, string $from) use ($conn): ?array {
    for ($i = 1; $i <= 60; $i++) {
        $d = date('Y-m-d', strtotime($from . " +$i days"));
        $s = resolve_effective_schedule($conn, $doctorId, $d);
        if ($s['on_duty']) {
            return ['date' => $d, 'start' => $s['start']];
        }
    }
    return null;
};

const DA_STATUS = [
    'available' => ['Available', 'av'],
    'half_day'  => ['Half day', 'half'],
    'leave'     => ['On leave', 'leave'],
    'off_duty'  => ['Off duty', 'off'],
];
const DA_LEAVE = ['emergency_leave' => 'Emergency leave', 'training' => 'Training', 'meeting' => 'Meeting', 'unavailable' => 'Unavailable'];
const DA_COLORS = ['#0f766e', '#2563eb', '#db2777', '#7c3aed', '#ea580c', '#0891b2', '#16a34a', '#b45309', '#4f46e5', '#be123c'];

$fmtTime = fn(?string $t): string => $t ? date('g:i A', strtotime($t)) : '';
$hours = fn(array $s): string => $s['start'] && $s['end'] ? date('g:i A', strtotime($s['start'])) . ' – ' . date('g:i A', strtotime($s['end'])) : '';
$initials = fn(array $d): string => strtoupper(mb_substr($d['first_name'], 0, 1) . mb_substr(preg_replace('/^.*\s/', '', trim($d['last_name'])), 0, 1));
$color = fn(int $id): string => DA_COLORS[$id % count(DA_COLORS)];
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

// ---- Side panel: one doctor's day ------------------------------------------
$drawer = null;
if ($drawerId > 0) {
    foreach ($doctors as $doc) {
        if ((int) $doc['user_id'] === $drawerId) {
            $drawer = $doc;
        }
    }
    if (!$drawer) {
        $stmt = $conn->prepare("SELECT u.user_id, u.first_name, u.last_name, u.department_id, d.department_name FROM users u LEFT JOIN departments d ON d.department_id = u.department_id WHERE u.user_id = ? AND u.role = 'doctor' AND u.is_active = 1");
        $stmt->bind_param('i', $drawerId);
        $stmt->execute();
        $drawer = $stmt->get_result()->fetch_assoc() ?: null;
        $stmt->close();
        if ($drawer) {
            foreach ($week as $day) {
                $sched[$drawerId][$day] = resolve_effective_schedule($conn, $drawerId, $day);
            }
        }
    }
    if ($drawer) {
        $ds = $sched[$drawerId][$date];
        $drawer['s'] = $ds;
        $drawer['booked'] = $booked[$drawerId] ?? 0;
        $drawer['admitted'] = $admitted[$drawerId] ?? 0;
        $drawer['next'] = $isIn($ds) ? null : $nextIn($drawerId, $date);
        // Free times that day (not booked, not already past).
        $drawer['free'] = [];
        $drawer['slots_total'] = 0;
        if ($ds['on_duty'] && $ds['start'] && $ds['end'] && $date >= $today) {
            $dur = get_department_duration_minutes($conn, (int) $drawer['department_id']);
            $taken = [];
            $stmt = $conn->prepare("SELECT TIME(slot_start) FROM appointments WHERE doctor_id = ? AND status IN ('pending','confirmed','completed') AND DATE(slot_start) = ?");
            $stmt->bind_param('is', $drawerId, $date);
            $stmt->execute();
            foreach ($stmt->get_result()->fetch_all() as $r) {
                $taken[substr($r[0], 0, 5)] = true;
            }
            $stmt->close();
            $nowHm = date('H:i');
            foreach (get_clinic_time_slots($dur, substr($ds['start'], 0, 5), substr($ds['end'], 0, 5)) as $slot) {
                $hm = substr($slot, 0, 5);
                $drawer['slots_total']++;
                if (isset($taken[$hm]) || ($isToday && $hm <= $nowHm)) continue;
                $drawer['free'][] = [$hm, date('H:i', strtotime($hm) + $dur * 60)];
            }
            $drawer['full'] = $ds['max_patients'] && $drawer['booked'] >= (int) $ds['max_patients'];
        }
    }
}
$sourceText = function (array $s): string {
    if ($s['source'] === 'override') {
        return 'Changed for this day (Admin › Weekly Overrides)';
    }
    return $s['source'] === 'recurring' ? 'Weekly schedule (no change this day)' : 'No schedule on this day of the week';
};
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Doctor Availability - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/doctor-availability.css">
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
                    <h2><?php echo date('l, F j, Y', strtotime($date)); ?></h2>
                    <?php if ($isToday): ?><span class="da-today">Today</span><?php endif; ?>
                    <span class="da-grow"></span>
                    <form method="GET" class="da-jump">
                        <?php foreach (array_diff_key($base, ['date' => 1]) as $k => $v): ?><input type="hidden" name="<?php echo $k; ?>" value="<?php echo htmlspecialchars((string) $v); ?>"><?php endforeach; ?>
                        <input type="date" name="date" value="<?php echo $date; ?>" aria-label="Go to date" onchange="this.form.submit()">
                    </form>
                    <nav class="da-nav" aria-label="Week">
                        <a href="<?php echo htmlspecialchars($link(['date' => date('Y-m-d', strtotime($date . ' -7 days')), 'doctor' => null])); ?>">&lsaquo; Prev week</a>
                        <a href="<?php echo htmlspecialchars($link(['date' => null, 'doctor' => null])); ?>">Today</a>
                        <a href="<?php echo htmlspecialchars($link(['date' => date('Y-m-d', strtotime($date . ' +7 days')), 'doctor' => null])); ?>">Next week &rsaquo;</a>
                    </nav>
                </div>
                <div class="da-week">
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
                    <label>Doctor<input type="search" name="q" value="<?php echo htmlspecialchars($q); ?>" placeholder="Search by name..."></label>
                    <label>Show<select name="show">
                            <option value="">Everyone</option>
                            <option value="in" <?php echo $show === 'in' ? ' selected' : ''; ?>>Available / half day only</option>
                            <option value="out" <?php echo $show === 'out' ? ' selected' : ''; ?>>Not in (leave, off duty)</option>
                        </select></label>
                    <div class="da-seg" role="group" aria-label="View">
                        <a class="<?php echo $view === 'day' ? 'on' : ''; ?>" href="<?php echo htmlspecialchars($link(['view' => null, 'doctor' => null])); ?>">Day</a>
                        <a class="<?php echo $view === 'week' ? 'on' : ''; ?>" href="<?php echo htmlspecialchars($link(['view' => 'week', 'doctor' => null])); ?>">Week</a>
                    </div>
                </form>
            </section>

            <!-- Department tabs + legend, then the doctors. -->
            <nav class="da-tabs" aria-label="Departments">
                <?php $allIn = array_sum(array_column($deps, 'in'));
                $allN = array_sum(array_column($deps, 'total')); ?>
                <a class="<?php echo $dep === 'all' ? 'on' : ''; ?>" href="<?php echo htmlspecialchars($link(['dep' => null, 'doctor' => null])); ?>">All departments <em class="<?php echo $allIn ? 'in' : 'none'; ?>"><?php echo $allIn; ?> of <?php echo $allN; ?> in</em></a>
                <?php foreach ($deps as $id => $d): ?>
                    <a class="<?php echo $dep === $id ? 'on' : ''; ?>" href="<?php echo htmlspecialchars($link(['dep' => $id, 'doctor' => null])); ?>"><?php echo htmlspecialchars($d['name']); ?> <em class="<?php echo $d['in'] ? 'in' : 'none'; ?>"><?php echo $d['in']; ?> of <?php echo $d['total']; ?> in</em></a>
                <?php endforeach; ?>
            </nav>
            <div class="da-legend">
                <span><span class="da-pill p-av"><span class="da-dot"></span> In now</span> on duty and within hours right now (today only)</span>
                <span class="da-pill p-av">Available</span><span class="da-pill p-half">Half day</span><span class="da-pill p-leave">On leave</span><span class="da-pill p-off">Off duty</span>
                <span><?php echo $view === 'week' ? 'Click a day to open it.' : 'Booked = appointments that day (not cancelled) out of the doctor\'s patient limit.'; ?></span>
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
                                    <a class="btn btn-secondary btn-sm" href="<?php echo htmlspecialchars($link(['doctor' => $id])); ?>">View day</a>
                                    <?php if ($isIn($s) && $date >= $today): ?>
                                        <?php if ($full): ?><span class="btn btn-primary btn-sm da-disabled" title="Fully booked this day">Book walk-in</span>
                                        <?php else: ?><a class="btn btn-primary btn-sm" href="walk-in.php">Book walk-in</a><?php endif; ?>
                                    <?php endif; ?>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </section>
                <?php endif; ?>
            <?php else: /* week */ ?>
                <section class="card da-weekcard">
                    <?php $rows = array_values(array_filter($doctors, $inDep)); ?>
                    <?php if (!$rows): ?><p class="da-muted">No doctors match.</p><?php else: ?>
                        <table class="da-weektable">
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

    <?php if ($drawer): $s = $drawer['s'];
        [$label, $tone] = DA_STATUS[$s['calendar_status']];
        $max = (int) ($s['max_patients'] ?? 0); ?>
        <a class="da-shade" href="<?php echo htmlspecialchars($link(['doctor' => null])); ?>" aria-label="Close"></a>
        <aside class="da-drawer" role="dialog" aria-label="Dr. <?php echo htmlspecialchars($drawer['first_name'] . ' ' . $drawer['last_name']); ?>">
            <div class="da-drawer-head">
                <div>
                    <h2>Dr. <?php echo htmlspecialchars($drawer['first_name'] . ' ' . $drawer['last_name']); ?></h2>
                    <div class="da-dep"><?php echo htmlspecialchars($drawer['department_name'] ?: 'No department'); ?> &middot; <?php echo date('l, M j', strtotime($date)); ?></div>
                </div>
                <a class="btn btn-secondary btn-sm" href="<?php echo htmlspecialchars($link(['doctor' => null])); ?>">&times;</a>
            </div>
            <p><?php if ($nowIn($s)): ?><span class="da-pill p-av"><span class="da-dot"></span> In now &middot; until <?php echo $fmtTime($s['end']); ?></span>
                <?php else: ?><span class="da-pill p-<?php echo $tone; ?>"><?php echo $label; ?></span><?php endif; ?></p>
            <dl class="da-dl">
                <?php if ($isIn($s)): ?>
                    <dt>Hours</dt>
                    <dd><?php echo $hours($s); ?></dd>
                    <dt>Booked</dt>
                    <dd><?php echo $drawer['booked']; ?><?php echo $max ? ' of ' . $max . ' patients · <b>' . max(0, $max - $drawer['booked']) . ' left</b>' : ''; ?></dd>
                    <dt>Admitted</dt>
                    <dd><?php echo $drawer['admitted']; ?><?php echo $drawer['booked'] > $drawer['admitted'] ? ' (' . ($drawer['booked'] - $drawer['admitted']) . ' still to come)' : ''; ?></dd>
                <?php elseif ($s['calendar_status'] === 'leave'): ?>
                    <dt>Leave</dt>
                    <dd><?php echo htmlspecialchars($leaveText($s)); ?></dd>
                <?php endif; ?>
                <?php if (!$isIn($s)): ?><dt>Next in</dt>
                    <dd><?php echo $drawer['next'] ? date('l, M j', strtotime($drawer['next']['date'])) . ' · ' . $fmtTime($drawer['next']['start']) : 'Not in the next 60 days'; ?></dd><?php endif; ?>
                <dt>Schedule</dt>
                <dd><?php echo $sourceText($s); ?></dd>
            </dl>
            <h3 class="da-h3">This week</h3>
            <div class="da-mini">
                <?php foreach ($week as $day): $ws = $sched[$drawerId][$day];
                    [$wl, $wt] = DA_STATUS[$ws['calendar_status']]; ?>
                    <a class="c-<?php echo $wt; ?><?php echo $day === $date ? ' sel' : ''; ?>" href="<?php echo htmlspecialchars($link(['date' => $day === $today ? null : $day, 'doctor' => $drawerId])); ?>" title="<?php echo $wl; ?>"><?php echo date('D', strtotime($day)); ?><br><?php echo ['av' => '&#10003;', 'half' => '&frac12;', 'leave' => '&#10005;', 'off' => '&mdash;'][$wt]; ?></a>
                <?php endforeach; ?>
            </div>
            <?php if ($isIn($s) && $date >= $today): ?>
                <h3 class="da-h3">Free times <?php echo $isToday ? 'left today' : 'this day'; ?></h3>
                <?php if (!empty($drawer['full'])): ?>
                    <p class="da-muted">Fully booked (<?php echo $max; ?> patients).</p>
                <?php elseif (!$drawer['free']): ?>
                    <p class="da-muted">No free times left<?php echo $isToday ? ' today' : ''; ?>.</p>
                <?php else: ?>
                    <div class="da-slots">
                        <?php foreach (array_slice($drawer['free'], 0, 8) as [$a, $b]): ?><span><?php echo date('g:i A', strtotime($a)) . ' – ' . date('g:i A', strtotime($b)); ?></span><?php endforeach; ?>
                    </div>
                    <?php if (count($drawer['free']) > 8): ?><p class="da-muted">+ <?php echo count($drawer['free']) - 8; ?> more</p><?php endif; ?>
                <?php endif; ?>
                <?php if (empty($drawer['full'])): ?>
                    <a class="btn btn-primary da-wide" href="walk-in.php">Book a walk-in</a>
                    <p class="da-muted">Opens Walk-In Booking &mdash; the doctor is matched from the patient's symptoms there.</p>
                <?php endif; ?>
            <?php endif; ?>
        </aside>
    <?php endif; ?>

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
            document.addEventListener('keydown', function(e) {
                const c = document.querySelector('.da-drawer-head a');
                if (e.key === 'Escape' && c && document.activeElement !== q) location.href = c.href;
            });
        })();
    </script>
</body>

</html>
<?php
// doctor/duty-calendar.php
// Duty Calendar for anesthesiologists (2026-12-08): a READ-ONLY month view
// of the signed-in doctor's own duty days, as the admin posted them in
// Doctor Schedules (doctor_duty_days), with leave (doctor_schedule_overrides)
// shown - the same answer resolve_effective_schedule() gives everywhere.
// Nothing can be changed here; changes go through the admin.

require_once '../includes/auth_guard.php';
require_once '../config/db.php';
require_role('doctor');
require_once '../includes/doctor_portal.php';
require_once '../includes/duty_calendar.php'; // dc_month_start(), dc_month_dates(), resolver

$doctorId = (int) $_SESSION['user_id'];
if (!is_anesthesiologist($conn, $doctorId)) {
    header('Location: my-schedule.php');
    exit;
}

$monthStart = dc_month_start((string) ($_GET['month'] ?? '')) ?? date('Y-m-01');
$prevMonth = date('Y-m', strtotime($monthStart . ' -1 month'));
$nextMonth = date('Y-m', strtotime($monthStart . ' +1 month'));
$todayStr = date('Y-m-d');

$cells = [];
$onDutyCount = 0;
foreach (dc_month_dates($monthStart) as $d) {
    $s = resolve_effective_schedule($conn, $doctorId, $d);
    if ($s['on_duty']) {
        $onDutyCount++;
        $kind = $s['calendar_status'] === 'half_day' ? 'half' : 'on';
        $label = $kind === 'half' ? 'Half day' : 'On duty';
    } elseif ($s['calendar_status'] === 'leave') {
        $kind = 'leave';
        $label = DC_LEAVE_LABELS[$s['override_status']] ?? 'Leave';
    } else {
        $kind = 'off';
        $label = '';
    }
    $cells[$d] = ['kind' => $kind, 'label' => $label, 'time' => $s['on_duty'] && $s['start'] ? date('g:i', strtotime($s['start'])) . '–' . date('g:i A', strtotime($s['end'])) : ''];
}
$leadBlanks = (int) date('w', strtotime($monthStart)); // Sunday first, like the printed sheet

$today = date('F j, Y');
$current_page = 'duty-calendar';
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Duty Calendar - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css?v=<?= @filemtime(__DIR__ . '/../assets/css/doctor-dashboard.css') ?>">
    <link rel="stylesheet" href="../assets/css/anes-portal.css?v=<?= @filemtime(__DIR__ . '/../assets/css/anes-portal.css') ?>">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1>Duty Calendar</h1>
                    <p class="page-subtitle">Your duty days, as posted by the admin. Ask the admin for any change.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?= $h($today) ?></span>
                </div>
            </header>

            <section class="card">
                <div class="anes-cal-head">
                    <a class="anes-cal-nav" href="duty-calendar.php?month=<?= $h($prevMonth) ?>" aria-label="Previous month">‹</a>
                    <h2><?= $h(date('F Y', strtotime($monthStart))) ?></h2>
                    <a class="anes-cal-nav" href="duty-calendar.php?month=<?= $h($nextMonth) ?>" aria-label="Next month">›</a>
                    <span class="anes-muted anes-cal-count"><?= $onDutyCount ?> duty day<?= $onDutyCount === 1 ? '' : 's' ?></span>
                </div>
                <?php if ($onDutyCount === 0): ?>
                    <p class="anes-muted">No duty days posted for this month.</p>
                <?php endif; ?>
                <div class="anes-cal" role="grid" aria-label="Duty days in <?= $h(date('F Y', strtotime($monthStart))) ?>">
                    <?php foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $wd): ?>
                        <div class="anes-cal-wd" role="columnheader"><?= $wd ?></div>
                    <?php endforeach; ?>
                    <?php for ($i = 0; $i < $leadBlanks; $i++): ?>
                        <div class="anes-cal-day blank" aria-hidden="true"></div>
                    <?php endfor; ?>
                    <?php foreach ($cells as $d => $c): ?>
                        <div class="anes-cal-day <?= $h($c['kind']) ?><?= $d === $todayStr ? ' today' : '' ?>" role="gridcell">
                            <span class="anes-cal-num"><?= (int) date('j', strtotime($d)) ?></span>
                            <?php if ($c['label'] !== ''): ?><span class="anes-cal-tag"><?= $h($c['label']) ?></span><?php endif; ?>
                            <?php if ($c['time'] !== ''): ?><span class="anes-cal-time"><?= $h($c['time']) ?></span><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>

            <footer class="page-footer">
                <p>&copy; <?= date('Y') ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>
    <script src="../assets/js/doctor-dashboard.js"></script>
</body>

</html>

<?php
// doctor/anes-home.php
// Home for anesthesiologists (2026-12-08, includes/doctor_portal.php): a
// doctor in the ANES department signs in to the doctor portal and lands
// here (doctor/dashboard.php is outpatient work and sends them here).
// Shows today's duty status, the next duty days from the admin's duty
// calendar, the PRC reminder when the license number is missing, and
// shortcuts to the other pages of their portal. Read-only.

require_once '../includes/auth_guard.php';
require_once '../config/db.php';
require_role('doctor');
require_once '../includes/doctor_portal.php';
require_once '../includes/schedule_resolver.php';

$doctorId = (int) $_SESSION['user_id'];
if (!is_anesthesiologist($conn, $doctorId)) {
    header('Location: dashboard.php');
    exit;
}

$todayStr = date('Y-m-d');
$todaySched = resolve_effective_schedule($conn, $doctorId, $todayStr);

// Next duty days (up to 6) within the coming 60 days, leave respected.
$upcoming = [];
for ($i = 1; $i <= 60 && count($upcoming) < 6; $i++) {
    $d = date('Y-m-d', strtotime("+{$i} days"));
    $s = resolve_effective_schedule($conn, $doctorId, $d);
    if ($s['on_duty']) {
        $upcoming[] = [$d, $s];
    }
}

// Next surgeries assigned to this anesthesiologist (includes/surgery.php).
require_once '../includes/surgery.php';
$nextSurgeries = [];
$stmt = $conn->prepare(
    "SELECT surgery_id FROM surgery_schedules
     WHERE anesthesiologist_id = ? AND status IN ('scheduled','cleared','on_hold')
     ORDER BY scheduled_start ASC LIMIT 5"
);
$stmt->bind_param('i', $doctorId);
$stmt->execute();
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
    $nextSurgeries[] = get_surgery($conn, (int) $r['surgery_id']);
}
$stmt->close();
$stmt = $conn->prepare("SELECT COUNT(*) FROM surgery_schedules WHERE anesthesiologist_id = ? AND status = 'scheduled'");
$stmt->bind_param('i', $doctorId);
$stmt->execute();
$toEvaluate = (int) $stmt->get_result()->fetch_row()[0];
$stmt->close();

$fmtTime = fn(?string $t) => $t ? date('g:i A', strtotime($t)) : '';
$hourNow = (int) date('G');
$greeting = $hourNow < 12 ? 'Good Morning' : ($hourNow < 18 ? 'Good Afternoon' : 'Good Evening');
$doctorName = 'Dr. ' . trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
$today = date('F j, Y');
$current_page = 'anes-home';
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Home - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css?v=<?= @filemtime(__DIR__ . '/../assets/css/doctor-dashboard.css') ?>">
    <link rel="stylesheet" href="../assets/css/anes-portal.css?v=<?= @filemtime(__DIR__ . '/../assets/css/anes-portal.css') ?>">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1><?= $h($greeting) ?>, <?= $h($doctorName) ?></h1>
                    <p class="page-subtitle">Anesthesiology</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?= $h($today) ?></span>
                </div>
            </header>

            <?= doctor_prc_missing_notice($conn, $doctorId) ?>

            <div class="anes-grid">
                <section class="card anes-today">
                    <h2>Today</h2>
                    <?php if ($todaySched['on_duty']): ?>
                        <p class="anes-status on">On duty</p>
                        <p class="anes-muted"><?= $h($fmtTime($todaySched['start'])) ?> – <?= $h($fmtTime($todaySched['end'])) ?></p>
                    <?php elseif ($todaySched['calendar_status'] === 'leave'): ?>
                        <p class="anes-status leave">On leave</p>
                        <?php if (!empty($todaySched['reason'])): ?><p class="anes-muted"><?= $h($todaySched['reason']) ?></p><?php endif; ?>
                    <?php else: ?>
                        <p class="anes-status off">Off duty</p>
                    <?php endif; ?>
                </section>

                <section class="card">
                    <h2>Next duty days</h2>
                    <?php if ($upcoming): ?>
                        <ul class="anes-days">
                            <?php foreach ($upcoming as [$d, $s]): ?>
                                <li><strong><?= $h(date('D, M j', strtotime($d))) ?></strong><span><?= $h($fmtTime($s['start'])) ?> – <?= $h($fmtTime($s['end'])) ?></span></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php else: ?>
                        <p class="anes-muted">No duty days posted for the coming weeks yet.</p>
                    <?php endif; ?>
                    <a class="anes-link" href="duty-calendar.php">Open the duty calendar →</a>
                </section>

                <section class="card">
                    <h2>My Surgeries</h2>
                    <?php if ($nextSurgeries): ?>
                        <p class="anes-muted"><?= (int) $toEvaluate ?> to evaluate.</p>
                        <ul class="anes-days">
                            <?php foreach ($nextSurgeries as $s): ?>
                                <li><strong><?= $h(date('D, M j g:i A', strtotime($s['scheduled_start']))) ?></strong><span><?= $h($s['procedure_name']) ?> · <?= $h($s['patient_name']) ?> · <?= $h(SURGERY_STATUS_LABELS[$s['status']]) ?></span></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php else: ?>
                        <p class="anes-muted">No surgeries assigned to you right now.</p>
                    <?php endif; ?>
                    <a class="anes-link" href="my-surgeries.php">My Surgeries →</a>
                </section>
            </div>

            <footer class="page-footer">
                <p>&copy; <?= date('Y') ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>
    <script src="../assets/js/doctor-dashboard.js"></script>
</body>

</html>

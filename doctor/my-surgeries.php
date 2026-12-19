<?php
// doctor/my-surgeries.php
// My Surgeries for anesthesiologists (2026-12-08, includes/surgery.php):
// the surgeries assigned to the signed-in anesthesiologist (assigned
// automatically when the surgeon accepts - the ANES doctor on duty that date
// with the fewest surgeries - or handed over by another anesthesiologist).
//
// Upcoming: scheduled / cleared / on hold, soonest first, with date & time,
// patient, procedure · surgeon, evaluation status (To evaluate / Cleared ·
// ASA · plan / On hold · reason) and Evaluate / View / Re-evaluate, plus
// Hand over (to another ANES doctor on duty that date, with a reason -
// anesthesia-actions.php via assets/js/surgery.js). Each row has the status
// tracker (includes/surgery_tracker.php). Past: completed / cancelled.

require_once '../includes/auth_guard.php';
require_once '../config/db.php';
require_role('doctor');
require_once '../includes/csrf.php';
require_once '../includes/doctor_portal.php';
require_once '../includes/surgery.php';
require_once '../includes/surgery_tracker.php';

$doctorId = (int) $_SESSION['user_id'];
if (!is_anesthesiologist($conn, $doctorId)) {
    header('Location: dashboard.php');
    exit;
}

$flash = $_SESSION['my_surgeries_flash'] ?? null;
unset($_SESSION['my_surgeries_flash']);
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$stmt = $conn->prepare("SELECT surgery_id FROM surgery_schedules WHERE anesthesiologist_id = ? ORDER BY scheduled_start ASC, surgery_id ASC");
$stmt->bind_param('i', $doctorId);
$stmt->execute();
$all = [];
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
    $all[] = get_surgery($conn, (int) $r['surgery_id']);
}
$stmt->close();
$evals = latest_anesthesia_evaluations($conn, array_column($all, 'surgery_id'));
$upcoming = array_values(array_filter($all, fn($s) => in_array($s['status'], SURGERY_ACTIVE_STATUSES, true)));
$past = array_reverse(array_values(array_filter($all, fn($s) => !in_array($s['status'], SURGERY_ACTIVE_STATUSES, true))));
$toEvaluate = count(array_filter($upcoming, fn($s) => $s['status'] === 'scheduled'));

// Duty span shown under the title: this month's duty days.
$dutyDays = array_keys(get_duty_month_days($conn, $doctorId, date('Y-m-d')));
sort($dutyDays);

$ageSex = function (array $s): string {
    $bits = [];
    if (!empty($s['patient_dob'])) $bits[] = (new DateTime($s['patient_dob']))->diff(new DateTime())->y;
    if (!empty($s['patient_sex'])) $bits[] = ucfirst($s['patient_sex']);
    $bits[] = 'Confinement #' . (int) $s['confinement_id'];
    return implode(' · ', $bits);
};
$evalPill = function (array $s, ?array $e) use ($h): string {
    $txt = anesthesia_evaluation_summary($e, $s['status']);
    $tone = $s['status'] === 'cleared' ? 'green' : ($s['status'] === 'on_hold' ? 'red' : ($s['status'] === 'scheduled' ? 'amber' : 'gray'));
    if ($txt === '') {
        $txt = SURGERY_STATUS_LABELS[$s['status']] ?? $s['status'];
    }
    return '<span class="sx-pill is-' . $tone . '">' . $h($txt) . '</span>';
};

$today = date('F j, Y');
$current_page = 'my-surgeries';
$doctorName = 'Dr. ' . trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>My Surgeries - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css?v=<?= @filemtime(__DIR__ . '/../assets/css/doctor-dashboard.css') ?>">
    <link rel="stylesheet" href="../assets/css/anes-portal.css?v=<?= @filemtime(__DIR__ . '/../assets/css/anes-portal.css') ?>">
    <link rel="stylesheet" href="../assets/css/surgery-workflow.css?v=<?= @filemtime(__DIR__ . '/../assets/css/surgery-workflow.css') ?>">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1>My Surgeries</h1>
                    <p class="page-subtitle"><?= $h($doctorName) ?> · Anesthesiology<?php if ($dutyDays): ?> · on duty this month: <?= $h(implode(', ', array_map(fn($d) => date('M j', strtotime($d)), $dutyDays))) ?><?php endif; ?></p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?= $h($today) ?></span>
                </div>
            </header>

            <?php if ($flash): ?>
                <div class="sx-note <?= $flash['type'] === 'success' ? 'is-ok' : 'is-bad' ?>" role="status" style="margin:0 0 16px;"><?= $h($flash['message']) ?></div>
            <?php endif; ?>

            <section class="card">
                <div class="card-header">
                    <div>
                        <h2>Upcoming</h2>
                        <p class="card-subtitle" style="margin:4px 0 0;"><?= $toEvaluate ?> to evaluate. Surgeries are assigned to the anesthesiologist on duty that date.</p>
                    </div>
                </div>
                <?php if (!$upcoming): ?>
                    <div class="empty-state"><p>No surgeries assigned to you right now.</p></div>
                <?php else: ?>
                    <table class="sx-table">
                        <thead>
                            <tr><th>Date &amp; time</th><th>Patient</th><th>Procedure · Surgeon</th><th>Evaluation</th><th></th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($upcoming as $s):
                                $e = $evals[(int) $s['surgery_id']] ?? null;
                                $cands = array_map(fn($c) => ['id' => $c['user_id'], 'name' => $c['name']], handover_candidates($conn, $s));
                                $btn = $s['status'] === 'scheduled' ? ['Evaluate', 'sx-btn-anes'] : ($s['status'] === 'on_hold' ? ['Re-evaluate', 'btn-secondary'] : ['View', 'btn-secondary']);
                            ?>
                                <tr>
                                    <td><b><span class="num"><?= $h(date('M j, g:i A', strtotime($s['scheduled_start']))) ?></span></b><small>~<?= $h(format_surgery_duration((int) $s['duration_minutes'])) ?></small></td>
                                    <td><?= $h($s['patient_name']) ?><small><?= $h($ageSex($s)) ?></small></td>
                                    <td><?= $h($s['procedure_name']) ?><small><?= $h($s['surgeon_name']) ?> · <?= $h(SURGERY_URGENCY_LABELS[$s['urgency']]) ?></small></td>
                                    <td><?= $evalPill($s, $e) ?></td>
                                    <td class="sx-act">
                                        <a class="btn <?= $btn[1] ?>" href="anesthesia-evaluation.php?surgery_id=<?= (int) $s['surgery_id'] ?>"><?= $btn[0] ?></a>
                                        <button type="button" class="btn btn-secondary anes-handover-btn" data-surgery-id="<?= (int) $s['surgery_id'] ?>"
                                            data-surgery-label="<?= $h($s['procedure_name'] . ' for ' . $s['patient_name'] . ', ' . date('M j, g:i A', strtotime($s['scheduled_start']))) ?>"
                                            data-candidates="<?= $h(json_encode($cands)) ?>">Hand over</button>
                                    </td>
                                </tr>
                                <tr class="sx-detail">
                                    <td colspan="5"><?= render_surgery_tracker($s, $e) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
                <div class="sx-note is-info">Your portal is small: My Surgeries, the duty calendar, and the records of your surgery patients only.</div>
            </section>

            <?php if ($past): ?>
                <section class="card">
                    <div class="card-header">
                        <h2>Past</h2>
                    </div>
                    <table class="sx-table">
                        <thead>
                            <tr><th>Date &amp; time</th><th>Patient</th><th>Procedure · Surgeon</th><th>Status</th><th></th></tr>
                        </thead>
                        <tbody>
                            <?php foreach (array_slice($past, 0, 50) as $s): $e = $evals[(int) $s['surgery_id']] ?? null; ?>
                                <tr>
                                    <td><b><span class="num"><?= $h(date('M j, Y g:i A', strtotime($s['scheduled_start']))) ?></span></b></td>
                                    <td><?= $h($s['patient_name']) ?><small><?= $h($ageSex($s)) ?></small></td>
                                    <td><?= $h($s['procedure_name']) ?><small><?= $h($s['surgeon_name']) ?></small></td>
                                    <td><?= surgery_status_pill($s['status']) ?><?php if ($e): ?><small><?= $h(anesthesia_evaluation_summary($e, $e['result'])) ?></small><?php endif; ?>
                                        <?php if ($s['status'] === 'cancelled'): ?><small><?= $h($s['cancel_reason']) ?></small><?php endif; ?></td>
                                    <td class="sx-act"><a class="btn btn-secondary" href="anesthesia-evaluation.php?surgery_id=<?= (int) $s['surgery_id'] ?>">View</a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </section>
            <?php endif; ?>

            <footer class="page-footer">
                <p>&copy; <?= date('Y') ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>

    <dialog class="sx-dialog" id="anesHandoverDialog" aria-labelledby="anesHandoverTitle">
        <form method="dialog" novalidate>
            <h3 id="anesHandoverTitle">Hand over to another anesthesiologist</h3>
            <p class="sx-sub" id="anesHandoverLabel"></p>
            <div class="form-group">
                <label class="form-label" for="anesHandoverTo">Anesthesiologist on duty that date <span class="required">*</span></label>
                <select class="form-input" id="anesHandoverTo"></select>
            </div>
            <div class="form-group">
                <label class="form-label" for="anesHandoverReason">Reason <span class="required">*</span></label>
                <textarea class="form-textarea" id="anesHandoverReason" rows="3" maxlength="255" style="width:100%;" placeholder="e.g. Another case at the same time"></textarea>
            </div>
            <p class="sx-hint">They will need to do the evaluation again. You, they and the surgeon are notified.</p>
            <p class="sx-err" id="anesHandoverError" hidden></p>
            <div class="sx-acts">
                <button type="button" class="btn btn-secondary" data-close>Back</button>
                <button type="button" class="btn sx-btn-anes" id="anesHandoverSave">Hand over</button>
            </div>
        </form>
    </dialog>

    <script>
        var surgeryCsrfToken = <?= json_encode(csrf_token()) ?>;
    </script>
    <script src="../assets/js/doctor-dashboard.js"></script>
    <script src="../assets/js/surgery.js?v=<?= @filemtime(__DIR__ . '/../assets/js/surgery.js') ?>"></script>
</body>

</html>

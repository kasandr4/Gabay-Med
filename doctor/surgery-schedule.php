<?php
// doctor/surgery-schedule.php
// The surgeon's Surgery Schedule (Surgery department only; anyone else is
// sent back to the dashboard). Rebuilt 2026-12-08 for the referral +
// anesthesia clearance workflow (includes/surgery.php):
//
//   Requests tab  surgery requests attending doctors sent to this surgeon:
//                 patient, from, reason, urgency, suggested date.
//                 Accept & schedule (procedure, date, start time, duration;
//                 shows who the anesthesia request will go to BEFORE saving)
//                 or Decline (reason required).
//   Schedule tab  the surgeon's accepted surgeries in panels (Today /
//                 Upcoming / Needs marking / Completed / Cancelled &
//                 declined, ?show=), each with the status tracker
//                 (includes/surgery_tracker.php). Mark completed appears only
//                 once the anesthesiologist has CLEARED the surgery and its
//                 start time has come; "Assign anesthesiologist" retries the
//                 automatic assignment when none was on duty.
//
// Every button posts to doctor/surgery-actions.php through
// assets/js/surgery.js; the server re-checks every rule.

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/surgery.php';
require_once '../includes/surgery_tracker.php';
require_once '../includes/stat_icons.php';

$doctorId = (int) $_SESSION['user_id'];
if (!is_surgeon($conn, $doctorId)) {
    header("Location: dashboard.php");
    exit;
}

$today = date("F j, Y");
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$stmt = $conn->prepare("SELECT surgery_id FROM surgery_schedules WHERE surgeon_id = ? ORDER BY COALESCE(scheduled_start, suggested_date) ASC, surgery_id ASC");
$stmt->bind_param('i', $doctorId);
$stmt->execute();
$all = [];
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
    $all[] = get_surgery($conn, (int) $r['surgery_id']);
}
$stmt->close();
$evals = latest_anesthesia_evaluations($conn, array_column($all, 'surgery_id'));

$requests = array_values(array_filter($all, fn($s) => $s['status'] === 'requested'));
// Most urgent first, then suggested date.
$urgRank = ['emergency' => 0, 'urgent' => 1, 'elective' => 2];
usort($requests, fn($a, $b) => $urgRank[$a['urgency']] <=> $urgRank[$b['urgency']] ?: strcmp($a['suggested_date'], $b['suggested_date']));
$scheduled = array_values(array_filter($all, fn($s) => $s['status'] !== 'requested'));

$now = time();
$todayStr = date('Y-m-d');
$bucket = function (array $s) use ($now, $todayStr): string {
    if ($s['status'] === 'completed') return 'completed';
    if (in_array($s['status'], ['cancelled', 'declined'], true)) return 'cancelled';
    $start = strtotime($s['scheduled_start']);
    if ($start + (int) $s['duration_minutes'] * 60 < $now) return 'overdue';
    if (date('Y-m-d', $start) === $todayStr) return 'today';
    return 'upcoming';
};
$counts = ['today' => 0, 'upcoming' => 0, 'overdue' => 0, 'completed' => 0, 'cancelled' => 0];
$groups = array_fill_keys(array_keys($counts), []);
foreach ($scheduled as $s) {
    $k = $bucket($s);
    $counts[$k]++;
    $groups[$k][] = $s;
}
// History newest first.
foreach (['completed', 'cancelled'] as $k) {
    usort($groups[$k], fn($a, $b) => strcmp((string) ($b['scheduled_start'] ?? $b['declined_at']), (string) ($a['scheduled_start'] ?? $a['declined_at'])));
}

$tab = ($_GET['tab'] ?? '') === 'requests' || (!isset($_GET['tab']) && !isset($_GET['show']) && $requests) ? 'requests' : 'schedule';
$show = isset($counts[$_GET['show'] ?? '']) ? $_GET['show'] : '';
$panel = fn(string $k) => '?tab=schedule' . ($show === $k ? '' : '&show=' . $k);
$sections = [
    'overdue'   => ['Needs marking', 'Past their end time - mark each one completed (once cleared) or cancelled.'],
    'today'     => ['Today', 'Surgeries scheduled for today.'],
    'upcoming'  => ['Upcoming', 'Scheduled after today, soonest first.'],
    'completed' => ['Completed', 'Most recent first.'],
    'cancelled' => ['Cancelled & declined', 'With the reason given.'],
];
$visible = $show === '' ? array_keys($sections) : [$show];
$current_page = 'surgery-schedule';
$durLabel = fn(int $m) => format_surgery_duration($m);
$ageSex = function (array $s): string {
    $bits = [];
    if (!empty($s['patient_dob'])) {
        $bits[] = (new DateTime($s['patient_dob']))->diff(new DateTime())->y;
    }
    if (!empty($s['patient_sex'])) {
        $bits[] = ucfirst($s['patient_sex']);
    }
    $bits[] = 'Confinement #' . (int) $s['confinement_id'];
    return implode(' · ', $bits);
};
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Surgery Schedule - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/todays-patients.css?v=<?= @filemtime(__DIR__ . '/../assets/css/todays-patients.css') ?>">
    <link rel="stylesheet" href="../assets/css/surgery-workflow.css?v=<?= @filemtime(__DIR__ . '/../assets/css/surgery-workflow.css') ?>">
    <style>
        .sg-stats { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 16px; margin-bottom: 20px; }
        .stat-gray .stat-icon { background: var(--gm-n-75); color: var(--gm-n-600); }
        .sg-when { width: 92px; flex-shrink: 0; text-align: center; border-radius: 12px; background: var(--gm-primary-50); border: 1px solid var(--gm-n-200); padding: 6px 4px; align-self: flex-start; }
        .sg-when b { display: block; font-size: 15px; color: var(--text-primary); }
        .sg-when span { display: block; font-size:12px; font-weight: 800; letter-spacing: .05em; text-transform: uppercase; color: var(--teal-dark, var(--gm-primary-700)); }
        .sg-when small { display: block; font-size:12px; color: var(--text-secondary);font-weight:500}
        .tq-row.is-overdue .sg-when { background: var(--gm-red-50); border-color: var(--gm-red-200); }
        .tq-row.is-overdue .sg-when span { color: var(--gm-red-700); }
        .tq-row.is-completed .sg-when, .tq-row.is-cancelled .sg-when { background: var(--gm-n-50); border-color: var(--border); }
        .tq-row.is-completed .sg-when span, .tq-row.is-cancelled .sg-when span { color: var(--text-secondary); }
        .tq-row { flex-wrap: wrap; }
        .tq-row .sx-track { flex-basis: 100%; margin: 6px 0 0; }
        .sg-note { font-size: 12.5px; color: var(--text-secondary); margin-top: 2px;font-weight:500}
        .sg-note.is-cancel { color: var(--gm-red-700); }
        .sg-urg { font-weight: 700; }
        .sg-urg.is-emergency { color: var(--gm-red-700); }
        .sg-urg.is-urgent { color: var(--gm-amber-700); }
        @media (max-width: 1100px) { .sg-stats { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
        @media (max-width: 700px) { .sg-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    </style>
</head>

<body>

    <div class="app-shell">

        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content">

            <header class="page-header">
                <div>
                    <h1>Surgery Schedule</h1>
                    <p class="page-subtitle">Surgery requests from attending doctors, and the surgeries you accepted.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo $h($today); ?></span>
                </div>
            </header>

            <?php // PRC reminder (2026-12-08): this is a surgeon's Home.
            require_once '../includes/doctor_portal.php';
            echo doctor_prc_missing_notice($conn, $doctorId); ?>

            <nav class="sx-tabs" aria-label="Surgery Schedule">
                <a href="?tab=requests" class="<?php echo $tab === 'requests' ? 'is-on' : ''; ?>" <?php echo $tab === 'requests' ? 'aria-current="page"' : ''; ?>>Requests<span><?php echo count($requests); ?></span></a>
                <a href="?tab=schedule" class="<?php echo $tab === 'schedule' ? 'is-on' : ''; ?>" <?php echo $tab === 'schedule' ? 'aria-current="page"' : ''; ?>>Schedule<span><?php echo count($scheduled); ?></span></a>
            </nav>

            <?php if ($tab === 'requests'): ?>
                <section class="card">
                    <div class="card-header">
                        <div>
                            <h2>Surgery requests</h2>
                            <p class="card-subtitle" style="margin:4px 0 0;">Sent to you by attending doctors of confined patients. Most urgent first.</p>
                        </div>
                    </div>
                    <?php if (!$requests): ?>
                        <div class="empty-state"><p>No requests waiting. Attending doctors request surgery from a confined patient's record.</p></div>
                    <?php else: ?>
                        <table class="sx-table">
                            <thead>
                                <tr><th>Patient</th><th>From</th><th>Reason</th><th>Suggested</th><th></th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($requests as $s): ?>
                                    <tr data-surgery-row="<?php echo (int) $s['surgery_id']; ?>">
                                        <td><b><?php echo $h($s['patient_name']); ?></b><small><?php echo $h($ageSex($s)); ?></small></td>
                                        <td><?php echo $h($s['requested_by_name']); ?><small>Requested <span class="num"><?php echo $h(date('M j, g:i A', strtotime($s['created_at']))); ?></span></small></td>
                                        <td><?php echo $h($s['reason_diagnosis']); ?>
                                            <small class="sg-urg is-<?php echo $h($s['urgency']); ?>"><?php echo $h(SURGERY_URGENCY_LABELS[$s['urgency']]); ?></small>
                                            <?php if (!empty($s['notes'])): ?><small><?php echo $h($s['notes']); ?></small><?php endif; ?>
                                            <?php if ($s['discharge_date'] !== null): ?><small class="sx-flag">Patient discharged <?php echo $h(date('M j', strtotime($s['discharge_date']))); ?></small><?php endif; ?>
                                        </td>
                                        <td><span class="num"><?php echo $h(date('D, M j', strtotime($s['suggested_date']))); ?></span></td>
                                        <td class="sx-act">
                                            <button type="button" class="btn btn-secondary sx-btn-danger surgery-decline-btn" data-surgery-id="<?php echo (int) $s['surgery_id']; ?>"
                                                data-surgery-label="<?php echo $h($s['reason_diagnosis'] . ' for ' . $s['patient_name'] . ', from ' . $s['requested_by_name']); ?>">Decline…</button>
                                            <?php if ($s['discharge_date'] === null): ?>
                                                <button type="button" class="btn btn-primary surgery-accept-btn" data-surgery-id="<?php echo (int) $s['surgery_id']; ?>"
                                                    data-suggested="<?php echo $h($s['suggested_date']); ?>" data-urgency="<?php echo $h($s['urgency']); ?>"
                                                    data-surgery-label="<?php echo $h($s['patient_name'] . ' · ' . $s['reason_diagnosis'] . ' · ' . SURGERY_URGENCY_LABELS[$s['urgency']]); ?>">Accept &amp; schedule</button>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </section>
            <?php else: ?>

                <section class="sg-stats">
                    <?php echo stat_panel($panel('today'), 'teal', 'clock', $counts['today'], 'Today', $show === 'today'); ?>
                    <?php echo stat_panel($panel('upcoming'), 'blue', 'calendar', $counts['upcoming'], 'Upcoming', $show === 'upcoming'); ?>
                    <?php echo stat_panel($panel('overdue'), 'red', 'alert', $counts['overdue'], 'Needs marking', $show === 'overdue'); ?>
                    <?php echo stat_panel($panel('completed'), 'green', 'check', $counts['completed'], 'Completed', $show === 'completed'); ?>
                    <?php echo stat_panel($panel('cancelled'), 'gray', 'x-circle', $counts['cancelled'], 'Cancelled & declined', $show === 'cancelled'); ?>
                </section>

                <section class="card tq-list">
                    <div class="tq-list-head">
                        <h2><?php echo $show === '' ? 'All surgeries' : $sections[$show][0]; ?></h2>
                        <?php if ($show !== ''): ?><a class="tq-clear" href="surgery-schedule.php?tab=schedule">Show all</a><?php endif; ?>
                        <input type="text" data-search-box id="tqSearch" class="tq-search" placeholder="Search patient or procedure…" aria-label="Search patient or procedure">
                    </div>

                    <?php if (!$scheduled): ?>
                        <p class="tq-empty">No surgeries yet. Accept a request on the Requests tab to schedule one.</p>
                    <?php endif; ?>

                    <?php foreach ($visible as $key): if ($show === '' && !$groups[$key]) continue; ?>
                        <div class="tq-group">
                            <?php if ($show === ''): ?>
                                <div class="tq-group-h"><b><?php echo $sections[$key][0]; ?></b> <span><?php echo count($groups[$key]); ?></span><small><?php echo $sections[$key][1]; ?></small></div>
                            <?php else: ?>
                                <p class="tq-hint"><?php echo $sections[$key][1]; ?></p>
                            <?php endif; ?>
                            <?php if (!$groups[$key]): ?><p class="tq-empty">Nothing here right now.</p><?php endif; ?>
                            <?php foreach ($groups[$key] as $s):
                                $start = $s['scheduled_start'] ? strtotime($s['scheduled_start']) : null;
                                $eval = $evals[(int) $s['surgery_id']] ?? null;
                                $active = in_array($s['status'], SURGERY_ACTIVE_STATUSES, true);
                            ?>
                                <div class="tq-row is-<?php echo $key; ?>" data-surgery-row="<?php echo (int) $s['surgery_id']; ?>" data-search="<?php echo $h(mb_strtolower($s['patient_name'] . ' ' . surgery_title($s) . ' ' . $s['requested_by_name'])); ?>">
                                    <?php if ($start): ?>
                                        <div class="sg-when"><span><?php echo date('M j', $start); ?></span><b><?php echo date('g:i A', $start); ?></b><small><?php echo $h($durLabel((int) $s['duration_minutes'])); ?></small></div>
                                    <?php else: ?>
                                        <div class="sg-when"><span>Request</span><b>—</b><small><?php echo $h(date('M j', strtotime($s['suggested_date']))); ?></small></div>
                                    <?php endif; ?>
                                    <div class="tq-main">
                                        <div class="tq-name"><?php echo $h(surgery_title($s)); ?> <?php echo surgery_status_pill($s['status']); ?></div>
                                        <div class="tq-meta">
                                            <span><b><?php echo $h($s['patient_name']); ?></b></span>
                                            <span><?php echo $s['discharge_date'] === null ? $h($s['room_location'] ?: 'Confined') : 'Discharged ' . $h(date('M j, Y', strtotime($s['discharge_date']))); ?></span>
                                            <span>From <?php echo $h($s['requested_by_name']); ?></span>
                                            <?php if ($start): ?><span>Anesthesiologist: <?php echo $h($s['anesthesiologist_name'] ?: 'none assigned'); ?></span><?php endif; ?>
                                        </div>
                                        <?php if (!empty($s['reason_diagnosis']) && !empty($s['procedure_name'])): ?><div class="sg-note">Reason: <?php echo $h($s['reason_diagnosis']); ?> · <?php echo $h(SURGERY_URGENCY_LABELS[$s['urgency']]); ?></div><?php endif; ?>
                                        <?php if ($active && empty($s['anesthesiologist_id'])): ?>
                                            <div class="sx-note is-warn" style="margin-top:6px;">No anesthesiologist on duty on <?php echo $h(date('M j, Y', $start)); ?>. The admin was alerted; once the duty calendar is updated, assign again.</div>
                                        <?php elseif ($active && $s['status'] !== 'cleared' && $start <= $now): ?>
                                            <div class="sg-note">Waiting for anesthesia clearance before it can be marked completed.</div>
                                        <?php endif; ?>
                                    </div>
                                    <div class="tq-act">
                                        <?php if ($active): ?>
                                            <?php if ($key === 'overdue'): ?><span class="status-pill status-no-show">Overdue</span><?php endif; ?>
                                            <?php if (empty($s['anesthesiologist_id'])): ?>
                                                <button type="button" class="btn btn-secondary tq-small surgery-assign-btn" data-surgery-id="<?php echo (int) $s['surgery_id']; ?>">Assign anesthesiologist</button>
                                            <?php endif; ?>
                                            <?php if (surgery_can_complete($s, $doctorId)): ?>
                                                <button type="button" class="btn btn-primary tq-start surgery-complete-btn" data-surgery-id="<?php echo (int) $s['surgery_id']; ?>">Mark completed</button>
                                            <?php endif; ?>
                                            <button type="button" class="btn btn-secondary tq-small surgery-cancel-btn"
                                                data-surgery-id="<?php echo (int) $s['surgery_id']; ?>"
                                                data-surgery-label="<?php echo $h(surgery_title($s) . ' for ' . $s['patient_name']); ?>">Cancel</button>
                                        <?php endif; ?>
                                    </div>
                                    <?php echo render_surgery_tracker($s, $eval); ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                    <p class="tq-empty" id="tqNoMatch" hidden>Nothing matches your search.</p>
                </section>
            <?php endif; ?>

            <footer class="page-footer">
                <p>&copy; <?php echo date("Y"); ?> GabayMed Hospital Management System</p>
            </footer>

        </main>
    </div>

    <?php include 'includes/surgery-cancel-modal.php'; ?>

    <!-- Accept & schedule (assets/js/surgery.js) -->
    <dialog class="sx-dialog" id="surgeryAcceptDialog" aria-labelledby="surgeryAcceptTitle">
        <form method="dialog" id="surgeryAcceptForm" novalidate>
            <h3 id="surgeryAcceptTitle">Accept and schedule</h3>
            <p class="sx-sub" id="surgeryAcceptLabel"></p>
            <div class="sx-grid sx-g2">
                <div class="form-group" style="grid-column:1/-1;">
                    <label class="form-label" for="acceptProcedure">Procedure <span class="required">*</span></label>
                    <input class="form-input" type="text" id="acceptProcedure" name="procedure_name" maxlength="150" required placeholder="e.g. Appendectomy">
                </div>
                <div class="form-group">
                    <label class="form-label" for="acceptDate">Surgery date <span class="required">*</span></label>
                    <input class="form-input" type="date" id="acceptDate" name="surgery_date" required min="<?php echo date('Y-m-d'); ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="acceptTime">Start time <span class="required">*</span></label>
                    <input class="form-input" type="time" id="acceptTime" name="surgery_time" required step="900" value="09:00">
                </div>
                <div class="form-group">
                    <label class="form-label" for="acceptDuration">Est. duration</label>
                    <select class="form-input" id="acceptDuration" name="duration_minutes">
                        <?php foreach (SURGERY_DURATION_OPTIONS as $m): ?>
                            <option value="<?php echo $m; ?>" <?php echo $m === 120 ? 'selected' : ''; ?>><?php echo $h($durLabel($m)); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div id="surgeryAcceptPreview" aria-live="polite"></div>
            <p class="sx-err" id="surgeryAcceptError" hidden></p>
            <div class="sx-acts">
                <button type="button" class="btn btn-secondary" data-close>Back</button>
                <button type="button" class="btn btn-primary" id="surgeryAcceptSave">Accept &amp; schedule</button>
            </div>
        </form>
    </dialog>

    <!-- Decline -->
    <dialog class="sx-dialog" id="surgeryDeclineDialog" aria-labelledby="surgeryDeclineTitle">
        <form method="dialog" novalidate>
            <h3 id="surgeryDeclineTitle">Decline this request?</h3>
            <p class="sx-sub" id="surgeryDeclineLabel"></p>
            <label class="form-label" for="surgeryDeclineReason">Reason <span class="required">*</span></label>
            <textarea class="form-textarea" id="surgeryDeclineReason" rows="3" maxlength="255" style="width:100%;" placeholder="e.g. Not a surgical case - manage medically; refer to OB for a cesarean"></textarea>
            <p class="sx-hint">The attending doctor is notified with your reason.</p>
            <p class="sx-err" id="surgeryDeclineError" hidden></p>
            <div class="sx-acts">
                <button type="button" class="btn btn-secondary" data-close>Back</button>
                <button type="button" class="btn btn-primary" id="surgeryDeclineSave">Decline request</button>
            </div>
        </form>
    </dialog>

    <script>
        var surgeryCsrfToken = <?php echo json_encode(csrf_token()); ?>;
        (function() {
            var input = document.getElementById('tqSearch'),
                none = document.getElementById('tqNoMatch');
            if (!input) return;
            var rows = Array.prototype.slice.call(document.querySelectorAll('.tq-row'));
            input.addEventListener('input', function() {
                var words = input.value.toLowerCase().trim().split(/\s+/).filter(Boolean),
                    shown = 0;
                rows.forEach(function(r) {
                    var ok = words.every(function(w) {
                        return r.dataset.search.indexOf(w) !== -1;
                    });
                    r.hidden = !ok;
                    if (ok) shown++;
                });
                document.querySelectorAll('.tq-group').forEach(function(g) {
                    g.hidden = words.length > 0 && !g.querySelector('.tq-row:not([hidden])');
                });
                none.hidden = !(words.length && shown === 0);
            });
        })();
    </script>
    <script src="../assets/js/doctor-dashboard.js"></script>
    <script src="../assets/js/surgery.js?v=<?= @filemtime(__DIR__ . '/../assets/js/surgery.js') ?>"></script>
</body>

</html>

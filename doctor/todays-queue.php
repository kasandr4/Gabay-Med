<?php
// doctor/todays-queue.php - "Today's Patients"
//
// REDESIGN 2026-10-16 (panel revisions): was "Appointment", a table with
// five status chips where "Waiting" and "In Progress" always read 0 (no data
// behind them). Now:
//   - Panels (clickable, ?show=): Waiting for you (admitted, not seen yet),
//     Not arrived yet (booked today, not admitted by the front desk), Seen
//     today, No-show. Old links (?status=checked-in / completed / no-show)
//     still land on the right panel - the Doctor Home cards use them.
//   - "Up next": the first patient in line as one card with a big Start
//     consultation button. Order = priority patients (Senior / PWD / IP)
//     first, then whoever was admitted first.
//   - One list underneath with a queue number for everyone waiting; Start
//     consultation on each waiting row, View summary on a finished one.
//   - The consultation_flash messages that consultation.php /
//     consultation-process.php send back here are shown now (before, this
//     page never read them, so they leaked onto the next consultation).
// A patient the front desk hasn't admitted can't be started - consultation.php
// still enforces that server-side.

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/surgery.php';
redirect_surgeon_to_surgery_schedule($conn); // surgeons: Surgery Schedule instead (2026-10-16)
require_once '../includes/no_show_policy.php';
require_once '../includes/stat_icons.php';
require_once '../includes/reference_number.php';
require_once '../includes/csrf.php';
require_once '../includes/doctor_emergency.php';

// See doctor/dashboard.php for why this runs here too.
run_no_show_sweep($conn);

$doctorId = (int) $_SESSION['user_id'];
$today = date("l, F j, Y");

$flash = $_SESSION['consultation_flash'] ?? null;
unset($_SESSION['consultation_flash']);

// Every appointment of mine today that is (or was) going to happen.
$stmt = $conn->prepare(
    "SELECT a.appointment_id, a.created_at, a.slot_start, a.status, a.is_follow_up, a.checked_in_at, a.booking_source,
            a.symptom_description, a.symptom_details, a.patient_notes, a.updated_at,
            u.first_name, u.last_name, u.priority_type, u.birthdate, u.sex,
            g.first_name AS guardian_first, g.last_name AS guardian_last,
            d.department_name,
            (SELECT MAX(c.consultation_id) FROM consultations c WHERE c.appointment_id = a.appointment_id) AS consultation_id
     FROM appointments a
     JOIN users u ON u.user_id = a.patient_id
     LEFT JOIN users g ON g.user_id = u.guardian_id
     JOIN departments d ON d.department_id = a.department_id
     WHERE a.doctor_id = ?
       AND a.slot_start >= CURDATE() AND a.slot_start < CURDATE() + INTERVAL 1 DAY
       AND a.status IN ('pending', 'confirmed', 'completed', 'no_show')"
);
$stmt->bind_param("i", $doctorId);
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

const TQ_PRIORITY = ['senior' => 'Senior Citizen', 'pwd' => 'PWD', 'ip' => 'IP', 'regular' => 'Regular'];

/** "Fever, cough, or colds (Lagnat...); Headache (Sakit...)" -> English names only. */
function tq_reason(string $desc): string
{
    $parts = array_filter(array_map('trim', explode(';', $desc)));
    $parts = array_map(fn($p) => preg_replace('/\s*\([^()]*\)$/u', '', $p), $parts);
    return implode(', ', $parts);
}

// Emergency hand-over (2026-12-12): patients another doctor handed to me
// today get a purple "Covering for Dr. A" tag.
$covering = de_covering_for($conn, array_column($rows, 'appointment_id'));
$canReport = de_can_report($conn, $doctorId);

$now = time();
$groups = ['waiting' => [], 'expected' => [], 'seen' => [], 'no_show' => []];
foreach ($rows as $r) {
    $p = [
        'id'        => (int) $r['appointment_id'],
        'name'      => trim($r['first_name'] . ' ' . $r['last_name']),
        'initials'  => strtoupper(mb_substr($r['first_name'], 0, 1) . mb_substr($r['last_name'], 0, 1)),
        'slot'      => strtotime($r['slot_start']),
        'admitted'  => $r['checked_in_at'] ? strtotime($r['checked_in_at']) : null,
        'priority'  => $r['priority_type'] ?: 'regular',
        'type'      => $r['is_follow_up'] ? 'Follow-up' : ($r['booking_source'] === 'walk_in' ? 'Walk-in' : 'Consultation'),
        'reason'    => tq_reason($r['symptom_description'] ?? ''),
        'ownWords'  => trim((string) ($r['symptom_details'] ?? '')),
        'notes'     => trim((string) ($r['patient_notes'] ?? '')),
        'guardian'  => trim(($r['guardian_first'] ?? '') . ' ' . ($r['guardian_last'] ?? '')),
        'age'       => $r['birthdate'] ? (new DateTime($r['birthdate']))->diff(new DateTime())->y : null,
        'sex'       => $r['sex'] ? ucfirst($r['sex']) : null,
        'dept'      => $r['department_name'],
        'ref'       => format_appointment_reference($r['appointment_id'], $r['created_at']),
        'consult'   => $r['consultation_id'] ? (int) $r['consultation_id'] : null,
        'done_at'   => strtotime($r['updated_at']),
        'cover'     => $covering[(int) $r['appointment_id']] ?? null,
    ];
    if ($r['status'] === 'completed') {
        $groups['seen'][] = $p;
    } elseif ($r['status'] === 'no_show') {
        $groups['no_show'][] = $p;
    } elseif ($p['admitted']) {
        $groups['waiting'][] = $p;
    } else {
        $groups['expected'][] = $p;
    }
}
// Waiting: priority patients first, then first admitted. (Same rule as before.)
usort($groups['waiting'], fn($a, $b) => [$a['priority'] === 'regular', $a['admitted']] <=> [$b['priority'] === 'regular', $b['admitted']]);
usort($groups['expected'], fn($a, $b) => $a['slot'] <=> $b['slot']);
usort($groups['seen'], fn($a, $b) => $b['done_at'] <=> $a['done_at']);
usort($groups['no_show'], fn($a, $b) => $a['slot'] <=> $b['slot']);
foreach ($groups['waiting'] as $i => &$w) {
    $w['no'] = $i + 1;
}
unset($w);

$legacy = ['checked-in' => 'waiting', 'completed' => 'seen', 'no-show' => 'no_show'];
$show = $_GET['show'] ?? ($legacy[$_GET['status'] ?? ''] ?? '');
if (!isset($groups[$show])) {
    $show = '';
}
$panel = fn(string $k) => '?' . ($show === $k ? '' : 'show=' . $k);
$next = $groups['waiting'][0] ?? null;

$sections = [
    'waiting'  => ['Waiting for you', 'Admitted by the front desk. Senior Citizen / PWD / IP patients first by classification, then whoever arrived first.'],
    'expected' => ['Not arrived yet', 'Booked for today. They show up under Waiting once the front desk admits them.'],
    'seen'     => ['Seen today', 'Consultation finished.'],
    'no_show'  => ['No-show', 'Not admitted within the grace period.'],
];
$visible = $show === '' ? array_keys($sections) : [$show];

function tq_waited(int $since): string
{
    $m = max(0, (int) floor((time() - $since) / 60));
    return $m < 60 ? $m . ' min' : floor($m / 60) . ' h ' . ($m % 60) . ' min';
}

$current_page = 'todays-queue';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Appointments - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/todays-patients.css?v=<?= @filemtime(__DIR__ . '/../assets/css/todays-patients.css') ?>">
    <link rel="stylesheet" href="../assets/css/emergency-handover.css?v=<?= @filemtime(__DIR__ . '/../assets/css/emergency-handover.css') ?>">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1>Appointments</h1>
                    <p class="page-subtitle"><?php echo htmlspecialchars($today); ?> · start a consultation once the front desk has admitted the patient.</p>
                </div>
                <?php if ($canReport): ?>
                    <div class="header-actions">
                        <button type="button" class="btn btn-secondary eh-open-btn" data-emergency data-endpoint="emergency-actions.php" data-csrf="<?php echo htmlspecialchars(csrf_token()); ?>">I can't attend today</button>
                    </div>
                <?php endif; ?>
            </header>

            <?php if ($flash): ?>
                <section class="card tq-flash <?php echo $flash['type'] === 'error' ? 'is-error' : ''; ?>">
                    <p><?php echo htmlspecialchars($flash['message']); ?></p>
                </section>
            <?php endif; ?>

            <section class="stats-grid stats-2up tq-stats">
                <?php echo stat_panel($panel('waiting'), 'teal', 'clock', count($groups['waiting']), 'Waiting for you', $show === 'waiting'); ?>
                <?php echo stat_panel($panel('expected'), 'amber', 'calendar', count($groups['expected']), 'Not arrived yet', $show === 'expected'); ?>
                <?php echo stat_panel($panel('seen'), 'green', 'check', count($groups['seen']), 'Seen today', $show === 'seen'); ?>
                <?php echo stat_panel($panel('no_show'), 'red', 'user-x', count($groups['no_show']), 'No-show', $show === 'no_show'); ?>
            </section>

            <?php if ($show === '' || $show === 'waiting'): ?>
                <section class="card tq-next <?php echo $next ? '' : 'is-empty'; ?>">
                    <?php if ($next): ?>
                        <div class="tq-next-k">Up next<?php echo count($groups['waiting']) > 1 ? ' · ' . (count($groups['waiting']) - 1) . ' more waiting' : ''; ?></div>
                        <div class="tq-next-body">
                            <div class="tq-av is-lg"><?php echo htmlspecialchars($next['initials']); ?></div>
                            <div class="tq-next-main">
                                <h2><?php echo htmlspecialchars($next['name']); ?>
                                    <?php if ($next['priority'] !== 'regular'): ?><span class="priority-badge priority-<?php echo htmlspecialchars($next['priority']); ?>"><?php echo TQ_PRIORITY[$next['priority']]; ?></span><?php endif; ?>
                                    <span class="tq-tag"><?php echo $next['type']; ?></span>
                                    <?php echo de_covering_pill($next['cover']); ?>
                                </h2>
                                <div class="tq-meta">
                                    <?php if ($next['age'] !== null): ?><span><?php echo $next['age']; ?> yrs<?php echo $next['sex'] ? ' · ' . htmlspecialchars($next['sex']) : ''; ?></span><?php endif; ?>
                                    <span>Appointment <?php echo date('g:i A', $next['slot']); ?></span>
                                    <span>Admitted <?php echo date('g:i A', $next['admitted']); ?> · waiting <?php echo tq_waited($next['admitted']); ?></span>
                                    <?php if ($next['guardian'] !== ''): ?><span>With <?php echo htmlspecialchars($next['guardian']); ?> (parent / guardian)</span><?php endif; ?>
                                </div>
                                <?php if ($next['reason'] !== '' || $next['ownWords'] !== '' || $next['notes'] !== ''): ?>
                                    <div class="tq-reason-box">
                                        <?php if ($next['reason'] !== ''): ?><div><b>Reason for visit</b><?php echo htmlspecialchars($next['reason']); ?></div><?php endif; ?>
                                        <?php if ($next['ownWords'] !== ''): ?><div><b>In their words</b>&ldquo;<?php echo htmlspecialchars($next['ownWords']); ?>&rdquo;</div><?php endif; ?>
                                        <?php if ($next['notes'] !== ''): ?><div><b>Note from the patient</b><?php echo htmlspecialchars($next['notes']); ?></div><?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <a class="btn btn-primary tq-start-lg" href="consultation.php?appointment_id=<?php echo $next['id']; ?>">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                    <polygon points="6 4 20 12 6 20 6 4"></polygon>
                                </svg>
                                Start consultation
                            </a>
                        </div>
                    <?php else: ?>
                        <div class="tq-none">
                            <b>No one is waiting right now.</b>
                            <span><?php echo count($groups['expected']) > 0 ? count($groups['expected']) . ' more booked today — they appear here once the front desk admits them.' : 'Everyone booked for today has been seen.'; ?></span>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <section class="card tq-list">
                <div class="tq-list-head">
                    <h2><?php echo $show === '' ? 'All of today' : $sections[$show][0]; ?></h2>
                    <?php if ($show !== ''): ?><a class="tq-clear" href="todays-queue.php">Show everyone</a><?php endif; ?>
                    <input type="text" data-search-box id="tqSearch" class="tq-search" placeholder="Search patient or reason…" aria-label="Search patient or reason">
                </div>

                <?php if (!$rows): ?>
                    <p class="tq-empty">You have no patients booked for today.</p>
                <?php endif; ?>

                <?php foreach ($visible as $key): if ($show === '' && !$groups[$key]) continue; ?>
                    <div class="tq-group" data-group="<?php echo $key; ?>">
                        <?php if ($show === ''): ?>
                            <div class="tq-group-h"><b><?php echo $sections[$key][0]; ?></b> <span><?php echo count($groups[$key]); ?></span><small><?php echo $sections[$key][1]; ?></small></div>
                        <?php else: ?>
                            <p class="tq-hint"><?php echo $sections[$key][1]; ?></p>
                        <?php endif; ?>
                        <?php if (!$groups[$key]): ?>
                            <p class="tq-empty">No one here right now.</p>
                        <?php endif; ?>
                        <?php foreach ($groups[$key] as $p): ?>
                            <div class="tq-row is-<?php echo $key; ?>" data-search="<?php echo htmlspecialchars(mb_strtolower($p['name'] . ' ' . $p['reason'] . ' ' . $p['ownWords'] . ' ' . $p['guardian'])); ?>">
                                <div class="tq-num"><?php echo $key === 'waiting' ? '#' . $p['no'] : date('g:i', $p['slot']) . '<small>' . date('A', $p['slot']) . '</small>'; ?></div>
                                <div class="tq-av"><?php echo htmlspecialchars($p['initials']); ?></div>
                                <div class="tq-main">
                                    <div class="tq-name"><?php echo htmlspecialchars($p['name']); ?>
                                        <?php if ($p['priority'] !== 'regular'): ?><span class="priority-badge priority-<?php echo htmlspecialchars($p['priority']); ?>"><?php echo TQ_PRIORITY[$p['priority']]; ?></span><?php endif; ?>
                                        <?php if ($p['type'] !== 'Consultation'): ?><span class="tq-tag"><?php echo $p['type']; ?></span><?php endif; ?>
                                        <?php echo de_covering_pill($p['cover']); ?>
                                    </div>
                                    <div class="tq-meta">
                                        <?php if ($p['age'] !== null): ?><span><?php echo $p['age']; ?> yrs<?php echo $p['sex'] ? ' · ' . htmlspecialchars($p['sex']) : ''; ?></span><?php endif; ?>
                                        <?php if ($key === 'waiting'): ?><span>Appt <?php echo date('g:i A', $p['slot']); ?> · admitted <?php echo date('g:i A', $p['admitted']); ?> (<?php echo tq_waited($p['admitted']); ?>)</span><?php endif; ?>
                                        <?php if ($p['guardian'] !== ''): ?><span>with <?php echo htmlspecialchars($p['guardian']); ?></span><?php endif; ?>
                                        <?php if ($p['reason'] !== ''): ?><span class="tq-reason"><?php echo htmlspecialchars(mb_strimwidth($p['reason'], 0, 80, '…')); ?></span><?php endif; ?>
                                    </div>
                                    <?php if ($p['ownWords'] !== ''): ?><div class="tq-own">&ldquo;<?php echo htmlspecialchars(mb_strimwidth($p['ownWords'], 0, 110, '…')); ?>&rdquo;</div><?php endif; ?>
                                </div>
                                <div class="tq-act">
                                    <?php if ($key === 'waiting'): ?>
                                        <a class="btn btn-primary tq-start" href="consultation.php?appointment_id=<?php echo $p['id']; ?>">Start consultation</a>
                                    <?php elseif ($key === 'expected'): ?>
                                        <span class="status-pill status-in-progress"><?php echo $now > $p['slot'] ? 'Late · not admitted' : 'Not admitted yet'; ?></span>
                                    <?php elseif ($key === 'seen'): ?>
                                        <span class="status-pill status-completed">Seen</span>
                                        <?php if ($p['consult']): ?><a class="btn btn-secondary tq-small" href="print-consultation.php?consultation_id=<?php echo $p['consult']; ?>" target="_blank">View summary</a><?php endif; ?>
                                    <?php else: ?>
                                        <span class="status-pill status-no-show">No-show</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
                <p class="tq-empty" id="tqNoMatch" hidden>No patients match your search.</p>
            </section>

            <footer class="page-footer">
                <p>&copy; <?php echo date("Y"); ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>

    <script src="../assets/js/doctor-dashboard.js"></script>
    <script src="../assets/js/emergency-handover.js?v=<?= @filemtime(__DIR__ . '/../assets/js/emergency-handover.js') ?>"></script>
    <script>
        // Search across every group on the page (2026-10-16).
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
</body>

</html>
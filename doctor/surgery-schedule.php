<?php
// doctor/surgery-schedule.php
// The surgeon's own list of surgeries booked with them from confinement
// records (migrations/038, includes/surgery.php). Only doctors in the
// Surgery department see this page (and its sidebar link); anyone else is
// sent back to the dashboard.
//
// Upcoming: still-scheduled surgeries, soonest first - including ones
// whose time has passed but haven't been marked yet ("Overdue"), so
// nothing quietly drops off. Recent history: the last 50 completed or
// cancelled. Complete/Cancel go through doctor/surgery-actions.php via
// assets/js/surgery.js.
//
// REDESIGN 2026-10-16 (panel revisions): clickable panels (Today / Upcoming /
// Overdue / Completed / Cancelled, ?show=) and one list of cards in the same
// look as Today's Patients. Complete / Cancel still go through
// assets/js/surgery.js and surgery-actions.php, unchanged.

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/surgery.php';
require_once '../includes/stat_icons.php';

$doctorId = (int) $_SESSION['user_id'];
if (!is_surgeon($conn, $doctorId)) {
    header("Location: dashboard.php");
    exit;
}

$today = date("F j, Y");

$select = "SELECT s.surgery_id, s.procedure_name, s.scheduled_start, s.duration_minutes, s.notes, s.status,
                  s.cancel_reason, s.completed_at, s.cancelled_at, s.confinement_id,
                  CONCAT(p.first_name, ' ', p.last_name) AS patient_name,
                  CONCAT('Dr. ', rq.first_name, ' ', rq.last_name) AS requested_by_name,
                  CONCAT('Dr. ', cx.first_name, ' ', cx.last_name) AS cancelled_by_name,
                  c.room_location, c.discharge_date
           FROM surgery_schedules s
           JOIN users p ON p.user_id = s.patient_id
           JOIN users rq ON rq.user_id = s.requested_by
           LEFT JOIN users cx ON cx.user_id = s.cancelled_by
           JOIN confinements c ON c.confinement_id = s.confinement_id
           WHERE s.surgeon_id = ?";

$stmt = $conn->prepare($select . " AND s.status = 'scheduled' ORDER BY s.scheduled_start ASC");
$stmt->bind_param('i', $doctorId);
$stmt->execute();
$upcoming = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$stmt = $conn->prepare($select . " AND s.status <> 'scheduled' ORDER BY s.scheduled_start DESC LIMIT 200");
$stmt->bind_param('i', $doctorId);
$stmt->execute();
$history = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$now = time();
$todayStr = date('Y-m-d');
$sg_bucket = function (array $s) use ($now, $todayStr): string {
    if ($s['status'] === 'completed') return 'completed';
    if ($s['status'] === 'cancelled') return 'cancelled';
    $start = strtotime($s['scheduled_start']);
    if ($start + (int) $s['duration_minutes'] * 60 < $now) return 'overdue';
    if (date('Y-m-d', $start) === $todayStr) return 'today';
    return 'upcoming';
};
$all = array_merge($upcoming, $history);
$counts = ['today' => 0, 'upcoming' => 0, 'overdue' => 0, 'completed' => 0, 'cancelled' => 0];
foreach ($all as $s) {
    $counts[$sg_bucket($s)]++;
}
$show = isset($counts[$_GET['show'] ?? '']) ? $_GET['show'] : '';
$panel = fn(string $k) => '?' . ($show === $k ? '' : 'show=' . $k);
$sections = [
    'overdue'   => ['Needs marking', 'Past their end time - mark each one completed or cancelled.'],
    'today'     => ['Today', 'Surgeries scheduled for today.'],
    'upcoming'  => ['Upcoming', 'Scheduled after today, soonest first.'],
    'completed' => ['Completed', 'Most recent first.'],
    'cancelled' => ['Cancelled', 'With the reason given.'],
];
$groups = array_fill_keys(array_keys($sections), []);
foreach ($all as $s) {
    $groups[$sg_bucket($s)][] = $s;
}
$visible = $show === '' ? array_keys($sections) : [$show];
$current_page = 'surgery-schedule';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Surgery Schedule - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/todays-patients.css?v=<?= @filemtime(__DIR__ . '/../assets/css/todays-patients.css') ?>">
    <style>
        .sg-stats {
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr));
            gap: 16px;
            margin-bottom: 20px;
        }

        .stat-gray .stat-icon {
            background: #eef2f5;
            color: #64748b;
        }

        .sg-when {
            width: 92px;
            flex-shrink: 0;
            text-align: center;
            border-radius: 12px;
            background: #f0fdfa;
            border: 1px solid #ccefea;
            padding: 6px 4px;
        }

        .sg-when b {
            display: block;
            font-size: 15px;
            color: var(--text-primary);
        }

        .sg-when span {
            display: block;
            font-size: 11px;
            font-weight: 800;
            letter-spacing: .05em;
            text-transform: uppercase;
            color: var(--teal-dark, #0f766e);
        }

        .sg-when small {
            display: block;
            font-size: 11px;
            color: var(--text-secondary);
        }

        .tq-row.is-overdue .sg-when {
            background: #fef2f2;
            border-color: #fecaca;
        }

        .tq-row.is-overdue .sg-when span {
            color: #b91c1c;
        }

        .tq-row.is-completed .sg-when,
        .tq-row.is-cancelled .sg-when {
            background: #f4f6f8;
            border-color: var(--border);
        }

        .tq-row.is-completed .sg-when span,
        .tq-row.is-cancelled .sg-when span {
            color: var(--text-secondary);
        }

        .sg-note {
            font-size: 12.5px;
            color: var(--text-secondary);
            margin-top: 2px;
        }

        .sg-note.is-cancel {
            color: #991b1b;
        }

        @media (max-width: 1100px) {
            .sg-stats {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }
        }

        @media (max-width: 700px) {
            .sg-stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }
    </style>
</head>

<body>

    <div class="app-shell">

        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content">

            <header class="page-header">
                <div>
                    <h1>Surgery Schedule</h1>
                    <p class="page-subtitle">Surgeries booked with you by attending doctors from their confined patients' records.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo htmlspecialchars($today); ?></span>
                </div>
            </header>

            <section class="sg-stats">
                <?php echo stat_panel($panel('today'), 'teal', 'clock', $counts['today'], 'Today', $show === 'today'); ?>
                <?php echo stat_panel($panel('upcoming'), 'blue', 'calendar', $counts['upcoming'], 'Upcoming', $show === 'upcoming'); ?>
                <?php echo stat_panel($panel('overdue'), 'red', 'alert', $counts['overdue'], 'Needs marking', $show === 'overdue'); ?>
                <?php echo stat_panel($panel('completed'), 'green', 'check', $counts['completed'], 'Completed', $show === 'completed'); ?>
                <?php echo stat_panel($panel('cancelled'), 'gray', 'x-circle', $counts['cancelled'], 'Cancelled', $show === 'cancelled'); ?>
            </section>

            <section class="card tq-list">
                <div class="tq-list-head">
                    <h2><?php echo $show === '' ? 'All surgeries' : $sections[$show][0]; ?></h2>
                    <?php if ($show !== ''): ?><a class="tq-clear" href="surgery-schedule.php">Show all</a><?php endif; ?>
                    <input type="search" id="tqSearch" class="tq-search" placeholder="Search patient or procedure…" aria-label="Search patient or procedure">
                </div>

                <?php if (!$all): ?>
                    <p class="tq-empty">No surgeries have been booked with you yet. Attending doctors book them from a confined patient's record.</p>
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
                            $start = strtotime($s['scheduled_start']);
                            $started = $start <= $now;
                        ?>
                            <div class="tq-row is-<?php echo $key; ?>" data-surgery-row="<?php echo (int) $s['surgery_id']; ?>" data-search="<?php echo htmlspecialchars(mb_strtolower($s['patient_name'] . ' ' . $s['procedure_name'] . ' ' . $s['requested_by_name'])); ?>">
                                <div class="sg-when"><span><?php echo date('M j', $start); ?></span><b><?php echo date('g:i A', $start); ?></b><small><?php echo (int) $s['duration_minutes'] >= 60 ? round((int) $s['duration_minutes'] / 60, 1) . ' hr' : (int) $s['duration_minutes'] . ' min'; ?></small></div>
                                <div class="tq-main">
                                    <div class="tq-name"><?php echo htmlspecialchars($s['procedure_name']); ?></div>
                                    <div class="tq-meta">
                                        <span><b><?php echo htmlspecialchars($s['patient_name']); ?></b></span>
                                        <span><?php echo $s['discharge_date'] === null ? htmlspecialchars($s['room_location'] ?: 'Confined') : 'Discharged ' . htmlspecialchars(date('M j, Y', strtotime($s['discharge_date']))); ?></span>
                                        <span>Booked by <?php echo htmlspecialchars($s['requested_by_name']); ?></span>
                                    </div>
                                    <?php if (!empty($s['notes'])): ?><div class="sg-note"><?php echo htmlspecialchars($s['notes']); ?></div><?php endif; ?>
                                    <?php if ($key === 'cancelled'): ?>
                                        <div class="sg-note is-cancel">Cancelled: <?php echo htmlspecialchars($s['cancel_reason']); ?> — <?php echo htmlspecialchars($s['cancelled_by_name']); ?>, <?php echo htmlspecialchars(date('M j, Y g:i A', strtotime($s['cancelled_at']))); ?></div>
                                    <?php elseif ($key === 'completed'): ?>
                                        <div class="sg-note">Marked completed <?php echo htmlspecialchars(date('M j, Y g:i A', strtotime($s['completed_at']))); ?></div>
                                    <?php endif; ?>
                                </div>
                                <div class="tq-act">
                                    <?php if (in_array($key, ['today', 'upcoming', 'overdue'], true)): ?>
                                        <?php if ($key === 'overdue'): ?><span class="status-pill status-no-show">Overdue</span><?php endif; ?>
                                        <?php if ($started): ?>
                                            <button type="button" class="btn btn-primary tq-start surgery-complete-btn" data-surgery-id="<?php echo (int) $s['surgery_id']; ?>">Mark completed</button>
                                        <?php endif; ?>
                                        <button type="button" class="btn btn-secondary tq-small surgery-cancel-btn"
                                            data-surgery-id="<?php echo (int) $s['surgery_id']; ?>"
                                            data-surgery-label="<?php echo htmlspecialchars($s['procedure_name'] . ' for ' . $s['patient_name']); ?>">Cancel</button>
                                    <?php elseif ($key === 'completed'): ?>
                                        <span class="status-pill status-completed">Completed</span>
                                    <?php else: ?>
                                        <span class="status-pill status-no-show">Cancelled</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
                <p class="tq-empty" id="tqNoMatch" hidden>Nothing matches your search.</p>
            </section>

            <footer class="page-footer">
                <p>&copy; <?php echo date("Y"); ?> GabayMed Hospital Management System</p>
            </footer>

        </main>
    </div>

    <?php include 'includes/surgery-cancel-modal.php'; ?>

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
    <script src="../assets/js/surgery.js"></script>
</body>

</html>
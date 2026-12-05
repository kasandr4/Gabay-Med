<?php
// staff/dashboard.php
// Home for Pharmacy Staff (staff_type 'inventory').
//
// REDESIGN (2026-10-15, panel revision): the page used to show only the
// counting numbers. It now covers everything this account does:
//   * four clickable panels with icons, same format as the other modules
//     (includes/stat_icons.php):
//       Waiting to dispense  -> Dispense Medicines (prescription-queue.php)
//       Can't release yet    -> Dispense Medicines, only those
//       Counts to do         -> Inventory Count, not started
//       Medicines to restock -> Restock Management
//   * Next to dispense - the 5 oldest waiting (FIFO), each opens in
//     Dispense Medicines
//   * My count assignments - progress, who assigned it, due date
//   * Needs restocking - medicine NAMES only, never stock numbers: these
//     staff count blind (same rule as inventory-count.php and
//     restock-management.php). Same list as the critical-stock pop-up
//     (includes/critical_stock.php)
//   * My purchase requests - Submitted / Approved / Received this month
// Read-only page.

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('inventory');
require_once '../config/db.php';
require_once '../includes/stat_icons.php';
require_once '../includes/critical_stock.php';
require_once '../includes/reference_number.php';
require_once '../includes/count_due_reminder.php'; // due-date reminder card (2026-10-17)

$staffId = (int) $_SESSION['user_id'];
$firstName = $_SESSION['first_name'] ?? 'Staff';
$current_page = 'staff-dashboard';
$h = fn($v) => htmlspecialchars((string) $v);

/** "6 min", "1 h 20 min", "3 days" */
function sd_waited(string $since): string
{
    $m = max(0, intdiv(time() - strtotime($since), 60));
    if ($m < 60) {
        return $m . ' min';
    }
    if ($m < 1440) {
        return intdiv($m, 60) . ' h' . ($m % 60 ? ' ' . ($m % 60) . ' min' : '');
    }
    $d = intdiv($m, 1440);
    return $d . ' day' . ($d === 1 ? '' : 's');
}

// ------------------------------------------------------------------
// Waiting to dispense: one row per prescription (consultation) / discharge
// (confinement) with at least one medicine still pending. Same grouping as
// Dispense Medicines.
// ------------------------------------------------------------------
$waiting = [];
$res = $conn->query(
    "SELECT 'rx' AS kind, c.consultation_id AS gid, c.created_at AS since, a.appointment_id AS vid, a.created_at AS vcreated,
            CONCAT(pat.first_name, ' ', pat.last_name) AS patient, CONCAT('Dr. ', doc.first_name, ' ', doc.last_name) AS doctor,
            SUM(p.medicine_id IS NULL) AS n_cat, SUM(p.medicine_id IS NOT NULL AND im.current_stock <= 0) AS n_out, COUNT(*) AS n
     FROM prescriptions p
     JOIN consultations c ON c.consultation_id = p.consultation_id
     JOIN appointments a ON a.appointment_id = c.appointment_id
     JOIN users pat ON pat.user_id = p.patient_id
     JOIN users doc ON doc.user_id = p.doctor_id
     LEFT JOIN inventory_medicines im ON im.medicine_id = p.medicine_id
     WHERE p.status = 'pending'
     GROUP BY c.consultation_id
     UNION ALL
     SELECT 'cf', cf.confinement_id, COALESCE(MIN(cdm.created_at), cf.discharge_date, cf.created_at), cf.confinement_id, cf.created_at,
            CONCAT(pat.first_name, ' ', pat.last_name), CONCAT('Dr. ', doc.first_name, ' ', doc.last_name),
            SUM(cdm.medicine_id IS NULL), SUM(cdm.medicine_id IS NOT NULL AND im.current_stock <= 0), COUNT(*)
     FROM confinement_discharge_medications cdm
     JOIN confinements cf ON cf.confinement_id = cdm.confinement_id
     JOIN users pat ON pat.user_id = cf.patient_id
     JOIN users doc ON doc.user_id = cf.attending_doctor_id
     LEFT JOIN inventory_medicines im ON im.medicine_id = cdm.medicine_id
     WHERE cdm.status = 'pending'
     GROUP BY cf.confinement_id
     ORDER BY since ASC"
);
foreach ($res ? $res->fetch_all(MYSQLI_ASSOC) : [] as $r) {
    $r['ref'] = $r['kind'] === 'rx'
        ? format_appointment_reference((int) $r['vid'], $r['vcreated'])
        : format_confinement_reference((int) $r['vid'], $r['vcreated']);
    $r['key'] = ($r['kind'] === 'rx' ? 'rx-' : 'cf-') . $r['gid'];
    $waiting[] = $r;
}
$blocked = count(array_filter($waiting, fn($w) => (int) $w['n_cat'] + (int) $w['n_out'] > 0));
$res = $conn->query("SELECT COUNT(*) FROM medicine_exit_log WHERE scanned_at >= CURDATE()");
$releasedToday = $res ? (int) $res->fetch_row()[0] : 0;

// ------------------------------------------------------------------
// My count assignments (active: not started + submitted).
// ------------------------------------------------------------------
$stmt = $conn->prepare(
    "SELECT icb.batch_id, icb.batch_number, icb.status, icb.assigned_at, icb.due_date, icb.submitted_at,
            CONCAT(pu.first_name, ' ', pu.last_name) AS assigned_by_name,
            COUNT(ici.item_id) AS total_items,
            SUM(CASE WHEN ici.staff_count IS NOT NULL THEN 1 ELSE 0 END) AS counted_items
     FROM inventory_count_batches icb
     JOIN users pu ON pu.user_id = icb.assigned_by
     LEFT JOIN inventory_count_items ici ON ici.batch_id = icb.batch_id
     WHERE icb.assigned_to = ? AND icb.status IN ('pending', 'submitted')
     GROUP BY icb.batch_id
     ORDER BY (icb.status = 'pending') DESC, icb.due_date IS NULL, icb.due_date ASC, icb.assigned_at DESC"
);
$stmt->bind_param('i', $staffId);
$stmt->execute();
$batches = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
$toCount = array_values(array_filter($batches, fn($b) => $b['status'] === 'pending'));
$nextDue = null;
foreach ($toCount as $b) {
    if ($b['due_date'] && ($nextDue === null || $b['due_date'] < $nextDue)) {
        $nextDue = $b['due_date'];
    }
}

// ------------------------------------------------------------------
// Needs restocking - names and "out of stock / running low" only.
// ------------------------------------------------------------------
try {
    $critical = get_critical_medicines($conn);
} catch (Throwable $e) {
    $critical = [];
}
$outOfStock = count(array_filter($critical, fn($c) => $c['current_stock'] <= 0));

// ------------------------------------------------------------------
// My purchase requests.
// ------------------------------------------------------------------
$pr = ['submitted' => 0, 'approved' => 0, 'received' => 0];
$stmt = $conn->prepare(
    "SELECT SUM(status = 'open') AS submitted,
            SUM(status = 'approved' AND received_at IS NULL) AS approved,
            SUM(received_at IS NOT NULL AND received_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')) AS received
     FROM purchase_requests WHERE requested_by = ?"
);
$stmt->bind_param('i', $staffId);
$stmt->execute();
$pr = array_map('intval', $stmt->get_result()->fetch_assoc() ?: $pr);
$stmt->close();

/** One panel: the shared stat_panel() look, plus a small second line. */
$panel = function (string $href, string $tone, string $icon, $value, string $label, string $sub) use ($h): string {
    return '<a href="' . $h($href) . '" class="stat-card stat-' . $tone . ' stat-card-link stat-link">'
        . '<div class="stat-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . (STAT_ICONS[$icon] ?? '') . '</svg></div>'
        . '<div class="stat-info"><span class="stat-value">' . $h($value) . '</span><span class="stat-label">' . $h($label) . '</span>'
        . ($sub !== '' ? '<span class="sd-sub">' . $h($sub) . '</span>' : '') . '</div></a>';
};
$due = fn(?string $d) => $d ? (date('Y-m-d', strtotime($d)) === date('Y-m-d') ? 'today' : date('D, M j', strtotime($d))) : null;
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Home - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/inspector.css">
    <link rel="stylesheet" href="../assets/css/staff-dashboard.css?v=<?= @filemtime(__DIR__ . '/../assets/css/staff-dashboard.css') ?>">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header sd-welcome-header">
                <div>
                    <p class="sd-eyebrow">Pharmacy Staff</p>
                    <h1>Hello, <?= $h($firstName) ?>!</h1>
                    <p class="page-subtitle"><?= $h(date('l, F j')) ?> — here's what needs you today.</p>
                </div>
            </header>

            <?php
            // Count due-date reminder (2026-10-17): always on Home while a count
            // is due within 2 days or overdue - the pop-up shows once per
            // sign-in, this stays until the count is submitted.
            try {
                $dueSoon = count_due_soon($conn, $staffId);
            } catch (Throwable $e) {
                $dueSoon = [];
            }
            if ($dueSoon):
                $dueLate = count(array_filter($dueSoon, fn($r) => $r['days'] < 0)); ?>
                <section class="sd-due-card<?= $dueLate ? ' is-late' : '' ?>" role="status">
                    <span class="sd-due-icon" aria-hidden="true">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="3" y="4" width="18" height="18" rx="2"></rect>
                            <line x1="16" y1="2" x2="16" y2="6"></line>
                            <line x1="8" y1="2" x2="8" y2="6"></line>
                            <line x1="3" y1="10" x2="21" y2="10"></line>
                        </svg>
                    </span>
                    <div class="sd-due-body">
                        <strong><?= $dueLate ? 'Reminder: ' . ($dueLate === 1 ? 'a count is overdue' : $dueLate . ' counts are overdue') : 'Reminder: ' . (count($dueSoon) === 1 ? 'a count is due soon' : count($dueSoon) . ' counts are due soon') ?></strong>
                        <ul>
                            <?php foreach ($dueSoon as $r): ?>
                                <li>
                                    <b><?= $h($r['batch_number']) ?></b> &middot; <?= (int) $r['counted_items'] ?> / <?= (int) $r['total_items'] ?> counted &middot;
                                    <span class="sd-due-pill sd-due-<?= $r['days'] < 0 ? 'late' : ($r['days'] === 0 ? 'today' : 'soon') ?>"><?= $h(count_due_label($r)) ?></span>
                                    <?= $r['days'] < 0 ? '<span class="sd-due-hint">Ask the pharmacist for a new due date.</span>' : '' ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                    <a class="sd-due-link" href="inventory-count.php">Open Inventory Count &rarr;</a>
                </section>
            <?php endif; ?>

            <section class="stats-grid stats-4i">
                <?= $panel('prescription-queue.php', 'amber', 'clock', count($waiting), 'Waiting to dispense', $waiting ? 'oldest: ' . sd_waited($waiting[0]['since']) : 'all caught up') ?>
                <?= $panel('prescription-queue.php?show=blocked', 'red', 'alert', $blocked, "Can't release yet", $blocked ? 'out of stock / not in catalog' : 'none') ?>
                <?= $panel('inventory-count.php?status=pending', 'blue', 'clipboard', count($toCount), 'Counts to do', $toCount ? count($toCount) . ' not submitted' . ($nextDue ? ' · due ' . $due($nextDue) : '') : 'nothing assigned') ?>
                <?= $panel('restock-management.php', 'teal', 'trending', count($critical), 'Medicines to restock', $outOfStock ? $outOfStock . ' out of stock' : ($critical ? 'running low' : 'stock is fine')) ?>
            </section>

            <div class="sd-cols">
                <div>
                    <section class="card sd-card">
                        <div class="sd-ch">
                            <div>
                                <h2>Next to dispense</h2><small><?= count($waiting) > 5 ? 'Oldest first · ' . (count($waiting) - 5) . ' more waiting · ' : 'Oldest first · ' ?><?= $releasedToday ?> medicine<?= $releasedToday === 1 ? '' : 's' ?> released today</small>
                            </div>
                            <a href="prescription-queue.php">Open Dispense Medicines →</a>
                        </div>
                        <?php if (!$waiting): ?>
                            <div class="sd-empty">Nothing waiting. New prescriptions appear here as soon as the doctor saves them.</div>
                        <?php else: ?>
                            <?php foreach (array_slice($waiting, 0, 5) as $i => $w): ?>
                                <a class="sd-rx" href="prescription-queue.php?rx=<?= $h($w['key']) ?>">
                                    <span class="sd-n"><?= $i + 1 ?></span>
                                    <span><b><?= $h($w['patient']) ?></b><small><?= $h($w['doctor']) ?> · <span class="sd-mono"><?= $h($w['ref']) ?></span></small></span>
                                    <span class="sd-r"><?= $h(sd_waited($w['since'])) ?><br>
                                        <span class="insp-pill <?= $w['kind'] === 'cf' ? 'vio' : 'blue' ?>"><?= $w['kind'] === 'cf' ? 'Discharge' : 'Outpatient' ?></span>
                                        <?php if ((int) $w['n_out']): ?><span class="insp-pill warn"><?= (int) $w['n_out'] ?> out of stock</span><?php endif; ?>
                                        <?php if ((int) $w['n_cat']): ?><span class="insp-pill bad"><?= (int) $w['n_cat'] ?> not in catalog</span><?php endif; ?>
                                    </span>
                                </a>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </section>

                    <section class="card sd-card">
                        <div class="sd-ch">
                            <div>
                                <h2>My purchase requests</h2><small>Sent to the pharmacist from Restock Management</small>
                            </div>
                            <a href="restock-management.php">View all →</a>
                        </div>
                        <div class="sd-prs">
                            <a href="restock-management.php"><b><?= $pr['submitted'] ?></b><span>Submitted — waiting for the pharmacist</span></a>
                            <a href="restock-management.php"><b><?= $pr['approved'] ?></b><span>Approved</span></a>
                            <a href="restock-management.php"><b><?= $pr['received'] ?></b><span>Received this month</span></a>
                        </div>
                    </section>
                </div>

                <div>
                    <section class="card sd-card">
                        <div class="sd-ch">
                            <div>
                                <h2>My count assignments</h2><small>Counts are blind — you only enter what you count</small>
                            </div>
                            <a href="inventory-count.php">Inventory Count →</a>
                        </div>
                        <?php if (!$batches): ?>
                            <div class="sd-empty">No count assigned to you right now. The pharmacist assigns them.</div>
                        <?php endif; ?>
                        <?php foreach ($batches as $b):
                            $total = (int) $b['total_items'];
                            $done = (int) $b['counted_items'];
                            $pct = $total ? round($done / $total * 100) : 0;
                            $late = $b['status'] === 'pending' && $b['due_date'] && $b['due_date'] < date('Y-m-d');
                            $soon = $b['status'] === 'pending' && $b['due_date'] && !$late && strtotime($b['due_date']) <= strtotime('+2 days'); ?>
                            <div class="sd-as">
                                <div class="sd-t1"><b><?= $h($b['batch_number']) ?></b>
                                    <span class="insp-pill <?= $b['status'] === 'pending' ? ($late ? 'bad' : 'gray') : 'ok' ?>"><?= $b['status'] === 'pending' ? ($late ? 'Overdue' : ($done ? 'In progress' : 'Not started')) : 'Submitted' ?></span>
                                </div>
                                <small>Assigned by <?= $h($b['assigned_by_name']) ?> · <?= $h(date('M j', strtotime($b['assigned_at']))) ?>
                                    <?php if ($b['status'] === 'pending' && $b['due_date']): ?> · <span class="<?= $late ? 'sd-late' : ($soon ? 'sd-soon' : '') ?>">due <?= $h($due($b['due_date'])) ?></span><?php endif; ?>
                                    <?php if ($b['status'] === 'submitted'): ?> · waiting for the pharmacist to confirm<?php endif; ?></small>
                                <div class="sd-bar"><i style="width:<?= $pct ?>%"></i></div>
                                <div class="sd-t3"><span><?= $done ?> of <?= $total ?> counted</span>
                                    <?php if ($b['status'] === 'pending'): ?><a href="inventory-count.php?status=pending"><?= $late ? 'Locked — ask for a new due date →' : ($total && $done >= $total ? 'Review &amp; submit →' : ($done ? 'Continue counting →' : 'Start counting →')) ?></a>
                                    <?php elseif ($b['submitted_at']): ?><span>Submitted <?= $h(date('M j', strtotime($b['submitted_at']))) ?></span><?php endif; ?></div>
                            </div>
                        <?php endforeach; ?>
                    </section>

                    <section class="card sd-card">
                        <div class="sd-ch">
                            <div>
                                <h2>Needs restocking</h2><small>Flagged by the reorder rule</small>
                            </div>
                            <a href="restock-management.php">Restock Management →</a>
                        </div>
                        <?php if (!$critical): ?>
                            <div class="sd-empty">No medicine needs restocking right now.</div>
                        <?php else: ?>
                            <?php foreach (array_slice($critical, 0, 5) as $c): ?>
                                <div class="sd-med"><span><?= $h($c['name']) ?></span><span class="insp-pill <?= $c['current_stock'] <= 0 ? 'bad' : 'warn' ?>"><?= $c['current_stock'] <= 0 ? 'Out of stock' : 'Running low' ?></span></div>
                            <?php endforeach; ?>
                            <div class="sd-foot"><span><?= count($critical) > 5 ? 'and ' . (count($critical) - 5) . ' more' : '' ?></span>
                                <a class="btn btn-primary" href="restock-management.php">＋ Make a purchase request</a>
                            </div>
                        <?php endif; ?>
                    </section>
                </div>
            </div>
        </main>
    </div>
    <script src="../assets/js/doctor-dashboard.js"></script>
</body>

</html>
<?php
// patient/dashboard.php
// Implements spec 1.4 — Personal Dashboard ("Home").
// This is the patient's home base after login.
//
// REDESIGN 2026-10-15 (panel revisions): the same clickable panels with
// icons as the staff portals (Upcoming appointments, Medicines to pick up,
// Lab results ready, Missed visits), the next appointment as one card with
// its QR code, and booking / arrive-on-time / hospital contact on the
// right. Styles: assets/css/patient-portal.css.

require_once '../includes/auth_guard.php';
require_role('patient');
require_once '../config/db.php';
require_once '../includes/reference_number.php';
require_once 'includes/portal_ui.php';
require_once '../includes/system_settings.php';
require_once '../includes/hospital_info.php'; // contact details + clinic hours (2026-10-17)
$hosp = hospital_info();

$active_page = 'dashboard';

// --- Fetch this patient's data ---
$user_id = $_SESSION['user_id'];

// Check account status FIRST — per spec, blocked/confined patients see an
// entirely different screen, not this normal dashboard.
$stmt = $conn->prepare("SELECT status, no_show_count FROM users WHERE user_id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$patient_row = $stmt->get_result()->fetch_assoc();
$patient_status = $patient_row['status'];
$no_show_count = (int) $patient_row['no_show_count'];
$stmt->close();

if ($patient_status === 'blocked') {
    header("Location: blocked.php");
    exit;
}
if ($patient_status === 'confined') {
    header("Location: confinement-dashboard.php?blocked=dashboard");
    exit;
}

// ALL upcoming appointments (2026-08-08: not just the soonest one), for the
// account holder AND their children in My Family (2026-10-12), each tagged
// with whose it is.
require_once '../includes/family.php';
$family = family_people($conn, (int) $user_id);
$familyIdsSql = family_ids_sql($family);
$has_family = count($family) > 1;

// "Your appointment changed" (doctor emergency hand-over, 2026-12-12,
// includes/doctor_emergency.php): appointments another doctor took over
// today that are waiting for Keep / Reschedule. Answers go to
// handover-actions.php.
require_once '../includes/csrf.php';
require_once '../includes/doctor_emergency.php';
$changes = de_pending_changes($conn, array_keys($family));
$changeSlots = [];
foreach ($changes as $c) {
    $o = (int) $c['original_doctor_id'];
    if (!isset($changeSlots[$o])) {
        $changeSlots[$o] = de_original_slots($conn, $o);
    }
}
$handover_flash = $_SESSION['handover_flash'] ?? null;
unset($_SESSION['handover_flash']);
$stmt = $conn->prepare("
    SELECT a.appointment_id, a.patient_id, a.status, a.slot_start, a.created_at, a.is_follow_up, d.department_name,
           u.first_name AS doctor_first, u.last_name AS doctor_last
    FROM appointments a
    JOIN departments d ON a.department_id = d.department_id
    JOIN users u ON a.doctor_id = u.user_id
    WHERE a.patient_id IN ($familyIdsSql) AND a.status IN ('pending', 'confirmed')
    ORDER BY a.slot_start ASC
");
$stmt->execute();
$upcoming_appointments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// For the "just booked" banner: the newest one by created_at, not the
// soonest one.
$just_booked_appointment = null;
foreach ($upcoming_appointments as $appt) {
    if ($just_booked_appointment === null || $appt['created_at'] > $just_booked_appointment['created_at']) {
        $just_booked_appointment = $appt;
    }
}

// Upcoming follow-up reminders (2026-08-08) that were never booked as an
// appointment (a booked follow-up already shows as an appointment above -
// 2026-10-15, doctor/follow-up.php).
$stmt = $conn->prepare("
    SELECT f.follow_up_id, f.patient_id, f.followup_date, f.followup_time, f.reason,
           u.first_name AS doctor_first, u.last_name AS doctor_last
    FROM follow_ups f
    JOIN users u ON u.user_id = f.doctor_id
    WHERE f.patient_id IN ($familyIdsSql) AND f.status = 'scheduled' AND f.followup_date >= CURDATE()
      AND f.appointment_id IS NULL
    ORDER BY f.followup_date ASC, f.followup_time ASC
");
$stmt->execute();
$upcoming_followups = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// Panel counts. A "prescription" is one visit's (or one discharge's) group
// of medicines - the same grouping prescriptions.php shows.
$rx_waiting = (int) $conn->query("
    SELECT (SELECT COUNT(DISTINCT consultation_id) FROM prescriptions WHERE patient_id IN ($familyIdsSql) AND status = 'pending')
         + (SELECT COUNT(DISTINCT cdm.confinement_id) FROM confinement_discharge_medications cdm
              JOIN confinements cf ON cf.confinement_id = cdm.confinement_id
             WHERE cf.patient_id IN ($familyIdsSql) AND cdm.status = 'pending')
")->fetch_row()[0];
$lab_ready = (int) $conn->query("
    SELECT COUNT(DISTINCT lab_request_id) FROM lab_orders
    WHERE patient_id IN ($familyIdsSql) AND lab_request_id IS NOT NULL AND status = 'completed'
")->fetch_row()[0];
$lab_waiting = (int) $conn->query("
    SELECT COUNT(DISTINCT lab_request_id) FROM lab_orders
    WHERE patient_id IN ($familyIdsSql) AND lab_request_id IS NOT NULL AND status <> 'completed'
")->fetch_row()[0];

// Appointment policy (2026-10-16): the numbers come from Admin > System
// Settings (No-Show & Cancellation), so what patients read always matches
// what the system actually does (includes/no_show_policy.php,
// includes/cancellation_policy.php).
$strike_limit = get_setting_int($conn, 'no_show_strike_limit', 3);
$grace_minutes = get_setting_int($conn, 'no_show_grace_minutes', 30);
$late_cancel_minutes = get_setting_int($conn, 'late_cancellation_window_minutes', 10);
$strikes_left = max(0, $strike_limit - $no_show_count);

$just_booked = isset($_GET['booked']);
$next = $upcoming_appointments[0] ?? null;
// PhilHealth line of "What to bring" (2026-12-20): by the PhilHealth answer
// of whoever the next appointment is for (the patient or their child).
require_once '../includes/philhealth.php';
$nextBringPh = ph_bring_text(null);
if ($next) {
    $st = $conn->prepare("SELECT philhealth_id, philhealth_membership FROM users WHERE user_id = ?");
    $nid = (int) $next['patient_id'];
    $st->bind_param('i', $nid);
    $st->execute();
    $nextBringPh = ph_bring_text(ph_membership($st->get_result()->fetch_assoc() ?: []));
    $st->close();
}
$later = array_slice($upcoming_appointments, 1);
$whose = function (int $pid) use ($family, $has_family): string {
    return $has_family ? family_person_tag($family, $pid) : '';
};
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Home - GabayMed</title>
    <?php require_once '../includes/asset_helpers.php'; ?>
    <link rel="stylesheet" href="<?= htmlspecialchars(asset_url('../assets/css/dashboard.css')) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(asset_url('../assets/css/family.css')) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(asset_url('../assets/css/patient-portal.css')) ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars(asset_url('../assets/css/emergency-handover.css')) ?>">
    <script src="../assets/js/qrcode.min.js"></script>
</head>

<body>

    <div class="app-layout">

        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content pp-page">

            <div class="pp-head">
                <div class="page-header">
                    <div class="pp-eyebrow">Patient</div>
                    <h1 class="page-title">Welcome, <?= htmlspecialchars($_SESSION['first_name']) ?></h1>
                    <p class="page-subtitle">Here's an overview of your care<?= $has_family ? ' and your family\'s' : '' ?>.</p>
                </div>
                <div class="pp-date"><?= date('l, F j, Y') ?></div>
            </div>

            <?php if ($just_booked && $just_booked_appointment): $jb = $just_booked_appointment; ?>
                <div class="pp-banner">
                    <?= pp_icon('check', 18) ?>
                    <div>
                        <?= ($has_family && (int) $jb['patient_id'] !== (int) $user_id) ? htmlspecialchars($family[(int) $jb['patient_id']]['first_name'] ?? '') . "'s appointment is booked." : 'Your appointment is booked.' ?>
                        Reference number <strong><?= htmlspecialchars(format_appointment_reference($jb['appointment_id'], $jb['created_at'])) ?></strong> — please keep it for your records.
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($handover_flash): ?>
                <div class="pp-banner <?= $handover_flash['type'] === 'error' ? 'is-amber' : '' ?>" role="status">
                    <?= pp_icon($handover_flash['type'] === 'error' ? 'alert' : 'check', 18) ?>
                    <div><?= htmlspecialchars($handover_flash['message']) ?></div>
                </div>
            <?php endif; ?>

            <?php foreach ($changes as $i => $c):
                $oldDr = 'Dr. ' . $c['o_first'] . ' ' . $c['o_last'];
                $newDr = 'Dr. ' . $c['n_first'] . ' ' . $c['n_last'];
                $newTs = strtotime($c['slot_start']);
                $moved = $c['old_slot_start'] !== $c['new_slot_start'];
                $who = ($has_family && (int) $c['patient_id'] !== (int) $user_id) ? $c['p_first'] . "'s appointment" : 'Your appointment';
                $slotsFor = $changeSlots[(int) $c['original_doctor_id']] ?? [];
            ?>
                <section class="de-change" <?= $i === 0 ? 'id="changed"' : '' ?> aria-labelledby="deChange<?= (int) $c['handover_id'] ?>">
                    <h3 id="deChange<?= (int) $c['handover_id'] ?>"><?= htmlspecialchars($who) ?> changed</h3>
                    <p class="de-when">
                        <?= htmlspecialchars($oldDr) ?> can't see patients today due to an emergency.<br>
                        <s><?= htmlspecialchars($oldDr) ?></s> &rarr; <strong><?= htmlspecialchars($newDr) ?></strong> (<?= htmlspecialchars($c['department_name']) ?>)
                        · <?= date('l, M j', $newTs) ?>,
                        <?php if ($moved): ?><s><?= date('g:i A', strtotime($c['old_slot_start'])) ?></s> &rarr; <strong><?= date('g:i A', $newTs) ?></strong><?php else: ?><?= date('g:i A', $newTs) ?> (same time)<?php endif; ?>
                    </p>
                    <div class="de-acts">
                        <form method="post" action="handover-actions.php">
                            <?= csrf_field() ?>
                            <input type="hidden" name="handover_id" value="<?= (int) $c['handover_id'] ?>">
                            <input type="hidden" name="action" value="keep">
                            <button type="submit" class="pp-btn is-primary">Keep with <?= htmlspecialchars('Dr. ' . $c['n_last']) ?></button>
                        </form>
                        <?php if ($c['checked_in_at'] === null): ?>
                            <details class="de-resched">
                                <summary class="pp-btn">Reschedule with <?= htmlspecialchars('Dr. ' . $c['o_last']) ?></summary>
                                <?php if (!$slotsFor): ?>
                                    <p class="de-foot"><?= htmlspecialchars($oldDr) ?> has no open times in the next few weeks. Keep the appointment, or call the front desk.</p>
                                <?php else: ?>
                                    <form method="post" action="handover-actions.php" class="de-slots">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="handover_id" value="<?= (int) $c['handover_id'] ?>">
                                        <input type="hidden" name="action" value="reschedule">
                                        <?php foreach ($slotsFor as $day): ?>
                                            <fieldset>
                                                <legend class="de-day"><?= htmlspecialchars($day['label']) ?></legend>
                                                <div class="de-times">
                                                    <?php foreach ($day['slots'] as $sl): ?>
                                                        <label><input type="radio" name="slot" value="<?= htmlspecialchars($sl['value']) ?>" required> <?= htmlspecialchars($sl['label']) ?></label>
                                                    <?php endforeach; ?>
                                                </div>
                                            </fieldset>
                                        <?php endforeach; ?>
                                        <div class="de-acts"><button type="submit" class="pp-btn is-primary">Move to this time</button></div>
                                    </form>
                                <?php endif; ?>
                            </details>
                        <?php endif; ?>
                    </div>
                    <p class="de-foot">
                        <?= $c['checked_in_at'] !== null
                            ? 'You are already checked in, so you keep your place in line. Please ask the front desk if you want to see ' . htmlspecialchars('Dr. ' . $c['o_last']) . ' another day.'
                            : 'If you do nothing, ' . htmlspecialchars('Dr. ' . $c['n_last']) . ' sees you. Your reference number stays the same.' ?>
                    </p>
                </section>
            <?php endforeach; ?>

            <div class="pp-stats">
                <?= stat_panel('#upcoming', 'teal', 'calendar', count($upcoming_appointments), count($upcoming_appointments) === 1 ? 'Upcoming appointment' : 'Upcoming appointments') ?>
                <?= stat_panel('prescriptions.php?show=pending', 'amber', 'pill', $rx_waiting, 'Medicines to pick up') ?>
                <?= stat_panel('lab-orders.php?show=' . ($lab_ready > 0 ? 'ready' : 'waiting'), $lab_ready > 0 ? 'green' : 'blue', 'flask', $lab_ready > 0 ? $lab_ready : $lab_waiting, $lab_ready > 0 ? 'Lab results ready' : 'Lab tests in progress') ?>
                <?= stat_panel('appointment-history.php?show=no_show', $strikes_left <= 1 && $no_show_count > 0 ? 'red' : ($no_show_count > 0 ? 'amber' : 'gray'), 'user-x', $no_show_count . ' of ' . $strike_limit, 'Missed visits', false, $strikes_left <= 1 && $no_show_count > 0 ? 'is-red' : '') ?>
            </div>

            <?php if ($no_show_count > 0): ?>
                <div class="pp-banner is-amber">
                    <?= pp_icon('alert', 18) ?>
                    <div><strong><?= $no_show_count ?> of <?= $strike_limit ?> missed visits.</strong> <?= $strikes_left <= 1 ? 'One more missed visit may block your account.' : 'At ' . $strike_limit . ' missed visits your account is blocked for a while.' ?> If you can't come, cancel ahead from the appointment's details.</div>
                </div>
            <?php endif; ?>

            <div class="pp-grid">
                <div class="pp-col">

                    <section class="pp-card" id="upcoming">
                        <div class="pp-card-h">
                            <h2><?= $next ? 'Next appointment' : 'Upcoming appointments' ?></h2>
                            <a href="appointment-history.php">Past visits</a>
                        </div>

                        <?php if ($next):
                            $ref = format_appointment_reference($next['appointment_id'], $next['created_at']);
                            $ts = strtotime($next['slot_start']);
                        ?>
                            <div class="pp-next">
                                <div class="pp-next-main">
                                    <div class="pp-next-when">
                                        <?= pp_dateblk($ts) ?>
                                        <div>
                                            <div class="pp-next-rel"><?= htmlspecialchars(pp_relative_day($ts)) ?></div>
                                            <div class="pp-next-time"><?= date('l, g:i A', $ts) ?></div>
                                        </div>
                                    </div>
                                    <dl class="pp-kv">
                                        <?php if ($has_family): ?><dt>Patient</dt>
                                            <dd><?= $whose((int) $next['patient_id']) ?></dd><?php endif; ?>
                                        <dt>Department</dt>
                                        <dd><?= htmlspecialchars($next['department_name']) ?><?php if (!empty($next['is_follow_up'])): ?> <span class="pp-tag is-blue">Follow-up</span><?php endif; ?></dd>
                                        <dt>Doctor</dt>
                                        <dd>Dr. <?= htmlspecialchars(trim($next['doctor_first'] . ' ' . $next['doctor_last'])) ?></dd>
                                        <dt>Reference</dt>
                                        <dd class="pp-ref"><?= htmlspecialchars($ref) ?></dd>
                                        <dt>Status</dt>
                                        <dd><span class="pp-pill <?= $next['status'] === 'confirmed' ? 'is-green' : 'is-amber' ?>"><?= ucfirst(htmlspecialchars($next['status'])) ?></span></dd>
                                    </dl>
                                    <div style="margin-top:14px;">
                                        <a class="pp-btn" href="appointment-detail.php?appointment_id=<?= (int) $next['appointment_id'] ?>">View details <?= pp_icon('chevron', 14) ?></a>
                                    </div>
                                </div>
                                <div class="pp-qr">
                                    <div id="qr-next"></div>
                                    <small>Show this at the front desk to be admitted</small>
                                </div>
                            </div>
                            <script>
                                // The QR is drawn on a canvas, which can't read var(): pass the real colours.
                                var tokens = getComputedStyle(document.documentElement);
                                new QRCode(document.getElementById("qr-next"), {
                                    text: <?= json_encode($ref) ?>,
                                    width: 110,
                                    height: 110,
                                    colorDark: tokens.getPropertyValue("--gm-dark-800").trim() || "black",
                                    colorLight: tokens.getPropertyValue("--gm-white").trim() || "white",
                                    correctLevel: QRCode.CorrectLevel.M
                                });
                            </script>
                            <div class="pp-bring">
                                <b>What to bring</b>
                                <span>Valid ID</span>
                                <span><?= htmlspecialchars($nextBringPh) ?></span>
                                <span>Previous records or referral, if any</span>
                                <span>Arrive 15 minutes early</span>
                            </div>
                        <?php else: ?>
                            <div class="pp-empty">
                                <div class="pp-empty-ic"><?= pp_icon('calendar', 24) ?></div>
                                <h3>No upcoming appointments</h3>
                                <p>Book a visit and we'll match <?= $has_family ? 'you (or your child)' : 'you' ?> to the right department and doctor.</p>
                                <a href="book-appointment.php" class="pp-btn is-primary"><?= pp_icon('plus', 14) ?> Book an appointment</a>
                            </div>
                        <?php endif; ?>
                    </section>

                    <?php if ($later): ?>
                        <section class="pp-card">
                            <div class="pp-card-h">
                                <h2>Also coming up</h2>
                            </div>
                            <?php foreach ($later as $appt): $ts = strtotime($appt['slot_start']); ?>
                                <a class="pp-mini" href="appointment-detail.php?appointment_id=<?= (int) $appt['appointment_id'] ?>">
                                    <?= pp_dateblk($ts, false) ?>
                                    <div class="pp-main">
                                        <div class="pp-title"><?= htmlspecialchars($appt['department_name']) ?><?php if (!empty($appt['is_follow_up'])): ?> <span class="pp-tag is-blue">Follow-up</span><?php endif; ?> <?= $whose((int) $appt['patient_id']) ?></div>
                                        <div class="pp-meta"><span><?= date('D, g:i A', $ts) ?></span><span>Dr. <?= htmlspecialchars($appt['doctor_last']) ?></span><span class="pp-ref"><?= htmlspecialchars(format_appointment_reference($appt['appointment_id'], $appt['created_at'])) ?></span></div>
                                    </div>
                                    <span class="pp-pill is-sm <?= $appt['status'] === 'confirmed' ? 'is-green' : 'is-amber' ?>"><?= ucfirst(htmlspecialchars($appt['status'])) ?></span>
                                    <span class="pp-chev"><?= pp_icon('chevron', 16) ?></span>
                                </a>
                            <?php endforeach; ?>
                        </section>
                    <?php endif; ?>

                    <?php if ($upcoming_followups): ?>
                        <section class="pp-card">
                            <div class="pp-card-h">
                                <h2>Follow-up reminders</h2>
                            </div>
                            <?php foreach ($upcoming_followups as $fu): ?>
                                <div class="pp-mini">
                                    <?= pp_dateblk($fu['followup_date'], false) ?>
                                    <div class="pp-main">
                                        <div class="pp-title">Follow-up with Dr. <?= htmlspecialchars(trim($fu['doctor_first'] . ' ' . $fu['doctor_last'])) ?> <?= $whose((int) $fu['patient_id']) ?></div>
                                        <div class="pp-meta"><span><?= date('D, M j', strtotime($fu['followup_date'])) ?><?= $fu['followup_time'] ? ' · ' . date('g:i A', strtotime($fu['followup_time'])) : '' ?></span><?php if ($fu['reason'] !== ''): ?><span><?= htmlspecialchars($fu['reason']) ?></span><?php endif; ?></div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <p class="pp-foot-note" style="margin-top:12px;"><?= pp_icon('info', 14) ?> A reminder from your doctor, not a booked time. Come within clinic hours (<?= htmlspecialchars($hosp['hours_short']) ?>) on that day.</p>
                        </section>
                    <?php endif; ?>
                </div>

                <div class="pp-col">
                    <section class="pp-card">
                        <div class="pp-card-h">
                            <h2>Book an appointment</h2>
                        </div>
                        <div class="pp-book">
                            <a href="book-appointment.php" class="is-main">
                                <span class="pp-book-ic"><?= pp_icon('calendar', 18) ?></span>
                                <span><b>Book appointment</b><small>Pick a date — we match the doctor</small></span>
                            </a>
                            <?php foreach ($family as $fid => $fp): if ($fp['is_self']) continue; ?>
                                <a href="book-appointment.php?for=<?= (int) $fid ?>">
                                    <span class="pp-book-ic"><?= pp_icon('users', 18) ?></span>
                                    <span><b>Book for <?= htmlspecialchars($fp['first_name']) ?></b><small>Pediatrics</small></span>
                                </a>
                            <?php endforeach; ?>
                            <?php if (!$has_family): ?>
                                <a href="family.php?add=1">
                                    <span class="pp-book-ic"><?= pp_icon('users', 18) ?></span>
                                    <span><b>Booking for a child?</b><small>Add them in My Family first</small></span>
                                </a>
                            <?php endif; ?>
                        </div>
                    </section>

                    <div class="pp-policy">
                        <?= pp_icon('clock', 18) ?>
                        <div><strong>Please arrive on time.</strong> If you're not admitted at the front desk within <mark class="pp-hl"><?= $grace_minutes ?> minutes</mark> after your appointment starts, it's marked a missed visit. <mark class="pp-hl"><?= $strike_limit ?> missed visits</mark> temporarily block your account. Can't come? Cancel at least <mark class="pp-hl"><?= $late_cancel_minutes ?> minutes before</mark>.</div>
                    </div>

                    <section class="pp-card">
                        <div class="pp-card-h">
                            <h2>Hospital contact</h2>
                        </div>
                        <div class="pp-contact">
                            <div><?= pp_icon('pin', 16) ?><span><?= htmlspecialchars($hosp['address']) ?></span></div>
                            <div><?= pp_icon('phone', 16) ?><a href="tel:<?= htmlspecialchars(hospital_tel($hosp['phone'])) ?>"><?= htmlspecialchars($hosp['phone']) ?></a> &middot; <a href="tel:<?= htmlspecialchars(hospital_tel($hosp['mobile'])) ?>"><?= htmlspecialchars($hosp['mobile']) ?></a></div>
                            <div><?= pp_icon('mail', 16) ?><a href="mailto:<?= htmlspecialchars($hosp['email']) ?>"><?= htmlspecialchars($hosp['email']) ?></a></div>
                            <div><?= pp_icon('clock', 16) ?><span>Clinic hours: <?= htmlspecialchars($hosp['hours']) ?></span></div>
                            <p>For emergencies, go directly to the Emergency Room or call the number above — don't wait for an appointment.</p>
                        </div>
                    </section>
                </div>
            </div>

        </main>

    </div>

</body>

</html>
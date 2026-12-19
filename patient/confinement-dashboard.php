<?php
// patient/confinement-dashboard.php
// Implements spec 1.8 — Confinement Dashboard.
//
// Entirely replaces the normal dashboard while status = confined.
// REDESIGN 2026-10-15 (panel revisions): the current stay as one header
// card (since, day of stay, attending doctor, room) with the progress notes
// as a timeline; past stays as cards with their take-home medicines; and
// the lab tests ordered during each stay.
//
// Strictly read-only. No "Schedule Follow-Up" action here — that's
// doctor-initiated only (spec 2.5); the patient just sees the result
// land under Follow-Up Appointments (1.9) once that exists.

require_once '../includes/auth_guard.php';
require_role('patient');
require_once '../config/db.php';

$active_page = 'confinement';
$patient_id = $_SESSION['user_id'];

// Family members (2026-10-12): the parent can also see a child's
// confinement (?person=ID). One person at a time on this page.
require_once '../includes/family.php';
$family = family_people($conn, (int) $patient_id);
$person = family_selected_person($family);
if ($person > 0) {
    $patient_id = $person;
}
$viewing_child = !empty($family[(int) $patient_id]) && !$family[(int) $patient_id]['is_self'];

// Re-check status — but instead of redirecting away when not confined,
// show a graceful "not currently confined" message, since this page is
// now always reachable from the sidebar (not just via auto-redirect).
$stmt = $conn->prepare("SELECT status FROM users WHERE user_id = ?");
$stmt->bind_param("i", $patient_id);
$stmt->execute();
$status = $stmt->get_result()->fetch_assoc()['status'];
$stmt->close();

$currently_confined = ($status === 'confined');

// If not currently confined, check for any PAST confinement records to
// show instead of a totally empty page (spec keeps past confinements
// out of the active banner, but doesn't forbid showing them in their
// own history view — this nav entry is a reasonable place for that).
$past_confinements = [];
$discharge_medications_by_confinement = []; // confinement_id => [ {name, quantity, instructions, status}, ... ]
if (!$currently_confined) {
    $stmt = $conn->prepare("
        SELECT c.confinement_id, c.date_confined, c.discharge_status, c.discharge_date, c.room_location,
               doc.first_name AS doctor_first, doc.last_name AS doctor_last
        FROM confinements c
        JOIN users doc ON c.attending_doctor_id = doc.user_id
        WHERE c.patient_id = ? AND c.discharge_status IS NOT NULL
        ORDER BY c.date_confined DESC
    ");
    $stmt->bind_param("i", $patient_id);
    $stmt->execute();
    $past_confinements = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // Itemized "Medications to Continue" for each past confinement (see
    // 023_confinement_discharge_medications.sql) - fetched in one query
    // for all of them and grouped in PHP, same idea as
    // staff/dispense-stock.php's $prescriptionGroups grouping.
    if (!empty($past_confinements)) {
        $confinementIds = array_column($past_confinements, 'confinement_id');
        $placeholders = implode(',', array_fill(0, count($confinementIds), '?'));
        $types = str_repeat('i', count($confinementIds));
        $stmt = $conn->prepare(
            "SELECT confinement_id, medicine_name, quantity, instructions, status
             FROM confinement_discharge_medications
             WHERE confinement_id IN ($placeholders)
             ORDER BY discharge_medication_id ASC"
        );
        $stmt->bind_param($types, ...$confinementIds);
        $stmt->execute();
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $medRow) {
            $discharge_medications_by_confinement[(int) $medRow['confinement_id']][] = $medRow;
        }
        $stmt->close();
    }
}

// Spec edge case: show only the CURRENT ongoing confinement (discharge_status IS NULL).
// Past confinements belong in their own list below, not cluttering this banner.
$confinement = null;
$progress_notes = [];

if ($currently_confined) {
    $stmt = $conn->prepare("
        SELECT c.confinement_id, c.date_confined, c.room_location, c.discharge_status, c.discharge_date,
               doc.first_name AS doctor_first, doc.last_name AS doctor_last
        FROM confinements c
        JOIN users doc ON c.attending_doctor_id = doc.user_id
        WHERE c.patient_id = ? AND c.discharge_status IS NULL
        ORDER BY c.date_confined DESC LIMIT 1
    ");
    $stmt->bind_param("i", $patient_id);
    $stmt->execute();
    $confinement = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // Pull progress notes for this confinement, most recent first.
    // NOTE: doctor-side "Add Progress Note" (confinement-note-process.php)
    // writes into `confinement_notes` (note, created_at) — NOT the older
    // `progress_notes` table (note_date, note_text). We read from
    // `confinement_notes` here so notes doctors actually add show up.
    // `created_at` is aliased to `note_date` so the display code below
    // doesn't need to change.
    if ($confinement) {
        $stmt = $conn->prepare("
            SELECT cn.created_at AS note_date, cn.note AS note_text,
                   doc.first_name AS doctor_first, doc.last_name AS doctor_last
            FROM confinement_notes cn
            JOIN users doc ON cn.doctor_id = doc.user_id
            WHERE cn.confinement_id = ?
            ORDER BY cn.created_at DESC, cn.note_id DESC
        ");
        $stmt->bind_param("i", $confinement['confinement_id']);
        $stmt->execute();
        $progress_notes = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
    }
}

// Surgeries of the current stay (2026-12-08 workflow, includes/surgery.php):
// only the procedure, the date and the status in plain words
// (SURGERY_PATIENT_STATUS_LABELS) - never the anesthesia evaluation, the
// reasons or the doctors' notes. A request the surgeon hasn't accepted yet
// shows as "Surgery requested" with no date.
$stay_surgeries = [];
if ($currently_confined && $confinement) {
    require_once '../includes/surgery.php';
    $stmt = $conn->prepare(
        "SELECT s.procedure_name, s.scheduled_start, s.status,
                CONCAT('Dr. ', sg.first_name, ' ', sg.last_name) AS surgeon_name
         FROM surgery_schedules s JOIN users sg ON sg.user_id = s.surgeon_id
         WHERE s.confinement_id = ?
         ORDER BY s.created_at DESC, s.surgery_id DESC"
    );
    $stmt->bind_param("i", $confinement['confinement_id']);
    $stmt->execute();
    $stay_surgeries = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
}
$surgery_pill = ['requested' => 'is-amber', 'scheduled' => 'is-blue', 'cleared' => 'is-green', 'on_hold' => 'is-red', 'declined' => 'is-red', 'completed' => 'is-green', 'cancelled' => ''];

// Per spec: maps a discharge_status to patient-facing text.
// "Deceased" is NEVER rendered to the patient's own session — this function
// simply won't be called with that value in a live patient session, since
// the only way to reach THIS page is status='confined' (an active session),
// and a deceased patient's status would have moved on from 'confined'.
// Documented here as the recognized edge case per spec, not specially handled.
function get_discharge_label($discharge_status)
{
    switch ($discharge_status) {
        case 'recovered':
            return 'Discharged — Recovered';
        case 'transferred':
            return 'Discharged — Transferred';
        case 'dama':
            return 'Discharged Against Medical Advice (DAMA)';
        default:
            return 'Discharged';
    }
}

// Badge color for a past confinement card (2026-09-22 redesign - see
// assets/css/confinement.css's .confinement-history-badge). Same "never
// called with 'deceased' in a live patient session" note as
// get_discharge_label() above applies here too.
function get_discharge_status_colors($discharge_status)
{
    switch ($discharge_status) {
        case 'recovered':
            return ['bg' => 'var(--gm-green-50)', 'fg' => 'var(--gm-green-700)'];
        case 'transferred':
            return ['bg' => 'var(--gm-blue-50)', 'fg' => 'var(--gm-blue-700)'];
        case 'dama':
            return ['bg' => 'var(--gm-amber-50)', 'fg' => 'var(--gm-amber-700)'];
        default:
            return ['bg' => 'var(--gm-n-75)', 'fg' => 'var(--gm-n-700)'];
    }
}

// A confinement's length in whole days, for the small label next to the
// date range on each history card ("Same day", "9 days"). Returns null
// if either date is missing so the caller can skip the label entirely
// rather than showing a nonsense value.
function get_confinement_duration_label($date_confined, $discharge_date)
{
    if (empty($date_confined) || empty($discharge_date)) {
        return null;
    }
    $days = (int) round((strtotime($discharge_date) - strtotime($date_confined)) / 86400);
    if ($days <= 0) {
        return 'Same day';
    }
    return $days . ' day' . ($days === 1 ? '' : 's');
}

// Redesign 2026-10-15: shared patient-portal look, and the take-home
// medicines now use the same words as Prescriptions (void = "Not
// Available", not "Void").
require_once '../includes/status_labels.php';
require_once 'includes/portal_ui.php';
$rx_labels = get_rx_status_labels();
$rx_pill = ['pending' => 'is-amber', 'dispensed' => 'is-green', 'out_of_stock' => 'is-red', 'void' => 'is-red'];
$discharge_pill = ['recovered' => 'is-green', 'transferred' => 'is-blue', 'dama' => 'is-amber'];
$who = $viewing_child ? htmlspecialchars($family[(int) $patient_id]['first_name']) : null;
// Lab tests ordered during each stay (2026-10-15): lab_orders.confinement_id
// links a test to its stay, so nothing is guessed by date.
$labs_by_confinement = [];
$stay_ids = array_map('intval', array_column($past_confinements, 'confinement_id'));
if ($confinement) {
    $stay_ids[] = (int) $confinement['confinement_id'];
}
if ($stay_ids) {
    $res = $conn->query("
        SELECT lo.confinement_id, lo.lab_request_id, lo.test_name, lo.status, lo.created_at, lr.request_no, ls.name AS section_name
        FROM lab_orders lo
        LEFT JOIN lab_requests lr ON lr.lab_request_id = lo.lab_request_id
        LEFT JOIN lab_sections ls ON ls.section_id = lo.section_id
        WHERE lo.confinement_id IN (" . implode(',', $stay_ids) . ")
        ORDER BY lo.created_at ASC, lo.lab_order_id ASC
    ");
    foreach ($res->fetch_all(MYSQLI_ASSOC) as $lr) {
        $labs_by_confinement[(int) $lr['confinement_id']][] = $lr;
    }
}
$lab_labels = get_lab_status_labels();
$lab_pill = ['pending' => 'is-amber', 'accepted' => 'is-blue', 'for_verification' => 'is-vio', 'referred' => 'is-teal', 'completed' => 'is-green'];
$render_lab_lines = function (array $labs) use ($lab_labels, $lab_pill): string {
    $h = '';
    foreach ($labs as $t) {
        $sub = array_filter([$t['request_no'], $t['section_name'], 'Ordered ' . date('M j, Y', strtotime($t['created_at']))]);
        $h .= '<div class="pp-line"><span class="pp-line-ic">' . pp_icon('flask', 15) . '</span>'
            . '<div class="pp-line-main"><b>' . htmlspecialchars($t['test_name']) . '</b><small>' . htmlspecialchars(implode(' · ', $sub)) . '</small></div>'
            . '<span class="pp-pill is-sm ' . ($lab_pill[$t['status']] ?? '') . '">' . htmlspecialchars($lab_labels[$t['status']] ?? ucfirst($t['status'])) . '</span></div>';
    }
    return $h;
};
// One "View results" per lab request that has a released test; tests from
// before LR numbers existed have no results page, so they open Laboratory.
$render_lab_buttons = function (array $labs) use ($viewing_child, $patient_id): string {
    $h = '';
    $done = [];
    $legacy = false;
    foreach ($labs as $t) {
        if ($t['status'] !== 'completed') continue;
        if ($t['lab_request_id'] === null) {
            $legacy = true;
            continue;
        }
        $done[(int) $t['lab_request_id']] = $t['request_no'];
    }
    foreach ($done as $id => $no) {
        $h .= '<a class="pp-btn is-primary" href="lab-result.php?lab_request_id=' . $id . '">' . pp_icon('file', 14) . ' View results' . (count($done) > 1 ? ' ' . htmlspecialchars((string) $no) : '') . '</a>';
    }
    if ($legacy || !$done) {
        $h .= '<a class="pp-btn" href="lab-orders.php' . ($viewing_child ? '?person=' . (int) $patient_id : '') . '">' . pp_icon('flask', 14) . ' Open Laboratory</a>';
    }
    return $h;
};
$total_days = 0;
$last_discharged = 0;
foreach ($past_confinements as $pc) {
    $last_discharged = max($last_discharged, (int) strtotime($pc['discharge_date'] ?: $pc['date_confined']));
    $total_days += max(1, (int) round((strtotime($pc['discharge_date'] ?: $pc['date_confined']) - strtotime($pc['date_confined'])) / 86400));
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>My Confinement - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/family.css?v=<?= @filemtime(__DIR__ . '/../assets/css/family.css') ?>">
    <link rel="stylesheet" href="../assets/css/patient-portal.css?v=<?= @filemtime(__DIR__ . '/../assets/css/patient-portal.css') ?>">
</head>

<body>
    <div class="app-layout">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content pp-page">

            <div class="page-header">
                <h1 class="page-title"><?= $who ? $who . "'s Confinement" : 'My Confinement' ?></h1>
                <p class="page-subtitle"><?= $currently_confined ? 'Your current hospital stay, your doctor\'s progress notes and lab tests.' : 'Hospital stays, with the medicines to continue at home and the lab tests from each stay.' ?></p>
            </div>

            <?php family_render_person_filter($family, (int) $patient_id, [], false); ?>

            <?php
            $blocked_labels = ['dashboard' => 'Home', 'book-appointment' => 'Book Appointment'];
            $blocked_from = $_GET['blocked'] ?? '';
            if (isset($blocked_labels[$blocked_from])):
            ?>
                <div class="pp-banner is-amber"><?= pp_icon('info', 18) ?><div><?= htmlspecialchars($blocked_labels[$blocked_from]) ?> isn't available while you're confined, so you were brought here instead.</div>
                </div>
            <?php endif; ?>

            <?php if ($currently_confined && $confinement):
                $since = strtotime($confinement['date_confined']);
                $day_n = max(1, (int) floor((strtotime(date('Y-m-d')) - strtotime(date('Y-m-d', $since))) / 86400) + 1);
            ?>
                <section class="pp-stay">
                    <div>
                        <div class="pp-stay-k">Currently confined</div>
                        <h2>Day <?= $day_n ?> of <?= $who ? $who . "'s" : 'your' ?> stay</h2>
                        <p>Admitted <?= date('l, F j, Y', $since) ?>.<?= $who ? '' : ' Home and Book Appointment are paused until you\'re discharged.' ?></p>
                    </div>
                    <div class="pp-stay-facts">
                        <div class="pp-stay-fact"><small>Attending doctor</small><b>Dr. <?= htmlspecialchars($confinement['doctor_first'] . ' ' . $confinement['doctor_last']) ?></b></div>
                        <div class="pp-stay-fact"><small>Room / bed</small><b><?= !empty($confinement['room_location']) ? htmlspecialchars($confinement['room_location']) : 'Not set yet' ?></b></div>
                        <div class="pp-stay-fact"><small>Progress notes</small><b><?= count($progress_notes) ?></b></div>
                    </div>
                </section>

                <section class="pp-card">
                    <div class="pp-card-h">
                        <h2>Progress notes</h2><span class="pp-count">Newest first</span>
                    </div>
                    <?php if (empty($progress_notes)): ?>
                        <div class="pp-empty">
                            <div class="pp-empty-ic"><?= pp_icon('clipboard', 24) ?></div>
                            <h3>No progress notes yet</h3>
                            <p>Your doctor's notes during the stay will show here.</p>
                        </div>
                    <?php else: ?>
                        <div class="pp-timeline">
                            <?php foreach ($progress_notes as $note): ?>
                                <div class="pp-tl">
                                    <div class="pp-tl-h"><b><?= date('M j, Y', strtotime($note['note_date'])) ?></b><span><?= date('g:i A', strtotime($note['note_date'])) ?></span><span>Dr. <?= htmlspecialchars($note['doctor_first'] . ' ' . $note['doctor_last']) ?></span></div>
                                    <div class="pp-tl-t"><?= htmlspecialchars($note['note_text']) ?></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>

                <?php if ($stay_surgeries): ?>
                    <section class="pp-card">
                        <div class="pp-card-h">
                            <h2>Surgery</h2>
                        </div>
                        <?php foreach ($stay_surgeries as $sg): ?>
                            <div class="pp-line is-surgery"><span class="pp-line-ic"><?= pp_icon('calendar', 15) ?></span>
                                <div class="pp-line-main">
                                    <b><?= htmlspecialchars($sg['procedure_name'] ?: 'Surgery requested') ?></b>
                                    <small><?= htmlspecialchars($sg['scheduled_start'] ? date('l, F j, Y · g:i A', strtotime($sg['scheduled_start'])) . ' · ' . $sg['surgeon_name'] : 'Date to be set by the surgeon') ?></small>
                                </div>
                                <span class="pp-pill is-sm <?= $surgery_pill[$sg['status']] ?? '' ?>"><?= htmlspecialchars(SURGERY_PATIENT_STATUS_LABELS[$sg['status']] ?? ucfirst($sg['status'])) ?></span>
                            </div>
                        <?php endforeach; ?>
                    </section>
                <?php endif; ?>

                <?php $labs = $labs_by_confinement[(int) $confinement['confinement_id']] ?? []; ?>
                <section class="pp-card">
                    <div class="pp-card-h">
                        <h2>Lab tests during this stay</h2><?php if ($labs): ?><div class="pp-actions"><?= $render_lab_buttons($labs) ?></div><?php endif; ?>
                    </div>
                    <?php if ($labs): ?>
                        <?= $render_lab_lines($labs) ?>
                    <?php else: ?>
                        <p class="pp-foot-note" style="margin:0;"><?= pp_icon('info', 14) ?> No laboratory tests ordered during this stay yet.</p>
                    <?php endif; ?>
                </section>

            <?php else: ?>

                <section class="pp-card pp-status-card" style="margin-bottom:20px;">
                    <div class="pp-empty-ic"><?= pp_icon('bed', 24) ?></div>
                    <div>
                        <h2><?= $who ? $who . ' is not confined right now' : "You're not confined right now" ?></h2>
                        <p><?= $past_confinements
                                ? count($past_confinements) . ' past stay' . (count($past_confinements) === 1 ? '' : 's') . ' · ' . $total_days . ' day' . ($total_days === 1 ? '' : 's') . ' in the hospital in total · last discharged ' . date('M j, Y', $last_discharged)
                                : "If you're ever admitted for inpatient care, your room, attending doctor and daily progress notes will show here." ?></p>
                    </div>
                </section>

                <?php if ($past_confinements): ?>
                    <div class="pp-toolbar">
                        <h2>Past stays</h2>
                    </div>
                    <div class="pp-list">
                        <?php foreach ($past_confinements as $past):
                            $duration_label = get_confinement_duration_label($past['date_confined'], $past['discharge_date']);
                            $meds = $discharge_medications_by_confinement[(int) $past['confinement_id']] ?? [];
                        ?>
                            <article class="pp-item">
                                <div class="pp-row">
                                    <?= pp_dateblk($past['date_confined']) ?>
                                    <div class="pp-main">
                                        <div class="pp-title">
                                            <?= date('M j, Y', strtotime($past['date_confined'])) ?><?php if ($past['discharge_date'] && date('Y-m-d', strtotime($past['discharge_date'])) !== date('Y-m-d', strtotime($past['date_confined']))): ?> – <?= date('M j, Y', strtotime($past['discharge_date'])) ?><?php endif; ?>
                                            <?php if ($duration_label !== null): ?><span class="pp-tag"><?= htmlspecialchars($duration_label) ?></span><?php endif; ?>
                                        </div>
                                        <div class="pp-meta">
                                            <span><?= pp_icon('user', 13) ?>Dr. <?= htmlspecialchars($past['doctor_first'] . ' ' . $past['doctor_last']) ?></span>
                                            <?php if (!empty($past['room_location'])): ?><span><?= pp_icon('bed', 13) ?><?= htmlspecialchars($past['room_location']) ?></span><?php endif; ?>
                                        </div>
                                    </div>
                                    <div class="pp-side">
                                        <span class="pp-pill <?= $discharge_pill[$past['discharge_status']] ?? '' ?>"><?= htmlspecialchars(get_discharge_label($past['discharge_status'])) ?></span>
                                    </div>
                                </div>
                                <?php $labs = $labs_by_confinement[(int) $past['confinement_id']] ?? []; ?>
                                <?php if ($meds): ?>
                                    <div class="pp-body">
                                        <div class="pp-subhead"><?= pp_icon('pill', 13) ?> Medicines to continue at home</div>
                                        <?php foreach ($meds as $med): ?>
                                            <div class="pp-line">
                                                <span class="pp-line-ic"><?= pp_icon('pill', 15) ?></span>
                                                <div class="pp-line-main">
                                                    <b><?= htmlspecialchars($med['medicine_name']) ?></b>
                                                    <?php if (!empty($med['instructions'])): ?><small><?= htmlspecialchars($med['instructions']) ?></small><?php endif; ?>
                                                </div>
                                                <?php if (!empty($med['quantity'])): ?><span class="pp-qty"><span class="num"><?= htmlspecialchars($med['quantity']) ?></span><?= is_numeric($med['quantity']) ? ' pcs' : '' ?></span><?php endif; ?>
                                                <span class="pp-pill is-sm <?= $rx_pill[$med['status']] ?? '' ?>"><?= htmlspecialchars($rx_labels[$med['status']] ?? ucfirst($med['status'])) ?></span>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                                <?php if ($labs): ?>
                                    <div class="pp-body">
                                        <div class="pp-subhead"><?= pp_icon('flask', 13) ?> Lab tests during this stay</div>
                                        <?= $render_lab_lines($labs) ?>
                                    </div>
                                <?php endif; ?>
                                <?php if ($meds || $labs): ?>
                                    <div class="pp-foot">
                                        <span class="pp-foot-note"><?= pp_icon('info', 14) ?> <?= $labs ? 'Results open on the Laboratory page.' : 'Also listed under Prescriptions.' ?></span>
                                        <div class="pp-actions">
                                            <?php if ($meds): ?><a class="pp-btn" href="prescriptions.php<?= $viewing_child ? '?person=' . (int) $patient_id : '' ?>">See in Prescriptions</a><?php endif; ?>
                                            <?= $labs ? $render_lab_buttons($labs) : '' ?>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

            <?php endif; ?>

        </main>
    </div>
</body>

</html>
<?php
// staff/check-in.php
// Front-desk screen: look up a patient's appointment by reference number,
// confirm identity, then mark them checked in for today.
//
// REAL (2026-07-27): the priority ID checkbox below actually persists
// now (to priority_status/priority_id_number, see check-in-process.php
// and 007_add_priority_verification.sql) — it used to be required to
// submit but was never read server-side. Already-verified patients (from
// a previous visit, or via staff/edit-priority.php) skip straight past
// this and just see a confirmation note instead of being asked again.
//
// LAYOUT (2026-09-25): a compact lookup bar on top, then the two lists
// SIDE BY SIDE - "Not Checked In Yet" and "Checked In Today" - each
// scrolling inside its own card, so the front desk sees both at once
// (assets/css/front-desk.css; they stack below 1100px). Both lists come
// from includes/front_desk.php, shared with the Front Desk dashboard.
//
// Not Checked In Yet: today's pending/confirmed appointments with no
// check-in, soonest first, each with its check-in window - "Opens <time>"
// (more than 30 minutes early, same rule as check-in-process.php), "Open
// now", or "Late" (past the slot but not yet swept to no-show). "Check In"
// just opens the normal lookup below for that reference, so every check -
// status, date, window, priority ID verification - still runs in
// check-in-process.php.
//
// SEARCH + QR (2026-10-16, panel revisions): one search box for a reference
// number, a patient's name or mobile number, a camera "Scan QR" button
// (html5-qrcode), clickable panels (Can be admitted now / Late arrivals /
// Later today / Admitted today) and a quick filter on each list.
//
// Reuses doctor-dashboard.css for visual consistency with the rest of
// GabayMed; front-desk.css only adds the two-column layout.
require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('front_desk');
require_once '../config/db.php';
require_once '../includes/reference_number.php';
require_once '../includes/no_show_policy.php';
require_once '../includes/csrf.php';
require_once '../includes/front_desk.php';
require_once '../includes/philhealth.php'; // PhilHealth number + badge (2026-12-08)

// Auto-enforce the no-show policy on every load of this page. Front desk
// staff have this screen open continuously throughout clinic hours, which
// makes it the natural, always-running trigger for sweeping appointments
// that have crossed the 30-minute grace period with no check-in - no
// cron/scheduled task exists in this project, so this is what keeps the
// policy enforced without one. Idempotent by design (see
// includes/no_show_policy.php), so running it on every page load is safe.
run_no_show_sweep($conn);

$staffFirstName = $_SESSION['first_name'] ?? '';
$staffLastName  = $_SESSION['last_name'] ?? '';
$staffFullName  = trim($staffFirstName . " " . $staffLastName);
$today = date("F j, Y");
$current_page = 'check-in';

$flash = $_SESSION['checkin_flash'] ?? null;
unset($_SESSION['checkin_flash']);

// --- Look up (GET) ---------------------------------------------------------
// SEARCH + QR (2026-10-16, panel revisions): one box that takes a reference
// number (typed, scanned by a USB scanner, or read by the camera - assets/
// js/admission.js), OR a patient's name / mobile number. A child's record
// has no mobile number of its own, so the parent's (guardian's) number
// finds the child's appointment too.
require_once '../includes/input_rules.php';
require_once '../includes/stat_icons.php';
$match = null;
$searchedRef = trim((string) ($_GET['q'] ?? $_GET['reference_number'] ?? ''));
$isReference = false;
$searchResults = [];
if ($searchedRef !== '') {
    // The reference number IS the appointment_id, just formatted
    // (GM-YYYY-NNNNNN-XXXX). Decode it first.
    $lookupId = parse_appointment_reference($searchedRef);
    // Typed / scanned like a reference but not a real one (mistyped, or a
    // made-up code): say "No appointment found for reference ..." instead
    // of searching it as a name (2026-10-16).
    if ($lookupId === null && preg_match('/^GM-\d{4}-\d{6}-[A-Z0-9]{4}$/i', $searchedRef)) {
        $isReference = true;
    }
    if ($lookupId !== null) {
        $isReference = true;
        $stmt = $conn->prepare(
            "SELECT a.appointment_id, a.created_at, a.slot_start, a.status, a.checked_in_at, a.booking_source,
                    u.first_name, u.last_name, u.priority_type, u.priority_status, u.phone_number, u.birthdate, u.guardian_id,
                    u.user_id AS patient_id, u.philhealth_id, u.philhealth_status, u.philhealth_membership,
                    d.department_name,
                    doc.first_name AS doctor_first_name, doc.last_name AS doctor_last_name
             FROM appointments a
             JOIN users u ON u.user_id = a.patient_id
             JOIN departments d ON d.department_id = a.department_id
             JOIN users doc ON doc.user_id = a.doctor_id
             WHERE a.appointment_id = ?
             LIMIT 1"
        );
        $stmt->bind_param("i", $lookupId);
        $stmt->execute();
        $candidate = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        // Re-derive the reference from the appointment's own data and
        // compare - guards against a mistyped year still parsing to a real
        // (but wrong) appointment_id.
        if ($candidate && verify_appointment_reference($searchedRef, $candidate['appointment_id'], $candidate['created_at'])) {
            $match = $candidate;
        }
    } elseif (mb_strlen($searchedRef) >= 2) {
        // Name or mobile number: every active (pending/confirmed) appointment
        // from today on, today's first.
        $like = '%' . $searchedRef . '%';
        $digits = preg_replace('/\D/', '', $searchedRef);
        $alt = phone_search_alt($searchedRef);
        $phoneLike = strlen($digits) >= 4 ? '%' . ($alt ?? $digits) . '%' : '__no_phone_search__';
        $stmt = $conn->prepare(
            "SELECT a.appointment_id, a.created_at, a.slot_start, a.status, a.checked_in_at, a.booking_source,
                    u.first_name, u.last_name, u.priority_type, u.priority_status, u.guardian_id,
                    d.department_name,
                    doc.first_name AS doctor_first_name, doc.last_name AS doctor_last_name
             FROM appointments a
             JOIN users u ON u.user_id = a.patient_id
             LEFT JOIN users g ON g.user_id = u.guardian_id
             JOIN departments d ON d.department_id = a.department_id
             JOIN users doc ON doc.user_id = a.doctor_id
             WHERE a.status IN ('pending', 'confirmed')
               AND a.slot_start >= CURDATE()
               AND (CONCAT(u.first_name, ' ', u.last_name) LIKE ? OR CONCAT(u.last_name, ' ', u.first_name) LIKE ?
                    OR u.phone_number LIKE ? OR g.phone_number LIKE ?)
             ORDER BY a.slot_start ASC
             LIMIT 20"
        );
        $stmt->bind_param('ssss', $like, $like, $phoneLike, $phoneLike);
        $stmt->execute();
        $searchResults = fd_decorate($conn, $stmt->get_result()->fetch_all(MYSQLI_ASSOC));
        $stmt->close();
    }
}

// --- The two lists ---------------------------------------------------------
$notCheckedIn = fd_not_checked_in($conn);
$checkedInToday = fd_checked_in_today($conn);

// Panels (2026-10-16): Open now / Late / Later today filter "Not Admitted
// Yet" (?show=); Admitted today jumps to the list on the right.
$now = time();
$fd_bucket = function (array $r) use ($now): string {
    $slot = strtotime($r['slot_start']);
    if ($now < $slot - FD_CHECKIN_OPENS_SECONDS) return 'later';
    return $now <= $slot ? 'open' : 'late';
};
$bucketCounts = ['open' => 0, 'late' => 0, 'later' => 0];
foreach ($notCheckedIn as $r) {
    $bucketCounts[$fd_bucket($r)]++;
}
$show = in_array($_GET['show'] ?? '', ['open', 'late', 'later'], true) ? $_GET['show'] : '';
$listRows = $show === '' ? $notCheckedIn : array_values(array_filter($notCheckedIn, fn($r) => $fd_bucket($r) === $show));
$showHref = fn(string $v) => '?' . http_build_query(array_filter(['show' => $v === $show ? null : $v])) . '#not-checked-in';
$showTitles = ['' => 'Not Admitted Yet', 'open' => 'Can Be Admitted Now', 'late' => 'Late Arrivals', 'later' => 'Later Today'];

$priorityLabels = FD_PRIORITY_LABELS;
$fd_today = date('Y-m-d');
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Patient Admission - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/front-desk.css">
    <link rel="stylesheet" href="../assets/css/admission.css?v=<?= @filemtime(__DIR__ . '/../assets/css/admission.css') ?>">
    <link rel="stylesheet" href="../assets/css/philhealth.css?v=<?= @filemtime(__DIR__ . '/../assets/css/philhealth.css') ?>">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <div class="fd-main">
                <header class="page-header">
                    <div>
                        <h1>Patient Admission</h1>
                        <p class="page-subtitle">Admit patients arriving for their appointment — scan their QR, or search by reference number, name or mobile number.</p>
                    </div>
                    <div class="header-actions">
                        <span class="header-date"><?php echo htmlspecialchars($today); ?></span>
                        <a class="btn btn-secondary" href="walk-in.php">Walk-In Booking</a>
                    </div>
                </header>

                <?php if ($flash): ?>
                    <section class="card adm-flash <?php echo $flash['type'] === 'error' ? 'is-error' : ''; ?>">
                        <p><?php echo htmlspecialchars($flash['message']); ?></p>
                    </section>
                <?php endif; ?>

                <section class="stats-grid adm-stats">
                    <?php echo stat_panel($showHref('open'), 'teal', 'check', $bucketCounts['open'], 'Can be admitted now', $show === 'open'); ?>
                    <?php echo stat_panel($showHref('late'), 'red', 'alert', $bucketCounts['late'], 'Late arrivals', $show === 'late'); ?>
                    <?php echo stat_panel($showHref('later'), 'amber', 'clock', $bucketCounts['later'], 'Later today', $show === 'later'); ?>
                    <?php echo stat_panel('#checked-in-today', 'green', 'clipboard', count($checkedInToday), 'Admitted today'); ?>
                </section>

                <!-- Search + QR -->
                <section class="card adm-lookup">
                    <form method="GET" action="check-in.php" id="admForm" autocomplete="off">
                        <label for="admQ" class="adm-lookup-label">Find the patient's appointment</label>
                        <div class="adm-lookup-row">
                            <div class="adm-search">
                                <input type="text" data-search-box id="admQ" name="q" class="form-input"
                                    placeholder="Reference no., patient name or mobile number"
                                    value="<?php echo htmlspecialchars($searchedRef); ?>" autofocus required>
                            </div>
                            <button type="button" class="btn btn-secondary adm-scan-btn" id="admScanBtn">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M3 7V5a2 2 0 0 1 2-2h2"></path>
                                    <path d="M17 3h2a2 2 0 0 1 2 2v2"></path>
                                    <path d="M21 17v2a2 2 0 0 1-2 2h-2"></path>
                                    <path d="M7 21H5a2 2 0 0 1-2-2v-2"></path>
                                    <rect x="7" y="7" width="4" height="4"></rect>
                                    <rect x="13" y="13" width="4" height="4"></rect>
                                    <line x1="13" y1="7" x2="17" y2="7"></line>
                                    <line x1="7" y1="17" x2="11" y2="17"></line>
                                </svg>
                                Scan QR
                            </button>
                            <button type="submit" class="btn btn-primary">Search</button>
                        </div>
                        <span class="form-hint">A USB scanner types the reference into the box by itself. Patients show the QR from their Home page.</span>
                        <div class="adm-cam" id="admCam" hidden>
                            <div id="admCamView" class="adm-cam-view"></div>
                            <div class="adm-cam-side">
                                <b>Point the camera at the patient's QR code</b>
                                <span>It opens their appointment as soon as it's read.</span>
                                <button type="button" class="btn btn-secondary" id="admCamStop">Stop camera</button>
                            </div>
                        </div>
                    </form>
                </section>

                <?php if ($searchedRef !== ''): ?>
                    <section class="card adm-result">
                        <?php if ($isReference && !$match): ?>
                            <div class="adm-msg is-bad"><b>No appointment found</b> for reference number <strong><?php echo htmlspecialchars($searchedRef); ?></strong>. Check the number, or search by the patient's name.</div>
                        <?php elseif ($match): $mName = trim($match['first_name'] . ' ' . $match['last_name']);
                            $mRef = format_appointment_reference($match['appointment_id'], $match['created_at']); ?>
                            <div class="adm-patient">
                                <div class="adm-av"><?php echo htmlspecialchars(strtoupper(mb_substr($match['first_name'], 0, 1) . mb_substr($match['last_name'], 0, 1))); ?></div>
                                <div class="adm-patient-main">
                                    <h2><?php echo htmlspecialchars($mName); ?>
                                        <?php if ($match['priority_type'] !== 'regular'): ?><span class="priority-badge priority-<?php echo htmlspecialchars($match['priority_type']); ?>"><?php echo htmlspecialchars($priorityLabels[$match['priority_type']] ?? 'Regular'); ?></span><?php endif; ?>
                                        <?php if (!empty($match['guardian_id'])): ?><span class="adm-tag">Child · with parent</span><?php endif; ?>
                                        <?php if ($match['booking_source'] === 'walk_in'): ?><span class="adm-tag">Walk-in</span><?php endif; ?>
                                    </h2>
                                    <span class="fd-ref"><?php echo htmlspecialchars($mRef); ?></span>
                                </div>
                            </div>
                            <div class="adm-facts">
                                <div><span>Date</span><b><?php echo htmlspecialchars(date('D, M j, Y', strtotime($match['slot_start']))); ?></b></div>
                                <div><span>Time</span><b><?php echo htmlspecialchars(date('g:i A', strtotime($match['slot_start']))); ?></b></div>
                                <div><span>Department</span><b><?php echo htmlspecialchars($match['department_name']); ?></b></div>
                                <div><span>Doctor</span><b>Dr. <?php echo htmlspecialchars(trim($match['doctor_first_name'] . ' ' . $match['doctor_last_name'])); ?></b></div>
                            </div>

                            <?php // PhilHealth (2026-12-08, includes/philhealth.php): the number + its badge, so the
                            // front desk can glance at the card or MDR. Not verified yet -> "Mark PhilHealth verified"
                            // (with "Correct number"), saved by staff/philhealth-actions.php.
                            $phOnFile = trim((string) $match['philhealth_id']) !== ''; ?>
                            <div class="adm-ph<?php echo $match['philhealth_status'] === 'verified' ? ' is-ok' : ''; ?>">
                                <div class="adm-ph-num">
                                    <span>PhilHealth number</span>
                                    <b class="ph-pin"><?php echo $phOnFile ? htmlspecialchars(ph_format($match['philhealth_id'])) : 'None on file'; ?></b>
                                    <?php echo ph_badge($match['philhealth_status']); ?>
                                    <?php if (!$phOnFile):
                                        // PhilHealth answer (2026-12-20): what the patient said, what to do, and a way
                                        // to save or change the answer (staff/philhealth-actions.php, set_membership).
                                        $phAns = ph_membership($match); ?>
                                        <span class="adm-ph-ans">Answer: <b><?php echo htmlspecialchars(ph_membership_label($phAns)); ?></b></span>
                                        <?php if (ph_staff_hint($phAns) !== ''): ?><span class="adm-ph-hint"><?php echo htmlspecialchars(ph_staff_hint($phAns)); ?></span><?php endif; ?>
                                        <form method="POST" action="philhealth-actions.php" class="adm-ph-ansform">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="set_membership">
                                            <input type="hidden" name="patient_id" value="<?php echo (int) $match['patient_id']; ?>">
                                            <input type="hidden" name="back" value="<?php echo htmlspecialchars($mRef); ?>">
                                            <select name="ph_membership" class="form-input" aria-label="PhilHealth answer" required>
                                                <option value="" <?php echo $phAns === null ? 'selected' : ''; ?> disabled>Choose the answer…</option>
                                                <?php foreach (['member_no_pin', 'not_member'] as $k): ?>
                                                    <option value="<?php echo $k; ?>" <?php echo $phAns === $k ? 'selected' : ''; ?>><?php echo htmlspecialchars(PH_MEMBERSHIP_LABELS[$k]); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="btn btn-secondary btn-sm"><?php echo $phAns === null ? 'Save answer' : 'Change answer'; ?></button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                                <?php if ($match['philhealth_status'] !== 'verified'): ?>
                                    <form method="POST" action="philhealth-actions.php" class="adm-ph-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="mark_verified">
                                        <input type="hidden" name="patient_id" value="<?php echo (int) $match['patient_id']; ?>">
                                        <input type="hidden" name="back" value="<?php echo htmlspecialchars($mRef); ?>">
                                        <?php if ($phOnFile): ?>
                                            <label class="adm-check"><input type="checkbox" name="chk_ph" value="1" class="adm-ph-match"> <span>I checked the PhilHealth card or MDR and the number matches.</span></label>
                                        <?php endif; ?>
                                        <details class="adm-ph-fix" <?php echo $phOnFile ? '' : 'open'; ?>>
                                            <summary><?php echo $phOnFile ? 'Correct number' : 'Type the number from the card or MDR'; ?></summary>
                                            <input type="text" name="philhealth_id" class="form-input adm-ph-fixnum num" placeholder="12-345678901-2" maxlength="14" inputmode="numeric" autocomplete="off" aria-label="PhilHealth number from the card or MDR">
                                            <small>Saved and logged (old and new last 4 digits).</small>
                                        </details>
                                        <button type="submit" class="btn btn-secondary btn-sm adm-ph-btn" disabled>Mark PhilHealth verified</button>
                                    </form>
                                <?php endif; ?>
                            </div>

                            <?php if ($match['checked_in_at']): ?>
                                <div class="adm-msg is-ok"><b>Already admitted</b> at <?php echo htmlspecialchars(date('g:i A', strtotime($match['checked_in_at']))); ?>. Nothing more to do here.</div>
                            <?php elseif (!in_array($match['status'], ['pending', 'confirmed'], true)): ?>
                                <div class="adm-msg is-bad"><b>Can't be admitted:</b> this appointment is <?php echo htmlspecialchars(str_replace('_', '-', $match['status'])); ?>. Book them as a walk-in if they need to be seen today.</div>
                            <?php elseif (date('Y-m-d', strtotime($match['slot_start'])) !== $fd_today): ?>
                                <div class="adm-msg is-warn"><b>Not today:</b> this appointment is on <?php echo htmlspecialchars(date('l, M j', strtotime($match['slot_start']))); ?>. Ask the patient to come back on that day.</div>
                            <?php elseif (time() < strtotime($match['slot_start']) - FD_CHECKIN_OPENS_SECONDS): ?>
                                <div class="adm-msg is-warn"><b>Too early:</b> admission opens at <?php echo htmlspecialchars(date('g:i A', strtotime($match['slot_start']) - FD_CHECKIN_OPENS_SECONDS)); ?>, 30 minutes before the appointment.</div>
                            <?php else: ?>
                                <form method="POST" action="check-in-process.php" class="adm-confirm">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="appointment_id" value="<?php echo (int) $match['appointment_id']; ?>">
                                    <input type="hidden" name="reference_number" value="<?php echo htmlspecialchars($mRef); ?>">
                                    <?php if ($match['priority_type'] !== 'regular' && $match['priority_status'] === 'verified'): ?>
                                        <p class="adm-verified">&#10003; <?php echo htmlspecialchars($priorityLabels[$match['priority_type']]); ?> ID already verified on file — no need to check again.</p>
                                    <?php elseif ($match['priority_type'] !== 'regular'): ?>
                                        <div class="adm-priority">
                                            <label for="priority_id_number" class="form-label"><?php echo htmlspecialchars($priorityLabels[$match['priority_type']]); ?> ID number</label>
                                            <input type="text" id="priority_id_number" name="priority_id_number" class="form-input" placeholder="ID number on the card" required>
                                            <label class="adm-check">
                                                <input type="checkbox" name="priority_verified" value="1" required>
                                                <span>I have checked <?php echo htmlspecialchars($mName); ?>'s <?php echo htmlspecialchars($priorityLabels[$match['priority_type']]); ?> ID.</span>
                                            </label>
                                        </div>
                                    <?php endif; ?>
                                    <?php $late = time() > strtotime($match['slot_start']); ?>
                                    <?php if ($late): ?><p class="adm-late-note">Arrived late — the appointment was at <?php echo htmlspecialchars(date('g:i A', strtotime($match['slot_start']))); ?>.</p><?php endif; ?>
                                    <button type="submit" class="btn btn-primary adm-admit-btn">Admit <?php echo htmlspecialchars($match['first_name']); ?></button>
                                </form>
                            <?php endif; ?>
                        <?php else: ?>
                            <div class="card-header">
                                <div>
                                    <h2>Matches for “<?php echo htmlspecialchars($searchedRef); ?>”</h2><span class="card-subtitle">Active appointments from today on, soonest first.</span>
                                </div><a class="adm-clear" href="check-in.php">Clear</a>
                            </div>
                            <?php if (!$searchResults): ?>
                                <div class="adm-msg is-bad"><b>No upcoming appointment</b> for that name or mobile number. Book them as a walk-in if they need to be seen today.</div>
                            <?php else: ?>
                                <div class="table-wrap">
                                    <table class="queue-table">
                                        <thead>
                                            <tr>
                                                <th>Date &amp; time</th>
                                                <th>Patient</th>
                                                <th>Doctor</th>
                                                <th></th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($searchResults as $row): $isToday = date('Y-m-d', strtotime($row['slot_start'])) === $fd_today; ?>
                                                <tr>
                                                    <td class="fd-time"><strong><?php echo htmlspecialchars($isToday ? 'Today' : date('D, M j', strtotime($row['slot_start']))); ?></strong><span class="fd-meta"><span class="num"><?php echo htmlspecialchars(date('g:i A', strtotime($row['slot_start']))); ?></span></span></td>
                                                    <td><strong><?php echo htmlspecialchars($row['name']); ?></strong><?php if (!empty($row['guardian_id'])): ?> <span class="adm-tag">Child</span><?php endif; ?><span class="fd-meta fd-ref"><?php echo htmlspecialchars($row['reference']); ?></span></td>
                                                    <td class="fd-doc"><?php echo htmlspecialchars($row['doctor']); ?><span class="fd-meta"><?php echo htmlspecialchars($row['department_name']); ?></span></td>
                                                    <td class="adm-row-act">
                                                        <?php if ($row['checked_in_at']): ?>
                                                            <span class="status-pill status-completed">Admitted</span>
                                                        <?php elseif (!$isToday): ?>
                                                            <span class="status-pill status-in-progress">Not today</span>
                                                        <?php elseif (!$row['can_check_in']): ?>
                                                            <span class="status-pill <?php echo $row['window_class']; ?>"><?php echo htmlspecialchars($row['window_label']); ?></span>
                                                        <?php endif; ?>
                                                        <a class="btn-view-consult" href="<?php echo htmlspecialchars(fd_check_in_url($row['reference'])); ?>"><?php echo $isToday && $row['can_check_in'] && !$row['checked_in_at'] ? 'Admit' : 'Open'; ?></a>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>

                <!-- The two lists, side by side -->
                <div class="fd-lists">

                    <section class="card fd-list-card" id="not-checked-in">
                        <div class="card-header">
                            <div>
                                <h2><?php echo $showTitles[$show]; ?></h2>
                                <span class="card-subtitle"><?php echo count($listRows); ?> of <?php echo count($notCheckedIn); ?> expected today<?php if ($show !== ''): ?> · <a href="check-in.php#not-checked-in">Show all</a><?php endif; ?></span>
                            </div>
                            <input type="text" data-search-box class="adm-list-search" data-adm-filter="#notTable" placeholder="Filter this list…" aria-label="Filter this list">
                        </div>

                        <?php if (count($listRows) > 0): ?>
                            <div class="table-wrap fd-scroll">
                                <table class="queue-table" id="notTable">
                                    <thead>
                                        <tr>
                                            <th>Time</th>
                                            <th>Patient</th>
                                            <th>Doctor</th>
                                            <th>Admission</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($listRows as $row): ?>
                                            <tr>
                                                <td class="fd-time"><strong><span class="num"><?php echo htmlspecialchars(date('g:i A', strtotime($row['slot_start']))); ?></span></strong></td>
                                                <td>
                                                    <strong><?php echo htmlspecialchars($row['name']); ?></strong>
                                                    <span class="fd-meta fd-ref"><?php echo htmlspecialchars($row['reference']); ?></span>
                                                    <?php if ($row['priority_type'] !== 'regular'): ?>
                                                        <span class="priority-badge priority-<?php echo htmlspecialchars($row['priority_type']); ?>"><?php echo htmlspecialchars($row['priority_label']); ?></span>
                                                    <?php endif; ?>
                                                    <?php if ($row['needs_id']): ?>
                                                        <span class="fd-id-needed">ID needs verifying</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="fd-doc">
                                                    <?php echo htmlspecialchars($row['doctor']); ?>
                                                    <span class="fd-meta"><?php echo htmlspecialchars($row['department_name']); ?></span>
                                                </td>
                                                <td>
                                                    <div class="fd-window">
                                                        <span class="status-pill <?php echo $row['window_class']; ?>"><?php echo htmlspecialchars($row['window_label']); ?></span>
                                                        <?php if ($row['can_check_in']): ?>
                                                            <a class="btn-view-consult" href="<?php echo htmlspecialchars(fd_check_in_url($row['reference'])); ?>">Admit</a>
                                                        <?php endif; ?>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php else: ?>
                            <div class="empty-state">
                                <p><?php echo $show === '' ? 'Everyone booked for today has been admitted.' : 'No one here right now.'; ?></p>
                            </div>
                        <?php endif; ?>
                    </section>

                    <section class="card fd-list-card" id="checked-in-today">
                        <div class="card-header">
                            <div>
                                <h2>Admitted Today</h2>
                                <span class="card-subtitle"><?php echo count($checkedInToday); ?> total · includes walk-ins booked at the desk (marked Walk-in), who go straight to the doctor's queue</span>
                            </div>
                            <input type="text" data-search-box class="adm-list-search" data-adm-filter="#admittedTable" placeholder="Filter this list…" aria-label="Filter this list">
                        </div>

                        <?php if (count($checkedInToday) > 0): ?>
                            <div class="table-wrap fd-scroll">
                                <table class="queue-table" id="admittedTable">
                                    <thead>
                                        <tr>
                                            <th>Time Admitted</th>
                                            <th>Patient</th>
                                            <th>Appointment</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($checkedInToday as $row): ?>
                                            <tr>
                                                <td class="fd-time"><strong><span class="num"><?php echo htmlspecialchars(date("g:i A", strtotime($row['checked_in_at']))); ?></span></strong></td>
                                                <td>
                                                    <strong><?php echo htmlspecialchars($row['name']); ?></strong>
                                                    <span class="fd-meta fd-ref"><?php echo htmlspecialchars($row['reference']); ?></span>
                                                    <?php if ($row['priority_type'] !== 'regular'): ?><span class="priority-badge priority-<?php echo htmlspecialchars($row['priority_type']); ?>"><?php echo htmlspecialchars($row['priority_label']); ?></span><?php endif; ?>
                                                    <?php if ($row['booking_source'] === 'walk_in'): ?><span class="adm-tag">Walk-in</span><?php endif; ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars(date("g:i A", strtotime($row['slot_start']))); ?> &middot; <?php echo htmlspecialchars($row['doctor']); ?>
                                                    <span class="fd-meta"><?php echo htmlspecialchars($row['department_name']); ?></span>
                                                </td>
                                                <td>
                                                    <?php if ($row['status'] === 'completed'): ?>
                                                        <span class="status-pill status-completed">Seen</span>
                                                    <?php else: ?>
                                                        <span class="status-pill status-checked-in">Waiting</span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php else: ?>
                            <div class="empty-state">
                                <p>No patients admitted yet today.</p>
                            </div>
                        <?php endif; ?>
                    </section>

                </div>

                <footer class="page-footer">
                    <p>&copy; <?php echo date("Y"); ?> GabayMed Hospital Management System</p>
                </footer>
            </div>
        </main>
    </div>

    <script src="../assets/js/doctor-dashboard.js"></script>
    <script src="../assets/js/html5-qrcode.min.js"></script>
    <script src="../assets/js/admission.js?v=<?= @filemtime(__DIR__ . '/../assets/js/admission.js') ?>"></script>
    <!-- PhilHealth (2026-12-08): 12-345678901-2 mask, and "Mark PhilHealth
         verified" only once the match box is ticked or a 12-digit number from
         the card / MDR is typed. -->
    <script src="../assets/js/input-guard.js"></script>
    <script>
        document.querySelectorAll('.adm-ph-form').forEach(function(f) {
            const box = f.querySelector('.adm-ph-match');
            const num = f.querySelector('.adm-ph-fixnum');
            const btn = f.querySelector('.adm-ph-btn');
            const sync = function() {
                btn.disabled = !((box && box.checked) || /^\d{12}$/.test(num.value.replace(/[\s-]/g, '')));
            };
            if (box) box.addEventListener('change', sync);
            num.addEventListener('input', sync);
            sync();
        });
    </script>
</body>

</html>
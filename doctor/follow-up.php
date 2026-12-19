<?php
// doctor/follow-up.php - Follow-Up Scheduling
//
// REDESIGN (2026-10-15, panel revision): a follow-up is now booked as a REAL
// appointment on a free time in this doctor's own schedule
// (061_follow_up_appointments.sql, includes/follow_ups.php):
//   1 Patient - picked from a search (name / mobile no.; this doctor's own
//     patients first). From a consultation it's already filled in. It used
//     to be a typed name that had to match the record exactly.
//   2 Day     - a calendar of this doctor's duty days with how many free
//     times each has; off days, leave and full days can't be picked. Quick
//     buttons: 1 week / 2 weeks / 1 month / 3 months
//   3 Time    - the free times that day (taken ones crossed out)
//   4 Reason  - with quick picks (e.g. "Review results of LR-0042")
// The booked appointment (is_follow_up = 1) shows in My Schedule, Today's
// Queue, Patient Admission and on the patient's Home page with a QR. The
// follow-up's status follows it: Completed when that consultation is done,
// Missed on a no-show, Cancelled when cancelled (fu_sync()). Reschedule and
// Cancel stay; "Mark Completed" is only left for older follow-ups that were
// never booked as an appointment.
//
// CLICKABLE STAT CARDS (2026-09-24): each card filters the list below to its
// status (assets/js/panel-filters.js drives the status dropdown).

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/surgery.php';
redirect_surgeon_to_surgery_schedule($conn); // surgeons: Surgery Schedule instead (2026-10-16)
require_once '../includes/csrf.php';
require_once '../includes/follow_ups.php';
require_once '../includes/reference_number.php';

$doctorId = (int) $_SESSION['user_id'];
[$deptId, $deptName, $duration] = fu_doctor_context($conn, $doctorId);
fu_sync($conn);

// ------------------------------------------------------------------
// JSON for the picker (read only, this doctor's own schedule).
// ------------------------------------------------------------------
if (isset($_GET['month']) || isset($_GET['day']) || isset($_GET['find'])) {
    header('Content-Type: application/json');
    $ignore = (int) ($_GET['ignore'] ?? 0);
    if (isset($_GET['month']) && preg_match('/^\d{4}-\d{2}$/', $_GET['month'])) {
        echo json_encode(['days' => fu_month($conn, $doctorId, $_GET['month'], $duration, $ignore)]);
    } elseif (isset($_GET['day']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['day'])) {
        echo json_encode(fu_day($conn, $doctorId, $_GET['day'], $duration, $ignore));
    } elseif (isset($_GET['find'])) {
        echo json_encode(['patients' => fu_find_patients($conn, $doctorId, (string) $_GET['find'])]);
    } else {
        echo json_encode(['error' => 'Bad request']);
    }
    exit;
}

$today = date("F j, Y");
$flash = $_SESSION['followup_flash'] ?? null;
unset($_SESSION['followup_flash']);
$h = fn($v) => htmlspecialchars((string) $v);

/** Patient card data for the picker. */
function fu_patient_card(mysqli $conn, int $patientId): ?array
{
    $st = $conn->prepare("SELECT u.user_id, u.first_name, u.last_name, u.sex, u.birthdate, u.phone_number, g.first_name AS gf, g.last_name AS gl, g.phone_number AS gp
                          FROM users u LEFT JOIN users g ON g.user_id = u.guardian_id WHERE u.user_id = ? AND u.role = 'patient'");
    $st->bind_param('i', $patientId);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$r) {
        return null;
    }
    $age = $r['birthdate'] ? (new DateTime($r['birthdate']))->diff(new DateTime('today'))->y : null;
    return [
        'id' => (int) $r['user_id'],
        'name' => trim($r['first_name'] . ' ' . $r['last_name']),
        'initials' => strtoupper(mb_substr($r['first_name'], 0, 1) . mb_substr($r['last_name'], 0, 1)),
        'info' => implode(' · ', array_filter([
            ucfirst((string) $r['sex']),
            $age !== null ? $age . ' yrs' : null,
            $r['gf'] ? 'child of ' . trim($r['gf'] . ' ' . $r['gl']) : ($r['phone_number'] ? $r['phone_number'] : null)
        ])),
    ];
}

// ------------------------------------------------------------------
// What the scheduling card opens with.
// ------------------------------------------------------------------
$mode = 'book';
$pre = [
    'patient' => null,
    'visit' => null,
    'appointment_id' => 0,
    'lab_request_id' => 0,
    'lab_request_no' => '',
    'reason' => '',
    'follow_up_id' => 0,
    'ignore' => 0,
    'date' => null,
    'slot' => null
];
$openCard = isset($_GET['new']);

// From a consultation's "Follow-up recommended" (consultation-process.php).
$prefillAppointmentId = (int) ($_GET['appointment_id'] ?? 0);
if ($prefillAppointmentId > 0) {
    $st = $conn->prepare("SELECT a.appointment_id, a.patient_id, a.slot_start, a.created_at FROM appointments a WHERE a.appointment_id = ? AND a.doctor_id = ?");
    $st->bind_param('ii', $prefillAppointmentId, $doctorId);
    $st->execute();
    $a = $st->get_result()->fetch_assoc();
    $st->close();
    if ($a) {
        $pre['patient'] = fu_patient_card($conn, (int) $a['patient_id']);
        $pre['appointment_id'] = (int) $a['appointment_id'];
        $pre['visit'] = 'Visit ' . (date('Y-m-d', strtotime($a['slot_start'])) === date('Y-m-d') ? 'today' : date('M j, Y', strtotime($a['slot_start'])))
            . ($deptName ? ' · ' . $deptName : '') . ' · ' . format_appointment_reference((int) $a['appointment_id'], $a['created_at']);
        $openCard = true;
    }
    $pre['lab_request_id'] = (int) ($_GET['lab_request_id'] ?? 0);
    $pre['lab_request_no'] = preg_replace('/[^A-Za-z0-9\-]/', '', (string) ($_GET['lab_request_no'] ?? ''));
}

// Reschedule an existing follow-up.
$rescheduleId = (int) ($_GET['reschedule'] ?? 0);
if ($rescheduleId > 0) {
    $st = $conn->prepare("SELECT f.*, a.slot_start, a.status AS appt_status FROM follow_ups f LEFT JOIN appointments a ON a.appointment_id = f.appointment_id
                          WHERE f.follow_up_id = ? AND f.doctor_id = ? AND f.status = 'scheduled'");
    $st->bind_param('ii', $rescheduleId, $doctorId);
    $st->execute();
    $f = $st->get_result()->fetch_assoc();
    $st->close();
    if ($f) {
        $mode = 'reschedule';
        $pre['patient'] = fu_patient_card($conn, (int) $f['patient_id']);
        $pre['follow_up_id'] = (int) $f['follow_up_id'];
        $pre['reason'] = $f['reason'];
        $pre['visit'] = 'Now: ' . ($f['slot_start'] ? date('D, M j · g:i A', strtotime($f['slot_start'])) : date('D, M j', strtotime($f['followup_date'])) . ($f['followup_time'] ? ' · ' . date('g:i A', strtotime($f['followup_time'])) : ''));
        $pre['ignore'] = in_array($f['appt_status'], ['pending', 'confirmed'], true) ? (int) $f['appointment_id'] : 0;
        $pre['date'] = $f['slot_start'] ? date('Y-m-d', strtotime($f['slot_start'])) : $f['followup_date'];
        $pre['slot'] = $f['slot_start'];
        $openCard = true;
    }
}

if ($pre['patient']) {
    $act = fu_active_appointment($conn, $pre['patient']['id'], $pre['ignore']);
    $pre['patient']['active'] = $act ? fu_active_text($act) : null;
}

// Reason quick picks.
$reasonPicks = [];
if ($pre['lab_request_no'] !== '') {
    $reasonPicks[] = ['Review results of ' . $pre['lab_request_no'], true];
}
foreach (['Review laboratory results', 'Blood pressure check', 'Blood sugar check', 'Medicine review', 'Wound check', 'Check if symptoms are gone'] as $r) {
    $reasonPicks[] = [$r, false];
}
if ($pre['reason'] === '' && $pre['lab_request_no'] !== '') {
    $pre['reason'] = 'Review results of ' . $pre['lab_request_no'] . ' (laboratory tests ordered at this visit).';
}

// ------------------------------------------------------------------
// The list.
// ------------------------------------------------------------------
$followUps = [];
$stmt = $conn->prepare(
    "SELECT f.follow_up_id, f.original_visit_date, f.followup_date, f.followup_time, f.reason, f.status, f.appointment_id,
            a.slot_start, a.created_at AS appt_created, oa.appointment_id AS orig_id, oa.created_at AS orig_created,
            u.first_name, u.last_name
     FROM follow_ups f
     JOIN users u ON u.user_id = f.patient_id
     LEFT JOIN appointments a ON a.appointment_id = f.appointment_id
     LEFT JOIN appointments oa ON oa.appointment_id = f.original_appointment_id
     WHERE f.doctor_id = ?
     ORDER BY (f.status = 'scheduled') DESC, f.followup_date ASC, f.followup_time ASC"
);
$stmt->bind_param("i", $doctorId);
$stmt->execute();
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
    $when = $row['slot_start'] ?: ($row['followup_date'] . ' ' . ($row['followup_time'] ?: '00:00:00'));
    $days = (int) floor((strtotime(date('Y-m-d', strtotime($when))) - strtotime(date('Y-m-d'))) / 86400);
    $rel = $days === 0 ? 'today' : ($days === 1 ? 'tomorrow' : ($days === -1 ? 'yesterday' : ($days > 1 ? "in $days days" : abs($days) . ' days ago')));
    $offDuty = false;
    if ($row['status'] === 'scheduled' && $days >= 0) {
        $offDuty = !resolve_effective_schedule($conn, $doctorId, date('Y-m-d', strtotime($when)))['on_duty'];
    }
    $followUps[] = [
        'id' => (int) $row['follow_up_id'],
        'patient' => trim($row['first_name'] . ' ' . $row['last_name']),
        'original_visit' => $row['original_visit_date'],
        'orig_ref' => $row['orig_id'] ? format_appointment_reference((int) $row['orig_id'], $row['orig_created']) : null,
        'when' => date(date('Y', strtotime($when)) === date('Y') ? 'D, M j' : 'D, M j, Y', strtotime($when)) . ($row['slot_start'] || $row['followup_time'] ? ' · ' . date('g:i A', strtotime($when)) : ''),
        'rel' => $rel,
        'ref' => $row['appointment_id'] && $row['appt_created'] ? format_appointment_reference((int) $row['appointment_id'], $row['appt_created']) : null,
        'booked' => (bool) $row['appointment_id'],
        'reason' => $row['reason'],
        'status' => $row['status'],
        'off_duty' => $offDuty,
    ];
}
$stmt->close();

$statusLabel = ['scheduled' => 'Scheduled', 'completed' => 'Completed', 'missed' => 'Missed', 'cancelled' => 'Cancelled'];
$statusCounts = array_fill_keys(array_keys($statusLabel), 0);
foreach ($followUps as $item) {
    $statusCounts[$item['status']] = ($statusCounts[$item['status']] ?? 0) + 1;
}
$stats = [
    ['Scheduled', 'scheduled', 'teal', '<rect x="3" y="4" width="18" height="18" rx="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line>'],
    ['Completed', 'completed', 'blue', '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline>'],
    ['Missed', 'missed', 'red', '<circle cx="12" cy="12" r="10"></circle><line x1="15" y1="9" x2="9" y2="15"></line><line x1="9" y1="9" x2="15" y2="15"></line>'],
    ['Cancelled', 'cancelled', 'amber', '<circle cx="12" cy="12" r="10"></circle><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"></line>'],
];
$current_page = 'follow-up';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Follow-Up Scheduling - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/follow-up.css?v=<?= @filemtime(__DIR__ . '/../assets/css/follow-up.css') ?>">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content fu-page">
            <header class="page-header">
                <div>
                    <h1>Follow-Up Scheduling</h1>
                    <p class="page-subtitle">Book your patients' next visit on a free time in your schedule.</p>
                </div>
                <div class="header-actions"><span class="header-date"><?= $h($today) ?></span></div>
            </header>

            <?php if ($flash): ?>
                <section class="fu-flash <?= $flash['type'] === 'error' ? 'is-error' : '' ?>">
                    <p><?= $h($flash['message']) ?></p>
                    <?php if (!empty($flash['has_lab_order']) && !empty($flash['consultation_id'])): ?>
                        <a href="print-lab-order.php?consultation_id=<?= (int) $flash['consultation_id'] ?>" target="_blank" class="btn btn-secondary">Print request slip</a>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <section class="stats-grid" aria-label="Filter follow-ups by status">
                <?php foreach ($stats as [$label, $filter, $accent, $svg]): ?>
                    <button type="button" class="stat-card stat-link stat-<?= $accent ?>" data-filter="<?= $filter ?>" aria-pressed="false" title="Show <?= strtolower($label) ?> follow-ups">
                        <div class="stat-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><?= $svg ?></svg></div>
                        <div class="stat-info"><span class="stat-value"><?= (int) $statusCounts[$filter] ?></span><span class="stat-label"><?= $label ?></span></div>
                    </button>
                <?php endforeach; ?>
            </section>

            <!-- ============ Schedule a follow-up ============ -->
            <section class="card fu-closed" id="fuClosed" <?= $openCard ? ' hidden' : '' ?>>
                <div>
                    <h2>Schedule a follow-up</h2>
                    <p class="fu-hint">Book a patient's next visit on a free time in your schedule.</p>
                </div>
                <button type="button" class="btn btn-primary" id="fuOpen">＋ Schedule a follow-up</button>
            </section>

            <section class="card fu-sched" id="fuSched" <?= $openCard ? '' : ' hidden' ?>>
                <div class="fu-sh">
                    <div>
                        <h2><?= $mode === 'reschedule' ? 'Reschedule follow-up' : 'Schedule a follow-up' ?></h2>
                        <p class="fu-hint"><?= $mode === 'reschedule' ? 'Pick a new day and free time. The patient is told about the change.' : ($pre['patient'] ? "From the consultation — the patient and visit are filled in." : 'Find the patient, then pick a day and a free time in your schedule.') ?></p>
                    </div>
                    <a class="btn btn-secondary btn-sm" href="follow-up.php" id="fuClose">✕ Close</a>
                </div>

                <form method="POST" action="follow-up-process.php" id="fuForm">
                    <?= csrf_field() ?>
                    <input type="hidden" name="mode" value="<?= $mode ?>">
                    <input type="hidden" name="follow_up_id" value="<?= (int) $pre['follow_up_id'] ?>">
                    <input type="hidden" name="appointment_id" value="<?= (int) $pre['appointment_id'] ?>">
                    <input type="hidden" name="lab_request_id" value="<?= (int) $pre['lab_request_id'] ?>">
                    <input type="hidden" name="patient_id" id="fuPatientId" value="<?= (int) ($pre['patient']['id'] ?? 0) ?>">
                    <input type="hidden" name="slot_start" id="fuSlot" value="">

                    <div class="fu-steps">
                        <div>
                            <div class="fu-lbl"><span>1</span>Patient</div>
                            <div id="fuPatientBox" <?= $pre['patient'] ? '' : ' hidden' ?> class="fu-pt">
                                <div class="fu-av" id="fuPtAv"><?= $h($pre['patient']['initials'] ?? '') ?></div>
                                <div><b id="fuPtName"><?= $h($pre['patient']['name'] ?? '') ?></b><small id="fuPtInfo"><?= $h($pre['patient']['info'] ?? '') ?></small>
                                    <?php if ($pre['visit']): ?><small><?= $h($pre['visit']) ?></small><?php endif; ?></div>
                                <?php if (!$pre['patient'] || ($mode === 'book' && !$pre['appointment_id'])): ?><button type="button" class="fu-link" id="fuPtChange">Change</button><?php endif; ?>
                            </div>
                            <div class="fu-find" id="fuFindBox" <?= $pre['patient'] ? ' hidden' : '' ?>>
                                <input type="text" data-search-box id="fuFind" placeholder="Patient name or mobile no." autocomplete="off" aria-label="Find the patient">
                                <div class="fu-drop" id="fuDrop" hidden></div>
                            </div>
                            <p class="fu-warn" id="fuActive" hidden></p>

                            <div class="fu-lbl fu-gap"><span>2</span>Day</div>
                            <div class="fu-quick" id="fuQuick">
                                <button type="button" data-days="7">1 week</button>
                                <button type="button" data-days="14">2 weeks</button>
                                <button type="button" data-days="30">1 month</button>
                                <button type="button" data-days="90">3 months</button>
                            </div>
                            <div class="fu-cal">
                                <div class="fu-mh"><button type="button" id="fuPrev" aria-label="Previous month">‹</button><span id="fuMonth"></span><button type="button" id="fuNext" aria-label="Next month">›</button></div>
                                <div class="fu-grid" id="fuGrid"></div>
                            </div>
                            <div class="fu-leg"><span><i class="l-av"></i>On duty — free times</span><span><i class="l-half"></i>Half day</span><span><i class="l-full"></i>Full</span><span><i class="l-leave"></i>On leave</span></div>
                        </div>

                        <div class="fu-right">
                            <div>
                                <div class="fu-lbl"><span>3</span><span class="fu-lbl-t" id="fuDayTitle">Free times</span></div>
                                <div class="fu-sl" id="fuSlots">
                                    <p class="fu-hint">Pick a day on the calendar.</p>
                                </div>
                            </div>
                            <div>
                                <div class="fu-lbl"><span>4</span>Reason</div>
                                <div class="fu-chips">
                                    <?php foreach ($reasonPicks as [$text, $lab]): ?>
                                        <button type="button" class="<?= $lab ? 'is-lab' : '' ?>" data-reason="<?= $h($text) ?>"><?= $h($text) ?></button>
                                    <?php endforeach; ?>
                                </div>
                                <textarea aria-label="Reason for the follow-up" name="reason" id="fuReason" class="fu-ta" maxlength="255" required placeholder="e.g. Review lab results"><?= $h($pre['reason']) ?></textarea>
                                <small class="fu-hint">The patient sees this on their Home page.</small>
                            </div>
                            <div class="fu-sum">
                                <div><b id="fuSumMain">Pick the patient, a day and a time</b><small id="fuSumSub">Follow-up with you<?= $deptName ? ' · ' . $h($deptName) : '' ?> · the patient is notified</small></div>
                                <button type="submit" class="btn btn-primary" id="fuSubmit" disabled>✓ <?= $mode === 'reschedule' ? 'Save new time' : 'Book follow-up' ?></button>
                            </div>
                        </div>
                    </div>
                </form>
            </section>

            <!-- ============ The list ============ -->
            <section class="card follow-up-list-card" id="fuList" <?= $openCard ? ' hidden' : '' ?>>
                <div class="queue-toolbar">
                    <div class="search-field">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="11" cy="11" r="8"></circle>
                            <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                        </svg>
                        <input aria-label="Search patient name" type="text" id="followUpSearchInput" data-search-box placeholder="Search patient name...">
                    </div>
                    <div class="toolbar-filters">
                        <select aria-label="Filter by status" class="filter-select" id="followUpStatusFilter">
                            <option value="all">All Statuses</option>
                            <?php foreach ($statusLabel as $k => $v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <span class="card-subtitle" style="margin-left:auto"><?= count($followUps) ?> follow-up<?= count($followUps) === 1 ? '' : 's' ?></span>
                </div>
                <?php if ($followUps): ?>
                    <div class="table-wrap">
                        <table class="queue-table" id="followUpTable">
                            <thead>
                                <tr>
                                    <th>Patient</th>
                                    <th>Original visit</th>
                                    <th>Follow-up</th>
                                    <th>Reason</th>
                                    <th>Status</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($followUps as $item): ?>
                                    <tr class="followup-row" data-name="<?= $h(strtolower($item['patient'])) ?>" data-status="<?= $h($item['status']) ?>">
                                        <td class="patient-cell"><span class="patient-avatar"><?= $h(strtoupper(mb_substr($item['patient'], 0, 1))) ?></span><?= $h($item['patient']) ?></td>
                                        <td><?= $item['original_visit'] ? $h(date('M j, Y', strtotime($item['original_visit']))) : '—' ?><?php if ($item['orig_ref']): ?><small class="fu-mono"><?= $h($item['orig_ref']) ?></small><?php endif; ?></td>
                                        <td><b><?= $h($item['when']) ?></b><small><?= $h($item['rel']) ?><?= $item['ref'] ? ' · ' . $h($item['ref']) : ($item['status'] === 'scheduled' ? ' · not booked as an appointment' : '') ?></small></td>
                                        <td><?= $h($item['reason']) ?></td>
                                        <td>
                                            <span class="status-pill status-<?= $h($item['status']) ?>"><?= $h($statusLabel[$item['status']] ?? ucfirst($item['status'])) ?></span>
                                            <?php if ($item['off_duty']): ?><small class="fu-offd">You're not on duty that day — reschedule</small><?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($item['status'] === 'scheduled'): ?>
                                                <div class="table-actions">
                                                    <a class="btn-view-consult" href="follow-up.php?reschedule=<?= $item['id'] ?>">Reschedule</a>
                                                    <?php if (!$item['booked']): ?>
                                                        <form method="POST" action="follow-up-update.php" style="display:inline;">
                                                            <?= csrf_field() ?>
                                                            <input type="hidden" name="follow_up_id" value="<?= $item['id'] ?>">
                                                            <input type="hidden" name="action" value="complete">
                                                            <button class="btn-view-consult btn-mark-complete" type="submit">Mark Completed</button>
                                                        </form>
                                                    <?php endif; ?>
                                                    <form method="POST" action="follow-up-update.php" style="display:inline;" onsubmit="return confirm('Cancel this follow-up? The patient is told.');">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="follow_up_id" value="<?= $item['id'] ?>">
                                                        <input type="hidden" name="action" value="cancel">
                                                        <button class="btn-cancel-followup" type="submit">Cancel</button>
                                                    </form>
                                                </div>
                                            <?php else: ?>
                                                <span class="action-complete-text">—</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                <tr id="noFollowUpResults" hidden>
                                    <td colspan="6">
                                        <div class="no-results">
                                            <p>No follow-ups match your search.</p>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="empty-state">
                        <p>No follow-ups yet. Schedule one above, or choose "Follow-up recommended" when you finish a consultation.</p>
                    </div>
                <?php endif; ?>
            </section>

            <footer class="page-footer">
                <p>&copy; <?= date("Y") ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>

    <script>
        window.fuData = <?= json_encode([
                            'today' => date('Y-m-d'),
                            'max' => date('Y-m-d', strtotime('+' . FU_MAX_DAYS_AHEAD . ' days')),
                            'ignore' => $pre['ignore'],
                            'date' => $pre['date'],
                            'slot' => $pre['slot'],
                            'mode' => $mode,
                            'patient' => $pre['patient'],
                        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    </script>
    <script src="../assets/js/doctor-dashboard.js"></script>
    <script src="../assets/js/panel-filters.js"></script>
    <?= lunch_js() /* window.GM_LUNCH (includes/slot_grid.php) */ ?>
    <script src="../assets/js/follow-up.js?v=<?= @filemtime(__DIR__ . '/../assets/js/follow-up.js') ?>"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            bindPanelFilter({
                panels: '.stats-grid .stat-link',
                select: '#followUpStatusFilter',
                param: 'status',
                scrollTo: '.follow-up-list-card'
            });
        });
    </script>
</body>

</html>
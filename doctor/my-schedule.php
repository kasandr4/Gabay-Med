<?php
// doctor/my-schedule.php
// Weekly view of the logged-in doctor's on-duty days, from
// resolve_effective_schedule() (includes/schedule_resolver.php): the
// doctor's own overrides > the admin's published duty calendar
// (doctor_duty_days, 2026-12-08; no date = off duty) - the same
// answer patient/book-appointment.php and staff/walk-in.php get. Originally read-only; now also lets the doctor:
//   - set a same-day/future override on themselves (an emergency, a
//     meeting, etc.) via doctor/my-schedule-actions.php
//   - decide, in the same guided 3-step window, what happens to every
//     patient that change affects (2026-10-10): the system suggests the
//     next open slot, the doctor can pick another, cancel with a reason,
//     or leave it for later. Patients are only told the new time - they
//     don't choose, so no two patients can take the same slot. Anything
//     left for later shows as the reminder at the top ("Resolve now").

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/no_show_policy.php';
require_once '../includes/csrf.php';
require_once '../includes/schedule_conflicts.php';

// See doctor/dashboard.php for why this runs here too - without it, a
// patient who never checked in could keep showing as Upcoming instead of
// No Show if no staff member happened to load check-in.php since then.
run_no_show_sweep($conn);

$doctorFirstName = $_SESSION['first_name'];
$doctorLastName  = $_SESSION['last_name'];
$doctorFullName  = "Dr. " . $doctorFirstName . " " . $doctorLastName;
$doctorInitial   = strtoupper(substr($doctorFirstName, 0, 1));
$doctorId        = (int) $_SESSION['user_id'];

$myConflicts = find_schedule_conflicts_for_doctor($conn, $doctorId);
// Per-date count for the "N to move" line on the day cards + the dates
// listed in the reminder at the top.
$conflictsByDate = [];
foreach ($myConflicts as $c) {
    $d = substr($c['slot_start'], 0, 10);
    if (!isset($conflictsByDate[$d])) {
        $conflictsByDate[$d] = ['count' => 0, 'status' => $c['override_status']];
    }
    $conflictsByDate[$d]['count']++;
}
$overrideStatusLabelsShort = [
    'emergency_leave' => 'Emergency Leave',
    'half_day'         => 'Half Day',
    'training'         => 'Training',
    'meeting'          => 'Meeting',
    'unavailable'      => 'Unavailable',
    'available'        => 'Changed hours',
];

$today = date("F j, Y");
$todayDate = date('Y-m-d');

// --- Figure out which Monday-Sunday week we're showing --------------

// week_offset=0 is the current week, -1 is last week, 1 is next week, etc.
$weekOffset = isset($_GET['week_offset']) ? (int) $_GET['week_offset'] : 0;

// ISO weekday (1 = Monday ... 7 = Sunday), used to find this week's Monday
// regardless of what day it is today.
$isoDayOfWeek = (int) date('N');
$mondayThisWeek = date('Y-m-d', strtotime('-' . ($isoDayOfWeek - 1) . ' days'));
$weekStart = date('Y-m-d', strtotime($mondayThisWeek . ' ' . ($weekOffset >= 0 ? '+' : '') . ($weekOffset * 7) . ' days'));
$weekEnd = date('Y-m-d', strtotime($weekStart . ' +6 days'));

// --- Pull on-duty days for this week -----------------------------------
// Source of truth is the Admin > Doctor Schedules duty calendar:
// doctor_duty_days (the dates the doctor is on duty) combined with any
// doctor_schedule_overrides (one-off exceptions) for a specific date,
// via includes/schedule_resolver.php - the same resolver the Monthly
// Calendar and patient booking both use, so this
// view, the admin calendar, and what patients can book always agree.
require_once '../includes/schedule_resolver.php';

$onDutyDates = [];
$scheduleByDate = [];
$overrideByDate = [];
$overrideStatusOptions = [
    'available'       => 'Available',
    'half_day'        => 'Half Day',
    'emergency_leave' => 'Emergency Leave',
    'training'        => 'Training',
    'meeting'         => 'Meeting',
    'unavailable'     => 'Unavailable',
];
for ($i = 0; $i < 7; $i++) {
    $date = date('Y-m-d', strtotime($weekStart . " +{$i} days"));
    $resolved = resolve_effective_schedule($conn, $doctorId, $date);
    if ($resolved['on_duty']) {
        $onDutyDates[$date] = true;
        $scheduleByDate[$date] = [
            'start'        => $resolved['start'],
            'end'          => $resolved['end'],
            'max_patients' => $resolved['max_patients'],
        ];
    }
    // Pulled separately from resolve_effective_schedule() (which only
    // returns the final resolved outcome) because the "Update
    // Availability" modal needs to know whether an override already
    // exists for this date (to show "Edit"/"Reset" vs "Set Availability")
    // and, if so, prefill its status/hours/reason - same reasoning as
    // buildOverrideWeek() on the admin side.
    $override = get_schedule_override($conn, $doctorId, $date);
    $overrideByDate[$date] = [
        'status'  => $override['status'] ?? 'no_change',
        'start'   => $override['start_time'] ?? null,
        'end'     => $override['end_time'] ?? null,
        'reason'  => $override['reason'] ?? '',
        'notes'   => $override['notes'] ?? '',
    ];
}

// --- Pull this week's appointments (booked or walk-in) ---------------

// One query for the whole week, bucketed by date in PHP below - avoids
// running 7 separate queries. Includes cancelled/no-show rows too (not
// just active ones) since the point of this view is "what happened /
// is happening this week", not just what's still pending.
$appointmentsByDate = [];
$stmt = $conn->prepare(
    "SELECT a.appointment_id, a.slot_start, a.slot_end, a.status,
            a.is_follow_up, a.booking_source,
            u.first_name, u.last_name, u.account_status
     FROM appointments a
     JOIN users u ON u.user_id = a.patient_id
     WHERE a.doctor_id = ? AND DATE(a.slot_start) BETWEEN ? AND ?
     ORDER BY a.slot_start ASC"
);
$stmt->bind_param("iss", $doctorId, $weekStart, $weekEnd);
$stmt->execute();
$result = $stmt->get_result();
while ($row = $result->fetch_assoc()) {
    $date = date('Y-m-d', strtotime($row['slot_start']));
    $appointmentsByDate[$date][] = $row;
}
$stmt->close();

/**
 * Maps a raw appointments.status value to a display label + the
 * existing status-pill CSS modifier class, reusing the same classes
 * already defined for the Follow-up module rather than inventing new
 * colors for the same meanings.
 */
function appointmentStatusDisplay($status)
{
    $map = [
        "pending"   => ["label" => "Upcoming",  "class" => "status-scheduled"],
        "confirmed" => ["label" => "Upcoming",  "class" => "status-scheduled"],
        "completed" => ["label" => "Completed", "class" => "status-completed"],
        "cancelled" => ["label" => "Cancelled", "class" => "status-cancelled"],
        "no_show"   => ["label" => "No Show",   "class" => "status-no-show"],
    ];
    return $map[$status] ?? ["label" => ucfirst($status), "class" => "status-scheduled"];
}

// --- Build the 7 day cards (Monday through Sunday) -------------------

$dayNames = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
$weekDays = [];
for ($i = 0; $i < 7; $i++) {
    $date = date('Y-m-d', strtotime($weekStart . " +{$i} days"));
    $dayAppointments = $appointmentsByDate[$date] ?? [];
    $weekDays[] = [
        "date"          => $date,
        "dayName"       => $dayNames[$i],
        "dayNumber"     => date('j', strtotime($date)),
        "onDuty"        => isset($onDutyDates[$date]),
        "shiftStart"    => $scheduleByDate[$date]['start'] ?? null,
        "shiftEnd"      => $scheduleByDate[$date]['end'] ?? null,
        "maxPatients"   => $scheduleByDate[$date]['max_patients'] ?? null,
        "isToday"       => $date === $todayDate,
        "isPast"        => $date < $todayDate,
        "appointments"  => $dayAppointments,
        "activeCount"   => count(array_filter($dayAppointments, function ($a) {
            return !in_array($a['status'], ['cancelled', 'no_show'], true);
        })),
        "override"      => $overrideByDate[$date],
        "toMove"        => $conflictsByDate[$date]['count'] ?? 0,
    ];
}

$weekRangeLabel = (date('n', strtotime($weekStart)) === date('n', strtotime($weekEnd)))
    ? date('F j', strtotime($weekStart)) . ' – ' . date('j, Y', strtotime($weekEnd))
    : date('F j', strtotime($weekStart)) . ' – ' . date('F j, Y', strtotime($weekEnd));

$onDutyCount = count($onDutyDates);

$current_page = 'my-schedule';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Schedule - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/doctor-schedule.css">
    <link rel="stylesheet" href="../assets/css/booking.css">
    <link rel="stylesheet" href="../assets/css/availability-wizard.css?v=<?= @filemtime(__DIR__ . '/../assets/css/availability-wizard.css') ?>">
</head>

<body>

    <div class="app-shell">

        <?php include 'includes/sidebar.php'; ?>

        <!-- Main content -->
        <main class="main-content">

            <!-- Page header -->
            <header class="page-header">
                <div>
                    <h1>My Schedule</h1>
                    <p class="page-subtitle">Your on-duty days and booked patients for the week.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo htmlspecialchars($today); ?></span>
                    <button type="button" class="btn btn-primary" id="msOpenModalBtn">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path>
                            <line x1="12" y1="9" x2="12" y2="13"></line>
                            <line x1="12" y1="17" x2="12.01" y2="17"></line>
                        </svg>
                        Update Availability
                    </button>
                </div>
            </header>

            <?php if (!empty($myConflicts)): ?>
                <?php
                $pendingCount = count($myConflicts);
                $dateBits = [];
                foreach (array_slice($conflictsByDate, 0, 3, true) as $d => $info) {
                    $dateBits[] = date('D, M j', strtotime($d)) . ' — ' . ($overrideStatusLabelsShort[$info['status']] ?? ucfirst(str_replace('_', ' ', $info['status'])));
                }
                if (count($conflictsByDate) > 3) {
                    $dateBits[] = '+' . (count($conflictsByDate) - 3) . ' more day' . (count($conflictsByDate) - 3 === 1 ? '' : 's');
                }
                ?>
                <div class="aw-alert" id="awPendingAlert">
                    <span class="aw-alert-icon">
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path>
                            <line x1="12" y1="9" x2="12" y2="13"></line>
                            <line x1="12" y1="17" x2="12.01" y2="17"></line>
                        </svg>
                    </span>
                    <div class="aw-alert-text">
                        <strong><?php echo $pendingCount; ?> patient<?php echo $pendingCount === 1 ? ' is' : 's are'; ?> still booked on days you're unavailable</strong>
                        <span><?php echo htmlspecialchars(implode(' · ', $dateBits)); ?>. Move or cancel them so they don't come in for nothing.</span>
                    </div>
                    <button type="button" class="btn btn-primary" id="awResolveBtn">Resolve now</button>
                </div>
            <?php endif; ?>

            <section class="card">
                <div class="card-header schedule-week-header">
                    <div>
                        <h2><?php echo htmlspecialchars($weekRangeLabel); ?></h2>
                        <span class="card-subtitle">
                            <?php echo $onDutyCount; ?> on-duty day<?php echo $onDutyCount === 1 ? '' : 's'; ?> this week
                        </span>
                    </div>
                    <div class="schedule-week-nav">
                        <a class="btn btn-secondary" href="?week_offset=<?php echo $weekOffset - 1; ?>">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <polyline points="15 18 9 12 15 6"></polyline>
                            </svg>
                            Previous
                        </a>
                        <?php if ($weekOffset !== 0): ?>
                            <a class="btn btn-secondary" href="?week_offset=0">This Week</a>
                        <?php endif; ?>
                        <a class="btn btn-secondary" href="?week_offset=<?php echo $weekOffset + 1; ?>">
                            Next
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <polyline points="9 18 15 12 9 6"></polyline>
                            </svg>
                        </a>
                    </div>
                </div>

                <div class="week-schedule-grid">
                    <?php foreach ($weekDays as $day): ?>
                        <a href="#day-<?php echo $day['date']; ?>" class="day-card <?php echo $day['onDuty'] ? 'day-card-on-duty' : 'day-card-off-duty'; ?> <?php echo $day['isToday'] ? 'day-card-today' : ''; ?>">
                            <?php if ($day['isToday']): ?>
                                <span class="day-card-today-badge">Today</span>
                            <?php endif; ?>
                            <span class="day-card-name"><?php echo htmlspecialchars($day['dayName']); ?></span>
                            <span class="day-card-number"><?php echo htmlspecialchars($day['dayNumber']); ?></span>
                            <span class="day-card-status">
                                <?php echo $day['onDuty'] ? 'On Duty' : 'Off Duty'; ?>
                            </span>
                            <?php if ($day['override']['status'] !== 'no_change' && $day['override']['status'] !== 'available'): ?>
                                <span class="aw-day-leave"><?php echo htmlspecialchars($overrideStatusOptions[$day['override']['status']] ?? ''); ?></span>
                            <?php endif; ?>
                            <?php if ($day['onDuty'] && $day['shiftStart'] && $day['shiftEnd']): ?>
                                <span class="day-card-count"><?php echo htmlspecialchars(date('g:i A', strtotime($day['shiftStart'])) . '–' . date('g:i A', strtotime($day['shiftEnd']))); ?></span>
                            <?php endif; ?>
                            <?php if ($day['toMove'] > 0): ?>
                                <span class="aw-day-tomove"><?php echo $day['toMove']; ?> to move</span>
                            <?php elseif ($day['activeCount'] > 0): ?>
                                <span class="day-card-count"><?php echo $day['activeCount']; ?> patient<?php echo $day['activeCount'] === 1 ? '' : 's'; ?></span>
                            <?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </section>

            <!-- Per-day appointment details -->
            <section class="card schedule-details-card">
                <div class="card-header">
                    <div>
                        <h2>Appointment Details</h2>
                        <span class="card-subtitle">Who's booked each day, and their status</span>
                    </div>
                </div>

                <?php foreach ($weekDays as $day): ?>
                    <?php $hasOverride = $day['override']['status'] !== 'no_change'; ?>
                    <div class="schedule-day-block" id="day-<?php echo $day['date']; ?>">
                        <div class="schedule-day-block-header">
                            <h3>
                                <?php echo htmlspecialchars($day['dayName']); ?>,
                                <?php echo htmlspecialchars(date('F j', strtotime($day['date']))); ?>
                                <?php if ($day['isToday']): ?><span class="day-card-today-badge schedule-day-today-badge">Today</span><?php endif; ?>
                            </h3>
                            <span class="status-pill <?php echo $day['onDuty'] ? 'status-scheduled' : 'status-cancelled'; ?>">
                                <?php echo $day['onDuty'] ? 'On Duty' : 'Off Duty'; ?>
                            </span>
                            <?php if ($hasOverride): ?>
                                <span class="status-pill wo-status-pill-<?php echo $day['override']['status']; ?>">
                                    <?php echo htmlspecialchars($overrideStatusOptions[$day['override']['status']] ?? ucfirst($day['override']['status'])); ?>
                                </span>
                            <?php endif; ?>
                            <?php if ($day['onDuty'] && $day['shiftStart'] && $day['shiftEnd']): ?>
                                <span class="card-subtitle">
                                    <?php echo htmlspecialchars(date('g:i A', strtotime($day['shiftStart'])) . ' – ' . date('g:i A', strtotime($day['shiftEnd']))); ?>
                                    <?php if ($day['maxPatients']): ?>
                                        &middot; up to <?php echo (int) $day['maxPatients']; ?> patients
                                    <?php endif; ?>
                                </span>
                            <?php endif; ?>
                            <?php if (!$day['isPast']): ?>
                                <div class="my-schedule-day-actions">
                                    <button type="button" class="btn btn-secondary my-schedule-avail-btn" data-date="<?php echo $day['date']; ?>">
                                        <?php echo $hasOverride ? 'Edit Availability' : 'Update Availability'; ?>
                                    </button>
                                    <?php if ($hasOverride): ?>
                                        <button type="button" class="btn btn-secondary my-schedule-reset-btn" data-date="<?php echo $day['date']; ?>">Reset</button>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                        <?php if ($hasOverride && $day['override']['reason']): ?>
                            <p class="schedule-day-empty">Reason: <?php echo htmlspecialchars($day['override']['reason']); ?></p>
                        <?php endif; ?>

                        <?php if (empty($day['appointments'])): ?>
                            <p class="schedule-day-empty">No appointments <?php echo $day['onDuty'] ? 'booked yet.' : '- not on duty this day.'; ?></p>
                        <?php else: ?>
                            <div class="table-wrap">
                                <table class="records-table">
                                    <thead>
                                        <tr>
                                            <th>Time</th>
                                            <th>Patient</th>
                                            <th>Type</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($day['appointments'] as $appt): ?>
                                            <?php $statusInfo = appointmentStatusDisplay($appt['status']); ?>
                                            <tr>
                                                <td><span class="num"><?php echo htmlspecialchars(date('g:i A', strtotime($appt['slot_start']))); ?></span></td>
                                                <td><?php echo htmlspecialchars($appt['first_name'] . ' ' . $appt['last_name']); ?></td>
                                                <td>
                                                    <?php if ($appt['account_status'] === 'guest'): ?>
                                                        <span class="status-pill status-guest">Guest</span>
                                                    <?php endif; ?>
                                                    <?php if ($appt['booking_source'] === 'walk_in'): ?>
                                                        <span class="status-pill status-walkin">Walk-in</span>
                                                    <?php endif; ?>
                                                    <?php if ($appt['is_follow_up']): ?>
                                                        <span class="tag-followup">Follow-up</span>
                                                    <?php endif; ?>
                                                    <?php if ($appt['account_status'] !== 'guest' && $appt['booking_source'] !== 'walk_in' && !$appt['is_follow_up']): ?>
                                                        <span class="schedule-type-plain">Regular</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td><span class="status-pill <?php echo $statusInfo['class']; ?>"><?php echo $statusInfo['label']; ?></span></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </section>

            <footer class="page-footer">
                <p>&copy; <?php echo date("Y"); ?> GabayMed Hospital Management System</p>
            </footer>

        </main>
    </div>

    <!-- Update Availability - guided 3-step window (2026-10-10).
         Step 1 when & why -> step 2 what happens to each affected
         patient -> step 3 review. Nothing is saved until Confirm.
         Logic: assets/js/doctor-availability-wizard.js -->
    <div class="aw-backdrop" id="awBackdrop" hidden>
        <div class="aw-modal" role="dialog" aria-modal="true" aria-labelledby="awTitle">
            <div class="aw-head">
                <h3 id="awTitle">Update Availability</h3>
                <button type="button" class="um-modal-close" id="awClose" aria-label="Close">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <line x1="18" y1="6" x2="6" y2="18"></line>
                        <line x1="6" y1="6" x2="18" y2="18"></line>
                    </svg>
                </button>
            </div>

            <ol class="aw-steps" id="awSteps">
                <li data-step="1"><i>1</i><span>When &amp; why</span></li>
                <li data-step="2"><i>2</i><span>Affected patients</span></li>
                <li data-step="3"><i>3</i><span>Review &amp; confirm</span></li>
            </ol>

            <p class="aw-error" id="awError" hidden></p>

            <!-- Step 1 -->
            <div class="aw-body" data-panel="1">
                <div class="aw-grid2">
                    <label class="aw-field"><span>From</span>
                        <input type="date" id="awFrom">
                    </label>
                    <label class="aw-field"><span>To <small>(optional, up to 31 days)</small></span>
                        <input type="date" id="awTo">
                    </label>
                </div>

                <p class="aw-label">Status</p>
                <div class="aw-chips" id="awStatusChips">
                    <button type="button" class="aw-chip" data-status="emergency_leave"><b>Emergency leave</b><small>Not available all day</small></button>
                    <button type="button" class="aw-chip" data-status="half_day"><b>Half day</b><small>Set the hours you'll be in</small></button>
                    <button type="button" class="aw-chip" data-status="training"><b>Training</b><small>Away all day</small></button>
                    <button type="button" class="aw-chip" data-status="meeting"><b>Meeting</b><small>Away all day</small></button>
                    <button type="button" class="aw-chip" data-status="unavailable"><b>Unavailable</b><small>Other reason, all day</small></button>
                    <button type="button" class="aw-chip" data-status="available"><b>Change my hours</b><small>On duty, different hours</small></button>
                </div>

                <div class="aw-grid2" id="awHours" hidden>
                    <label class="aw-field"><span id="awStartLabel">In from</span>
                        <input type="time" id="awStart">
                    </label>
                    <label class="aw-field"><span id="awEndLabel">Until</span>
                        <input type="time" id="awEnd">
                    </label>
                </div>

                <label class="aw-field aw-mt"><span>Reason <small>(saved in your schedule and the reschedule history)</small></span>
                    <input type="text" id="awReason" maxlength="255" placeholder="e.g., Family emergency, feeling unwell...">
                </label>
                <label class="aw-field aw-mt"><span>Notes <small>(optional)</small></span>
                    <textarea id="awNotes" rows="2" placeholder="Optional additional detail..."></textarea>
                </label>

                <div class="aw-impact" id="awImpact" hidden></div>
            </div>

            <!-- Step 2 -->
            <div class="aw-body" data-panel="2" hidden>
                <div class="aw-bar">
                    <span>The system picked each patient's next open slot, keeping their order and time of day where it can. Change any of them, or cancel.</span>
                    <button type="button" class="btn btn-secondary aw-btn-sm" id="awAutoAll">Auto-pick for all</button>
                </div>
                <div class="aw-table-wrap">
                    <table class="aw-table">
                        <thead>
                            <tr>
                                <th>Patient</th>
                                <th>Booked for</th>
                                <th>What to do</th>
                                <th>New time</th>
                            </tr>
                        </thead>
                        <tbody id="awRows"></tbody>
                    </table>
                </div>
                <p class="aw-hint" id="awRowsHint"></p>
            </div>

            <!-- Step 3 -->
            <div class="aw-body" data-panel="3" hidden>
                <div class="aw-sum" id="awSummary"></div>
                <ul class="aw-list" id="awSummaryList"></ul>
                <p class="aw-label aw-mt">What happens when you confirm</p>
                <ul class="aw-list aw-list-muted" id="awWhatHappens"></ul>
            </div>

            <!-- Result -->
            <div class="aw-body" data-panel="done" hidden>
                <div class="aw-done" id="awDone"></div>
            </div>

            <div class="aw-foot">
                <button type="button" class="btn btn-secondary" id="awBack">Back</button>
                <div class="aw-foot-right">
                    <button type="button" class="btn btn-secondary" id="awLater" hidden>Save leave, handle patients later</button>
                    <button type="button" class="btn btn-primary" id="awNext">Next</button>
                </div>
            </div>
        </div>
    </div>

    <script src="../assets/js/doctor-dashboard.js"></script>
    <script>
        // Shared by doctor-availability-wizard.js - it POSTs to
        // doctor/my-schedule-actions.php.
        window.msCsrfToken = <?php echo json_encode(csrf_token()); ?>;
        window.msTodayDate = <?php echo json_encode($todayDate); ?>;
    </script>
    <script src="../assets/js/doctor-availability-wizard.js?v=<?= @filemtime(__DIR__ . '/../assets/js/doctor-availability-wizard.js') ?>"></script>
</body>

</html>
<?php
// admin/doctor-schedule.php
// Module — Doctor Schedule Management.
//
// DUTY CALENDAR ONLY (2026-12-08): the schedule is date-based, like the
// hospital's printed monthly duty sheet. A doctor is on duty only on the
// dates set here (doctor_duty_days); the old weekly roster
// (doctor_weekly_schedules, its "Set Up New Period" builder, Edit /
// Deactivate / Archive and admin/doctor-schedule-actions.php) is gone - its
// rows were converted to dates by scripts/migrate-weekly-to-duty-days.php
// and the table is kept only for history. Tabs:
//   * Monthly Calendar (default) - every doctor in one calendar, with
//     department chips, a doctor list, pop-ups, a day summary and Print
//     (admin/duty-calendar-print.php).
//   * Set up by doctor - click one doctor's duty days for a month, then
//     Publish (admin/duty-calendar-ajax.php).
//   * Reschedule History - read-only.
// Both calendar tabs are drawn by assets/js/duty-calendar.js from one JSON
// request per month. Who is on duty on a date is decided in ONE place,
// includes/schedule_resolver.php (the doctor's own leave / hours > the duty
// dates > off). Reminder: from the 20th, OPD doctors with no duty dates next
// month are listed at the top (dc_next_month_missing(), includes/duty_calendar.php).
// (The old `duty_schedule` table holds legacy demo rows only; nothing reads it.)

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/duty_calendar.php';

$today = date("F j, Y");
$todayDate = date('Y-m-d');

// ---- Doctor roster (Set up by doctor link + Reschedule History filter) ----
$doctors = [];
$result = $conn->query(
    "SELECT u.user_id, u.first_name, u.last_name, u.status, d.department_name
     FROM users u
     LEFT JOIN departments d ON d.department_id = u.department_id
     WHERE u.role = 'doctor'
     ORDER BY u.last_name, u.first_name"
);
while ($row = $result->fetch_assoc()) {
    $doctors[$row['user_id']] = [
        'name'       => 'Dr. ' . $row['first_name'] . ' ' . $row['last_name'],
        'department' => $row['department_name'] ?? 'No department',
        'status'     => $row['status'] === 'active' ? 'active' : 'deactivated',
    ];
}

// ---- Selected doctor (Set up by doctor) ------------------------------------
// ?doctor_id= (old ?rs_doctor_id= links still work).
$selectedDoctorId = isset($_GET['doctor_id']) ? (int) $_GET['doctor_id'] : (isset($_GET['rs_doctor_id']) ? (int) $_GET['rs_doctor_id'] : 0);
$doctorGiven = isset($doctors[$selectedDoctorId]);
if (!$doctorGiven) {
    $selectedDoctorId = $doctors ? array_key_first($doctors) : 0;
}

// ---- Month of the two calendar tabs (?month=YYYY-MM, default this month) --
$dcMonth = (string) ($_GET['month'] ?? '');
if (!preg_match('/^(20\d{2})-(0[1-9]|1[0-2])$/', $dcMonth)) {
    // Old links: ?month_offset=N months from now.
    $dcMonth = date('Y-m', strtotime(date('Y-m-01') . ' ' . (int) ($_GET['month_offset'] ?? 0) . ' months'));
}

// ---- Next month's schedule reminder (from the 20th) -----------------------
$nextMonthMissing = dc_next_month_missing($conn);

// Tabs: calendar (default) | setup | history. Old ?tab=monthly / ?tab=recurring
// links open the calendar; a link with only ?doctor_id= (e.g. "Open in
// Doctor Schedules" on a doctor's record) opens that doctor's month in Set
// up by doctor.
$tabParam = (string) ($_GET['tab'] ?? '');
$activeTab = in_array($tabParam, ['calendar', 'setup', 'history'], true) ? $tabParam
    : ($tabParam === '' && $doctorGiven ? 'setup' : 'calendar');

// =========================================================================
// Reschedule History tab (REAL, read-only)
// -------------------------------------------------------------------------
// Replaces the old Weekly Overrides tab (2026-07-27). That tab let admin
// create/edit/reset a doctor's doctor_schedule_overrides row directly -
// fully duplicating what a doctor can already do themselves from
// doctor/my-schedule.php's Update Availability modal. Rather than keep
// two write paths to the same table, admin's view here is now read-only:
// every doctor-initiated reschedule, logged by
// doctor/my-schedule-actions.php's `reschedule` action into
// appointment_reschedule_history (see
// appointment_reschedule_history_migration.sql). No writes happen from
// this tab at all.


// Optional doctor filter (0 = all doctors) - independent of the Monthly
// Schedule tab's selected doctor, same pattern the old Weekly Overrides
// tab used for its own doctor selector.
$historyDoctorId = isset($_GET['history_doctor_id']) ? (int) $_GET['history_doctor_id'] : 0;
if ($historyDoctorId !== 0 && !isset($doctors[$historyDoctorId])) {
    $historyDoctorId = 0;
}

$rescheduleHistoryRows = [];
if ($historyDoctorId !== 0) {
    $stmt = $conn->prepare(
        "SELECT h.history_id, h.old_slot_start, h.old_slot_end, h.new_slot_start, h.new_slot_end,
                h.emergency_reason, h.changed_at,
                doc.first_name AS doc_first, doc.last_name AS doc_last,
                pat.first_name AS pat_first, pat.last_name AS pat_last
         FROM appointment_reschedule_history h
         JOIN users doc ON doc.user_id = h.doctor_id
         JOIN appointments a ON a.appointment_id = h.appointment_id
         JOIN users pat ON pat.user_id = a.patient_id
         WHERE h.doctor_id = ?
         ORDER BY h.changed_at DESC"
    );
    $stmt->bind_param("i", $historyDoctorId);
    $stmt->execute();
    $rescheduleHistoryRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
} else {
    $result = $conn->query(
        "SELECT h.history_id, h.old_slot_start, h.old_slot_end, h.new_slot_start, h.new_slot_end,
                h.emergency_reason, h.changed_at,
                doc.first_name AS doc_first, doc.last_name AS doc_last,
                pat.first_name AS pat_first, pat.last_name AS pat_last
         FROM appointment_reschedule_history h
         JOIN users doc ON doc.user_id = h.doctor_id
         JOIN appointments a ON a.appointment_id = h.appointment_id
         JOIN users pat ON pat.user_id = a.patient_id
         ORDER BY h.changed_at DESC"
    );
    $rescheduleHistoryRows = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
}

$current_page = 'doctor-schedule';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Doctor Schedules - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
    <link rel="stylesheet" href="../assets/css/doctor-schedule.css">
    <link rel="stylesheet" href="../assets/css/admin-list.css"><!-- View day panel look -->
    <link rel="stylesheet" href="../assets/css/doctor-availability.css"><!-- View day panel -->
    <link rel="stylesheet" href="../assets/css/duty-calendar.css">
    <link rel="stylesheet" href="../assets/css/emergency-handover.css?v=<?= @filemtime(__DIR__ . '/../assets/css/emergency-handover.css') ?>"><!-- emergency hand-over (2026-12-12) -->
    <style>
        .ds-tab-count {
            display: inline-block;
            min-width: 20px;
            padding: 0 6px;
            margin-left: 4px;
            border-radius: 999px;
            background: var(--bg, var(--gm-n-75));
            font-size:12px;
            font-weight: 700;
            text-align: center;
        }

        .dc-remind {
            display: flex;
            gap: 10px;
            align-items: flex-start;
            margin: 0 0 18px;
            padding: 12px 16px;
            border: 1px solid var(--gm-amber-200);
            background: var(--gm-warm-50);
            color: var(--gm-amber-700);
            border-radius: 12px;
            font-size: 14px;
        }

        .dc-remind svg {
            flex: none;
            margin-top: 1px;
        }

        .dc-remind a {
            color: var(--gm-primary-700);
            font-weight: 700;
            white-space: nowrap;
        }

        @media (max-width: 760px) {

            /* Every tab visible on a phone - no sideways scrolling. The tabs
               stack full width so no label has to wrap (2026-12-14). */
            .ds-tabs {
                display: grid !important;
                grid-template-columns: minmax(0, 1fr);
                width: 100%;
                overflow: visible !important;
            }

            .ds-tab-btn {
                white-space: nowrap !important;
                justify-content: center;
                text-align: center;
                padding: 10px 12px !important;
                font-size: 13px !important;
                line-height: 1.25;
                font-weight: 600;
            }
        }

        .ds-editor-hint a,
        .wo-intro-banner a,
        .ds-warning-banner a {
            color: var(--teal-dark, var(--gm-primary-700));
            font-weight: 700;
        }
    </style>
</head>

<body>

    <div class="app-shell">

        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content">

            <header class="page-header">
                <div>
                    <h1>Doctor Schedules</h1>
                    <p class="page-subtitle">Monthly duty schedule per doctor. Updated once a month, not week to week.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo htmlspecialchars($today); ?></span>
                </div>
            </header>

            <?php if ($nextMonthMissing): ?>
                <div class="dc-remind" role="status">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>
                    <span><strong>Next month's schedule isn't set for:</strong> <?php echo htmlspecialchars(implode(', ', $nextMonthMissing['doctors'])); ?>.
                        Patients see "No available dates yet" for them in <?php echo htmlspecialchars($nextMonthMissing['label']); ?>.
                        <a href="?tab=setup&month=<?php echo htmlspecialchars($nextMonthMissing['month']); ?>">Set up <?php echo htmlspecialchars($nextMonthMissing['label']); ?> &rarr;</a></span>
                </div>
            <?php endif; ?>

            <!-- Schedule view tabs (2026-12-08: duty calendar only) -->
            <div class="ds-tabs" role="tablist" aria-label="Schedule view">
                <a href="?tab=calendar&month=<?php echo $dcMonth; ?>" data-dc-tablink
                    class="ds-tab-btn <?php echo $activeTab === 'calendar' ? 'active' : ''; ?>"
                    role="tab" aria-selected="<?php echo $activeTab === 'calendar' ? 'true' : 'false'; ?>">
                    Monthly Calendar
                </a>
                <a href="?tab=setup&month=<?php echo $dcMonth; ?>&doctor_id=<?php echo $selectedDoctorId; ?>" data-dc-tablink
                    class="ds-tab-btn <?php echo $activeTab === 'setup' ? 'active' : ''; ?>"
                    role="tab" aria-selected="<?php echo $activeTab === 'setup' ? 'true' : 'false'; ?>">
                    Set up by doctor
                </a>
                <a href="?tab=history&history_doctor_id=<?php echo $historyDoctorId; ?>"
                    class="ds-tab-btn <?php echo $activeTab === 'history' ? 'active' : ''; ?>"
                    role="tab" aria-selected="<?php echo $activeTab === 'history' ? 'true' : 'false'; ?>">
                    Reschedule History <span class="ds-tab-count"><?php echo count($rescheduleHistoryRows); ?></span>
                </a>
            </div>

            <!-- Duty calendar root: assets/js/duty-calendar.js draws both calendar tabs -->
            <?php if ($activeTab === 'calendar' || $activeTab === 'setup'): ?>
                <div id="dcApp" hidden
                    data-endpoint="duty-calendar-ajax.php"
                    data-print="duty-calendar-print.php"
                    data-csrf="<?php echo htmlspecialchars(csrf_token()); ?>"
                    data-tab="<?php echo $activeTab; ?>"
                    data-month="<?php echo htmlspecialchars($dcMonth); ?>"
                    data-doctor="<?php echo (int) $selectedDoctorId; ?>"></div>
            <?php endif; ?>

            <!-- ===================== Monthly Calendar (all doctors) ===================== -->
            <div class="ds-tab-panel <?php echo $activeTab === 'calendar' ? 'active' : ''; ?>" id="ds-tab-panel-calendar" role="tabpanel">
                <?php if ($activeTab === 'calendar'): ?>
                    <section class="card dc-card dc-all">
                        <div class="dc-bar">
                            <div>
                                <h2 id="dcAllTitle"><?php echo htmlspecialchars(date('F Y', strtotime($dcMonth . '-01'))); ?></h2>
                                <span class="card-subtitle">Doctors' schedule of duties · all departments</span>
                            </div>
                            <div class="dc-actions">
                                <div class="dc-mnav">
                                    <button type="button" class="dc-navbtn" id="dcPrev" aria-label="Previous month">‹</button>
                                    <select class="dc-btn" id="dcMonth" aria-label="Month"></select>
                                    <button type="button" class="dc-navbtn" id="dcNext" aria-label="Next month">›</button>
                                </div>
                                <a class="dc-btn" id="dcPrint" href="duty-calendar-print.php?month=<?php echo htmlspecialchars($dcMonth); ?>" target="_blank" rel="noopener"><span aria-hidden="true">🖨</span> Print</a>
                                <a class="dc-btn dc-btn-p" href="?tab=setup&month=<?php echo htmlspecialchars($dcMonth); ?>" data-dc-tablink>Edit schedules</a>
                            </div>
                        </div>
                        <div class="dc-chips" id="dcChips" aria-label="Department"></div>
                        <div class="dc-layout all">
                            <div>
                                <div class="dc-cal" id="dcAllCal"></div>
                                <div class="dc-legend">
                                    <span class="k"><span class="dc-dr" style="color:var(--gm-blue-700);pointer-events:none"><span class="dot"></span>JB-IM</span> code-department, 8 AM–5 PM (names in the list)</span>
                                    <span class="k"><span class="dc-dr full" style="color:var(--gm-blue-700);pointer-events:none"><span class="dot"></span>JB</span> fully booked</span>
                                    <span class="k"><span class="dc-dr leave" style="color:var(--gm-blue-700);pointer-events:none">JB</span> on leave</span>
                                    <span class="k"><span style="display:inline-block;width:22px;height:3px;background:var(--gm-amber-400)"></span> an OPD department (IM, OB, PEDIA, PULMO) has no doctor that day</span>
                                </div>
                            </div>
                            <aside class="dc-side">
                                <div class="dc-box">
                                    <h3>Doctors</h3>
                                    <p class="dc-small" style="margin-bottom:10px">Click a name to highlight their days. Click it again to clear.</p>
                                    <div class="dc-dl" id="dcDocList"></div>
                                </div>
                            </aside>
                        </div>
                    </section>
                <?php endif; ?>
            </div>

            <!-- ===================== Set up by doctor ===================== -->
            <div class="ds-tab-panel <?php echo $activeTab === 'setup' ? 'active' : ''; ?>" id="ds-tab-panel-setup" role="tabpanel">
                <?php if ($activeTab === 'setup'): ?>
                    <section class="card dc-card">
                        <div class="dc-bar">
                            <div class="dc-left">
                                <div class="dc-field"><label for="dcDoctor">Doctor</label><select id="dcDoctor"></select></div>
                                <div class="dc-field"><label for="dcMonth">Month</label>
                                    <div class="dc-mnav">
                                        <button type="button" class="dc-navbtn" id="dcPrev" aria-label="Previous month">‹</button>
                                        <select id="dcMonth"></select>
                                        <button type="button" class="dc-navbtn" id="dcNext" aria-label="Next month">›</button>
                                    </div>
                                </div>
                            </div>
                            <div class="dc-actions">
                                <button type="button" class="dc-btn" id="dcCopy">Copy last month's days</button>
                                <button type="button" class="dc-btn" id="dcClear">Clear month</button>
                                <button type="button" class="dc-btn dc-btn-p" id="dcPublish">Publish <span id="dcPublishLbl"><?php echo htmlspecialchars(date('M Y', strtotime($dcMonth . '-01'))); ?></span></button>
                            </div>
                        </div>
                        <p class="dc-status" id="dcSetupStatus" aria-live="polite"></p>
                        <div class="dc-layout">
                            <div>
                                <div class="dc-cal dc-ed" id="dcSetupCal"></div>
                                <div class="dc-legend">
                                    <span class="k"><i class="sw" style="background:var(--gm-primary-50);box-shadow:inset 0 0 0 2px var(--gm-primary)"></i>On duty · 8 AM – 5 PM</span>
                                    <span class="k"><i class="sw" style="background:var(--gm-red-50)"></i>On leave (the doctor's own leave)</span>
                                    <span class="k"><i class="sw" style="outline:3px solid var(--gm-amber-400);outline-offset:-3px"></i>Selected (options on the right)</span>
                                    <span class="k">Past days are locked once the month is published</span>
                                </div>
                            </div>
                            <aside class="dc-side">
                                <div class="dc-box">
                                    <h3>Repeat every week</h3>
                                    <div class="dc-wk" id="dcWeek"></div>
                                    <p class="dc-small" style="margin-top:10px">Tap a weekday to add or remove all of them this month. Then click single days to adjust.</p>
                                </div>
                                <div class="dc-box">
                                    <h3 id="dcSelTitle">Selected day</h3>
                                    <div id="dcSelBody"></div>
                                </div>
                                <div class="dc-box">
                                    <h3>This month</h3>
                                    <div class="dc-kv"><span>Days on duty</span><b id="dcSumDays">0</b></div>
                                    <div class="dc-kv"><span>Leave days</span><b id="dcSumLeave">0</b></div>
                                    <div class="dc-kv" id="dcSumGapRow"><span>Days with no <span id="dcSumDept"></span> doctor</span><b id="dcSumGap">0</b></div>
                                </div>
                            </aside>
                        </div>
                    </section>
                <?php endif; ?>
            </div>

            <!-- ===================== Reschedule History tab ===================== -->
            <div class="ds-tab-panel <?php echo $activeTab === 'history' ? 'active' : ''; ?>" id="ds-tab-panel-history" role="tabpanel">

                <div class="wo-intro-banner">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="12" cy="12" r="10"></circle>
                        <polyline points="12 6 12 12 16 14"></polyline>
                    </svg>
                    <span>Read-only. Every doctor-initiated appointment reschedule is logged here automatically when a doctor moves one of their own patients from <strong>My Schedule</strong> - admin no longer sets overrides directly; that's the doctor's own call.</span>
                </div>

                <!-- Doctor filter -->
                <section class="card">
                    <div class="card-header schedule-week-header">
                        <div>
                            <h2>Filter by Doctor</h2>
                            <span class="card-subtitle">Optional - defaults to every doctor</span>
                        </div>
                        <div class="schedule-week-nav">
                            <select class="filter-select" id="historyDoctorSelect" aria-label="Filter by doctor">
                                <option value="0" <?php echo $historyDoctorId === 0 ? 'selected' : ''; ?>>All Doctors</option>
                                <?php foreach ($doctors as $docId => $doc): ?>
                                    <option value="<?php echo $docId; ?>" <?php echo $docId === $historyDoctorId ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($doc['name']); ?> — <?php echo htmlspecialchars($doc['department']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </section>

                <section class="card">
                    <div class="card-header">
                        <div>
                            <h2><?php echo count($rescheduleHistoryRows); ?> Reschedule<?php echo count($rescheduleHistoryRows) === 1 ? '' : 's'; ?> Logged</h2>
                            <span class="card-subtitle">Every time a doctor moved one of their own patients, most recent first</span>
                        </div>
                    </div>

                    <?php if (empty($rescheduleHistoryRows)): ?>
                        <p class="schedule-day-empty" style="padding: 0 20px 20px;">No doctor-initiated reschedules have been logged yet<?php echo $historyDoctorId !== 0 ? ' for this doctor' : ''; ?>.</p>
                    <?php else: ?>
                        <div class="table-wrap">
                            <div class="list-search list-search-inset">
                                <input type="text" data-search-box data-list-search="#dsHistoryTable" placeholder="Search patient, doctor or reason..." aria-label="Search patient, doctor or reason">
                            </div>
                            <table class="records-table" id="dsHistoryTable">
                                <thead>
                                    <tr>
                                        <th>Doctor</th>
                                        <th>Patient</th>
                                        <th>Old Schedule</th>
                                        <th>New Schedule</th>
                                        <th>Emergency Reason</th>
                                        <th data-filter-date>Date Changed</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($rescheduleHistoryRows as $r): ?>
                                        <tr>
                                            <td>Dr. <?php echo htmlspecialchars($r['doc_first'] . ' ' . $r['doc_last']); ?></td>
                                            <td><?php echo htmlspecialchars($r['pat_first'] . ' ' . $r['pat_last']); ?></td>
                                            <td><span class="num"><?php echo htmlspecialchars(date('M j, Y g:i A', strtotime($r['old_slot_start']))); ?></span></td>
                                            <td><span class="num"><?php echo htmlspecialchars(date('M j, Y g:i A', strtotime($r['new_slot_start']))); ?></span></td>
                                            <td><?php echo htmlspecialchars($r['emergency_reason']); ?></td>
                                            <td><span class="num"><?php echo htmlspecialchars(date('M j, Y g:i A', strtotime($r['changed_at']))); ?></span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>

            </div>
            <!-- =================== /Reschedule History tab ==================== -->

            <footer class="page-footer">
                <p>&copy; <?php echo date("Y"); ?> GabayMed Hospital Management System</p>
            </footer>

        </main>
    </div>

    <!-- View day: the doctor's day panel, shared with the front desk
         (assets/js/doctor-day-panel.js), read-only here via admin/doctor-day-ajax.php -->
    <div class="al-panel-backdrop dv-backdrop" id="dvPanel" hidden data-endpoint="doctor-day-ajax.php" data-checkin="" data-open-doctor="0" data-open-date="">
        <div class="al-panel dv-panel" role="dialog" aria-modal="true" aria-labelledby="dvTitle">
            <header class="al-panel-head dv-head">
                <div class="al-avatar dv-avatar" id="dvAvatar" aria-hidden="true"></div>
                <div class="al-panel-headtext">
                    <h2 class="al-panel-title" id="dvTitle">Doctor's day</h2>
                    <div class="al-panel-sub" id="dvSub"></div>
                    <div class="al-facts" id="dvFacts" hidden></div>
                </div>
                <div class="al-panel-actions" id="dvActions"></div>
                <button type="button" class="al-panel-close" data-dv-close aria-label="Close"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg></button>
            </header>
            <div class="al-panel-body dv-body" id="dvBody" aria-live="polite"></div>
        </div>
    </div>
    <div class="dv-toast" id="dvToast" role="status" hidden></div>

    <script src="../assets/js/doctor-dashboard.js"></script>
    <script>
        // Reschedule History tab's doctor filter - plain GET navigation,
        // no fetch()/modal needed since this tab is read-only.
        (function() {
            const select = document.getElementById('historyDoctorSelect');
            if (!select) return;
            select.addEventListener('change', function() {
                window.location.href = '?tab=history&history_doctor_id=' + encodeURIComponent(select.value);
            });
        })();
    </script>

    <script src="../assets/js/list-search.js"></script>
    <script src="../assets/js/doctor-day-panel.js"></script>
    <script src="../assets/js/emergency-handover.js?v=<?= @filemtime(__DIR__ . '/../assets/js/emergency-handover.js') ?>"></script>
    <script src="../assets/js/duty-calendar.js?v=20261208b"></script>
</body>

</html>

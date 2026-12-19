<?php
// doctor/dashboard.php

require_once '../includes/auth_guard.php';
require_once '../config/db.php'; // provides $conn (mysqli connection)
require_once '../includes/surgery.php';
redirect_surgeon_to_surgery_schedule($conn); // surgeons: Surgery Schedule instead (2026-10-16)
require_role('doctor');
require_once '../includes/no_show_policy.php';

// The 30-minute no-show sweep previously only ran from staff/check-in.php
// and staff/walk-in.php, so a doctor's own dashboard (No Shows stat, Recent
// Activity) could show stale statuses if no staff member had loaded either
// of those pages recently. Idempotent by design, safe to call here too.
run_no_show_sweep($conn);

// Logged-in doctor's info comes from the session (set during login).
$doctorId        = $_SESSION['user_id']; // assumes user_id is stored in session at login
$doctorFirstName = $_SESSION['first_name'];
$doctorLastName  = $_SESSION['last_name'];
$doctorFullName  = "Dr. " . $doctorFirstName . " " . $doctorLastName;
$doctorInitial   = strtoupper(substr($doctorFirstName, 0, 1));

// Doctor's specialty/department, pulled from users -> departments.
$specialtyStmt = $conn->prepare(
    "SELECT d.department_name
     FROM users u
     LEFT JOIN departments d ON d.department_id = u.department_id
     WHERE u.user_id = ?"
);
$specialtyStmt->bind_param("i", $doctorId);
$specialtyStmt->execute();
$specialtyRow    = $specialtyStmt->get_result()->fetch_assoc();
$doctorSpecialty = $specialtyRow['department_name'] ?? 'General Medicine';
$specialtyStmt->close();

$today    = date("F j, Y");
$todaySql = date("Y-m-d");

// ===================== TODAY'S QUEUE =====================
// Only checked-in patients appear here: arrived (checked_in_at set by the
// front desk or a walk-in) and not yet seen (still pending/confirmed).
//
// FIXED 2026-09-24: this used to be "status = 'confirmed' today", which
// also counted patients who had booked online (bookings are created as
// 'confirmed') but hadn't arrived yet - so the list and the Waiting
// Patients card below overstated the queue, and disagreed with Today's
// Queue (todays-queue.php), which has always required checked_in_at.
// Both now use the same rule, so the card and the page it opens match.
$queueStmt = $conn->prepare(
    "SELECT a.appointment_id, a.slot_start, u.first_name, u.last_name, d.department_name
     FROM appointments a
     INNER JOIN users u ON u.user_id = a.patient_id
     INNER JOIN departments d ON d.department_id = a.department_id
     WHERE a.doctor_id = ?
       AND DATE(a.slot_start) = ?
       AND a.status IN ('pending', 'confirmed')
       AND a.checked_in_at IS NOT NULL
     ORDER BY a.slot_start ASC"
);
$queueStmt->bind_param("is", $doctorId, $todaySql);
$queueStmt->execute();
$queueRows = $queueStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$queueStmt->close();

// Emergency hand-over (2026-12-12): "Covering for Dr. A" on patients handed to me.
require_once '../includes/doctor_emergency.php';
$covering = de_covering_for($conn, array_column($queueRows, 'appointment_id'));
$queue = array_map(function ($row) use ($covering) {
    return [
        "cover"      => $covering[(int) $row['appointment_id']] ?? null,
        "appointment_id" => (int) $row['appointment_id'],
        "name"       => $row['first_name'] . " " . $row['last_name'],
        "time"       => date("g:i A", strtotime($row['slot_start'])),
        "department" => $row['department_name'],
        "status"     => "checked-in",
    ];
}, $queueRows);

// ===================== STATS =====================

// Patients Seen Today — completed appointments today for this doctor.
$seenStmt = $conn->prepare(
    "SELECT COUNT(*) AS total FROM appointments
     WHERE doctor_id = ? AND DATE(slot_start) = ? AND status = 'completed'"
);
$seenStmt->bind_param("is", $doctorId, $todaySql);
$seenStmt->execute();
$patientsSeenToday = (int) $seenStmt->get_result()->fetch_assoc()['total'];
$seenStmt->close();

// Waiting Patients — checked-in (confirmed) appointments today, not yet seen.
// This mirrors the Today's Queue count above.
$waitingPatients = count($queue);

// Current Confined Patients — this doctor's confinements with no discharge yet.
// discharge_date IS NULL - the same rule confined-patients.php (where this
// card leads) and the rest of the app use for "still confined".
$confinedStmt = $conn->prepare(
    "SELECT COUNT(*) AS total FROM confinements
     WHERE attending_doctor_id = ? AND discharge_date IS NULL"
);
$confinedStmt->bind_param("i", $doctorId);
$confinedStmt->execute();
$currentConfined = (int) $confinedStmt->get_result()->fetch_assoc()['total'];
$confinedStmt->close();

// No Shows — today's no-show appointments for this doctor.
$noShowStmt = $conn->prepare(
    "SELECT COUNT(*) AS total FROM appointments
     WHERE doctor_id = ? AND DATE(slot_start) = ? AND status = 'no_show'"
);
$noShowStmt->bind_param("is", $doctorId, $todaySql);
$noShowStmt->execute();
$noShows = (int) $noShowStmt->get_result()->fetch_assoc()['total'];
$noShowStmt->close();

// CLICKABLE (2026-09-24): each card opens the page that lists exactly
// what it counts, already filtered - so the number on the card is the
// number of rows you land on.
//   Seen / Waiting -> Today's Queue, filtered to Completed / Checked In
//                     (todays-queue.php?status=..., assets/js/panel-filters.js)
//   Confined       -> Confined Patients (lists only ongoing confinements)
//   No Shows       -> Appointment History filtered to no-shows TODAY - the
//                     card counts today's only, so the date range is set
//                     to today too (without it, every no-show ever shows)
$stats = [
    [
        "label"  => "Patients Seen Today",
        "value"  => $patientsSeenToday,
        "icon"   => "check-circle",
        "accent" => "teal",
        "href"   => "todays-queue.php?status=completed",
    ],
    [
        "label"  => "Waiting Patients",
        "value"  => $waitingPatients,
        "icon"   => "clock",
        "accent" => "amber",
        "href"   => "todays-queue.php?status=checked-in",
    ],
    [
        "label"  => "Current Confined Patients",
        "value"  => $currentConfined,
        "icon"   => "bed",
        "accent" => "blue",
        "href"   => "confined-patients.php",
    ],
    [
        "label"  => "No Shows",
        "value"  => $noShows,
        "icon"   => "x-circle",
        "accent" => "red",
        "href"   => "appointment-visits.php?" . http_build_query([
            'status' => 'no_show',
            'range'  => 'custom',
            'from'   => $todaySql,
            'to'     => $todaySql,
        ]),
    ],
];

// ===================== RECENT ACTIVITY =====================
// REAL (2026-10-16, panel revisions): this card used to show four made-up
// lines ("Juan Dela Cruz was admitted...") that never changed. It now reads
// what actually happened to THIS doctor's patients over the last 7 days,
// straight from the tables that already record it - no new log table:
//   admitted / booked  appointments.checked_in_at (walk-ins say "booked",
//                      only patients with an existing appointment are
//                      "admitted" - same wording rule as Patient Admission)
//   consultation done  consultations.created_at
//   prescription       prescriptions.created_at, one line per consultation
//   lab results ready  lab_requests whose tests are all completed
//   confined           confinements.created_at
//   discharged         confinements.discharge_date (date only, no time)
//   no-show            appointments marked no_show, timed at the missed
//                      slot (updated_at moves on any later edit)
// Newest first, top 6. Each line opens the page that has the details.
$activity = [];
$actSince = date('Y-m-d H:i:s', strtotime('-7 days'));
$actSql = "
    (SELECT 'arrived' AS kind, a.checked_in_at AS at, u.first_name, u.last_name,
            a.booking_source AS extra, a.appointment_id AS ref, NULL AS ref2
       FROM appointments a JOIN users u ON u.user_id = a.patient_id
      WHERE a.doctor_id = ? AND a.checked_in_at >= ?)
    UNION ALL
    (SELECT 'consulted', c.created_at, u.first_name, u.last_name,
            c.outcome, c.consultation_id, NULL
       FROM consultations c JOIN users u ON u.user_id = c.patient_id
      WHERE c.doctor_id = ? AND c.created_at >= ?)
    UNION ALL
    (SELECT 'prescribed', MAX(p.created_at), u.first_name, u.last_name,
            COUNT(*), p.consultation_id, NULL
       FROM prescriptions p JOIN users u ON u.user_id = p.patient_id
      WHERE p.doctor_id = ? AND p.created_at >= ? AND p.status <> 'void'
      GROUP BY p.consultation_id, u.user_id, u.first_name, u.last_name)
    UNION ALL
    (SELECT 'lab_ready', MAX(o.completed_at), u.first_name, u.last_name,
            r.request_no, r.lab_request_id, NULL
       FROM lab_requests r
       JOIN lab_orders o ON o.lab_request_id = r.lab_request_id
       JOIN users u ON u.user_id = r.patient_id
      WHERE r.doctor_id = ?
      GROUP BY r.lab_request_id, r.request_no, u.first_name, u.last_name
     HAVING SUM(o.status <> 'completed') = 0 AND MAX(o.completed_at) >= ?)
    UNION ALL
    (SELECT 'confined', c.created_at, u.first_name, u.last_name,
            c.room_location, c.confinement_id, NULL
       FROM confinements c JOIN users u ON u.user_id = c.patient_id
      WHERE c.attending_doctor_id = ? AND c.created_at >= ?)
    UNION ALL
    (SELECT 'discharged', c.discharge_date, u.first_name, u.last_name,
            c.discharge_status, c.confinement_id, 'date'
       FROM confinements c JOIN users u ON u.user_id = c.patient_id
      WHERE c.attending_doctor_id = ? AND c.discharge_date >= DATE(?))
    UNION ALL
    (SELECT 'no_show', a.slot_start, u.first_name, u.last_name,
            NULL, a.appointment_id, NULL
       FROM appointments a JOIN users u ON u.user_id = a.patient_id
      WHERE a.doctor_id = ? AND a.status = 'no_show' AND a.slot_start >= ? AND a.slot_start <= NOW())
    ORDER BY at DESC
    LIMIT 6";
$actStmt = $conn->prepare($actSql);
$actStmt->bind_param(
    "isisisisisisis",
    $doctorId,
    $actSince,
    $doctorId,
    $actSince,
    $doctorId,
    $actSince,
    $doctorId,
    $actSince,
    $doctorId,
    $actSince,
    $doctorId,
    $actSince,
    $doctorId,
    $actSince
);
$actStmt->execute();
$actRows = $actStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$actStmt->close();

// "10 minutes ago" / "Yesterday, 3:20 PM" / "Mon, Oct 12" - discharge only
// has a date, so it says "Today" / "Yesterday" / the date, never a time.
function activityWhen(string $at, bool $dateOnly): string
{
    $ts = strtotime($at);
    $day = date('Y-m-d', $ts);
    if ($dateOnly) {
        if ($day === date('Y-m-d')) return 'Today';
        if ($day === date('Y-m-d', strtotime('-1 day'))) return 'Yesterday';
        return date('D, M j', $ts);
    }
    $diff = time() - $ts;
    if ($diff < 60) return 'Just now';
    if ($diff < 3600) {
        $m = (int) floor($diff / 60);
        return $m . ' minute' . ($m === 1 ? '' : 's') . ' ago';
    }
    if ($day === date('Y-m-d')) {
        $h = (int) floor($diff / 3600);
        return $h . ' hour' . ($h === 1 ? '' : 's') . ' ago';
    }
    if ($day === date('Y-m-d', strtotime('-1 day'))) return 'Yesterday, ' . date('g:i A', $ts);
    return date('D, M j \a\t g:i A', $ts);
}

$outcomeLabels = [
    'consultation_only' => 'consultation only',
    'prescribed'        => 'prescribed medicine',
    'follow_up'         => 'follow-up set',
    'admitted'          => 'for confinement',
];
$dischargeLabels = ['recovered' => 'recovered', 'transferred' => 'transferred', 'dama' => 'DAMA', 'deceased' => 'deceased'];

foreach ($actRows as $r) {
    $name = trim($r['first_name'] . ' ' . $r['last_name']);
    $ref  = (int) $r['ref'];
    switch ($r['kind']) {
        case 'arrived':
            $walkIn = $r['extra'] === 'walk_in';
            $item = [
                'text' => $walkIn ? "$name was booked as a walk-in" : "$name was admitted",
                'tone' => 'teal',
                'icon' => 'check-circle',
                'href' => 'todays-queue.php'
            ];
            break;
        case 'consulted':
            $item = [
                'text' => "Consultation finished for $name",
                'sub' => $outcomeLabels[$r['extra']] ?? null,
                'tone' => 'blue',
                'icon' => 'stethoscope',
                'href' => 'print-consultation.php?consultation_id=' . $ref
            ];
            break;
        case 'prescribed':
            $n = (int) $r['extra'];
            $item = [
                'text' => "Prescription issued for $name",
                'sub' => $n . ' medicine' . ($n === 1 ? '' : 's'),
                'tone' => 'purple',
                'icon' => 'file-text',
                'href' => 'print-consultation.php?consultation_id=' . $ref
            ];
            break;
        case 'lab_ready':
            $item = [
                'text' => "Lab results ready for $name",
                'sub' => $r['extra'],
                'tone' => 'amber',
                'icon' => 'flask',
                'href' => 'lab-results.php?lab_request_id=' . $ref
            ];
            break;
        case 'confined':
            $item = [
                'text' => "$name was confined",
                'sub' => $r['extra'] ?: null,
                'tone' => 'blue',
                'icon' => 'bed',
                'href' => 'confinement-record.php?confinement_id=' . $ref
            ];
            break;
        case 'discharged':
            $item = [
                'text' => "$name was discharged",
                'sub' => $dischargeLabels[$r['extra']] ?? null,
                'tone' => 'teal',
                'icon' => 'log-out',
                'href' => 'confinement-record.php?confinement_id=' . $ref
            ];
            break;
        default: // no_show
            $item = [
                'text' => "$name didn't arrive (no-show)",
                'sub' => date('g:i A', strtotime($r['at'])) . ' slot',
                'tone' => 'red',
                'icon' => 'x-circle',
                'href' => 'appointment-visits.php?status=no_show'
            ];
    }
    $item['time'] = activityWhen($r['at'], $r['ref2'] === 'date');
    $activity[] = $item;
}

$activityIcons = [
    'check-circle' => '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline>',
    'stethoscope'  => '<path d="M4.8 2.3A.3.3 0 1 0 5 2H4a2 2 0 0 0-2 2v5a6 6 0 0 0 6 6v0a6 6 0 0 0 6-6V4a2 2 0 0 0-2-2h-1a.2.2 0 1 0 .3.3"></path><path d="M8 15v1a6 6 0 0 0 6 6v0a6 6 0 0 0 6-6v-4"></path><circle cx="20" cy="10" r="2"></circle>',
    'file-text'    => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line>',
    'flask'        => '<path d="M9 3h6"></path><path d="M10 3v6L4.5 18.5A1.7 1.7 0 0 0 6 21h12a1.7 1.7 0 0 0 1.5-2.5L14 9V3"></path><path d="M7 15h10"></path>',
    'bed'          => '<path d="M2 4v16"></path><path d="M2 8h18a2 2 0 0 1 2 2v10"></path><path d="M2 17h20"></path><path d="M6 8v9"></path>',
    'log-out'      => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path><polyline points="16 17 21 12 16 7"></polyline><line x1="21" y1="12" x2="9" y2="12"></line>',
    'x-circle'     => '<circle cx="12" cy="12" r="10"></circle><line x1="15" y1="9" x2="9" y2="15"></line><line x1="9" y1="9" x2="15" y2="15"></line>',
];

function statusLabel($status)
{
    $map = [
        "checked-in"  => "Admitted",
        "waiting"     => "Waiting",
        "in-progress" => "In Progress",
    ];
    return $map[$status] ?? ucfirst($status);
}

$current_page = 'dashboard';

// Results to review (2026-10-05): lab requests whose results are all in
// and that this doctor hasn't marked reviewed yet - includes/lab_review.php.
require_once '../includes/lab_review.php';
require_once '../includes/csrf.php';
$labReview = lab_results_to_review($conn, (int) $_SESSION['user_id']);

$flash = $_SESSION['consultation_flash'] ?? null;
unset($_SESSION['consultation_flash']);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Home - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/emergency-handover.css?v=<?= @filemtime(__DIR__ . '/../assets/css/emergency-handover.css') ?>">
    <style>
        /* Results to review (2026-10-05) */
        .lab-review-card {
            border-left: 4px solid var(--gm-blue);
        }

        .lab-review-count {
            display: inline-block;
            min-width: 22px;
            padding: 1px 7px;
            margin-left: 6px;
            border-radius: 999px;
            background: var(--gm-blue);
            color: var(--gm-white);
            font-size: 12px;
            text-align: center;
            vertical-align: middle;
            font-weight: 500;
        }

        .lab-review-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13.5px;
        }

        .lab-review-table th {
            text-align: left;
            font-size:12px;
            text-transform: uppercase;
            letter-spacing: .04em;
            color: var(--text-muted);
            padding: 8px 10px;
            border-bottom: 1px solid var(--border);
        }

        .lab-review-table td {
            padding: 10px;
            border-bottom: 1px solid var(--border);
            vertical-align: middle;
        }

        .lab-review-table td:last-child {
            text-align: right;
        }

        .lab-review-table tr.is-overdue td {
            background: var(--gm-amber-50);
        }

        /* Phones (2026-10-18): each request becomes a small card - number and
           patient on the left, the Review button on the right, then the tests
           and when the results came in - so nothing scrolls sideways. */
        @media (max-width: 600px) {
            .lab-review-table thead {
                display: none;
            }

            .lab-review-table,
            .lab-review-table tbody {
                display: block;
            }

            .lab-review-table tr {
                display: grid;
                grid-template-columns: minmax(0, 1fr) auto;
                gap: 2px 12px;
                padding: 12px 0;
                border-bottom: 1px solid var(--border);
            }

            .lab-review-table td {
                display: block;
                padding: 0;
                border: 0;
                text-align: left;
            }

            .lab-review-table td:last-child {
                grid-column: 2;
                grid-row: 1 / span 2;
                align-self: center;
            }

            .lab-review-table td:nth-child(3),
            .lab-review-table td:nth-child(4) {
                grid-column: 1 / -1;
                font-size: 14px; /* was 12.5px - body text min 14px (WCAG, 2026-12-06) */
                color: var(--text-secondary);
            }

            .lab-review-table tr.is-overdue {
                background: var(--gm-amber-50);
                padding-left: 8px;
                padding-right: 8px;
                border-radius: 10px;
            }

            .lab-review-table tr.is-overdue td {
                background: transparent;
            }
        }

        .lab-review-late {
            font-size: 12px;
            font-weight: 700;
            color: var(--gm-amber-700);
        }

        .lab-review-urgent {
            font-size:12px;
            font-weight: 700;
            color: var(--gm-red-700);
            background: var(--gm-red-50);
            border-radius: 6px;
            padding: 1px 6px;
        }
    </style>
</head>

<body>

    <div class="app-shell">

        <?php include 'includes/sidebar.php'; ?>

        <!-- Main content -->
        <main class="main-content">

            <header class="page-header">
                <div>
                    <?php
                    // Was always "Good Morning", even at 4 PM (2026-10-16).
                    $hourNow = (int) date('G');
                    $greeting = $hourNow < 12 ? 'Good Morning' : ($hourNow < 18 ? 'Good Afternoon' : 'Good Evening');
                    ?>
                    <h1><?php echo $greeting; ?>, <?php echo htmlspecialchars($doctorFullName); ?></h1>
                    <p class="page-subtitle">Here's today's clinical overview.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo htmlspecialchars($today); ?></span>
                    <?php if (de_can_report($conn, (int) $doctorId)): // Emergency hand-over (2026-12-12) ?>
                        <button type="button" class="btn btn-secondary eh-open-btn" data-emergency data-endpoint="emergency-actions.php" data-csrf="<?php echo htmlspecialchars(csrf_token()); ?>">I can't attend today</button>
                    <?php endif; ?>

                </div>
            </header>

            <?php // PRC reminder (2026-12-08): printed on prescriptions; printouts show a blank line until it's on file.
            require_once '../includes/doctor_portal.php';
            echo doctor_prc_missing_notice($conn, (int) $doctorId); ?>

            <?php if ($flash): ?>
                <section class="card" style="border-left: 4px solid <?php echo $flash['type'] === 'error' ? 'var(--red)' : 'var(--teal)'; ?>; margin-bottom: 20px; display: flex; align-items: center; justify-content: space-between; gap: 16px;">
                    <p style="margin: 0; font-size: 14px;"><?php echo htmlspecialchars($flash['message']); ?></p>
                    <div style="display: flex; gap: 10px; flex-wrap: wrap;">
                        <?php if (!empty($flash['consultation_id'])): ?>
                            <a href="print-consultation.php?consultation_id=<?php echo (int) $flash['consultation_id']; ?>"
                                target="_blank" class="btn btn-secondary" style="white-space: nowrap;">
                                Print Visit Summary
                            </a>
                        <?php endif; ?>
                        <?php if (!empty($flash['has_prescription']) && !empty($flash['consultation_id'])): ?>
                            <a href="print-pharmacy-slip.php?consultation_id=<?php echo (int) $flash['consultation_id']; ?>"
                                target="_blank" class="btn btn-secondary" style="white-space: nowrap;">
                                Print Pharmacy Slip
                            </a>
                        <?php endif; ?>
                        <?php if (!empty($flash['has_lab_order']) && !empty($flash['consultation_id'])): ?>
                            <a href="print-lab-order.php?consultation_id=<?php echo (int) $flash['consultation_id']; ?>"
                                target="_blank" class="btn btn-secondary" style="white-space: nowrap;">
                                Print request slip
                            </a>
                        <?php endif; ?>
                    </div>
                </section>
            <?php endif; ?>

            <!-- Stats -->
            <?php if ($labReview): ?>
                <section class="card lab-review-card" id="labReview">
                    <div class="card-header">
                        <div>
                            <h2>Results to review <span class="lab-review-count"><?php echo count($labReview); ?></span></h2>
                            <span class="card-subtitle">All results are in for these lab requests. Open each one, check the values and confirm your interpretation for the patient.</span>
                        </div>
                    </div>
                    <table class="lab-review-table">
                        <thead>
                            <tr>
                                <th>Request</th>
                                <th>Patient</th>
                                <th>Tests</th>
                                <th>Results in</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($labReview as $r): ?>
                                <tr class="<?php echo $r['overdue'] ? 'is-overdue' : ''; ?>">
                                    <td><strong><span class="num"><?php echo htmlspecialchars($r['request_no']); ?></span></strong><?php if ($r['priority'] === 'urgent'): ?> <span class="lab-review-urgent">Urgent</span><?php endif; ?></td>
                                    <td><?php echo htmlspecialchars($r['patient_name']); ?></td>
                                    <td><?php echo htmlspecialchars($r['tests']); ?></td>
                                    <td>
                                        <?php echo htmlspecialchars(date('M j, g:i A', strtotime($r['results_at']))); ?>
                                        <?php if ($r['overdue']): ?><br><span class="lab-review-late">Waiting <?php echo $r['days_waiting']; ?> days</span><?php endif; ?>
                                    </td>
                                    <td>
                                        <!-- 2026-10-14: opens the values, possible findings and the
                                             interpretation form (doctor/lab-results.php) instead of
                                             marking the request reviewed blind. -->
                                        <a href="lab-results.php?lab_request_id=<?php echo (int) $r['lab_request_id']; ?>" class="btn btn-primary btn-sm">Review</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </section>
            <?php endif; ?>

            <section class="stats-grid stats-2up">
                <?php foreach ($stats as $stat): ?>
                    <a class="stat-card stat-link stat-<?php echo htmlspecialchars($stat['accent']); ?>"
                        href="<?php echo htmlspecialchars($stat['href']); ?>"
                        title="View <?php echo htmlspecialchars(strtolower($stat['label'])); ?>">
                        <div class="stat-icon">
                            <?php if ($stat['icon'] === 'check-circle'): ?>
                                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path>
                                    <polyline points="22 4 12 14.01 9 11.01"></polyline>
                                </svg>
                            <?php elseif ($stat['icon'] === 'clock'): ?>
                                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <circle cx="12" cy="12" r="10"></circle>
                                    <polyline points="12 6 12 12 16 14"></polyline>
                                </svg>
                            <?php elseif ($stat['icon'] === 'bed'): ?>
                                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M2 4v16"></path>
                                    <path d="M2 8h18a2 2 0 0 1 2 2v10"></path>
                                    <path d="M2 17h20"></path>
                                    <path d="M6 8v9"></path>
                                </svg>
                            <?php else: ?>
                                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <circle cx="12" cy="12" r="10"></circle>
                                    <line x1="15" y1="9" x2="9" y2="15"></line>
                                    <line x1="9" y1="9" x2="15" y2="15"></line>
                                </svg>
                            <?php endif; ?>
                        </div>
                        <div class="stat-info">
                            <span class="stat-value"><?php echo htmlspecialchars($stat['value']); ?></span>
                            <span class="stat-label"><?php echo htmlspecialchars($stat['label']); ?></span>
                        </div>
                    </a>
                <?php endforeach; ?>
            </section>

            <!-- Content grid -->
            <section class="content-grid">

                <!-- Today's Queue -->
                <div class="card queue-card">
                    <div class="card-header">
                        <h2>Today's Queue</h2>
                        <span class="card-subtitle"><?php echo count($queue); ?> patients</span>
                    </div>

                    <?php if (count($queue) > 0): ?>
                        <div class="table-wrap">
                            <table class="queue-table">
                                <thead>
                                    <tr>
                                        <th>Patient</th>
                                        <th>Appointment Time</th>
                                        <th>Department</th>
                                        <th>Status</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($queue as $patient): ?>
                                        <tr>
                                            <td class="patient-cell">
                                                <span class="patient-avatar"><?php echo htmlspecialchars(strtoupper(substr($patient['name'], 0, 1))); ?></span>
                                                <?php echo htmlspecialchars($patient['name']); ?>
                                                <?php echo de_covering_pill($patient['cover']); ?>
                                            </td>
                                            <td><?php echo htmlspecialchars($patient['time']); ?></td>
                                            <td><?php echo htmlspecialchars($patient['department']); ?></td>
                                            <td>
                                                <span class="status-pill status-<?php echo htmlspecialchars($patient['status']); ?>">
                                                    <?php echo htmlspecialchars(statusLabel($patient['status'])); ?>
                                                </span>
                                            </td>
                                            <td>
                                                <a class="btn-view-consult" href="consultation.php?appointment_id=<?php echo (int) $patient['appointment_id']; ?>">
                                                    View Consultation
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div class="empty-state">
                            <div class="empty-illustration">
                                <svg width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                                    <rect x="3" y="4" width="18" height="14" rx="2"></rect>
                                    <line x1="3" y1="9" x2="21" y2="9"></line>
                                    <line x1="8" y1="14" x2="14" y2="14"></line>
                                </svg>
                            </div>
                            <p>No patients admitted yet today.</p>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Right column -->
                <div class="side-column">

                    <!-- Quick Actions -->
                    <div class="card quick-actions-card">
                        <div class="card-header">
                            <h2>Quick Actions</h2>
                        </div>
                        <div class="quick-actions-grid">
                            <button class="quick-action" type="button" data-href="todays-queue.php">
                                <span class="quick-action-icon">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M22 12h-4l-3 9L9 3l-3 9H2"></path>
                                    </svg>
                                </span>
                                Start Consultation
                            </button>
                            <button class="quick-action" type="button" data-href="confined-patients.php">
                                <span class="quick-action-icon">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M2 4v16"></path>
                                        <path d="M2 8h18a2 2 0 0 1 2 2v10"></path>
                                        <path d="M2 17h20"></path>
                                        <path d="M6 8v9"></path>
                                    </svg>
                                </span>
                                Confined Patients
                            </button>
                            <button class="quick-action" type="button" data-href="patient-records.php">
                                <span class="quick-action-icon">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <circle cx="11" cy="11" r="8"></circle>
                                        <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                                    </svg>
                                </span>
                                Patient Lookup
                            </button>
                            <button class="quick-action" type="button" data-href="reports.php">
                                <span class="quick-action-icon">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M3 3v18h18"></path>
                                        <path d="M18 17V9"></path>
                                        <path d="M13 17V5"></path>
                                        <path d="M8 17v-3"></path>
                                    </svg>
                                </span>
                                My Reports
                            </button>
                        </div>
                    </div>

                    <!-- Recent Activity (real, last 7 days - see the RECENT ACTIVITY block above) -->
                    <div class="card activity-card">
                        <div class="card-header">
                            <h2>Recent Activity</h2>
                            <span class="activity-range">Last 7 days</span>
                        </div>
                        <?php if (empty($activity)): ?>
                            <p class="activity-empty">Nothing yet this week. Admissions, consultations, prescriptions, lab results and confinements for your patients will show up here.</p>
                        <?php else: ?>
                            <ul class="activity-timeline">
                                <?php foreach ($activity as $item): ?>
                                    <li>
                                        <a class="activity-item" href="<?php echo htmlspecialchars($item['href']); ?>">
                                            <span class="activity-ic tone-<?php echo $item['tone']; ?>" aria-hidden="true">
                                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><?php echo $activityIcons[$item['icon']]; ?></svg>
                                            </span>
                                            <span class="activity-body">
                                                <span class="activity-text"><?php echo htmlspecialchars($item['text']); ?></span>
                                                <span class="activity-time"><?php echo htmlspecialchars($item['time']); ?><?php if (!empty($item['sub'])): ?> · <?php echo htmlspecialchars($item['sub']); ?><?php endif; ?></span>
                                            </span>
                                        </a>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>

                </div>
            </section>

            <footer class="page-footer">
                <p>&copy; <?php echo date("Y"); ?> GabayMed Hospital Management System</p>
            </footer>

        </main>
    </div>

    <script src="../assets/js/doctor-dashboard.js"></script>
    <script src="../assets/js/emergency-handover.js?v=<?= @filemtime(__DIR__ . '/../assets/js/emergency-handover.js') ?>"></script>
</body>

</html>
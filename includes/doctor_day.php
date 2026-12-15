<?php
// includes/doctor_day.php
// One doctor's day, for the Front Desk's Doctor Availability page
// (staff/schedule-conflicts.php) and its floating "View day" panel
// (staff/doctor-day-ajax.php + assets/js/doctor-day-panel.js), 2026-12-07.
//
// Everything the cards and the panel show comes from here, so the two can't
// disagree: status (resolve_effective_schedule(), includes/schedule_resolver.php
// - the same source as booking and the admin's schedules), the colour and
// initials of a doctor, "booked" (appointments that day that aren't cancelled
// or no-show: pending / confirmed / completed), the patient limit, the
// day's time slots (get_clinic_time_slots() + the department's duration,
// includes/slot_grid.php) and when a doctor who isn't in is next in.
//
// FRONT DESK SEES ONLY BOOKABLE DEPARTMENTS: da_front_desk_doctor() returns
// null for a doctor whose department takes no outpatient bookings - the same
// rule as patient booking and walk-ins (is_outpatient_bookable(),
// includes/slot_grid.php: departments.is_active = 1). Surgery is kept out
// that way; no department name or id is written here.

require_once __DIR__ . '/schedule_resolver.php';
require_once __DIR__ . '/slot_grid.php';
require_once __DIR__ . '/reference_number.php';
require_once __DIR__ . '/front_desk.php'; // FD_CHECKIN_OPENS_SECONDS, fd_check_in_url()
require_once __DIR__ . '/doctor_emergency.php'; // de_can_report(), de_covering_for() (2026-12-12)

const DA_STATUS = [
    'available' => ['Available', 'av'],
    'half_day'  => ['Half day', 'half'],
    'leave'     => ['On leave', 'leave'],
    'off_duty'  => ['Off duty', 'off'],
];
const DA_LEAVE = ['emergency_leave' => 'Emergency leave', 'training' => 'Training', 'meeting' => 'Meeting', 'unavailable' => 'Unavailable'];
// Avatar colours are tokens (assets/css/tokens.css, --gm-cat-1..10), 2026-12-14.
const DA_COLORS = ['var(--gm-cat-1)', 'var(--gm-cat-2)', 'var(--gm-cat-3)', 'var(--gm-cat-4)', 'var(--gm-cat-5)', 'var(--gm-cat-6)', 'var(--gm-cat-7)', 'var(--gm-cat-8)', 'var(--gm-cat-9)', 'var(--gm-cat-10)'];
const DA_BOOKED_STATUSES = "('pending','confirmed','completed')";
const DA_LOOKAHEAD_DAYS = 60;

/** Avatar colour of a doctor (same on the card and in the panel). */
function da_color(int $doctorId): string
{
    return DA_COLORS[$doctorId % count(DA_COLORS)];
}

/** "JR": first letter of the first name + first letter of the last word of the last name. */
function da_initials(string $first, string $last): string
{
    return strtoupper(mb_substr($first, 0, 1) . mb_substr(preg_replace('/^.*\s/', '', trim($last)), 0, 1));
}

/** Working that day (available or half day). */
function da_is_in(array $s): bool
{
    return in_array($s['calendar_status'], ['available', 'half_day'], true);
}

/** On duty today and within their hours right now. */
function da_in_now(array $s, string $date): bool
{
    if ($date !== date('Y-m-d') || !$s['on_duty'] || !$s['start'] || !$s['end']) {
        return false;
    }
    $now = date('H:i:s');
    return $now >= $s['start'] && $now < $s['end'];
}

/** When a doctor who isn't in on $from is next on duty (up to 60 days after it). */
function da_next_in(mysqli $conn, int $doctorId, string $from): ?array
{
    for ($i = 1; $i <= DA_LOOKAHEAD_DAYS; $i++) {
        $d = date('Y-m-d', strtotime($from . " +$i days"));
        $s = resolve_effective_schedule($conn, $doctorId, $d);
        if ($s['on_duty']) {
            return ['date' => $d, 'start' => $s['start']];
        }
    }
    return null;
}

/** "8:00 AM – 5:00 PM" (or '' when there are no hours). */
function da_hours(array $s): string
{
    return $s['start'] && $s['end'] ? date('g:i A', strtotime($s['start'])) . ' – ' . date('g:i A', strtotime($s['end'])) : '';
}

/** "8 AM–5 PM", "8:30 AM–12 PM" - for the small week buttons. */
function da_hours_short(array $s): string
{
    if (!$s['start'] || !$s['end']) {
        return '';
    }
    $f = fn($t) => str_replace(':00', '', date('g:i A', strtotime($t)));
    return $f($s['start']) . '–' . $f($s['end']);
}

/**
 * An active doctor the front desk may see: in a department that takes
 * outpatient bookings. Null for anyone else (unknown id, inactive, not a
 * doctor, no department, or a non-bookable department such as Surgery).
 */
function da_front_desk_doctor(mysqli $conn, int $doctorId): ?array
{
    if ($doctorId <= 0) {
        return null;
    }
    $stmt = $conn->prepare(
        "SELECT u.user_id, u.first_name, u.last_name, u.department_id, d.department_name
         FROM users u JOIN departments d ON d.department_id = u.department_id
         WHERE u.user_id = ? AND u.role = 'doctor' AND u.is_active = 1"
    );
    $stmt->bind_param('i', $doctorId);
    $stmt->execute();
    $doc = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    if (!$doc || !is_outpatient_bookable($conn, (int) $doc['department_id'])) {
        return null;
    }
    return $doc;
}

/** The run of leave days around $date: [first, last] (Y-m-d), at most 60 days each way. */
function da_leave_span(mysqli $conn, int $doctorId, string $date): array
{
    $from = $to = $date;
    for ($i = 1; $i <= DA_LOOKAHEAD_DAYS; $i++) {
        $d = date('Y-m-d', strtotime($date . " -$i days"));
        if (resolve_effective_schedule($conn, $doctorId, $d)['calendar_status'] !== 'leave') break;
        $from = $d;
    }
    for ($i = 1; $i <= DA_LOOKAHEAD_DAYS; $i++) {
        $d = date('Y-m-d', strtotime($date . " +$i days"));
        if (resolve_effective_schedule($conn, $doctorId, $d)['calendar_status'] !== 'leave') break;
        $to = $d;
    }
    return [$from, $to];
}

/**
 * Everything the View day panel shows for one doctor and one date.
 * $doc must come from da_front_desk_doctor(). Plain strings / numbers only;
 * the panel's JS puts every value in with textContent.
 */
function doctor_day_payload(mysqli $conn, array $doc, string $date): array
{
    $id = (int) $doc['user_id'];
    $today = date('Y-m-d');
    $isToday = $date === $today;
    $s = resolve_effective_schedule($conn, $id, $date);
    [$statusLabel, $tone] = DA_STATUS[$s['calendar_status']];
    // Emergency leave from a time of day (2026-12-12, includes/doctor_emergency.php).
    $leaveFrom = !empty($s['leave_from']) ? 'Emergency leave from ' . date('g:i A', strtotime($s['leave_from'])) : null;
    if ($leaveFrom) {
        [$statusLabel, $tone] = [$leaveFrom, 'leave'];
    }
    $inNow = da_in_now($s, $date);
    $working = da_is_in($s);
    $max = (int) ($s['max_patients'] ?? 0);

    // ---- The day's appointments (cancelled ones are left out) ----
    $stmt = $conn->prepare(
        "SELECT a.appointment_id, a.created_at, a.slot_start, a.status, a.booking_source, a.is_follow_up, a.checked_in_at,
                u.first_name, u.last_name, u.priority_type, u.priority_status,
                EXISTS (SELECT 1 FROM consultations c WHERE c.appointment_id = a.appointment_id) AS has_consult
         FROM appointments a
         JOIN users u ON u.user_id = a.patient_id
         WHERE a.doctor_id = ? AND a.slot_start >= ? AND a.slot_start < DATE_ADD(?, INTERVAL 1 DAY)
           AND a.status <> 'cancelled'
         ORDER BY a.slot_start ASC, u.last_name ASC"
    );
    $stmt->bind_param('iss', $id, $date, $date);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    // "Covering for Dr. A" on patients handed to this doctor (2026-12-12).
    $covering = de_covering_for($conn, array_column($rows, 'appointment_id'));

    $booked = $arrived = $done = $noShow = 0;
    $taken = [];
    $patients = [];
    $now = time();
    foreach ($rows as $r) {
        $active = in_array($r['status'], ['pending', 'confirmed', 'completed'], true);
        if ($active) {
            $booked++;
            $taken[date('H:i', strtotime($r['slot_start']))] = true;
        }
        if ($r['status'] === 'completed') {
            $key = 'done';
            $done++;
        } elseif ($r['status'] === 'no_show') {
            $key = 'noshow';
            $noShow++;
        } elseif ($r['checked_in_at']) {
            $key = $r['has_consult'] ? 'consult' : 'arrived';
            $arrived++;
        } else {
            $key = 'booked';
        }
        $ref = format_appointment_reference($r['appointment_id'], $r['created_at']);
        $slotTs = strtotime($r['slot_start']);
        $opens = $slotTs - FD_CHECKIN_OPENS_SECONDS;
        $needsId = $r['priority_type'] !== 'regular' && $r['priority_status'] !== 'verified';
        $patients[] = [
            'id' => (int) $r['appointment_id'],
            'time' => date('g:i A', $slotTs),
            'name' => trim($r['first_name'] . ' ' . $r['last_name']),
            'ref' => $ref,
            'source' => $r['is_follow_up'] ? 'Follow-up' : ($r['booking_source'] === 'walk_in' ? 'Walk-in' : 'Online'),
            'status' => $key,
            // Check in from the panel: today, still Booked, window open.
            // Senior / PWD / IP whose ID isn't verified yet -> Patient Admission
            // (the ID number has to be typed there).
            'can_check_in' => $isToday && $key === 'booked' && $now >= $opens && !$needsId,
            'admit_url' => $isToday && $key === 'booked' && $now >= $opens && $needsId ? fd_check_in_url($ref) : null,
            'opens' => $isToday && $key === 'booked' && $now < $opens ? 'Opens ' . date('g:i A', $opens) : null,
            'cover' => isset($covering[(int) $r['appointment_id']]) ? 'Covering for ' . $covering[(int) $r['appointment_id']]['name'] : null,
        ];
    }

    // ---- Time slots (same grid as booking) ----
    $slots = [];
    $open = 0;
    if ($working && $s['start'] && $s['end']) {
        $dur = get_department_duration_minutes($conn, (int) $doc['department_id']);
        $nowHm = date('H:i');
        foreach (get_clinic_time_slots($dur, substr($s['start'], 0, 5), substr($s['end'], 0, 5)) as $slot) {
            $hm = substr($slot, 0, 5);
            if (isset($taken[$hm])) {
                $state = 'taken';
            } elseif ($date < $today || ($isToday && $hm <= $nowHm)) {
                $state = 'past';
            } else {
                $state = 'open';
                $open++;
            }
            $slots[] = ['time' => date('g:i A', strtotime($hm)), 'state' => $state];
        }
    }
    $full = $max > 0 && $booked >= $max;

    // ---- This week (Mon..Sun of the shown day) ----
    $weekStart = date('Y-m-d', strtotime($date . ' -' . ((int) date('N', strtotime($date)) - 1) . ' days'));
    $weekBooked = [];
    $stmt = $conn->prepare(
        "SELECT DATE(slot_start) AS d, COUNT(*) AS n FROM appointments
         WHERE doctor_id = ? AND status IN " . DA_BOOKED_STATUSES . "
           AND slot_start >= ? AND slot_start < DATE_ADD(?, INTERVAL 7 DAY)
         GROUP BY DATE(slot_start)"
    );
    $stmt->bind_param('iss', $id, $weekStart, $weekStart);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $weekBooked[$r['d']] = (int) $r['n'];
    }
    $stmt->close();
    $week = [];
    for ($i = 0; $i < 7; $i++) {
        $d = date('Y-m-d', strtotime($weekStart . " +$i days"));
        $ws = $d === $date ? $s : resolve_effective_schedule($conn, $id, $d);
        $week[] = [
            'date' => $d,
            'dow' => date('D', strtotime($d)),
            'day' => date('j', strtotime($d)),
            'kind' => da_is_in($ws) ? 'work' : ($ws['calendar_status'] === 'leave' ? 'leave' : 'off'),
            'hours' => da_is_in($ws) ? da_hours_short($ws) : '',
            'booked' => $weekBooked[$d] ?? 0,
            'max' => (int) ($ws['max_patients'] ?? 0),
            'today' => $d === $today,
        ];
    }

    $next = da_next_in($conn, $id, $date);
    $nextLabel = $next ? date('l, M j', strtotime($next['date'])) . ' · ' . date('g:i A', strtotime($next['start'])) : null;

    // Not on duty: why.
    $reason = null;
    if (!$working) {
        if ($s['calendar_status'] === 'leave') {
            [$lf, $lt] = da_leave_span($conn, $id, $date);
            $span = $lf === $lt ? date('M j', strtotime($lf)) : date('M j', strtotime($lf)) . ' – ' . date('M j', strtotime($lt));
            $reason = (DA_LEAVE[$s['override_status'] ?? ''] ?? 'On leave') . ($s['reason'] ? ' — ' . $s['reason'] : '') . ' · ' . $span;
        } else {
            // 2026-12-08: a published duty-calendar month says why differently.
            $reason = $s['source'] === 'calendar' ? 'Not on the duty calendar this day' : 'No schedule on this day of the week';
        }
    }

    return [
        'doctor' => [
            'id' => $id,
            'name' => 'Dr. ' . trim($doc['first_name'] . ' ' . $doc['last_name']),
            'department' => (string) $doc['department_name'],
            'initials' => da_initials($doc['first_name'], $doc['last_name']),
            'color' => da_color($id),
        ],
        'date' => $date,
        'date_label' => date('l, M j, Y', strtotime($date)),
        'is_today' => $isToday,
        'prev' => date('Y-m-d', strtotime($date . ' -1 day')),
        'next' => date('Y-m-d', strtotime($date . ' +1 day')),
        'status' => ['key' => $inNow ? 'in_now' : $s['calendar_status'], 'label' => $inNow ? 'In now' : $statusLabel, 'tone' => $inNow ? 'av' : $tone, 'in_now' => $inNow],
        'working' => $working,
        'hours' => da_hours($s),
        'max' => $max,
        'booked' => $booked,
        'left' => $max > 0 ? max(0, $max - $booked) : null,
        'full' => $full,
        'open_slots' => $open,
        'arrived' => $arrived,
        'done' => $done,
        'no_show' => $noShow,
        // Walk-ins are booked for today (staff/walk-in.php books the same day).
        'can_book' => $working && $isToday && !$full && $open > 0,
        'book_url' => 'walk-in.php?' . http_build_query(['doctor_id' => $id, 'date' => $date]),
        // "Report emergency for this doctor" (today, OPD, on duty, hours not over).
        'can_report_emergency' => $isToday && de_can_report($conn, $id),
        'next_in' => $nextLabel,
        'reason' => $reason,
        'week' => $week,
        'patients' => $patients,
        'slots' => $slots,
    ];
}

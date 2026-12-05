<?php
// includes/follow_ups.php
//
// Follow-ups booked as real appointments (2026-10-15, 061_follow_up_appointments.sql).
// Used by doctor/follow-up.php (calendar, free times, patient search) and
// doctor/follow-up-process.php (booking / rescheduling).
//
// Free times use the SAME rules as patient booking and walk-in:
// resolve_effective_schedule() (weekly schedule + overrides: leave, half
// day), the department's slot length and the 11 AM - 1 PM lunch break
// (get_clinic_time_slots()), the day's max patients, and every pending /
// confirmed / completed appointment already on that time.

require_once __DIR__ . '/schedule_resolver.php';
require_once __DIR__ . '/slot_grid.php';

const FU_MAX_DAYS_AHEAD = 180;

/** follow_ups.status follows the appointment it booked. Cheap, idempotent. */
function fu_sync(mysqli $conn): void
{
    $conn->query(
        "UPDATE follow_ups f JOIN appointments a ON a.appointment_id = f.appointment_id
         SET f.status = CASE a.status WHEN 'completed' THEN 'completed' WHEN 'no_show' THEN 'missed' WHEN 'cancelled' THEN 'cancelled' ELSE f.status END,
             f.followup_date = DATE(a.slot_start), f.followup_time = TIME(a.slot_start)
         WHERE f.status = 'scheduled'"
    );
}

/** [department_id, department_name, slot minutes] of a doctor. */
function fu_doctor_context(mysqli $conn, int $doctorId): array
{
    $st = $conn->prepare("SELECT d.department_id, d.department_name FROM users u JOIN departments d ON d.department_id = u.department_id WHERE u.user_id = ?");
    $st->bind_param('i', $doctorId);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    $deptId = $r ? (int) $r['department_id'] : 0;
    return [$deptId, $r['department_name'] ?? '', $deptId ? get_department_duration_minutes($conn, $deptId) : 30];
}

/**
 * One day of a doctor's schedule for a follow-up:
 * ['date', 'state' (past|off|leave|full|half|available), 'reason', 'start', 'end',
 *  'free' (count), 'slots' => [['t' => 'Y-m-d H:i:s', 'free' => bool], ...]].
 * $ignoreAppointmentId: the follow-up being rescheduled doesn't block itself.
 */
function fu_day(mysqli $conn, int $doctorId, string $date, int $duration, int $ignoreAppointmentId = 0): array
{
    $out = ['date' => $date, 'state' => 'off', 'reason' => null, 'start' => null, 'end' => null, 'free' => 0, 'slots' => []];
    if ($date < date('Y-m-d') || $date > date('Y-m-d', strtotime('+' . FU_MAX_DAYS_AHEAD . ' days'))) {
        $out['state'] = 'past';
        return $out;
    }
    $s = resolve_effective_schedule($conn, $doctorId, $date);
    if (!$s['on_duty']) {
        $out['state'] = $s['calendar_status'] === 'leave' ? 'leave' : 'off';
        $out['reason'] = $s['reason'];
        return $out;
    }
    $out['start'] = $s['start'];
    $out['end'] = $s['end'];

    $st = $conn->prepare(
        "SELECT appointment_id, slot_start FROM appointments
         WHERE doctor_id = ? AND status IN ('pending', 'confirmed', 'completed')
           AND slot_start >= ? AND slot_start < DATE_ADD(?, INTERVAL 1 DAY)"
    );
    $from = $date . ' 00:00:00';
    $st->bind_param('iss', $doctorId, $from, $date);
    $st->execute();
    $taken = [];
    $booked = 0;
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        if ((int) $r['appointment_id'] === $ignoreAppointmentId) {
            continue;
        }
        $taken[$r['slot_start']] = true;
        $booked++;
    }
    $st->close();

    foreach (get_clinic_time_slots($duration, $s['start'], $s['end']) as $t) {
        $c = $date . ' ' . $t;
        if (strtotime($c) <= time()) {
            continue;
        }
        $free = !isset($taken[$c]);
        $out['slots'][] = ['t' => $c, 'free' => $free];
        if ($free) {
            $out['free']++;
        }
    }
    $max = (int) ($s['max_patients'] ?? 0);
    if (($max > 0 && $booked >= $max) || $out['free'] === 0) {
        $out['state'] = 'full';
        $out['free'] = 0;
        foreach ($out['slots'] as &$sl) {
            $sl['free'] = false;
        }
        unset($sl);
    } else {
        $out['state'] = $s['calendar_status'] === 'half_day' ? 'half' : 'available';
    }
    return $out;
}

/** Every day of a month ('Y-m') without the slot lists - for the calendar. */
function fu_month(mysqli $conn, int $doctorId, string $ym, int $duration, int $ignoreAppointmentId = 0): array
{
    $first = $ym . '-01';
    $days = [];
    $n = (int) date('t', strtotime($first));
    for ($d = 1; $d <= $n; $d++) {
        $date = sprintf('%s-%02d', $ym, $d);
        $day = fu_day($conn, $doctorId, $date, $duration, $ignoreAppointmentId);
        unset($day['slots']);
        $days[] = $day;
    }
    return $days;
}

/** The patient's other active (pending / confirmed) appointment, if any. */
function fu_active_appointment(mysqli $conn, int $patientId, int $exceptAppointmentId = 0): ?array
{
    $st = $conn->prepare(
        "SELECT a.appointment_id, a.slot_start, d.department_name, u.first_name, u.last_name
         FROM appointments a JOIN departments d ON d.department_id = a.department_id JOIN users u ON u.user_id = a.doctor_id
         WHERE a.patient_id = ? AND a.status IN ('pending', 'confirmed') AND a.appointment_id <> ?
         ORDER BY a.slot_start LIMIT 1"
    );
    $st->bind_param('ii', $patientId, $exceptAppointmentId);
    $st->execute();
    $r = $st->get_result()->fetch_assoc();
    $st->close();
    return $r ?: null;
}

/** "Oct 20, 2:00 PM with Dr. Birung (Internal Medicine)" */
function fu_active_text(array $a): string
{
    return date('M j, g:i A', strtotime($a['slot_start'])) . ' with Dr. ' . trim($a['last_name']) . ' (' . $a['department_name'] . ')';
}

/**
 * Patient search for the picker: this doctor's own patients first (seen
 * before), then everyone else. Name or mobile number.
 */
function fu_find_patients(mysqli $conn, int $doctorId, string $q): array
{
    $q = trim($q);
    if (mb_strlen($q) < 2) {
        return [];
    }
    $like = '%' . $q . '%';
    $digits = preg_replace('/\D/', '', $q);
    $phone = strlen($digits) >= 4 ? '%' . substr($digits, -9) . '%' : '%no-phone-match%';
    $st = $conn->prepare(
        "SELECT u.user_id, u.first_name, u.last_name, u.sex, u.birthdate, u.phone_number,
                g.first_name AS g_first, g.last_name AS g_last,
                (SELECT MAX(a.slot_start) FROM appointments a WHERE a.patient_id = u.user_id AND a.doctor_id = ? AND a.status = 'completed') AS last_seen
         FROM users u LEFT JOIN users g ON g.user_id = u.guardian_id
         WHERE u.role = 'patient' AND u.archived_at IS NULL
           AND (CONCAT(u.first_name, ' ', u.last_name) LIKE ? OR u.last_name LIKE ? OR u.phone_number LIKE ? OR g.phone_number LIKE ?)
         ORDER BY last_seen IS NULL, last_seen DESC, u.last_name, u.first_name
         LIMIT 12"
    );
    $st->bind_param('issss', $doctorId, $like, $like, $phone, $phone);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    $out = [];
    foreach ($rows as $r) {
        $age = $r['birthdate'] ? (new DateTime($r['birthdate']))->diff(new DateTime('today'))->y : null;
        $act = fu_active_appointment($conn, (int) $r['user_id']);
        $out[] = [
            'id' => (int) $r['user_id'],
            'name' => trim($r['first_name'] . ' ' . $r['last_name']),
            'initials' => strtoupper(mb_substr($r['first_name'], 0, 1) . mb_substr($r['last_name'], 0, 1)),
            'info' => implode(' · ', array_filter([
                ucfirst((string) $r['sex']),
                $age !== null ? $age . ' yrs' : null,
                $r['g_first'] ? 'child of ' . trim($r['g_first'] . ' ' . $r['g_last']) : null
            ])),
            'mine' => $r['last_seen'] !== null,
            'last_seen' => $r['last_seen'] ? date('M j, Y', strtotime($r['last_seen'])) : null,
            'active' => $act ? fu_active_text($act) : null,
        ];
    }
    return $out;
}

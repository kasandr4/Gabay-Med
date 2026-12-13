<?php
// includes/schedule_resolver.php
// The ONE place that decides whether a doctor is on duty on a date, what
// hours, and how many patients they can see. Every page that books, lists or
// checks a doctor's day goes through resolve_effective_schedule(): patient
// booking, walk-in, follow-ups, the doctor's My Schedule, the front desk's
// Doctor Availability + View day, the admin pages, slot limits.
//
// RULE (2026-12-08, date-based duty calendar only - the weekly roster is gone):
//   1. An override for that date (doctor_schedule_overrides - the doctor's own
//      leave, half day or changed hours from My Schedule) always wins.
//   2. Otherwise the doctor is on duty ONLY if the date is in
//      doctor_duty_days (set by the admin on Doctor Schedules > Set up by
//      doctor, admin/duty-calendar-ajax.php): a whole day, 8:00 AM-5:00 PM
//      (lunch skipped by includes/slot_grid.php), max_patients = the
//      doctor's current limit.
//   3. No date = off duty.
// doctor_weekly_schedules is no longer read (kept in the database for
// history; scripts/migrate-weekly-to-duty-days.php converted it to dates).
// duty_schedule holds legacy demo rows only and is not read either.

// The ONE place that classifies which override statuses put the doctor
// ON DUTY (with explicit hours) vs fully OFF for the date. Both
// resolve_effective_schedule() and includes/schedule_conflicts.php's
// override_is_full_day_off() key off this constant.
const OVERRIDE_STATUSES_ON_DUTY = ['available', 'half_day'];

// Patients per day when nothing else sets a limit (also every doctor's
// default limit). An override-only day (the doctor coming in on a date that
// isn't on the calendar) uses the doctor's current limit, never "unlimited".
const OVERRIDE_FALLBACK_MAX_PATIENTS = 20;

// Hours of every duty-calendar day (admin can't set half days there).
const DUTY_CALENDAR_START = '08:00:00';
const DUTY_CALENDAR_END = '17:00:00';

/** Per-request caches for the look-ups below. */
function &duty_calendar_cache(): array
{
    static $cache = ['months' => []];
    return $cache;
}

/** Call after writing doctor_duty_days in the same request. */
function duty_calendar_cache_reset(): void
{
    $c = &duty_calendar_cache();
    $c = ['months' => []];
}

/**
 * The doctor's duty dates in the month containing $dateStr, as a
 * ['Y-m-d' => true] set (empty when none). One query per doctor + month.
 */
function get_duty_month_days(mysqli $conn, int $doctorId, string $dateStr): array
{
    $monthStart = substr($dateStr, 0, 7) . '-01';
    $key = $doctorId . '|' . $monthStart;
    $c = &duty_calendar_cache();
    if (!isset($c['months'][$key])) {
        $monthEnd = date('Y-m-t', strtotime($monthStart));
        $stmt = $conn->prepare('SELECT duty_date FROM doctor_duty_days WHERE doctor_id = ? AND duty_date BETWEEN ? AND ?');
        $stmt->bind_param('iss', $doctorId, $monthStart, $monthEnd);
        $stmt->execute();
        $days = [];
        foreach ($stmt->get_result()->fetch_all(MYSQLI_NUM) as $r) {
            $days[$r[0]] = true;
        }
        $stmt->close();
        $c['months'][$key] = $days;
    }
    return $c['months'][$key];
}

/** Is $dateStr one of the doctor's duty dates? */
function is_duty_date(mysqli $conn, int $doctorId, string $dateStr): bool
{
    return isset(get_duty_month_days($conn, $doctorId, $dateStr)[$dateStr]);
}

/**
 * The doctor's current patients-per-day limit. The duty calendar stores no
 * limit, so every doctor has the hospital default
 * (OVERRIDE_FALLBACK_MAX_PATIENTS, 20) - the value every old weekly row
 * carried. Kept as a function so a per-doctor limit can be added later in
 * one place.
 */
function get_doctor_current_limit(mysqli $conn, int $doctorId): int
{
    return OVERRIDE_FALLBACK_MAX_PATIENTS;
}

/**
 * Returns the override row for this doctor + exact date, or null.
 */
function get_schedule_override(mysqli $conn, int $doctorId, string $dateStr): ?array
{
    $stmt = $conn->prepare(
        "SELECT status, start_time, end_time, reason, notes
         FROM doctor_schedule_overrides
         WHERE doctor_id = ? AND override_date = ?
         LIMIT 1"
    );
    $stmt->bind_param("is", $doctorId, $dateStr);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/**
 * One effective-schedule answer for a doctor + date.
 *
 * Returns:
 *   on_duty         bool     can this doctor see patients this date
 *   start, end      ?string  'HH:MM:SS' or null
 *   max_patients    ?int
 *   calendar_status string   one of: available | off_duty | leave | half_day
 *   override_status ?string  the raw override status if one exists
 *                            (no_change | available | half_day |
 *                            emergency_leave | training | meeting |
 *                            unavailable), else null
 *   reason, notes   ?string  from the override, if any
 *   source          string   override | calendar | none
 *   leave_from      ?string  'HH:MM:SS' when an emergency leave starts
 *                            part-way through the day (2026-12-12); the
 *                            doctor is then on duty start..leave_from
 */
function resolve_effective_schedule(mysqli $conn, int $doctorId, string $dateStr): array
{
    $onCalendar = is_duty_date($conn, $doctorId, $dateStr);
    $override = get_schedule_override($conn, $doctorId, $dateStr);

    $base = [
        'on_duty'         => false,
        'start'           => null,
        'end'             => null,
        'max_patients'    => null,
        'calendar_status' => 'off_duty',
        'override_status' => $override['status'] ?? null,
        'reason'          => $override['reason'] ?? null,
        'notes'           => $override['notes'] ?? null,
        'source'          => 'none',
        'leave_from'      => null,
    ];

    if ($override && $override['status'] !== 'no_change') {
        // Emergency leave from a time of day (2026-12-12,
        // includes/doctor_emergency.php): on duty from the duty start until
        // the leave starts; 'leave_from' tells the pages to say "Emergency
        // leave from 10:30 AM". start_time NULL = the whole day (below).
        if ($override['status'] === 'emergency_leave' && !empty($override['start_time']) && $override['start_time'] > DUTY_CALENDAR_START) {
            $base['on_duty'] = true;
            $base['start'] = DUTY_CALENDAR_START;
            $base['end'] = $override['start_time'];
            $base['max_patients'] = get_doctor_current_limit($conn, $doctorId);
            $base['calendar_status'] = 'half_day';
            $base['leave_from'] = $override['start_time'];
            $base['source'] = 'override';
            return $base;
        }
        if (in_array($override['status'], OVERRIDE_STATUSES_ON_DUTY, true)) {
            $base['on_duty'] = true;
            $base['max_patients'] = get_doctor_current_limit($conn, $doctorId);
            if ($override['status'] === 'available') {
                $base['start'] = $override['start_time'] ?: DUTY_CALENDAR_START;
                $base['end'] = $override['end_time'] ?: DUTY_CALENDAR_END;
                $base['calendar_status'] = 'available';
            } else { // half_day
                $base['start'] = $override['start_time'];
                $base['end'] = $override['end_time'];
                $base['calendar_status'] = 'half_day';
            }
        } else { // emergency_leave, training, meeting, unavailable
            $base['calendar_status'] = 'leave';
        }
        $base['source'] = 'override';
        return $base;
    }

    if ($onCalendar) {
        $base['on_duty'] = true;
        $base['start'] = DUTY_CALENDAR_START;
        $base['end'] = DUTY_CALENDAR_END;
        $base['max_patients'] = get_doctor_current_limit($conn, $doctorId);
        $base['calendar_status'] = 'available';
        $base['source'] = 'calendar';
    }

    return $base;
}

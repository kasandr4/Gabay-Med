<?php
// includes/schedule_conflicts.php
// Shared helper for finding appointments that are stuck "orphaned" by a
// doctor_schedule_overrides row: patients who already have an active
// (pending/confirmed) appointment at a date/time the doctor is no longer
// actually available for, because an override was set AFTER they booked.
//
// Also covers the same problem caused by the admin removing a date from a
// doctor's duty calendar (doctor_duty_days) after patients booked it - see
// calendar_orphan_sql() below. (The weekly-schedule checks were removed
// 2026-12-08 with the weekly roster itself.)
//
// This never touches the appointment itself - neither overrides nor
// duty-calendar edits ever cancel/move a booking themselves (see
// includes/schedule_resolver.php). Surfacing these here is what lets a
// human (front-desk staff, or the doctor) do the part software shouldn't
// do silently: decide whether to call the patient, reschedule them, or
// cancel outright.
//
// Used by:
//   - doctor/my-schedule-actions.php     (to notify staff the moment a
//     doctor's override creates conflicts)
//   - staff/schedule-conflicts.php       (the review/action queue itself)
//   - admin/duty-calendar-ajax.php       (2026-12-08: dates removed from a
//     doctor's duty calendar - see calendar_orphan_sql())

require_once __DIR__ . '/schedule_resolver.php'; // OVERRIDE_STATUSES_ON_DUTY, resolve_effective_schedule() — not every caller of this file guarantees that require happens first on its own

/**
 * Whether an override status takes the doctor fully off duty for the
 * WHOLE day (no hours at all). Keys off OVERRIDE_STATUSES_ON_DUTY in
 * includes/schedule_resolver.php - the one place this classification is
 * defined - rather than maintaining a second, independent copy of the
 * status list here (FIXED 2026-09-14: those two lists used to be
 * maintained separately and could have silently drifted).
 */
function override_is_full_day_off(string $status): bool
{
    return $status !== 'no_change' && !in_array($status, OVERRIDE_STATUSES_ON_DUTY, true);
}

/**
 * Finds active appointments for ONE doctor + date that no longer fall
 * inside that doctor's effective on-duty hours, given a specific
 * override row already known (doctorId/date/status/start/end - as just
 * saved by save_override). Returns appointment rows with patient contact
 * info attached. Empty array if the override doesn't create any conflict
 * (e.g. status is 'available', or 'no_change', or no appointments exist).
 */
function find_conflicting_appointments_for_override(mysqli $conn, int $doctorId, string $dateStr, string $overrideStatus, ?string $overrideStart, ?string $overrideEnd): array
{
    if ($overrideStatus === 'no_change' || $overrideStatus === 'available') {
        return [];
    }

    // 2026-12-12: emergency leave from a time of day - everything from
    // that time on is orphaned (the same check as the queries below).
    if ($overrideStatus === 'emergency_leave' && $overrideStart !== null && $overrideStart !== '') {
        $stmt = $conn->prepare(
            "SELECT a.appointment_id, a.slot_start, a.slot_end, a.status,
                    p.user_id AS patient_id, p.first_name, p.last_name, p.phone_number
             FROM appointments a
             JOIN users p ON p.user_id = a.patient_id
             WHERE a.doctor_id = ? AND DATE(a.slot_start) = ?
               AND a.status IN ('pending', 'confirmed')
               AND TIME(a.slot_start) >= ?
             ORDER BY a.slot_start ASC"
        );
        $stmt->bind_param("iss", $doctorId, $dateStr, $overrideStart);
    } elseif (override_is_full_day_off($overrideStatus)) {
        // Whole day is off - every active appointment that date is orphaned.
        $stmt = $conn->prepare(
            "SELECT a.appointment_id, a.slot_start, a.slot_end, a.status,
                    p.user_id AS patient_id, p.first_name, p.last_name, p.phone_number
             FROM appointments a
             JOIN users p ON p.user_id = a.patient_id
             WHERE a.doctor_id = ? AND DATE(a.slot_start) = ?
               AND a.status IN ('pending', 'confirmed')
             ORDER BY a.slot_start ASC"
        );
        $stmt->bind_param("is", $doctorId, $dateStr);
    } else {
        // half_day - only appointments OUTSIDE the override's start/end
        // window are orphaned; the rest are still covered.
        $stmt = $conn->prepare(
            "SELECT a.appointment_id, a.slot_start, a.slot_end, a.status,
                    p.user_id AS patient_id, p.first_name, p.last_name, p.phone_number
             FROM appointments a
             JOIN users p ON p.user_id = a.patient_id
             WHERE a.doctor_id = ? AND DATE(a.slot_start) = ?
               AND a.status IN ('pending', 'confirmed')
               AND (TIME(a.slot_start) < ? OR TIME(a.slot_start) >= ?)
             ORDER BY a.slot_start ASC"
        );
        $stmt->bind_param("isss", $doctorId, $dateStr, $overrideStart, $overrideEnd);
    }

    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * SQL fragment (2026-12-08): active appointments, today onward, on a date
 * that isn't one of the doctor's duty dates (doctor_duty_days) and has no
 * override of its own - i.e. an admin removed that date from the duty
 * calendar after the patient booked (booking itself only allows duty dates). Reported with override_status 'unavailable' and reason
 * 'Removed from duty calendar' so every page that already labels these
 * rows keeps working. Dates with an override are left to the override
 * queries below (the override wins for that date, see schedule_resolver).
 * $extraWhere / $select are trusted literals from this file only.
 */
function calendar_orphan_sql(string $select, string $extraWhere = ''): string
{
    return "SELECT $select
         FROM appointments a
         LEFT JOIN doctor_duty_days dd
            ON dd.doctor_id = a.doctor_id AND dd.duty_date = DATE(a.slot_start)
         LEFT JOIN doctor_schedule_overrides o
            ON o.doctor_id = a.doctor_id AND o.override_date = DATE(a.slot_start) AND o.status <> 'no_change'
         JOIN users doc ON doc.user_id = a.doctor_id
         JOIN users p ON p.user_id = a.patient_id
         WHERE a.status IN ('pending', 'confirmed')
           AND DATE(a.slot_start) >= CURDATE()
           AND dd.duty_day_id IS NULL
           AND o.override_id IS NULL $extraWhere";
}

/**
 * Scans every active (today onward), non-'no_change', non-'available'
 * override on file and returns one row per orphaned appointment across
 * ALL doctors, joined with doctor + patient details - this is what
 * staff/schedule-conflicts.php lists. Single query rather than looping
 * find_conflicting_appointments_for_override() per doctor/date, since
 * staff need to see the whole hospital's conflicts at once.
 */
function find_all_schedule_conflicts(mysqli $conn): array
{
    $stmt = $conn->prepare(
        "SELECT
            a.appointment_id, a.slot_start, a.slot_end, a.status AS appointment_status,
            p.user_id AS patient_id, p.first_name AS patient_first, p.last_name AS patient_last, p.phone_number,
            doc.user_id AS doctor_id, doc.first_name AS doctor_first, doc.last_name AS doctor_last,
            o.status AS override_status, o.reason AS override_reason, o.start_time AS override_start, o.end_time AS override_end
         FROM doctor_schedule_overrides o
         JOIN appointments a
            ON a.doctor_id = o.doctor_id
           AND DATE(a.slot_start) = o.override_date
           AND a.status IN ('pending', 'confirmed')
         JOIN users doc ON doc.user_id = o.doctor_id
         JOIN users p ON p.user_id = a.patient_id
         WHERE o.override_date >= CURDATE()
           AND o.status NOT IN ('no_change', 'available')
           AND (
                o.status IN ('training', 'meeting', 'unavailable')
                -- 2026-12-12: emergency leave from a time of day only catches
                -- appointments from that time (includes/doctor_emergency.php)
                OR (o.status = 'emergency_leave' AND (o.start_time IS NULL OR TIME(a.slot_start) >= o.start_time))
                OR (o.status = 'half_day' AND (TIME(a.slot_start) < o.start_time OR TIME(a.slot_start) >= o.end_time))
           )
         UNION ALL "
        . calendar_orphan_sql(
            "a.appointment_id, a.slot_start, a.slot_end, a.status AS appointment_status,
            p.user_id AS patient_id, p.first_name AS patient_first, p.last_name AS patient_last, p.phone_number,
            doc.user_id AS doctor_id, doc.first_name AS doctor_first, doc.last_name AS doctor_last,
            'unavailable' AS override_status, 'Removed from duty calendar' AS override_reason, NULL AS override_start, NULL AS override_end"
        ) . "
         ORDER BY slot_start ASC"
    );
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Total count of orphaned appointments, for the staff sidebar badge.
 * Cheaper than find_all_schedule_conflicts() when only the count is
 * needed (e.g. rendering the nav badge on every staff page load).
 */
function count_schedule_conflicts(mysqli $conn): int
{
    $stmt = $conn->prepare(
        "SELECT COUNT(*) AS c
         FROM doctor_schedule_overrides o
         JOIN appointments a
            ON a.doctor_id = o.doctor_id
           AND DATE(a.slot_start) = o.override_date
           AND a.status IN ('pending', 'confirmed')
         WHERE o.override_date >= CURDATE()
           AND o.status NOT IN ('no_change', 'available')
           AND (
                o.status IN ('training', 'meeting', 'unavailable')
                -- 2026-12-12: emergency leave from a time of day only catches
                -- appointments from that time (includes/doctor_emergency.php)
                OR (o.status = 'emergency_leave' AND (o.start_time IS NULL OR TIME(a.slot_start) >= o.start_time))
                OR (o.status = 'half_day' AND (TIME(a.slot_start) < o.start_time OR TIME(a.slot_start) >= o.end_time))
           )"
    );
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    $stmt = $conn->prepare(calendar_orphan_sql('COUNT(*) AS c'));
    $stmt->execute();
    $cal = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (int) ($row['c'] ?? 0) + (int) ($cal['c'] ?? 0);
}

/**
 * Same as find_all_schedule_conflicts() but scoped to ONE doctor's own
 * orphaned appointments - powers the "Needs Follow-Up" panel on
 * doctor/my-schedule.php, the doctor-side equivalent of
 * staff/schedule-conflicts.php's hospital-wide list.
 */
function find_schedule_conflicts_for_doctor(mysqli $conn, int $doctorId): array
{
    $stmt = $conn->prepare(
        "SELECT
            a.appointment_id, a.slot_start, a.slot_end, a.status AS appointment_status,
            p.user_id AS patient_id, p.first_name AS patient_first, p.last_name AS patient_last, p.phone_number,
            o.status AS override_status, o.reason AS override_reason, o.start_time AS override_start, o.end_time AS override_end
         FROM doctor_schedule_overrides o
         JOIN appointments a
            ON a.doctor_id = o.doctor_id
           AND DATE(a.slot_start) = o.override_date
           AND a.status IN ('pending', 'confirmed')
         JOIN users p ON p.user_id = a.patient_id
         WHERE o.doctor_id = ?
           AND o.override_date >= CURDATE()
           AND o.status <> 'no_change'
           AND (
                o.status IN ('training', 'meeting', 'unavailable')
                -- 2026-12-12: emergency leave from a time of day only catches
                -- appointments from that time (includes/doctor_emergency.php)
                OR (o.status = 'emergency_leave' AND (o.start_time IS NULL OR TIME(a.slot_start) >= o.start_time))
                OR (o.status = 'half_day' AND (TIME(a.slot_start) < o.start_time OR TIME(a.slot_start) >= o.end_time))
                -- 2026-10-10: changed hours (available + new hours) also
                -- leave out anyone booked outside them
                OR (o.status = 'available' AND o.start_time IS NOT NULL AND o.end_time IS NOT NULL
                    AND (TIME(a.slot_start) < o.start_time OR TIME(a.slot_start) >= o.end_time))
           )
         UNION ALL "
        . calendar_orphan_sql(
            "a.appointment_id, a.slot_start, a.slot_end, a.status AS appointment_status,
            p.user_id AS patient_id, p.first_name AS patient_first, p.last_name AS patient_last, p.phone_number,
            'unavailable' AS override_status, 'Removed from duty calendar' AS override_reason, NULL AS override_start, NULL AS override_end",
            'AND a.doctor_id = ?'
        ) . "
         ORDER BY slot_start ASC"
    );
    $stmt->bind_param("ii", $doctorId, $doctorId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/**
 * Notifies each patient whose appointment was just orphaned by a
 * doctor's override - so they hear about it right away instead of only
 * finding out once staff happen to work through the Schedule Conflicts
 * queue (see staff/schedule-conflicts.php, which still owns the actual
 * reschedule/cancel decision - this is purely a heads-up, it doesn't
 * touch the appointment itself). Called right alongside
 * notify_staff_of_schedule_conflict() in doctor/my-schedule-actions.php's
 * save_override action, reusing the same $conflicts rows already
 * fetched by find_conflicting_appointments_for_override().
 */
function notify_patients_of_schedule_conflict(mysqli $conn, string $doctorName, array $conflicts): void
{
    foreach ($conflicts as $conflict) {
        $whenLabel = date('M j, Y \a\t g:i A', strtotime($conflict['slot_start']));
        $message = "Dr. {$doctorName} is no longer available for your appointment on {$whenLabel}. "
            . "Our staff will contact you to reschedule - or you can cancel it yourself and book a new time "
            . "if you'd rather not wait.";
        create_notification($conn, (int) $conflict['patient_id'], $message, 'dashboard.php');
    }
}

/**
 * Notifies every active staff account that a doctor's override just
 * orphaned some appointments. Called right after save_override() in
 * doctor/my-schedule-actions.php when find_conflicting_appointments_for_override()
 * comes back non-empty. Staff (not admin) because they're the ones who
 * own patient-facing rescheduling/check-in in this system - see
 * staff/walk-in.php and staff/check-in.php.
 */
/**
 * Notifies every active staff account when a doctor's override orphans
 * existing appointments - purely informational now (e.g. so front-desk
 * can expect calls from confused patients, or heads-up walk-ins about
 * that doctor being out). The doctor themselves owns actually fixing
 * these - see doctor/my-schedule.php's "Needs Follow-Up" panel - staff
 * have no action to take here, just visibility via the read-only
 * Doctor Availability page this links to.
 */
function notify_staff_of_schedule_conflict(mysqli $conn, string $doctorName, string $dateStr, int $conflictCount): void
{
    // FIXED (staff_type split, 013_staff_subtype.sql): 'staff' is now two
    // unrelated jobs. Only front-desk staff own rescheduling/check-in -
    // inventory-counting staff have nothing to do with a doctor's
    // schedule and shouldn't get pinged about it.
    $stmt = $conn->prepare("SELECT user_id FROM users WHERE role = 'staff' AND staff_type = 'front_desk' AND is_active = 1 AND archived_at IS NULL");
    $stmt->execute();
    $staffIds = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'user_id');
    $stmt->close();

    if (empty($staffIds)) {
        return;
    }

    $dateLabel = date('M j, Y', strtotime($dateStr));
    $message = "Dr. {$doctorName} marked {$dateLabel} as unavailable — "
        . $conflictCount . ($conflictCount === 1 ? " patient's appointment is" : " patients' appointments are")
        . " affected. The doctor is handling rescheduling; you may get walk-ins or calls asking about that day.";

    foreach ($staffIds as $staffId) {
        create_notification($conn, (int) $staffId, $message, 'schedule-conflicts.php');
    }
}

/**
 * Front-desk heads-up when an admin publishes a duty-calendar month
 * (admin/duty-calendar-ajax.php) that leaves booked patients on a day the
 * doctor is no longer on duty (2026-12-08). One summary per publish; patients get
 * notify_patients_of_schedule_conflict() as usual.
 */
function notify_staff_of_calendar_conflict(mysqli $conn, string $doctorName, string $monthLabel, int $conflictCount): void
{
    $stmt = $conn->prepare("SELECT user_id FROM users WHERE role = 'staff' AND staff_type = 'front_desk' AND is_active = 1 AND archived_at IS NULL");
    $stmt->execute();
    $staffIds = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'user_id');
    $stmt->close();

    $message = "Dr. {$doctorName}'s {$monthLabel} duty calendar was just updated — "
        . $conflictCount . ($conflictCount === 1 ? " patient's appointment is" : " patients' appointments are")
        . " now on a day the doctor is not on duty. The doctor is handling rescheduling; you may get walk-ins or calls asking about it.";

    foreach ($staffIds as $staffId) {
        create_notification($conn, (int) $staffId, $message, 'schedule-conflicts.php');
    }
}

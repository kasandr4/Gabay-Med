<?php
// includes/doctor_emergency.php
// Emergency hand-over of a doctor's remaining appointments for TODAY
// (2026-12-12, sql/doctor_emergency_handover_2026-12-12.sql, draft
// docs/doctor-substitution-draft.html).
//
// WHO reports: the doctor ("I can't attend today" on Home / Today's
// Patients, doctor/emergency-actions.php - always the logged-in doctor),
// or admin / front desk for them ("Report emergency for this doctor":
// admin/emergency-actions.php, staff/emergency-actions.php). Only for today,
// only for OPD doctors (a department that takes outpatient bookings -
// is_outpatient_bookable(), so not Surgery / Anesthesiology).
//
// STEP 1  scope: from now on (the next slot) / whole day / afternoon (1 PM)
//         + reason (the detail is stored in doctor_emergency_reports and
//         shown to admin only; the leave itself just says Emergency leave).
// STEP 2  de_plan(): the affected appointments (pending / confirmed, no
//         consultation started; "from now on" also takes patients who
//         already arrived earlier and haven't been seen), the same-
//         department doctors on duty today (resolve_effective_schedule())
//         with booked / limit, and per row: hand over to Dr. X, reschedule
//         with me (Needs Follow-Up) or cancel and notify. New time = the
//         same time if the substitute is free, else their nearest free slot
//         after it today (slot_grid: lunch, length); none -> that row must
//         be rescheduled or cancelled. Over a substitute's limit = error.
// STEP 3  de_apply(): in ONE transaction - re-plans with the rows locked,
//         saves the report, the emergency_leave override (start_time = the
//         time the leave starts; NULL = whole day), moves handed-over rows
//         to the substitute (same appointment id / reference number;
//         checked_in_at kept, so an arrived patient keeps their place in the
//         queue), cancels the cancel rows ("Doctor emergency"; the patient's
//         late-cancel / no-show counts are not touched), leaves reschedule
//         rows where they are (the override puts them in the doctor's Needs
//         Follow-Up), and writes the audit log. Notifications after commit.
//
// PATIENT PORTAL: de_pending_change() / de_patient_keep() /
// de_patient_reschedule() - "Your appointment changed" with Keep with Dr. B
// or Reschedule with Dr. A (Dr. A's open slots on their next duty dates).
// "Covering for Dr. A" anywhere: de_covering_for().

require_once __DIR__ . '/schedule_resolver.php';
require_once __DIR__ . '/slot_grid.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/audit_log.php';
require_once __DIR__ . '/sms.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/reference_number.php';

const DE_SCOPES = ['from_now' => 'From now on', 'whole_day' => 'Whole day', 'afternoon' => 'Afternoon only'];
const DE_REASONS = [
    'personal'       => 'Personal / family emergency',
    'emergency_case' => 'Called to an emergency case',
    'sick'           => 'Sick',
    'other'          => 'Other',
];
const DE_AFTERNOON = '13:00:00';
const DE_PATIENT_REASON = 'Doctor emergency';
const DE_RESCHEDULE_DAYS = 21; // "Reschedule with Dr. A": how far ahead to look
const DE_SMS_MAX = 306;        // 2 SMS

/** An active OPD doctor (with department), or null. */
function de_doctor(mysqli $conn, int $doctorId): ?array
{
    if ($doctorId <= 0) {
        return null;
    }
    $stmt = $conn->prepare(
        "SELECT u.user_id, u.first_name, u.last_name, u.department_id, d.department_name
         FROM users u JOIN departments d ON d.department_id = u.department_id
         WHERE u.user_id = ? AND u.role = 'doctor' AND u.is_active = 1 AND u.archived_at IS NULL"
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

function de_name(array $u): string
{
    return 'Dr. ' . trim($u['first_name'] . ' ' . $u['last_name']);
}

function de_short(array $u): string
{
    return 'Dr. ' . trim($u['last_name']);
}

function de_time(string $t): string
{
    return date('g:i A', strtotime($t));
}

/**
 * Whether sql/doctor_emergency_handover_2026-12-12.sql has been applied.
 * Until it is, the buttons, tags and patient card stay hidden instead of
 * breaking the pages that show them.
 */
function de_ready(mysqli $conn): bool
{
    static $ready = null;
    if ($ready === null) {
        $res = $conn->query("SHOW TABLES LIKE 'appointment_handovers'");
        $ready = $res && $res->num_rows > 0;
    }
    return $ready;
}

/** Why this doctor can't report an emergency for $date now (null = can). */
function de_cannot_report(mysqli $conn, array $doc, string $date): ?string
{
    if (!de_ready($conn)) {
        return 'Emergency hand-over is not set up yet (database update pending).';
    }
    if ($date !== date('Y-m-d')) {
        return 'An emergency can only be reported for today.';
    }
    $s = resolve_effective_schedule($conn, (int) $doc['user_id'], $date);
    if (!empty($s['leave_from']) || $s['calendar_status'] === 'leave') {
        return de_name($doc) . ' is already on leave today.';
    }
    if (!$s['on_duty'] || !$s['start'] || !$s['end']) {
        return de_name($doc) . ' is not on duty today.';
    }
    if ($s['end'] <= date('H:i:s')) {
        return de_name($doc) . "'s hours today are already over.";
    }
    return null;
}

/** Whether to show the "I can't attend today" / "Report emergency" button. */
function de_can_report(mysqli $conn, int $doctorId): bool
{
    $doc = de_doctor($conn, $doctorId);
    return $doc !== null && de_cannot_report($conn, $doc, date('Y-m-d')) === null;
}

/** The slot times ('HH:MM:SS') of a doctor's day. */
function de_day_slots(int $duration, string $start, string $end): array
{
    return get_clinic_time_slots($duration, substr($start, 0, 5), substr($end, 0, 5));
}

/** When the affected appointments start: null = whole day. */
function de_cutoff(string $scope, int $duration, array $sched): ?string
{
    if ($scope === 'whole_day') {
        return null;
    }
    if ($scope === 'afternoon') {
        return DE_AFTERNOON;
    }
    $now = date('H:i:s');
    foreach (de_day_slots($duration, $sched['start'], $sched['end']) as $t) {
        if ($t >= $now) {
            return $t;
        }
    }
    return $sched['end'];
}

/** The doctor's appointments today that the report covers. */
function de_affected(mysqli $conn, int $doctorId, string $date, ?string $cutoff): array
{
    $stmt = $conn->prepare(
        "SELECT a.appointment_id, a.created_at, a.slot_start, a.slot_end, a.status, a.is_follow_up, a.checked_in_at,
                a.booking_source, a.department_id, u.user_id AS patient_id, u.first_name, u.last_name, u.birthdate, u.sex,
                u.phone_number, u.email
         FROM appointments a
         JOIN users u ON u.user_id = a.patient_id
         WHERE a.doctor_id = ? AND a.slot_start >= ? AND a.slot_start < DATE_ADD(?, INTERVAL 1 DAY)
           AND a.status IN ('pending', 'confirmed')
           AND NOT EXISTS (SELECT 1 FROM consultations c WHERE c.appointment_id = a.appointment_id)
         ORDER BY a.slot_start ASC"
    );
    $stmt->bind_param('iss', $doctorId, $date, $date);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    if ($cutoff === null) {
        return $rows;
    }
    // From the cut-off on, plus anyone already here and not yet seen.
    return array_values(array_filter($rows, fn($r) => substr($r['slot_start'], 11) >= $cutoff || $r['checked_in_at'] !== null));
}

/** Same-department doctors on duty today (not on leave), least booked first. */
function de_substitutes(mysqli $conn, array $doc, string $date): array
{
    $stmt = $conn->prepare(
        "SELECT user_id, first_name, last_name FROM users
         WHERE role = 'doctor' AND is_active = 1 AND archived_at IS NULL AND department_id = ? AND user_id <> ?
         ORDER BY last_name, first_name"
    );
    $dept = (int) $doc['department_id'];
    $id = (int) $doc['user_id'];
    $stmt->bind_param('ii', $dept, $id);
    $stmt->execute();
    $docs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $duration = get_department_duration_minutes($conn, $dept);
    $now = date('H:i:s');
    $out = [];
    foreach ($docs as $d) {
        $sid = (int) $d['user_id'];
        $s = resolve_effective_schedule($conn, $sid, $date);
        if (!$s['on_duty'] || !$s['start'] || !$s['end'] || $s['end'] <= $now) {
            continue;
        }
        $stmt = $conn->prepare(
            "SELECT slot_start FROM appointments
             WHERE doctor_id = ? AND status IN ('pending', 'confirmed', 'completed')
               AND slot_start >= ? AND slot_start < DATE_ADD(?, INTERVAL 1 DAY)"
        );
        $stmt->bind_param('iss', $sid, $date, $date);
        $stmt->execute();
        $taken = [];
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $taken[substr($r['slot_start'], 11)] = true;
        }
        $stmt->close();
        $out[$sid] = [
            'id'       => $sid,
            'name'     => de_name($d),
            'short'    => de_short($d),
            'first'    => $d['first_name'],
            'last'     => $d['last_name'],
            'start'    => $s['start'],
            'end'      => $s['end'],
            'hours'    => de_time($s['start']) . ' – ' . de_time($s['end']),
            'max'      => (int) ($s['max_patients'] ?? 0),
            'booked'   => count($taken),
            'assigned' => 0,
            'slots'    => de_day_slots($duration, $s['start'], $s['end']),
            'taken'    => $taken,
        ];
    }
    uasort($out, fn($a, $b) => $a['booked'] <=> $b['booked'] ?: strcmp($a['last'], $b['last']));
    return $out;
}

/** The substitute's time for an appointment at $orig: same time if free, else the nearest free one after it. */
function de_place(array $sub, string $orig, bool $arrived, string $now): ?string
{
    foreach ($sub['slots'] as $t) {
        if ($t < $orig || isset($sub['taken'][$t])) {
            continue;
        }
        // Keeping the same time is always fine; a later time must still be
        // to come, unless the patient is already here (their place in the
        // queue goes by arrival, not by the time).
        if (!$arrived && $t !== $orig && $t < $now) {
            continue;
        }
        return $t;
    }
    return null;
}

function de_age_sex(array $r): string
{
    $age = '';
    if ($r['birthdate']) {
        $y = (new DateTime($r['birthdate']))->diff(new DateTime('today'))->y;
        $age = $y . ' y';
    }
    $sex = $r['sex'] === 'male' ? 'M' : ($r['sex'] === 'female' ? 'F' : '');
    return trim($age . ($age && $sex ? ' · ' : '') . $sex);
}

/**
 * Works out step 2 (and, inside de_apply(), what will be saved).
 * $choices: [appointment_id => 'h:<doctor id>' | 'res' | 'can'] - anything
 * missing or unknown gets the default.
 */
function de_plan(mysqli $conn, array $doc, string $scope, array $choices = []): array
{
    $date = date('Y-m-d');
    $now = date('H:i:s');
    $docId = (int) $doc['user_id'];
    $sched = resolve_effective_schedule($conn, $docId, $date);
    $duration = get_department_duration_minutes($conn, (int) $doc['department_id']);
    $cutoff = de_cutoff($scope, $duration, $sched);
    $rows = de_affected($conn, $docId, $date, $cutoff);

    // The leave starts at the cut-off, or earlier if someone already here
    // from an earlier time is included (so a Reschedule row still lands in
    // Needs Follow-Up). At or before the duty start = the whole day.
    $leaveFrom = $cutoff;
    foreach ($rows as $r) {
        $t = substr($r['slot_start'], 11);
        if ($leaveFrom !== null && $t < $leaveFrom) {
            $leaveFrom = $t;
        }
    }
    if ($leaveFrom !== null && $leaveFrom <= DUTY_CALENDAR_START) {
        $leaveFrom = null;
    }

    $subs = de_substitutes($conn, $doc, $date);
    $noSubs = !$subs;
    $errors = [];
    $out = [];
    foreach ($rows as $r) {
        $id = (int) $r['appointment_id'];
        $arrived = $r['checked_in_at'] !== null;
        $follow = (int) $r['is_follow_up'] === 1;
        $orig = substr($r['slot_start'], 11);
        $choice = $choices[$id] ?? null;
        $subId = null;
        if (is_string($choice) && preg_match('/^h:(\d+)$/', $choice, $m)) {
            $subId = (int) $m[1];
            $action = 'hand';
        } elseif ($choice === 'res' || $choice === 'can') {
            $action = $choice;
        } else {
            $action = null;
        }
        $rowError = null;
        if ($action === 'hand' && !isset($subs[$subId])) {
            $rowError = $noSubs ? 'No other doctor is on duty to hand this patient to.' : 'That doctor is not on duty today.';
        }

        // Default: arrived -> hand over; follow-up -> reschedule; else hand
        // over to the least-loaded doctor who has a free time.
        $isDefault = false;
        if ($action === null) {
            $isDefault = true;
            $action = 'res';
            if (!$noSubs && ($arrived || !$follow)) {
                $best = null;
                foreach ($subs as $sid => $s) {
                    if (de_place($s, $orig, $arrived, $now) === null) {
                        continue;
                    }
                    $load = $s['booked'] + $s['assigned'];
                    if ($best === null || $load < $best[0]) {
                        $best = [$load, $sid];
                    }
                }
                if ($best !== null) {
                    $action = 'hand';
                    $subId = $best[1];
                }
            }
        }

        $newTime = null;
        if ($action === 'hand' && $rowError === null) {
            $newTime = de_place($subs[$subId], $orig, $arrived, $now);
            if ($newTime === null) {
                $rowError = $subs[$subId]['short'] . ' has no free time left today. Reschedule or cancel this one.';
            } else {
                $subs[$subId]['taken'][$newTime] = true;
                $subs[$subId]['assigned']++;
            }
        }
        if ($rowError !== null) {
            $errors[] = $rowError;
        }

        $out[] = [
            'id'         => $id,
            'ref'        => format_appointment_reference($r['appointment_id'], $r['created_at']),
            'time'       => de_time($r['slot_start']),
            'slot_start' => $r['slot_start'],
            'slot_end'   => $r['slot_end'],
            'patient'    => trim($r['first_name'] . ' ' . $r['last_name']),
            'first_name' => $r['first_name'],
            'patient_id' => (int) $r['patient_id'],
            'phone'      => (string) $r['phone_number'],
            'email'      => (string) $r['email'],
            'age_sex'    => de_age_sex($r),
            'arrived'    => $arrived,
            'follow_up'  => $follow,
            'action'     => $action,
            'choice'     => $action === 'hand' ? 'h:' . $subId : $action,
            'sub_id'     => $action === 'hand' ? $subId : null,
            'new_time'   => $newTime,
            'new_label'  => $newTime ? de_time($newTime) : null,
            'same_time'  => $newTime !== null && $newTime === $orig,
            'default'    => $isDefault,
            'error'      => $rowError,
        ];
    }

    $subList = [];
    foreach ($subs as $s) {
        $total = $s['booked'] + $s['assigned'];
        $over = $s['max'] > 0 && $total > $s['max'];
        if ($over) {
            $errors[] = "{$s['short']} would have {$total} of {$s['max']} patients today (over the limit). Reschedule some instead.";
        }
        $subList[] = [
            'id' => $s['id'], 'name' => $s['name'], 'short' => $s['short'], 'hours' => $s['hours'],
            'booked' => $s['booked'], 'assigned' => $s['assigned'], 'max' => $s['max'], 'over' => $over,
        ];
    }

    $counts = ['hand' => 0, 'res' => 0, 'can' => 0];
    foreach ($out as $r) {
        $counts[$r['action']]++;
    }

    return [
        'ok'          => !$errors,
        'errors'      => array_values(array_unique($errors)),
        'doctor'      => ['id' => $docId, 'name' => de_name($doc), 'short' => de_short($doc), 'department' => $doc['department_name']],
        'date'        => $date,
        'date_label'  => date('l, F j, Y', strtotime($date)),
        'now_label'   => de_time($now),
        'scope'       => $scope,
        'cutoff'      => $cutoff,
        'leave_from'  => $leaveFrom,
        'scope_label' => $leaveFrom === null ? 'Whole day' : 'From ' . de_time($leaveFrom),
        'no_subs'     => $noSubs,
        'subs'        => $subList,
        'rows'        => $out,
        'counts'      => $counts,
    ];
}

/** Step 1 summary for each scope: "10:30 AM onward · 5 patients". */
function de_scope_summary(mysqli $conn, array $doc): array
{
    $date = date('Y-m-d');
    $sched = resolve_effective_schedule($conn, (int) $doc['user_id'], $date);
    $duration = get_department_duration_minutes($conn, (int) $doc['department_id']);
    $out = [];
    foreach (array_keys(DE_SCOPES) as $scope) {
        $cutoff = de_cutoff($scope, $duration, $sched);
        $n = count(de_affected($conn, (int) $doc['user_id'], $date, $cutoff));
        $out[$scope] = [
            'label' => DE_SCOPES[$scope],
            'hint'  => ($cutoff === null ? 'All of today (patients already seen stay)' : de_time($cutoff) . ' onward') . ' · ' . $n . ($n === 1 ? ' patient' : ' patients'),
            'count' => $n,
        ];
    }
    return $out;
}

/** Reads the posted choices (JSON {appointment_id: choice}). */
function de_read_choices(string $json): array
{
    $raw = json_decode($json, true);
    $out = [];
    if (is_array($raw)) {
        foreach ($raw as $k => $v) {
            if (ctype_digit((string) $k) && is_string($v) && preg_match('/^(h:\d+|res|can)$/', $v)) {
                $out[(int) $k] = $v;
            }
        }
    }
    return $out;
}

/**
 * Confirm. $actor = ['id' => int, 'role' => 'doctor'|'admin'|'staff'].
 * Returns ['ok' => bool, 'error' => string] or the saved plan + report_id.
 */
function de_apply(mysqli $conn, array $actor, array $doc, string $scope, string $reasonKey, string $reasonText, array $choices): array
{
    if (!isset(DE_SCOPES[$scope])) {
        return ['ok' => false, 'error' => 'Please choose which part of today.'];
    }
    if (!isset(DE_REASONS[$reasonKey])) {
        return ['ok' => false, 'error' => 'Please choose a reason.'];
    }
    $reasonText = mb_substr(trim($reasonText), 0, 255);
    if ($reasonKey === 'other' && $reasonText === '') {
        return ['ok' => false, 'error' => 'Please type the reason.'];
    }
    $why = de_cannot_report($conn, $doc, date('Y-m-d'));
    if ($why !== null) {
        return ['ok' => false, 'error' => $why];
    }

    $date = date('Y-m-d');
    $docId = (int) $doc['user_id'];
    $conn->begin_transaction();
    try {
        // Lock today's rows of this department's doctors, so the limits and
        // free times checked below can't change before commit.
        $stmt = $conn->prepare(
            "SELECT a.appointment_id FROM appointments a JOIN users u ON u.user_id = a.doctor_id
             WHERE u.department_id = ? AND a.slot_start >= ? AND a.slot_start < DATE_ADD(?, INTERVAL 1 DAY)
             FOR UPDATE"
        );
        $dept = (int) $doc['department_id'];
        $stmt->bind_param('iss', $dept, $date, $date);
        $stmt->execute();
        $stmt->get_result()->fetch_all();
        $stmt->close();

        $plan = de_plan($conn, $doc, $scope, $choices);
        if (!$plan['ok']) {
            $conn->rollback();
            return ['ok' => false, 'error' => implode(' ', $plan['errors']), 'plan' => $plan];
        }

        $role = $actor['role'];
        $stmt = $conn->prepare(
            "INSERT INTO doctor_emergency_reports (doctor_id, report_date, scope, leave_from, reason_key, reason_text, reported_by, reported_by_role)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $text = $reasonText === '' ? null : $reasonText;
        $stmt->bind_param('isssssis', $docId, $date, $scope, $plan['leave_from'], $reasonKey, $text, $actor['id'], $role);
        $stmt->execute();
        $reportId = (int) $conn->insert_id;
        $stmt->close();

        // The leave: no new bookings for the rest of today. The reason stays
        // in the report (admin only); the override just says Emergency leave.
        $stmt = $conn->prepare(
            "INSERT INTO doctor_schedule_overrides (doctor_id, override_date, status, start_time, end_time, reason, notes, created_by)
             VALUES (?, ?, 'emergency_leave', ?, NULL, NULL, NULL, ?)
             ON DUPLICATE KEY UPDATE status = 'emergency_leave', start_time = VALUES(start_time), end_time = NULL,
                reason = NULL, notes = NULL, created_by = VALUES(created_by)"
        );
        $stmt->bind_param('issi', $docId, $date, $plan['leave_from'], $actor['id']);
        $stmt->execute();
        $stmt->close();

        $move = $conn->prepare(
            "UPDATE appointments SET doctor_id = ?, slot_start = ?, slot_end = ?
             WHERE appointment_id = ? AND doctor_id = ? AND status IN ('pending', 'confirmed')"
        );
        $log = $conn->prepare(
            "INSERT INTO appointment_handovers (appointment_id, report_id, original_doctor_id, new_doctor_id, old_slot_start, new_slot_start, was_checked_in, handed_over_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $cancel = $conn->prepare(
            "UPDATE appointments SET status = 'cancelled', cancellation_reason = ?
             WHERE appointment_id = ? AND doctor_id = ? AND status IN ('pending', 'confirmed')"
        );
        $subNames = [];
        foreach ($plan['subs'] as $s) {
            $subNames[$s['id']] = $s['short'];
        }
        $reasonOut = DE_PATIENT_REASON;
        foreach ($plan['rows'] as $r) {
            $id = $r['id'];
            if ($r['action'] === 'hand') {
                $newStart = $date . ' ' . $r['new_time'];
                $len = strtotime($r['slot_end']) - strtotime($r['slot_start']);
                $newEnd = date('Y-m-d H:i:s', strtotime($newStart) + max(60, $len));
                $move->bind_param('issii', $r['sub_id'], $newStart, $newEnd, $id, $docId);
                $move->execute();
                if ($move->affected_rows !== 1) {
                    throw new RuntimeException('changed');
                }
                $was = $r['arrived'] ? 1 : 0;
                $log->bind_param('iiiissii', $id, $reportId, $docId, $r['sub_id'], $r['slot_start'], $newStart, $was, $actor['id']);
                $log->execute();
                $detail = "Appointment {$r['ref']} ({$r['time']}) handed over to {$subNames[$r['sub_id']]}" . ($r['same_time'] ? ' at the same time' : ' at ' . $r['new_label']) . ($r['arrived'] ? '; patient had arrived' : '');
                write_audit_log($conn, $actor['id'], $role, 'emergency_handover', 'appointments', $detail, $r['patient_id']);
            } elseif ($r['action'] === 'can') {
                $cancel->bind_param('sii', $reasonOut, $id, $docId);
                $cancel->execute();
                if ($cancel->affected_rows !== 1) {
                    throw new RuntimeException('changed');
                }
                write_audit_log($conn, $actor['id'], $role, 'emergency_cancel', 'appointments', "Appointment {$r['ref']} ({$r['time']}) cancelled: doctor emergency", $r['patient_id']);
            } else {
                write_audit_log($conn, $actor['id'], $role, 'emergency_reschedule', 'appointments', "Appointment {$r['ref']} ({$r['time']}) left for rescheduling (Needs Follow-Up): doctor emergency", $r['patient_id']);
            }
        }
        $move->close();
        $log->close();
        $cancel->close();

        $c = $plan['counts'];
        write_audit_log(
            $conn,
            $actor['id'],
            $role,
            'emergency_reported',
            'schedule',
            de_name($doc) . " ({$doc['department_name']}), {$date}, " . DE_SCOPES[$scope] . ' (' . $plan['scope_label'] . '). Reason: ' . DE_REASONS[$reasonKey] . ($text ? ' - ' . $text : '')
                . ". Handed over {$c['hand']}, rescheduled {$c['res']}, cancelled {$c['can']}. Report #{$reportId}."
        );
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        if (!($e instanceof RuntimeException) && !($e instanceof mysqli_sql_exception)) {
            error_log('doctor_emergency: ' . $e->getMessage());
        }
        return ['ok' => false, 'error' => 'Something changed while saving (a time was just taken or an appointment changed). Nothing was saved. Please check the list again.'];
    }

    duty_calendar_cache_reset();
    de_notify($conn, $actor, $doc, $plan);
    return ['ok' => true, 'report_id' => $reportId, 'plan' => $plan];
}

/** "Juan's appointment" (first word of the first name). */
function de_first(string $first): string
{
    $f = trim(preg_replace('/\s.*/', '', trim($first)));
    return $f === '' ? 'Your' : $f;
}

/** The hand-over text (SMS / email / portal), kept within 2 SMS. */
function de_handover_text(array $plan, array $row, array $sub): string
{
    $a = $plan['doctor']['short'];
    $dateL = date('M j', strtotime($plan['date']));
    $at = $row['same_time'] ? 'at the same time' : 'at ' . $row['new_label'];
    $build = fn(string $first) => "{$a} can't see patients today due to an emergency. {$first}'s appointment today, {$dateL} {$row['time']}, will be with {$sub['short']} ({$plan['doctor']['department']}) {$at}. To keep {$a} instead, choose Reschedule in your GabayMed account.";
    $msg = $build(de_first($row['first_name']));
    if (mb_strlen($msg) > DE_SMS_MAX) {
        $msg = $build('Your');
        $msg = str_replace("Your's appointment", 'Your appointment', $msg);
    }
    return mb_substr($msg, 0, DE_SMS_MAX);
}

/** One patient message: portal + SMS when SMS is on, otherwise email. */
function de_tell_patient(mysqli $conn, array $actor, array $row, string $message, string $subject): void
{
    $portal = mb_strlen($message) > 255 ? mb_substr($message, 0, 252) . '...' : $message;
    create_notification($conn, $row['patient_id'], $portal, 'dashboard.php', 'warning');
    try {
        if (otp_channel($conn) === 'sms') {
            if ($row['phone'] !== '') {
                sms_send($conn, $row['phone'], $message, 'doctor_emergency', $row['patient_id'], $actor['id']);
            }
        } elseif ($row['email'] !== '') {
            $html = '<p>' . htmlspecialchars($message) . '</p><p>Open your GabayMed account to see your appointment.</p>';
            send_email($row['email'], $row['patient'], $subject, $html);
        }
    } catch (Throwable $e) {
        error_log('doctor_emergency: could not message patient ' . $row['patient_id'] . ': ' . $e->getMessage());
    }
}

/** After commit: substitutes, front desk, the doctor (when someone else reported), patients. */
function de_notify(mysqli $conn, array $actor, array $doc, array $plan): void
{
    $a = $plan['doctor']['short'];
    $subs = [];
    foreach ($plan['subs'] as $s) {
        $subs[$s['id']] = $s;
    }
    $perSub = [];
    foreach ($plan['rows'] as $r) {
        if ($r['action'] === 'hand') {
            $perSub[$r['sub_id']][] = $r;
        }
    }
    foreach ($perSub as $sid => $rows) {
        $n = count($rows);
        create_notification(
            $conn,
            $sid,
            "{$a} had an emergency. {$n} " . ($n === 1 ? 'patient was' : 'patients were') . " handed over to you today (marked Covering for {$a}). See Today's Patients.",
            'todays-queue.php',
            'warning'
        );
    }

    // Front desk: one summary, arrived patients flagged.
    $c = $plan['counts'];
    $parts = [];
    foreach ($perSub as $sid => $rows) {
        $parts[] = count($rows) . ' to ' . $subs[$sid]['short'];
    }
    $arrived = [];
    foreach ($plan['rows'] as $r) {
        if ($r['arrived']) {
            $arrived[] = $r['patient'] . ($r['action'] === 'hand' ? ' → ' . $subs[$r['sub_id']]['short'] : ($r['action'] === 'can' ? ' (cancelled - tell them)' : ' (rescheduled - tell them)'));
        }
    }
    $msg = "{$a} emergency today ({$plan['scope_label']}): " . ($parts ? 'handed over ' . implode(', ', $parts) . '; ' : '')
        . "{$c['res']} to reschedule, {$c['can']} cancelled." . ($arrived ? ' ARRIVED: ' . implode('; ', $arrived) . '.' : '');
    if (mb_strlen($msg) > 255) {
        $msg = mb_substr($msg, 0, 252) . '...';
    }
    $stmt = $conn->prepare("SELECT user_id FROM users WHERE role = 'staff' AND staff_type = 'front_desk' AND is_active = 1 AND archived_at IS NULL");
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $u) {
        create_notification($conn, (int) $u['user_id'], $msg, 'schedule-conflicts.php', 'warning');
    }
    $stmt->close();

    if ((int) $actor['id'] !== (int) $doc['user_id']) {
        create_notification(
            $conn,
            (int) $doc['user_id'],
            ($actor['role'] === 'admin' ? 'Admin' : 'The front desk') . " reported an emergency for you today ({$plan['scope_label']}). Your patients were handed over, rescheduled or cancelled; see My Schedule.",
            'my-schedule.php',
            'warning'
        );
    }

    foreach ($plan['rows'] as $r) {
        $when = date('M j, Y \a\t g:i A', strtotime($r['slot_start']));
        if ($r['action'] === 'hand') {
            de_tell_patient($conn, $actor, $r, de_handover_text($plan, $r, $subs[$r['sub_id']]), 'Your appointment today changed');
        } elseif ($r['action'] === 'can') {
            de_tell_patient($conn, $actor, $r, "Your appointment with {$a} on {$when} was cancelled. Reason: " . DE_PATIENT_REASON . '. Please book a new appointment.', 'Your appointment was cancelled');
        } else {
            de_tell_patient($conn, $actor, $r, "{$a} is not available for your appointment on {$when} (doctor emergency). Please don't come in at that time - you will be sent your new schedule soon.", 'Your appointment will be rescheduled');
        }
    }
}

/**
 * The original doctor of each appointment that is currently with the doctor
 * it was handed to: [appointment_id => ['name' => 'Dr. Arago', 'full' => ..]].
 */
function de_covering_for(mysqli $conn, array $appointmentIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $appointmentIds))));
    if (!$ids || !de_ready($conn)) {
        return [];
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $conn->prepare(
        "SELECT h.appointment_id, u.first_name, u.last_name
         FROM appointment_handovers h
         JOIN appointments a ON a.appointment_id = h.appointment_id AND a.doctor_id = h.new_doctor_id
         JOIN users u ON u.user_id = h.original_doctor_id
         WHERE h.appointment_id IN ($in)
         ORDER BY h.handover_id"
    );
    $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
    $stmt->execute();
    $out = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $out[(int) $r['appointment_id']] = ['name' => de_short($r), 'full' => de_name($r)];
    }
    $stmt->close();
    return $out;
}

/** "Covering for Dr. Arago" pill (HTML), or '' . */
function de_covering_pill(?array $cover): string
{
    return $cover ? '<span class="de-cover">Covering for ' . htmlspecialchars($cover['name']) . '</span>' : '';
}

// ---------------------------------------------------------------------------
// Patient portal: "Your appointment changed"
// ---------------------------------------------------------------------------

/** The patient's (or a family member's) handed-over appointment still waiting for their answer. */
function de_pending_changes(mysqli $conn, array $patientIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $patientIds))));
    if (!$ids || !de_ready($conn)) {
        return [];
    }
    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $conn->prepare(
        "SELECT h.handover_id, h.appointment_id, h.old_slot_start, h.new_slot_start, h.original_doctor_id, h.new_doctor_id,
                a.slot_start, a.checked_in_at, a.patient_id, p.first_name AS p_first, p.last_name AS p_last,
                o.first_name AS o_first, o.last_name AS o_last, n.first_name AS n_first, n.last_name AS n_last,
                d.department_name
         FROM appointment_handovers h
         JOIN appointments a ON a.appointment_id = h.appointment_id AND a.doctor_id = h.new_doctor_id
         JOIN users p ON p.user_id = a.patient_id
         JOIN users o ON o.user_id = h.original_doctor_id
         JOIN users n ON n.user_id = h.new_doctor_id
         JOIN departments d ON d.department_id = a.department_id
         WHERE a.patient_id IN ($in) AND h.patient_choice IS NULL
           AND a.status IN ('pending', 'confirmed') AND a.slot_start >= CURDATE()
         ORDER BY a.slot_start"
    );
    $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** Load one hand-over the patient may answer (null if not theirs / already answered). */
function de_patient_handover(mysqli $conn, array $patientIds, int $handoverId): ?array
{
    foreach (de_pending_changes($conn, $patientIds) as $r) {
        if ((int) $r['handover_id'] === $handoverId) {
            return $r;
        }
    }
    return null;
}

/** Dr. A's open times on their next duty dates (from tomorrow). */
function de_original_slots(mysqli $conn, int $doctorId, int $maxDays = 4): array
{
    $dept = get_doctor_department_id($conn, $doctorId);
    $duration = $dept !== null ? get_department_duration_minutes($conn, $dept) : 30;
    $from = date('Y-m-d', strtotime('+1 day'));
    $to = date('Y-m-d', strtotime($from . ' +' . DE_RESCHEDULE_DAYS . ' days'));
    $stmt = $conn->prepare(
        "SELECT slot_start FROM appointments
         WHERE doctor_id = ? AND status IN ('pending', 'confirmed', 'completed') AND slot_start >= ? AND slot_start < ?"
    );
    $stmt->bind_param('iss', $doctorId, $from, $to);
    $stmt->execute();
    $taken = [];
    $perDay = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $taken[$r['slot_start']] = true;
        $perDay[substr($r['slot_start'], 0, 10)] = ($perDay[substr($r['slot_start'], 0, 10)] ?? 0) + 1;
    }
    $stmt->close();
    $out = [];
    for ($d = $from; $d < $to && count($out) < $maxDays; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
        if (date('N', strtotime($d)) == 7) {
            continue;
        }
        $s = resolve_effective_schedule($conn, $doctorId, $d);
        if (!$s['on_duty'] || !$s['start'] || !$s['end']) {
            continue;
        }
        if ($s['max_patients'] && ($perDay[$d] ?? 0) >= (int) $s['max_patients']) {
            continue;
        }
        $slots = [];
        foreach (de_day_slots($duration, $s['start'], $s['end']) as $t) {
            if (!isset($taken["$d $t"])) {
                $slots[] = ['value' => "$d $t", 'label' => de_time($t)];
            }
        }
        if ($slots) {
            $out[] = ['date' => $d, 'label' => date('l, M j', strtotime($d)), 'slots' => $slots];
        }
    }
    return $out;
}

/** "Keep with Dr. B". */
function de_patient_keep(mysqli $conn, int $actorId, array $patientIds, int $handoverId): ?string
{
    $h = de_patient_handover($conn, $patientIds, $handoverId);
    if (!$h) {
        return 'This change was already answered or is no longer open.';
    }
    $stmt = $conn->prepare("UPDATE appointment_handovers SET patient_choice = 'keep', patient_choice_at = NOW() WHERE handover_id = ? AND patient_choice IS NULL");
    $stmt->bind_param('i', $handoverId);
    $stmt->execute();
    $stmt->close();
    write_audit_log($conn, $actorId, 'patient', 'handover_kept', 'appointments', 'Kept the appointment with Dr. ' . $h['n_last'] . ' (covering for Dr. ' . $h['o_last'] . ')', (int) $h['patient_id']);
    return null;
}

/** "Reschedule with Dr. A": back to the original doctor at a time they chose. */
function de_patient_reschedule(mysqli $conn, int $actorId, array $patientIds, int $handoverId, string $slot): ?string
{
    $h = de_patient_handover($conn, $patientIds, $handoverId);
    if (!$h) {
        return 'This change was already answered or is no longer open.';
    }
    if ($h['checked_in_at'] !== null) {
        return "You're already checked in for today. Please ask the front desk.";
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $slot) || substr($slot, 0, 10) <= date('Y-m-d')) {
        return 'Please choose one of the times shown.';
    }
    $orig = (int) $h['original_doctor_id'];
    $conn->begin_transaction();
    try {
        $err = validate_candidate_slot($conn, $orig, $slot);
        if ($err !== null) {
            $conn->rollback();
            return $err;
        }
        $dept = get_doctor_department_id($conn, $orig);
        $len = ($dept !== null ? get_department_duration_minutes($conn, $dept) : 30) * 60;
        $end = date('Y-m-d H:i:s', strtotime($slot) + $len);
        $stmt = $conn->prepare(
            "UPDATE appointments SET doctor_id = ?, slot_start = ?, slot_end = ?, reminder_sent_at = NULL
             WHERE appointment_id = ? AND doctor_id = ? AND status IN ('pending', 'confirmed') AND checked_in_at IS NULL"
        );
        $aid = (int) $h['appointment_id'];
        $new = (int) $h['new_doctor_id'];
        $stmt->bind_param('issii', $orig, $slot, $end, $aid, $new);
        $stmt->execute();
        $ok = $stmt->affected_rows === 1;
        $stmt->close();
        if (!$ok) {
            $conn->rollback();
            return 'This appointment changed in the meantime. Please refresh.';
        }
        $stmt = $conn->prepare("UPDATE appointment_handovers SET patient_choice = 'reschedule', patient_choice_at = NOW() WHERE handover_id = ?");
        $stmt->bind_param('i', $handoverId);
        $stmt->execute();
        $stmt->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        return 'That time was just taken. Please choose another.';
    }
    $when = date('M j, Y \a\t g:i A', strtotime($slot));
    $pname = trim($h['p_first'] . ' ' . $h['p_last']);
    write_audit_log($conn, $actorId, 'patient', 'handover_rescheduled', 'appointments', "Rescheduled with Dr. {$h['o_last']} to {$when} instead of Dr. {$h['n_last']} today", (int) $h['patient_id']);
    create_notification($conn, $new, "{$pname} chose to reschedule with Dr. {$h['o_last']} instead of seeing you today.", 'todays-queue.php');
    create_notification($conn, $orig, "{$pname} rescheduled with you to {$when} (after your emergency).", 'my-schedule.php');
    create_notification($conn, (int) $h['patient_id'], "Your appointment is now with Dr. {$h['o_last']} on {$when}.", 'dashboard.php', 'success');
    return null;
}

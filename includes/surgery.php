<?php
// includes/surgery.php
// Surgery scheduling from a confinement (2026-09-23, migrations/038).
//
// The attending doctor books a surgery directly with a surgeon from the
// confinement record (doctor/surgery-schedule-process.php); the surgeon
// works it from their Surgery Schedule page (doctor/surgery-schedule.php,
// doctor/surgery-actions.php). Every rule lives here so the two sides
// can't disagree.
//
// SURGEON = an active doctor in the department named "Surgery". The
// department itself is inactive (closed to OPD booking - see 038), which
// is fine: this only uses it to know who the surgeons are.
//
// BOOKING RULES (all checked server-side, inside one transaction):
//   - the confinement is ongoing and belongs to the booking doctor
//   - the chosen doctor really is a surgeon
//   - the start is in the future, and start..end falls inside the
//     surgeon's effective hours that day (weekly schedule + any override
//     such as leave or a half day - includes/schedule_resolver.php, the
//     same resolver OPD booking uses)
//   - it doesn't overlap the surgeon's other scheduled surgeries, the
//     surgeon's pending/confirmed OPD appointments, or another scheduled
//     surgery for the same patient
//   - two doctors booking the same slot at the same moment can't both
//     win: the surgeon's users row is locked (SELECT ... FOR UPDATE)
//     for the length of the check-and-insert.

require_once __DIR__ . '/schedule_resolver.php';

const SURGERY_DEPARTMENT_NAME = 'Surgery';
const SURGERY_DURATION_OPTIONS = [30, 60, 90, 120, 180, 240, 300, 360];

/**
 * Active surgeons, for the booking form's dropdown.
 *
 * @return array<int, array{user_id:int, name:string}>
 */
function get_surgeons(mysqli $conn): array
{
    $stmt = $conn->prepare(
        "SELECT u.user_id, u.first_name, u.last_name
         FROM users u
         JOIN departments d ON d.department_id = u.department_id
         WHERE u.role = 'doctor' AND u.is_active = 1 AND u.archived_at IS NULL
           AND d.department_name = ?
         ORDER BY u.last_name, u.first_name"
    );
    $name = SURGERY_DEPARTMENT_NAME;
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $res = $stmt->get_result();
    $out = [];
    while ($r = $res->fetch_assoc()) {
        $out[] = ['user_id' => (int) $r['user_id'], 'name' => 'Dr. ' . trim($r['first_name'] . ' ' . $r['last_name'])];
    }
    $stmt->close();
    return $out;
}

function is_surgeon(mysqli $conn, int $userId): bool
{
    foreach (get_surgeons($conn) as $s) {
        if ($s['user_id'] === $userId) {
            return true;
        }
    }
    return false;
}

/**
 * Validates and books one surgery. Returns ['surgery_id' => int] on
 * success or ['error' => string] with a message fit to show the doctor.
 * Opens and commits its own transaction.
 */
function book_surgery(
    mysqli $conn,
    int $requestingDoctorId,
    int $confinementId,
    int $surgeonId,
    string $procedureName,
    string $dateStr,
    string $timeStr,
    int $durationMinutes,
    string $notes
): array {
    $procedureName = trim($procedureName);
    $notes = trim($notes);

    if ($procedureName === '' || mb_strlen($procedureName) > 150) {
        return ['error' => 'Please enter the procedure (up to 150 characters).'];
    }
    if (!in_array($durationMinutes, SURGERY_DURATION_OPTIONS, true)) {
        return ['error' => 'Please choose a valid duration.'];
    }
    $start = DateTime::createFromFormat('!Y-m-d H:i', $dateStr . ' ' . $timeStr);
    if (!$start || $start->format('Y-m-d H:i') !== $dateStr . ' ' . $timeStr) {
        return ['error' => 'Please enter a valid date and start time.'];
    }
    if ($start <= new DateTime()) {
        return ['error' => 'A surgery can only be scheduled for a future date and time.'];
    }
    $end = (clone $start)->modify("+{$durationMinutes} minutes");
    if ($end->format('Y-m-d') !== $start->format('Y-m-d')) {
        return ['error' => 'The surgery must start and end on the same day.'];
    }
    if (!is_surgeon($conn, $surgeonId)) {
        return ['error' => 'Please choose a surgeon from the list.'];
    }

    $startSql = $start->format('Y-m-d H:i:s');
    $endSql = $end->format('Y-m-d H:i:s');

    $conn->begin_transaction();
    try {
        // Serialises bookings for this surgeon: a second booking for the
        // same surgeon waits here until the first commits, then sees it.
        $lock = $conn->prepare("SELECT user_id FROM users WHERE user_id = ? FOR UPDATE");
        $lock->bind_param('i', $surgeonId);
        $lock->execute();
        $lock->close();

        // Ongoing confinement of this doctor's (same rule as every other
        // confinement action).
        $stmt = $conn->prepare(
            "SELECT patient_id FROM confinements
             WHERE confinement_id = ? AND attending_doctor_id = ? AND discharge_date IS NULL
             LIMIT 1"
        );
        $stmt->bind_param('ii', $confinementId, $requestingDoctorId);
        $stmt->execute();
        $confinement = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$confinement) {
            $conn->rollback();
            return ['error' => 'This confinement record is not available to update (it may already be discharged).'];
        }
        $patientId = (int) $confinement['patient_id'];

        // Surgeon's effective hours that day (weekly schedule + override).
        $duty = resolve_effective_schedule($conn, $surgeonId, $start->format('Y-m-d'));
        if (!$duty['on_duty'] || $duty['start'] === null || $duty['end'] === null) {
            $conn->rollback();
            $why = $duty['calendar_status'] === 'leave' ? 'is on leave' : 'is not on duty';
            return ['error' => "The surgeon {$why} on " . $start->format('M j, Y') . ". Please choose another date."];
        }
        $dutyStart = new DateTime($start->format('Y-m-d') . ' ' . $duty['start']);
        $dutyEnd = new DateTime($start->format('Y-m-d') . ' ' . $duty['end']);
        if ($start < $dutyStart || $end > $dutyEnd) {
            $conn->rollback();
            return ['error' => 'The surgery must fit within the surgeon\'s hours that day ('
                . $dutyStart->format('g:i A') . ' - ' . $dutyEnd->format('g:i A') . ').'];
        }

        // Overlaps: [start, end) against [other_start, other_end).
        $stmt = $conn->prepare(
            "SELECT procedure_name, scheduled_start FROM surgery_schedules
             WHERE surgeon_id = ? AND status = 'scheduled'
               AND scheduled_start < ?
               AND DATE_ADD(scheduled_start, INTERVAL duration_minutes MINUTE) > ?
             LIMIT 1"
        );
        $stmt->bind_param('iss', $surgeonId, $endSql, $startSql);
        $stmt->execute();
        $clash = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($clash) {
            $conn->rollback();
            return ['error' => 'The surgeon already has a surgery at that time (' . $clash['procedure_name'] . ', '
                . date('g:i A', strtotime($clash['scheduled_start'])) . '). Please choose another time.'];
        }

        $stmt = $conn->prepare(
            "SELECT slot_start FROM appointments
             WHERE doctor_id = ? AND status IN ('pending', 'confirmed')
               AND slot_start < ? AND slot_end > ?
             LIMIT 1"
        );
        $stmt->bind_param('iss', $surgeonId, $endSql, $startSql);
        $stmt->execute();
        $apptClash = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($apptClash) {
            $conn->rollback();
            return ['error' => 'The surgeon has an OPD appointment at ' . date('g:i A', strtotime($apptClash['slot_start']))
                . ' that day. Please choose another time.'];
        }

        $stmt = $conn->prepare(
            "SELECT scheduled_start FROM surgery_schedules
             WHERE patient_id = ? AND status = 'scheduled'
               AND scheduled_start < ?
               AND DATE_ADD(scheduled_start, INTERVAL duration_minutes MINUTE) > ?
             LIMIT 1"
        );
        $stmt->bind_param('iss', $patientId, $endSql, $startSql);
        $stmt->execute();
        $patientClash = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($patientClash) {
            $conn->rollback();
            return ['error' => 'This patient already has a surgery scheduled at that time.'];
        }

        $notesValue = $notes === '' ? null : $notes;
        $stmt = $conn->prepare(
            "INSERT INTO surgery_schedules
                (confinement_id, patient_id, requested_by, surgeon_id, procedure_name, scheduled_start, duration_minutes, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->bind_param('iiiissis', $confinementId, $patientId, $requestingDoctorId, $surgeonId, $procedureName, $startSql, $durationMinutes, $notesValue);
        $stmt->execute();
        $surgeryId = (int) $conn->insert_id;
        $stmt->close();

        $conn->commit();
        return ['surgery_id' => $surgeryId];
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('book_surgery failed for confinement ' . $confinementId . ': ' . $e->getMessage());
        return ['error' => 'Something went wrong while scheduling the surgery. Please try again.'];
    }
}

/**
 * One surgery with the names every screen/notification needs.
 */
function get_surgery(mysqli $conn, int $surgeryId): ?array
{
    $stmt = $conn->prepare(
        "SELECT s.*,
                CONCAT(p.first_name, ' ', p.last_name) AS patient_name,
                CONCAT('Dr. ', sg.first_name, ' ', sg.last_name) AS surgeon_name,
                CONCAT('Dr. ', rq.first_name, ' ', rq.last_name) AS requested_by_name,
                c.attending_doctor_id, c.discharge_date, c.room_location
         FROM surgery_schedules s
         JOIN users p ON p.user_id = s.patient_id
         JOIN users sg ON sg.user_id = s.surgeon_id
         JOIN users rq ON rq.user_id = s.requested_by
         JOIN confinements c ON c.confinement_id = s.confinement_id
         WHERE s.surgery_id = ? LIMIT 1"
    );
    $stmt->bind_param('i', $surgeryId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/**
 * Who may cancel: the surgeon, the doctor who booked it, or the
 * confinement's current attending doctor. Only the surgeon may complete.
 */
function surgery_can_cancel(array $surgery, int $userId): bool
{
    return in_array($userId, [(int) $surgery['surgeon_id'], (int) $surgery['requested_by'], (int) $surgery['attending_doctor_id']], true);
}

/**
 * @return array{ok:bool, error?:string}
 */
function complete_surgery(mysqli $conn, array $surgery, int $userId): array
{
    if ((int) $surgery['surgeon_id'] !== $userId) {
        return ['ok' => false, 'error' => 'Only the assigned surgeon can mark this surgery completed.'];
    }
    if (strtotime($surgery['scheduled_start']) > time()) {
        return ['ok' => false, 'error' => 'This surgery hasn\'t started yet - it can be marked completed from its scheduled start time.'];
    }
    $stmt = $conn->prepare(
        "UPDATE surgery_schedules SET status = 'completed', completed_by = ?, completed_at = NOW()
         WHERE surgery_id = ? AND status = 'scheduled'"
    );
    $surgeryId = (int) $surgery['surgery_id'];
    $stmt->bind_param('ii', $userId, $surgeryId);
    $stmt->execute();
    $ok = $stmt->affected_rows > 0;
    $stmt->close();
    return $ok ? ['ok' => true] : ['ok' => false, 'error' => 'This surgery is no longer scheduled. Please refresh the page.'];
}

/**
 * @return array{ok:bool, error?:string}
 */
function cancel_surgery(mysqli $conn, array $surgery, int $userId, string $reason): array
{
    $reason = trim($reason);
    if (!surgery_can_cancel($surgery, $userId)) {
        return ['ok' => false, 'error' => 'You can\'t cancel this surgery.'];
    }
    if ($reason === '' || mb_strlen($reason) > 255) {
        return ['ok' => false, 'error' => 'Please give a reason for cancelling (up to 255 characters).'];
    }
    $stmt = $conn->prepare(
        "UPDATE surgery_schedules SET status = 'cancelled', cancelled_by = ?, cancelled_at = NOW(), cancel_reason = ?
         WHERE surgery_id = ? AND status = 'scheduled'"
    );
    $surgeryId = (int) $surgery['surgery_id'];
    $stmt->bind_param('isi', $userId, $reason, $surgeryId);
    $stmt->execute();
    $ok = $stmt->affected_rows > 0;
    $stmt->close();
    return $ok ? ['ok' => true] : ['ok' => false, 'error' => 'This surgery is no longer scheduled. Please refresh the page.'];
}

/** "Sep 25, 2026, 9:00 - 10:30 AM" */
function format_surgery_slot(string $start, int $durationMinutes): string
{
    $s = strtotime($start);
    $e = $s + $durationMinutes * 60;
    return date('M j, Y, g:i', $s) . (date('A', $s) === date('A', $e) ? '' : ' ' . date('A', $s))
        . ' - ' . date('g:i A', $e);
}

/**
 * Surgeons (2026-10-16, panel revisions): a doctor in the Surgery department
 * doesn't see outpatients (patients can't book Surgery), so the outpatient
 * pages - Today's Patients, consultations, follow-ups, confined patients,
 * appointment history, My Reports, Diagnosis Suggestions, Recommended Dosing -
 * aren't part of their portal. Call at the top of those pages: a surgeon who
 * opens one (old link, bookmark) lands on their Surgery Schedule instead.
 */
function redirect_surgeon_to_surgery_schedule(mysqli $conn): void
{
    if (isset($_SESSION['user_id']) && ($_SESSION['role'] ?? '') === 'doctor' && is_surgeon($conn, (int) $_SESSION['user_id'])) {
        header('Location: surgery-schedule.php');
        exit;
    }
}

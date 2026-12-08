<?php
// includes/surgery.php
// Surgery referral + anesthesia clearance (2026-12-08,
// sql/surgery_workflow_2026-12-08.sql). Replaces the 2026-09-23 direct
// booking: every rule lives here so the attending doctor, the surgeon, the
// anesthesiologist and the patient pages can't disagree.
//
// RULE: patients never book Surgery or Anesthesiology, and a surgeon can't
// create a surgery on their own. Every surgery starts as a REQUEST from the
// attending doctor of an ACTIVE confinement.
//
//   requested  attending doctor -> surgeon on duty (request_surgery())
//   scheduled  surgeon accepted: procedure, date, time (accept_surgery());
//              the anesthesiologist on duty that date with the fewest
//              surgeries that day is assigned automatically
//              (pick_anesthesiologist()); none on duty = saved anyway,
//              admin alerted, surgeon can retry the assignment later
//   cleared /  the assigned anesthesiologist's latest evaluation
//   on_hold    (record_anesthesia_evaluation(); every evaluation is kept in
//              anesthesia_evaluations, the newest counts)
//   declined   surgeon declined the request, with a reason
//   completed  surgeon only, only from cleared, from the start time on
//   cancelled  with a reason (attending/requesting doctor at any open
//              stage; the surgeon once it is scheduled)
//
// "On duty" everywhere = resolve_effective_schedule() (the admin's duty
// calendar + the doctor's own leave/overrides) - the same answer OPD
// booking and the duty calendar use.
//
// Race safety: accept / hand-over / evaluate run in a transaction that
// locks the surgery row (and, on accept, the surgeon's users row) and
// guard the status in the UPDATE, so two clicks can't both win.

require_once __DIR__ . '/schedule_resolver.php';
require_once __DIR__ . '/notifications.php';

const SURGERY_DEPARTMENT_NAME = 'Surgery';
const SURGERY_ANES_SHORT_CODE = 'ANES';
const SURGERY_DURATION_OPTIONS = [30, 60, 90, 120, 180, 240, 300, 360];
// Surgeries that hold their time slot (overlap checks, "surgeries that day").
const SURGERY_ACTIVE_STATUSES = ['scheduled', 'cleared', 'on_hold'];
// A surgery that may still be cancelled.
const SURGERY_OPEN_STATUSES = ['requested', 'scheduled', 'cleared', 'on_hold'];
// "No surgeon on duty that date": offer the surgeons on duty in the next N days.
const SURGERY_REQUEST_LOOKAHEAD_DAYS = 7;

const SURGERY_URGENCY_LABELS = ['elective' => 'Elective', 'urgent' => 'Urgent (within 24 h)', 'emergency' => 'Emergency'];

// Staff wording.
const SURGERY_STATUS_LABELS = [
    'requested' => 'Requested',
    'scheduled' => 'Scheduled · to evaluate',
    'cleared'   => 'Cleared for anesthesia',
    'on_hold'   => 'On hold',
    'declined'  => 'Declined',
    'completed' => 'Completed',
    'cancelled' => 'Cancelled',
];
// Patient wording: plain words, no evaluation details.
const SURGERY_PATIENT_STATUS_LABELS = [
    'requested' => 'Requested - waiting for the surgeon',
    'scheduled' => 'Scheduled',
    'cleared'   => 'Ready for surgery',
    'on_hold'   => 'On hold - your doctor will explain',
    'declined'  => 'Not going ahead - your doctor will explain',
    'completed' => 'Done',
    'cancelled' => 'Cancelled',
];

const ANES_ASA_LABELS = [
    'I'   => 'Healthy patient',
    'II'  => 'Mild systemic disease',
    'III' => 'Severe systemic disease',
    'IV'  => 'Severe disease, a constant threat to life',
    'V'   => 'Not expected to survive without the operation',
];
const ANES_MALLAMPATI = ['I', 'II', 'III', 'IV'];
const ANES_PLAN_LABELS = [
    'general'        => 'General',
    'spinal'         => 'Spinal',
    'epidural'       => 'Epidural',
    'regional'       => 'Regional block',
    'local_sedation' => 'Local + sedation',
];

/* ------------------------------------------------------------------ */
/* Who is who                                                          */
/* ------------------------------------------------------------------ */

/** Active doctors of one department, by name or short code. */
function surgery_department_doctors(mysqli $conn, string $where, string $value): array
{
    $stmt = $conn->prepare(
        "SELECT u.user_id, u.first_name, u.last_name, u.short_code
         FROM users u
         JOIN departments d ON d.department_id = u.department_id
         WHERE u.role = 'doctor' AND u.is_active = 1 AND u.archived_at IS NULL
           AND {$where} = ?
         ORDER BY u.last_name, u.first_name"
    );
    $stmt->bind_param('s', $value);
    $stmt->execute();
    $out = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $out[] = [
            'user_id' => (int) $r['user_id'],
            'name' => 'Dr. ' . trim($r['first_name'] . ' ' . $r['last_name']),
            'last' => $r['last_name'],
            'code' => $r['short_code'],
        ];
    }
    $stmt->close();
    return $out;
}

/** @return array<int, array{user_id:int, name:string, last:string, code:?string}> */
function get_surgeons(mysqli $conn): array
{
    static $cache = null;
    return $cache ??= surgery_department_doctors($conn, 'd.department_name', SURGERY_DEPARTMENT_NAME);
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

/** Active doctors of the Anesthesiology (ANES) department. */
function get_anesthesiologists(mysqli $conn): array
{
    static $cache = null;
    return $cache ??= surgery_department_doctors($conn, 'd.short_code', SURGERY_ANES_SHORT_CODE);
}

function is_anesthesiologist_doctor(mysqli $conn, int $userId): bool
{
    foreach (get_anesthesiologists($conn) as $a) {
        if ($a['user_id'] === $userId) {
            return true;
        }
    }
    return false;
}

/** Of $doctors, those on duty on $date (duty calendar + leave). */
function surgery_on_duty(mysqli $conn, array $doctors, string $date): array
{
    return array_values(array_filter($doctors, fn($d) => resolve_effective_schedule($conn, $d['user_id'], $date)['on_duty']));
}

function surgery_valid_date(string $date): bool
{
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    return $d && $d->format('Y-m-d') === $date;
}

/** "Fri, Dec 18" */
function surgery_short_date(string $date): string
{
    return date('D, M j', strtotime($date));
}

/**
 * Surgeons the attending doctor may send a request to for $date:
 *   on_duty: SURG doctors on duty that date
 *   nearby:  when none is, the SURG doctors on duty in the next
 *            SURGERY_REQUEST_LOOKAHEAD_DAYS days, each with their dates
 */
function surgeon_options_for_date(mysqli $conn, string $date): array
{
    $surgeons = get_surgeons($conn);
    $onDuty = surgery_on_duty($conn, $surgeons, $date);
    $nearby = [];
    if (!$onDuty) {
        foreach ($surgeons as $s) {
            $dates = [];
            for ($i = 1; $i <= SURGERY_REQUEST_LOOKAHEAD_DAYS; $i++) {
                $d = date('Y-m-d', strtotime($date . " +{$i} days"));
                if (resolve_effective_schedule($conn, $s['user_id'], $d)['on_duty']) {
                    $dates[] = $d;
                }
            }
            if ($dates) {
                $nearby[] = $s + ['dates' => $dates];
            }
        }
        usort($nearby, fn($a, $b) => strcmp($a['dates'][0], $b['dates'][0]) ?: strcmp($a['last'], $b['last']));
    }
    return ['date' => $date, 'on_duty' => $onDuty, 'nearby' => $nearby];
}

/**
 * The anesthesiologist the system would assign for $date: on duty that
 * date, fewest active surgeries that day (ties: surname). $excludeSurgeryId
 * keeps a surgery from counting against its own re-assignment.
 *
 * @return array{user_id:int, name:string, also:string[]}|null
 */
function pick_anesthesiologist(mysqli $conn, string $date, int $excludeSurgeryId = 0, int $excludeDoctorId = 0): ?array
{
    $onDuty = array_values(array_filter(
        surgery_on_duty($conn, get_anesthesiologists($conn), $date),
        fn($a) => $a['user_id'] !== $excludeDoctorId
    ));
    if (!$onDuty) {
        return null;
    }
    $statuses = "'" . implode("','", SURGERY_ACTIVE_STATUSES) . "'";
    $stmt = $conn->prepare(
        "SELECT COUNT(*) FROM surgery_schedules
         WHERE anesthesiologist_id = ? AND DATE(scheduled_start) = ? AND status IN ({$statuses}) AND surgery_id <> ?"
    );
    foreach ($onDuty as &$a) {
        $stmt->bind_param('isi', $a['user_id'], $date, $excludeSurgeryId);
        $stmt->execute();
        $a['load'] = (int) $stmt->get_result()->fetch_row()[0];
    }
    unset($a);
    $stmt->close();
    usort($onDuty, fn($x, $y) => $x['load'] <=> $y['load'] ?: strcmp($x['last'], $y['last']));
    $first = array_shift($onDuty);
    return ['user_id' => $first['user_id'], 'name' => $first['name'], 'also' => array_column($onDuty, 'name')];
}

/* ------------------------------------------------------------------ */
/* Reading                                                             */
/* ------------------------------------------------------------------ */

/** One surgery with the names every screen/notification needs. */
function get_surgery(mysqli $conn, int $surgeryId): ?array
{
    $stmt = $conn->prepare(
        "SELECT s.*,
                CONCAT(p.first_name, ' ', p.last_name) AS patient_name,
                p.sex AS patient_sex, p.birthdate AS patient_dob,
                CONCAT('Dr. ', sg.first_name, ' ', sg.last_name) AS surgeon_name,
                CONCAT('Dr. ', rq.first_name, ' ', rq.last_name) AS requested_by_name,
                CONCAT('Dr. ', an.first_name, ' ', an.last_name) AS anesthesiologist_name,
                CONCAT('Dr. ', cx.first_name, ' ', cx.last_name) AS cancelled_by_name,
                CONCAT('Dr. ', at.first_name, ' ', at.last_name) AS attending_name,
                c.attending_doctor_id, c.discharge_date, c.room_location, c.date_confined
         FROM surgery_schedules s
         JOIN users p ON p.user_id = s.patient_id
         JOIN users sg ON sg.user_id = s.surgeon_id
         JOIN users rq ON rq.user_id = s.requested_by
         LEFT JOIN users an ON an.user_id = s.anesthesiologist_id
         LEFT JOIN users cx ON cx.user_id = s.cancelled_by
         JOIN confinements c ON c.confinement_id = s.confinement_id
         JOIN users at ON at.user_id = c.attending_doctor_id
         WHERE s.surgery_id = ? LIMIT 1"
    );
    $stmt->bind_param('i', $surgeryId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** The newest evaluation of a surgery (the one that counts), or null. */
function latest_anesthesia_evaluation(mysqli $conn, int $surgeryId): ?array
{
    $stmt = $conn->prepare(
        "SELECT e.*, CONCAT('Dr. ', u.first_name, ' ', u.last_name) AS anesthesiologist_name
         FROM anesthesia_evaluations e JOIN users u ON u.user_id = e.anesthesiologist_id
         WHERE e.surgery_id = ? ORDER BY e.evaluated_at DESC, e.evaluation_id DESC LIMIT 1"
    );
    $stmt->bind_param('i', $surgeryId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** Latest evaluation per surgery id, for lists. @return array<int, array> */
function latest_anesthesia_evaluations(mysqli $conn, array $surgeryIds): array
{
    $ids = array_values(array_unique(array_map('intval', $surgeryIds)));
    if (!$ids) {
        return [];
    }
    $in = implode(',', $ids); // ints only
    $res = $conn->query(
        "SELECT e.*, CONCAT('Dr. ', u.first_name, ' ', u.last_name) AS anesthesiologist_name
         FROM anesthesia_evaluations e JOIN users u ON u.user_id = e.anesthesiologist_id
         WHERE e.surgery_id IN ({$in})
         ORDER BY e.evaluated_at ASC, e.evaluation_id ASC"
    );
    $out = [];
    while ($r = $res->fetch_assoc()) {
        $out[(int) $r['surgery_id']] = $r; // ascending: the last one wins
    }
    return $out;
}

/** Every evaluation of a surgery, newest first. */
function anesthesia_evaluation_history(mysqli $conn, int $surgeryId): array
{
    $stmt = $conn->prepare(
        "SELECT e.*, CONCAT('Dr. ', u.first_name, ' ', u.last_name) AS anesthesiologist_name
         FROM anesthesia_evaluations e JOIN users u ON u.user_id = e.anesthesiologist_id
         WHERE e.surgery_id = ? ORDER BY e.evaluated_at DESC, e.evaluation_id DESC"
    );
    $stmt->bind_param('i', $surgeryId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** Hand-overs of a surgery, oldest first. */
function surgery_handovers(mysqli $conn, int $surgeryId): array
{
    $stmt = $conn->prepare(
        "SELECT h.*, CONCAT('Dr. ', f.first_name, ' ', f.last_name) AS from_name, CONCAT('Dr. ', t.first_name, ' ', t.last_name) AS to_name
         FROM surgery_anesthesia_handovers h
         JOIN users f ON f.user_id = h.from_doctor_id JOIN users t ON t.user_id = h.to_doctor_id
         WHERE h.surgery_id = ? ORDER BY h.created_at, h.handover_id"
    );
    $stmt->bind_param('i', $surgeryId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

/** "Cleared · ASA II · Spinal" / "On hold · BP 182/110" / "To evaluate" */
function anesthesia_evaluation_summary(?array $eval, string $status): string
{
    if (in_array($status, ['requested', 'declined'], true)) {
        return '';
    }
    if (!$eval || $status === 'scheduled') {
        return $status === 'scheduled' ? 'To evaluate' : '';
    }
    if ($eval['result'] === 'on_hold') {
        return 'On hold · ' . $eval['hold_reason'];
    }
    return 'Cleared · ASA ' . $eval['asa_class'] . ($eval['asa_emergency'] ? 'E' : '') . ' · ' . (ANES_PLAN_LABELS[$eval['anesthesia_plan']] ?? $eval['anesthesia_plan']);
}

/** "Dec 18, 2026, 9:00 - 11:00 AM", or "" before a time is set. */
function format_surgery_slot(?string $start, int $durationMinutes): string
{
    if (!$start) {
        return '';
    }
    $s = strtotime($start);
    $e = $s + $durationMinutes * 60;
    return date('M j, Y, g:i', $s) . (date('A', $s) === date('A', $e) ? '' : ' ' . date('A', $s))
        . ' - ' . date('g:i A', $e);
}

/** "1 hr", "90 min", "2.5 hr" */
function format_surgery_duration(int $minutes): string
{
    if ($minutes < 60) {
        return $minutes . ' min';
    }
    $h = $minutes / 60;
    return rtrim(rtrim(number_format($h, 1), '0'), '.') . ' hr' . ($h > 1 ? 's' : '');
}

/** The procedure, or the request's reason while no procedure is set. */
function surgery_title(array $s): string
{
    return trim((string) ($s['procedure_name'] ?? '')) !== '' ? $s['procedure_name'] : 'Surgery request: ' . ($s['reason_diagnosis'] ?? '');
}

/** Short reference used in notifications: "Appendectomy for Karl Gunio". */
function surgery_ref(array $s): string
{
    $what = trim((string) ($s['procedure_name'] ?? '')) !== '' ? $s['procedure_name'] : 'surgery request (' . ($s['reason_diagnosis'] ?? '') . ')';
    return $what . ' for ' . $s['patient_name'];
}

/* ------------------------------------------------------------------ */
/* Access                                                              */
/* ------------------------------------------------------------------ */

/** Anyone involved in the surgery may see it. */
function surgery_is_involved(array $s, int $userId): bool
{
    return in_array($userId, [
        (int) $s['surgeon_id'],
        (int) $s['requested_by'],
        (int) $s['attending_doctor_id'],
        (int) ($s['anesthesiologist_id'] ?? 0),
    ], true);
}

/**
 * Who may cancel what: the attending / requesting doctor at any open stage
 * (withdrawing a request included); the surgeon once it is scheduled.
 */
function surgery_can_cancel(array $s, int $userId): bool
{
    if (!in_array($s['status'], SURGERY_OPEN_STATUSES, true)) {
        return false;
    }
    if (in_array($userId, [(int) $s['requested_by'], (int) $s['attending_doctor_id']], true)) {
        return true;
    }
    return $userId === (int) $s['surgeon_id'] && $s['status'] !== 'requested';
}

/** Only the assigned surgeon, only once cleared, from the start time on. */
function surgery_can_complete(array $s, int $userId): bool
{
    return $userId === (int) $s['surgeon_id'] && $s['status'] === 'cleared'
        && $s['scheduled_start'] !== null && strtotime($s['scheduled_start']) <= time();
}

/** Only the assigned anesthesiologist, while the surgery is still ahead. */
function surgery_can_evaluate(array $s, int $userId): bool
{
    return (int) ($s['anesthesiologist_id'] ?? 0) === $userId
        && in_array($s['status'], SURGERY_ACTIVE_STATUSES, true);
}

/** Notification text is VARCHAR(255). */
function surgery_notify(mysqli $conn, int $recipientId, string $message, ?string $link, string $type = 'info'): void
{
    if ($recipientId <= 0) {
        return;
    }
    if (mb_strlen($message) > 255) {
        $message = mb_substr($message, 0, 252) . '...';
    }
    create_notification($conn, $recipientId, $message, $link, $type);
}

/* ------------------------------------------------------------------ */
/* 1. Request (attending doctor)                                       */
/* ------------------------------------------------------------------ */

/**
 * The attending doctor of an active confinement sends a surgery request to
 * a surgeon on duty on the suggested date - or, when none is, to one on
 * duty within the next SURGERY_REQUEST_LOOKAHEAD_DAYS days.
 *
 * @return array{surgery_id:int}|array{error:string}
 */
function request_surgery(
    mysqli $conn,
    int $attendingId,
    int $confinementId,
    int $surgeonId,
    string $reason,
    string $urgency,
    string $suggestedDate,
    string $notes
): array {
    $reason = trim($reason);
    $notes = trim($notes);
    if ($reason === '' || mb_strlen($reason) > 255) {
        return ['error' => 'Please enter the reason for surgery / diagnosis (up to 255 characters).'];
    }
    if (!isset(SURGERY_URGENCY_LABELS[$urgency])) {
        return ['error' => 'Please choose the urgency.'];
    }
    if (!surgery_valid_date($suggestedDate) || $suggestedDate < date('Y-m-d')) {
        return ['error' => 'Please choose a suggested date from today on.'];
    }
    if (mb_strlen($notes) > 2000) {
        return ['error' => 'Notes can be up to 2000 characters.'];
    }

    $stmt = $conn->prepare(
        "SELECT patient_id FROM confinements
         WHERE confinement_id = ? AND attending_doctor_id = ? AND discharge_date IS NULL LIMIT 1"
    );
    $stmt->bind_param('ii', $confinementId, $attendingId);
    $stmt->execute();
    $conf = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$conf) {
        return ['error' => 'Only the attending doctor of an active confinement can request surgery.'];
    }

    // The surgeon must be one the form offered for that date.
    $opts = surgeon_options_for_date($conn, $suggestedDate);
    $allowed = array_column($opts['on_duty'] ?: $opts['nearby'], 'user_id');
    if (!in_array($surgeonId, $allowed, true)) {
        return ['error' => 'Please choose a surgeon on duty on the suggested date (or one of the surgeons on duty soon after it).'];
    }

    $patientId = (int) $conf['patient_id'];
    $notesValue = $notes === '' ? null : $notes;
    $stmt = $conn->prepare(
        "INSERT INTO surgery_schedules
            (confinement_id, patient_id, requested_by, surgeon_id, reason_diagnosis, urgency, suggested_date, notes, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'requested')"
    );
    $stmt->bind_param('iiiissss', $confinementId, $patientId, $attendingId, $surgeonId, $reason, $urgency, $suggestedDate, $notesValue);
    $stmt->execute();
    $id = (int) $conn->insert_id;
    $stmt->close();
    return ['surgery_id' => $id];
}

/* ------------------------------------------------------------------ */
/* 2. Accept / decline (surgeon)                                       */
/* ------------------------------------------------------------------ */

/**
 * Checks an accept form without saving. Used for the "Anesthesia request
 * will go to Dr. ..." preview and again by accept_surgery().
 *
 * @return array{ok:bool, error?:string, warnings:string[], anes:?array, start?:string, end?:string}
 */
function check_surgery_accept(mysqli $conn, array $s, string $dateStr, string $timeStr, int $duration, string $procedure = 'x'): array
{
    $out = ['ok' => false, 'warnings' => [], 'anes' => null];
    $procedure = trim($procedure);
    if ($procedure === '' || mb_strlen($procedure) > 150) {
        return $out + ['error' => 'Please enter the procedure (up to 150 characters).'];
    }
    if (!in_array($duration, SURGERY_DURATION_OPTIONS, true)) {
        return $out + ['error' => 'Please choose a valid duration.'];
    }
    $start = DateTime::createFromFormat('!Y-m-d H:i', $dateStr . ' ' . $timeStr);
    if (!$start || $start->format('Y-m-d H:i') !== $dateStr . ' ' . $timeStr) {
        return $out + ['error' => 'Please enter a valid date and start time.'];
    }
    if ($start <= new DateTime()) {
        return $out + ['error' => 'A surgery can only be scheduled for a future date and time.'];
    }
    $end = (clone $start)->modify("+{$duration} minutes");
    if ($end->format('Y-m-d') !== $start->format('Y-m-d')) {
        return $out + ['error' => 'The surgery must start and end on the same day.'];
    }
    $emergency = $s['urgency'] === 'emergency';
    $surgeonId = (int) $s['surgeon_id'];
    $dayLabel = $start->format('M j, Y');

    // Surgeon on duty that date, within their hours. Emergency: warn only.
    $duty = resolve_effective_schedule($conn, $surgeonId, $dateStr);
    if (!$duty['on_duty'] || !$duty['start'] || !$duty['end']) {
        $msg = 'You are ' . ($duty['calendar_status'] === 'leave' ? 'on leave' : 'not on duty') . " on {$dayLabel}.";
        if (!$emergency) {
            return $out + ['error' => $msg . ' Please choose one of your duty dates.'];
        }
        $out['warnings'][] = $msg . ' Allowed because this is an emergency.';
    } else {
        $dutyStart = new DateTime($dateStr . ' ' . $duty['start']);
        $dutyEnd = new DateTime($dateStr . ' ' . $duty['end']);
        if ($start < $dutyStart || $end > $dutyEnd) {
            $msg = 'The surgery falls outside your hours that day (' . $dutyStart->format('g:i A') . ' - ' . $dutyEnd->format('g:i A') . ').';
            if (!$emergency) {
                return $out + ['error' => $msg . ' Please choose another time.'];
            }
            $out['warnings'][] = $msg . ' Allowed because this is an emergency.';
        }
    }

    $startSql = $start->format('Y-m-d H:i:s');
    $endSql = $end->format('Y-m-d H:i:s');
    $sid = (int) $s['surgery_id'];
    $statuses = "'" . implode("','", SURGERY_ACTIVE_STATUSES) . "'";
    $overlap = "status IN ({$statuses}) AND surgery_id <> ? AND scheduled_start < ?
                AND DATE_ADD(scheduled_start, INTERVAL duration_minutes MINUTE) > ?";

    $stmt = $conn->prepare("SELECT procedure_name, scheduled_start FROM surgery_schedules WHERE surgeon_id = ? AND {$overlap} LIMIT 1");
    $stmt->bind_param('iiss', $surgeonId, $sid, $endSql, $startSql);
    $stmt->execute();
    $clash = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($clash) {
        return $out + ['error' => 'You already have a surgery at that time (' . $clash['procedure_name'] . ', '
            . date('g:i A', strtotime($clash['scheduled_start'])) . '). Please choose another time.'];
    }

    $patientId = (int) $s['patient_id'];
    $stmt = $conn->prepare("SELECT 1 FROM surgery_schedules WHERE patient_id = ? AND {$overlap} LIMIT 1");
    $stmt->bind_param('iiss', $patientId, $sid, $endSql, $startSql);
    $stmt->execute();
    $pClash = $stmt->get_result()->fetch_row();
    $stmt->close();
    if ($pClash) {
        return $out + ['error' => 'This patient already has a surgery at that time.'];
    }

    $stmt = $conn->prepare(
        "SELECT slot_start FROM appointments
         WHERE doctor_id = ? AND status IN ('pending', 'confirmed') AND slot_start < ? AND slot_end > ? LIMIT 1"
    );
    $stmt->bind_param('iss', $surgeonId, $endSql, $startSql);
    $stmt->execute();
    $aClash = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($aClash) {
        return $out + ['error' => 'You have an OPD appointment at ' . date('g:i A', strtotime($aClash['slot_start'])) . ' that day. Please choose another time.'];
    }

    $out['anes'] = pick_anesthesiologist($conn, $dateStr, $sid);
    if (!$out['anes']) {
        $out['warnings'][] = "No anesthesiologist is on duty on {$dayLabel}. You can still save; the admin will be alerted.";
    }
    $out['ok'] = true;
    $out['start'] = $startSql;
    $out['end'] = $endSql;
    return $out;
}

/**
 * Surgeon accepts their request: procedure, date, time, duration ->
 * status scheduled, anesthesiologist assigned automatically.
 *
 * @return array{ok:bool, error?:string, warnings?:string[], anes?:?array}
 */
function accept_surgery(mysqli $conn, int $surgeryId, int $surgeonId, string $procedure, string $dateStr, string $timeStr, int $duration): array
{
    $conn->begin_transaction();
    try {
        $lock = $conn->prepare("SELECT user_id FROM users WHERE user_id = ? FOR UPDATE");
        $lock->bind_param('i', $surgeonId);
        $lock->execute();
        $lock->close();
        $lock = $conn->prepare("SELECT surgery_id FROM surgery_schedules WHERE surgery_id = ? FOR UPDATE");
        $lock->bind_param('i', $surgeryId);
        $lock->execute();
        $lock->close();

        $s = get_surgery($conn, $surgeryId);
        if (!$s || (int) $s['surgeon_id'] !== $surgeonId) {
            $conn->rollback();
            return ['ok' => false, 'error' => 'That request could not be found.'];
        }
        if ($s['status'] !== 'requested') {
            $conn->rollback();
            return ['ok' => false, 'error' => 'This request was already answered. Please refresh the page.'];
        }
        if ($s['discharge_date'] !== null) {
            $conn->rollback();
            return ['ok' => false, 'error' => 'The patient has been discharged. Please talk to the attending doctor.'];
        }
        $chk = check_surgery_accept($conn, $s, $dateStr, $timeStr, $duration, $procedure);
        if (!$chk['ok']) {
            $conn->rollback();
            return $chk;
        }
        $anesId = $chk['anes']['user_id'] ?? null;
        $procedure = trim($procedure);
        $stmt = $conn->prepare(
            "UPDATE surgery_schedules
             SET status = 'scheduled', procedure_name = ?, scheduled_start = ?, duration_minutes = ?, accepted_at = NOW(),
                 anesthesiologist_id = ?, anesthesia_assigned_at = IF(? IS NULL, NULL, NOW())
             WHERE surgery_id = ? AND status = 'requested'"
        );
        $stmt->bind_param('ssiiii', $procedure, $chk['start'], $duration, $anesId, $anesId, $surgeryId);
        $stmt->execute();
        $ok = $stmt->affected_rows > 0;
        $stmt->close();
        if (!$ok) {
            $conn->rollback();
            return ['ok' => false, 'error' => 'This request was already answered. Please refresh the page.'];
        }
        $conn->commit();
        return ['ok' => true, 'warnings' => $chk['warnings'], 'anes' => $chk['anes']];
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('accept_surgery failed for surgery ' . $surgeryId . ': ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Something went wrong while scheduling the surgery. Please try again.'];
    }
}

/** @return array{ok:bool, error?:string} */
function decline_surgery(mysqli $conn, array $s, int $surgeonId, string $reason): array
{
    $reason = trim($reason);
    if ((int) $s['surgeon_id'] !== $surgeonId) {
        return ['ok' => false, 'error' => 'Only the surgeon the request was sent to can decline it.'];
    }
    if ($reason === '' || mb_strlen($reason) > 255) {
        return ['ok' => false, 'error' => 'Please give a reason for declining (up to 255 characters).'];
    }
    $stmt = $conn->prepare(
        "UPDATE surgery_schedules SET status = 'declined', decline_reason = ?, declined_at = NOW()
         WHERE surgery_id = ? AND surgeon_id = ? AND status = 'requested'"
    );
    $sid = (int) $s['surgery_id'];
    $stmt->bind_param('sii', $reason, $sid, $surgeonId);
    $stmt->execute();
    $ok = $stmt->affected_rows > 0;
    $stmt->close();
    return $ok ? ['ok' => true] : ['ok' => false, 'error' => 'This request was already answered. Please refresh the page.'];
}

/**
 * Surgeon re-runs the automatic assignment for a scheduled surgery that
 * has no anesthesiologist (none was on duty when it was accepted).
 *
 * @return array{ok:bool, error?:string, anes?:array}
 */
function retry_anesthesiologist_assignment(mysqli $conn, array $s, int $surgeonId): array
{
    if ((int) $s['surgeon_id'] !== $surgeonId || !in_array($s['status'], SURGERY_ACTIVE_STATUSES, true)) {
        return ['ok' => false, 'error' => 'You can\'t change this surgery.'];
    }
    if (!empty($s['anesthesiologist_id'])) {
        return ['ok' => false, 'error' => 'An anesthesiologist is already assigned.'];
    }
    $date = substr($s['scheduled_start'], 0, 10);
    $anes = pick_anesthesiologist($conn, $date, (int) $s['surgery_id']);
    if (!$anes) {
        return ['ok' => false, 'error' => 'Still no anesthesiologist on duty on ' . date('M j, Y', strtotime($date)) . '. Ask the admin to update the duty calendar.'];
    }
    $stmt = $conn->prepare(
        "UPDATE surgery_schedules SET anesthesiologist_id = ?, anesthesia_assigned_at = NOW()
         WHERE surgery_id = ? AND anesthesiologist_id IS NULL"
    );
    $sid = (int) $s['surgery_id'];
    $stmt->bind_param('ii', $anes['user_id'], $sid);
    $stmt->execute();
    $ok = $stmt->affected_rows > 0;
    $stmt->close();
    return $ok ? ['ok' => true, 'anes' => $anes] : ['ok' => false, 'error' => 'Please refresh the page.'];
}

/* ------------------------------------------------------------------ */
/* 3. Anesthesiologist                                                 */
/* ------------------------------------------------------------------ */

/** Other anesthesiologists on duty on the surgery's date (hand-over targets). */
function handover_candidates(mysqli $conn, array $s): array
{
    if (empty($s['scheduled_start'])) {
        return [];
    }
    $me = (int) ($s['anesthesiologist_id'] ?? 0);
    return array_values(array_filter(
        surgery_on_duty($conn, get_anesthesiologists($conn), substr($s['scheduled_start'], 0, 10)),
        fn($a) => $a['user_id'] !== $me
    ));
}

/**
 * The assigned anesthesiologist hands the surgery to another one on duty
 * that date. The new one has to evaluate again (status back to scheduled).
 *
 * @return array{ok:bool, error?:string, to?:array}
 */
function handover_anesthesia(mysqli $conn, int $surgeryId, int $fromId, int $toId, string $reason): array
{
    $reason = trim($reason);
    if ($reason === '' || mb_strlen($reason) > 255) {
        return ['ok' => false, 'error' => 'Please give a reason for the hand-over (up to 255 characters).'];
    }
    $conn->begin_transaction();
    try {
        $lock = $conn->prepare("SELECT surgery_id FROM surgery_schedules WHERE surgery_id = ? FOR UPDATE");
        $lock->bind_param('i', $surgeryId);
        $lock->execute();
        $lock->close();
        $s = get_surgery($conn, $surgeryId);
        if (!$s || !surgery_can_evaluate($s, $fromId)) {
            $conn->rollback();
            return ['ok' => false, 'error' => 'Only the assigned anesthesiologist can hand this surgery over.'];
        }
        $to = null;
        foreach (handover_candidates($conn, $s) as $c) {
            if ($c['user_id'] === $toId) {
                $to = $c;
            }
        }
        if (!$to) {
            $conn->rollback();
            return ['ok' => false, 'error' => 'Please choose another anesthesiologist on duty on ' . date('M j, Y', strtotime($s['scheduled_start'])) . '.'];
        }
        $stmt = $conn->prepare(
            "UPDATE surgery_schedules SET anesthesiologist_id = ?, anesthesia_assigned_at = NOW(), status = 'scheduled'
             WHERE surgery_id = ? AND anesthesiologist_id = ?"
        );
        $stmt->bind_param('iii', $toId, $surgeryId, $fromId);
        $stmt->execute();
        $stmt->close();
        $stmt = $conn->prepare("INSERT INTO surgery_anesthesia_handovers (surgery_id, from_doctor_id, to_doctor_id, reason) VALUES (?, ?, ?, ?)");
        $stmt->bind_param('iiis', $surgeryId, $fromId, $toId, $reason);
        $stmt->execute();
        $stmt->close();
        $conn->commit();
        return ['ok' => true, 'to' => $to];
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('handover_anesthesia failed for surgery ' . $surgeryId . ': ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Something went wrong. Please try again.'];
    }
}

/**
 * Saves one pre-anesthesia evaluation (always a new row) and moves the
 * surgery to cleared / on_hold. Only the assigned anesthesiologist.
 *
 * @return array{ok:bool, error?:string, result?:string, evaluation_id?:int}
 */
function record_anesthesia_evaluation(mysqli $conn, int $surgeryId, int $anesId, array $in): array
{
    $asa = (string) ($in['asa_class'] ?? '');
    $asaE = !empty($in['asa_emergency']) ? 1 : 0;
    $mall = (string) ($in['mallampati'] ?? '');
    $npo = trim((string) ($in['npo_since'] ?? ''));
    $plan = (string) ($in['anesthesia_plan'] ?? '');
    $blood = trim((string) ($in['blood_type_units'] ?? ''));
    $notes = trim((string) ($in['notes'] ?? ''));
    $consent = !empty($in['consent_signed']) ? 1 : 0;
    $result = (string) ($in['result'] ?? '');
    $hold = trim((string) ($in['hold_reason'] ?? ''));

    if (!isset(ANES_ASA_LABELS[$asa])) {
        return ['ok' => false, 'error' => 'Please choose the ASA physical status.'];
    }
    if ($mall !== '' && !in_array($mall, ANES_MALLAMPATI, true)) {
        return ['ok' => false, 'error' => 'Please choose a valid Mallampati class.'];
    }
    $npoSql = null;
    if ($npo !== '') {
        $n = DateTime::createFromFormat('!Y-m-d\TH:i', $npo);
        if (!$n || $n->format('Y-m-d\TH:i') !== $npo || $n > new DateTime('+1 minute')) {
            return ['ok' => false, 'error' => 'Please enter when fasting (NPO) started - a date and time not in the future.'];
        }
        $npoSql = $n->format('Y-m-d H:i:s');
    }
    if (!isset(ANES_PLAN_LABELS[$plan])) {
        return ['ok' => false, 'error' => 'Please choose the anesthesia plan.'];
    }
    if (mb_strlen($blood) > 60 || mb_strlen($notes) > 2000) {
        return ['ok' => false, 'error' => 'Blood type / units can be up to 60 characters and notes up to 2000.'];
    }
    if (!in_array($result, ['cleared', 'on_hold'], true)) {
        return ['ok' => false, 'error' => 'Please choose Cleared or On hold.'];
    }
    if ($result === 'on_hold' && ($hold === '' || mb_strlen($hold) > 255)) {
        return ['ok' => false, 'error' => 'On hold needs a reason (up to 255 characters).'];
    }
    if ($result === 'cleared') {
        if ($npoSql === null) {
            return ['ok' => false, 'error' => 'Please enter when fasting (NPO) started before clearing.'];
        }
        if (!$consent) {
            return ['ok' => false, 'error' => 'The anesthesia consent must be signed before clearing.'];
        }
        $hold = '';
    }

    $conn->begin_transaction();
    try {
        $lock = $conn->prepare("SELECT surgery_id FROM surgery_schedules WHERE surgery_id = ? FOR UPDATE");
        $lock->bind_param('i', $surgeryId);
        $lock->execute();
        $lock->close();
        $s = get_surgery($conn, $surgeryId);
        if (!$s || !surgery_can_evaluate($s, $anesId)) {
            $conn->rollback();
            return ['ok' => false, 'error' => 'Only the assigned anesthesiologist can evaluate this surgery.'];
        }
        $mallV = $mall === '' ? null : $mall;
        $bloodV = $blood === '' ? null : $blood;
        $notesV = $notes === '' ? null : $notes;
        $holdV = $hold === '' ? null : $hold;
        $stmt = $conn->prepare(
            "INSERT INTO anesthesia_evaluations
                (surgery_id, anesthesiologist_id, asa_class, asa_emergency, mallampati, npo_since, anesthesia_plan,
                 blood_type_units, notes, consent_signed, result, hold_reason)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->bind_param('iisisssssiss', $surgeryId, $anesId, $asa, $asaE, $mallV, $npoSql, $plan, $bloodV, $notesV, $consent, $result, $holdV);
        $stmt->execute();
        $evalId = (int) $conn->insert_id;
        $stmt->close();
        $stmt = $conn->prepare("UPDATE surgery_schedules SET status = ? WHERE surgery_id = ? AND anesthesiologist_id = ?");
        $stmt->bind_param('sii', $result, $surgeryId, $anesId);
        $stmt->execute();
        $stmt->close();
        $conn->commit();
        return ['ok' => true, 'result' => $result, 'evaluation_id' => $evalId];
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('record_anesthesia_evaluation failed for surgery ' . $surgeryId . ': ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Something went wrong while saving the evaluation. Please try again.'];
    }
}

/* ------------------------------------------------------------------ */
/* 4. Complete / cancel                                                */
/* ------------------------------------------------------------------ */

/** @return array{ok:bool, error?:string} */
function complete_surgery(mysqli $conn, array $s, int $userId): array
{
    if ((int) $s['surgeon_id'] !== $userId) {
        return ['ok' => false, 'error' => 'Only the assigned surgeon can mark this surgery completed.'];
    }
    if ($s['status'] !== 'cleared') {
        return ['ok' => false, 'error' => 'A surgery can only be marked completed once the anesthesiologist has cleared it.'];
    }
    if (strtotime($s['scheduled_start']) > time()) {
        return ['ok' => false, 'error' => 'This surgery hasn\'t started yet - it can be marked completed from its scheduled start time.'];
    }
    $stmt = $conn->prepare(
        "UPDATE surgery_schedules SET status = 'completed', completed_by = ?, completed_at = NOW()
         WHERE surgery_id = ? AND status = 'cleared'"
    );
    $sid = (int) $s['surgery_id'];
    $stmt->bind_param('ii', $userId, $sid);
    $stmt->execute();
    $ok = $stmt->affected_rows > 0;
    $stmt->close();
    return $ok ? ['ok' => true] : ['ok' => false, 'error' => 'This surgery changed. Please refresh the page.'];
}

/** @return array{ok:bool, error?:string} */
function cancel_surgery(mysqli $conn, array $s, int $userId, string $reason): array
{
    $reason = trim($reason);
    if (!surgery_can_cancel($s, $userId)) {
        return ['ok' => false, 'error' => 'You can\'t cancel this surgery.'];
    }
    if ($reason === '' || mb_strlen($reason) > 255) {
        return ['ok' => false, 'error' => 'Please give a reason for cancelling (up to 255 characters).'];
    }
    $open = "'" . implode("','", SURGERY_OPEN_STATUSES) . "'";
    $stmt = $conn->prepare(
        "UPDATE surgery_schedules SET status = 'cancelled', cancelled_by = ?, cancelled_at = NOW(), cancel_reason = ?
         WHERE surgery_id = ? AND status IN ({$open})"
    );
    $sid = (int) $s['surgery_id'];
    $stmt->bind_param('isi', $userId, $reason, $sid);
    $stmt->execute();
    $ok = $stmt->affected_rows > 0;
    $stmt->close();
    return $ok ? ['ok' => true] : ['ok' => false, 'error' => 'This surgery is no longer open. Please refresh the page.'];
}

/* ------------------------------------------------------------------ */
/* 5. Status tracker                                                   */
/* ------------------------------------------------------------------ */

/**
 * The five steps every portal shows: Requested -> Scheduled -> Cleared for
 * anesthesia -> Surgery -> Done. Each: label, state (done | now | todo |
 * bad), sub (who / when). Declined / on hold / cancelled turn the step
 * where it stopped red, with the reason.
 */
function surgery_tracker_steps(array $s, ?array $eval): array
{
    $dt = fn(?string $v) => $v ? date('M j, g:i A', strtotime($v)) : '';
    $status = $s['status'];
    $steps = [
        ['label' => 'Requested', 'state' => 'done', 'sub' => $s['requested_by_name'] . ' · ' . $dt($s['created_at'])],
        ['label' => 'Scheduled', 'state' => 'todo', 'sub' => $s['surgeon_name']],
        ['label' => 'Cleared for anesthesia', 'state' => 'todo', 'sub' => $s['anesthesiologist_name'] ?: 'Anesthesiologist not assigned'],
        ['label' => 'Surgery', 'state' => 'todo', 'sub' => $s['scheduled_start'] ? date('M j, g:i A', strtotime($s['scheduled_start'])) : ''],
        ['label' => 'Done', 'state' => 'todo', 'sub' => 'back to the attending doctor\'s care'],
    ];
    if ($status === 'requested') {
        $steps[1]['state'] = 'now';
        $steps[1]['sub'] = 'Waiting for ' . $s['surgeon_name'];
    }
    if ($status === 'declined') {
        $steps[1] = ['label' => 'Declined', 'state' => 'bad', 'sub' => $s['surgeon_name'] . ' · ' . $dt($s['declined_at']), 'reason' => $s['decline_reason']];
        return $steps;
    }
    if ($s['accepted_at'] || in_array($status, ['scheduled', 'cleared', 'on_hold', 'completed'], true)) {
        $steps[1]['state'] = 'done';
        $steps[1]['sub'] = $s['surgeon_name'] . ' · ' . ($s['scheduled_start'] ? date('M j, g:i A', strtotime($s['scheduled_start'])) : '');
    }
    if ($status === 'scheduled') {
        $steps[2]['state'] = 'now';
        $steps[2]['sub'] = $s['anesthesiologist_name'] ? 'To evaluate · ' . $s['anesthesiologist_name'] : 'No anesthesiologist assigned yet';
    } elseif ($status === 'on_hold') {
        $steps[2] = ['label' => 'On hold', 'state' => 'bad', 'sub' => ($eval['anesthesiologist_name'] ?? $s['anesthesiologist_name']) . ' · ' . $dt($eval['evaluated_at'] ?? null), 'reason' => $eval['hold_reason'] ?? ''];
    } elseif (in_array($status, ['cleared', 'completed'], true) || ($status === 'cancelled' && $eval && $eval['result'] === 'cleared')) {
        $steps[2]['state'] = 'done';
        $steps[2]['sub'] = $eval
            ? $eval['anesthesiologist_name'] . ' · ASA ' . $eval['asa_class'] . ($eval['asa_emergency'] ? 'E' : '') . ' · ' . (ANES_PLAN_LABELS[$eval['anesthesia_plan']] ?? '')
            : (string) $s['anesthesiologist_name'];
    }
    if ($status === 'cleared') {
        $steps[3]['state'] = 'now';
    }
    if ($status === 'completed') {
        $steps[3]['state'] = 'done';
        $steps[4]['state'] = 'done';
        $steps[4]['sub'] = 'Marked ' . $dt($s['completed_at']) . ' · back to the attending doctor\'s care';
    }
    if ($status === 'cancelled') {
        // Red on the first step that wasn't done.
        foreach ($steps as $i => $st) {
            if ($st['state'] !== 'done') {
                $steps[$i] = ['label' => 'Cancelled', 'state' => 'bad', 'sub' => trim($s['cancelled_by_name'] . ' · ' . $dt($s['cancelled_at']), ' ·'), 'reason' => $s['cancel_reason']];
                break;
            }
        }
    }
    return $steps;
}

/**
 * Surgeons (2026-10-16, panel revisions): a doctor in the Surgery department
 * doesn't see outpatients (patients can't book Surgery), so the outpatient
 * pages aren't part of their portal. Call at the top of those pages: a
 * surgeon who opens one lands on their Surgery Schedule instead.
 */
function redirect_surgeon_to_surgery_schedule(mysqli $conn): void
{
    if (isset($_SESSION['user_id']) && ($_SESSION['role'] ?? '') === 'doctor' && is_surgeon($conn, (int) $_SESSION['user_id'])) {
        header('Location: surgery-schedule.php');
        exit;
    }
}

<?php
// includes/duty_calendar.php
// Shared code of the admin duty calendar (2026-12-08): admin/duty-calendar-ajax.php
// (both calendar tabs of admin/doctor-schedule.php) and
// admin/duty-calendar-print.php, plus the "next month isn't set" reminder
// (admin/dashboard.php, admin/doctor-schedule.php). Who is on duty on a date
// always comes from includes/schedule_resolver.php, so the calendar shows
// what booking does. The duty dates (doctor_duty_days) are the only schedule.
//
// doctor_duty_months = who published a doctor's month and when. published_by
// NULL = the month was converted from the old weekly schedule
// (scripts/migrate-weekly-to-duty-days.php) and no admin has published it
// yet: until then its past days can still be corrected; after an admin
// publish they're locked.

require_once __DIR__ . '/schedule_resolver.php';
require_once __DIR__ . '/slot_grid.php'; // bookable_department_ids()

// Department colours of the hospital's printed sheet, by the department's
// short code (departments.short_code, 2026-12-08 - the label shown on the
// calendar: IM, OB, PEDIA, PULMO, SURG, ANES). Also the order departments
// are listed in.
// Colours are tokens (assets/css/tokens.css, --gm-dept-*), 2026-12-14.
const DC_DEPT_COLORS = [
    'IM'    => 'var(--gm-dept-im)',
    'OB'    => 'var(--gm-dept-ob)',
    'PEDIA' => 'var(--gm-dept-pedia)',
    'PULMO' => 'var(--gm-dept-pulmo)',
    'SURG'  => 'var(--gm-dept-surg)',
    'ANES'  => 'var(--gm-dept-anes)',
];
const DC_LEAVE_LABELS = ['emergency_leave' => 'Emergency leave', 'training' => 'Training', 'meeting' => 'Meeting', 'unavailable' => 'Unavailable'];

/** [label, colour] for a department: its short code, else the first word of its name. */
function dc_dept_style(string $name, ?string $shortCode = null): array
{
    $abbr = strtoupper(trim((string) $shortCode));
    if ($abbr === '') {
        $abbr = strtoupper(preg_replace('/[^A-Za-z].*$/', '', $name) ?: 'DR');
    }
    return [$abbr, DC_DEPT_COLORS[$abbr] ?? 'var(--gm-dept-other)'];
}

/** 'YYYY-MM' -> first day 'YYYY-MM-01', or null when invalid / out of range. */
function dc_month_start(string $month): ?string
{
    if (!preg_match('/^(\d{4})-(\d{2})$/', $month, $m)) {
        return null;
    }
    $y = (int) $m[1];
    $mo = (int) $m[2];
    if ($y < 2000 || $y > 2100 || $mo < 1 || $mo > 12) {
        return null;
    }
    return sprintf('%04d-%02d-01', $y, $mo);
}

/**
 * Active doctors with a department, by department then surname. OPD
 * (bookable) departments and the non-bookable ones that still have duty
 * days - Surgery and Anesthesiology (2026-12-08) - are all on the sheet;
 * 'opd' tells them apart.
 * 'code' = the doctor's code (users.short_code, e.g. JB; initials of first
 * name + surname when not set yet), shown on the calendar as JB-IM.
 */
function dc_doctors(mysqli $conn): array
{
    $bookable = bookable_department_ids($conn);
    $rows = $conn->query(
        "SELECT u.user_id, u.first_name, u.middle_name, u.last_name, u.short_code AS doctor_code,
                u.department_id, d.department_name, d.short_code
         FROM users u JOIN departments d ON d.department_id = u.department_id
         WHERE u.role = 'doctor' AND u.is_active = 1 AND u.archived_at IS NULL
         ORDER BY d.department_name, u.last_name, u.first_name"
    )->fetch_all(MYSQLI_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $deptId = (int) $r['department_id'];
        $isOpd = in_array($deptId, $bookable, true);
        [$abbr, $color] = dc_dept_style($r['department_name'], $r['short_code']);
        $code = strtoupper(trim((string) $r['doctor_code']));
        if ($code === '') {
            $code = strtoupper(mb_substr(trim($r['first_name']), 0, 1) . mb_substr(trim($r['last_name']), 0, 1));
        }
        $out[(int) $r['user_id']] = [
            'id' => (int) $r['user_id'],
            'first' => $r['first_name'],
            'last' => $r['last_name'],
            'code' => $code,
            'full' => 'Dr. ' . implode(' ', array_filter([trim($r['first_name']), trim((string) $r['middle_name']), trim($r['last_name'])])),
            'dept_id' => $deptId,
            'dept' => $r['department_name'],
            'abbr' => $abbr,
            'color' => $color,
            'opd' => $isOpd,
        ];
    }
    return $out;
}

/** Y-m-d dates of the month. */
function dc_month_dates(string $monthStart): array
{
    $dates = [];
    $n = (int) date('t', strtotime($monthStart));
    for ($i = 0; $i < $n; $i++) {
        $dates[] = date('Y-m-d', strtotime($monthStart . " +$i days"));
    }
    return $dates;
}

/** Has an admin published the doctor's month (past days locked)? */
function dc_is_published(mysqli $conn, int $doctorId, string $monthStart): bool
{
    $stmt = $conn->prepare('SELECT 1 FROM doctor_duty_months WHERE doctor_id = ? AND month_start = ? AND published_by IS NOT NULL');
    $stmt->bind_param('is', $doctorId, $monthStart);
    $stmt->execute();
    $yes = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    return $yes;
}

/**
 * The doctor's duty dates in the month (sorted). A leave day may be in the
 * list; leave still wins for that date (the resolver).
 */
function dc_editor_dates(mysqli $conn, int $doctorId, string $monthStart): array
{
    $out = array_keys(get_duty_month_days($conn, $doctorId, $monthStart));
    sort($out);
    return $out;
}

// The reminder shows from this day of the month on.
const DC_REMINDER_DAY = 20;

/**
 * Next month's duty-date coverage of active OPD doctors (bookable
 * departments; Surgery isn't booked), with no day-of-month gate.
 * Returns ['month' => 'YYYY-MM', 'label' => 'January 2027',
 * 'month_name' => 'January', 'total' => 17 (OPD doctors),
 * 'doctors' => ['Dr. Jose Reyes', ...] (those with NO duty dates)].
 * Shared by dc_next_month_missing() and the Admin Home's "All N doctors
 * have duty dates in <month>" line (2026-12-14), so both count the same set.
 */
function dc_next_month_coverage(mysqli $conn, ?string $today = null): array
{
    $today = $today ?? date('Y-m-d');
    $next = date('Y-m-01', strtotime(substr($today, 0, 7) . '-01 +1 month'));
    $nextEnd = date('Y-m-t', strtotime($next));
    $total = 0;
    $names = [];
    foreach (dc_doctors($conn) as $doc) {
        if (!$doc['opd']) {
            continue;
        }
        $total++;
        $stmt = $conn->prepare('SELECT 1 FROM doctor_duty_days WHERE doctor_id = ? AND duty_date BETWEEN ? AND ? LIMIT 1');
        $stmt->bind_param('iss', $doc['id'], $next, $nextEnd);
        $stmt->execute();
        $has = (bool) $stmt->get_result()->fetch_row();
        $stmt->close();
        if (!$has) {
            $names[] = 'Dr. ' . trim($doc['first'] . ' ' . $doc['last']);
        }
    }
    return [
        'month'      => substr($next, 0, 7),
        'label'      => date('F Y', strtotime($next)),
        'month_name' => date('F', strtotime($next)),
        'total'      => $total,
        'doctors'    => $names,
    ];
}

/**
 * Active OPD doctors with NO duty dates next month, once it's the
 * DC_REMINDER_DAY-th or later (see dc_next_month_coverage()).
 * Returns ['month' => 'YYYY-MM', 'label' => 'January 2027',
 * 'doctors' => ['Dr. Jose Reyes', ...]] or null when nothing to remind.
 */
function dc_next_month_missing(mysqli $conn, ?string $today = null): ?array
{
    $today = $today ?? date('Y-m-d');
    if ((int) date('j', strtotime($today)) < DC_REMINDER_DAY) {
        return null;
    }
    $cov = dc_next_month_coverage($conn, $today);
    return $cov['doctors'] ? ['month' => $cov['month'], 'label' => $cov['label'], 'doctors' => $cov['doctors']] : null;
}

/**
 * Booked patients (pending/confirmed, today onward) of this doctor in the
 * month on a date that is being REMOVED - on duty now ($currentDates) but not
 * in $newDates - and has no override of its own (an override date is already
 * handled by the doctor's own leave flow). A patient already on a non-duty
 * date (left over from an earlier publish) is already in Needs Follow-Up, so
 * they aren't listed or notified again.
 */
function dc_affected(mysqli $conn, int $doctorId, string $monthStart, array $newDates, array $currentDates): array
{
    $today = date('Y-m-d');
    $monthEnd = date('Y-m-t', strtotime($monthStart));
    $from = max($today, $monthStart);
    if ($from > $monthEnd) {
        return [];
    }
    $stmt = $conn->prepare(
        "SELECT a.appointment_id, a.slot_start, a.slot_end, a.status,
                p.user_id AS patient_id, p.first_name, p.last_name, p.phone_number
         FROM appointments a
         JOIN users p ON p.user_id = a.patient_id
         LEFT JOIN doctor_schedule_overrides o
            ON o.doctor_id = a.doctor_id AND o.override_date = DATE(a.slot_start) AND o.status <> 'no_change'
         WHERE a.doctor_id = ? AND a.status IN ('pending', 'confirmed')
           AND a.slot_start >= ? AND a.slot_start < DATE_ADD(?, INTERVAL 1 DAY)
           AND o.override_id IS NULL
         ORDER BY a.slot_start ASC"
    );
    $stmt->bind_param('iss', $doctorId, $from, $monthEnd);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $set = array_flip($newDates);
    $now = array_flip($currentDates);
    $out = [];
    foreach ($rows as $r) {
        $d = substr($r['slot_start'], 0, 10);
        if (isset($now[$d]) && !isset($set[$d])) {
            $out[] = $r;
        }
    }
    return $out;
}

/** Affected rows as the browser shows them (no phone numbers sent back). */
function dc_affected_public(array $rows): array
{
    return array_map(fn($r) => [
        'id' => (int) $r['appointment_id'],
        'patient' => trim($r['first_name'] . ' ' . $r['last_name']),
        'date' => substr($r['slot_start'], 0, 10),
        'when' => date('D, M j · g:i A', strtotime($r['slot_start'])),
    ], $rows);
}


/**
 * Everything both calendar tabs (and the print page) show for one month.
 * $monthStart = 'YYYY-MM-01'. Doctors come in the sheet's department order.
 */
function dc_month_payload(mysqli $conn, string $monthStart): array
{
    $monthEnd = date('Y-m-t', strtotime($monthStart));
    $prevStart = date('Y-m-01', strtotime($monthStart . ' -1 month'));
    $dates = dc_month_dates($monthStart);
    $doctors = dc_doctors($conn);
    $today = date('Y-m-d');

    // Booked counts per doctor/date (same statuses as the doctor day panel).
    $booked = [];
    $stmt = $conn->prepare(
        "SELECT doctor_id, DATE(slot_start) AS d, COUNT(*) AS n FROM appointments
         WHERE status IN ('pending','confirmed','completed')
           AND slot_start >= ? AND slot_start < DATE_ADD(?, INTERVAL 1 DAY)
         GROUP BY doctor_id, DATE(slot_start)"
    );
    $stmt->bind_param('ss', $monthStart, $monthEnd);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $booked[(int) $r['doctor_id']][$r['d']] = (int) $r['n'];
    }
    $stmt->close();

    // Publish info.
    $pubInfo = [];
    $stmt = $conn->prepare(
        "SELECT m.doctor_id, m.published_at, CONCAT(u.first_name, ' ', u.last_name) AS by_name
         FROM doctor_duty_months m LEFT JOIN users u ON u.user_id = m.published_by
         WHERE m.month_start = ?"
    );
    $stmt->bind_param('s', $monthStart);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $pubInfo[(int) $r['doctor_id']] = $r['by_name'] !== null
            ? date('M j, Y g:i A', strtotime($r['published_at'])) . ' by ' . $r['by_name']
            : null; // converted from the weekly schedule, not published by an admin yet
    }
    $stmt->close();

    // Surgeries per SURG / ANES doctor and date (2026-12-08 workflow,
    // includes/surgery.php) for the pop-up: time, procedure, patient, status.
    // Requests not yet accepted and declined ones have no date, so they don't show.
    $surgeries = [];
    $stmt = $conn->prepare(
        "SELECT s.surgeon_id, s.anesthesiologist_id, s.scheduled_start, s.procedure_name, s.status,
                CONCAT(p.first_name, ' ', p.last_name) AS patient_name
         FROM surgery_schedules s JOIN users p ON p.user_id = s.patient_id
         WHERE s.scheduled_start >= ? AND s.scheduled_start < DATE_ADD(?, INTERVAL 1 DAY)
           AND s.status IN ('scheduled','cleared','on_hold','completed','cancelled')
         ORDER BY s.scheduled_start"
    );
    $stmt->bind_param('ss', $monthStart, $monthEnd);
    $stmt->execute();
    $sxLabels = ['scheduled' => 'Scheduled · to evaluate', 'cleared' => 'Cleared for anesthesia', 'on_hold' => 'On hold', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $item = [
            't' => date('g:i A', strtotime($r['scheduled_start'])),
            'p' => $r['procedure_name'],
            'pt' => $r['patient_name'],
            'st' => $r['status'],
            'sl' => $sxLabels[$r['status']],
            'na' => $r['anesthesiologist_id'] === null && in_array($r['status'], ['scheduled', 'cleared', 'on_hold'], true),
        ];
        $day = substr($r['scheduled_start'], 0, 10);
        $surgeries[(int) $r['surgeon_id']][$day][] = $item;
        if ($r['anesthesiologist_id'] !== null) {
            $surgeries[(int) $r['anesthesiologist_id']][$day][] = $item;
        }
    }
    $stmt->close();

    $outDoctors = [];
    foreach ($doctors as $id => $doc) {
        $days = [];
        foreach ($dates as $d) {
            $s = resolve_effective_schedule($conn, $id, $d);
            $n = $booked[$id][$d] ?? 0;
            if (!empty($s['leave_from'])) {
                // Emergency leave from a time of day (2026-12-12): shown as
                // leave (struck through), with the time it started.
                $days[$d] = ['k' => 'leave', 'r' => 'Emergency leave from ' . date('g:i A', strtotime($s['leave_from'])), 'b' => $n];
            } elseif ($s['on_duty']) {
                $max = (int) ($s['max_patients'] ?? 0);
                $days[$d] = [
                    'k' => $s['calendar_status'] === 'half_day' ? 'half' : 'on',
                    'h' => ($s['start'] && $s['end']) ? date('g:i A', strtotime($s['start'])) . ' – ' . date('g:i A', strtotime($s['end'])) : '',
                    'b' => $n,
                    'm' => $max,
                ];
            } elseif ($s['calendar_status'] === 'leave') {
                $why = DC_LEAVE_LABELS[$s['override_status'] ?? ''] ?? 'On leave';
                $days[$d] = ['k' => 'leave', 'r' => $why . ($s['reason'] ? ' — ' . $s['reason'] : ''), 'b' => $n];
            }
            if (isset($days[$d]) && !empty($surgeries[$id][$d])) {
                $days[$d]['sx'] = $surgeries[$id][$d];
            }
        }
        // "Copy last month's days": the weekdays of last month's duty days.
        $prevWeekdays = [];
        foreach (dc_editor_dates($conn, $id, $prevStart) as $d) {
            $prevWeekdays[(int) date('w', strtotime($d))] = true;
        }
        ksort($prevWeekdays);
        $outDoctors[] = $doc + [
            'name' => 'Dr. ' . trim($doc['first'] . ' ' . $doc['last']),
            // On the on-screen calendar: "<CODE>-<DEPT>", e.g. JB-IM, LA-ANES (the print uses surnames).
            'tag' => $doc['code'] . '-' . $doc['abbr'],
            'limit' => get_doctor_current_limit($conn, $id),
            'published' => isset($pubInfo[$id]),
            'converted' => array_key_exists($id, $pubInfo) && $pubInfo[$id] === null,
            'published_info' => $pubInfo[$id] ?? null,
            'days' => (object) $days,
            'editor' => dc_editor_dates($conn, $id, $monthStart),
            'prev_weekdays' => array_keys($prevWeekdays),
        ];
    }

    // Departments shown (chips / gap checks), in the sheet's order.
    $depts = [];
    foreach ($doctors as $doc) {
        $depts[$doc['dept_id']] ??= ['id' => $doc['dept_id'], 'name' => $doc['dept'], 'abbr' => $doc['abbr'], 'color' => $doc['color'], 'opd' => $doc['opd']];
    }
    $order = ['IM' => 1, 'OB' => 2, 'PEDIA' => 3, 'PULMO' => 4, 'SURG' => 9, 'ANES' => 10]; // any other department: 5
    usort($depts, fn($a, $b) => ($order[$a['abbr']] ?? 5) <=> ($order[$b['abbr']] ?? 5) ?: strcmp($a['name'], $b['name']));
    $depts = array_values($depts);
    usort($outDoctors, fn($a, $b) => ($order[$a['abbr']] ?? 5) <=> ($order[$b['abbr']] ?? 5) ?: strcmp($a['dept'], $b['dept']) ?: strcmp($a['last'], $b['last']));

    return [
        'month' => substr($monthStart, 0, 7),
        'label' => date('F Y', strtotime($monthStart)),
        'short' => date('M Y', strtotime($monthStart)),
        'prev' => date('Y-m', strtotime($prevStart)),
        'next' => date('Y-m', strtotime($monthStart . ' +1 month')),
        'today' => $today,
        'first_dow' => (int) date('w', strtotime($monthStart)),
        'days_in_month' => count($dates),
        'departments' => $depts,
        'doctors' => $outDoctors,
    ];
}

<?php
// includes/front_desk.php
//
// Shared queries for the Front Desk dashboard (staff/front-desk-dashboard.php)
// and Patient Check-In (staff/check-in.php), 2026-09-25, so the two pages
// can never disagree about who is still expected, who has arrived, or
// whether someone can be checked in right now.
//
// The check-in window is the same rule check-in-process.php enforces:
// check-in opens 30 minutes before the slot (FD_CHECKIN_OPENS_SECONDS).
// Late arrivals can still be checked in until the no-show sweep
// (includes/no_show_policy.php) marks them, no_show_grace_minutes after
// the slot - callers run run_no_show_sweep() first, so anything past that
// is already a no-show and not in these lists.

require_once __DIR__ . '/reference_number.php';
require_once __DIR__ . '/system_settings.php';

const FD_CHECKIN_OPENS_SECONDS = 1800;

const FD_PRIORITY_LABELS = [
    'senior'  => 'Senior Citizen',
    'pwd'     => 'PWD',
    'ip'      => 'IP',
    'regular' => 'Regular',
];

/** Today's pending/confirmed appointments with no check-in, soonest first. */
function fd_not_checked_in(mysqli $conn, ?int $limit = null): array
{
    $sql = "SELECT a.appointment_id, a.created_at, a.slot_start, a.booking_source,
                   u.first_name, u.last_name, u.priority_type, u.priority_status,
                   d.department_name,
                   doc.first_name AS doctor_first_name, doc.last_name AS doctor_last_name
            FROM appointments a
            JOIN users u ON u.user_id = a.patient_id
            JOIN departments d ON d.department_id = a.department_id
            JOIN users doc ON doc.user_id = a.doctor_id
            WHERE a.checked_in_at IS NULL
              AND a.status IN ('pending', 'confirmed')
              AND a.slot_start >= CURDATE()
              AND a.slot_start < CURDATE() + INTERVAL 1 DAY
            ORDER BY a.slot_start ASC, u.last_name ASC"
        . ($limit !== null ? ' LIMIT ' . max(1, $limit) : '');
    return fd_decorate($conn, $conn->query($sql)->fetch_all(MYSQLI_ASSOC));
}

/** Everyone checked in today, most recent first. */
function fd_checked_in_today(mysqli $conn, ?int $limit = null): array
{
    $sql = "SELECT a.appointment_id, a.created_at, a.slot_start, a.checked_in_at, a.status, a.booking_source,
                   u.first_name, u.last_name, u.priority_type, u.priority_status,
                   d.department_name,
                   doc.first_name AS doctor_first_name, doc.last_name AS doctor_last_name
            FROM appointments a
            JOIN users u ON u.user_id = a.patient_id
            JOIN departments d ON d.department_id = a.department_id
            JOIN users doc ON doc.user_id = a.doctor_id
            WHERE a.checked_in_at IS NOT NULL
              AND a.checked_in_at >= CURDATE()
              AND a.checked_in_at < CURDATE() + INTERVAL 1 DAY
            ORDER BY a.checked_in_at DESC"
        . ($limit !== null ? ' LIMIT ' . max(1, $limit) : '');
    return fd_decorate($conn, $conn->query($sql)->fetch_all(MYSQLI_ASSOC));
}

/**
 * Adds display fields to each row: name, doctor, reference, priority label,
 * needs_id, and - for rows not checked in - the check-in window:
 * window_label / window_class / can_check_in.
 */
function fd_decorate(mysqli $conn, array $rows): array
{
    static $grace = null;
    if ($grace === null) {
        $grace = get_setting_int($conn, 'no_show_grace_minutes', 30);
    }
    $now = time();
    foreach ($rows as &$r) {
        $r['name'] = trim($r['first_name'] . ' ' . $r['last_name']);
        $r['doctor'] = 'Dr. ' . trim($r['doctor_first_name'] . ' ' . $r['doctor_last_name']);
        $r['reference'] = format_appointment_reference($r['appointment_id'], $r['created_at']);
        $r['priority_label'] = FD_PRIORITY_LABELS[$r['priority_type']] ?? 'Regular';
        $r['needs_id'] = $r['priority_type'] !== 'regular' && $r['priority_status'] !== 'verified';

        if (empty($r['checked_in_at'])) {
            $slot = strtotime($r['slot_start']);
            $opens = $slot - FD_CHECKIN_OPENS_SECONDS;
            if ($now < $opens) {
                $r['window_label'] = 'Opens ' . date('g:i A', $opens);
                $r['window_class'] = 'status-in-progress';
                $r['can_check_in'] = false;
            } elseif ($now <= $slot) {
                $r['window_label'] = 'Open now';
                $r['window_class'] = 'status-checked-in';
                $r['can_check_in'] = true;
            } else {
                $r['window_label'] = 'Late · no-show at ' . date('g:i A', $slot + $grace * 60);
                $r['window_class'] = 'status-waiting fd-pill-wrap';
                $r['can_check_in'] = true;
            }
        }
    }
    unset($r);
    return $rows;
}

/** Link that opens Check-In with this reference already looked up. */
function fd_check_in_url(string $reference): string
{
    return 'check-in.php?' . http_build_query(['reference_number' => $reference]);
}

<?php
// admin/includes/records/doctors.php
// Doctor module definition for the shared admin records engine
// (includes/admin_list.php) - CHECKPOINT 3, 2026-09-22.
//
// Read-only. Creating/editing/deactivating doctor accounts stays in
// admin/user-management.php, and publishing schedules stays in
// admin/doctor-schedule.php; this page is the searchable, filterable,
// reportable doctor roster that links out to both.
//
// SCHEDULE LOGIC IS NOT REIMPLEMENTED HERE. Whether a doctor is on duty on
// a given date is a combination of doctor_weekly_schedules and
// doctor_schedule_overrides with a specific precedence, and
// includes/schedule_resolver.php is the single place that owns it -
// patient booking, the doctor's own week view and the admin monthly
// calendar all go through it. Writing an equivalent SQL expression here
// would be a second copy that could silently drift from the one booking
// uses, so the "Scheduled today" filter and the "Today" column both call
// resolve_effective_schedule() instead.
//
// Two schedule conditions ARE pure SQL, because they're about the
// existence of rows rather than the precedence between them:
//   no schedule published = no active weekly rows at all
//   schedule lapsed       = has active weekly rows, but every one of them
//                           ended before today (effective_to < CURDATE())
// That "lapsed" definition is the same gap admin/dashboard.php's Schedule
// Coverage Gaps panel already flags.

require_once __DIR__ . '/../../../includes/schedule_resolver.php';

/**
 * Doctor ids whose effective schedule for $date falls in $statuses
 * (calendar_status: available | half_day | leave | off_duty).
 * Cached per date+statuses so the count query and the list query on the
 * same page don't resolve twice.
 */
function doctors_by_schedule_status(mysqli $conn, array $statuses, ?string $date = null): array
{
    static $cache = [];
    $date = $date ?: date('Y-m-d');
    $key = $date . '|' . implode(',', $statuses);
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    // Deactivated accounts are never "on duty", so the resolver only runs
    // over active doctors; "not scheduled today" below is expressed as the
    // negation of the on-duty/on-leave sets, which keeps deactivated
    // doctors in that bucket where they belong.
    $ids = [];
    $res = $conn->query(
        "SELECT user_id FROM users
         WHERE role = 'doctor' AND archived_at IS NULL AND is_active = 1
         ORDER BY user_id"
    );
    while ($row = $res->fetch_assoc()) {
        $doctorId = (int) $row['user_id'];
        $eff = resolve_effective_schedule($conn, $doctorId, $date);
        if (in_array($eff['calendar_status'], $statuses, true)) {
            $ids[] = $doctorId;
        }
    }
    return $cache[$key] = $ids;
}

/** Turns an id list into a WHERE fragment (empty list -> matches nothing). */
function doctors_id_clause(array $ids): array
{
    if (!$ids) {
        return ['1 = 0', '', []];
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    return ["u.user_id IN ($placeholders)", str_repeat('i', count($ids)), $ids];
}

/** The complement: everyone EXCEPT those ids (empty list -> everyone). */
function doctors_not_id_clause(array $ids): array
{
    if (!$ids) {
        return ['1 = 1', '', []];
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    return ["u.user_id NOT IN ($placeholders)", str_repeat('i', count($ids)), $ids];
}

$scheduleLabels = [
    'available' => ['On duty', 'green'],
    'half_day'  => ['Half day', 'blue'],
    'leave'     => ['On leave', 'amber'],
    'off_duty'  => ['Off duty', 'gray'],
];

return [
    'key'      => 'doctors',
    'title'    => 'Doctors',
    'singular' => 'Doctor',
    'page'     => 'doctors.php',

    'from'       => 'users u LEFT JOIN departments dep ON dep.department_id = u.department_id',
    'base_where' => ["u.role = 'doctor'", 'u.archived_at IS NULL'],
    'id_column'  => 'u.user_id',

    'date_column' => 'u.created_at',
    'date_label'  => 'Date Added',

    'search' => [
        'cols' => [
            "CONCAT(u.first_name, ' ', u.last_name)",
            'u.email',
            'u.phone_number',
            'dep.department_name',
        ],
        'id_column'   => 'u.user_id',
        'placeholder' => 'Search doctor name, department, email or phone...',
    ],

    'filters' => [
        'department' => [
            'label'     => 'Department',
            'all_label' => 'All Departments',
            'type'      => 'select',
            'options_fn' => function (mysqli $conn) {
                $out = [];
                // Inactive departments (Surgery was soft-deleted 2026-09-16)
                // still have doctors and history attached, so they stay
                // selectable and are marked rather than hidden.
                $res = $conn->query('SELECT department_id, department_name, is_active FROM departments ORDER BY department_name');
                while ($r = $res->fetch_assoc()) {
                    $out[(string) $r['department_id']] = $r['department_name']
                        . ((int) $r['is_active'] ? '' : ' (inactive)');
                }
                $out['none'] = 'No department';
                return $out;
            },
            'where' => fn($v) => $v === 'none'
                ? ['u.department_id IS NULL', '', []]
                : ['u.department_id = ?', 'i', [(int) $v]],
        ],

        'status' => [
            'label'     => 'Account Status',
            'all_label' => 'All Statuses',
            'type'      => 'select',
            'options'   => ['active' => 'Active', 'deactivated' => 'Deactivated'],
            'where'     => fn($v) => ['u.is_active = ?', 'i', [$v === 'active' ? 1 : 0]],
        ],

        'schedule' => [
            'label'     => 'Schedule',
            'all_label' => 'Any Schedule',
            'type'      => 'select',
            'options'   => [
                'today'     => 'Scheduled today',
                'half_day'  => 'Half day today',
                'leave'     => 'On leave today',
                'off_today' => 'Not scheduled today',
                'none'      => 'No schedule published',
                'lapsed'    => 'Schedule lapsed',
            ],
            'where' => function ($v, mysqli $conn) {
                switch ($v) {
                    case 'today':     // on duty, whether full or half day
                        return doctors_id_clause(doctors_by_schedule_status($conn, ['available', 'half_day']));
                    case 'half_day':
                        return doctors_id_clause(doctors_by_schedule_status($conn, ['half_day']));
                    case 'leave':
                        return doctors_id_clause(doctors_by_schedule_status($conn, ['leave']));
                    case 'off_today': // neither on duty nor on leave today
                        return doctors_not_id_clause(
                            doctors_by_schedule_status($conn, ['available', 'half_day', 'leave'])
                        );
                    case 'none':
                        return ["NOT EXISTS (SELECT 1 FROM doctor_weekly_schedules w
                                              WHERE w.doctor_id = u.user_id AND w.status = 'active')", '', []];
                    default:          // lapsed
                        return ["EXISTS (SELECT 1 FROM doctor_weekly_schedules w
                                          WHERE w.doctor_id = u.user_id AND w.status = 'active')
                                 AND NOT EXISTS (SELECT 1 FROM doctor_weekly_schedules w2
                                          WHERE w2.doctor_id = u.user_id AND w2.status = 'active'
                                            AND (w2.effective_to IS NULL OR w2.effective_to >= CURDATE()))", '', []];
                }
            },
        ],
    ],

    'columns' => [
        ['key' => 'name',  'label' => 'Doctor', 'sql' => "CONCAT('Dr. ', u.first_name, ' ', u.last_name)"],
        ['key' => 'department', 'label' => 'Department', 'sql' => 'dep.department_name'],
        // Computed in PHP through schedule_resolver.php - see header note.
        ['key' => 'today', 'label' => 'Today', 'type' => 'pill',
            'pill_map' => [
                'available' => ['On duty', 'green'],
                'half_day'  => ['Half day', 'blue'],
                'leave'     => ['On leave', 'amber'],
                'off_duty'  => ['Off duty', 'gray'],
            ],
            'compute' => function (mysqli $conn, array $row) {
                if (isset($row['status']) && $row['status'] === 'deactivated') {
                    return 'off_duty';
                }
                return resolve_effective_schedule($conn, (int) $row['_id'], date('Y-m-d'))['calendar_status'];
            }],
        ['key' => 'appts_today', 'label' => "Today's Appointments", 'type' => 'number', 'sql' =>
            "(SELECT COUNT(*) FROM appointments a
              WHERE a.doctor_id = u.user_id AND DATE(a.slot_start) = CURDATE()
                AND a.status IN ('pending','confirmed','completed'))"],
        ['key' => 'completed', 'label' => 'Consultations', 'type' => 'number', 'sql' =>
            '(SELECT COUNT(*) FROM consultations c WHERE c.doctor_id = u.user_id)'],
        ['key' => 'confined', 'label' => 'Confined Patients', 'type' => 'number', 'sql' =>
            "(SELECT COUNT(*) FROM confinements f
              WHERE f.attending_doctor_id = u.user_id AND f.discharge_date IS NULL)"],
        ['key' => 'status', 'label' => 'Status', 'sql' => "IF(u.is_active = 1, 'active', 'deactivated')",
            'type' => 'pill',
            'pill_map' => ['active' => ['Active', 'teal'], 'deactivated' => ['Deactivated', 'gray']]],
    ],

    'default_sort' => 'u.last_name ASC, u.first_name ASC',
    'sorts' => [
        'name_desc' => ['label' => 'Name (Z–A)',   'sql' => 'u.last_name DESC, u.first_name DESC'],
        'dept'      => ['label' => 'Department',   'sql' => 'dep.department_name ASC, u.last_name ASC'],
        'newest'    => ['label' => 'Newest added', 'sql' => 'u.created_at DESC'],
    ],

    'metrics' => [
        ['key' => 'total',     'label' => 'Total Doctors',   'preset' => [], 'accent' => 'teal', 'icon' => 'user-md'],
        ['key' => 'active',    'label' => 'Active Doctors',  'preset' => ['status' => 'active'], 'accent' => 'blue', 'icon' => 'user-md'],
        ['key' => 'scheduled', 'label' => 'Scheduled Today', 'preset' => ['schedule' => 'today'], 'accent' => 'green', 'icon' => 'calendar'],
        ['key' => 'leave',     'label' => 'On Leave Today',  'preset' => ['schedule' => 'leave'], 'accent' => 'amber', 'icon' => 'clock'],
        ['key' => 'noschedule', 'label' => 'No Schedule Published', 'preset' => ['schedule' => 'none'], 'accent' => 'red', 'icon' => 'alert'],
    ],

    'summary_groups' => [
        ['label' => 'By Department', 'sql' => 'dep.department_name'],
        ['label' => 'By Status', 'sql' => "IF(u.is_active = 1, 'Active', 'Deactivated')"],
    ],

    // ------------------------------------------------------------------
    // Detail panel.
    // ------------------------------------------------------------------
    'detail' => function (mysqli $conn, int $id) use ($scheduleLabels): ?array {
        $stmt = $conn->prepare(
            "SELECT u.user_id, u.first_name, u.last_name, u.email, u.phone_number, u.sex,
                    u.is_active, u.created_at, dep.department_name, dep.is_active AS dept_active
             FROM users u
             LEFT JOIN departments dep ON dep.department_id = u.department_id
             WHERE u.user_id = ? AND u.role = 'doctor' AND u.archived_at IS NULL
             LIMIT 1"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $doc = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$doc) return null;

        $today = date('Y-m-d');
        $eff = resolve_effective_schedule($conn, $id, $today);
        $fmtTime = fn($t) => $t ? date('g:i A', strtotime($t)) : null;
        $todayLine = $scheduleLabels[$eff['calendar_status']][0];
        if ($eff['on_duty'] && $eff['start']) {
            $todayLine .= ' · ' . $fmtTime($eff['start']) . ' – ' . $fmtTime($eff['end']);
        }
        if ($eff['reason']) {
            $todayLine .= ' (' . $eff['reason'] . ')';
        }

        // Published weekly pattern (active rows only).
        $days = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
        $weekly = [];
        $stmt = $conn->prepare(
            "SELECT day_of_week, start_time, end_time, max_patients, effective_from, effective_to
             FROM doctor_weekly_schedules
             WHERE doctor_id = ? AND status = 'active'
             ORDER BY day_of_week ASC, effective_from ASC"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $weekly[] = [
                $days[(int) $r['day_of_week']] ?? (string) $r['day_of_week'],
                $fmtTime($r['start_time']) . ' – ' . $fmtTime($r['end_time']),
                (string) (int) $r['max_patients'],
                date('M j, Y', strtotime($r['effective_from']))
                    . ' – ' . ($r['effective_to'] ? date('M j, Y', strtotime($r['effective_to'])) : 'open-ended'),
            ];
        }
        $stmt->close();

        // Upcoming exceptions.
        $overrides = [];
        $stmt = $conn->prepare(
            "SELECT override_date, status, start_time, end_time, reason
             FROM doctor_schedule_overrides
             WHERE doctor_id = ? AND override_date >= CURDATE()
             ORDER BY override_date ASC LIMIT 8"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $hours = $r['start_time'] ? $fmtTime($r['start_time']) . ' – ' . $fmtTime($r['end_time']) : null;
            $overrides[] = [
                date('M j, Y', strtotime($r['override_date'])),
                ucwords(str_replace('_', ' ', $r['status'])),
                $hours,
                $r['reason'],
            ];
        }
        $stmt->close();

        // Appointment workload.
        $stmt = $conn->prepare(
            "SELECT COUNT(*) AS total,
                    SUM(a.status = 'completed') AS completed,
                    SUM(a.status = 'no_show') AS no_shows,
                    SUM(a.status = 'cancelled') AS cancelled,
                    SUM(a.status IN ('pending','confirmed') AND a.slot_start >= NOW()) AS upcoming,
                    SUM(DATE(a.slot_start) = CURDATE() AND a.status IN ('pending','confirmed','completed')) AS today_count
             FROM appointments a WHERE a.doctor_id = ?"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stats = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        // Today's queue.
        $queue = [];
        $stmt = $conn->prepare(
            "SELECT a.slot_start, a.status, CONCAT(p.first_name, ' ', p.last_name) AS patient
             FROM appointments a JOIN users p ON p.user_id = a.patient_id
             WHERE a.doctor_id = ? AND DATE(a.slot_start) = CURDATE()
             ORDER BY a.slot_start ASC"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $queue[] = [date('g:i A', strtotime($r['slot_start'])), $r['patient'], ucwords(str_replace('_', ' ', $r['status']))];
        }
        $stmt->close();

        // Patients this doctor is currently attending as confinement doctor.
        $confined = [];
        $stmt = $conn->prepare(
            "SELECT f.date_confined, f.room_location, f.clinical_status,
                    CONCAT(p.first_name, ' ', p.last_name) AS patient
             FROM confinements f JOIN users p ON p.user_id = f.patient_id
             WHERE f.attending_doctor_id = ? AND f.discharge_date IS NULL
             ORDER BY f.date_confined ASC"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $confined[] = [date('M j, Y', strtotime($r['date_confined'])), $r['patient'], $r['room_location'], ucfirst($r['clinical_status'])];
        }
        $stmt->close();

        return [
            'title'    => 'Dr. ' . trim($doc['first_name'] . ' ' . $doc['last_name']),
            'subtitle' => $doc['department_name'] ?: 'No department',
            'badge'    => (int) $doc['is_active']
                ? ['label' => 'Active', 'tone' => 'teal']
                : ['label' => 'Deactivated', 'tone' => 'gray'],
            'facts'    => [
                ['Department', $doc['department_name']],
                ['Today', $todayLine],
                ['Appointments today', (string) (int) $stats['today_count']],
                ['Upcoming', (string) (int) $stats['upcoming']],
            ],
            'sections' => [
                ['title' => 'Today', 'rows' => [
                    [date('M j, Y', strtotime($today)), $todayLine],
                    ['Appointments today', (string) (int) $stats['today_count']],
                    ['Source', ucfirst($eff['source'])],
                ]],
                ['title' => 'Contact', 'rows' => [
                    ['Email', $doc['email']],
                    ['Phone', $doc['phone_number']],
                    ['Department', $doc['department_name']
                        . ($doc['department_name'] !== null && !(int) $doc['dept_active'] ? ' (inactive)' : '')],
                    ['Added', date('M j, Y', strtotime($doc['created_at']))],
                ]],
                ['title' => 'Appointment Totals', 'rows' => [
                    ['All appointments', (string) (int) $stats['total']],
                    ['Completed', (string) (int) $stats['completed']],
                    ['No-shows', (string) (int) $stats['no_shows']],
                    ['Cancelled', (string) (int) $stats['cancelled']],
                    ['Upcoming', (string) (int) $stats['upcoming']],
                ]],
                ['title' => "Today's Queue", 'empty' => 'No appointments today.',
                    'table' => ['headers' => ['Time', 'Patient', 'Status'], 'rows' => $queue]],
                ['title' => 'Published Weekly Schedule', 'empty' => 'No active weekly schedule published.',
                    'table' => ['headers' => ['Day', 'Hours', 'Max', 'Effective'], 'rows' => $weekly]],
                ['title' => 'Upcoming Schedule Exceptions', 'empty' => 'No upcoming overrides.',
                    'table' => ['headers' => ['Date', 'Type', 'Hours', 'Reason'], 'rows' => $overrides]],
                ['title' => 'Currently Confined Patients', 'empty' => 'No confined patients under this doctor.',
                    'table' => ['headers' => ['Admitted', 'Patient', 'Room', 'Condition'], 'rows' => $confined]],
            ],
            'link' => ['label' => 'Open in Doctor Schedules', 'href' => 'doctor-schedule.php?doctor_id=' . (int) $doc['user_id']],
        ];
    },
];

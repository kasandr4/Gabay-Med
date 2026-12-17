<?php
// doctor/includes/records/my-patients.php
// "My Patients" - the default view of Appointment History in the DOCTOR
// portal (2026-09-25).
//
// One row per PATIENT who has had at least one appointment with the
// logged-in doctor - each patient once, however many visits - with how
// many times they've been seen by this doctor, the last visit and the
// next booked appointment. The per-appointment list is still there as the
// "All Visits" tab (appointment-visits.php, doctor/includes/records/
// appointments.php), and My Reports / the dashboard's No-Shows card keep
// counting APPOINTMENTS through that module, unchanged.
//
// Built on the admin portal's Patients module (admin/includes/records/
// patients.php) so it keeps the same filters, drawer and report layout.
//
// SCOPE (server-side, like the All Visits module):
//   * base_where requires an appointment with this doctor. base_where is
//     applied by al_where() to every list, count, metric card and report
//     query, so no other doctor's patient can appear. The doctor id is
//     cast to int before it goes into the SQL; no session doctor matches
//     nothing.
//   * detail() refuses (-> 404) a patient who has never had an appointment
//     with this doctor, and its appointment table lists only this doctor's
//     visits. Patient Records stays hospital-wide on purpose (a doctor may
//     look up any patient there) - that page is unchanged.
//
// "Visits" counts COMPLETED appointments with this doctor. "Last visit" is
// the latest completed one; "Next appointment" the earliest pending or
// confirmed one from now on. The page's date range applies to Last Visit.

$doctorId = (int) ($_SESSION['user_id'] ?? 0);
$doctorName = trim('Dr. ' . ($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));

$def = require __DIR__ . '/../../../admin/includes/records/patients.php';

$def['key'] = 'my-patients';
$def['title'] = 'Patients'; // engine text: "Showing 1-25 of 173 patients", "List of All Patients - Dr. X"
$def['singular'] = 'Patient';
$def['page'] = 'appointment-history.php';
$def['report_scope'] = $doctorName;

$mine = "ma.patient_id = u.user_id AND ma.doctor_id = {$doctorId}";
$visitCount = "(SELECT COUNT(*) FROM appointments ma WHERE {$mine} AND ma.status = 'completed')";
$lastVisit = "(SELECT MAX(ma.slot_start) FROM appointments ma WHERE {$mine} AND ma.status = 'completed')";
$nextAppt = "(SELECT MIN(ma.slot_start) FROM appointments ma WHERE {$mine}
              AND ma.status IN ('pending', 'confirmed') AND ma.slot_start >= NOW())";

$def['base_where'][] = $doctorId > 0
    ? "EXISTS (SELECT 1 FROM appointments ma WHERE {$mine})"
    : '1 = 0';

// Date range = when you last saw them (instead of date registered).
$def['date_column'] = $lastVisit;
$def['date_label'] = 'Last Visit';

$def['search']['placeholder'] = 'Search patient name, phone, email, PhilHealth or patient ID...';

// "Priority" is called Classification in the doctor portal (2026-12-05): the
// filter, the column and the report breakdown. The values are unchanged.
$def['filters']['priority']['label'] = 'Classification';
$def['filters']['priority']['all_label'] = 'All Classifications';
foreach ($def['summary_groups'] as &$sg) {
    if ($sg['label'] === 'By Priority Type' || $sg['label'] === 'By Classification') {
        $sg['label'] = 'By Classification';
    }
}
unset($sg);

// ---- Columns --------------------------------------------------------------
$keep = ['patient_id', 'name', 'age', 'sex', 'priority', 'contact', 'status'];
$columns = [];
foreach ($def['columns'] as $c) {
    if (in_array($c['key'], $keep, true)) {
        $columns[$c['key']] = $c;
    }
}
if (isset($columns['priority'])) {
    $columns['priority']['label'] = 'Classification';
}
$def['columns'] = array_values(array_filter([
    $columns['patient_id'] ?? null,
    $columns['name'] ?? null,
    $columns['age'] ?? null,
    $columns['sex'] ?? null,
    $columns['priority'] ?? null,
    $columns['contact'] ?? null,
    ['key' => 'visits',     'label' => 'Visits',           'sql' => $visitCount, 'type' => 'number'],
    ['key' => 'last_visit', 'label' => 'Last Visit',       'sql' => $lastVisit, 'type' => 'date'],
    ['key' => 'next_appt',  'label' => 'Next Appointment', 'sql' => $nextAppt, 'type' => 'date'],
    $columns['status'] ?? null,
]));

// ---- Filters: the admin ones + "has an upcoming appointment with me" ------
$def['filters']['upcoming'] = [
    'label'     => 'Next Appointment',
    'all_label' => 'Any',
    'type'      => 'select',
    'options'   => ['yes' => 'Has an upcoming appointment with me', 'no' => 'No upcoming appointment'],
    'where'     => fn($v) => [
        ($v === 'yes' ? '' : 'NOT ') . "EXISTS (SELECT 1 FROM appointments ma WHERE {$mine}
                                AND ma.status IN ('pending', 'confirmed') AND ma.slot_start >= NOW())",
        '',
        [],
    ],
];

// ---- Age range (2026-12-05): "from 12 to 15" instead of Minors / Adults ----
// Two number filters that the grid toolbar draws as ONE "Age range" cell.
// Age is whole years today; a patient with no birthdate never matches.
unset($def['filters']['age_group']);
$ageSql = 'u.birthdate IS NOT NULL AND TIMESTAMPDIFF(YEAR, u.birthdate, CURDATE())';
$def['filters']['age_from'] = [
    'label' => 'Age from',
    'group' => 'age',
    'group_label' => 'Age range',
    'placeholder' => 'From',
    'type' => 'number',
    'min' => 0,
    'max' => 120,
    'where' => fn($v) => ["{$ageSql} >= ?", 'i', [(int) $v]],
];
$def['filters']['age_to'] = [
    'label' => 'Age to',
    'group' => 'age',
    'placeholder' => 'To',
    'type' => 'number',
    'min' => 0,
    'max' => 120,
    'where' => fn($v) => ["{$ageSql} <= ?", 'i', [(int) $v]],
];
// Filter order = the order the toolbar draws them in.
$filterOrder = ['status', 'confinement', 'priority', 'age_from', 'age_to', 'sex', 'upcoming'];
$orderedFilters = [];
foreach ($filterOrder as $k) {
    if (isset($def['filters'][$k])) {
        $orderedFilters[$k] = $def['filters'][$k];
    }
}
$def['filters'] = $orderedFilters + $def['filters'];

// ---- Sorting: most recently seen first -----------------------------------
$def['default_sort'] = "{$lastVisit} IS NULL, {$lastVisit} DESC, u.last_name ASC";
$def['sorts'] = [
    'next'      => ['label' => 'Next appointment soonest', 'sql' => "{$nextAppt} IS NULL, {$nextAppt} ASC"],
    'visits'    => ['label' => 'Most visits', 'sql' => "{$visitCount} DESC, u.last_name ASC"],
    'name_asc'  => ['label' => 'Name (A–Z)', 'sql' => 'u.last_name ASC, u.first_name ASC'],
    'name_desc' => ['label' => 'Name (Z–A)', 'sql' => 'u.last_name DESC, u.first_name DESC'],
];

// ---- Cards ----------------------------------------------------------------
$def['metrics'] = [
    ['key' => 'total',    'label' => 'My Patients', 'preset' => [], 'accent' => 'teal', 'icon' => 'users'],
    ['key' => 'upcoming', 'label' => 'With Upcoming Appointment', 'preset' => ['upcoming' => 'yes'], 'accent' => 'blue', 'icon' => 'calendar'],
    ['key' => 'month',    'label' => 'Seen This Month', 'preset' => ['range' => 'month', 'month' => date('Y-m')], 'accent' => 'green', 'icon' => 'check'],
    ['key' => 'confined', 'label' => 'Currently Confined', 'preset' => ['confinement' => 'current'], 'accent' => 'purple', 'icon' => 'bed'],
    ['key' => 'priority', 'label' => 'Special Classification', 'preset' => ['priority' => 'any'], 'accent' => 'amber', 'icon' => 'user'],
];

// ---- Pop-up: only my patients, only my visits -----------------------------
$adminDetail = $def['detail'];
$def['detail'] = function (mysqli $conn, int $id) use ($adminDetail, $doctorId): ?array {
    if ($doctorId <= 0) {
        return null;
    }
    $stmt = $conn->prepare('SELECT 1 FROM appointments WHERE patient_id = ? AND doctor_id = ? LIMIT 1');
    $stmt->bind_param('ii', $id, $doctorId);
    $stmt->execute();
    $mineRow = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    if (!$mineRow) {
        return null;
    }

    // The admin pop-up with the doctor-only options: no Attending Doctors
    // section, and the first tab ("Visits With Me") lists only this doctor's
    // visits (2026-10-30; this used to swap the old "Recent Appointments"
    // section here).
    $detail = $adminDetail($conn, $id, ['hide_doctors' => true, 'for_doctor' => $doctorId, 'show_id' => true]);
    if ($detail === null) {
        return null;
    }

    // Button to the same patient's rows on the All Visits tab (searched by
    // phone number - unique per account, unlike names).
    $stmt = $conn->prepare('SELECT phone_number FROM users WHERE user_id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $phone = $stmt->get_result()->fetch_assoc()['phone_number'] ?? '';
    $stmt->close();
    if ($phone !== '') {
        $detail['link'] = [
            'href' => 'appointment-visits.php?' . http_build_query(['q' => $phone]),
            'label' => 'See your visits with this patient',
        ];
    }

    return $detail;
};

return $def;

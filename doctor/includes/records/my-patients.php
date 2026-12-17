<?php
// doctor/includes/records/my-patients.php
// "My Patients" - the default view of Appointment History in the DOCTOR
// portal (2026-09-25).
//
// One row per PATIENT the logged-in doctor has CONSULTED (at least one
// completed appointment with them; 2026-12-15 - patients who only booked,
// cancelled or didn't show are left out) - each patient once, with how
// many times they've been seen by this doctor, the last visit and the
// next booked appointment. Since 2026-12-15 this is the only view of
// Appointment History (no tabs); the per-appointment list
// (appointment-visits.php, doctor/includes/records/appointments.php) is
// only opened from My Reports and the dashboard's No Shows links.
//
// Built on the admin portal's Patients module (admin/includes/records/
// patients.php) so it keeps the same filters, drawer and report layout.
//
// SCOPE (server-side, like the All Visits module):
//   * base_where requires a completed appointment with this doctor. base_where is
//     applied by al_where() to every list, count, metric card and report
//     query, so no other doctor's patient can appear. The doctor id is
//     cast to int before it goes into the SQL; no session doctor matches
//     nothing.
//   * detail() refuses (-> 404) a patient this doctor has never consulted, and its appointment table lists only this doctor's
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
    ? "EXISTS (SELECT 1 FROM appointments ma WHERE {$mine} AND ma.status = 'completed')"
    : '1 = 0';

// Date range = when you last saw them (instead of date registered).
$def['date_column'] = $lastVisit;
$def['date_label'] = 'Last Visit';

$def['search']['placeholder'] = 'Search patient name, phone, email, PhilHealth or patient ID...';

// (Classification and the age range come from the admin Patients module, 2026-12-05.)

// ---- Columns --------------------------------------------------------------
$keep = ['patient_id', 'name', 'age', 'sex', 'priority', 'contact', 'status'];
$columns = [];
foreach ($def['columns'] as $c) {
    if (in_array($c['key'], $keep, true)) {
        $columns[$c['key']] = $c;
    }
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

// No-show (2026-12-15): a consulted patient who also missed at least one
// appointment with me. Backs the "No Shows" card.
$def['filters']['noshow'] = [
    'label'     => 'Missed Appointments',
    'all_label' => 'Any',
    'type'      => 'select',
    'options'   => ['yes' => 'Missed an appointment with me', 'no' => 'Never missed one'],
    'where'     => fn($v) => [
        ($v === 'yes' ? '' : 'NOT ') . "EXISTS (SELECT 1 FROM appointments ma WHERE {$mine} AND ma.status = 'no_show')",
        '',
        [],
    ],
];

// New patient (2026-12-15): first consultation with me in this calendar
// month. Backs the "New This Month" card.
$def['filters']['new'] = [
    'label'     => 'First Visit',
    'all_label' => 'Any',
    'type'      => 'select',
    'options'   => ['month' => 'First seen by me this month'],
    'where'     => fn($v) => [
        "(SELECT MIN(ma.slot_start) FROM appointments ma WHERE {$mine} AND ma.status = 'completed')
            >= DATE_FORMAT(CURDATE(), '%Y-%m-01')",
        '',
        [],
    ],
];

// ---- Filter order (2026-12-05) ----
// Filter order = the order the toolbar draws them in.
$filterOrder = ['status', 'confinement', 'priority', 'age_from', 'age_to', 'sex', 'upcoming', 'noshow', 'new'];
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
    ['key' => 'new',      'label' => 'New This Month', 'preset' => ['new' => 'month'], 'accent' => 'blue', 'icon' => 'user'],
    ['key' => 'month',    'label' => 'Seen This Month', 'preset' => ['range' => 'month', 'month' => date('Y-m')], 'accent' => 'green', 'icon' => 'check'],
    ['key' => 'confined', 'label' => 'Currently Confined', 'preset' => ['confinement' => 'current'], 'accent' => 'purple', 'icon' => 'bed'],
    ['key' => 'noshow',   'label' => 'No Shows', 'preset' => ['noshow' => 'yes'], 'accent' => 'red', 'icon' => 'x'],
];

// ---- Pop-up: only my patients, only my visits -----------------------------
$adminDetail = $def['detail'];
$def['detail'] = function (mysqli $conn, int $id) use ($adminDetail, $doctorId): ?array {
    if ($doctorId <= 0) {
        return null;
    }
    $stmt = $conn->prepare("SELECT 1 FROM appointments WHERE patient_id = ? AND doctor_id = ? AND status = 'completed' LIMIT 1");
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

    // (No "Open these visits in All Visits" button since 2026-12-15: the
    // pop-up's Visits With Me tab already lists them.)

    return $detail;
};

return $def;

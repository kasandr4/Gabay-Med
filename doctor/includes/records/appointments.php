<?php
// doctor/includes/records/appointments.php
// Appointment History module for the DOCTOR portal - 2026-09-23.
//
// Same layout and detail as the admin portal's Appointment Records
// (admin/includes/records/appointments.php is loaded and reused as-is),
// with ONE hard difference: every query is scoped to appointments booked
// with the logged-in doctor (appointments.doctor_id = session user).
// Only the admin portal can see every doctor's appointments.
//
// HOW THE SCOPE IS ENFORCED (server-side, not just hidden UI):
//   * base_where gets "a.doctor_id = <session doctor>". base_where is
//     applied by al_where() to EVERY query the engine runs - the list, the
//     result count, each metric card, the report rows and the report
//     summary - so none of them can include another doctor's appointment.
//     The id is cast to int before it is placed in the SQL.
//   * detail() is wrapped: it first checks the appointment belongs to this
//     doctor and returns null (-> 404 "not found") otherwise, so probing
//     appointment ids through records-actions.php reveals nothing.
//
// Everything that only makes sense across several doctors is removed:
// the Doctor filter, the Doctor column, the doctor-name search, the
// "Doctor (A-Z)" sort and the "By Doctor" report breakdown.

$doctorId = (int) ($_SESSION['user_id'] ?? 0);
$doctorName = trim('Dr. ' . ($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));

$def = require __DIR__ . '/../../../admin/includes/records/appointments.php';

// The Visit List page (was the "All Visits" tab until 2026-12-15) - the
// default tab (appointment-history.php) is now the one-row-per-patient
// "My Patients" list (doctor/includes/records/my-patients.php).
$def['page'] = 'appointment-visits.php';

// No session doctor -> match nothing rather than everything.
$def['base_where'][] = $doctorId > 0 ? 'a.doctor_id = ' . $doctorId : '1 = 0';

// Shown on the printed report title, e.g. "List of All Appointments - Dr. Ana Cruz".
$def['report_scope'] = $doctorName;

// --- Drop the cross-doctor pieces ------------------------------------------
unset($def['filters']['doctor'], $def['sorts']['doctor']);

$def['columns'] = array_values(array_filter(
    $def['columns'],
    fn($c) => $c['key'] !== 'doctor'
));

$def['search']['cols'] = array_values(array_filter(
    $def['search']['cols'],
    fn($col) => strpos($col, 'd.first_name') === false
));
$def['search']['placeholder'] = 'Search patient, department, symptoms or appointment ID...';

$def['summary_groups'] = array_values(array_filter(
    $def['summary_groups'],
    fn($g) => $g['label'] !== 'By Doctor'
));

// --- Ownership check in front of the admin detail panel ------------------
$adminDetail = $def['detail'];
$def['detail'] = function (mysqli $conn, int $id) use ($adminDetail, $doctorId): ?array {
    if ($doctorId <= 0) {
        return null;
    }
    $stmt = $conn->prepare('SELECT 1 FROM appointments WHERE appointment_id = ? AND doctor_id = ? LIMIT 1');
    $stmt->bind_param('ii', $id, $doctorId);
    $stmt->execute();
    $owned = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    if (!$owned) {
        return null;
    }
    return $adminDetail($conn, $id);
};

return $def;

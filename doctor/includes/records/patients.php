<?php
// doctor/includes/records/patients.php
// Patient Records module for the DOCTOR portal - 2026-09-23.
//
// This is deliberately NOT a separate definition: it loads the admin
// portal's module (admin/includes/records/patients.php) and only changes
// the page it lives on. So the doctor's Patient Records page has exactly
// the admin layout - same metric cards, search, filters, date range,
// columns, detail drawer and report - and any future change to the admin
// module shows up here automatically instead of drifting.
//
// Scope is unchanged from the old doctor page: hospital-wide, read-only
// (a doctor may look up any patient, as spec 2.7 always allowed). Only the
// Appointment History page is narrowed to the doctor's own appointments.

$def = require __DIR__ . '/../../../admin/includes/records/patients.php';

$def['page'] = 'patient-records.php';

// The pop-up layout is inherited from the admin module (detail_layout =>
// 'modal'), but "Attending Doctors" is admin-only: the doctor portal sees the
// patient's info and histories only (2026-10-30). 'show_id' adds the patient's
// sign-up ID scan (doctor/patient-id-file.php). Enforced on the server here,
// not by hiding it in the page.
$adminDetail = $def['detail'];
$def['detail'] = function (mysqli $conn, int $id) use ($adminDetail): ?array {
    return $adminDetail($conn, $id, ['hide_doctors' => true, 'show_id' => true]);
};

return $def;

<?php
// doctor/report-print.php
// Generate Report / Export PDF for the Doctor Portal's Patient Records and
// Appointment History pages (2026-09-23).
//
// The shared engine's result bar links to "report-print.php" relative to
// the page, so doctor pages land here. Rather than keep a second copy of
// the report template, this file checks the doctor role, tells the admin
// template which portal registry to use, and renders it. The template
// runs the SAME al_state()/al_where() as the list page, so the doctor
// appointments report inherits the "only my appointments" scope from the
// module's base_where - it can't print anyone else's.
//
// $AL_REPORT_PORTAL can only be set by PHP code (never from the request),
// and the admin template re-checks the role for whichever portal it's
// told, so this doesn't open admin reports to doctors.

require_once '../includes/auth_guard.php';
require_role('doctor');

$AL_REPORT_PORTAL = 'doctor';
require __DIR__ . '/../admin/report-print.php';

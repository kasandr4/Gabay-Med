<?php
// pharmacist/report-print.php
// Generate Report / Export PDF for the Pharmacist Portal's records pages -
// Inventory View, Expiry Tracking and Stock Issued (2026-09-24).
//
// Same approach as doctor/report-print.php: the shared engine's result bar
// links to "report-print.php" relative to the page, so pharmacist pages
// land here. This file checks the pharmacist role, tells the shared
// template (admin/report-print.php) which portal registry to use, and
// renders it - one letterhead and report layout for every portal.
//
// $AL_REPORT_PORTAL can only be set by PHP code (never from the request),
// and the template re-checks the role for whichever portal it's told, so
// this doesn't open admin reports to pharmacists: module keys resolve only
// in the 'pharmacist' registry (pharmacist/includes/records/ overrides,
// falling back to the admin definitions for keys it doesn't override).
require_once '../includes/auth_guard.php';
require_role('pharmacist');

$AL_REPORT_PORTAL = 'pharmacist';
require __DIR__ . '/../admin/report-print.php';

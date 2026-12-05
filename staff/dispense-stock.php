<?php
// staff/dispense-stock.php
//
// MERGED (2026-10-15): the reference-number page and the Prescription Queue
// are one page now - "Dispense Medicines" (staff/prescription-queue.php),
// which searches by patient name OR reference no. and can scan a QR.
// This file only sends old links / bookmarks there, keeping a typed
// reference number as the search.

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('inventory');

$ref = trim((string) ($_GET['reference_number'] ?? ''));
header('Location: prescription-queue.php' . ($ref !== '' ? '?q=' . rawurlencode($ref) : ''));
exit;

<?php
// staff/print-iar.php - IAR printout for the Storage Inspector (includes/iar_print.php).
require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('storage_inspector');
require_once '../config/db.php';
require_once '../includes/iar_print.php';
iar_render($conn, (int) ($_GET['id'] ?? 0));

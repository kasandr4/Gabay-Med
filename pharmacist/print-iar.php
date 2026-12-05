<?php
// pharmacist/print-iar.php - IAR printout (includes/iar_print.php).
require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/iar_print.php';
iar_render($conn, (int) ($_GET['id'] ?? 0));

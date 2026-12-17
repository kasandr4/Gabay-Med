<?php
// logout.php
// Destroys the session, logging the user out, then sends them back to the homepage.

require_once __DIR__ . '/includes/error_handler.php'; // crash page + error reference (2026-12-17)
require_once __DIR__ . '/includes/session.php'; // HttpOnly + SameSite cookie (2026-12-15)
gm_session_start();

// Capture who's signing out BEFORE session_unset() wipes it, so the audit
// entry below still knows the user's id/role. If there's no session (e.g.
// someone hits logout.php directly while already logged out), there's
// nothing to log.
$loggingOutUserId = $_SESSION['user_id'] ?? null;
$loggingOutRole    = $_SESSION['role'] ?? null;

session_unset();    // clear all session variables
session_destroy();  // destroy the session itself

if ($loggingOutUserId !== null && $loggingOutRole !== null) {
    require_once 'config/db.php';
    require_once 'includes/audit_log.php';
    write_audit_log($conn, (int) $loggingOutUserId, $loggingOutRole, 'logout', 'auth', 'Signed out.');
}

// "Log in as someone else" on the No access page (includes/error_pages.php)
// signs out and goes straight to the login page: ?next=login. Only that one
// value is accepted, so this can't send anyone to another site.
header('Location: ' . (($_GET['next'] ?? '') === 'login' ? 'login.php' : 'index.php'));
exit;

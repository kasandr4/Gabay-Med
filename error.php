<?php
// error.php
// The public error page (2026-12-17): page not found (404), no access (403),
// something went wrong (500) and temporarily unavailable (503).
//
// Apache shows it for its own errors through ErrorDocument in .htaccess -
// a mistyped address, the blocked folders (/docs/, /sql/, /includes/ ...),
// a denied file - and it can be opened directly as error.php?code=404.
// Apache's original status (REDIRECT_STATUS) wins over ?code=; an unknown
// code shows 404. No database, and the session is only read if one exists
// (includes/error_pages.php).

require_once __DIR__ . '/includes/error_pages.php';

$gmCode = (int) ($_SERVER['REDIRECT_STATUS'] ?? 0);
if (!in_array($gmCode, GM_ERROR_CODES, true)) {
    $gmCode = (int) ($_GET['code'] ?? 404);
}

gm_error_page($gmCode);

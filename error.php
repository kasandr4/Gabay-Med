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

require_once __DIR__ . '/includes/error_handler.php';
require_once __DIR__ . '/includes/error_pages.php';

$gmCode = (int) ($_SERVER['REDIRECT_STATUS'] ?? 0);
$gmFromApache = in_array($gmCode, GM_ERROR_CODES, true);
if (!$gmFromApache) {
    $gmCode = (int) ($_GET['code'] ?? 404);
}

// A real server error from Apache (not someone opening error.php?code=500):
// logged under a reference like a PHP crash, so the page can show it.
$gmOpts = [];
if ($gmFromApache && $gmCode === 500) {
    $gmOpts['ref'] = gm_error_log('Apache server error (500) before or outside PHP', '(apache)', 0);
}

gm_error_page($gmCode, $gmOpts);

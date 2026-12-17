<?php
// includes/session.php
// One place that starts the PHP session (security audit 2026-12-15,
// docs/security-audit-2026-12-15.md, finding 3). Before this every page
// called session_start() with PHP's defaults, so the PHPSESSID cookie had
// no HttpOnly (page scripts could read it) and no SameSite.
//
// The cookie now:
//   HttpOnly  - JavaScript can't read it, so an injected script can't
//               steal a signed-in session.
//   SameSite  - Lax: not sent with forms posted from other sites.
//   Secure    - only over HTTPS, when the site is served over HTTPS
//               (left off on http://localhost, or the cookie would never
//               be sent back).
// use_strict_mode refuses session ids the server didn't create.
//
// Usage: require_once __DIR__ . '/includes/session.php'; gm_session_start();

function gm_request_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 443) {
        return true;
    }
    return strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function gm_session_start(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'lifetime' => 0,          // ends when the browser closes
        'path'     => '/',
        'secure'   => gm_request_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

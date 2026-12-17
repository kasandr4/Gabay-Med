<?php
// includes/error_handler.php
// What happens when a page crashes (2026-12-17). Loaded first by
// includes/auth_guard.php, config/db.php and the public pages.
//
// An uncaught exception or a fatal error:
//   - gets a short reference, e.g. GM-1F3A (4 random hex digits);
//   - is written to the PHP error log under that reference: the error,
//     file, line, address and who was signed in (the values of token /
//     code / otp in the address are hidden);
//   - shows the "Something went wrong" page (includes/error_pages.php) with
//     the reference and the time, status 500. JSON endpoints (*-actions.php,
//     *-ajax.php, notifications_api.php ...) answer
//     {"success":false,"error":"Something went wrong. Reference GM-1F3A."}.
// Visitors never see file paths, SQL or stack traces: the page's output so
// far is buffered and thrown away, including PHP's own error text.
//
// display_errors: forced off when APP_ENV=production; locally PHP's own
// setting stays (warnings still show while developing - the full details of
// a crash are in the error log, under its reference).
//
// Pages that want their own wording for a failure can still set their own
// exception handler and call gm_error_report($e) for a logged reference.

if (defined('GM_ERROR_HANDLER')) {
    return;
}
define('GM_ERROR_HANDLER', true);

require_once __DIR__ . '/../config/env.php';

if (strtolower(trim((string) getenv('APP_ENV'))) === 'production') {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}

/** A fresh error reference, e.g. "GM-1F3A". */
function gm_error_ref(): string
{
    return 'GM-' . strtoupper(bin2hex(random_bytes(2)));
}

/** The request's address for the log, with secret values hidden. */
function gm_error_log_url(): string
{
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    $uri = preg_replace('/([?&](?:token|code|otp|password|pass)=)[^&#]*/i', '$1[hidden]', $uri);
    return trim(($_SERVER['REQUEST_METHOD'] ?? '') . ' ' . $uri);
}

/** Who was signed in, for the log. */
function gm_error_log_user(): string
{
    if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['user_id'])) {
        return 'user ' . (int) $_SESSION['user_id'] . ' (' . preg_replace('/[^a-z_]/', '', (string) ($_SESSION['role'] ?? '')) . ')';
    }
    return 'signed out';
}

/**
 * Writes one error to the PHP error log under a new reference and returns
 * the reference.
 */
function gm_error_log(string $what, string $file, int $line, string $trace = ''): string
{
    $ref = gm_error_ref();
    $msg = 'GabayMed ' . $ref . ': ' . $what . ' in ' . $file . ':' . $line
        . ' | ' . gm_error_log_url() . ' | ' . gm_error_log_user();
    if ($trace !== '') {
        $msg .= "\n" . $trace;
    }
    error_log($msg);
    return $ref;
}

/** Logs an exception and returns its reference. */
function gm_error_report(Throwable $e): string
{
    return gm_error_log(get_class($e) . ': ' . $e->getMessage(), $e->getFile(), $e->getLine(), $e->getTraceAsString());
}

/** True when the caller expects JSON back (fetch() endpoints). */
function gm_error_wants_json(): bool
{
    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if (preg_match('/(-actions?|-ajax|_api|_endpoint)\.php$/i', $script)) {
        return true;
    }
    foreach (headers_list() as $h) {
        if (stripos($h, 'content-type:') === 0 && stripos($h, 'json') !== false) {
            return true;
        }
    }
    $accept = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
    return stripos($accept, 'application/json') !== false && stripos($accept, 'text/html') === false;
}

/** Throws away what the page printed so far, then answers with the 500 page or JSON. */
function gm_error_respond(string $ref): void
{
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    if (gm_error_wants_json()) {
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: no-store');
        }
        echo json_encode(['success' => false, 'ok' => false, 'error' => 'Something went wrong. Reference ' . $ref . '.']);
        exit;
    }
    if (headers_sent()) {
        // Part of the page already reached the browser (a page that flushes
        // early): add a plain line instead of a second page.
        echo "\n" . '<p role="alert" style="font:600 15px/1.5 system-ui,sans-serif;padding:16px">Something went wrong. Reference ' . htmlspecialchars($ref, ENT_QUOTES, 'UTF-8') . '.</p>';
        exit;
    }
    try {
        require_once __DIR__ . '/error_pages.php';
        gm_error_page(500, ['ref' => $ref]);
    } catch (Throwable $e) {
        error_log('GabayMed ' . $ref . ': the error page itself failed: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        http_response_code(500);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Something went wrong. Reference ' . $ref . '.';
    }
    exit;
}

if (PHP_SAPI !== 'cli') {
    // Buffer the page so a crash half-way through can replace it cleanly.
    // Pages that send a file or flush early clear their buffers themselves
    // (excel_helper.php, forgot-password.php) and keep working.
    ob_start();

    set_exception_handler(function (Throwable $e) {
        gm_error_respond(gm_error_report($e));
    });

    register_shutdown_function(function () {
        $err = error_get_last();
        $fatal = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
        if (!$err || !($err['type'] & $fatal)) {
            return;
        }
        // The message of an uncaught exception that reached here is already
        // logged by the exception handler; this is for real fatal errors
        // (out of memory, a parse error in an include, a time limit).
        gm_error_respond(gm_error_log('PHP fatal error: ' . $err['message'], (string) $err['file'], (int) $err['line']));
    });
}

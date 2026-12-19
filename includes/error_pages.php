<?php
// includes/error_pages.php
// GabayMed's error pages (2026-12-17, docs/error-pages-draft.html): page not
// found (404), no access (403), something went wrong (500) and temporarily
// unavailable (503). One renderer, gm_error_page(), used by:
//   - error.php            Apache's ErrorDocument for 404 / 403 / 500 / 503
//                          (.htaccess), e.g. a mistyped address or /docs/
//   - the crash handler, config/db.php and require_role() (later phases)
//
// It never touches the database and never starts a session: it reads the
// session only when the browser already sent a session cookie, to choose
// the buttons (signed in: "Go to my Home"; signed out: "Go to the home
// page" and "Log in"). Links and assets use site_url(), because Apache shows
// this page under whatever address failed (e.g. /docs/x/y), where relative
// links would point at the wrong folder.

require_once __DIR__ . '/site_url.php';
require_once __DIR__ . '/hospital_info.php';
require_once __DIR__ . '/error_sign.php';

if (!function_exists('gm_error_page')) {
    define('GM_ERROR_CODES', [404, 403, 500, 503]);

    /**
     * The signed-in person, read from an existing session only.
     * @return array{signed_in: bool, role: string, staff_type: string, anes: bool}
     */
    function gm_error_session(): array
    {
        $out = ['signed_in' => false, 'role' => '', 'staff_type' => '', 'anes' => false];
        if (session_status() !== PHP_SESSION_ACTIVE) {
            if (headers_sent() || !isset($_COOKIE[session_name()]) || session_status() === PHP_SESSION_DISABLED) {
                return $out;
            }
            require_once __DIR__ . '/session.php';
            try {
                gm_session_start();
            } catch (Throwable $e) {
                return $out;
            }
            $read = $_SESSION ?? [];
            session_write_close();
        } else {
            $read = $_SESSION;
        }
        if (!empty($read['user_id']) && !empty($read['role'])) {
            $out = [
                'signed_in'  => true,
                'role'       => (string) $read['role'],
                'staff_type' => (string) ($read['staff_type'] ?? ''),
                // Set by doctor_portal_guard() (includes/doctor_portal.php).
                'anes'       => !empty($read['gm_is_anes']),
            ];
        }
        return $out;
    }

    /** Each role's Home, relative to the app folder (the same places login.php sends people). */
    function gm_role_home(string $role, string $staffType = '', bool $anes = false): string
    {
        switch ($role) {
            case 'patient':
                return 'patient/dashboard.php';
            case 'doctor':
                return $anes ? 'doctor/anes-home.php' : 'doctor/dashboard.php';
            case 'admin':
                return 'admin/dashboard.php';
            case 'pharmacist':
                return 'pharmacist/dashboard.php';
            case 'laboratory':
                return 'laboratory/queue.php';
            case 'staff':
                if ($staffType === 'inventory') {
                    return 'staff/dashboard.php';
                }
                if ($staffType === 'storage_inspector') {
                    return 'staff/inspector-dashboard.php';
                }
                return 'staff/front-desk-dashboard.php';
        }
        return 'index.php';
    }

    /** The address that failed, as a same-site path for "Try again" (never another site). */
    function gm_error_retry_url(): string
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        if ($uri === '' || $uri[0] !== '/' || strncmp($uri, '//', 2) === 0 || strpbrk($uri, "\\\r\n") !== false) {
            return site_url();
        }
        return $uri;
    }

    /** The page's words per code (copy from docs/error-pages-draft.html). */
    function gm_error_copy(int $code): array
    {
        $phone = hospital_info()['phone'];
        $copy = [
            404 => [
                'kind'  => 'Page not found',
                'title' => 'This page isn’t here.',
                'lede'  => 'The link may be old, or the address has a typo. Everything else in GabayMed is where it was.',
                'help'  => [
                    'Check the address for a typo.',
                    'If a GabayMed email or text sent you here, the link may have expired. Log in and find it from your Home.',
                    'Still stuck? Call the hospital at ' . $phone . '.',
                ],
            ],
            403 => [
                'kind'  => 'No access',
                'title' => 'This page isn’t for your account.',
                'lede'  => 'Your account can’t open this page. Each portal only shows what that role needs, so this keeps patient records safe.',
                'help'  => [
                    'If you need this page for your work, ask the administrator to check your account’s role.',
                    'Signed in on a shared computer? Log out when you’re done.',
                ],
            ],
            500 => [
                'kind'  => 'Something went wrong',
                'title' => 'That didn’t work.',
                'lede'  => 'GabayMed hit a problem while opening this page. Nothing you entered was lost unless the page said it was saved.',
                'help'  => [
                    'Wait a moment, then try again.',
                    'If it keeps happening, tell the administrator what you were doing and give them the reference below.',
                ],
            ],
            503 => [
                'kind'  => 'Temporarily unavailable',
                'title' => 'GabayMed is busy for a few minutes.',
                'lede'  => 'We can’t reach the records right now. Please try again in a few minutes. Your bookings and records are safe.',
                'help'  => [
                    'Coming for a booked visit? Go to the hospital as planned and show your reference number at the front desk.',
                    'For emergencies, go directly to the Emergency Room.',
                ],
            ],
        ];
        return $copy[$code] ?? $copy[404];
    }

    /**
     * The buttons for this code and this visitor: [[label, href, primary], ...].
     */
    function gm_error_buttons(int $code, array $who, string $retry): array
    {
        $home = $who['signed_in']
            ? ['Go to my Home', site_url(gm_role_home($who['role'], $who['staff_type'], $who['anes']))]
            : ['Go to the home page', site_url('index.php')];
        switch ($code) {
            case 403:
                return $who['signed_in']
                    ? [[$home[0], $home[1], true], ['Log in as someone else', site_url('logout.php?next=login'), false]]
                    : [[$home[0], $home[1], true], ['Log in', site_url('login.php'), false]];
            case 500:
                return [['Try again', $retry, true], [$home[0], $home[1], false]];
            case 503:
                return [['Try again', $retry, true]];
        }
        return $who['signed_in']
            ? [[$home[0], $home[1], true]]
            : [[$home[0], $home[1], true], ['Log in', site_url('login.php'), false]];
    }

    /**
     * Sends the status and shows the error page, then stops.
     *
     * @param int   $code 404, 403, 500 or 503 (anything else shows 404)
     * @param array $opts ref   => 'GM-1F3A' (500: the reference written to the error log)
     *                    time  => when it happened (defaults to now)
     *                    retry => the "Try again" address (defaults to the address that failed)
     */
    function gm_error_page(int $code, array $opts = []): void
    {
        if (!in_array($code, GM_ERROR_CODES, true)) {
            $code = 404;
        }
        $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

        if (!headers_sent()) {
            http_response_code($code);
            header('Content-Type: text/html; charset=UTF-8');
            header('Cache-Control: no-store');
            header('X-Robots-Tag: noindex');
            if ($code === 503) {
                header('Retry-After: 300');
            }
        }

        $who = gm_error_session();
        $copy = gm_error_copy($code);
        $btns = gm_error_buttons($code, $who, (string) ($opts['retry'] ?? gm_error_retry_url()));
        $brandHref = $who['signed_in'] ? site_url(gm_role_home($who['role'], $who['staff_type'], $who['anes'])) : site_url('index.php');
        $info = hospital_info();
        $css = __DIR__ . '/../assets/css/error-pages.css';

        $ref = '';
        if (!empty($opts['ref'])) {
            if (empty($opts['time'])) {
                $tz = date_default_timezone_get();
                date_default_timezone_set('Asia/Manila');
                $opts['time'] = date('M j, g:i A');
                date_default_timezone_set($tz);
            }
            $ref = '<p class="ep-ref">Reference: <code class="num">' . $h($opts['ref']) . '</code> · <span class="num">' . $h($opts['time']) . '</span></p>';
        }

        $buttons = '';
        foreach ($btns as [$label, $href, $primary]) {
            $buttons .= '<a class="ep-btn' . ($primary ? ' ep-btn-pri' : '') . '" href="' . $h($href) . '">' . $h($label) . '</a>';
        }
        $help = '';
        foreach ($copy['help'] as $line) {
            $help .= '<li>' . $h($line) . '</li>';
        }

        echo '<!DOCTYPE html>' . "\n"
            . '<html lang="en">' . "\n"
            . '<head>' . "\n"
            . '<meta charset="UTF-8">' . "\n"
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">' . "\n"
            . '<meta name="robots" content="noindex">' . "\n"
            . '<title>' . $h($copy['kind']) . ' · GabayMed</title>' . "\n"
            . '<link rel="icon" type="image/png" href="' . $h(site_url('logo-icon.png')) . '">' . "\n"
            . '<link rel="stylesheet" href="' . $h(site_url('assets/css/error-pages.css') . '?v=' . (int) @filemtime($css)) . '">' . "\n"
            . '</head>' . "\n"
            . '<body class="ep-body">' . "\n"
            . '<div class="ep">' . "\n"
            . '  <header class="ep-top">' . "\n"
            . '    <a class="ep-brand" href="' . $h($brandHref) . '"><img src="' . $h(site_url('logo-icon.png')) . '" alt="" width="34" height="34">GabayMed</a>' . "\n"
            . ($who['signed_in'] ? '' : '    <nav aria-label="Main"><a class="ep-login" href="' . $h(site_url('login.php')) . '">Log in</a></nav>' . "\n")
            . '  </header>' . "\n"
            . '  <main class="ep-main">' . "\n"
            . '    <div class="ep-text">' . "\n"
            . '      <p class="ep-code"><span>' . $h($copy['kind']) . '</span> <b class="num">' . $code . '</b></p>' . "\n"
            . '      <h1>' . $h($copy['title']) . '</h1>' . "\n"
            . '      <p class="ep-lede">' . $h($copy['lede']) . '</p>' . "\n"
            . '      <div class="ep-btns">' . $buttons . '</div>' . "\n"
            . '      <div class="ep-help">' . "\n"
            . '        <h2>What you can do</h2>' . "\n"
            . '        <ul>' . $help . '</ul>' . "\n"
            . ($ref !== '' ? '        ' . $ref . "\n" : '')
            . '      </div>' . "\n"
            . '    </div>' . "\n"
            . '    <div class="ep-art"><div class="es-wrap">' . gm_error_sign($code) . '</div></div>' . "\n"
            . '  </main>' . "\n"
            . '  <footer class="ep-foot">' . "\n"
            . '    <span>' . $h($info['name']) . ' · <span class="num">' . $h($info['phone']) . '</span></span>' . "\n"
            . '    <span>For emergencies, go directly to the Emergency Room.</span>' . "\n"
            . '  </footer>' . "\n"
            . '</div>' . "\n"
            . '</body>' . "\n"
            . '</html>' . "\n";
        exit;
    }
}

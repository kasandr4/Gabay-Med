<?php
require_once __DIR__ . '/favicon.php';
require_once __DIR__ . '/error_pages.php';
// includes/not_found.php
//
// A friendly "can't open this" page (2026-10-16, panel revisions - cleanup
// #19). Lab result pages, print pages and file links used to answer a bad
// or old link with a bare line of text ("Lab request not found.") on a blank
// white page, with no way back. gm_not_found() shows the same message as a
// proper GabayMed page and keeps the HTTP status (404 / 409).
//
// 2026-12-17 (docs/error-pages-draft.html, "In a portal"): the card now sits
// inside the caller's portal - its sidebar and phone top bar - so the person
// can carry on from where they are. Teal search icon for 404, amber clock
// for 409 ("Nothing to print yet"). An optional details list says what was
// asked for, e.g. [['You asked for', 'LR-0099']]. Callers live directly in
// a portal folder (doctor/, laboratory/, patient/, pharmacist/ ...); without
// a database connection or outside a portal the card shows on its own page.

/**
 * @param string $title    Short heading, e.g. "Lab request not found"
 * @param string $message  One or two plain sentences: what happened, what to do
 * @param array  $links    [[label, href, primary?], ...] - first is the main button
 * @param int    $status   HTTP status (404 not found, 409 not ready yet)
 * @param array  $details  [[label, value], ...] - optional, shown under the message
 */
function gm_not_found(string $title, string $message, array $links = [], int $status = 404, array $details = []): void
{
    // Whatever the page buffered so far is dropped; a fresh buffer lets the
    // crash handler (includes/error_handler.php) still replace this page.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    ob_start();
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store');
    }

    $card = gm_not_found_card($title, $message, $links, $status, $details);
    $shell = gm_not_found_shell($title, $card);
    echo $shell !== '' ? $shell : gm_not_found_solo($title, $card);
    exit;
}

/** The card itself: icon, title, message, details, buttons. */
function gm_not_found_card(string $title, string $message, array $links, int $status, array $details): string
{
    $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $wait = $status === 409;
    $icon = $wait
        ? '<circle cx="12" cy="12" r="10"></circle><path d="M12 6v6l4 2"></path>'
        : '<circle cx="11" cy="11" r="8"></circle><path d="m21 21-4.3-4.3M8 11h6"></path>';

    $out = '<section class="gmnf" aria-labelledby="gmnfTitle">'
        . '<div class="gmnf-ic' . ($wait ? ' gmnf-ic-wait' : '') . '" aria-hidden="true"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $icon . '</svg></div>'
        . '<div class="gmnf-body">'
        . '<h1 id="gmnfTitle">' . $h($title) . '</h1>'
        . '<p>' . $h($message) . '</p>';
    if ($details) {
        $out .= '<dl class="gmnf-dl">';
        foreach ($details as $d) {
            $out .= '<dt>' . $h($d[0] ?? '') . '</dt><dd class="num">' . $h($d[1] ?? '') . '</dd>';
        }
        $out .= '</dl>';
    }
    if ($links) {
        $out .= '<div class="ep-btns gmnf-btns">';
        foreach ($links as $i => $l) {
            $primary = $l[2] ?? ($i === 0);
            $out .= '<a class="ep-btn' . ($primary ? ' ep-btn-pri' : '') . '" href="' . $h($l[1] ?? '') . '">' . $h($l[0] ?? '') . '</a>';
        }
        $out .= '</div>';
    }
    return $out . '</div></section>';
}

/** Where a page sits in its portal: [breadcrumb label, sidebar key]. */
function gm_not_found_place(string $portal, string $page): array
{
    $map = [
        'doctor'     => ['Lab results', 'dashboard'],
        'laboratory' => ['Lab results', 'queue'],
        'patient'    => ['Laboratory', 'lab-orders'],
    ];
    if ($portal === 'pharmacist' && $page === 'print-rpci.php') {
        return ['Inventory Count', 'inventory-count'];
    }
    return $map[$portal] ?? ['', ''];
}

/**
 * The card inside the caller's portal shell (sidebar + phone top bar), or ''
 * when that isn't possible (no signed-in session, no database connection,
 * not a portal page, or the sidebar failed).
 */
function gm_not_found_shell(string $title, string $card): string
{
    $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $conn = $GLOBALS['conn'] ?? null;
    $script = (string) ($_SERVER['SCRIPT_FILENAME'] ?? '');
    $dir = realpath(dirname($script));
    $root = realpath(__DIR__ . '/..');
    $portal = $dir !== false ? basename($dir) : '';
    $portals = ['admin', 'doctor', 'laboratory', 'patient', 'pharmacist', 'staff'];
    if (!($conn instanceof mysqli) || empty($_SESSION['user_id']) || $dir === false || dirname($dir) !== $root
        || !in_array($portal, $portals, true) || !is_file($dir . '/includes/sidebar.php')) {
        return '';
    }

    [$crumb, $activeKey] = gm_not_found_place($portal, basename($script));
    $current_page = $activeKey; // staff-side sidebars
    $active_page = $activeKey;  // patient sidebar
    $who = gm_error_session();
    $home = site_url(gm_role_home($who['role'], $who['staff_type'], $who['anes']));
    $v = fn($f) => '?v=' . (int) @filemtime(__DIR__ . '/../assets/css/' . $f);

    if ($portal === 'patient') {
        $css = ['dashboard.css', 'patient-portal.css'];
    } else {
        $css = ['doctor-dashboard.css'];
        if ($portal === 'admin') {
            $css[] = 'admin-dashboard.css';
        } elseif ($portal === 'pharmacist') {
            $css[] = 'pharmacist-dashboard.css';
        }
    }
    $css[] = 'error-pages.css';

    ob_start();
    try {
        include $dir . '/includes/sidebar.php';
        $sidebar = ob_get_clean();
    } catch (Throwable $e) {
        ob_end_clean();
        error_log('GabayMed gm_not_found: sidebar failed: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        return '';
    }

    $head = '<!DOCTYPE html>' . "\n" . '<html lang="en">' . "\n" . '<head>' . "\n"
        . gm_favicon_tag()
        . '<meta charset="UTF-8">' . "\n"
        . '<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">' . "\n"
        . '<meta name="robots" content="noindex">' . "\n"
        . '<title>' . $h($title) . ' - GabayMed</title>' . "\n";
    foreach ($css as $f) {
        $head .= '<link rel="stylesheet" href="../assets/css/' . $h($f . ($f === 'error-pages.css' ? $v($f) : '')) . '">' . "\n";
    }
    $crumbHtml = '<p class="gmnf-crumb"><a href="' . $h($home) . '">Home</a>' . ($crumb !== '' ? ' / ' . $h($crumb) : '') . '</p>';

    if ($portal === 'patient') {
        return $head . '</head>' . "\n" . '<body>' . "\n"
            . '<div class="app-layout">' . $sidebar
            . '<main class="main-content pp-page">' . $crumbHtml . $card . '</main>'
            . '</div>' . "\n" . '</body>' . "\n" . '</html>' . "\n";
    }
    return $head . '</head>' . "\n" . '<body>' . "\n"
        . '<div class="app-shell">' . $sidebar
        . '<main class="main-content">' . $crumbHtml . $card . '</main>'
        . '</div>' . "\n"
        . '<script src="../assets/js/doctor-dashboard.js"></script>' . "\n"
        . '</body>' . "\n" . '</html>' . "\n";
}

/** The card on its own page (outside a portal, or no database). */
function gm_not_found_solo(string $title, string $card): string
{
    $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $css = __DIR__ . '/../assets/css/error-pages.css';
    return '<!DOCTYPE html>' . "\n" . '<html lang="en">' . "\n" . '<head>' . "\n"
        . gm_favicon_tag()
        . '<meta charset="UTF-8">' . "\n"
        . '<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">' . "\n"
        . '<meta name="robots" content="noindex">' . "\n"
        . '<title>' . $h($title) . ' - GabayMed</title>' . "\n"
        . '<link rel="stylesheet" href="' . $h(site_url('assets/css/error-pages.css') . '?v=' . (int) @filemtime($css)) . '">' . "\n"
        . '</head>' . "\n" . '<body class="ep-body">' . "\n"
        . '<main class="gmnf-solo">'
        . '<a class="ep-brand" href="' . $h(site_url('index.php')) . '"><img src="' . $h(site_url('logo-icon.png')) . '" alt="" width="34" height="34">GabayMed</a>'
        . $card
        . '</main>' . "\n" . '</body>' . "\n" . '</html>' . "\n";
}

<?php
// includes/sidebar_collapse.php
//
// Shared helpers behind every portal sidebar (pharmacist, admin, doctor, staff,
// laboratory and patient). Since 2026-12-13 the sidebar itself is drawn by
// includes/portal_sidebar.php (render_portal_sidebar()), with its look in
// assets/css/portal-sidebar.css and its behaviour in assets/js/portal-sidebar.js.
// This file keeps:
//   * sidebar_active_key() / sidebar_nav_keys(): which menu item is the
//     "current module" for a page (sub-pages highlight their module);
//   * sidebar_collapse_head(): the early script that applies the remembered
//     collapsed state (localStorage 'gm.sidebar' = 'collapsed' / 'expanded')
//     before the sidebar paints, so it doesn't flash open and snap shut.
//
// $family picks the desktop breakpoint, matching the portal's stylesheet:
//   'portal'  doctor / admin / pharmacist / staff / laboratory
//             (assets/css/doctor-dashboard.css; desktop = wider than 768px)
//   'patient' patient portal (assets/css/dashboard.css; desktop = wider than 900px)

if (!function_exists('sidebar_active_key')) {

    /**
     * Which nav item is the "current module" for this page.
     *
     * $keyToHref  nav key => href for every item the sidebar shows.
     * $current    the page's own $current_page / $active_page value.
     * $aliases    page value (or script name without .php) => nav key, for
     *             sub-pages that have no menu item of their own (a detail
     *             page, a history page reached from a module, ...).
     *
     * Order: exact key -> alias -> the page's own file name matching a menu
     * link -> alias by file name. Returns '' only for pages that truly
     * belong to no menu item, so a module is always highlighted - also in
     * the collapsed icon rail, where the highlighted icon is the only clue.
     */
    function sidebar_active_key(array $keyToHref, $current, array $aliases = []): string
    {
        $current = (string) ($current ?? '');
        if ($current !== '' && isset($keyToHref[$current])) {
            return $current;
        }
        if ($current !== '' && isset($aliases[$current], $keyToHref[$aliases[$current]])) {
            return $aliases[$current];
        }
        $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        foreach ($keyToHref as $key => $href) {
            if ($script !== '' && basename((string) parse_url((string) $href, PHP_URL_PATH)) === $script) {
                return (string) $key;
            }
        }
        $scriptKey = preg_replace('/\.php$/', '', $script);
        if (isset($aliases[$scriptKey], $keyToHref[$aliases[$scriptKey]])) {
            return $aliases[$scriptKey];
        }
        return '';
    }

    /** Flatten a sections => items navigation array into key => href. */
    function sidebar_nav_keys(array $navigation): array
    {
        $out = [];
        foreach ($navigation as $section) {
            foreach (($section['items'] ?? []) as $item) {
                if (isset($item['key'])) {
                    $out[$item['key']] = $item['href'] ?? '';
                }
            }
        }
        return $out;
    }
}

if (!function_exists('sidebar_collapse_head')) {

    /**
     * Early state script. Called by render_portal_sidebar() once, before the
     * sidebar markup. Sets on <html>:
     *   sb-collapsed  the remembered choice (also read by includes/legal_links.php)
     *   gms-desk      the sidebar sits beside the page at this width
     *   gms-rail      gms-desk + collapsed to the icon rail
     * window.gmsSidebarSync() re-applies them (resize, toggle).
     */
    function sidebar_collapse_head(string $family = 'portal'): void
    {
        $minWidth = $family === 'patient' ? 901 : 769;
?>
        <script>
            (function() {
                var root = document.documentElement;
                var mq = window.matchMedia ? window.matchMedia('(min-width: <?= $minWidth ?>px)') : null;

                function sync() {
                    var collapsed = false;
                    try {
                        collapsed = localStorage.getItem('gm.sidebar') === 'collapsed';
                    } catch (e) {}
                    var desk = mq ? mq.matches : true;
                    root.classList.toggle('sb-collapsed', collapsed);
                    root.classList.toggle('gms-desk', desk);
                    root.classList.toggle('gms-rail', desk && collapsed);
                }
                sync();
                window.gmsSidebarSync = sync;
                window.gmsSidebarMq = mq;
            })();
        </script>
<?php
    }
}

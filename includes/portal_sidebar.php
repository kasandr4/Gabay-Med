<?php
// includes/portal_sidebar.php
//
// ONE renderer for every portal's sidebar (2026-12-13, approved design
// docs/bento-dashboards-draft.html, dark style). Each portal's
// includes/sidebar.php keeps only its own data - the menu ($navigation),
// icons, badges, user card text - and calls render_portal_sidebar().
//
// What it draws:
//   * the phone top bar (hamburger + logo + bell) and the overlay, as before
//     (same ids/classes, so page CSS and assets/js/responsive-fixes.js still apply);
//   * the sidebar: logo + portal name + bell, the menu, the user card with an
//     icon-only Log Out (the same plain ../logout.php link as before) and the
//     Privacy Notice / Terms of Use line (includes/legal_links.php);
//   * the flyout and tooltip used by the collapsed icon rail.
// Behaviour: assets/js/portal-sidebar.js. Look: assets/css/portal-sidebar.css.
//
// How the menu is drawn from $navigation (sections => items), since
// 2026-12-17 (docs/all-sidebars-draft.html) - every module always showing:
//   * expanded sidebar and phone menu: every section is listed in full, each
//     item a link with its own icon, under the section's title as a small
//     heading. A section whose only item has the same name (admin "Reports",
//     doctor "Follow-up") gets a thin divider line instead of a heading.
//     No folding: the old one-group-open accordion is gone.
//   * collapsed icon rail (unchanged): "Main" / "Account" and single-item
//     sections are icons; every other section of a larger menu (more than
//     6 items, not 'flat') is one group icon whose flyout lists its items.
//     Small menus and the patient portal ('flat') are icons only. Thin
//     lines separate Main / the modules / Account, as before.
// Item keys: key, label, href, icon, badge (optional count), attrs (optional
// extra attributes for the <a>, e.g. the patient portal's confined warning).
//
// Phone tab bar (2026-12-19, docs: GabayMed phone draft canvas): a portal that
// passes 'phone_tabs' => ['item-key' => 'Short label', ...] (up to 4) gets a
// bar along the bottom of the screen on phones and tablets (900px and
// narrower, where the sidebar becomes the slide-in menu), with those menu
// items plus "More", which opens the full menu. It also turns on the phone
// layouts in assets/css/phone-ui.css for that portal (html.gm-phone-ui).
// Portals that don't pass it look exactly as before. Desktop never shows it.
// Section keys: title, items, icon (the group's icon; falls back to the
// first item's icon).

require_once __DIR__ . '/sidebar_collapse.php';
require_once __DIR__ . '/legal_links.php';

if (!function_exists('render_portal_sidebar')) {

    /** Escape for HTML. */
    function gms_e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }

    /** <svg> wrapper for a stroke icon from the portal's $icons set. */
    function gms_icon(array $icons, ?string $name, int $size = 18): string
    {
        $body = $icons[$name ?? ''] ?? '';
        return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $body . '</svg>';
    }

    /** Extra attributes from an item's 'attrs'. */
    function gms_attrs(array $item): string
    {
        $out = '';
        foreach (($item['attrs'] ?? []) as $name => $value) {
            if (!preg_match('/^[a-z][a-z0-9-]*$/i', (string) $name)) {
                continue;
            }
            $out .= ' ' . $name . '="' . gms_e($value) . '"';
        }
        return $out;
    }

    function gms_badge($count): string
    {
        $n = (int) $count;
        if ($n <= 0) {
            return '';
        }
        $label = $n === 1 ? '1 waiting' : $n . ' waiting';
        return '<span class="gms-badge" aria-label="' . $label . '">' . ($n > 9 ? '9+' : $n) . '</span>';
    }

    /** The bell button (same onclick + badge class the notification panel updates). */
    function gms_bell(int $unread, string $extraClass): string
    {
        $badge = $unread > 0 ? '<span class="bell-badge">' . ($unread > 9 ? '9+' : $unread) . '</span>' : '';
        return '<button class="bell-btn ' . $extraClass . '" type="button" onclick="toggleNotifications()" aria-label="Notifications">'
            . '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"></path><path d="M13.73 21a2 2 0 0 1-3.46 0"></path></svg>'
            . $badge . '</button>';
    }

    /**
     * @param array $cfg family ('portal'|'patient'), portal_name, mobile_title,
     *                   navigation, icons, active, user [name, initial, role,
     *                   profile_href (or null), profile_active], unread,
     *                   flat (bool, optional), base (default '../').
     */
    function render_portal_sidebar(array $cfg): void
    {
        $family   = ($cfg['family'] ?? 'portal') === 'patient' ? 'patient' : 'portal';
        $base     = $cfg['base'] ?? '../';
        $name     = (string) ($cfg['portal_name'] ?? 'GabayMed');
        $mobile   = (string) ($cfg['mobile_title'] ?? $name);
        $nav      = $cfg['navigation'] ?? [];
        $icons    = $cfg['icons'] ?? [];
        $active   = (string) ($cfg['active'] ?? '');
        $user     = $cfg['user'] ?? [];
        $unread   = (int) ($cfg['unread'] ?? 0);
        $tabs     = array_slice((array) ($cfg['phone_tabs'] ?? []), 0, 4, true);
        $logo     = gms_e($base . 'logo-icon.png');
        $ver = static function (string $rel): string {
            $f = __DIR__ . '/../' . $rel;
            return (string) (@filemtime($f) ?: time());
        };

        $total = 0;
        foreach ($nav as $section) {
            $total += count($section['items'] ?? []);
        }
        $flat = !empty($cfg['flat']) || $total <= 6;

        // One block per section:
        //   head      'sec' (heading) | 'gap' (divider: its only item has the
        //             section's name) | '' (no title, e.g. the patient list)
        //   railLine  a separator line in the collapsed rail (where the old
        //             Main / Modules / Account captions began)
        //   group     a group icon + flyout in the collapsed rail
        $blocks = [];
        $lastCap = null;
        foreach ($nav as $section) {
            $items = array_values($section['items'] ?? []);
            if (!$items) {
                continue;
            }
            $title = (string) ($section['title'] ?? '');
            $kind  = strtolower($title);
            $cap = ($flat || $kind === 'main' || $kind === 'account') ? $title : 'Modules';
            $railLine = $cap !== '' && $cap !== $lastCap;
            if ($railLine) {
                $lastCap = $cap;
            }
            $same = count($items) === 1 && strcasecmp(trim((string) ($items[0]['label'] ?? '')), trim($title)) === 0;
            $blocks[] = [
                'section'  => $section,
                'items'    => $items,
                'title'    => $title,
                'head'     => $title === '' ? '' : ($same ? 'gap' : 'sec'),
                'railLine' => $railLine,
                'group'    => !$flat && $kind !== 'main' && $kind !== 'account' && count($items) > 1,
            ];
        }

        // One menu link (expanded list, phone menu, and the rail icons).
        $link = static function (array $it) use ($active, $icons): string {
            $on = $active !== '' && $active === ($it['key'] ?? null);
            return '<a class="gms-link' . ($on ? ' active' : '') . '" href="' . gms_e($it['href'] ?? '#') . '"'
                . ($on ? ' aria-current="page"' : '')
                . ' aria-label="' . gms_e($it['label'] ?? '') . '" data-tip="' . gms_e($it['label'] ?? '') . '"' . gms_attrs($it) . '>'
                . gms_icon($icons, $it['icon'] ?? null)
                . '<span class="gms-lbl">' . gms_e($it['label'] ?? '') . '</span>'
                . gms_badge($it['badge'] ?? 0)
                . '</a>';
        };

        sidebar_collapse_head($family);
        // PostHog for testing (masked; off unless POSTHOG_KEY is set) - includes/analytics.php
        require_once __DIR__ . '/analytics.php';
        render_analytics('portal', basename(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? ''))));
?>
        <link rel="stylesheet" href="<?= gms_e($base) ?>assets/css/fonts.css?v=<?= $ver('assets/css/fonts.css') ?>">
        <link rel="stylesheet" href="<?= gms_e($base) ?>assets/css/portal-sidebar.css?v=<?= $ver('assets/css/portal-sidebar.css') ?>">
        <?php if ($tabs): ?>
            <script>document.documentElement.classList.add('gm-phone-ui');</script>
            <link rel="stylesheet" href="<?= gms_e($base) ?>assets/css/phone-ui.css?v=<?= $ver('assets/css/phone-ui.css') ?>">
        <?php endif; ?>
        <?php if ($family === 'patient'): ?>
            <!-- Phone top bar with the menu button -->
            <header class="mobile-topbar">
                <div class="mobile-topbar-left">
                    <button class="hamburger-btn" id="sidebarToggle" type="button" aria-label="Open menu" aria-expanded="false" aria-controls="sidebar">
                        <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                            <path d="M3 6h18M3 12h18M3 18h18" stroke="currentColor" stroke-width="2" stroke-linecap="round" />
                        </svg>
                    </button>
                    <div class="mobile-topbar-logo">
                        <img src="<?= $logo ?>" alt="GabayMed logo">
                        <span><?= gms_e($mobile) ?></span>
                    </div>
                </div>
                <?= gms_bell($unread, '') ?>
            </header>
            <div class="sidebar-overlay" id="sidebar-overlay"></div>
        <?php else: ?>
            <!-- Phone top bar (hidden on desktop): menu button + logo + bell -->
            <header class="mobile-topbar" id="mobileTopbar">
                <button class="sidebar-toggle" id="sidebarToggle" type="button" aria-label="Open menu" aria-expanded="false" aria-controls="sidebar">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <line x1="3" y1="6" x2="21" y2="6"></line>
                        <line x1="3" y1="12" x2="21" y2="12"></line>
                        <line x1="3" y1="18" x2="21" y2="18"></line>
                    </svg>
                </button>
                <div class="mobile-topbar-brand">
                    <img src="<?= $logo ?>" alt="GabayMed logo" class="mobile-topbar-logo">
                    <span class="mobile-topbar-title"><?= gms_e($mobile) ?></span>
                </div>
                <?= gms_bell($unread, '') ?>
            </header>
            <div class="sidebar-overlay" id="sidebarOverlay"></div>
        <?php endif; ?>

        <aside class="sidebar gms gms-<?= $family ?>" id="sidebar" data-family="<?= $family ?>" aria-label="<?= gms_e($name) ?> menu">
            <button class="gms-edge" id="sbCollapseBtn" type="button" aria-controls="sidebar" aria-expanded="true" aria-label="Collapse sidebar" title="Collapse sidebar (Ctrl+B)">
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"></path></svg>
            </button>

            <div class="gms-top">
                <div class="gms-brand">
                    <img src="<?= $logo ?>" alt="GabayMed logo">
                    <span class="gms-name"><?= gms_e($name) ?></span>
                </div>
                <?= gms_bell($unread, 'bell-btn-desktop gms-bell') ?>
            </div>

            <nav class="gms-nav" id="gmsNav" aria-label="Main menu">
                <?php $gi = 0;
                foreach ($blocks as $b):
                    // Heading / divider (expanded only), then the rail's separator line.
                    if ($b['head'] === 'sec'): ?>
                        <span class="gms-sec" title="<?= gms_e($b['title']) ?>"><?= gms_e($b['title']) ?></span>
                    <?php elseif ($b['head'] === 'gap'): ?>
                        <span class="gms-gap" aria-hidden="true"></span>
                    <?php endif;
                    if ($b['railLine']): ?>
                        <span class="gms-capline" aria-hidden="true"></span>
                    <?php endif;
                    if (!$b['group']):
                        foreach ($b['items'] as $it) {
                            echo $link($it);
                        }
                    else:
                        $sec = $b['section'];
                        $gi++;
                        $sum = 0;
                        $has = false;
                        foreach ($b['items'] as $it) {
                            $sum += max(0, (int) ($it['badge'] ?? 0));
                            if ($active !== '' && $active === ($it['key'] ?? null)) {
                                $has = true;
                            }
                        }
                        $gIcon = $sec['icon'] ?? ($b['items'][0]['icon'] ?? null); ?>
                        <div class="gms-grp" data-g="<?= gms_e($b['title']) ?>">
                            <!-- the group's icon in the collapsed rail (opens the flyout) -->
                            <button class="gms-gh<?= $has ? ' has-active' : '' ?>" type="button" id="gms-gh-<?= $gi ?>" aria-expanded="false" aria-haspopup="menu" aria-label="<?= gms_e($b['title']) ?>">
                                <?= gms_icon($icons, $gIcon) ?>
                                <?= gms_badge($sum) ?>
                            </button>
                            <div class="gms-items" role="group" aria-label="<?= gms_e($b['title']) ?>">
                                <?php foreach ($b['items'] as $it) {
                                    echo $link($it);
                                } ?>
                            </div>
                        </div>
                <?php endif;
                endforeach; ?>
            </nav>

            <div class="gms-bottom">
                <div class="gms-uc">
                    <?php
                    $uName = (string) ($user['name'] ?? '');
                    $uRole = (string) ($user['role'] ?? '');
                    $uInit = (string) ($user['initial'] ?? '');
                    $inner = '<i class="gms-av" aria-hidden="true">' . gms_e($uInit) . '</i><span class="gms-who"><b>' . gms_e($uName) . '</b><small>' . gms_e($uRole) . '</small></span>';
                    if (!empty($user['profile_href'])): ?>
                        <a class="gms-me<?= !empty($user['profile_active']) ? ' active' : '' ?>" href="<?= gms_e($user['profile_href']) ?>" aria-label="<?= gms_e($uName . ' - profile') ?>" data-tip="<?= gms_e($uName) ?>" <?= !empty($user['profile_active']) ? 'aria-current="page"' : '' ?>><?= $inner ?></a>
                    <?php else: ?>
                        <div class="gms-me" data-tip="<?= gms_e($uName) ?>"><?= $inner ?></div>
                    <?php endif; ?>
                    <a href="<?= gms_e($base) ?>logout.php" class="gms-lo" title="Log Out" aria-label="Log Out" data-tip="Log Out">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
                            <polyline points="16 17 21 12 16 7"></polyline>
                            <line x1="21" y1="12" x2="9" y2="12"></line>
                        </svg>
                    </a>
                </div>
                <?php render_legal_links($base); ?>
            </div>
        </aside>
        <?php if ($tabs):
            // Phone tab bar: the chosen menu items (same link, icon, badge and
            // active state as in the menu) + More, which opens the menu.
            $byKey = [];
            foreach ($nav as $section) {
                foreach (($section['items'] ?? []) as $it) {
                    $byKey[(string) ($it['key'] ?? '')] = $it;
                }
            } ?>
            <nav class="gms-tabbar" id="gmsTabbar" aria-label="Quick menu">
                <?php foreach ($tabs as $key => $short):
                    $it = $byKey[(string) $key] ?? null;
                    if (!$it) {
                        continue;
                    }
                    $on = $active !== '' && $active === (string) $key; ?>
                    <a class="gms-tab<?= $on ? ' on' : '' ?>" href="<?= gms_e($it['href'] ?? '#') ?>"<?= $on ? ' aria-current="page"' : '' ?><?= gms_attrs($it) ?>>
                        <span class="gms-tab-ic"><?= gms_icon($icons, $it['icon'] ?? null, 22) ?><?= gms_badge($it['badge'] ?? 0) ?></span>
                        <span class="gms-tab-lbl"><?= gms_e($short) ?></span>
                    </a>
                <?php endforeach; ?>
                <button class="gms-tab" type="button" id="gmsTabMore" aria-controls="sidebar" aria-label="More: open the full menu">
                    <span class="gms-tab-ic"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="5" cy="12" r="1.2"></circle><circle cx="12" cy="12" r="1.2"></circle><circle cx="19" cy="12" r="1.2"></circle></svg></span>
                    <span class="gms-tab-lbl">More</span>
                </button>
            </nav>
            <script>
                (function () {
                    var more = document.getElementById('gmsTabMore');
                    var toggle = document.getElementById('sidebarToggle');
                    if (more && toggle) more.addEventListener('click', function () { toggle.click(); });
                })();
            </script>
        <?php endif; ?>
        <div class="gms-fly" id="gmsFly" role="menu" aria-hidden="true"></div>
        <div class="gms-tip" id="gmsTip" role="tooltip" aria-hidden="true"></div>
        <script src="<?= gms_e($base) ?>assets/js/portal-sidebar.js?v=<?= $ver('assets/js/portal-sidebar.js') ?>"></script>
<?php
        // Notification bell panel (2026-10-18 redesign), shared by every
        // portal: includes/notification_panel.php + assets/css/notifications.css.
        require_once __DIR__ . '/notification_panel.php';
        render_notification_panel();
    }
}

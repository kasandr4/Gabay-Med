<?php
// patient/includes/portal_ui.php
// Small pieces shared by the redesigned patient pages (2026-10-15): Home,
// Appointment History, Prescriptions, Laboratory and My Confinement.
// Styles: assets/css/patient-portal.css. Search: assets/js/patient-portal.js.

require_once __DIR__ . '/../../includes/stat_icons.php';

/** A stroke icon (same set as the panels' STAT_ICONS, plus a few extras). */
function pp_icon(string $name, int $size = 16): string
{
    $extra = [
        'clock-s'  => '<circle cx="12" cy="12" r="9"></circle><polyline points="12 7 12 12 15 14"></polyline>',
        'user'     => '<circle cx="12" cy="8" r="4"></circle><path d="M4 21v-1a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v1"></path>',
        'building' => '<path d="M3 21h18"></path><path d="M5 21V7l8-4v18"></path><path d="M19 21V11l-6-4"></path>',
        'chevron'  => '<polyline points="9 18 15 12 9 6"></polyline>',
        'printer'  => '<polyline points="6 9 6 2 18 2 18 9"></polyline><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path><rect x="6" y="14" width="12" height="8"></rect>',
        'file'     => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line>',
        'info'     => '<circle cx="12" cy="12" r="10"></circle><line x1="12" y1="16" x2="12" y2="12"></line><line x1="12" y1="8" x2="12.01" y2="8"></line>',
        'plus'     => '<line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line>',
        'users'    => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path>',
        'pin'      => '<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path><circle cx="12" cy="10" r="3"></circle>',
        'phone'    => '<path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.13.96.36 1.9.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.91.34 1.85.57 2.81.7A2 2 0 0 1 22 16.92z"></path>',
        'mail'     => '<path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path><polyline points="22,6 12,13 2,6"></polyline>',
        'check-s'  => '<polyline points="20 6 9 17 4 12"></polyline>',
    ];
    $svg = $extra[$name] ?? (STAT_ICONS[$name] ?? '');
    return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $svg . '</svg>';
}

/** The little calendar block: "OCT / 15 / 2026". */
function pp_dateblk($ts, bool $withYear = true): string
{
    $ts = is_numeric($ts) ? (int) $ts : strtotime((string) $ts);
    if (!$ts) {
        return '<div class="pp-dateblk"><span>—</span><b>?</b></div>';
    }
    return '<div class="pp-dateblk"><span>' . date('M', $ts) . '</span><b>' . date('j', $ts) . '</b>'
        . ($withYear ? '<small>' . date('Y', $ts) . '</small>' : '') . '</div>';
}

/** "Today", "Tomorrow", "In 5 days" for an upcoming date. */
function pp_relative_day($ts): string
{
    $ts = is_numeric($ts) ? (int) $ts : strtotime((string) $ts);
    $days = (int) round((strtotime(date('Y-m-d', $ts)) - strtotime(date('Y-m-d'))) / 86400);
    if ($days === 0) return 'Today';
    if ($days === 1) return 'Tomorrow';
    if ($days > 1) return 'In ' . $days . ' days';
    return '';
}

/** The ?show= value, limited to the page's own choices ('' = everything). */
function pp_show(array $allowed): string
{
    $show = (string) ($_GET['show'] ?? '');
    return in_array($show, $allowed, true) ? $show : '';
}

/**
 * Link for a panel: keeps ?person= (My Family) and toggles ?show= - clicking
 * the panel that is already on goes back to everything.
 */
function pp_panel_href(string $value, string $current): string
{
    $q = [];
    if (!empty($_GET['person'])) {
        $q['person'] = (int) $_GET['person'];
    }
    if ($value !== '' && $value !== $current) {
        $q['show'] = $value;
    }
    return '?' . http_build_query($q);
}

/**
 * Search box + filters + count above a card list (assets/js/patient-portal.js).
 * $filters: data key => "all" label, e.g. ['doctor' => 'All doctors']. Each
 * card carries data-f-<key>="value"; the dropdown lists the values actually
 * on the page (a filter with only one value is left out). $date adds From /
 * To boxes that read each card's data-date (Y-m-d).
 */
function pp_toolbar(string $title, string $listId, string $placeholder, string $show = '', string $clearLabel = 'Show all', array $filters = [], bool $date = false): void
{
    $target = '#' . htmlspecialchars($listId);
    echo '<div class="pp-toolbar"><h2>' . htmlspecialchars($title) . '</h2>';
    if ($show !== '') {
        $q = !empty($_GET['person']) ? '?person=' . (int) $_GET['person'] : '?';
        echo '<a class="pp-clear" href="' . htmlspecialchars($q) . '">' . htmlspecialchars($clearLabel) . '</a>';
    }
    echo '<span class="pp-count" data-pp-count="' . $target . '"></span></div>';
    echo '<div class="pp-filters" data-pp-filters="' . $target . '">'
        . '<div class="pp-search"><input type="text" data-search-box data-pp-search="' . $target . '" placeholder="' . htmlspecialchars($placeholder) . '" aria-label="' . htmlspecialchars($placeholder) . '"></div>';
    // Phones (2026-12-19): the dropdowns and dates fold behind this button,
    // so the list starts right under the search box. Hidden on wider screens
    // (assets/css/phone-ui.css); patient-portal.js shows how many are set.
    if ($filters || $date) {
        echo '<button type="button" class="pp-ftoggle" data-pp-ftoggle aria-expanded="false">Filters<span class="pp-fn" data-pp-fn hidden></span></button>';
    }
    foreach ($filters as $key => $allLabel) {
        echo '<select data-pp-filter="' . htmlspecialchars($key) . '" aria-label="' . htmlspecialchars($allLabel) . '"><option value="">' . htmlspecialchars($allLabel) . '</option></select>';
    }
    if ($date) {
        echo '<label class="pp-date-f">From <input type="date" data-pp-from></label>'
            . '<label class="pp-date-f">To <input type="date" data-pp-to></label>';
    }
    echo '<button type="button" class="pp-reset" data-pp-reset hidden>Clear</button></div>';
}

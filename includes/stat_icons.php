<?php
// includes/stat_icons.php
// Clickable panels with an icon (2026-10-10) - the same look as the cards on
// the pharmacist Home page (.stat-card / .stat-icon / .stat-link in
// assets/css/doctor-dashboard.css). Used by the pharmacist's Receipts to
// Confirm, the Consumption Report and the Storage Inspector's Home and
// Inspection Reports, and (2026-10-15) the patient portal's pages.

const STAT_ICONS = [
    'clock'    => '<circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline>',
    'truck'    => '<path d="M10 17h4V5H2v12h3"></path><path d="M20 17h2v-3.34a4 4 0 0 0-1.17-2.83L19 9h-5v8h1"></path><circle cx="7.5" cy="17.5" r="2.5"></circle><circle cx="17.5" cy="17.5" r="2.5"></circle>',
    'gift'     => '<polyline points="20 12 20 22 4 22 4 12"></polyline><rect x="2" y="7" width="20" height="5"></rect><line x1="12" y1="22" x2="12" y2="7"></line><path d="M12 7H7.5a2.5 2.5 0 0 1 0-5C11 2 12 7 12 7z"></path><path d="M12 7h4.5a2.5 2.5 0 0 0 0-5C13 2 12 7 12 7z"></path>',
    'return'   => '<polyline points="9 14 4 9 9 4"></polyline><path d="M20 20v-7a4 4 0 0 0-4-4H4"></path>',
    'check'    => '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline>',
    'clipboard' => '<path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"></path><rect x="8" y="2" width="8" height="4" rx="1" ry="1"></rect>',
    'alert'    => '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line>',
    'pill'     => '<path d="M10.5 20.5 3.5 13.5a4.95 4.95 0 1 1 7-7l7 7a4.95 4.95 0 1 1-7 7z"></path><line x1="8.5" y1="8.5" x2="15.5" y2="15.5"></line>',
    'list'     => '<line x1="8" y1="6" x2="21" y2="6"></line><line x1="8" y1="12" x2="21" y2="12"></line><line x1="8" y1="18" x2="21" y2="18"></line><line x1="3" y1="6" x2="3.01" y2="6"></line><line x1="3" y1="12" x2="3.01" y2="12"></line><line x1="3" y1="18" x2="3.01" y2="18"></line>',
    'trending' => '<polyline points="23 6 13.5 15.5 8.5 10.5 1 18"></polyline><polyline points="17 6 23 6 23 12"></polyline>',
    // Patient portal (2026-10-15)
    'calendar' => '<rect x="3" y="4" width="18" height="18" rx="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line>',
    'flask'    => '<path d="M9 3h6"></path><path d="M10 3v6L4.5 19a1.5 1.5 0 0 0 1.3 2.2h12.4a1.5 1.5 0 0 0 1.3-2.2L14 9V3"></path><line x1="7.5" y1="14" x2="16.5" y2="14"></line>',
    'bed'      => '<path d="M3 20v-8a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v8"></path><path d="M3 16h18"></path><path d="M6 10V7a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v3"></path>',
    'x-circle' => '<circle cx="12" cy="12" r="10"></circle><line x1="15" y1="9" x2="9" y2="15"></line><line x1="9" y1="9" x2="15" y2="15"></line>',
    'user-x'   => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><line x1="17" y1="8" x2="22" y2="13"></line><line x1="22" y1="8" x2="17" y2="13"></line>',
    'split'    => '<circle cx="12" cy="12" r="10"></circle><path d="M12 2v20"></path><path d="M12 12h10"></path>',
];

/**
 * One panel: <a class="stat-card stat-{tone} stat-link"> icon + number + label.
 * $tone: teal | amber | blue | red | green (| gray on patient pages). $active adds the teal border.
 */
function stat_panel(string $href, string $tone, string $icon, $value, string $label, bool $active = false, string $valueClass = ''): string
{
    $svg = STAT_ICONS[$icon] ?? '';
    return '<a href="' . htmlspecialchars($href) . '" class="stat-card stat-' . $tone . ' stat-card-link stat-link' . ($active ? ' is-active' : '') . '"' . ($active ? ' aria-current="true"' : '') . '>'
        . '<div class="stat-icon"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $svg . '</svg></div>'
        . '<div class="stat-info"><span class="stat-value' . ($valueClass !== '' ? ' ' . htmlspecialchars($valueClass) : '') . '">' . htmlspecialchars((string) $value) . '</span><span class="stat-label">' . htmlspecialchars($label) . '</span></div>'
        . '</a>';
}

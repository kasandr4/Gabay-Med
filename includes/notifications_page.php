<?php
// includes/notifications_page.php
//
// The full Notifications page (2026-12-17), shared by all six portals. Each
// portal's notifications.php is a thin page (auth + shell) that calls
// render_notifications_page() - the same pattern as My Profile
// (includes/my_account.php). Approved draft: docs/notifications-page-draft.html.
//
// What it shows:
//   * head: "Notifications", "N unread of M · newest first", Mark all as read
//   * toolbar: All / Unread (count) tabs, search, time range
//   * kind chips with counts ("All kinds" first, only kinds that have rows)
//   * bulk bar while rows are ticked: Mark as read / unread / Clear
//   * the list grouped by Today / Yesterday / This week / Earlier this month /
//     "Month Year", each day header sticky with its count
//   * footer: "Showing X of Y" + "Show older (20)"
//   * right rail on wide screens: "Unread by kind" + where these come from
//
// The filters live in the URL (?show=unread&kind=lab&q=...&days=7). PHP draws
// the first 20 rows from them, so the list, the filters and the "Open" links
// work without JavaScript; assets/js/notifications-page.js then does the
// filtering, "Show older", marking and selection through the portal's
// includes/notifications_api.php (notifications_api_respond()). Its row
// markup must match np_row_html() below.
//
// Every query is the signed-in user's own (notifications_page_data()).

require_once __DIR__ . '/notifications.php';

/** HTML-escape. */
function np_h($v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

/** ?show=&kind=&q=&days= for a link, leaving out the defaults. */
function np_url(array $f, array $change = []): string
{
    $f = array_merge($f, $change);
    $q = [];
    if (($f['show'] ?? 'all') === 'unread') $q['show'] = 'unread';
    if (($f['kind'] ?? '') !== '') $q['kind'] = $f['kind'];
    if (($f['q'] ?? '') !== '') $q['q'] = $f['q'];
    if ((int) ($f['days'] ?? 0) > 0) $q['days'] = (int) $f['days'];
    return 'notifications.php' . ($q ? '?' . http_build_query($q) : '');
}

/** "4 unread of 55 · newest first". */
function np_subtitle(int $unread, int $all): string
{
    if ($all === 0) return 'No notifications yet';
    $lead = $unread > 0 ? $unread . ' unread of ' . $all : 'All ' . $all . ' read';
    return $lead . ' · newest first';
}

/** Small stroke icon used by the page's own buttons. */
function np_icon(string $paths, int $size = 16): string
{
    return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths . '</svg>';
}

const NP_ICON_READ = '<path d="M20 6 9 17l-5-5"/>';
const NP_ICON_UNREAD = '<rect x="4" y="4" width="16" height="16" rx="2"/><circle cx="17" cy="7" r="3" fill="currentColor"/>';
const NP_ICON_SEARCH = '<circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/>';
const NP_ICON_CHECKS = '<path d="M18 6 7 17l-5-5"/><path d="m22 10-7.5 7.5L13 16"/>';

/** Day header: "Today  3". */
function np_day_html(string $group, int $count): string
{
    return '<div class="np-day" role="heading" aria-level="2"><span>' . np_h($group) . '</span>'
        . '<span class="np-day-n num" aria-label="' . $count . ' notification' . ($count === 1 ? '' : 's') . '">' . $count . '</span></div>';
}

/** One row (notification_api_row() shape). Keep in step with row() in notifications-page.js. */
function np_row_html(array $n): string
{
    $id = (int) $n['notification_id'];
    $unread = !(int) $n['is_read'];
    $tone = in_array($n['type'] ?? '', ['info', 'success', 'warning', 'critical'], true) ? $n['type'] : 'info';
    $link = $n['link'] ?? null;
    $msg = (string) $n['message'];
    $toggle = $unread ? 'Mark as read' : 'Mark as unread';
    return '<div class="np-row' . ($unread ? ' is-unread' : '') . '" data-id="' . $id . '" data-link="' . np_h($link ?? '') . '">'
        . '<input type="checkbox" class="np-check np-js-only" aria-label="Select: ' . np_h(mb_strimwidth($msg, 0, 80, '…')) . '">'
        . '<span class="gmn-icon gmn-tone-' . $tone . ' np-ic">' . notification_icon_svg((string) $n['category']) . '</span>'
        // role, tabindex and aria-label are added by the script (a focusable
        // row that does nothing without JS would be worse than none).
        . '<div class="np-body">'
        . '<p class="np-msg">' . np_h($msg) . '</p>'
        . '<p class="np-meta"><span class="np-k">' . np_h($n['category_label']) . '</span>'
        . '<time class="num" datetime="' . np_h(date('c', strtotime($n['created_at']))) . '" title="' . np_h($n['full_time']) . '">' . np_h($n['time_ago']) . '</time>'
        . ($link ? '<a class="np-open" href="' . np_h($link) . '">Open ' . np_h($n['link_label']) . '</a>' : '')
        . '</p></div>'
        . '<button type="button" class="np-toggle np-js-only" data-toggle aria-label="' . $toggle . '" title="' . $toggle . '">'
        . np_icon($unread ? NP_ICON_READ : NP_ICON_UNREAD, 17) . '</button>'
        . '</div>';
}

/** The list: rows under their day headers, or the right empty state. */
function np_list_html(array $d, array $f): string
{
    if (!$d['notifications']) {
        $filtered = $f['kind'] !== '' || $f['q'] !== '' || $f['days'] > 0;
        if ($f['show'] === 'unread' && !$filtered) {
            return '<div class="np-empty"><span class="np-empty-ic is-done">' . np_icon(NP_ICON_READ, 26) . '</span>'
                . '<h2>You’re all caught up</h2><p>New notifications will show here.</p>'
                . '<a class="np-btn" href="' . np_h(np_url($f, ['show' => 'all'])) . '" data-np-show="all">Show all notifications</a></div>';
        }
        if (!$filtered && $f['show'] === 'all') {
            return '<div class="np-empty"><span class="np-empty-ic">' . notification_icon_svg('general', 26) . '</span>'
                . '<h2>No notifications yet</h2><p>Updates about your work will show here.</p></div>';
        }
        return '<div class="np-empty"><span class="np-empty-ic">' . np_icon(NP_ICON_SEARCH, 26) . '</span>'
            . '<h2>No notifications match</h2><p>Try another word, kind or time range.</p>'
            . '<a class="np-btn" href="' . np_h(np_url(['show' => $f['show']])) . '" data-np-clear>Clear filters</a></div>';
    }
    $html = '';
    $last = null;
    $groups = (array) $d['group_counts'];
    foreach ($d['notifications'] as $n) {
        if ($n['group'] !== $last) {
            $last = $n['group'];
            $html .= np_day_html($last, (int) ($groups[$last] ?? 0));
        }
        $html .= np_row_html($n);
    }
    return $html;
}

/** Kind chips: "All kinds" first, then each kind that has rows (and the chosen one). */
function np_kinds_html(array $d, array $f): string
{
    $counts = (array) $d['kind_counts'];
    $sum = array_sum($counts);
    $html = '<a class="np-kind' . ($f['kind'] === '' ? ' is-on' : '') . '" href="' . np_h(np_url($f, ['kind' => ''])) . '" data-kind=""'
        . ($f['kind'] === '' ? ' aria-current="true"' : '') . '>All kinds <span class="num">' . $sum . '</span></a>';
    foreach (NOTIFICATION_CATEGORY_LABELS as $k => $label) {
        $c = (int) ($counts[$k] ?? 0);
        if ($c === 0 && $f['kind'] !== $k) continue;
        $on = $f['kind'] === $k;
        $html .= '<a class="np-kind' . ($on ? ' is-on' : '') . '" href="' . np_h(np_url($f, ['kind' => $k])) . '" data-kind="' . np_h($k) . '"'
            . ($on ? ' aria-current="true"' : '') . '>' . np_h($label) . ' <span class="num">' . $c . '</span></a>';
    }
    return $html;
}

/** "Unread by kind" bars. */
function np_bars_html(array $d, array $f): string
{
    $by = (array) $d['unread_by_kind'];
    if (!$by) {
        return '<p class="np-rail-sub np-rail-none">Nothing unread.</p>';
    }
    $max = max(1, max($by));
    $html = '';
    foreach ($by as $k => $c) {
        $label = NOTIFICATION_CATEGORY_LABELS[$k] ?? NOTIFICATION_CATEGORY_LABELS['general'];
        $html .= '<a class="np-bar" href="' . np_h(np_url(['show' => 'unread', 'kind' => $k])) . '" data-kind="' . np_h($k) . '">'
            . '<span>' . np_h($label) . '</span><span class="num">' . (int) $c . '</span>'
            . '<span class="np-bar-track" aria-hidden="true"><i style="transform:scaleX(' . round($c / $max, 4) . ')"></i></span></a>';
    }
    return $html;
}

/** Footer: "Showing X of Y" + Show older. */
function np_more_html(array $d): string
{
    $shown = count($d['notifications']);
    $total = (int) $d['total'];
    if ($total === 0) return '';
    $left = $total - $shown;
    return '<span class="num">Showing ' . $shown . ' of ' . $total . '</span>'
        . ($left > 0
            ? '<button type="button" class="np-btn np-older np-js-only" id="npOlder">Show older (' . min(20, $left) . ')</button>'
            : '<span>That’s everything.</span>');
}

/**
 * The page body (inside the portal's <main>). Reads the filters from $_GET.
 * The caller loads assets/css/notifications-page.css; this prints the
 * script tag for assets/js/notifications-page.js.
 */
function render_notifications_page(mysqli $conn, int $userId): void
{
    $f = notifications_parse_filters([
        'show' => $_GET['show'] ?? 'all',
        'kind' => $_GET['kind'] ?? '',
        'q' => $_GET['q'] ?? '',
        'days' => $_GET['days'] ?? '',
        'limit' => 20,
        'offset' => 0,
    ]);
    $d = notifications_page_data($conn, $userId, $f);
    $unread = (int) $d['unread_count'];
    $all = (int) $d['total_all'];
    $state = ['show' => $f['show'], 'kind' => $f['kind'], 'q' => $f['q'], 'days' => $f['days']];
    $jsVer = @filemtime(__DIR__ . '/../assets/js/notifications-page.js');
    $root = substr(login_redirect_path_safe(), 0, -strlen('login.php'));
?>
    <section class="np-page" id="npPage" aria-labelledby="npTitle"
        data-api="includes/notifications_api.php"
        data-csrf="<?= np_h(csrf_token()) ?>"
        data-state="<?= np_h(json_encode($state)) ?>"
        data-kinds="<?= np_h(json_encode(NOTIFICATION_CATEGORY_LABELS)) ?>">
        <header class="np-head">
            <div>
                <h1 class="np-title" id="npTitle" tabindex="-1">Notifications</h1>
                <p class="np-sub" id="npSub"><?= np_h(np_subtitle($unread, $all)) ?></p>
            </div>
            <button type="button" class="np-btn np-markall np-js-only" id="npMarkAll" <?= $unread ? '' : 'disabled' ?>>
                <?= np_icon(NP_ICON_CHECKS) ?> Mark all as read
            </button>
        </header>

        <div class="np-grid">
            <div class="np-card np-main">
                <form class="np-tools" id="npTools" method="get" action="notifications.php" role="search" aria-label="Filter notifications">
                    <div class="np-tabs" aria-label="Show">
                        <a class="np-tab<?= $f['show'] === 'all' ? ' is-on' : '' ?>" href="<?= np_h(np_url($f, ['show' => 'all'])) ?>" data-show="all" <?= $f['show'] === 'all' ? 'aria-current="true"' : '' ?>>All</a>
                        <a class="np-tab<?= $f['show'] === 'unread' ? ' is-on' : '' ?>" href="<?= np_h(np_url($f, ['show' => 'unread'])) ?>" data-show="unread" <?= $f['show'] === 'unread' ? 'aria-current="true"' : '' ?>>Unread <span class="np-tab-c num" id="npTabCount" <?= $unread ? '' : 'hidden' ?>><?= $unread ?></span></a>
                    </div>
                    <input type="hidden" name="show" value="<?= np_h($f['show']) ?>" <?= $f['show'] === 'all' ? 'disabled' : '' ?>>
                    <input type="hidden" name="kind" value="<?= np_h($f['kind']) ?>" <?= $f['kind'] === '' ? 'disabled' : '' ?>>
                    <label class="np-search">
                        <span class="np-sr">Search notifications</span>
                        <?= np_icon(NP_ICON_SEARCH) ?>
                        <input type="search" name="q" id="npQ" value="<?= np_h($f['q']) ?>" maxlength="100" placeholder="Search notifications" autocomplete="off">
                    </label>
                    <label class="np-range-l">
                        <span class="np-sr">When</span>
                        <select name="days" id="npRange" class="np-range">
                            <?php foreach (['' => 'Any time', '1' => 'Today', '7' => 'Last 7 days', '30' => 'Last 30 days'] as $v => $label): ?>
                                <option value="<?= $v ?>" <?= (string) ($f['days'] ?: '') === (string) $v ? 'selected' : '' ?>><?= $label ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <button type="submit" class="np-btn np-go">Search</button>
                </form>

                <div class="np-kinds" id="npKinds" aria-label="Kind" <?= !(array) $d['kind_counts'] && $f['kind'] === '' ? 'hidden' : '' ?>><?= np_kinds_html($d, $f) ?></div>

                <div class="np-bulk" id="npBulk" hidden>
                    <span id="npBulkN">0 selected</span>
                    <span class="np-sp"></span>
                    <button type="button" class="np-linkbtn" id="npBulkRead">Mark as read</button>
                    <button type="button" class="np-linkbtn" id="npBulkUnread">Mark as unread</button>
                    <button type="button" class="np-linkbtn" id="npBulkClear">Clear</button>
                </div>

                <div class="np-list" id="npList" aria-busy="false"><?= np_list_html($d, $f) ?></div>
                <div class="np-more" id="npMore" <?= (int) $d['total'] === 0 ? 'hidden' : '' ?>><?= np_more_html($d) ?></div>
            </div>

            <aside class="np-rail" aria-label="Summary">
                <div class="np-card np-rail-card">
                    <h2>Unread by kind</h2>
                    <p class="np-rail-sub">Select one to see only those.</p>
                    <div class="np-bars" id="npBars"><?= np_bars_html($d, $f) ?></div>
                </div>
                <div class="np-card np-rail-card np-note">
                    <h2>Where do these come from?</h2>
                    <p>GabayMed sends a notification when something needs you or changes for you. Selecting one opens its page and marks it as read.</p>
                </div>
            </aside>
        </div>
        <p class="np-sr" id="npLive" role="status" aria-live="polite"></p>
        <div class="np-toast" id="npToast" aria-hidden="true"></div>
    </section>
    <?= notification_icons_script() ?>
    <script src="<?= np_h($root) ?>assets/js/notifications-page.js?v=<?= (int) $jsVer ?>" defer></script>
<?php
}

/** Path back to the project root from the page (login_redirect_path() exists once auth_guard.php is loaded). */
function login_redirect_path_safe(): string
{
    return function_exists('login_redirect_path') ? login_redirect_path() : '../login.php';
}

<?php
// includes/admin_list_ui.php
// HTML renderers for the shared admin records engine (includes/admin_list.php).
// CHECKPOINT 1, 2026-09-22. Every module page (patients.php, doctors.php, ...)
// is assembled from these same pieces so search, filters, metric cards, the
// result count, the detail drawer and the report buttons look and behave
// identically across modules. Visual language reuses the existing admin
// components (.stat-card, .card, .queue-table, .search-field, .filter-select,
// .status-pill, .empty-state) - assets/css/admin-list.css only adds the
// pieces those don't cover.

require_once __DIR__ . '/admin_list.php';
require_once __DIR__ . '/month_picker.php';
require_once __DIR__ . '/unit_label.php'; // unit_lc_html() for column headers (2026-12-06)

function al_h($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function al_icon(string $name, int $size = 22): string
{
    $paths = [
        'users'    => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path>',
        'user'     => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle>',
        'user-md'  => '<path d="M19 8v3a7 7 0 0 1-14 0V8"></path><line x1="12" y1="18" x2="12" y2="22"></line><line x1="8" y1="22" x2="16" y2="22"></line><path d="M12 2a3 3 0 0 0-3 3v3a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3z"></path>',
        'bed'      => '<path d="M2 4v16"></path><path d="M2 8h18a2 2 0 0 1 2 2v10"></path><path d="M2 17h20"></path><path d="M6 8v9"></path>',
        'calendar' => '<rect x="3" y="4" width="18" height="18" rx="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line>',
        'check'    => '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline>',
        'clock'    => '<circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline>',
        'x'        => '<circle cx="12" cy="12" r="10"></circle><line x1="15" y1="9" x2="9" y2="15"></line><line x1="9" y1="9" x2="15" y2="15"></line>',
        'flask'    => '<path d="M9 2h6"></path><path d="M10 2v7L4 20a1 1 0 0 0 .9 1.5h14.2A1 1 0 0 0 20 20L14 9V2"></path>',
        'box'      => '<path d="M21 8v13H3V8"></path><path d="M1 3h22v5H1z"></path><path d="M10 12h4"></path>',
        'alert'    => '<path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line>',
        'search'   => '<circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line>',
        'file'     => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line>',
        'download' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><path d="M7 10l5 5 5-5"></path><path d="M12 15V3"></path>',
        'close'    => '<line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line>',
        'print'    => '<polyline points="6 9 6 2 18 2 18 9"></polyline><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path><rect x="6" y="14" width="12" height="8"></rect>',
    ];
    $p = $paths[$name] ?? $paths['box'];
    return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
}

// ------------------------------------------------------------------
// Metric cards - each is a link to the list with ONLY its preset.
// ------------------------------------------------------------------
function al_render_metrics(mysqli $conn, array $module, array $state): string
{
    if (!$module['metrics']) return '';
    $html = '<section class="al-metrics" aria-label="' . al_h($module['title']) . ' metrics">';
    foreach ($module['metrics'] as $m) {
        $count = al_metric_count($conn, $module, $m);
        $active = al_metric_is_active($state, $m) ? ' al-metric-active' : '';
        $html .= '<a class="stat-card al-metric stat-' . al_h($m['accent'] ?? 'teal') . $active . '"'
            . ' href="' . al_h(al_metric_url($module, $m)) . '"'
            . ' title="Show these ' . al_h(strtolower($m['label'])) . '"'
            . ($active ? ' aria-current="true"' : '') . '>'
            . '<div class="stat-icon">' . al_icon($m['icon'] ?? 'box') . '</div>'
            . '<div class="stat-info"><span class="stat-value">' . number_format($count) . '</span>'
            . '<span class="stat-label">' . al_h($m['label']) . '</span></div></a>';
    }
    return $html . '</section>';
}

// ------------------------------------------------------------------
// Toolbar: search + filters + date range + sort, one GET form.
// ------------------------------------------------------------------
function al_render_toolbar(mysqli $conn, array $module, array $state): string
{
    // The grid toolbar is the default (2026-12-05); a module can keep the old
    // single-row bar with $module['layout'] = 'classic'.
    if (($module['layout'] ?? 'grid') === 'grid') {
        return al_render_toolbar_grid($conn, $module, $state);
    }
    $page = $module['page'];
    $h = '<form class="al-toolbar" method="GET" action="' . al_h($page) . '" data-al-form>';
    // Fixed params (e.g. the Reports tab) - a GET form drops any ?query in its action.
    foreach (($module['carry'] ?? []) as $ck => $cv) {
        $h .= '<input type="hidden" name="' . al_h($ck) . '" value="' . al_h($cv) . '">';
    }

    // Search
    $h .= '<div class="search-field al-search">' . al_icon('search', 17)
        . '<input type="text" data-search-box name="q" value="' . al_h($state['q']) . '" maxlength="' . AL_TEXT_MAX . '"'
        . ' placeholder="' . al_h($module['search']['placeholder'] ?? 'Search...') . '" aria-label="Search ' . al_h($module['title']) . '">'
        . '</div>';

    $h .= '<div class="al-filters">';
    foreach ($module['filters'] as $key => $f) {
        $val = $state['filters'][$key] ?? '';
        // 'hidden' (2026-10-12): set only from a link (e.g. User
        // Management's "2 children" -> Patient Records ?guardian=ID); kept
        // across searches, cleared from its chip.
        if (($f['type'] ?? 'select') === 'hidden') {
            if ($val !== '') {
                $h .= '<input type="hidden" name="' . al_h($key) . '" value="' . al_h($val) . '">';
            }
            continue;
        }
        if (($f['type'] ?? 'select') === 'text') {
            $h .= '<input type="text" class="filter-select al-text-filter" name="' . al_h($key) . '" value="' . al_h($val) . '"'
                . ' maxlength="' . AL_TEXT_MAX . '" placeholder="' . al_h($f['placeholder'] ?? $f['label']) . '" aria-label="' . al_h($f['label']) . '">';
            continue;
        }
        if (($f['type'] ?? 'select') === 'number') {
            $h .= '<input type="number" class="filter-select al-text-filter" name="' . al_h($key) . '" value="' . al_h($val) . '"'
                . ' min="' . (int) ($f['min'] ?? 0) . '" max="' . (int) ($f['max'] ?? 999) . '" placeholder="' . al_h($f['placeholder'] ?? $f['label']) . '" aria-label="' . al_h($f['label']) . '">';
            continue;
        }
        $h .= '<select class="filter-select" name="' . al_h($key) . '" aria-label="' . al_h($f['label']) . '" data-al-autosubmit>';
        $h .= '<option value="">' . al_h($f['all_label'] ?? ('All ' . $f['label'])) . '</option>';
        foreach (al_filter_options($conn, $f) as $ov => $ol) {
            $h .= '<option value="' . al_h($ov) . '"' . ((string) $ov === $val ? ' selected' : '') . '>' . al_h($ol) . '</option>';
        }
        $h .= '</select>';
    }

    if ($module['sorts']) {
        $h .= '<select class="filter-select" name="sort" aria-label="Sort" data-al-autosubmit>';
        $h .= '<option value="">Default order</option>';
        foreach ($module['sorts'] as $sk => $s) {
            $h .= '<option value="' . al_h($sk) . '"' . ($state['sort'] === $sk ? ' selected' : '') . '>' . al_h($s['label']) . '</option>';
        }
        $h .= '</select>';
    }
    $h .= '</div>';

    if ($module['date_column']) {
        $h .= al_render_date_range($module, $state['range']);
    }

    $h .= '<div class="al-toolbar-actions">'
        . '<button type="submit" class="btn btn-tint">Apply</button>'
        . '<a class="btn btn-secondary" href="' . al_h(al_page_url($module)) . '">Reset</a>'
        . '</div>';

    return $h . '</form>';
}

// ------------------------------------------------------------------
// Grid toolbar (the default layout since 2026-12-05).
// Search on top with Reset / Apply beside it, then one labelled cell per
// filter in an even grid. Filters that share a 'group' key (e.g. an age
// range: age_from + age_to) sit in ONE cell, "from to to". The date range
// takes a full row of its own. Same GET form, same parameters as the
// default toolbar - only the markup differs.
// ------------------------------------------------------------------
function al_render_toolbar_grid(mysqli $conn, array $module, array $state): string
{
    $h = '<form class="al-toolbar al-toolbar-grid" method="GET" action="' . al_h($module['page']) . '" data-al-form>';
    foreach (($module['carry'] ?? []) as $ck => $cv) {
        $h .= '<input type="hidden" name="' . al_h($ck) . '" value="' . al_h($cv) . '">';
    }

    $h .= '<div class="alg-top"><div class="alg-field alg-search"><label for="algSearch">Search</label>'
        . '<div class="search-field al-search">' . al_icon('search', 17)
        . '<input type="text" data-search-box id="algSearch" name="q" value="' . al_h($state['q']) . '" maxlength="' . AL_TEXT_MAX . '"'
        . ' placeholder="' . al_h($module['search']['placeholder'] ?? 'Search...') . '" aria-label="Search ' . al_h($module['title']) . '"></div></div>'
        . '<div class="al-toolbar-actions">'
        . '<a class="btn btn-secondary" href="' . al_h(al_page_url($module)) . '">Reset</a>'
        . '<button type="submit" class="btn btn-tint">Apply</button>'
        . '</div></div>';

    $cells = [];
    $groupAt = [];
    foreach ($module['filters'] as $key => $f) {
        $val = $state['filters'][$key] ?? '';
        $type = $f['type'] ?? 'select';
        if ($type === 'hidden') {
            if ($val !== '') {
                $h .= '<input type="hidden" name="' . al_h($key) . '" value="' . al_h($val) . '">';
            }
            continue;
        }
        if ($type === 'number') {
            $control = '<input type="number" class="filter-select" name="' . al_h($key) . '" value="' . al_h($val) . '"'
                . ' min="' . (int) ($f['min'] ?? 0) . '" max="' . (int) ($f['max'] ?? 999) . '" inputmode="numeric"'
                . ' placeholder="' . al_h($f['placeholder'] ?? $f['label']) . '" aria-label="' . al_h($f['label']) . '">';
        } elseif ($type === 'text') {
            $control = '<input type="text" class="filter-select al-text-filter" name="' . al_h($key) . '" value="' . al_h($val) . '"'
                . ' maxlength="' . AL_TEXT_MAX . '" placeholder="' . al_h($f['placeholder'] ?? $f['label']) . '" aria-label="' . al_h($f['label']) . '">';
        } else {
            $control = '<select class="filter-select" name="' . al_h($key) . '" aria-label="' . al_h($f['label']) . '" data-al-autosubmit>'
                . '<option value="">' . al_h($f['all_label'] ?? ('All ' . $f['label'])) . '</option>';
            foreach (al_filter_options($conn, $f) as $ov => $ol) {
                $control .= '<option value="' . al_h($ov) . '"' . ((string) $ov === $val ? ' selected' : '') . '>' . al_h($ol) . '</option>';
            }
            $control .= '</select>';
        }
        $g = $f['group'] ?? null;
        if ($g !== null && isset($groupAt[$g])) {
            $cells[$groupAt[$g]]['body'] .= '<span class="alg-sep">to</span>' . $control;
            $cells[$groupAt[$g]]['range'] = true;
            $cells[$groupAt[$g]]['vals'][] = $val;
            continue;
        }
        $cells[] = [
            'label' => $f['group_label'] ?? $f['label'],
            'body' => $control,
            'range' => false,
            'hint' => $f['hint'] ?? '',
            'vals' => [$val]
        ];
        if ($g !== null) {
            $groupAt[$g] = count($cells) - 1;
        }
    }
    if ($module['sorts']) {
        $s = '<select class="filter-select" name="sort" aria-label="Sort" data-al-autosubmit><option value="">' . al_h($module['default_sort_label'] ?? 'Default order') . '</option>';
        foreach ($module['sorts'] as $sk => $so) {
            $s .= '<option value="' . al_h($sk) . '"' . ($state['sort'] === $sk ? ' selected' : '') . '>' . al_h($so['label']) . '</option>';
        }
        $cells[] = ['label' => 'Sort by', 'body' => $s . '</select>', 'range' => false];
    }

    $h .= '<div class="alg-grid">';
    foreach ($cells as $c) {
        $hint = '';
        // Age range: name the age group(s) it covers (includes/age_groups.php);
        // assets/js/admin-list.js updates it as the admin types.
        if (($c['hint'] ?? '') === 'age') {
            $num = fn($x) => ($x !== '' && $x !== null) ? (int) $x : null;
            $label = age_range_label($num($c['vals'][0] ?? null), $num($c['vals'][1] ?? null));
            $hint = '<p class="alg-hint" data-age-hint data-bands="' . al_h(json_encode(age_bands())) . '" aria-live="polite"'
                . ($label === '' ? ' hidden' : '') . '>' . al_h($label) . '</p>';
        }
        $h .= '<div class="alg-field"><label>' . al_h($c['label']) . '</label>'
            . ($c['range'] ? '<div class="alg-pair">' . $c['body'] . '</div>' : $c['body']) . $hint . '</div>';
    }
    if ($module['date_column']) {
        // Beside "Sort by": the date takes whatever is left of the last row of
        // the 4-column grid (a full row when that row is already full).
        $left = 4 - (count($cells) % 4);
        $h .= '<div class="alg-field alg-date' . ($left > 1 ? ' alg-span-' . $left : '') . '">'
            . al_render_date_range($module, $state['range']) . '</div>';
    }
    return $h . '</div></form>';
}

function al_render_date_range(array $module, array $range): string
{
    $mode = $range['mode'];
    $p = $range['params'];
    $thisYear = (int) date('Y');
    $years = range($thisYear, $thisYear - 10);

    $yearSelect = function ($name, $selected) use ($years) {
        $o = '<select class="filter-select" name="' . $name . '">';
        foreach ($years as $y) {
            $o .= '<option value="' . $y . '"' . ((string) $y === (string) $selected ? ' selected' : '') . '>' . $y . '</option>';
        }
        return $o . '</select>';
    };

    $modes = ['all' => 'All dates', 'month' => 'Month', 'year' => 'Year', 'years' => 'Multi-year', 'month_range' => 'Custom Month Range', 'custom' => 'Custom range'];
    $h = '<fieldset class="al-range" data-al-range>';
    $h .= '<legend class="al-range-legend">' . al_h($module['date_label']) . '</legend>';
    $h .= '<select class="filter-select" name="range" aria-label="' . al_h($module['date_label']) . ' range" data-al-range-mode>';
    foreach ($modes as $k => $l) {
        $h .= '<option value="' . $k . '"' . ($mode === $k ? ' selected' : '') . '>' . $l . '</option>';
    }
    $h .= '</select>';

    $h .= '<span class="al-range-group" data-al-range-group="month">'
        . al_month_picker('month', (string) ($p['month'] ?? date('Y-m')), 'Month') . '</span>';
    $h .= '<span class="al-range-group" data-al-range-group="year">'
        . $yearSelect('year', $p['year'] ?? $thisYear) . '</span>';
    $h .= '<span class="al-range-group" data-al-range-group="years">'
        . $yearSelect('from_year', $p['from_year'] ?? ($thisYear - 4))
        . '<span class="al-range-sep">to</span>'
        . $yearSelect('to_year', $p['to_year'] ?? $thisYear) . '</span>';
    $h .= '<span class="al-range-group" data-al-range-group="month_range">'
        . al_month_picker('from_month', (string) ($p['from_month'] ?? ''), 'From month')
        . '<span class="al-range-sep">to</span>'
        . al_month_picker('to_month', (string) ($p['to_month'] ?? ''), 'To month') . '</span>';
    $h .= '<span class="al-range-group" data-al-range-group="custom">'
        . '<input type="date" class="filter-select" name="from" value="' . al_h($p['from'] ?? '') . '" aria-label="From date">'
        . '<span class="al-range-sep">to</span>'
        . '<input type="date" class="filter-select" name="to" value="' . al_h($p['to'] ?? '') . '" aria-label="To date"></span>';

    return $h . '</fieldset>';
}

// ------------------------------------------------------------------
// Result bar: count + active-filter chips + report buttons.
// ------------------------------------------------------------------
function al_render_result_bar(mysqli $conn, array $module, array $state, int $total): string
{
    $perPage = al_per_page($module);
    $offset = ($state['page'] - 1) * $perPage;
    if ($total === 0) {
        $countText = 'No ' . strtolower($module['title']) . ' found';
    } else {
        $from = $offset + 1;
        $to = min($offset + $perPage, $total);
        $countText = 'Showing ' . number_format($from) . '–' . number_format($to) . ' of ' . number_format($total)
            . ' ' . ($total === 1 ? strtolower($module['singular']) : strtolower($module['title']));
    }

    $h = '<div class="al-result-bar">';
    $h .= '<p class="al-result-count" role="status">' . al_h($countText) . '</p>';

    $params = al_state_params($state);
    $reportParams = ['module' => $module['key']] + $params;
    // 'hide_report_buttons': the page draws these two buttons itself (doctor My Reports header).
    if (empty($module['hide_report_buttons'])) {
        $h .= '<div class="al-report-actions">'
            . '<a class="btn btn-secondary" target="_blank" rel="noopener" href="' . al_h(al_url('report-print.php', $reportParams)) . '">'
            . al_icon('file', 16) . ' Generate Report</a>'
            // 'report_secondary': the page has its own primary action (User Management's
            // Add User), so Export PDF steps back to the tinted style.
            . '<a class="btn ' . (empty($module['report_secondary']) ? 'btn-primary' : 'btn-tint') . '" target="_blank" rel="noopener" href="' . al_h(al_url('report-print.php', $reportParams + ['autoprint' => 1])) . '">'
            . al_icon('download', 16) . ' Export PDF</a>'
            . '</div>';
    }
    $h .= '</div>';

    $chips = al_describe_state($conn, $module, $state);
    if ($chips) {
        $h .= '<div class="al-chips" aria-label="Active filters">';
        foreach ($chips as $c) {
            $without = $params;
            if ($c['key'] === 'range') {
                unset($without['range'], $without['month'], $without['year'], $without['from_year'], $without['to_year'], $without['from_month'], $without['to_month'], $without['from'], $without['to']);
            } else {
                foreach (($c['keys'] ?? [$c['key']]) as $ck) {
                    unset($without[$ck]);
                }
            }
            $h .= '<a class="al-chip" href="' . al_h(al_page_url($module, $without)) . '" title="Remove this filter">'
                . '<span class="al-chip-label">' . al_h($c['label']) . ':</span> ' . al_h($c['value'])
                . ' <span class="al-chip-x" aria-hidden="true">×</span><span class="sr-only"> (remove)</span></a>';
        }
        $h .= '<a class="al-chip al-chip-clear" href="' . al_h(al_page_url($module)) . '">Clear all</a>';
        $h .= '</div>';
    }
    if (!empty($state['range']['error'])) {
        $h .= '<p class="al-notice">' . al_h($state['range']['error']) . '</p>';
    }
    return $h;
}

// ------------------------------------------------------------------
// Table + empty state.
// ------------------------------------------------------------------
function al_render_table(array $module, array $rows): string
{
    if (!$rows) {
        return '<div class="empty-state al-empty"><div class="empty-illustration">' . al_icon('search', 36) . '</div>'
            . '<p>' . al_h($module['empty_text'] ?? ('No ' . strtolower($module['title']) . ' match your search or filters.')) . '</p>'
            . '<p class="al-empty-hint">Try a different search term, a wider date range, or clear the filters.</p></div>';
    }
    $h = '<div class="table-wrap"><table class="queue-table al-table"><thead><tr>';
    foreach ($module['columns'] as $c) {
        // unit_lc_html: the header is upper-cased by CSS; 'pcs' stays lower case (2026-12-06).
        $h .= '<th scope="col">' . unit_lc_html(al_h($c['label'])) . '</th>';
    }
    // 'no_detail' (2026-12-07): a module with no detail endpoint (staff
    // Submitted Inventory) draws no View button and no clickable rows.
    $detail = empty($module['no_detail']);
    $h .= ($detail ? '<th scope="col"><span class="sr-only">Actions</span></th>' : '') . '</tr></thead><tbody>';
    foreach ($rows as $r) {
        $h .= $detail ? '<tr data-al-detail="' . (int) $r['_id'] . '" tabindex="0">' : '<tr>';
        foreach ($module['columns'] as $c) {
            $h .= '<td data-label="' . al_h($c['label']) . '">' . al_cell_html($c, $r) . '</td>';
        }
        if ($detail) {
            $h .= '<td class="al-row-action"><button type="button" class="btn-view-consult" data-al-detail="' . (int) $r['_id'] . '">View</button></td>';
        }
        $h .= '</tr>';
    }
    return $h . '</tbody></table></div>';
}

function al_render_pagination(array $module, array $state, int $total): string
{
    $pages = (int) ceil($total / al_per_page($module));
    if ($pages <= 1) return '';
    $cur = min($state['page'], $pages);
    $params = al_state_params($state);
    $link = function ($p, $label, $extra = '') use ($module, $params) {
        return '<a class="al-page' . $extra . '" href="' . al_h(al_page_url($module, $params + ['page' => $p])) . '">' . $label . '</a>';
    };
    $h = '<nav class="al-pagination" aria-label="Pages">';
    $h .= $cur > 1 ? $link($cur - 1, '‹ Prev') : '<span class="al-page al-page-disabled">‹ Prev</span>';
    $start = max(1, $cur - 2);
    $end = min($pages, $cur + 2);
    if ($start > 1) $h .= $link(1, '1') . ($start > 2 ? '<span class="al-page-gap">…</span>' : '');
    for ($p = $start; $p <= $end; $p++) {
        $h .= $p === $cur ? '<span class="al-page al-page-current" aria-current="page">' . $p . '</span>' : $link($p, (string) $p);
    }
    if ($end < $pages) $h .= ($end < $pages - 1 ? '<span class="al-page-gap">…</span>' : '') . $link($pages, (string) $pages);
    $h .= $cur < $pages ? $link($cur + 1, 'Next ›') : '<span class="al-page al-page-disabled">Next ›</span>';
    return $h . '</nav>';
}

// ------------------------------------------------------------------
// Detail panel shell - filled by assets/js/admin-list.js from
// records-actions.php?action=detail.
// ------------------------------------------------------------------
//
// 2026-12-05: one floating panel for every module and portal (replaces the
// right-hand drawer and the Patient Records pop-up). Fixed header (avatar,
// title, subtitle + badge, fact chips, link button, Print, close); the body
// holds the fact cards and the tabbed lists. Design: docs/view-details-prototype.html.
function al_render_drawer(array $module): string
{
    return '<div class="al-panel-backdrop" id="alPanel" data-module="' . al_h($module['key']) . '" hidden>'
        . '<div class="al-panel" role="dialog" aria-modal="true" aria-labelledby="alPanelTitle">'
        . '<header class="al-panel-head">'
        . '<div class="al-avatar" id="alPanelAvatar" aria-hidden="true"></div>'
        . '<div class="al-panel-headtext">'
        . '<h2 class="al-panel-title" id="alPanelTitle">' . al_h($module['singular']) . ' details</h2>'
        . '<p class="al-panel-sub" id="alPanelSub"></p>'
        . '<div class="al-facts" id="alPanelFacts" hidden></div>'
        . '</div>'
        . '<div class="al-panel-actions">'
        . '<span id="alPanelLink"></span>'
        . '<button type="button" class="btn btn-primary al-panel-btn" data-al-print aria-label="Print">' . al_icon('print', 16) . '<span>Print</span></button>'
        . '</div>'
        . '<button type="button" class="al-panel-close" data-al-close aria-label="Close panel">' . al_icon('close', 20) . '</button>'
        . '</header>'
        . '<div class="al-panel-body" id="alPanelBody" aria-live="polite"></div>'
        . '</div></div>';
}

/**
 * Everything a module list page needs, in order. Returns the HTML for the
 * content area (below the page header).
 */
function al_render_module(mysqli $conn, array $module, array $state): string
{
    $total = al_count($conn, $module, $state);
    $perPage = al_per_page($module);
    $pages = max(1, (int) ceil($total / $perPage));
    if ($state['page'] > $pages) $state['page'] = $pages;
    $rows = al_rows($conn, $module, $state, $perPage, ($state['page'] - 1) * $perPage);

    return (empty($module['hide_metrics']) ? al_render_metrics($conn, $module, $state) : '')
        . '<section class="card al-card">'
        . al_render_toolbar($conn, $module, $state)
        . al_render_result_bar($conn, $module, $state, $total)
        . al_render_table($module, $rows)
        . al_render_pagination($module, $state, $total)
        . '</section>'
        . (empty($module['no_detail']) ? al_render_drawer($module) : '');
}

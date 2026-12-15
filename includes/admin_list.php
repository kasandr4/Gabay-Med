<?php
// includes/admin_list.php
// Shared engine behind every admin records module (Patients, Doctors,
// Appointments, Laboratory, Inventory) - CHECKPOINT 1, 2026-09-22.
//
// WHY ONE ENGINE: the admin dashboard's metric cards (Checkpoint 7) must
// show the SAME number the destination list shows after clicking. The only
// way to guarantee that is for both to run the SAME query. So every module
// is a plain definition array (admin/includes/records/<module>.php) and
// every count, list page, metric card, report and dashboard number goes
// through al_where() below. Nothing builds its own ad-hoc COUNT(*).
//
// FILTER STATE lives entirely in the URL (GET), so:
//   - a metric card is just a link carrying its preset filters,
//   - the Report / Export PDF buttons carry exactly what the admin searched,
//   - back/forward and bookmarks restore the same view.
//
// Module definition contract (keys a module file returns):
//   key, title, singular, page            identity + list page filename
//   from                                  FROM clause incl. joins (no WHERE)
//   base_where                            string[] always-applied conditions
//   id_column                             unique row id expression
//   group_by (optional)                   GROUP BY expression when the FROM
//                                         fans out (then counts use DISTINCT)
//   date_column, date_label               column the date-range applies to
//   search => [cols[], placeholder, id_column?]
//   filters => [key => [label, type(select|text), options|options_fn,
//                       where(fn($value): [sql, types, params])]]
//   columns => [[key, label, sql, type?(text|date|datetime|pill|number|links),
//                pill_map?, links?]]
//                'links' (2026-12-08): screen-only buttons built from the
//                column's value (a record id), e.g. a saved count report's
//                Excel / Word / PDF exports; links => [[label, url with
//                {v}, new tab?]]. Left out of printed reports.
//   report_name (optional)                the report's own name for the
//                                         Reports page ("Medicine Stock"):
//                                         report-print.php?named=1 titles it
//                                         "<report_name> as of <period>"
//   default_sort                          ORDER BY expression
//   sorts (optional) => [key => [label, sql]]
//   default_sort_label (optional)         Sort menu's first option (default 'Default order')
//   search raw (optional) => string[]     extra search conditions, each with
//                                         '?' placeholders bound to the LIKE
//                                         pattern (e.g. an EXISTS on a child table)
//   per_page (optional)                   rows per page (default AL_PER_PAGE)
//   empty_text (optional)                 empty-state line when nothing matches
//   no_detail (optional)                  no View button / detail panel (no endpoint)
//   metrics => [[key, label, preset[], accent, icon]]
//   summary_groups (optional) => [[label, sql, labels?[]]]
//   detail => fn(mysqli $conn, int $id): ?array   (drawer payload)

// Callers include config/db.php themselves and pass $conn in.

const AL_PER_PAGE       = 25;
const AL_REPORT_MAX     = 5000;   // hard cap on rows in one printed report
const AL_MAX_YEAR_SPAN  = 20;     // multi-year guard
const AL_MAX_MONTH_SPAN = 24;     // month-range guard (2 years' worth of months)
const AL_TEXT_MAX       = 100;    // max length of any free-text filter

// ============================================================
// Module registry
// ============================================================

/**
 * Whitelist of module keys -> definition files. A module only becomes
 * reachable (list page, detail endpoint, report) once its file exists,
 * so modules can be added one checkpoint at a time.
 */
function al_registry(string $portal = 'admin'): array
{
    $dir = __DIR__ . '/../admin/includes/records/';
    $known = [
        'patients',
        'doctors',
        'appointments',
        'laboratory',
        'inventory',
        'stock-batches',
        'stock-issued',
        'restock-requests',
        'users',          // User Management (2026-12-05) - admin/includes/user-management-module.php
        'users-archived', // its Archived view
        'user-closures',  // its Closure requests view (2026-12-06, includes/account_closure.php)
        'messages',       // landing page "Send a message" (2026-12-14, includes/contact_messages.php)
        'my-patients', // doctor portal only (doctor/includes/records/my-patients.php) - no admin file
        'expired-medicines', // pharmacist portal only (pharmacist/includes/records/expired-medicines.php)
        'submitted-inventory', // staff portal only (staff/includes/records/submitted-inventory.php, 2026-12-07)
        'inventory-counts', // pharmacist portal only (pharmacist/includes/records/inventory-counts.php, 2026-12-08)
    ];
    $out = [];
    foreach ($known as $key) {
        if (is_file($dir . $key . '.php')) {
            $out[$key] = $dir . $key . '.php';
        }
    }
    // Non-admin portals (e.g. 'doctor', 'pharmacist') get ONLY the modules
    // they have their own file for, at <portal>/includes/records/<key>.php
    // - it wraps the admin definition and overrides page/scope.
    //
    // SECURITY FIX 2026-09-24: this used to FALL BACK to the admin
    // definition for every key the portal didn't override, which exposed
    // admin-only records through the portal's own endpoints - e.g. a doctor
    // could read any patient's lab orders, the inventory or purchase
    // requests via doctor/records-actions.php?module=laboratory, and a
    // pharmacist could read patient records. A portal now sees nothing it
    // hasn't been given a module for; unknown keys return null (-> 404).
    if ($portal !== 'admin') {
        $portalDir = __DIR__ . '/../' . $portal . '/includes/records/';
        $portalOut = [];
        foreach ($known as $key) {
            if (is_file($portalDir . $key . '.php')) {
                $portalOut[$key] = $portalDir . $key . '.php';
            }
        }
        $out = $portalOut;
    }
    // Test hook: lets the checkpoint harness register a fixture module
    // without shipping a fake module file. Never set in the app itself.
    if (!empty($GLOBALS['AL_EXTRA_MODULES']) && is_array($GLOBALS['AL_EXTRA_MODULES'])) {
        $out = array_merge($out, $GLOBALS['AL_EXTRA_MODULES']);
    }
    return $out;
}

function al_load_module(string $key, string $portal = 'admin'): ?array
{
    static $cache = [];
    $cacheKey = $portal . ':' . $key;
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }
    $registry = al_registry($portal);
    if (!isset($registry[$key])) {
        return null;
    }
    $def = require $registry[$key];
    if (!is_array($def)) {
        return null;
    }
    $def += [
        'base_where' => [],
        'group_by' => null,
        'filters' => [],
        'metrics' => [],
        'sorts' => [],
        'summary_groups' => [],
        'date_column' => null,
        'date_label' => 'Date',
        'search' => ['cols' => [], 'placeholder' => 'Search...'],
    ];
    return $cache[$cacheKey] = $def;
}

// ============================================================
// Date range
// ============================================================

/**
 * Normalizes the date-range part of a request into
 *   [mode, start (Y-m-d|null), end (Y-m-d|null, inclusive), label, params, error]
 * Modes: all | month | year | years | custom. Invalid input falls back to
 * 'all' with an error message instead of silently guessing.
 */
function al_date_range(array $get): array
{
    $mode = $get['range'] ?? 'all';
    $none = ['mode' => 'all', 'start' => null, 'end' => null, 'label' => 'All dates', 'params' => [], 'error' => null];

    $validDate = function ($s) {
        if (!is_string($s) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return null;
        $d = DateTime::createFromFormat('!Y-m-d', $s);
        return ($d && $d->format('Y-m-d') === $s) ? $d : null;
    };
    $validYear = function ($s) {
        return (is_string($s) || is_int($s)) && preg_match('/^\d{4}$/', (string) $s)
            && (int) $s >= 1990 && (int) $s <= 2100 ? (int) $s : null;
    };

    switch ($mode) {
        case 'month':
            $m = $get['month'] ?? date('Y-m');
            if (!is_string($m) || !preg_match('/^(\d{4})-(\d{2})$/', $m, $mm) || (int) $mm[2] < 1 || (int) $mm[2] > 12) {
                return ['error' => 'Invalid month selected - showing all dates.'] + $none;
            }
            $start = new DateTime("{$mm[1]}-{$mm[2]}-01");
            $end = (clone $start)->modify('last day of this month');
            return [
                'mode' => 'month',
                'start' => $start->format('Y-m-d'),
                'end' => $end->format('Y-m-d'),
                'label' => $start->format('F Y'),
                'params' => ['month' => $m],
                'error' => null
            ];

        case 'year':
            $y = $validYear($get['year'] ?? date('Y'));
            if ($y === null) return ['error' => 'Invalid year selected - showing all dates.'] + $none;
            return [
                'mode' => 'year',
                'start' => "$y-01-01",
                'end' => "$y-12-31",
                'label' => "Year $y",
                'params' => ['year' => (string) $y],
                'error' => null
            ];

        case 'years':
            $a = $validYear($get['from_year'] ?? '');
            $b = $validYear($get['to_year'] ?? '');
            if ($a === null || $b === null) return ['error' => 'Invalid year range - showing all dates.'] + $none;
            if ($a > $b) [$a, $b] = [$b, $a];
            if ($b - $a + 1 > AL_MAX_YEAR_SPAN) {
                return ['error' => 'Year range can cover at most ' . AL_MAX_YEAR_SPAN . ' years - showing all dates.'] + $none;
            }
            return [
                'mode' => 'years',
                'start' => "$a-01-01",
                'end' => "$b-12-31",
                'label' => $a === $b ? "Year $a" : "Years {$a}–{$b}",
                'params' => ['from_year' => (string) $a, 'to_year' => (string) $b],
                'error' => null
            ];

        case 'month_range':
            $mFrom = $get['from_month'] ?? '';
            $mTo = $get['to_month'] ?? '';
            $validMonth = function ($s) {
                if (!is_string($s) || !preg_match('/^(\d{4})-(\d{2})$/', $s, $mm) || (int) $mm[2] < 1 || (int) $mm[2] > 12) {
                    return null;
                }
                return new DateTime("{$mm[1]}-{$mm[2]}-01");
            };
            $a = $validMonth($mFrom);
            $b = $validMonth($mTo);
            if (!$a || !$b) return ['error' => 'Pick both a start and an end month - showing all dates.'] + $none;
            if ($a > $b) [$a, $b] = [$b, $a];
            $spanMonths = ((int) $b->format('Y') - (int) $a->format('Y')) * 12 + ((int) $b->format('n') - (int) $a->format('n')) + 1;
            if ($spanMonths > AL_MAX_MONTH_SPAN) {
                return ['error' => 'Month range can cover at most ' . AL_MAX_MONTH_SPAN . ' months - showing all dates.'] + $none;
            }
            $end = (clone $b)->modify('last day of this month');
            $label = $a->format('M Y') === $b->format('M Y')
                ? $a->format('M Y')
                : $a->format('M Y') . ' – ' . $b->format('M Y');
            return [
                'mode' => 'month_range',
                'start' => $a->format('Y-m-d'),
                'end' => $end->format('Y-m-d'),
                'label' => $label,
                'params' => ['from_month' => $a->format('Y-m'), 'to_month' => $b->format('Y-m')],
                'error' => null
            ];

        case 'custom':
            $f = $validDate($get['from'] ?? '');
            $t = $validDate($get['to'] ?? '');
            if (!$f || !$t) return ['error' => 'Pick both a start and an end date - showing all dates.'] + $none;
            if ($f > $t) [$f, $t] = [$t, $f];
            $label = $f->format('M j, Y') . ' – ' . $t->format('M j, Y');
            return [
                'mode' => 'custom',
                'start' => $f->format('Y-m-d'),
                'end' => $t->format('Y-m-d'),
                'label' => $label,
                'params' => ['from' => $f->format('Y-m-d'), 'to' => $t->format('Y-m-d')],
                'error' => null
            ];

        default:
            return $none;
    }
}

// ============================================================
// Filter state
// ============================================================

/**
 * Reads GET into a normalized state. Unknown filter keys and select
 * values that aren't in the option list are dropped (never passed to SQL).
 */
function al_state(mysqli $conn, array $module, array $get): array
{
    $q = trim((string) ($get['q'] ?? ''));
    $q = al_truncate($q);

    $filters = [];
    foreach ($module['filters'] as $key => $f) {
        if (!isset($get[$key]) || $get[$key] === '' || $get[$key] === 'all') continue;
        $val = trim((string) $get[$key]);
        if (($f['type'] ?? 'select') === 'select') {
            $opts = al_filter_options($conn, $f);
            if (!array_key_exists($val, $opts)) continue;
        } elseif (($f['type'] ?? 'select') === 'number') {
            // Whole numbers only (e.g. an age range, 2026-12-05); anything
            // else, or outside min..max, is dropped like an unknown option.
            if (!ctype_digit($val)) continue;
            if ((int) $val < ($f['min'] ?? 0) || (int) $val > ($f['max'] ?? 1000000)) continue;
            $val = (string) (int) $val;
        } else {
            $val = al_truncate($val);
            if ($val === '') continue;
        }
        $filters[$key] = $val;
    }

    $sort = (string) ($get['sort'] ?? '');
    if (!isset($module['sorts'][$sort])) $sort = '';

    return [
        'q'       => $q,
        'filters' => $filters,
        'range'   => $module['date_column'] ? al_date_range($get) : al_date_range([]),
        'sort'    => $sort,
        'page'    => max(1, (int) ($get['page'] ?? 1)),
    ];
}

/** UTF-8-safe truncation without depending on the mbstring extension. */
function al_truncate(string $s, int $max = AL_TEXT_MAX): string
{
    if (preg_match('/^.{0,' . $max . '}/us', $s, $m)) {
        return $m[0];
    }
    return substr($s, 0, $max); // invalid UTF-8: fall back to bytes
}

function al_filter_options(mysqli $conn, array $filter): array
{
    if (isset($filter['options_fn']) && is_callable($filter['options_fn'])) {
        return $filter['options_fn']($conn);
    }
    return $filter['options'] ?? [];
}

/** State -> flat GET params (page excluded unless asked). */
function al_state_params(array $state, bool $withPage = false): array
{
    $p = [];
    if ($state['q'] !== '') $p['q'] = $state['q'];
    foreach ($state['filters'] as $k => $v) $p[$k] = $v;
    if ($state['range']['mode'] !== 'all') {
        $p['range'] = $state['range']['mode'];
        $p += $state['range']['params'];
    } elseif (!empty($state['keep_all'])) {
        // A page whose period defaults to something else (My Reports > Stock
        // Issued opens on the current month) sets 'keep_all', so "All dates"
        // survives paging, chips and the report buttons (2026-12-08).
        $p['range'] = 'all';
    }
    if ($state['sort'] !== '') $p['sort'] = $state['sort'];
    if ($withPage && $state['page'] > 1) $p['page'] = $state['page'];
    return $p;
}

function al_url(string $base, array $params): string
{
    return $params ? $base . '?' . http_build_query($params) : $base;
}

/**
 * URL on a module's page that keeps the module's fixed params. A module shown
 * inside the tabbed Reports page carries ['tab' => 'patients'] in
 * $module['carry'], so every link and form it draws stays on that tab.
 */
function al_page_url(array $module, array $params = []): string
{
    return al_url($module['page'], ($module['carry'] ?? []) + $params);
}

/** URL for a metric card: ONLY its preset filters - same set its count used. */
function al_metric_url(array $module, array $metric): string
{
    return al_page_url($module, $metric['preset']);
}

/** True when the page is showing exactly a metric's preset (card highlighted). */
function al_metric_is_active(array $state, array $metric): bool
{
    $p = al_state_params($state);
    ksort($p);
    $preset = array_map('strval', $metric['preset']);
    ksort($preset);
    return $p === $preset;
}

// ============================================================
// Query building (the single source of truth)
// ============================================================

/**
 * Builds WHERE for a state. $extraFilters are applied IN ADDITION (AND) to
 * the state's own filters - used for report summaries, where a metric is
 * counted inside whatever the admin already filtered to.
 * Returns [sql, types, params].
 */
function al_where(mysqli $conn, array $module, array $state, array $extraFilters = []): array
{
    $clauses = $module['base_where'];
    $types = '';
    $params = [];

    // Search
    if ($state['q'] !== '' && (!empty($module['search']['cols']) || !empty($module['search']['raw']))) {
        $or = [];
        // Mobile numbers are saved as +639... (2026-10-15, 059_phone_plus63.sql);
        // a search typed the old way (0917...) looks for that too.
        require_once __DIR__ . '/input_rules.php';
        $phoneAlt = phone_search_alt($state['q']);
        foreach ($module['search']['cols'] as $col) {
            $or[] = "$col LIKE ?";
            $types .= 's';
            $params[] = '%' . al_like_escape($state['q']) . '%';
            if ($phoneAlt !== null) {
                $or[] = "$col LIKE ?";
                $types .= 's';
                $params[] = '%' . al_like_escape($phoneAlt) . '%';
            }
        }
        // Digits-only columns (2026-12-08, e.g. PhilHealth numbers saved as 12
        // digits): "12-3456 789" is also searched as "123456789", against the
        // column with any old dashes / spaces removed.
        $qDigits = preg_replace('/[\s-]/', '', $state['q']);
        if (!empty($module['search']['digits_cols']) && $qDigits !== $state['q'] && ctype_digit($qDigits) && strlen($qDigits) >= 4) {
            foreach ($module['search']['digits_cols'] as $col) {
                $or[] = "REPLACE(REPLACE($col, '-', ''), ' ', '') LIKE ?";
                $types .= 's';
                $params[] = '%' . $qDigits . '%';
            }
        }
        // Raw conditions (2026-12-07): each '?' gets the same LIKE pattern.
        foreach (($module['search']['raw'] ?? []) as $rawSql) {
            $or[] = "($rawSql)";
            for ($i = substr_count($rawSql, '?'); $i > 0; $i--) {
                $types .= 's';
                $params[] = '%' . al_like_escape($state['q']) . '%';
            }
        }
        $idCol = $module['search']['id_column'] ?? null;
        if ($idCol && ctype_digit($state['q'])) {
            $or[] = "$idCol = ?";
            $types .= 'i';
            $params[] = (int) $state['q'];
        }
        $clauses[] = '(' . implode(' OR ', $or) . ')';
    }

    // Filters (state first, then extras - both ANDed)
    // Filter callables are called as where($value, $conn): most only need
    // the value and simply declare fn($v), which PHP allows - the extra
    // argument is ignored. Filters whose condition can't be expressed in
    // SQL alone (e.g. "scheduled today", which must go through
    // resolve_effective_schedule() so it can't drift from booking) use the
    // connection to resolve a set of ids first.
    $applyFilter = function ($key, $val) use ($module, $conn, &$clauses, &$types, &$params) {
        if (!isset($module['filters'][$key]['where'])) return;
        [$sql, $t, $p] = $module['filters'][$key]['where']($val, $conn);
        if ($sql === '' || $sql === null) return;
        $clauses[] = "($sql)";
        $types .= $t;
        foreach ($p as $x) $params[] = $x;
    };
    foreach ($state['filters'] as $k => $v) $applyFilter($k, $v);
    foreach ($extraFilters as $k => $v) $applyFilter($k, (string) $v);

    // Date range - half-open on the day after `end`, so it works the same
    // for DATE, DATETIME and TIMESTAMP columns without DATE() wrapping.
    $r = $state['range'];
    if ($module['date_column'] && $r['start'] !== null) {
        $clauses[] = "{$module['date_column']} >= ? AND {$module['date_column']} < DATE_ADD(?, INTERVAL 1 DAY)";
        $types .= 'ss';
        $params[] = $r['start'];
        $params[] = $r['end'];
    }

    $sql = $clauses ? 'WHERE ' . implode(' AND ', $clauses) : '';
    return [$sql, $types, $params];
}

/** Rows per page for a module ($module['per_page'], else AL_PER_PAGE). */
function al_per_page(array $module): int
{
    $n = (int) ($module['per_page'] ?? AL_PER_PAGE);
    return $n > 0 ? $n : AL_PER_PAGE;
}

function al_like_escape(string $s): string
{
    return addcslashes($s, '%_\\');
}

function al_exec(mysqli $conn, string $sql, string $types, array $params): mysqli_result
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Query prepare failed: ' . $conn->error);
    }
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    $stmt->close();
    return $res;
}

/** Number of records matching the state (+ optional extra filters). */
function al_count(mysqli $conn, array $module, array $state, array $extraFilters = []): int
{
    [$where, $types, $params] = al_where($conn, $module, $state, $extraFilters);
    $expr = $module['group_by'] ? "COUNT(DISTINCT {$module['id_column']})" : 'COUNT(*)';
    $res = al_exec($conn, "SELECT $expr AS c FROM {$module['from']} $where", $types, $params);
    return (int) ($res->fetch_assoc()['c'] ?? 0);
}

/**
 * Count for a metric card: a clean state carrying ONLY the preset. The card
 * links to al_metric_url(), which rebuilds exactly this state - so the card
 * number and the destination's result count come from the same query.
 * Also what the admin dashboard will call in Checkpoint 7.
 */
function al_metric_count(mysqli $conn, array $module, array $metric): int
{
    return al_count($conn, $module, al_state($conn, $module, $metric['preset']));
}

/** Rows for the list (paged) or the report (all, capped). */
function al_rows(mysqli $conn, array $module, array $state, ?int $limit = AL_PER_PAGE, int $offset = 0): array
{
    [$where, $types, $params] = al_where($conn, $module, $state);
    $select = ["{$module['id_column']} AS _id"];
    foreach ($module['columns'] as $c) {
        if (isset($c['compute'])) continue; // filled in PHP after the fetch
        $select[] = "{$c['sql']} AS `{$c['key']}`";
    }
    $order = $state['sort'] !== '' ? $module['sorts'][$state['sort']]['sql'] : $module['default_sort'];
    $sql = 'SELECT ' . implode(', ', $select) . " FROM {$module['from']} $where"
        . ($module['group_by'] ? " GROUP BY {$module['group_by']}" : '')
        . " ORDER BY $order";
    if ($limit !== null) {
        $sql .= ' LIMIT ? OFFSET ?';
        $types .= 'ii';
        $params[] = $limit;
        $params[] = $offset;
    }
    $rows = al_exec($conn, $sql, $types, $params)->fetch_all(MYSQLI_ASSOC);

    // Computed columns: a value that can't come from one SQL expression
    // because it has to go through shared PHP logic (schedule resolution,
    // for instance). Filled here so the list table and the printed report
    // both get it from al_rows() and can't disagree.
    $computed = array_filter($module['columns'], fn($c) => isset($c['compute']));
    foreach ($computed as $c) {
        foreach ($rows as &$row) {
            $row[$c['key']] = $c['compute']($conn, $row);
        }
        unset($row);
    }
    return $rows;
}

/** Breakdown tables for the report summary, inside the current state. */
function al_summary_groups(mysqli $conn, array $module, array $state): array
{
    $out = [];
    foreach ($module['summary_groups'] as $g) {
        [$where, $types, $params] = al_where($conn, $module, $state);
        $expr = $module['group_by'] ? "COUNT(DISTINCT {$module['id_column']})" : 'COUNT(*)';
        $res = al_exec(
            $conn,
            "SELECT {$g['sql']} AS grp, $expr AS c FROM {$module['from']} $where GROUP BY grp ORDER BY c DESC, grp ASC",
            $types,
            $params
        );
        $rows = [];
        $total = 0;
        while ($r = $res->fetch_assoc()) {
            $key = $r['grp'];
            $label = $key === null || $key === '' ? 'Not specified' : (($g['labels'][$key] ?? null) ?: (string) $key);
            $rows[] = [$label, (int) $r['c']];
            $total += (int) $r['c'];
        }
        $out[] = ['label' => $g['label'], 'rows' => $rows, 'total' => $total];
    }
    return $out;
}

/**
 * A module's metric counts, each intersected with a report period (the
 * SAME "within period" logic report-print.php used before Checkpoint 4,
 * now shared so any page - like the overall report - can reuse it. A
 * metric carrying its own date window (e.g. "Registered This Month") gets
 * that window intersected with $state['range'] rather than replacing it,
 * so a metric's own preset period never leaks outside the report's period.
 */
function al_period_metrics(mysqli $conn, array $module, array $state): array
{
    $out = [];
    foreach ($module['metrics'] as $m) {
        $s = $state;
        $preset = $m['preset'];
        $label = isset($preset['range']) ? $m['label'] . ' (within period)' : $m['label'];
        if (isset($preset['range'])) {
            $pr = al_date_range($preset);
            if ($s['range']['start'] === null) {
                $s['range'] = $pr;
            } elseif ($pr['start'] !== null) {
                $start = max($s['range']['start'], $pr['start']);
                $end = min($s['range']['end'], $pr['end']);
                if ($start > $end) {
                    $out[] = [$label, 0];
                    continue;
                }
                $s['range']['start'] = $start;
                $s['range']['end'] = $end;
            }
        }
        $extra = array_intersect_key($preset, $module['filters']);
        $out[] = [$label, al_count($conn, $module, $s, $extra)];
    }
    return $out;
}

// ============================================================
// Formatting (shared by the list table and the printed report)
// ============================================================

function al_cell_text(array $col, array $row): string
{
    $v = $row[$col['key']] ?? null;
    if (($col['type'] ?? '') === 'links') return ''; // screen-only buttons
    if ($v === null || $v === '') return '—';
    switch ($col['type'] ?? 'text') {
        case 'date':
            return date('M j, Y', strtotime($v));
        case 'datetime':
            return date('M j, Y g:i A', strtotime($v));
        case 'number':
            return number_format((float) $v, (floor((float) $v) == (float) $v) ? 0 : 2);
        case 'pill':
            return $col['pill_map'][$v][0] ?? ucwords(str_replace('_', ' ', (string) $v));
        case 'pack':
            // "432 (4 boxes + 32 pcs)" - see al_pack_parts().
            [$pieces, $breakdown] = al_pack_parts((string) $v);
            return number_format($pieces) . ($breakdown !== '' ? ' (' . $breakdown . ')' : '');
        default:
            return (string) $v;
    }
}

/**
 * 'pack' columns (2026-10-06, boxes + pieces; strips removed 2026-12-03): the
 * column's SQL gives "pieces|per box|box label|unit"; returns
 * [pieces, "4 boxes + 32 pcs"] - the breakdown is '' when the
 * medicine has no box size (it then reads in pieces only, as before).
 */
function al_pack_parts(string $packed): array
{
    require_once __DIR__ . '/pack_units.php';
    $p = explode('|', $packed);
    $pieces = (int) ($p[0] ?? 0);
    $pack = pack_of([
        'units_per_box' => (int) ($p[1] ?? 1),
        'box_label' => $p[2] ?? 'Box',
        'unit' => $p[3] ?? 'PCS',
    ]);
    return [$pieces, $pack['box'] ? pack_breakdown($pieces, $pack) : ''];
}

function al_cell_html(array $col, array $row): string
{
    if (($col['type'] ?? '') === 'pack' && ($row[$col['key']] ?? null) !== null) {
        [$pieces, $breakdown] = al_pack_parts((string) $row[$col['key']]);
        return '<span class="num">' . number_format($pieces) . '</span>' . ($breakdown !== ''
            ? '<span class="al-pack" style="display:block;font-size:12px;color:var(--text-muted,var(--gm-n-600));white-space:nowrap;font-weight:500">' . htmlspecialchars($breakdown) . '</span>'
            : '');
    }
    if (($col['type'] ?? '') === 'links') {
        // Screen-only buttons (2026-12-08); the value is a record id.
        $id = (int) ($row[$col['key']] ?? 0);
        if ($id <= 0) return '—';
        $h = '<span class="al-links">';
        foreach (($col['links'] ?? []) as $l) {
            $h .= '<a class="btn btn-secondary al-link-btn" href="' . htmlspecialchars(str_replace('{v}', (string) $id, $l[1])) . '"'
                . (!empty($l[2]) ? ' target="_blank" rel="noopener"' : '')
                . (!empty($l[3]) ? ' title="' . htmlspecialchars($l[3]) . '"' : '') . '>' . htmlspecialchars($l[0]) . '</a>';
        }
        return $h . '</span>';
    }
    $text = htmlspecialchars(al_cell_text($col, $row));
    if (($col['type'] ?? '') === 'pill' && ($row[$col['key']] ?? null) !== null) {
        $tone = $col['pill_map'][$row[$col['key']]][1] ?? 'gray';
        return '<span class="status-pill al-pill al-pill-' . htmlspecialchars($tone) . '">' . $text . '</span>';
    }
    // .num (2026-12-14, tokens.css): dates, counts, quantities and
    // reference / lot / batch numbers get the slashed zero and equal-width
    // digits, so columns line up and 0 / O can't be confused.
    if ($text !== '' && $text !== '—' && al_cell_is_num($col)) {
        return '<span class="num">' . $text . '</span>';
    }
    return $text;
}

/** True for columns whose values are numbers people read or compare. */
function al_cell_is_num(array $col): bool
{
    if (in_array($col['type'] ?? '', ['date', 'datetime', 'number'], true)) {
        return true;
    }
    return (bool) preg_match('/(^|_)(id|no|ref|lot|batch|qty|stock|units|remaining|total|items|age|expiry|reorder_level|pcs_per_box|boxes_left|received_units)$/', (string) ($col['key'] ?? ''));
}

/** Human-readable list of what's applied, for chips and the report header. */
require_once __DIR__ . '/age_groups.php';

function al_describe_state(mysqli $conn, array $module, array $state): array
{
    $out = [];
    if ($state['q'] !== '') {
        $out[] = ['key' => 'q', 'label' => 'Search', 'value' => $state['q']];
    }
    $groupsDone = [];
    foreach ($state['filters'] as $k => $v) {
        $f = $module['filters'][$k];
        // Filters sharing a 'group' (age_from + age_to) make ONE chip, e.g.
        // "Age range: 12 to 15 · Child to Teen (minors)"; removing it clears
        // both ('keys'). 2026-12-05.
        $g = $f['group'] ?? null;
        if ($g !== null) {
            if (isset($groupsDone[$g])) continue;
            $groupsDone[$g] = true;
            $keys = [];
            $vals = [];
            $gLabel = $f['label'];
            $isAge = false;
            foreach ($module['filters'] as $gk => $gf) {
                if (($gf['group'] ?? null) !== $g) continue;
                $keys[] = $gk;
                $vals[] = isset($state['filters'][$gk]) ? (int) $state['filters'][$gk] : null;
                if (isset($gf['group_label'])) $gLabel = $gf['group_label'];
                if (($gf['hint'] ?? '') === 'age') $isAge = true;
            }
            $entry = ['key' => $keys[0], 'keys' => $keys, 'label' => $gLabel];
            if ($isAge) {
                $from = $vals[0] ?? null;
                $to = $vals[1] ?? null;
                $band = age_range_label($from, $to);
                $entry['value'] = age_range_text($from, $to) . ($band !== '' ? ' · ' . $band : '');
                $entry['age'] = [$from, $to];
            } else {
                $entry['value'] = implode(' to ', array_filter($vals, fn($x) => $x !== null));
            }
            $out[] = $entry;
            continue;
        }
        $display = $v;
        if (($f['type'] ?? 'select') === 'select') {
            $display = al_filter_options($conn, $f)[$v] ?? $v;
        }
        if (isset($f['display']) && is_callable($f['display'])) {
            $display = $f['display']($conn, $v);
        }
        $out[] = ['key' => $k, 'label' => $f['label'], 'value' => $display];
    }
    if ($state['range']['mode'] !== 'all') {
        $out[] = ['key' => 'range', 'label' => $module['date_label'], 'value' => $state['range']['label']];
    }
    return $out;
}

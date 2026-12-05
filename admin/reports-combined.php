<?php
// admin/reports-combined.php
// (2026-12-04: this is the former admin/reports.php, kept as the "Combined
// report" - every module in ONE printable report. admin/reports.php is now the
// tabbed Reports page, one tab per record type.)
// "Reports" — Admin Portal. Replaces the old hospital-reports.php hub and
// inventory-reports.php (both removed): those were hand-built, partly
// fabricated dashboards. This page is built entirely from the same shared
// records engine (includes/admin_list.php) every Records/Inventory module
// list page already uses, so every number here is guaranteed to match
// what you'd see if you opened that module's own page for the same period.
//
// One time frame (Years or Months, chosen above) is applied across every
// selected module (all of them by default; tick just the ones you want in
// the Modules picker) in Records (Patients, Doctors, Appointments, Laboratory) and
// Inventory (Medicine Stock, Stock Batches, Stock Issued, Restock
// Requests). Each module section shows its own indicator cards and
// breakdown tables (from that module's own 'metrics'/'summary_groups'
// definitions) plus the full row-by-row record list for the period.
// On screen you see all of that; the printed / exported PDF is records-only
// (summary tables hidden, compact row-by-row tables) - see the @media print
// block in assets/css/admin-reports.css.

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once '../includes/admin_list_ui.php';

$today = date('F j, Y');
$current_page = 'reports';

// ------------------------------------------------------------------
// Time frame: Years or Months, GET-driven. Reuses the same 'years' and
// 'month_range' modes the per-module date-range picker already supports,
// just surfaced here as a single top-of-page choice instead of buried in
// each module's own filter bar.
// ------------------------------------------------------------------
$thisYear = (int) date('Y');
$thisMonth = date('Y-m');
$tfMode = (($_GET['tf'] ?? 'years') === 'months') ? 'months' : 'years';

if ($tfMode === 'months') {
    $rangeGet = [
        'range'      => 'month_range',
        'from_month' => $_GET['from_month'] ?? $thisMonth,
        'to_month'   => $_GET['to_month'] ?? $thisMonth,
    ];
} else {
    $rangeGet = [
        'range'     => 'years',
        'from_year' => $_GET['from_year'] ?? (string) $thisYear,
        'to_year'   => $_GET['to_year'] ?? (string) $thisYear,
    ];
}
$range = al_date_range($rangeGet);

// ------------------------------------------------------------------
// Every module this report covers, grouped the same way the sidebar
// groups them (Records / Inventory), in registry order.
// ------------------------------------------------------------------
$reportGroups = [
    'Records'   => ['patients', 'doctors', 'appointments', 'laboratory'],
    'Inventory' => ['inventory', 'stock-batches', 'stock-issued', 'restock-requests'],
];

$generatedAt = date('F j, Y g:i A');
$generatedBy = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')) ?: 'Administrator';

// ------------------------------------------------------------------
// Module selection (2026-09-24): ?m[]=appointments&m[]=stock-batches
// limits the on-screen report AND the printed/exported PDF to just those
// modules. No m[] (first visit) = every module. Unknown keys are ignored,
// and an empty/invalid selection falls back to "all" so the page is never
// blank.
// ------------------------------------------------------------------
$allModuleKeys = array_merge(...array_values($reportGroups));
$selectedKeys = array_values(array_intersect($allModuleKeys, array_map('strval', (array) ($_GET['m'] ?? []))));
if (!$selectedKeys) {
    $selectedKeys = $allModuleKeys;
}
$isSubset = count($selectedKeys) < count($allModuleKeys);

$sections = [];
foreach ($reportGroups as $groupLabel => $keys) {
    foreach ($keys as $key) {
        if (!in_array($key, $selectedKeys, true)) continue;
        $module = al_load_module($key);
        if (!$module) continue; // module not installed yet - skip rather than fatal
        $state = ['q' => '', 'filters' => [], 'range' => $range, 'sort' => '', 'page' => 1];
        $total = al_count($conn, $module, $state);
        $sections[] = [
            'group'     => $groupLabel,
            'module'    => $module,
            'total'     => $total,
            'metrics'   => al_period_metrics($conn, $module, $state),
            'groups'    => al_summary_groups($conn, $module, $state),
            'rows'      => $rows = al_rows($conn, $module, $state, AL_REPORT_MAX, 0),
            'truncated' => $total > count($rows),
        ];
    }
}

$grandTotal = array_sum(array_column($sections, 'total'));
$yearOptions = range($thisYear, $thisYear - 10);

// ---- Print letterhead / footer details (2026-09-24) ----------------------
// Same letterhead + footer treatment as admin/report-print.php (Patient,
// Doctor, Appointment, Laboratory, Inventory reports), so a printed Reports
// page belongs to the same document family instead of looking unbranded.
$reportHospital = [
    'name'  => 'Oriental Mindoro Central District Hospital',
    'short' => 'OMCDH',
];
// Module titles for the picker checkboxes (same registry titles the
// sections use), and a descriptive print title when only some modules are
// selected - "List of All Appointments and Stock Batches" - matching the
// "List of ..." titles of admin/report-print.php.
$moduleTitles = [];
foreach ($allModuleKeys as $k) {
    $m = al_load_module($k);
    if ($m) $moduleTitles[$k] = $m['title'];
}
$selectedTitles = array_values(array_filter(array_map(fn($k) => $moduleTitles[$k] ?? null, $selectedKeys)));
if (!$isSubset || !$selectedTitles) {
    $printTitle = 'Reports';
} elseif (count($selectedTitles) > 3) {
    $printTitle = 'Reports (' . count($selectedTitles) . ' modules)';
} else {
    $last = array_pop($selectedTitles);
    $printTitle = 'List of All ' . ($selectedTitles ? implode(', ', $selectedTitles) . ' and ' : '') . $last;
    $selectedTitles[] = $last;
}
// Heading on the sheet (2026-12-03): title + period, e.g. "Reports — Year 2026".
// $printTitle itself stays plain: the page margin boxes already print the
// period next to it.
$displayTitle = $printTitle . ($range['mode'] !== 'all' ? ' — ' . $range['label'] : '');

/** A PHP string as a CSS @page margin-box content string (see
 *  admin/report-print.php's rp_css_str(), duplicated here since this
 *  page's @page rule needs to live inline for the same reason - the
 *  footer/running-header text is generated per request). */
function reports_css_str(string $s): string
{
    $s = str_replace(['\\', '"', "\n", "\r", '<'], ['\\\\', '\\"', ' ', ' ', '\\3C '], $s);
    return '"' . $s . '"';
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-list.css">
    <link rel="stylesheet" href="../assets/css/admin-reports.css">
    <style>
        /* Same @page margin-box footer + running header as
           admin/report-print.php's letterhead reports, but defined inline
           here (rather than in admin-reports.css) since the content
           strings are generated per request.
           IMPORTANT (2026-09-24 fix): @page must stay top-level, NOT
           nested inside @media print - nesting it stopped Chrome's print
           preview from picking up "size: A4 landscape" at all (it fell
           back to Portrait), which is what pushed whole module sections
           onto page 2 and left page 1 blank below the letterhead. */
        @page {
            size: A4 landscape;
            margin: 14mm 12mm 16mm;

            @top-left {
                content: <?php echo reports_css_str($reportHospital['short'] . ' · ' . $printTitle); ?>;
                font: 8.5pt "Segoe UI", Tahoma, sans-serif;
                color: #3d4650;
                vertical-align: bottom;
                padding-bottom: 2mm;
            }

            @top-right {
                content: <?php echo reports_css_str($range['label']); ?>;
                font: 8.5pt "Segoe UI", Tahoma, sans-serif;
                color: #3d4650;
                vertical-align: bottom;
                padding-bottom: 2mm;
            }

            @bottom-left {
                content: "This is a system-generated report from GabayMed. No signature required.";
                font: 8.5pt "Segoe UI", Tahoma, sans-serif;
                color: #3d4650;
                vertical-align: top;
                padding-top: 2mm;
                border-top: 1px solid #1d5c34;
            }

            @bottom-center {
                content: "Page " counter(page) " of " counter(pages);
                font: bold 8.5pt "Segoe UI", Tahoma, sans-serif;
                color: #1a1f24;
                vertical-align: top;
                padding-top: 2mm;
                border-top: 1px solid #1d5c34;
            }

            @bottom-right {
                content: <?php echo reports_css_str($printTitle . ' · ' . $range['label']); ?>;
                font: 8.5pt "Segoe UI", Tahoma, sans-serif;
                color: #3d4650;
                text-align: right;
                vertical-align: top;
                padding-top: 2mm;
                border-top: 1px solid #1d5c34;
            }
        }

        /* Page 1 has the full letterhead, so no running header there
           (same as admin/report-print.php's @page :first). */
        @page :first {
            @top-left {
                content: none;
            }

            @top-right {
                content: none;
            }
        }
    </style>
</head>

<body>

    <div class="app-shell">

        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content">

            <header class="page-header">
                <div>
                    <h1>Reports</h1>
                    <p class="page-subtitle">Every Records and Inventory module, in one report, for the time frame you choose.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo al_h($today); ?></span>
                    <a class="btn btn-secondary" href="reports.php">&larr; Reports</a>
                    <button type="button" class="btn btn-primary" onclick="window.print()"><?php echo al_icon('download', 16); ?> Print / Export PDF</button>
                </div>
            </header>

            <form class="al-toolbar reports-timeframe-form" method="GET" action="reports-combined.php">
                <select class="filter-select" name="tf" id="tfMode" onchange="this.form.submit()">
                    <option value="years" <?php echo $tfMode === 'years' ? 'selected' : ''; ?>>Years</option>
                    <option value="months" <?php echo $tfMode === 'months' ? 'selected' : ''; ?>>Months</option>
                </select>

                <span class="tf-group" id="tfYears" <?php echo $tfMode !== 'years' ? 'hidden' : ''; ?>>
                    <select class="filter-select" name="from_year">
                        <?php $fy = $range['params']['from_year'] ?? (string) $thisYear; ?>
                        <?php foreach ($yearOptions as $y): ?>
                            <option value="<?php echo $y; ?>" <?php echo ((string) $y === (string) $fy) ? 'selected' : ''; ?>><?php echo $y; ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span class="tf-sep">to</span>
                    <select class="filter-select" name="to_year">
                        <?php $ty = $range['params']['to_year'] ?? (string) $thisYear; ?>
                        <?php foreach ($yearOptions as $y): ?>
                            <option value="<?php echo $y; ?>" <?php echo ((string) $y === (string) $ty) ? 'selected' : ''; ?>><?php echo $y; ?></option>
                        <?php endforeach; ?>
                    </select>
                </span>

                <span class="tf-group" id="tfMonths" <?php echo $tfMode !== 'months' ? 'hidden' : ''; ?>>
                    <?php echo al_month_picker('from_month', (string) ($range['params']['from_month'] ?? $thisMonth), 'From month'); ?>
                    <span class="tf-sep">to</span>
                    <?php echo al_month_picker('to_month', (string) ($range['params']['to_month'] ?? $thisMonth), 'To month'); ?>
                </span>

                <details class="reports-module-picker" <?php echo $isSubset ? 'open' : ''; ?>>
                    <summary class="filter-select">Modules: <strong id="modPickerCount"><?php echo $isSubset ? count($selectedKeys) . ' of ' . count($allModuleKeys) : 'All'; ?></strong></summary>
                    <div class="module-picker-panel">
                        <?php foreach ($reportGroups as $groupLabel => $keys): ?>
                            <fieldset>
                                <legend><?php echo al_h($groupLabel); ?></legend>
                                <?php foreach ($keys as $k): if (!isset($moduleTitles[$k])) continue; ?>
                                    <label>
                                        <input type="checkbox" name="m[]" value="<?php echo al_h($k); ?>" <?php echo in_array($k, $selectedKeys, true) ? 'checked' : ''; ?>>
                                        <?php echo al_h($moduleTitles[$k]); ?>
                                    </label>
                                <?php endforeach; ?>
                            </fieldset>
                        <?php endforeach; ?>
                        <div class="module-picker-actions">
                            <button type="button" class="btn" id="modAll">Select all</button>
                            <button type="button" class="btn" id="modNone">Clear</button>
                        </div>
                    </div>
                </details>

                <button type="submit" class="btn btn-primary">Apply</button>
                <?php if (!empty($range['error'])): ?>
                    <span class="reports-truncated-note"><?php echo al_h($range['error']); ?></span>
                <?php endif; ?>
            </form>

            <div class="reports-print-header">
                <div class="lh">
                    <img class="lh-seal" src="../assets/img/omcdh-seal.jpg" alt="Official seal of the Province of Oriental Mindoro">
                    <div class="lh-text">
                        <span class="lh-gov">Republic of the Philippines &middot; Province of Oriental Mindoro</span>
                        <p class="lh-name"><?php echo al_h($reportHospital['name']); ?></p>
                        <span class="lh-contact">GabayMed Hospital Management System</span>
                    </div>
                </div>
                <div class="stripes" aria-hidden="true">
                    <span class="s-green"></span>
                    <span class="s-red"></span>
                    <span class="s-gold"></span>
                </div>
                <div class="title-strip">
                    <h1><?php echo al_h($displayTitle); ?></h1>
                    <span class="facts">
                        Period: <strong><?php echo al_h($range['label']); ?></strong>
                        &middot; Total records: <strong><?php echo number_format($grandTotal); ?></strong>
                        <?php if ($isSubset): ?>&middot; Modules: <strong><?php echo al_h(implode(', ', array_map(fn($k) => $moduleTitles[$k] ?? $k, $selectedKeys))); ?></strong><?php endif; ?>
                    </span>
                </div>
            </div>

            <?php $currentGroup = null;
            foreach ($sections as $sec): ?>
                <?php if ($sec['group'] !== $currentGroup): $currentGroup = $sec['group']; ?>
                    <h3 class="module-section-group"><?php echo al_h($currentGroup); ?></h3>
                <?php endif; ?>

                <section class="module-section">
                    <h2><?php echo al_h($sec['module']['title']); ?></h2>
                    <p class="module-count"><?php echo number_format($sec['total']); ?> record<?php echo $sec['total'] === 1 ? '' : 's'; ?> &middot; <?php echo al_h($range['label']); ?></p>

                    <div class="reports-summary">
                        <?php if ($sec['metrics']): ?>
                            <table>
                                <thead>
                                    <tr>
                                        <th>Indicator</th>
                                        <th class="num">Count</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($sec['metrics'] as [$label, $count]): ?>
                                        <tr>
                                            <td><?php echo al_h($label); ?></td>
                                            <td class="num"><?php echo number_format($count); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php endif; ?>
                        <?php foreach ($sec['groups'] as $g): ?>
                            <table>
                                <thead>
                                    <tr>
                                        <th><?php echo al_h($g['label']); ?></th>
                                        <th class="num">Count</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (!$g['rows']): ?>
                                        <tr>
                                            <td colspan="2">No records</td>
                                        </tr>
                                    <?php endif; ?>
                                    <?php foreach ($g['rows'] as [$label, $count]): ?>
                                        <tr>
                                            <td><?php echo al_h($label); ?></td>
                                            <td class="num"><?php echo number_format($count); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                                <tfoot>
                                    <tr>
                                        <td>Total</td>
                                        <td class="num"><?php echo number_format($g['total']); ?></td>
                                    </tr>
                                </tfoot>
                            </table>
                        <?php endforeach; ?>
                    </div>

                    <?php if (!$sec['rows']): ?>
                        <p class="reports-empty">No <?php echo al_h(strtolower($sec['module']['title'])); ?> in this period.</p>
                    <?php else: ?>
                        <div class="reports-records-table-wrap">
                            <table class="reports-records-table">
                                <thead>
                                    <tr>
                                        <th class="num">#</th>
                                        <?php foreach ($sec['module']['columns'] as $c): ?>
                                            <th><?php echo al_h($c['label']); ?></th>
                                        <?php endforeach; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($sec['rows'] as $i => $r): ?>
                                        <tr>
                                            <td class="num"><?php echo $i + 1; ?></td>
                                            <?php foreach ($sec['module']['columns'] as $c): ?>
                                                <td><?php echo al_h(al_cell_text($c, $r)); ?></td>
                                            <?php endforeach; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php if ($sec['truncated']): ?>
                            <p class="reports-truncated-note">Showing the first <?php echo number_format(count($sec['rows'])); ?> of <?php echo number_format($sec['total']); ?> records for this module. Narrow the time frame to include the rest.</p>
                        <?php endif; ?>
                    <?php endif; ?>

                    <p class="module-count reports-view-more" style="margin-top:14px">
                        <a href="<?php echo al_h(al_url($sec['module']['page'], $range['params'] + ['range' => $range['mode']])); ?>">View full <?php echo al_h(strtolower($sec['module']['title'])); ?> records &rarr;</a>
                    </p>
                </section>
            <?php endforeach; ?>

            <?php /* Print only (see admin-reports.css): who prepared the report and when, once, at the end. */ ?>
            <div class="reports-closing">
                <span>Prepared by: <strong><?php echo al_h($generatedBy); ?></strong></span>
                <span>Generated <strong><?php echo al_h($generatedAt); ?></strong></span>
            </div>

            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>

        </main>
    </div>

    <script>
        // Toggle the Years / Months picker groups, same pattern as the
        // per-module date-range picker (assets/js/admin-list.js).
        (function() {
            var mode = document.getElementById('tfMode');
            var years = document.getElementById('tfYears');
            var months = document.getElementById('tfMonths');
            if (!mode) return;
            mode.addEventListener('change', function() {
                years.hidden = mode.value !== 'years';
                months.hidden = mode.value !== 'months';
            });
        })();

        // Module picker: Select all / Clear, live count, and never submit an
        // empty selection (the server would fall back to all modules anyway,
        // but this way the person sees why nothing happened).
        (function() {
            var boxes = document.querySelectorAll('.reports-module-picker input[name="m[]"]');
            var count = document.getElementById('modPickerCount');
            if (!boxes.length) return;

            function refresh() {
                var n = 0;
                boxes.forEach(function(b) {
                    if (b.checked) n++;
                });
                count.textContent = (n === boxes.length) ? 'All' : (n + ' of ' + boxes.length);
            }
            boxes.forEach(function(b) {
                b.addEventListener('change', refresh);
            });
            document.getElementById('modAll').addEventListener('click', function() {
                boxes.forEach(function(b) {
                    b.checked = true;
                });
                refresh();
            });
            document.getElementById('modNone').addEventListener('click', function() {
                boxes.forEach(function(b) {
                    b.checked = false;
                });
                refresh();
            });
            document.querySelector('.reports-timeframe-form').addEventListener('submit', function(e) {
                var any = false;
                boxes.forEach(function(b) {
                    if (b.checked) any = true;
                });
                if (!any) {
                    e.preventDefault();
                    alert('Select at least one module to include in the report.');
                }
            });
        })();
    </script>
    <script src="../assets/js/admin-filter-toast.js" defer></script>
</body>

</html>
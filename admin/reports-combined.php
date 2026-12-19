<?php
// admin/reports-combined.php
// Combined Reports - Admin Portal (rebuilt 2026-12-06 from the approved draft
// docs/reports-draft.html; replaces the module picker + stat cards version).
//
// Two tabs (?tab=records|inventory, default records). Each tab is ONE filter
// bar over ONE table, with its own Generate Report / Export PDF:
//   Records   - every visit (appointment) AND every confinement in the
//               period, mixed, newest first (confinement rows carry a grey
//               "Confinement" tag; 2026-12-06):
//               patient, age at the visit, barangay, doctor, symptoms,
//               diagnoses, medicines + lab tests, status, View (the patient's
//               floating details panel). Search covers names, symptoms,
//               diagnoses (incl. their Filipino search terms: ubo, lagnat,
//               sipon), medicines and lab tests.
//   Inventory - every medicine: received / issued in the period, stock left
//               today, nearest expiry, funding, stock status.
// Period (both tabs): Year · Month · Month range · Year range · All dates;
// titles read "... as of 2026" / "as of November 2025 – February 2026".
//
// Queries and titles live in includes/combined_report.php, shared with the
// print sheet (reports-combined-print.php), so the printout is exactly the
// table on screen. Filter state is in the URL; selects apply on change,
// search and age apply on Enter / Apply (assets/js/admin-reports.js).

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once '../includes/admin_list_ui.php';
require_once '../includes/combined_report.php';

$current_page = 'reports';
$today = date('F j, Y');
$tab = ($_GET['tab'] ?? 'records') === 'inventory' ? 'inventory' : 'records';

if ($tab === 'records') {
    $s = cr_records_state($conn, $_GET);
    $count = cr_records_count($conn, $s);
    $total = $count['visits'] + $count['confinements'];   // rows in the table
    $title = cr_records_title($s);
    $countLine = cr_records_count_line($s, $count);
    $params = cr_records_params($s);
} else {
    $s = cr_inventory_state($_GET);
    $total = cr_inventory_count($conn, $s);
    $title = cr_inventory_title($s);
    $countLine = number_format($total) . ' medicine' . ($total === 1 ? '' : 's');
    $params = cr_inventory_params($s);
}
$pages = max(1, (int) ceil($total / CR_PER_PAGE));
$s['page'] = min($s['page'], $pages);
$offset = ($s['page'] - 1) * CR_PER_PAGE;
$rows = $tab === 'records'
    ? cr_records_rows($conn, $s, CR_PER_PAGE, $offset)
    : cr_inventory_rows($conn, $s, CR_PER_PAGE, $offset);
if ($tab === 'inventory') {
    $countLine .= ' · ' . number_format(cr_inventory_issued_total($conn, $s)) . ' pcs issued in the period';
}
$words = $s['words'];
$p = $s['period'];
$printUrl = cr_url('reports-combined-print.php', $params);
// Tabs keep the chosen period.
$tabLink = fn(string $t) => cr_url('reports-combined.php', ['tab' => $t] + $p['params']);

/** Period cell: mode select, then [month][year] "to" [month][year] on one row. */
function cr_render_period(array $p): string
{
    $modes = ['year' => 'Year', 'month' => 'Month', 'mrange' => 'Month range (custom)', 'yrange' => 'Year range (custom)', 'all' => 'All dates'];
    $years = cr_years([$p['y1'], $p['y2']]);
    $mSel = function (string $name, int $sel, string $label): string {
        $h = '<select class="filter-select cr-m" name="' . $name . '" aria-label="' . $label . '" data-cr-auto>';
        foreach (CR_MONTHS as $i => $m) {
            $h .= '<option value="' . ($i + 1) . '"' . ($i + 1 === $sel ? ' selected' : '') . '>' . substr($m, 0, 3) . '</option>';
        }
        return $h . '</select>';
    };
    $ySel = function (string $name, int $sel, string $label) use ($years): string {
        $h = '<select class="filter-select cr-y" name="' . $name . '" aria-label="' . $label . '" data-cr-auto>';
        foreach ($years as $y) {
            $h .= '<option value="' . $y . '"' . ($y === $sel ? ' selected' : '') . '>' . $y . '</option>';
        }
        return $h . '</select>';
    };
    $h = '<div class="cr-period" data-cr-period>';
    $h .= '<select class="filter-select cr-mode" name="period" id="crPeriod" data-cr-auto>';
    foreach ($modes as $k => $l) {
        $h .= '<option value="' . $k . '"' . ($p['mode'] === $k ? ' selected' : '') . '>' . $l . '</option>';
    }
    $h .= '</select>';
    $h .= '<div class="cr-line" data-cr-line="1">' . $mSel('m1', $p['m1'], 'From month') . $ySel('y1', $p['y1'], 'Year') . '</div>';
    $h .= '<div class="cr-line" data-cr-line="2"><span class="cr-to">to</span>' . $mSel('m2', $p['m2'], 'To month') . $ySel('y2', $p['y2'], 'To year') . '</div>';
    return $h . '</div>';
}

/** Status select: visit statuses, then Confined / Discharged (confinement rows only), in two groups. */
function cr_status_select(?string $sel): string
{
    $h = '<select class="filter-select" name="st" id="crSt" data-cr-auto><option value="">Any status</option>';
    foreach (['Visits' => CR_STATUS_LABELS, 'Confinements' => CR_CONF_STATUS_LABELS] as $group => $opts) {
        $h .= '<optgroup label="' . $group . '">';
        foreach ($opts as $v => $l) {
            $h .= '<option value="' . al_h($v) . '"' . ((string) $v === (string) $sel ? ' selected' : '') . '>' . al_h($l) . '</option>';
        }
        $h .= '</optgroup>';
    }
    return $h . '</select>';
}

/** <select> for a filter. */
function cr_select(string $name, string $id, array $opts, ?string $sel, string $allLabel): string
{
    // Nothing to choose (e.g. no visit has a recorded barangay yet): shown, but disabled.
    $h = '<select class="filter-select" name="' . $name . '" id="' . $id . '" data-cr-auto' . ($opts ? '' : ' disabled title="None recorded yet"') . '><option value="">' . al_h($allLabel) . '</option>';
    foreach ($opts as $v => $l) {
        $h .= '<option value="' . al_h($v) . '"' . ((string) $v === (string) $sel ? ' selected' : '') . '>' . al_h($l) . '</option>';
    }
    return $h . '</select>';
}

function cr_pagination(array $params, int $cur, int $pages): string
{
    if ($pages <= 1) return '';
    $link = fn(int $pg, string $label) => '<a class="al-page" href="' . al_h(cr_url('reports-combined.php', $params + ($pg > 1 ? ['page' => $pg] : []))) . '">' . $label . '</a>';
    $h = '<nav class="al-pagination" aria-label="Pages">';
    $h .= $cur > 1 ? $link($cur - 1, '‹ Prev') : '<span class="al-page al-page-disabled">‹ Prev</span>';
    $start = max(1, $cur - 2);
    $end = min($pages, $cur + 2);
    if ($start > 1) $h .= $link(1, '1') . ($start > 2 ? '<span class="al-page-gap">…</span>' : '');
    for ($i = $start; $i <= $end; $i++) {
        $h .= $i === $cur ? '<span class="al-page al-page-current" aria-current="page">' . $i . '</span>' : $link($i, (string) $i);
    }
    if ($end < $pages) $h .= ($end < $pages - 1 ? '<span class="al-page-gap">…</span>' : '') . $link($pages, (string) $pages);
    $h .= $cur < $pages ? $link($cur + 1, 'Next ›') : '<span class="al-page al-page-disabled">Next ›</span>';
    return $h . '</nav>';
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Reports - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-list.css">
    <link rel="stylesheet" href="../assets/css/admin-reports.css?v=<?php echo @filemtime(__DIR__ . '/../assets/css/admin-reports.css'); ?>">
</head>

<body>

    <div class="app-shell">

        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content">

            <header class="page-header">
                <div>
                    <h1>Reports</h1>
                    <p class="page-subtitle">The whole hospital for the period you choose. Search and filter, then generate or export.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo al_h($today); ?></span>
                    <a class="btn btn-secondary" href="reports.php">&larr; Reports by record type</a>
                </div>
            </header>

            <nav class="cr-tabs" aria-label="Report">
                <a class="cr-tab<?php echo $tab === 'records' ? ' is-on' : ''; ?>" href="<?php echo al_h($tabLink('records')); ?>" <?php echo $tab === 'records' ? 'aria-current="page"' : ''; ?>>Records</a>
                <a class="cr-tab<?php echo $tab === 'inventory' ? ' is-on' : ''; ?>" href="<?php echo al_h($tabLink('inventory')); ?>" <?php echo $tab === 'inventory' ? 'aria-current="page"' : ''; ?>>Inventory</a>
            </nav>

            <?php if ($tab === 'records'): $f = $s['f'];
                $o = $s['opts'];
                $moreN = cr_records_more_count($s); ?>
                <form class="card al-toolbar al-toolbar-grid cr-form" method="GET" action="reports-combined.php" data-cr-form aria-label="Records filters">
                    <input type="hidden" name="tab" value="records">
                    <?php if ($s['q'] !== '' && $s['in'] !== 'all'): ?><input type="hidden" name="in" value="<?php echo al_h($s['in']); ?>"><?php endif; ?>
                    <div class="alg-top">
                        <div class="alg-field alg-search"><label for="crQ">Search</label>
                            <div class="search-field al-search"><?php echo al_icon('search', 17); ?>
                                <input type="text" data-search-box id="crQ" name="q" value="<?php echo al_h($s['q']); ?>" maxlength="<?php echo AL_TEXT_MAX; ?>" autocomplete="off"
                                    placeholder="Patient name, symptom, diagnosis, medicine or lab test, e.g. fever, ubo, CBC">
                            </div>
                        </div>
                        <div class="al-toolbar-actions">
                            <a class="btn btn-secondary" href="reports-combined.php?tab=records">Reset</a>
                            <button type="submit" class="btn btn-primary">Apply</button>
                        </div>
                    </div>
                    <?php if ($s['q'] !== ''): ?>
                        <div class="cr-chips" role="group" aria-label="Search in">
                            <span>Search in:</span>
                            <?php foreach (CR_SEARCH_IN as $k => $l): $chipParams = ['in' => $k] + $params;
                                if ($k === 'all') unset($chipParams['in']); ?>
                                <a class="cr-chip<?php echo $s['in'] === $k ? ' is-on' : ''; ?>" href="<?php echo al_h(cr_url('reports-combined.php', $chipParams)); ?>" <?php echo $s['in'] === $k ? 'aria-current="true"' : ''; ?>><?php echo al_h($l); ?></a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <div class="alg-grid cr-grid">
                        <div class="alg-field cr-cell-period"><label for="crPeriod">Period</label><?php echo cr_render_period($p); ?></div>
                        <div class="alg-field"><label for="crDept">Department</label><?php echo cr_select('dept', 'crDept', $o['dept'], $f['dept'] ?? null, 'All departments'); ?></div>
                        <div class="alg-field"><label for="crDoc">Doctor</label><?php echo cr_select('doc', 'crDoc', $o['doc'], $f['doc'] ?? null, 'All doctors'); ?></div>
                        <div class="alg-field"><label for="crAf">Age range</label>
                            <div class="alg-pair">
                                <input type="number" class="filter-select" id="crAf" name="af" min="0" max="120" inputmode="numeric" placeholder="From" value="<?php echo $s['af'] ?? ''; ?>" aria-label="Age from">
                                <span class="alg-sep">to</span>
                                <input type="number" class="filter-select" name="at" min="0" max="120" inputmode="numeric" placeholder="To" value="<?php echo $s['at'] ?? ''; ?>" aria-label="Age to">
                            </div>
                            <?php $ageLabel = age_range_label($s['af'], $s['at']); ?>
                            <p class="alg-hint" data-cr-age-hint data-bands="<?php echo al_h(json_encode(age_bands())); ?>" aria-live="polite" <?php echo $ageLabel === '' ? 'hidden' : ''; ?>><?php echo al_h($ageLabel); ?></p>
                        </div>
                    </div>
                    <details class="cr-more" <?php echo $moreN ? 'open' : ''; ?>>
                        <summary><span class="cr-more-open">More filters</span><span class="cr-more-close">Fewer filters</span><?php if ($moreN): ?><em><?php echo $moreN; ?></em><?php endif; ?></summary>
                        <div class="alg-grid cr-grid-more">
                            <div class="alg-field"><label for="crKind">Show</label><?php echo cr_select('kind', 'crKind', $o['kind'], $f['kind'] ?? null, 'Visits and confinements'); ?></div>
                            <div class="alg-field"><label for="crSex">Sex</label><?php echo cr_select('sex', 'crSex', $o['sex'], $f['sex'] ?? null, 'All'); ?></div>
                            <div class="alg-field"><label for="crCls">Classification</label><?php echo cr_select('cls', 'crCls', $o['cls'], $f['cls'] ?? null, 'All classifications'); ?></div>
                            <div class="alg-field"><label for="crBrgy">Barangay</label><?php echo cr_select('brgy', 'crBrgy', $o['brgy'], $f['brgy'] ?? null, 'All barangays'); ?></div>
                            <div class="alg-field"><label for="crSt">Status</label><?php echo cr_status_select($f['st'] ?? null); ?></div>
                            <div class="alg-field"><label for="crConf">Patient history</label><?php echo cr_select('conf', 'crConf', $o['conf'], $f['conf'] ?? null, 'Any'); ?></div>
                        </div>
                    </details>
                </form>
            <?php else: $f = $s['f']; ?>
                <form class="card al-toolbar al-toolbar-grid cr-form" method="GET" action="reports-combined.php" data-cr-form aria-label="Inventory filters">
                    <input type="hidden" name="tab" value="inventory">
                    <div class="alg-top">
                        <div class="alg-field alg-search"><label for="crQ">Search</label>
                            <div class="search-field al-search"><?php echo al_icon('search', 17); ?>
                                <input type="text" data-search-box id="crQ" name="q" value="<?php echo al_h($s['q']); ?>" maxlength="<?php echo AL_TEXT_MAX; ?>" autocomplete="off"
                                    placeholder="Medicine, brand, barcode or batch number">
                            </div>
                        </div>
                        <div class="al-toolbar-actions">
                            <a class="btn btn-secondary" href="reports-combined.php?tab=inventory">Reset</a>
                            <button type="submit" class="btn btn-primary">Apply</button>
                        </div>
                    </div>
                    <div class="alg-grid cr-grid">
                        <div class="alg-field cr-cell-period"><label for="crPeriod">Period</label><?php echo cr_render_period($p); ?></div>
                        <div class="alg-field"><label for="crStock">Stock status</label><?php echo cr_select('stock', 'crStock', CR_STOCK_LABELS, $f['stock'] ?? null, 'All stock levels'); ?></div>
                        <div class="alg-field"><label for="crExp">Expiry</label><?php echo cr_select('exp', 'crExp', CR_EXP_LABELS, $f['exp'] ?? null, 'Any expiry'); ?></div>
                        <div class="alg-field"><label for="crFund">Funding source</label><?php echo cr_select('fund', 'crFund', CR_FUND_LABELS, $f['fund'] ?? null, 'Any source'); ?></div>
                    </div>
                </form>
            <?php endif; ?>

            <section class="card cr-results" aria-live="polite">
                <div class="cr-head">
                    <div>
                        <h2 class="cr-title"><?php echo al_h($title); ?></h2>
                        <p class="cr-count" role="status"><?php echo al_h($countLine); ?></p>
                    </div>
                    <div class="al-report-actions">
                        <a class="btn btn-secondary" target="_blank" rel="noopener" href="<?php echo al_h($printUrl); ?>"><?php echo al_icon('file', 16); ?> Generate Report</a>
                        <a class="btn btn-primary" target="_blank" rel="noopener" href="<?php echo al_h(cr_url('reports-combined-print.php', $params + ['autoprint' => 1])); ?>"><?php echo al_icon('download', 16); ?> Export PDF</a>
                    </div>
                </div>
                <?php if ($p['error']): ?><p class="al-notice"><?php echo al_h($p['error']); ?></p><?php endif; ?>

                <?php if ($tab === 'records'): ?>
                    <?php if (!$rows): ?>
                        <p class="cr-empty">No visits or confinements match. Try the Filipino term (lagnat, ubo, sipon), another period, or fewer filters.</p>
                    <?php else: ?>
                        <div class="table-wrap">
                            <table class="queue-table al-table cr-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Date</th>
                                        <th scope="col">Patient</th>
                                        <th scope="col">Age · Sex</th>
                                        <th scope="col">Barangay</th>
                                        <th scope="col">Doctor · Department</th>
                                        <th scope="col">Symptoms</th>
                                        <th scope="col">Diagnosis</th>
                                        <th scope="col">Medicines · Lab</th>
                                        <th scope="col">Status</th>
                                        <th scope="col"><span class="sr-only">Actions</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($rows as $r):
                                        $ml = array_merge($r['medicines'], $r['labs']); ?>
                                        <tr>
                                            <td data-label="Date" class="cr-nowrap"><div><?php echo al_h(cr_date($r['row_date'])); ?><?php if ($r['row_type'] === 'confinement'): ?><span class="cr-tag">Confinement</span><?php endif; ?></div></td>
                                            <td data-label="Patient"><div><b><?php echo cr_mark($r['patient_name'], $words); ?></b><small><?php echo al_h(CR_CLASS_LABELS[$r['priority_type']] ?? 'Regular'); ?><?php echo $r['was_confined'] ? ' · was confined' : ''; ?></small></div></td>
                                            <td data-label="Age · Sex" class="cr-nowrap"><?php echo $r['age'] !== null ? (int) $r['age'] : '—'; ?> · <?php echo al_h(CR_SEX_LABELS[$r['sex']] ?? '—'); ?></td>
                                            <td data-label="Barangay"><div><?php echo cr_barangay($r); ?></div></td>
                                            <td data-label="Doctor · Department"><div><?php echo al_h($r['doctor_name'] ?? '—'); ?><small><?php echo al_h($r['department_name'] ?? ''); ?></small></div></td>
                                            <td data-label="Symptoms"><div><?php echo $r['symptom_description'] !== null && $r['symptom_description'] !== '' ? cr_mark($r['symptom_description'], $words) : '<span class="cr-dim">—</span>'; ?></div></td>
                                            <td data-label="Diagnosis"><div><?php echo cr_diagnosis_html($r['diagnoses'], $words); ?></div></td>
                                            <td data-label="Medicines · Lab"><div><?php echo cr_list_html($ml, $words); ?></div></td>
                                            <td data-label="Status"><?php [$stLabel, $stTone] = cr_row_status($r);
                                                                        echo cr_pill($stLabel, $stTone); ?></td>
                                            <td class="al-row-action"><button type="button" class="btn-view-consult" data-al-detail="<?php echo (int) $r['patient_id']; ?>">View</button></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                <?php else: ?>
                    <?php if (!$rows): ?>
                        <p class="cr-empty">No medicines match these filters.</p>
                    <?php else: ?>
                        <div class="table-wrap">
                            <table class="queue-table al-table cr-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Medicine</th>
                                        <th scope="col" class="cr-num"><span class="unit-lc">pcs</span> / Box</th>
                                        <th scope="col" class="cr-num">Received</th>
                                        <th scope="col" class="cr-num">Issued</th>
                                        <th scope="col" class="cr-num"><span class="unit-lc">pcs</span> Left</th>
                                        <th scope="col" class="cr-num">Boxes Left</th>
                                        <th scope="col">Nearest expiry</th>
                                        <th scope="col">Funding</th>
                                        <th scope="col">Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($rows as $r): ?>
                                        <tr>
                                            <td data-label="Medicine"><div><b><?php echo cr_mark($r['name'], $words); ?></b><?php if ($r['brand_batch']): ?><small><?php echo cr_mark($r['brand_batch'], $words); ?></small><?php endif; ?></div></td>
                                            <td data-label="pcs / Box" class="cr-num"><?php echo (int) $r['units_per_box'] > 1 ? number_format((int) $r['units_per_box']) : '—'; ?></td>
                                            <td data-label="Received" class="cr-num"><?php echo number_format((int) $r['received']); ?></td>
                                            <td data-label="Issued" class="cr-num"><?php echo number_format((int) $r['issued']); ?></td>
                                            <td data-label="pcs Left" class="cr-num"><b><?php echo number_format((int) $r['current_stock']); ?></b></td>
                                            <td data-label="Boxes Left" class="cr-num"><?php echo $r['boxes_left'] !== null ? number_format($r['boxes_left']) : '—'; ?></td>
                                            <td data-label="Nearest expiry" class="cr-nowrap<?php echo $r['expired'] ? ' cr-expired' : ''; ?>"><div><?php echo al_h(cr_date($r['nearest_expiry'])); ?><?php if ($r['expired']): ?><small>expired</small><?php endif; ?></div></td>
                                            <td data-label="Funding"><?php echo al_h($r['funding'] ?: '—'); ?></td>
                                            <td data-label="Status"><?php echo cr_pill(CR_STOCK_LABELS[$r['stock_status']], CR_STOCK_TONES[$r['stock_status']]); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>

                <?php echo cr_pagination($params, $s['page'], $pages); ?>
                <?php if ($tab === 'inventory'): ?>
                    <p class="cr-note">Received and Issued count the chosen period; pcs Left is today.</p>
                <?php endif; ?>
            </section>

            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>

        </main>
    </div>

    <?php if ($tab === 'records' && ($patientsModule = al_load_module('patients'))) echo al_render_drawer($patientsModule); ?>

    <script src="../assets/js/admin-reports.js?v=<?php echo @filemtime(__DIR__ . '/../assets/js/admin-reports.js'); ?>" defer></script>
    <?php if ($tab === 'records'): ?><script src="../assets/js/admin-list.js" defer></script><?php endif; ?>
</body>

</html>

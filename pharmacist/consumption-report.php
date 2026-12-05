<?php
// pharmacist/consumption-report.php
// Medicine Consumption Report (2026-09-30, panel revisions "daily
// consumption of every medicine" and "how many paracetamol are dispensed
// per year").
//
// How much of each medicine left the pharmacy, from medicine_exit_log
// (every prescription and discharge-medicine dispense, one row per batch
// drawn from). Three views:
//   Year  - each medicine's total per month (Jan-Dec), year total, average
//           per day.
//   Month - each medicine's total, days it was dispensed, average per day,
//           busiest day, and a small bar chart of every day of the month.
//   Day   - each medicine dispensed that day, how many dispenses, and how
//           many patients.
// "Per day" averages divide by the days of the period that have passed
// (a month in progress counts only up to today). Totals are in each
// medicine's own unit (PCS, Bottle, Tube...), so the all-medicine total is
// a count of units, not of one kind of item.
//
// Search / filters on the table: assets/js/list-search.js. Generate Report /
// Export PDF (2026-10-16) use ?export=report; the old Print button used the
// browser; ?export=csv downloads the same table as a CSV for Excel.

require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/month_picker.php';

// ---- What to show ------------------------------------------------------
$view = in_array($_GET['view'] ?? '', ['year', 'month', 'day'], true) ? $_GET['view'] : 'month';
$source = in_array($_GET['source'] ?? '', ['prescription', 'discharge'], true) ? $_GET['source'] : 'all';

$today = new DateTimeImmutable('today');
$year = (int) ($_GET['year'] ?? $today->format('Y'));
if ($year < 2000 || $year > 2100) {
    $year = (int) $today->format('Y');
}
$monthParam = (string) ($_GET['month'] ?? $today->format('Y-m'));
$monthStart = DateTimeImmutable::createFromFormat('!Y-m', $monthParam) ?: new DateTimeImmutable($today->format('Y-m-01'));
$dayParam = (string) ($_GET['day'] ?? $today->format('Y-m-d'));
$dayDate = DateTimeImmutable::createFromFormat('!Y-m-d', $dayParam) ?: $today;

if ($view === 'year') {
    $from = new DateTimeImmutable("$year-01-01");
    $to = $from->modify('+1 year');
    $periodLabel = (string) $year;
} elseif ($view === 'day') {
    $from = $dayDate;
    $to = $from->modify('+1 day');
    $periodLabel = $from->format('F j, Y');
} else {
    $from = $monthStart;
    $to = $from->modify('+1 month');
    $periodLabel = $from->format('F Y');
}

// Days of the period that have passed (for "per day" averages).
$elapsedEnd = $to > $today->modify('+1 day') ? $today->modify('+1 day') : $to;
$elapsedDays = max(1, (int) $from->diff($elapsedEnd)->days);
if ($from > $today) {
    $elapsedDays = 1;
}

$sourceSql = $source === 'prescription' ? ' AND l.prescription_id IS NOT NULL'
    : ($source === 'discharge' ? ' AND l.confinement_discharge_medication_id IS NOT NULL' : '');

// ---- Data ----------------------------------------------------------------
$stmt = $conn->prepare(
    "SELECT l.medicine_id, im.name, im.unit, DATE(l.scanned_at) AS d, MONTH(l.scanned_at) AS m,
            SUM(l.units_deducted) AS units,
            COUNT(DISTINCT COALESCE(CONCAT('rx', l.prescription_id), CONCAT('dm', l.confinement_discharge_medication_id), CONCAT('log', l.log_id))) AS dispenses,
            COUNT(DISTINCT COALESCE(p.patient_id, cf.patient_id)) AS patients
     FROM medicine_exit_log l
     JOIN inventory_medicines im ON im.medicine_id = l.medicine_id
     LEFT JOIN prescriptions p ON p.prescription_id = l.prescription_id
     LEFT JOIN confinement_discharge_medications cdm ON cdm.discharge_medication_id = l.confinement_discharge_medication_id
     LEFT JOIN confinements cf ON cf.confinement_id = cdm.confinement_id
     WHERE l.scanned_at >= ? AND l.scanned_at < ?{$sourceSql}
     GROUP BY l.medicine_id, im.name, im.unit, DATE(l.scanned_at), MONTH(l.scanned_at)"
);
$fromStr = $from->format('Y-m-d H:i:s');
$toStr = $to->format('Y-m-d H:i:s');
$stmt->bind_param('ss', $fromStr, $toStr);
$stmt->execute();
$raw = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// Dispenses / patients for the whole period need their own DISTINCT count.
$stmt = $conn->prepare(
    "SELECT l.medicine_id,
            COUNT(DISTINCT COALESCE(CONCAT('rx', l.prescription_id), CONCAT('dm', l.confinement_discharge_medication_id), CONCAT('log', l.log_id))) AS dispenses,
            COUNT(DISTINCT COALESCE(p.patient_id, cf.patient_id)) AS patients
     FROM medicine_exit_log l
     LEFT JOIN prescriptions p ON p.prescription_id = l.prescription_id
     LEFT JOIN confinement_discharge_medications cdm ON cdm.discharge_medication_id = l.confinement_discharge_medication_id
     LEFT JOIN confinements cf ON cf.confinement_id = cdm.confinement_id
     WHERE l.scanned_at >= ? AND l.scanned_at < ?{$sourceSql}
     GROUP BY l.medicine_id"
);
$stmt->bind_param('ss', $fromStr, $toStr);
$stmt->execute();
$periodCounts = [];
foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
    $periodCounts[(int) $r['medicine_id']] = $r;
}
$stmt->close();

$meds = [];
foreach ($raw as $r) {
    $id = (int) $r['medicine_id'];
    if (!isset($meds[$id])) {
        $meds[$id] = [
            'name' => $r['name'],
            'unit' => $r['unit'],
            'total' => 0,
            'months' => array_fill(1, 12, 0),
            'days' => [],
            'dispenses' => (int) ($periodCounts[$id]['dispenses'] ?? 0),
            'patients' => (int) ($periodCounts[$id]['patients'] ?? 0),
        ];
    }
    $units = (int) $r['units'];
    $meds[$id]['total'] += $units;
    $meds[$id]['months'][(int) $r['m']] += $units;
    $meds[$id]['days'][$r['d']] = ($meds[$id]['days'][$r['d']] ?? 0) + $units;
}
uasort($meds, fn($a, $b) => [$b['total'], $a['name']] <=> [$a['total'], $b['name']]);

$totalUnits = array_sum(array_column($meds, 'total'));
$totalDispenses = array_sum(array_column($meds, 'dispenses'));
$top = $meds ? reset($meds) : null;
$monthNames = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
$daysInMonth = (int) $from->format('t');

function cr_unit(string $unit, int $qty): string
{
    return $unit . ((strcasecmp($unit, 'PCS') === 0 || $qty === 1) ? '' : 's');
}
function cr_avg(int $total, int $days): string
{
    $avg = $total / max(1, $days);
    return $avg >= 10 ? number_format($avg, 0) : rtrim(rtrim(number_format($avg, 2), '0'), '.');
}

// ---- CSV ---------------------------------------------------------------
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="consumption-' . $view . '-' . preg_replace('/[^0-9A-Za-z-]/', '-', $periodLabel) . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Medicine Consumption Report', $periodLabel, $source === 'all' ? 'All sources' : ucfirst($source)]);
    if ($view === 'year') {
        fputcsv($out, array_merge(['Medicine', 'Unit'], $monthNames, ['Total', 'Average per day']));
        foreach ($meds as $m) {
            fputcsv($out, array_merge([$m['name'], $m['unit']], array_values($m['months']), [$m['total'], cr_avg($m['total'], $elapsedDays)]));
        }
    } elseif ($view === 'month') {
        $dayHeads = [];
        for ($d = 1; $d <= $daysInMonth; $d++) {
            $dayHeads[] = (string) $d;
        }
        fputcsv($out, array_merge(['Medicine', 'Unit', 'Total', 'Days dispensed', 'Average per day'], $dayHeads));
        foreach ($meds as $m) {
            $daily = [];
            for ($d = 1; $d <= $daysInMonth; $d++) {
                $daily[] = $m['days'][$from->format('Y-m-') . str_pad((string) $d, 2, '0', STR_PAD_LEFT)] ?? 0;
            }
            fputcsv($out, array_merge([$m['name'], $m['unit'], $m['total'], count($m['days']), cr_avg($m['total'], $elapsedDays)], $daily));
        }
    } else {
        fputcsv($out, ['Medicine', 'Unit', 'Total', 'Dispenses', 'Patients']);
        foreach ($meds as $m) {
            fputcsv($out, [$m['name'], $m['unit'], $m['total'], $m['dispenses'], $m['patients']]);
        }
    }
    fclose($out);
    exit;
}

// ---- Generate Report / Export PDF (2026-10-16) -------------------------
// Same buttons and letterhead as every other report page (Inventory View,
// Expiry Tracking, Stock Issued, the admin portal) instead of
// "Download CSV" + the browser's Print of the whole screen. ?export=report
// opens the report in a new tab; &autoprint=1 opens the print dialog so it
// can be saved as a PDF. (?export=csv above still works for old links.)
if (($_GET['export'] ?? '') === 'report') {
    require_once '../includes/report_sheet.php';
    $sourceLabel = ['all' => 'All dispensing', 'prescription' => 'Prescriptions only', 'discharge' => 'Discharge medicines only'][$source];
    $rTitle = 'Medicine Consumption Report — ' . ['year' => 'By Year', 'month' => 'By Month', 'day' => 'By Day'][$view];
    $me = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
    // (No "Period:" here since 2026-12-05 - the title says "as of <period>".)
    $facts = 'Source: <strong>' . rs_h($sourceLabel) . '</strong>'
        . ' &middot; Units dispensed: <strong>' . number_format($totalUnits) . '</strong>'
        . ' &middot; Medicines: <strong>' . number_format(count($meds)) . '</strong>'
        . ' &middot; Dispenses: <strong>' . number_format($totalDispenses) . '</strong>';
    rs_open($rTitle, $periodLabel, $facts, $me !== '' ? $me . ', Pharmacist' : 'Pharmacist');
    echo '<h2>Medicines dispensed</h2>';
    if (!$meds) {
        echo '<p class="empty">No medicines were dispensed in this period.</p>';
    } else {
        echo '<table><thead><tr><th class="num">#</th><th>Medicine</th><th>Unit</th>';
        if ($view === 'year') {
            foreach ($monthNames as $mn) echo '<th class="num">' . $mn . '</th>';
            echo '<th class="num">Total</th><th class="num">Avg / day</th>';
        } elseif ($view === 'month') {
            echo '<th class="num">Total</th><th class="num">Days dispensed</th><th class="num">Avg / day</th>';
        } else {
            echo '<th class="num">Total</th><th class="num">Dispenses</th><th class="num">Patients</th>';
        }
        echo '</tr></thead><tbody>';
        $i = 0;
        foreach ($meds as $m) {
            echo '<tr><td class="num">' . (++$i) . '</td><td>' . rs_h($m['name']) . '</td><td>' . rs_h(cr_unit($m['unit'], 2)) . '</td>';
            if ($view === 'year') {
                foreach ($m['months'] as $v) echo '<td class="num">' . ($v ? number_format($v) : '&ndash;') . '</td>';
                echo '<td class="num"><strong>' . number_format($m['total']) . '</strong></td><td class="num">' . cr_avg($m['total'], $elapsedDays) . '</td>';
            } elseif ($view === 'month') {
                echo '<td class="num"><strong>' . number_format($m['total']) . '</strong></td><td class="num">' . count($m['days']) . '</td><td class="num">' . cr_avg($m['total'], $elapsedDays) . '</td>';
            } else {
                echo '<td class="num"><strong>' . number_format($m['total']) . '</strong></td><td class="num">' . $m['dispenses'] . '</td><td class="num">' . $m['patients'] . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table>';
        if ($view !== 'day') {
            echo '<p class="note">Average per day is over ' . $elapsedDays . ' day' . ($elapsedDays === 1 ? '' : 's') . ($view === 'year' ? ' of the year' : ' of the month') . ' so far.</p>';
        }
    }
    rs_close($rTitle, $periodLabel, !empty($_GET['autoprint']));
    exit;
}

// Years to offer: every year with data, plus this one.
$years = array_map('intval', array_column($conn->query("SELECT DISTINCT YEAR(scanned_at) AS y FROM medicine_exit_log ORDER BY y DESC")->fetch_all(MYSQLI_ASSOC), 'y'));
if (!in_array((int) $today->format('Y'), $years, true)) {
    array_unshift($years, (int) $today->format('Y'));
}
if (!in_array($year, $years, true)) {
    $years[] = $year;
}
rsort($years);

$baseParams = ['view' => $view, 'source' => $source, 'year' => $year, 'month' => $from->format('Y-m'), 'day' => $dayDate->format('Y-m-d')];
$link = fn(array $over) => 'consumption-report.php?' . http_build_query(array_merge($baseParams, $over));

$current_page = 'consumption-report';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Consumption Report - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/pharmacist-dashboard.css">
    <style>
        .cr-controls {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 12px;
            margin-bottom: 20px;
        }

        .cr-tabs {
            display: inline-flex;
            border: 1px solid var(--border);
            border-radius: 10px;
            overflow: hidden;
            background: #fff;
        }

        .cr-tabs a {
            padding: 9px 16px;
            font-size: 14px;
            font-weight: 600;
            color: var(--text-secondary);
            text-decoration: none;
        }

        .cr-tabs a+a {
            border-left: 1px solid var(--border);
        }

        .cr-tabs a.active {
            background: var(--teal);
            color: #fff;
        }

        .cr-controls form {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px;
        }

        .cr-controls select,
        .cr-controls input {
            height: 40px;
            padding: 0 10px;
            border: 1px solid var(--border);
            border-radius: 10px;
            font: inherit;
            font-size: 14px;
            background: #fff;
        }

        .cr-step {
            display: inline-flex;
            gap: 4px;
        }

        .cr-step a {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 36px;
            height: 40px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: #fff;
            color: var(--text-primary);
            text-decoration: none;
            font-weight: 700;
        }

        .cr-actions {
            margin-left: auto;
            display: flex;
            gap: 8px;
        }

        .cr-period {
            margin: 0 0 4px;
            font-size: 13px;
            color: var(--text-secondary);
        }

        .cr-table-wrap {
            overflow-x: auto;
        }

        .cr-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13.5px;
        }

        .cr-table th {
            text-align: left;
            font-size: 11.5px;
            text-transform: uppercase;
            letter-spacing: .04em;
            color: var(--text-muted);
            padding: 10px;
            border-bottom: 1px solid var(--border);
            white-space: nowrap;
        }

        .cr-table td {
            padding: 10px;
            border-bottom: 1px solid var(--border);
            vertical-align: middle;
        }

        .cr-table td.num,
        .cr-table th.num {
            text-align: right;
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
        }

        .cr-table td.zero {
            color: #c3cccc;
        }

        .cr-table td.total {
            font-weight: 700;
        }

        .cr-table th a {
            color: inherit;
            text-decoration: none;
        }

        .cr-table th a:hover {
            color: var(--teal);
        }

        .cr-name {
            font-weight: 600;
        }

        .cr-unit {
            display: block;
            font-size: 12px;
            color: var(--text-muted);
            font-weight: 400;
        }

        .cr-spark {
            display: block;
        }

        .cr-empty {
            padding: 28px;
            text-align: center;
            color: var(--text-secondary);
        }

        .cr-note {
            margin-top: 12px;
            font-size: 12.5px;
            color: var(--text-muted);
        }

        @media print {

            .sidebar,
            .cr-controls,
            .list-search,
            .page-footer,
            #critStockPopup,
            .cr-no-print {
                display: none !important;
            }

            .main-content {
                margin: 0 !important;
                padding: 0 !important;
                max-width: none !important;
            }

            .app-shell {
                display: block !important;
            }

            .card {
                box-shadow: none !important;
                border: 1px solid #ccc !important;
            }

            .cr-table {
                font-size: 11px;
            }
        }

        /* Long medicine name in the Most Dispensed panel (2026-10-10) */
        .stat-value.cr-stat-long {
            font-size: 15px;
            line-height: 1.3;
        }

        a.stat-card {
            text-decoration: none;
            color: inherit;
        }
    </style>
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1>Consumption Report</h1>
                    <p class="page-subtitle">How much of each medicine was dispensed &mdash; per year, month or day.</p>
                </div>
            </header>

            <div class="cr-controls">
                <nav class="cr-tabs" aria-label="Report period">
                    <a href="<?php echo htmlspecialchars($link(['view' => 'year'])); ?>" class="<?php echo $view === 'year' ? 'active' : ''; ?>">By Year</a>
                    <a href="<?php echo htmlspecialchars($link(['view' => 'month'])); ?>" class="<?php echo $view === 'month' ? 'active' : ''; ?>">By Month</a>
                    <a href="<?php echo htmlspecialchars($link(['view' => 'day'])); ?>" class="<?php echo $view === 'day' ? 'active' : ''; ?>">By Day</a>
                </nav>

                <form method="get" action="consumption-report.php" id="crForm">
                    <input type="hidden" name="view" value="<?php echo htmlspecialchars($view); ?>">
                    <?php if ($view === 'year'): ?>
                        <?php $prev = $link(['year' => $year - 1]);
                        $next = $link(['year' => $year + 1]); ?>
                        <span class="cr-step"><a href="<?php echo htmlspecialchars($prev); ?>" aria-label="Previous year">&lsaquo;</a></span>
                        <select name="year" aria-label="Year" onchange="this.form.submit()">
                            <?php foreach ($years as $y): ?>
                                <option value="<?php echo $y; ?>" <?php echo $y === $year ? 'selected' : ''; ?>><?php echo $y; ?></option>
                            <?php endforeach; ?>
                        </select>
                        <span class="cr-step"><a href="<?php echo htmlspecialchars($next); ?>" aria-label="Next year">&rsaquo;</a></span>
                    <?php elseif ($view === 'month'): ?>
                        <?php $prev = $link(['month' => $from->modify('-1 month')->format('Y-m')]);
                        $next = $link(['month' => $from->modify('+1 month')->format('Y-m')]); ?>
                        <span class="cr-step"><a href="<?php echo htmlspecialchars($prev); ?>" aria-label="Previous month">&lsaquo;</a></span>
                        <?php echo al_month_picker('month', $from->format('Y-m'), 'Month', '', 'onchange="this.form.submit()"'); ?>
                        <span class="cr-step"><a href="<?php echo htmlspecialchars($next); ?>" aria-label="Next month">&rsaquo;</a></span>
                    <?php else: ?>
                        <?php $prev = $link(['day' => $from->modify('-1 day')->format('Y-m-d')]);
                        $next = $link(['day' => $from->modify('+1 day')->format('Y-m-d')]); ?>
                        <span class="cr-step"><a href="<?php echo htmlspecialchars($prev); ?>" aria-label="Previous day">&lsaquo;</a></span>
                        <input type="date" name="day" value="<?php echo htmlspecialchars($from->format('Y-m-d')); ?>" aria-label="Day" onchange="this.form.submit()">
                        <span class="cr-step"><a href="<?php echo htmlspecialchars($next); ?>" aria-label="Next day">&rsaquo;</a></span>
                    <?php endif; ?>
                    <select name="source" aria-label="Source" onchange="this.form.submit()">
                        <option value="all" <?php echo $source === 'all' ? 'selected' : ''; ?>>All dispensing</option>
                        <option value="prescription" <?php echo $source === 'prescription' ? 'selected' : ''; ?>>Prescriptions only</option>
                        <option value="discharge" <?php echo $source === 'discharge' ? 'selected' : ''; ?>>Discharge medicines only</option>
                    </select>
                    <noscript><button type="submit" class="btn btn-secondary">Show</button></noscript>
                </form>

                <div class="cr-actions cr-no-print">
                    <!-- Generate Report / Export PDF like every other report page (2026-10-16). -->
                    <a class="btn btn-secondary" target="_blank" rel="noopener" href="<?php echo htmlspecialchars($link(['export' => 'report'])); ?>">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                            <polyline points="14 2 14 8 20 8"></polyline>
                            <line x1="16" y1="13" x2="8" y2="13"></line>
                            <line x1="16" y1="17" x2="8" y2="17"></line>
                        </svg>
                        Generate Report</a>
                    <a class="btn btn-primary" target="_blank" rel="noopener" href="<?php echo htmlspecialchars($link(['export' => 'report', 'autoprint' => 1])); ?>">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                            <polyline points="7 10 12 15 17 10"></polyline>
                            <line x1="12" y1="15" x2="12" y2="3"></line>
                        </svg>
                        Export PDF</a>
                </div>
            </div>

            <?php
            // Clickable icon panels (2026-10-10, includes/stat_icons.php):
            // the totals jump to the table below; Dispenses and Most
            // Dispensed open Stock Issued for this same period.
            require_once '../includes/stat_icons.php';
            $issuedLink = function (array $extra = []) use ($from, $to): string {
                return 'dispense-log.php?' . http_build_query(array_merge(
                    ['range' => 'custom', 'from' => $from->format('Y-m-d'), 'to' => $to->modify('-1 day')->format('Y-m-d')],
                    $extra
                ));
            };
            $topLabel = 'Most Dispensed' . ($top ? ' · ' . number_format($top['total']) . ' ' . cr_unit($top['unit'], $top['total']) : '');
            ?>
            <section class="stats-grid">
                <?php echo stat_panel('#crTable', 'teal', 'pill', number_format($totalUnits), 'Units Dispensed'); ?>
                <?php echo stat_panel('#crTable', 'blue', 'list', count($meds), 'Medicines Dispensed'); ?>
                <?php echo stat_panel($issuedLink(), 'amber', 'clipboard', number_format($totalDispenses), 'Dispenses'); ?>
                <?php echo stat_panel($top ? $issuedLink(['q' => $top['name']]) : '#crTable', 'red', 'trending', $top ? $top['name'] : '—', $topLabel, false, $top && mb_strlen($top['name']) > 18 ? 'cr-stat-long' : ''); ?>
            </section>

            <section class="card">
                <div class="card-header">
                    <div>
                        <h2><?php echo htmlspecialchars($periodLabel); ?></h2>
                        <p class="cr-period">
                            <?php echo $source === 'all' ? 'All dispensing' : ($source === 'prescription' ? 'Prescriptions only' : 'Discharge medicines only'); ?>
                            <?php if ($view !== 'day'): ?>
                                &middot; averages per day over <?php echo $elapsedDays; ?> day<?php echo $elapsedDays === 1 ? '' : 's'; ?><?php echo $to > $today->modify('+1 day') && $from <= $today ? ' so far' : ''; ?>
                            <?php endif; ?>
                        </p>
                    </div>
                </div>

                <?php if (!$meds): ?>
                    <div class="cr-empty">No medicines were dispensed in this period.</div>
                <?php else: ?>
                    <div class="list-search">
                        <input type="search" data-list-search="#crTable" placeholder="Search medicine..." aria-label="Search medicine">
                    </div>
                    <div class="cr-table-wrap">
                        <table class="cr-table" id="crTable">
                            <thead>
                                <tr>
                                    <th>Medicine</th>
                                    <?php if ($view === 'year'): ?>
                                        <?php foreach ($monthNames as $i => $mn): ?>
                                            <th class="num"><a href="<?php echo htmlspecialchars($link(['view' => 'month', 'month' => sprintf('%04d-%02d', $year, $i + 1)])); ?>" title="Open <?php echo $mn . ' ' . $year; ?>"><?php echo $mn; ?></a></th>
                                        <?php endforeach; ?>
                                        <th class="num">Total</th>
                                        <th class="num">Per Day</th>
                                    <?php elseif ($view === 'month'): ?>
                                        <th class="num">Total</th>
                                        <th class="num">Days</th>
                                        <th class="num">Per Day</th>
                                        <th>Busiest Day</th>
                                        <th>Daily (1&ndash;<?php echo $daysInMonth; ?>)</th>
                                    <?php else: ?>
                                        <th class="num">Total</th>
                                        <th class="num">Dispenses</th>
                                        <th class="num">Patients</th>
                                    <?php endif; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($meds as $m): ?>
                                    <tr>
                                        <td><span class="cr-name"><?php echo htmlspecialchars($m['name']); ?></span><span class="cr-unit"><?php echo htmlspecialchars($m['unit']); ?></span></td>
                                        <?php if ($view === 'year'): ?>
                                            <?php foreach ($m['months'] as $q): ?>
                                                <td class="num <?php echo $q ? '' : 'zero'; ?>"><?php echo $q ? number_format($q) : '&ndash;'; ?></td>
                                            <?php endforeach; ?>
                                            <td class="num total"><?php echo number_format($m['total']); ?></td>
                                            <td class="num"><?php echo cr_avg($m['total'], $elapsedDays); ?></td>
                                        <?php elseif ($view === 'month'):
                                            arsort($m['days']);
                                            $busyDay = array_key_first($m['days']);
                                            $peak = max(1, max($m['days']));
                                        ?>
                                            <td class="num total"><?php echo number_format($m['total']); ?></td>
                                            <td class="num"><?php echo count($m['days']); ?></td>
                                            <td class="num"><?php echo cr_avg($m['total'], $elapsedDays); ?></td>
                                            <td><?php echo htmlspecialchars(date('M j', strtotime($busyDay))); ?> &middot; <?php echo number_format($m['days'][$busyDay]); ?></td>
                                            <td>
                                                <svg class="cr-spark" width="<?php echo $daysInMonth * 5; ?>" height="26" viewBox="0 0 <?php echo $daysInMonth * 5; ?> 26" role="img" aria-label="Daily amounts">
                                                    <?php for ($d = 1; $d <= $daysInMonth; $d++):
                                                        $key = $from->format('Y-m-') . str_pad((string) $d, 2, '0', STR_PAD_LEFT);
                                                        $q = $m['days'][$key] ?? 0;
                                                        $h = $q ? max(2, round($q / $peak * 24)) : 1;
                                                    ?>
                                                        <rect x="<?php echo ($d - 1) * 5; ?>" y="<?php echo 26 - $h; ?>" width="4" height="<?php echo $h; ?>" rx="1" fill="<?php echo $q ? '#14b8a6' : '#e3eaea'; ?>">
                                                            <title><?php echo date('M j', strtotime($key)) . ': ' . $q; ?></title>
                                                        </rect>
                                                    <?php endfor; ?>
                                                </svg>
                                            </td>
                                        <?php else: ?>
                                            <td class="num total"><?php echo number_format($m['total']); ?></td>
                                            <td class="num"><?php echo $m['dispenses']; ?></td>
                                            <td class="num"><?php echo $m['patients']; ?></td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <p class="cr-note">Each medicine is counted in its own unit (shown under its name). <?php echo $view === 'year' ? 'Click a month to see that month day by day.' : ''; ?></p>
                <?php endif; ?>
            </section>

            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>
    <script src="../assets/js/list-search.js"></script>
</body>

</html>
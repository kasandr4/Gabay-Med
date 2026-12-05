<?php
// admin/report-print.php
// Shared report generator + PDF export for every admin records module
// (CHECKPOINT 1, 2026-09-22).
//
//   report-print.php?module=<key>&<exactly the list page's filter params>
//   ...&autoprint=1   -> opens the browser print dialog on load
//
// PDF APPROACH (decided at Checkpoint 0): print-ready HTML + the browser's
// "Save as PDF", same as pharmacist/monthly-report-export.php. No Composer
// libraries exist in this project, and the hand-rolled writer in
// pharmacist/report-export.php can only produce a single page.
//
// The report runs through the SAME al_state()/al_where() as the list page,
// so it contains exactly what the admin searched and filtered - nothing
// more, nothing less.
//
// LETTERHEAD (2026-09-23, design "Option C - seal-colour band"):
//   * header: provincial seal, Republic / Province line, hospital name in
//     seal green, optional address line, and who/when it was generated;
//     then three thin stripes in the seal's green, red and gold; then a
//     shaded strip with the report title, period, record count and filters.
//   * table header row in seal green.
//   * footer on EVERY printed page (CSS page margin boxes): "system-
//     generated" note | Page X of Y | report title and period. Pages 2+
//     also get a small running header (hospital + report title). These
//     need a Chromium browser from late 2024 or newer (Chrome, Edge,
//     Opera); on screen the same footer is shown once at the bottom.
// The doctor portal renders this same file (doctor/report-print.php), so
// both portals' reports share the letterhead.

// PORTAL (2026-09-23): doctor/report-print.php renders this same
// template for the Doctor Portal's records pages by setting
// $AL_REPORT_PORTAL = 'doctor' before including it. That variable can only
// come from PHP code, never from the request; opened directly, this page
// is admin-only exactly as before. The role is checked for whichever
// portal is in effect, and module keys resolve only in that portal's
// registry.
// PHARMACIST (2026-09-24): pharmacist/report-print.php renders it for the
// Pharmacist Portal's Inventory View, Expiry Tracking and Stock Issued
// pages the same way. Only these two portals are accepted; anything else
// (or nothing) means admin.
$alReportPortal = (isset($AL_REPORT_PORTAL) && in_array($AL_REPORT_PORTAL, ['doctor', 'pharmacist'], true)) ? $AL_REPORT_PORTAL : 'admin';

require_once '../includes/auth_guard.php';
require_role($alReportPortal);
require_once '../config/db.php';
require_once '../includes/admin_list_ui.php';
require_once '../includes/hospital_info.php';

$module = al_load_module((string) ($_GET['module'] ?? ''), $alReportPortal);
if (!$module) {
    http_response_code(404);
    exit('Unknown report module.');
}

$state = al_state($conn, $module, $_GET);
$total = al_count($conn, $module, $state);
$rows = al_rows($conn, $module, $state, AL_REPORT_MAX, 0);
$truncated = $total > count($rows);
$applied = al_describe_state($conn, $module, $state);

$periodLabel = $state['range']['label'];

// Auto-generated title: "List of <applied select-filter values> <Module
// Title>", e.g. "List of Active Patients", "List of Active, Female
// Patients". Free-text search and the date range already show separately
// in "Period" / "Filters applied" below, so they're left out of the title
// to keep it grammatical. No select filters applied -> "List of All
// <Module Title>".
$titleFilterValues = [];
foreach ($state['filters'] as $fk => $fv) {
    $f = $module['filters'][$fk];
    if (($f['type'] ?? 'select') !== 'select') continue;
    $titleFilterValues[] = al_filter_options($conn, $f)[$fv] ?? $fv;
}
$title = 'List of ' . ($titleFilterValues ? implode(', ', $titleFilterValues) : 'All') . ' ' . $module['title'];
// Age range (2026-12-05): "List of All Patients — Ages 12 to 15: Child to Teen (minors)".
foreach ($applied as $a) {
    if (isset($a['age'])) {
        [$ageFrom, $ageTo] = $a['age'];
        $ageBand = age_range_label($ageFrom, $ageTo);
        $title .= ' — Ages ' . age_range_text($ageFrom, $ageTo) . ($ageBand !== '' ? ': ' . $ageBand : '');
    }
}
// Doctor-scoped modules name whose records these are, e.g.
// "List of All Appointments — Dr. Ana Cruz".
if (!empty($module['report_scope'])) {
    $title .= ' — ' . $module['report_scope'];
}

$generatedAt = date('F j, Y g:i A');
$generatedBy = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
if ($alReportPortal === 'doctor') {
    $generatedBy = $generatedBy !== '' ? 'Dr. ' . $generatedBy : 'Doctor';
} elseif ($alReportPortal === 'pharmacist') {
    $generatedBy = $generatedBy !== '' ? $generatedBy . ', Pharmacist' : 'Pharmacist';
} elseif ($generatedBy === '') {
    $generatedBy = 'Administrator';
}
$autoprint = !empty($_GET['autoprint']);

// ---- Letterhead details -------------------------------------------------
// Fill these in once. A blank value is simply left off the letterhead.
$reportHospital = [
    'name'    => 'Oriental Mindoro Central District Hospital',
    'short'   => 'OMCDH',
    'address' => hospital_info()['address'], // from includes/hospital_info.php (2026-10-17)
    'contact' => '', // e.g. 'Tel. (043) ... · omcdh@example.gov.ph'
];
$letterheadContact = implode(' · ', array_filter([$reportHospital['address'], $reportHospital['contact']], fn($v) => trim($v) !== ''));

// Heading shown on the sheet (2026-12-03): the title plus the period when one
// is picked, e.g. "List of All Patients — December 2026". $title itself stays
// without the period because the page margin boxes and the file name already
// print the period next to it.
$displayTitle = $title . ($state['range']['mode'] !== 'all' ? ' — ' . $periodLabel : '');
// The title strip no longer lists the filters (the title already names the
// dropdown ones); a typed search is not in the title, so it still shows.
$searchNote = trim((string) ($state['q'] ?? ''));

/** A PHP string as a CSS string literal (for the page margin boxes). */
function rp_css_str(string $s): string
{
    $s = str_replace(['\\', '"', "\n", "\r", '<'], ['\\\\', '\\"', ' ', ' ', '\\3C '], $s);
    return '"' . $s . '"';
}
$fileTitle = preg_replace('/[^A-Za-z0-9 _-]+/', '', $title . ' - ' . $periodLabel);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo al_h($fileTitle); ?></title>
    <style>
        :root {
            --ink: #1a1f24;
            --ink-soft: #3d4650;
            --muted: #5b6470;
            --seal-green: #1d5c34;
            --seal-red: #b8322a;
            --seal-gold: #d8a928;
            --strip: #f3f6f2;
            --rule: #c5cfc6;
            --zebra: #f6f8f5;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            padding: 28px;
            font-family: "Segoe UI", Tahoma, "Helvetica Neue", sans-serif;
            color: var(--ink);
            font-size: 12.5px;
            background: #eef2ef;
        }

        .sheet {
            max-width: 1123px;
            margin: 0 auto;
            background: #fff;
            border-radius: 12px;
            box-shadow: 0 4px 14px rgba(16, 24, 40, .06);
            overflow: hidden;
        }

        .bar {
            max-width: 1123px;
            margin: 0 auto 16px;
            display: flex;
            gap: 10px;
            justify-content: flex-end;
        }

        .bar button {
            padding: 10px 18px;
            border-radius: 10px;
            border: 1px solid #e7eaee;
            background: #fff;
            font: inherit;
            font-weight: 600;
            cursor: pointer;
        }

        .bar .primary {
            background: #14b8a6;
            border-color: #14b8a6;
            color: #fff;
        }

        /* ---- Letterhead ---- */
        .lh {
            display: flex;
            align-items: center;
            gap: 18px;
            padding: 24px 40px 18px;
        }

        .lh-seal {
            width: 76px;
            height: 76px;
            object-fit: contain;
            flex: none;
        }

        .lh-text {
            flex: 1 1 auto;
            display: flex;
            flex-direction: column;
            gap: 2px;
            min-width: 0;
        }

        .lh-gov,
        .lh-contact {
            font-size: 12px;
            color: var(--ink-soft);
        }

        .lh-name {
            font-family: Georgia, "Times New Roman", serif;
            font-size: 23px;
            font-weight: 700;
            color: var(--seal-green);
            margin: 0;
        }

        .stripes span {
            display: block;
            height: 3px;
        }

        .stripes .s-green {
            background: var(--seal-green);
        }

        .stripes .s-red {
            background: var(--seal-red);
        }

        .stripes .s-gold {
            background: var(--seal-gold);
        }

        .title-strip {
            display: flex;
            flex-wrap: wrap;
            align-items: baseline;
            justify-content: space-between;
            gap: 6px 24px;
            padding: 14px 40px;
            background: var(--strip);
        }

        .title-strip h1 {
            margin: 0;
            font-family: Georgia, "Times New Roman", serif;
            font-size: 20px;
        }

        .title-strip .facts {
            font-size: 13px;
            color: var(--ink-soft);
        }

        .title-strip .facts strong {
            color: var(--ink);
        }

        /* ---- Body ---- */
        .content {
            padding: 20px 40px 8px;
        }

        h2 {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: .06em;
            color: var(--muted);
            margin: 0 0 6px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th,
        td {
            border: 1px solid var(--rule);
            padding: 7px 10px;
            text-align: left;
            vertical-align: top;
        }

        th {
            background: var(--seal-green);
            color: #fff;
            font-weight: 700;
            font-size: 12px;
        }

        tbody tr:nth-child(even) td {
            background: var(--zebra);
        }

        td.num,
        th.num {
            text-align: right;
        }

        .note {
            margin: 10px 0 0;
            padding: 8px 10px;
            background: #fef3e0;
            border-radius: 6px;
        }

        .empty {
            padding: 18px;
            text-align: center;
            color: var(--muted);
            border: 1px dashed var(--rule);
        }

        /* ---- Closing line (2026-12-03): who prepared the report and when it was
           generated, once, at the end of the last page. ---- */
        .closing {
            display: flex;
            justify-content: space-between;
            align-items: baseline;
            flex-wrap: wrap;
            gap: 6px 24px;
            margin-top: 22px;
            padding-top: 10px;
            border-top: 1px solid var(--rule);
            font-size: 12px;
            color: var(--ink-soft);
            page-break-inside: avoid;
            break-inside: avoid;
        }

        .closing strong {
            color: var(--ink);
        }

        /* ---- Footer (screen). In print the page margin boxes below draw
           it on every page instead. ---- */
        .foot {
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr);
            align-items: center;
            gap: 16px;
            margin: 18px 40px 0;
            padding: 8px 0 22px;
            border-top: 1px solid var(--seal-green);
            font-size: 12px;
            color: var(--ink-soft);
        }

        .foot .page {
            font-weight: 700;
            color: var(--ink);
        }

        .foot .right {
            text-align: right;
        }

        /* ---- Print ---- */
        @page {
            size: A4 landscape;
            margin: 14mm 12mm 16mm;

            @top-left {
                content: <?php echo rp_css_str($reportHospital['short'] . ' · ' . $title); ?>;
                font: 8.5pt "Segoe UI", Tahoma, sans-serif;
                color: #3d4650;
                vertical-align: bottom;
                padding-bottom: 2mm;
            }

            @top-right {
                content: <?php echo rp_css_str($periodLabel); ?>;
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
                content: <?php echo rp_css_str($title . ' · ' . $periodLabel); ?>;
                font: 8.5pt "Segoe UI", Tahoma, sans-serif;
                color: #3d4650;
                text-align: right;
                vertical-align: top;
                padding-top: 2mm;
                border-top: 1px solid #1d5c34;
            }
        }

        /* Page 1 has the full letterhead, so no running header there. */
        @page :first {
            @top-left {
                content: none;
            }

            @top-right {
                content: none;
            }
        }

        @media print {
            body {
                background: #fff;
                padding: 0;
                font-size: 11px;
            }

            .bar,
            .foot {
                display: none;
            }

            .sheet {
                box-shadow: none;
                max-width: none;
                border-radius: 0;
                overflow: visible;
            }

            .lh {
                padding: 0 0 12px;
            }

            .title-strip {
                padding: 10px 12px;
            }

            .content {
                padding: 14px 0 0;
            }

            thead {
                display: table-header-group;
            }

            tr {
                page-break-inside: avoid;
            }

            .stripes span,
            .title-strip,
            th,
            tbody tr:nth-child(even) td {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
        }
    </style>
</head>

<body>
    <div class="bar">
        <button type="button" onclick="window.close()">Close</button>
        <button type="button" class="primary" onclick="window.print()">Print / Save as PDF</button>
    </div>

    <main class="sheet">
        <header>
            <div class="lh">
                <img class="lh-seal" src="../assets/img/omcdh-seal.jpg" alt="Official seal of the Province of Oriental Mindoro">
                <div class="lh-text">
                    <span class="lh-gov">Republic of the Philippines &middot; Province of Oriental Mindoro</span>
                    <p class="lh-name"><?php echo al_h($reportHospital['name']); ?></p>
                    <?php if ($letterheadContact !== ''): ?>
                        <span class="lh-contact"><?php echo al_h($letterheadContact); ?></span>
                    <?php endif; ?>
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
                    Period: <strong><?php echo al_h($periodLabel); ?><?php if ($state['range']['start'] !== null && $state['range']['mode'] !== 'custom'): ?>
                        (<?php echo al_h(date('M j, Y', strtotime($state['range']['start'])) . ' – ' . date('M j, Y', strtotime($state['range']['end']))); ?>)<?php endif; ?></strong>
                    &middot; Total records: <strong><?php echo number_format($total); ?></strong>
                    <?php if ($searchNote !== ''): ?>&middot; Search: <strong><?php echo al_h($searchNote); ?></strong><?php endif; ?>
                </span>
            </div>
        </header>

        <div class="content">
            <?php if (!empty($state['range']['error'])): ?>
                <p class="note" style="margin: 0 0 12px;"><?php echo al_h($state['range']['error']); ?></p>
            <?php endif; ?>

            <h2>Records</h2>
            <?php if (!$rows): ?>
                <p class="empty">No <?php echo al_h(strtolower($module['title'])); ?> match these filters for this period.</p>
            <?php else: ?>
                <table>
                    <thead>
                        <tr>
                            <th class="num">#</th>
                            <?php foreach ($module['columns'] as $c): ?>
                                <th><?php echo al_h($c['label']); ?></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $i => $r): ?>
                            <tr>
                                <td class="num"><?php echo $i + 1; ?></td>
                                <?php foreach ($module['columns'] as $c): ?>
                                    <td><?php echo al_h(al_cell_text($c, $r)); ?></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php if ($truncated): ?>
                    <p class="note">Showing the first <?php echo number_format(count($rows)); ?> of <?php echo number_format($total); ?> records. Narrow the date range or filters to include the rest.</p>
                <?php endif; ?>
            <?php endif; ?>

            <div class="closing">
                <span>Prepared by: <strong><?php echo al_h($generatedBy); ?></strong></span>
                <span>Generated <strong><?php echo al_h($generatedAt); ?></strong></span>
            </div>
        </div>

        <footer class="foot">
            <span>This is a system-generated report from GabayMed. No signature required.</span>
            <span class="page">GabayMed</span>
            <span class="right"><?php echo al_h($title); ?> &middot; <?php echo al_h($periodLabel); ?></span>
        </footer>
    </main>

    <?php if ($autoprint): ?>
        <script>
            window.addEventListener('load', function() {
                window.print();
            });
        </script>
    <?php endif; ?>
</body>

</html>
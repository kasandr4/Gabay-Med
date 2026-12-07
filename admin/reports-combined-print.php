<?php
// admin/reports-combined-print.php
// Print / PDF sheet for the combined Reports page (admin/reports-combined.php),
// 2026-12-06. Same letterhead and layout as admin/report-print.php: seal and
// hospital name, the three seal-colour stripes, the title strip, the table,
// then "Prepared by" and "Generated" once at the end. No Period line and no
// footer notes - the title already says "as of ...".
//
//   reports-combined-print.php?tab=records|inventory&<the page's filters>
//   ...&autoprint=1  -> opens the print dialog on load (Export PDF)
//
// It reads the filters through the same functions as the page
// (includes/combined_report.php), so it prints exactly the table on screen -
// every matching row (up to CR_PRINT_MAX) instead of one page, without the
// View column.

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once '../includes/admin_list_ui.php';
require_once '../includes/hospital_info.php';
require_once '../includes/combined_report.php';

$tab = ($_GET['tab'] ?? 'records') === 'inventory' ? 'inventory' : 'records';
if ($tab === 'records') {
    $s = cr_records_state($conn, $_GET);
    $cnt = cr_records_count($conn, $s);
    $total = $cnt['visits'] + $cnt['confinements'];
    $rows = cr_records_rows($conn, $s, null, 0);
    $title = cr_records_title($s);
} else {
    $s = cr_inventory_state($_GET);
    $total = cr_inventory_count($conn, $s);
    $rows = cr_inventory_rows($conn, $s, null, 0);
    $title = cr_inventory_title($s);
}
$truncated = $total > count($rows);

$generatedAt = date('F j, Y g:i A');
$generatedBy = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')) ?: 'Administrator';
$autoprint = !empty($_GET['autoprint']);

$reportHospital = [
    'name'    => 'Oriental Mindoro Central District Hospital',
    'short'   => 'OMCDH',
    'address' => hospital_info()['address'],
];

/** A PHP string as a CSS string literal (page margin boxes). */
function crp_css_str(string $s): string
{
    $s = str_replace(['\\', '"', "\n", "\r", '<'], ['\\\\', '\\"', ' ', ' ', '\\3C '], $s);
    return '"' . $s . '"';
}
$fileTitle = preg_replace('/[^A-Za-z0-9 _\-]+/u', '', $title);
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
                content: <?php echo crp_css_str($reportHospital['short'] . ' · ' . $title); ?>;
                font: 8.5pt "Segoe UI", Tahoma, sans-serif;
                color: #3d4650;
                vertical-align: bottom;
                padding-bottom: 2mm;
            }



            @bottom-center {
                content: "Page " counter(page) " of " counter(pages);
                font: bold 8.5pt "Segoe UI", Tahoma, sans-serif;
                color: #1a1f24;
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
    <style>
        /* Combined report additions */
        td small {
            display: block;
            color: var(--muted);
            font-size: 11px;
        }

        td.nowrap {
            white-space: nowrap;
        }

        /* Confinement rows: a small grey tag under the date. */
        small.tag {
            display: inline-block;
            margin-top: 3px;
            padding: 0 6px;
            border: 1px solid var(--rule);
            border-radius: 999px;
            font-size: 10px;
            color: var(--muted);
        }

        td.expired,
        td.expired small {
            color: var(--seal-red);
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
                    <?php if (trim((string) $reportHospital['address']) !== ''): ?>
                        <span class="lh-contact"><?php echo al_h($reportHospital['address']); ?></span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="stripes" aria-hidden="true">
                <span class="s-green"></span>
                <span class="s-red"></span>
                <span class="s-gold"></span>
            </div>
            <div class="title-strip">
                <h1><?php echo al_h($title); ?></h1>
            </div>
        </header>

        <div class="content">
            <?php if (!empty($s['period']['error'])): ?>
                <p class="note" style="margin: 0 0 12px;"><?php echo al_h($s['period']['error']); ?></p>
            <?php endif; ?>

            <?php if (!$rows): ?>
                <p class="empty"><?php echo $tab === 'records' ? 'No visits or confinements match these filters for this period.' : 'No medicines match these filters.'; ?></p>
            <?php elseif ($tab === 'records'): ?>
                <table>
                    <thead>
                        <tr>
                            <th class="num">#</th>
                            <th>Date</th>
                            <th>Patient</th>
                            <th>Age · Sex</th>
                            <th>Barangay</th>
                            <th>Doctor · Department</th>
                            <th>Symptoms</th>
                            <th>Diagnosis</th>
                            <th>Medicines · Lab</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $i => $r): ?>
                            <tr>
                                <td class="num"><?php echo $i + 1; ?></td>
                                <td class="nowrap"><?php echo al_h(cr_date($r['row_date'])); ?><?php if ($r['row_type'] === 'confinement'): ?><small class="tag">Confinement</small><?php endif; ?></td>
                                <td><?php echo al_h($r['patient_name']); ?><small><?php echo al_h(CR_CLASS_LABELS[$r['priority_type']] ?? 'Regular'); ?><?php echo $r['was_confined'] ? ' · was confined' : ''; ?></small></td>
                                <td class="nowrap"><?php echo $r['age'] !== null ? (int) $r['age'] : '—'; ?> · <?php echo al_h(CR_SEX_LABELS[$r['sex']] ?? '—'); ?></td>
                                <td><?php echo al_h(cr_barangay($r, true)); ?></td>
                                <td><?php echo al_h($r['doctor_name'] ?? '—'); ?><small><?php echo al_h($r['department_name'] ?? ''); ?></small></td>
                                <td><?php echo al_h($r['symptom_description'] ?: '—'); ?></td>
                                <td><?php if ($r['diagnoses']): foreach ($r['diagnoses'] as $d): ?><div><?php echo al_h($d['name']); ?><?php echo $d['icd10'] !== '' ? ' (' . al_h($d['icd10']) . ')' : ''; ?></div><?php endforeach; else: ?>—<?php endif; ?></td>
                                <td><?php $ml = array_merge($r['medicines'], $r['labs']);
                                    echo $ml ? implode('', array_map(fn($x) => '<div>' . al_h($x) . '</div>', $ml)) : '—'; ?></td>
                                <td><?php echo al_h(cr_row_status($r)[0]); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <table>
                    <thead>
                        <tr>
                            <th class="num">#</th>
                            <th>Medicine</th>
                            <th class="num">pcs / Box</th>
                            <th class="num">Received</th>
                            <th class="num">Issued</th>
                            <th class="num">pcs Left</th>
                            <th class="num">Boxes Left</th>
                            <th>Nearest expiry</th>
                            <th>Funding</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $i => $r): ?>
                            <tr>
                                <td class="num"><?php echo $i + 1; ?></td>
                                <td><?php echo al_h($r['name']); ?><?php if ($r['brand_batch']): ?><small><?php echo al_h($r['brand_batch']); ?></small><?php endif; ?></td>
                                <td class="num"><?php echo (int) $r['units_per_box'] > 1 ? number_format((int) $r['units_per_box']) : '—'; ?></td>
                                <td class="num"><?php echo number_format((int) $r['received']); ?></td>
                                <td class="num"><?php echo number_format((int) $r['issued']); ?></td>
                                <td class="num"><?php echo number_format((int) $r['current_stock']); ?></td>
                                <td class="num"><?php echo $r['boxes_left'] !== null ? number_format($r['boxes_left']) : '—'; ?></td>
                                <td class="nowrap<?php echo $r['expired'] ? ' expired' : ''; ?>"><?php echo al_h(cr_date($r['nearest_expiry'])); ?><?php if ($r['expired']): ?><small>expired</small><?php endif; ?></td>
                                <td><?php echo al_h($r['funding'] ?: '—'); ?></td>
                                <td class="nowrap"><?php echo al_h(CR_STOCK_LABELS[$r['stock_status']]); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
            <?php if ($truncated): ?>
                <p class="note">Showing the first <?php echo number_format(count($rows)); ?> of <?php echo number_format($total); ?> rows. Narrow the period or filters to include the rest.</p>
            <?php endif; ?>

            <div class="closing">
                <span>Prepared by: <strong><?php echo al_h($generatedBy); ?></strong></span>
                <span>Generated <strong><?php echo al_h($generatedAt); ?></strong></span>
            </div>
        </div>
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

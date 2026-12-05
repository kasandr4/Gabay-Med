<?php
// includes/report_sheet.php
//
// The report letterhead for pages that build their OWN report table
// (2026-10-16, pharmacy portal fixes) - first used by the pharmacist's
// Consumption Report, which had "Download CSV" and "Print" while every
// other report page has "Generate Report" and "Export PDF".
//
// It is the same sheet as admin/report-print.php (the records pages'
// shared report): seal, Republic / Province line, hospital name, three
// seal-colour stripes, the title strip, seal-green table header, and on
// every printed page "system-generated" | Page X of Y | title and period.
// The styles below are a copy of that file's, so the two look identical;
// if the letterhead ever changes, change both.
//
//   rs_open($title, $periodLabel, $factsHtml, $generatedBy);
//   ... <h2>Records</h2><table>...</table> ...
//   rs_close($title, $periodLabel, $autoprint);
//
// 2026-12-03: the heading shows the period after the title, and "Prepared by"
// + "Generated" print once at the end of the report (rs_open remembers them
// for rs_close), no longer in the top-right of the letterhead.
//
// $factsHtml is already-escaped HTML for the right side of the title strip.

function rs_h($v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

function rs_css_str(string $s): string
{
    $s = str_replace(['\\', '"', "\n", "\r", '<'], ['\\\\', '\\"', ' ', ' ', '\\3C '], $s);
    return '"' . $s . '"';
}

function rs_open(string $title, string $periodLabel, string $factsHtml, string $generatedBy): void
{
    $reportHospital = [
        'name'    => 'Oriental Mindoro Central District Hospital',
        'short'   => 'OMCDH',
    ];
    $generatedAt = date('F j, Y g:i A');
    $GLOBALS['rs_closing'] = ['by' => $generatedBy, 'at' => $generatedAt];
    $displayTitle = $title . ($periodLabel !== '' ? ' — ' . $periodLabel : '');
    $fileTitle = preg_replace('/[^A-Za-z0-9 _-]+/', '', $title . ' - ' . $periodLabel);
    $rp = fn(string $s) => rs_css_str($s);
?>
    <!DOCTYPE html>
    <html lang="en">

    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title><?php echo rs_h($fileTitle); ?></title>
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

            /* ---- Closing line: prepared by + generated, once at the end. ---- */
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
                    content: <?php echo $rp($reportHospital['short'] . ' · ' . $title); ?>;
                    font: 8.5pt "Segoe UI", Tahoma, sans-serif;
                    color: #3d4650;
                    vertical-align: bottom;
                    padding-bottom: 2mm;
                }

                @top-right {
                    content: <?php echo $rp($periodLabel); ?>;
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
                    content: <?php echo $rp($title . ' · ' . $periodLabel); ?>;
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
                        <p class="lh-name"><?php echo rs_h($reportHospital['name']); ?></p>
                    </div>
                </div>
                <div class="stripes" aria-hidden="true">
                    <span class="s-green"></span>
                    <span class="s-red"></span>
                    <span class="s-gold"></span>
                </div>
                <div class="title-strip">
                    <h1><?php echo rs_h($displayTitle); ?></h1>
                    <span class="facts"><?php echo $factsHtml; ?></span>
                </div>
            </header>

            <div class="content">
            <?php
        }

        function rs_close(string $title, string $periodLabel, bool $autoprint): void
        {
            $closing = $GLOBALS['rs_closing'] ?? ['by' => '', 'at' => date('F j, Y g:i A')];
            ?>
            <div class="closing">
                <span>Prepared by: <strong><?php echo rs_h($closing['by']); ?></strong></span>
                <span>Generated <strong><?php echo rs_h($closing['at']); ?></strong></span>
            </div>
            </div>

            <footer class="foot">
                <span>This is a system-generated report from GabayMed. No signature required.</span>
                <span class="page">GabayMed</span>
                <span class="right"><?php echo rs_h($title); ?> &middot; <?php echo rs_h($periodLabel); ?></span>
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
<?php
        }

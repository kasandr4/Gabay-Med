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
// The letterhead comes from includes/report_header.php (one copy for every
// report); the rest of the styles are a copy of report-print.php's.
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
//
// 2026-12-08: the letterhead itself (seal, hospital name, address and the
// email line) is includes/report_header.php, shared with every other report.

require_once __DIR__ . '/report_header.php';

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
    $reportShort = hospital_info()['short'];
    $generatedAt = date('F j, Y g:i A');
    $GLOBALS['rs_closing'] = ['by' => $generatedBy, 'at' => $generatedAt];
    // "as of" + the period (2026-12-05): "Medicine Consumption Report — By Month as of December 2026".
    $displayTitle = $title . ($periodLabel !== '' ? ' as of ' . preg_replace('/^Year /', '', $periodLabel) : '');
    $title = $displayTitle; // the running page header shows the same heading
    $fileTitle = preg_replace('/[^A-Za-z0-9 _-]+/', '', $displayTitle);
    $rp = fn(string $s) => rs_css_str($s);
?>
    <!DOCTYPE html>
    <html lang="en">

    <head>
        <?php require_once __DIR__ . '/favicon.php'; echo gm_favicon_tag(); ?>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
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

            /* ---- Letterhead: includes/report_header.php ---- */
            <?php echo report_letterhead_css(); ?>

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
                    content: <?php echo $rp($reportShort . ' · ' . $title); ?>;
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

                .content {
                    padding: 14px 0 0;
                }

                thead {
                    display: table-header-group;
                }

                tr {
                    page-break-inside: avoid;
                }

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
            <?php echo report_letterhead_html($displayTitle, $factsHtml); ?>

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

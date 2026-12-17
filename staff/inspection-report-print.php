<?php
// staff/inspection-report-print.php
// Generate Report / Export PDF for Inspection Reports (2026-10-07): the same
// filters as the page (includes/inspection_reports.php). ?autoprint=1 opens
// the print dialog (Save as PDF) - same pattern as the admin portal.

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('storage_inspector');
require_once '../config/db.php';
require_once '../includes/inspection_reports.php';
require_once '../includes/unit_label.php'; // 'PCS' shown as 'pcs' (2026-12-06)
require_once '../includes/report_header.php'; // shared letterhead (2026-12-08)

$f = insp_filters();
$rows = insp_find($conn, $f, 'report');
$problems = insp_problems($conn, $rows, $f);
// 2026-12-09: the title band shows only the title - no inspector / count line,
// no "Filters:" box and no count cards above the table (the filters still pick
// the rows). "Generated" moved down next to "Prepared by".
$inspector = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <title>Inspection Report - GabayMed</title>
    <style>
        body {
            font-family: 'Segoe UI', Arial, sans-serif;
            color: #1f2d2d;
            margin: 28px 34px;
            font-size: 12.5px;
        }

        .bar {
            position: fixed;
            top: 12px;
            right: 16px;
        }

        .bar button {
            background: #14b8a6;
            color: #fff;
            border: 0;
            border-radius: 8px;
            padding: 8px 14px;
            font-weight: 600;
            cursor: pointer;
        }

        /* Letterhead: includes/report_header.php (2026-12-08) */
        <?php echo report_letterhead_css(); ?>

        .rh-letterhead {
            margin-top: 48px;
        }

        .generated {
            margin: 14px 0 0;
            font-size: 12px;
            color: #41545a;
            text-align: right;
        }

        h2 {
            font-size: 14px;
            margin: 18px 0 6px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th,
        td {
            border: 1px solid #c9d5d5;
            padding: 5px 7px;
            text-align: left;
            vertical-align: top;
        }

        th {
            background: #EEF6F5;
            font-size: 11px;
            text-transform: uppercase;
        }

        .sig {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 60px;
            margin-top: 46px;
        }

        .sig div {
            border-top: 1px solid #1f2d2d;
            padding-top: 4px;
            text-align: center;
            font-size: 12px;
        }

        @media print {
            .bar {
                display: none;
            }

            body {
                margin: 12mm;
            }

            .rh-letterhead {
                margin-top: 0;
            }
        }
    </style>
</head>

<body>
    <div class="bar"><button onclick="window.print()">Print / Export PDF</button></div>
    <?php echo report_letterhead_html('Inspection Report — PO Deliveries & Donations', '', '../' . REPORT_SEAL, true); ?>
    <h2>Inspection summary</h2>
    <table>
        <tr>
            <th>Date</th>
            <th>IAR</th>
            <th>PO / Deed no.</th>
            <th>Supplier / donor</th>
            <th>Delivered</th>
            <th>Accepted</th>
            <th>Rejected / short</th>
            <th>Result</th>
            <th>Confirmed by</th>
        </tr>
        <?php foreach ($rows as $r): ?>
            <tr>
                <td><?php echo $r['inspected_at'] ? date('M j, Y', strtotime($r['inspected_at'])) : '—'; ?></td>
                <td><?php echo htmlspecialchars($r['iar_no']); ?></td>
                <td><?php echo htmlspecialchars($r['type'] === 'po' ? ($r['po_no'] ?? '—') : ($r['donation_ref'] ?: '—') . ' (donation)'); ?></td>
                <td><?php echo htmlspecialchars($r['who'] ?? ''); ?></td>
                <td><?php echo number_format((int) $r['delivered']); ?></td>
                <td><?php echo number_format((int) $r['accepted']); ?></td>
                <td><?php echo trim(((int) $r['rejected'] ? number_format((int) $r['rejected']) . ' rejected ' : '') . ($r['short'] ? number_format($r['short']) . ' short' : '')) ?: '—'; ?></td>
                <td><?php echo $r['result'] === 'complete' ? 'Complete' : 'Partial'; ?></td>
                <td><?php echo $r['status'] === 'confirmed' ? htmlspecialchars($r['confirmed_name']) : '— waiting'; ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr>
                <td colspan="9">No inspections match the filters.</td>
            </tr><?php endif; ?>
    </table>
    <h2>Problems found</h2>
    <table>
        <tr>
            <th>Date</th>
            <th>IAR</th>
            <th>Supplier / donor</th>
            <th>Medicine</th>
            <th>Lot / batch</th>
            <th>Problem</th>
            <th>Qty</th>
        </tr>
        <?php foreach ($problems as $p): ?>
            <tr>
                <td><?php echo date('M j, Y', strtotime($p['day'])); ?></td>
                <td><?php echo htmlspecialchars($p['iar_no']); ?></td>
                <td><?php echo htmlspecialchars($p['who'] ?? ''); ?></td>
                <td><?php echo htmlspecialchars($p['medicine']); ?></td>
                <td><?php echo htmlspecialchars($p['lot_no'] ?: '—'); ?></td>
                <td><?php echo htmlspecialchars($p['problem_label'] . ($p['problem_note'] && !$p['is_po'] ? ' — ' . $p['problem_note'] : '')); ?></td>
                <td><?php echo number_format($p['qty']); ?> <?php echo htmlspecialchars(unit_label($p['unit'])); ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$problems): ?><tr>
                <td colspan="7">No problems found.</td>
            </tr><?php endif; ?>
    </table>
    <div class="sig">
        <div>Prepared by: <?php echo htmlspecialchars($inspector); ?><br>Storage Inspector</div>
        <div>Noted by:<br>Head Pharmacist</div>
    </div>
    <p class="generated">Generated <strong><?php echo date('F j, Y g:i A'); ?></strong></p>
    <?php if (!empty($_GET['autoprint'])): ?><script>
            window.onload = function() {
                window.print();
            };
        </script><?php endif; ?>
</body>

</html>
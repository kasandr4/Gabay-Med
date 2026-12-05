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

$f = insp_filters();
$rows = insp_find($conn, $f, 'report');
$problems = insp_problems($conn, $rows, $f);
$applied = [];
if ($f['q'] !== '') $applied[] = 'Search: "' . $f['q'] . '"';
if ($f['from'] !== '' || $f['to'] !== '') $applied[] = 'Period: ' . ($f['from'] ? date('M j, Y', strtotime($f['from'])) : 'start') . ' – ' . ($f['to'] ? date('M j, Y', strtotime($f['to'])) : 'today');
if ($f['type'] !== '') $applied[] = 'Type: ' . ($f['type'] === 'po' ? 'PO deliveries' : 'Donations');
if ($f['supplier'] !== '') $applied[] = 'Supplier / donor: ' . $f['supplier'];
$res = $f['quick'] === 'complete' || $f['quick'] === 'partial' ? $f['quick'] : $f['result'];
if ($res !== '') $applied[] = 'Result: ' . ($res === 'complete' ? 'Complete' : 'Partial / with rejects');
if ($f['problem'] !== '') $applied[] = 'Problem: ' . INSPECTION_PROBLEMS[$f['problem']];
if ($f['quick'] === 'problems') $applied[] = 'Only inspections with problems';
$inspector = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
?>
<!DOCTYPE html>
<html lang="en">

<head>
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

        .hd {
            display: flex;
            justify-content: space-between;
            border-bottom: 2px solid #0f766e;
            padding-bottom: 10px;
            margin: 60px 0 14px;
        }

        .hd h1 {
            font-size: 19px;
            margin: 0;
        }

        .hd p {
            margin: 2px 0;
            color: #55666b;
        }

        .org {
            font-weight: 700;
            color: #0f766e;
            font-size: 13px;
        }

        .meta {
            font-size: 12px;
            color: #41545a;
            background: #F4FBF9;
            border: 1px solid #d5ece7;
            border-radius: 8px;
            padding: 8px 12px;
            margin-bottom: 14px;
        }

        .cards {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 10px;
            margin-bottom: 16px;
        }

        .cards div {
            border: 1px solid #dce6e6;
            border-radius: 8px;
            padding: 8px 12px;
        }

        .cards b {
            display: block;
            font-size: 20px;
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

            .hd {
                margin-top: 0;
            }
        }
    </style>
</head>

<body>
    <div class="bar"><button onclick="window.print()">Print / Export PDF</button></div>
    <div class="hd">
        <div>
            <div class="org">OMCDH · GabayMed</div>
            <h1>Inspection Report — PO Deliveries &amp; Donations</h1>
            <p>Storage Inspector: <?php echo htmlspecialchars($inspector); ?></p>
        </div>
        <div style="text-align:right">
            <p>Generated <?php echo date('F j, Y g:i A'); ?></p>
            <p><?php echo count($rows); ?> inspection<?php echo count($rows) === 1 ? '' : 's'; ?></p>
        </div>
    </div>
    <div class="meta"><b>Filters:</b> <?php echo $applied ? htmlspecialchars(implode(' · ', $applied)) : 'None (all inspections)'; ?></div>
    <div class="cards">
        <div><b><?php echo count($rows); ?></b>Inspections</div>
        <div><b><?php echo count(array_filter($rows, fn($r) => $r['result'] === 'complete')); ?></b>Complete</div>
        <div><b><?php echo count(array_filter($rows, fn($r) => $r['result'] === 'partial')); ?></b>Partial / with rejects</div>
        <div><b><?php echo number_format(array_sum(array_column($problems, 'qty'))); ?></b>Not accepted, short or excess</div>
    </div>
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
                <td><?php echo number_format($p['qty']); ?> <?php echo htmlspecialchars($p['unit']); ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$problems): ?><tr>
                <td colspan="7">No problems found.</td>
            </tr><?php endif; ?>
    </table>
    <div class="sig">
        <div>Prepared by: <?php echo htmlspecialchars($inspector); ?><br>Storage Inspector</div>
        <div>Noted by:<br>Pharmacist</div>
    </div>
    <?php if (!empty($_GET['autoprint'])): ?><script>
            window.onload = function() {
                window.print();
            };
        </script><?php endif; ?>
</body>

</html>
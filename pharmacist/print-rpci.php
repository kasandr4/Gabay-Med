<?php
// pharmacist/print-rpci.php
//
// Report on the Physical Count of Inventories (RPCI) - the COA form a
// government office prints after a stock count (2026-10-17, panel revision:
// "what should be the report for inventory count?").
//
// Printed from a CONFIRMED count: ?batch_id=N (Inventory Count) or
// ?report_id=N (Reports > saved count reports). The lines come from the
// count's saved snapshot (inventory_count_reports.snapshot_data), so the
// printout never changes after the count is confirmed:
//   Balance per card  = the stock when the count was submitted
//                       (expected_count, 063_...; older counts: when assigned)
//   On hand per count = the final count the pharmacist confirmed
//   Shortage/overage  = the difference, in quantity and in pesos
// Unit value is the medicine's latest purchase cost (medicine_batches.
// unit_price of its most recent batch with a price). The batches the count
// corrected (lot, expiry, +/- units) are listed under each medicine.
//
// Signatures: Certified correct by the inventory staff who counted and the
// pharmacist; Approved by the hospital chief; Verified by the COA
// representative - all signed by hand on the printout.

require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/hospital_info.php';
require_once '../includes/not_found.php';

$batchId = (int) ($_GET['batch_id'] ?? 0);
$reportId = (int) ($_GET['report_id'] ?? 0);

$sql = "SELECT r.report_id, r.snapshot_data, r.saved_at, r.total_items,
               b.batch_id, b.batch_number, b.assigned_at, b.submitted_at, b.confirmed_at, b.notes,
               CONCAT(cu.first_name, ' ', cu.last_name) AS counted_by,
               CONCAT(pu.first_name, ' ', pu.last_name) AS confirmed_by
          FROM inventory_count_reports r
          LEFT JOIN inventory_count_batches b ON b.batch_id = r.batch_id
          LEFT JOIN users cu ON cu.user_id = b.assigned_to
          LEFT JOIN users pu ON pu.user_id = COALESCE(b.confirmed_by, r.saved_by)
         WHERE " . ($reportId > 0 ? 'r.report_id = ?' : 'r.batch_id = ?') . " LIMIT 1";
$st = $conn->prepare($sql);
$key = $reportId > 0 ? $reportId : $batchId;
$st->bind_param('i', $key);
$st->execute();
$rep = $st->get_result()->fetch_assoc();
$st->close();

if (!$rep) {
    gm_not_found(
        'No report for this count yet',
        'The Report on the Physical Count of Inventories can be printed once the count has been confirmed.',
        [['Back to Inventory Count', 'inventory-count.php']],
        404
    );
}

$lines = json_decode((string) $rep['snapshot_data'], true);
if (!is_array($lines)) {
    $lines = [];
}

// Medicine details: generic name (Article) and latest unit cost (Unit value).
$ids = array_values(array_unique(array_filter(array_map(fn($l) => (int) ($l['medicine_id'] ?? 0), $lines))));
$meta = [];
if ($ids) {
    $in = implode(',', array_map('intval', $ids));
    $res = $conn->query(
        "SELECT im.medicine_id, im.name, mn.name AS generic,
                (SELECT mb.unit_price FROM medicine_batches mb
                  WHERE mb.medicine_id = im.medicine_id AND mb.unit_price IS NOT NULL AND mb.unit_price > 0
                  ORDER BY mb.received_at DESC, mb.batch_id DESC LIMIT 1) AS unit_cost
           FROM inventory_medicines im
           LEFT JOIN medicine_names mn ON mn.generic_id = im.generic_id
          WHERE im.medicine_id IN ($in)"
    );
    while ($res && ($m = $res->fetch_assoc())) {
        $meta[(int) $m['medicine_id']] = $m;
    }
}

$hosp = hospital_info();
$asAt = $rep['confirmed_at'] ?: $rep['saved_at'];
$money = fn(?float $v): string => $v === null ? '—' : number_format($v, 2);

$totals = ['items' => count($lines), 'short' => 0, 'over' => 0, 'short_value' => 0.0, 'over_value' => 0.0, 'unpriced' => 0];
foreach ($lines as &$l) {
    $m = $meta[(int) ($l['medicine_id'] ?? 0)] ?? null;
    $l['generic'] = $m['generic'] ?? '';
    $l['unit_cost'] = ($m && $m['unit_cost'] !== null) ? (float) $m['unit_cost'] : null;
    $diff = (int) ($l['difference'] ?? 0);
    $l['diff_value'] = $l['unit_cost'] !== null ? $diff * $l['unit_cost'] : null;
    if ($diff < 0) {
        $totals['short']++;
        $totals['short_value'] += $l['diff_value'] ?? 0;
    } elseif ($diff > 0) {
        $totals['over']++;
        $totals['over_value'] += $l['diff_value'] ?? 0;
    }
    if ($l['unit_cost'] === null) {
        $totals['unpriced']++;
    }
}
unset($l);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title><?php echo htmlspecialchars($rep['batch_number'] ?: 'Count'); ?> - Report on the Physical Count of Inventories</title>
    <style>
        @page {
            size: A4 landscape;
            margin: 12mm;
        }

        body {
            font-family: Arial, sans-serif;
            color: #111;
            margin: 24px 32px;
            font-size: 11.5px;
        }

        .bar {
            position: fixed;
            bottom: 16px;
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

        .appendix {
            text-align: right;
            font-style: italic;
            font-size: 11px;
        }

        h1 {
            text-align: center;
            font-size: 15px;
            margin: 6px 0 2px;
            letter-spacing: .04em;
        }

        .sub {
            text-align: center;
            margin: 2px 0;
        }

        .sub b {
            text-decoration: underline;
        }

        .fund {
            margin: 12px 0 4px;
        }

        .accountable {
            margin: 4px 0 10px;
            line-height: 1.6;
        }

        .accountable u {
            font-weight: 700;
            padding: 0 4px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        thead {
            display: table-header-group;
        }

        th,
        td {
            border: 1px solid #333;
            padding: 4px 5px;
            vertical-align: top;
        }

        th {
            background: #eee;
            font-size: 10.5px;
            text-align: center;
        }

        td.num {
            text-align: right;
            white-space: nowrap;
        }

        td small {
            color: #444;
        }

        .short {
            color: #8a1c13;
            font-weight: 700;
        }

        .over {
            color: #1d4ed8;
            font-weight: 700;
        }

        tfoot td {
            font-weight: 700;
            background: #f6f6f6;
        }

        .note {
            margin-top: 6px;
            font-size: 10.5px;
            color: #444;
        }

        .sig {
            display: grid;
            grid-template-columns: 1.4fr 1fr 1fr;
            border: 1px solid #333;
            margin-top: 12px;
            page-break-inside: avoid;
        }

        .sig>div {
            padding: 8px 10px 10px;
        }

        .sig>div+div {
            border-left: 1px solid #333;
        }

        .sig h3 {
            margin: 0 0 4px;
            font-size: 11.5px;
        }

        .sig .pair {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
        }

        .line {
            margin-top: 38px;
            border-top: 1px solid #111;
            text-align: center;
            padding-top: 3px;
        }

        .line small {
            display: block;
            color: #444;
        }

        @media print {
            .bar {
                display: none;
            }

            body {
                margin: 0;
            }
        }
    </style>
</head>

<body>
    <div class="bar"><button onclick="window.print()">Print / Export PDF</button></div>
    <div class="appendix">Appendix 66</div>
    <h1>REPORT ON THE PHYSICAL COUNT OF INVENTORIES</h1>
    <div class="sub"><b>Drugs and Medicines</b></div>
    <div class="sub">(Type of Inventory Item)</div>
    <div class="sub">As at <b><?php echo date('F j, Y', strtotime($asAt)); ?></b></div>

    <div class="fund"><b>Fund Cluster:</b> ______________________ &nbsp;&nbsp; <b>Entity:</b> <?php echo htmlspecialchars($hosp['name']); ?> &nbsp;&nbsp; <b>Count no.:</b> <?php echo htmlspecialchars($rep['batch_number'] ?: '—'); ?></div>
    <div class="accountable">
        For which <u><?php echo htmlspecialchars($rep['confirmed_by'] ?: '____________________'); ?></u>, <u>Pharmacist</u>,
        <u><?php echo htmlspecialchars($hosp['short']); ?> Pharmacy</u> is accountable, having assumed such accountability on ____________________.
    </div>

    <table>
        <thead>
            <tr>
                <th rowspan="2">Article</th>
                <th rowspan="2">Description</th>
                <th rowspan="2">Stock<br>Number</th>
                <th rowspan="2">Unit of<br>Measure</th>
                <th rowspan="2">Unit Value<br>(₱)</th>
                <th>Balance Per Card</th>
                <th>On Hand Per Count</th>
                <th colspan="2">Shortage / Overage</th>
                <th rowspan="2">Remarks</th>
            </tr>
            <tr>
                <th>(Quantity)</th>
                <th>(Quantity)</th>
                <th>Quantity</th>
                <th>Value (₱)</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($lines as $l):
                $diff = (int) ($l['difference'] ?? 0);
                $cls = $diff < 0 ? 'short' : ($diff > 0 ? 'over' : ''); ?>
                <tr>
                    <?php // Article: the generic name, or "Medicine" when it would only repeat the description. 
                    ?>
                    <td><?php $g = trim((string) $l['generic']);
                        echo htmlspecialchars($g !== '' && strcasecmp($g, trim((string) ($l['medicine'] ?? ''))) !== 0 ? $g : 'Medicine'); ?></td>
                    <td>
                        <?php echo htmlspecialchars($l['medicine'] ?? ''); ?>
                        <?php foreach ((array) ($l['batch_changes'] ?? []) as $c): ?>
                            <br><small>Batch <?php echo htmlspecialchars($c['batch_no'] ?? '—'); ?>
                                <?php echo !empty($c['expiry_date']) ? '· exp. ' . date('M Y', strtotime($c['expiry_date'])) : ''; ?>
                                · <?php echo ((int) $c['units'] > 0 ? '+' : '') . number_format((int) $c['units']); ?> adjusted</small>
                        <?php endforeach; ?>
                    </td>
                    <td><?php echo 'MED-' . str_pad((string) (int) ($l['medicine_id'] ?? 0), 5, '0', STR_PAD_LEFT); ?></td>
                    <td><?php echo htmlspecialchars($l['unit'] ?? ''); ?></td>
                    <td class="num"><?php echo $money($l['unit_cost']); ?></td>
                    <td class="num"><?php echo number_format((int) ($l['expected_count'] ?? $l['system_count'] ?? 0)); ?></td>
                    <td class="num"><b><?php echo number_format((int) ($l['final_count'] ?? 0)); ?></b></td>
                    <td class="num <?php echo $cls; ?>"><?php echo $diff === 0 ? '—' : ($diff > 0 ? '+' : '') . number_format($diff); ?></td>
                    <td class="num <?php echo $cls; ?>"><?php echo $diff === 0 ? '—' : $money($l['diff_value']); ?></td>
                    <td><?php echo htmlspecialchars(($l['remarks'] ?? '') !== '' ? $l['remarks'] : ($diff < 0 ? 'Shortage' : ($diff > 0 ? 'Overage' : 'In order'))); ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
        <tfoot>
            <tr>
                <td colspan="5">
                    Total: <?php echo number_format($totals['items']); ?> item<?php echo $totals['items'] === 1 ? '' : 's'; ?> counted ·
                    <?php echo $totals['short']; ?> with a shortage · <?php echo $totals['over']; ?> with an overage
                </td>
                <td colspan="3" style="text-align:right">Shortage value / Overage value:</td>
                <td class="num" colspan="2"><span class="short"><?php echo $money($totals['short_value']); ?></span> / <span class="over"><?php echo $money($totals['over_value']); ?></span></td>
            </tr>
        </tfoot>
    </table>
    <div class="note">
        Balance per card = the system stock when the count was submitted (for counts before Oct 17, 2026: when it was assigned). On hand per count = the final count confirmed by the pharmacist.
        Unit value = latest purchase cost of the medicine<?php echo $totals['unpriced'] ? ' (' . $totals['unpriced'] . ' item' . ($totals['unpriced'] === 1 ? ' has' : 's have') . ' no recorded cost, shown as —)' : ''; ?>.
        Counted <?php echo $rep['submitted_at'] ? date('F j, Y', strtotime($rep['submitted_at'])) : '—'; ?> · confirmed <?php echo date('F j, Y g:i A', strtotime($asAt)); ?> in GabayMed.
    </div>

    <div class="sig">
        <div>
            <h3>Certified Correct by:</h3>
            <div class="pair">
                <div class="line"><?php echo htmlspecialchars($rep['counted_by'] ?: ''); ?><small>Inventory Staff (counted)</small></div>
                <div class="line"><?php echo htmlspecialchars($rep['confirmed_by'] ?: ''); ?><small>Pharmacist</small></div>
            </div>
            <div style="text-align:center;margin-top:4px;font-size:10.5px">Signature over Printed Name of Inventory Committee Members</div>
        </div>
        <div>
            <h3>Approved by:</h3>
            <div class="line">&nbsp;<small>Signature over Printed Name of Head of Agency / Entity or Authorized Representative<br>(Chief of Hospital)</small></div>
        </div>
        <div>
            <h3>Verified by:</h3>
            <div class="line">&nbsp;<small>Signature over Printed Name of COA Representative</small></div>
        </div>
    </div>
    <?php if (!empty($_GET['autoprint'])): ?><script>
            window.onload = function() {
                window.print();
            };
        </script><?php endif; ?>
</body>

</html>
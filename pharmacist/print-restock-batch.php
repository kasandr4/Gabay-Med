<?php
// pharmacist/print-restock-batch.php
//
// Printable "Report" for a restock batch that has no PR/PO to point at
// (source_type 'manual' or 'import') -- see audit-trail.php's Batches
// tab, which links PR-sourced batches to print-purchase-request.php and
// PO-sourced batches to print-purchase-order.php instead, since those
// already exist and are richer for those two sources.

require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/unit_label.php'; // 'PCS' shown as 'pcs' (2026-12-06)
require_once '../includes/report_header.php'; // shared letterhead (2026-12-08)

$restockBatchId = (int) ($_GET['restock_batch_id'] ?? 0);
if ($restockBatchId <= 0) {
    http_response_code(400);
    exit('Missing restock_batch_id.');
}

$stmt = $conn->prepare(
    "SELECT rb.restock_batch_id, rb.restock_no, rb.source_type, rb.restocked_at,
            CONCAT(COALESCE(u.first_name,''), ' ', COALESCE(u.last_name,'')) AS added_by_name
     FROM restock_batches rb
     LEFT JOIN users u ON u.user_id = rb.added_by
     WHERE rb.restock_batch_id = ? AND rb.source_type IN ('manual', 'import')"
);
$stmt->bind_param('i', $restockBatchId);
$stmt->execute();
$batch = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$batch) {
    http_response_code(404);
    exit('Restock batch not found.');
}

$itemsStmt = $conn->prepare(
    "SELECT mb.batch_id, mb.source, mb.brand, mb.batch_no, mb.units_received, mb.expiry_date,
            mb.unit_price, mb.selling_price, im.name AS medicine, im.unit
     FROM medicine_batches mb
     JOIN inventory_medicines im ON im.medicine_id = mb.medicine_id
     WHERE mb.restock_batch_id = ?
     ORDER BY mb.batch_id ASC"
);
$itemsStmt->bind_param('i', $restockBatchId);
$itemsStmt->execute();
$items = $itemsStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$itemsStmt->close();

$totalUnits = 0;
foreach ($items as $item) {
    $totalUnits += (int) $item['units_received'];
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Restock Batch <?php echo htmlspecialchars($batch['restock_no']); ?> - GabayMed</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: 'Times New Roman', Times, serif; color: #000; max-width: 800px; margin: 0 auto; padding: 36px 32px; font-size: 13px; line-height: 1.4; }
        /* Letterhead: includes/report_header.php (2026-12-08) */
        <?php echo report_letterhead_css(); ?>
        .meta-table { width: 100%; border-collapse: collapse; margin-bottom: 18px; }
        .meta-table td { padding: 4px 0; }
        .meta-table td.label { font-weight: bold; width: 160px; }
        table.items { width: 100%; border-collapse: collapse; margin-bottom: 18px; }
        table.items th, table.items td { border: 1px solid #000; padding: 6px 8px; font-size: 12.5px; }
        table.items th { background: #f0f0f0; text-align: left; }
        table.items td.num { text-align: right; }
        .totals-row td { font-weight: bold; }
        .print-btn { margin-bottom: 20px; }
        @media print {
            .print-btn { display: none; }
        }
    </style>
</head>

<body>
    <div class="print-btn"><button onclick="window.print()">Print</button></div>

    <?php // 2026-12-09: the batch number is part of the title; nothing else in the title band.
    echo report_letterhead_html('Restock Batch Report — ' . $batch['restock_no'], '', '../' . REPORT_SEAL, true); ?>

    <table class="meta-table">
        <tr>
            <td class="label">Source</td>
            <td><?php echo $batch['source_type'] === 'import' ? 'Bulk Import' : 'Manual Entry'; ?></td>
        </tr>
        <tr>
            <td class="label">Added By</td>
            <td><?php echo htmlspecialchars(trim($batch['added_by_name']) !== '' ? $batch['added_by_name'] : '(legacy staff record)'); ?></td>
        </tr>
        <tr>
            <td class="label">Date / Time</td>
            <td><?php echo htmlspecialchars(date('M j, Y g:i A', strtotime($batch['restocked_at']))); ?></td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr>
                <th>Medicine</th>
                <th>Brand</th>
                <th>Funding Source</th>
                <th>Batch No.</th>
                <th>Expiry</th>
                <th class="num">Qty</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($items as $item): ?>
                <tr>
                    <td><?php echo htmlspecialchars($item['medicine']); ?></td>
                    <td><?php echo htmlspecialchars($item['brand'] ?: '—'); ?></td>
                    <td><?php echo htmlspecialchars(ucwords(str_replace('_', ' ', $item['source']))); ?></td>
                    <td><?php echo htmlspecialchars($item['batch_no'] ?: '—'); ?></td>
                    <td><?php echo $item['expiry_date'] ? htmlspecialchars(date('M j, Y', strtotime($item['expiry_date']))) : '—'; ?></td>
                    <td class="num"><?php echo (int) $item['units_received']; ?> <?php echo htmlspecialchars(unit_label($item['unit'])); ?></td>
                </tr>
            <?php endforeach; ?>
            <tr class="totals-row">
                <td colspan="5">Total</td>
                <td class="num"><?php echo $totalUnits; ?></td>
            </tr>
        </tbody>
    </table>
</body>

</html>

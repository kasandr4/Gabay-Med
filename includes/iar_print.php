<?php
// includes/iar_print.php
// Inspection and Acceptance Report (IAR) printout (2026-10-07) - follows the
// COA IAR form: Inspection signed by the Storage Inspector, Acceptance by
// the pharmacist (complete / partial). Used by pharmacist/print-iar.php and
// staff/print-iar.php.
// 2026-10-09: PO deliveries print Requested / Received / Variance + Condition.

require_once __DIR__ . '/inspections.php';

function iar_render(mysqli $conn, int $inspectionId): void
{
    $ins = inspection_load($conn, $inspectionId);
    if (!$ins) {
        http_response_code(404);
        echo 'Inspection not found.';
        return;
    }
    $who = function (?int $id) use ($conn): string {
        if (!$id) {
            return '';
        }
        $r = $conn->query("SELECT first_name, last_name FROM users WHERE user_id = " . (int) $id)->fetch_assoc();
        return $r ? trim($r['first_name'] . ' ' . $r['last_name']) : '';
    };
    // PO no. typed from the paper PO; the legacy Capitol PO record otherwise.
    $po = ['po_no' => $ins['po_no'] ?? null, 'pr_no' => null];
    if ($ins['pr_id']) {
        $po['pr_no'] = $conn->query("SELECT pr_no FROM purchase_requests WHERE pr_id = " . (int) $ins['pr_id'])->fetch_row()[0] ?? null;
    }
    if (empty($po['po_no']) && $ins['po_id']) {
        $po['po_no'] = $conn->query("SELECT po_no FROM purchase_orders WHERE po_id = " . (int) $ins['po_id'])->fetch_row()[0] ?? null;
    }
    $isPo = $ins['type'] === 'po';
    $confirmed = $ins['status'] === 'confirmed';
?>
    <!DOCTYPE html>
    <html lang="en">

    <head>
        <meta charset="UTF-8">
        <title><?php echo htmlspecialchars($ins['iar_no']); ?> - Inspection and Acceptance Report</title>
        <style>
            body {
                font-family: Arial, sans-serif;
                color: #111;
                margin: 24px 32px;
                font-size: 12px;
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

            h1 {
                text-align: center;
                font-size: 16px;
                margin: 40px 0 2px;
                letter-spacing: .04em;
            }

            .sub {
                text-align: center;
                margin-bottom: 14px;
            }

            .meta {
                display: grid;
                grid-template-columns: 1fr 1fr;
                border: 1px solid #333;
            }

            .meta div {
                padding: 5px 8px;
                border-bottom: 1px solid #333;
            }

            .meta div:nth-child(odd) {
                border-right: 1px solid #333;
            }

            table {
                width: 100%;
                border-collapse: collapse;
                margin-top: 10px;
            }

            th,
            td {
                border: 1px solid #333;
                padding: 5px 6px;
                text-align: left;
                vertical-align: top;
            }

            th {
                background: #eee;
                font-size: 11px;
            }

            td.num {
                text-align: right;
            }

            .rej {
                color: #8a1c13;
            }

            .sig {
                display: grid;
                grid-template-columns: 1fr 1fr;
                border: 1px solid #333;
                border-top: 0;
            }

            .sig>div {
                padding: 8px 10px;
                min-height: 120px;
            }

            .sig>div+div {
                border-left: 1px solid #333;
            }

            .sig h3 {
                margin: 0 0 6px;
                font-size: 12px;
                text-align: center;
                letter-spacing: .05em;
            }

            .line {
                margin-top: 34px;
                border-top: 1px solid #111;
                text-align: center;
                padding-top: 3px;
            }

            .draft {
                color: #8a1c13;
                text-align: center;
                font-weight: 700;
                margin-top: 6px;
            }

            @media print {
                .bar {
                    display: none;
                }

                body {
                    margin: 10mm;
                }

                h1 {
                    margin-top: 0;
                }
            }
        </style>
    </head>

    <body>
        <div class="bar"><button onclick="window.print()">Print / Export PDF</button></div>
        <h1>INSPECTION AND ACCEPTANCE REPORT</h1>
        <div class="sub">Oriental Mindoro Central District Hospital (OMCDH) · GabayMed</div>
        <?php if (!$confirmed): ?><div class="draft">NOT YET ACCEPTED — waiting for the pharmacist's confirmation</div><?php endif; ?>
        <div class="meta">
            <div><b>IAR No.:</b> <?php echo htmlspecialchars($ins['iar_no']); ?></div>
            <div><b>Date:</b> <?php echo date('F j, Y', strtotime($ins['inspected_at'] ?? $ins['created_at'])); ?></div>
            <?php if ($isPo): ?>
                <div><b>Supplier:</b> <?php echo htmlspecialchars($ins['supplier_name'] ?? ''); ?></div>
                <div><b>PO No.:</b> <?php echo htmlspecialchars($po['po_no'] ?? '—'); ?><?php echo !empty($po['pr_no']) ? ' (from ' . htmlspecialchars($po['pr_no']) . ')' : ''; ?></div>
                <div><b>Delivery Receipt No.:</b> <?php echo htmlspecialchars($ins['dr_no'] ?? '—'); ?></div>
                <div><b>Invoice No.:</b> <?php echo htmlspecialchars($ins['invoice_no'] ?: '—'); ?></div>
            <?php else: ?>
                <div><b>Donor:</b> <?php echo htmlspecialchars($ins['donor_name'] ?? ''); ?></div>
                <div><b>Deed of donation / ref.:</b> <?php echo htmlspecialchars($ins['donation_ref'] ?: '—'); ?></div>
            <?php endif; ?>
            <div><b>Date delivered / received:</b> <?php echo date('F j, Y', strtotime($ins['delivered_date'])); ?></div>
            <div><b>Fund / source:</b> <?php echo $isPo ? 'Purchase order' : 'Donation'; ?></div>
        </div>
        <?php if ($isPo): ?>
            <!-- 2026-10-09: Requested / Received / Variance + Condition, as inspected. -->
            <table>
                <thead>
                    <tr>
                        <th>Stock No.</th>
                        <th>Description</th>
                        <th>Unit</th>
                        <th>Requested</th>
                        <th>Received</th>
                        <th>Variance</th>
                        <th>Expiry</th>
                        <th>Condition</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($ins['items'] as $it): [$vLabel, $vTone] = inspection_variance((int) $it['qty_ordered'], (int) $it['qty_delivered']);
                        $adds = inspection_condition_adds($it['item_condition']); ?>
                        <tr>
                            <td><?php echo $it['batch_id'] ? 'STK-' . str_pad((string) $it['batch_id'], 5, '0', STR_PAD_LEFT) : '—'; ?></td>
                            <td><?php echo htmlspecialchars($it['medicine_name']); ?><?php echo $it['lot_no'] ? '<br><small>Batch ' . htmlspecialchars($it['lot_no']) . '</small>' : ''; ?><?php echo !empty($it['mfr_lot_no']) ? '<br><small>Lot ' . htmlspecialchars($it['mfr_lot_no']) . '</small>' : ''; ?></td>
                            <td><?php echo htmlspecialchars($it['med_unit']); ?></td>
                            <td class="num"><?php echo number_format((int) $it['qty_ordered']); ?></td>
                            <td class="num"><b><?php echo number_format((int) $it['qty_delivered']); ?></b></td>
                            <td class="<?php echo $vTone === 'ok' ? '' : 'rej'; ?>"><?php echo $vLabel; ?></td>
                            <td><?php echo $it['expiry_date'] ? date('M Y', strtotime($it['expiry_date'])) : '—'; ?></td>
                            <td class="<?php echo $adds ? '' : 'rej'; ?>"><?php echo htmlspecialchars(inspection_condition_label($it['item_condition'])); ?><?php echo $adds ? '' : ' — not accepted'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <!-- Donation (2026-10-10): one batch number (STK-#####) for the whole donation. -->
            <table>
                <thead>
                    <tr>
                        <th>Stock No.</th>
                        <th>Description</th>
                        <th>Unit</th>
                        <th>Received</th>
                        <th>Expiry</th>
                        <th>Condition</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($ins['items'] as $it): $adds = inspection_condition_adds($it['item_condition']); ?>
                        <tr>
                            <td><?php echo htmlspecialchars($it['lot_no'] ?: '—'); ?></td>
                            <td><?php echo htmlspecialchars($it['medicine_name']); ?><?php echo !empty($it['mfr_lot_no']) ? '<br><small>Lot ' . htmlspecialchars($it['mfr_lot_no']) . '</small>' : ''; ?></td>
                            <td><?php echo htmlspecialchars($it['med_unit']); ?></td>
                            <td class="num"><b><?php echo number_format((int) $it['qty_delivered']); ?></b></td>
                            <td><?php echo $it['expiry_date'] ? date('M Y', strtotime($it['expiry_date'])) : '—'; ?></td>
                            <td class="<?php echo $adds ? '' : 'rej'; ?>"><?php echo htmlspecialchars(inspection_condition_label($it['item_condition'])); ?><?php echo $adds ? '' : ' — not accepted'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
        <div class="sig" style="margin-top:12px; border-top:1px solid #333;">
            <div>
                <h3>INSPECTION</h3>
                Date inspected: <?php echo $ins['inspected_at'] ? date('F j, Y', strtotime($ins['inspected_at'])) : '—'; ?><br>
                &#9745; Inspected, verified and found in order as to quantity and specifications (except as noted above).
                <div class="line"><?php echo htmlspecialchars($who((int) $ins['inspected_by'])); ?><br>Storage Inspector</div>
            </div>
            <div>
                <h3>ACCEPTANCE</h3>
                Date received: <?php echo $confirmed ? date('F j, Y', strtotime($ins['confirmed_at'])) : '—'; ?><br>
                <?php echo $confirmed && $ins['result'] === 'complete' ? '&#9745;' : '&#9744;'; ?> Complete &nbsp; <?php echo $confirmed && $ins['result'] === 'partial' ? '&#9745;' : '&#9744;'; ?> Partial
                <div class="line"><?php echo htmlspecialchars($confirmed ? $who((int) $ins['confirmed_by']) : ''); ?><br>Pharmacist / Supply Officer</div>
            </div>
        </div>
        <?php if (!empty($_GET['autoprint'])): ?><script>
                window.onload = function() {
                    window.print();
                };
            </script><?php endif; ?>
    </body>

    </html>
<?php
}

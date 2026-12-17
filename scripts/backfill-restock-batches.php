<?php
// scripts/backfill-restock-batches.php
//
// One-off backfill, run once after migrations/033_restock_batches.sql.
// Reconstructs restock_batches for HISTORICAL medicine_batches rows that
// predate this feature, using the one reliable grouping key that already
// existed at the time: purchase_request_items.batch_id / purchase_order_
// items.batch_id both point back to a single pr_id/po_id, so every lot
// received together for the same PR/PO can be grouped with certainty.
//
// Deliberately does NOT attempt to group pre-existing manual or import
// batches. There is no reliable key for those (created_by + same-minute
// received_at is a guess, and a guess here would misattribute real
// restock events) -- they are left with restock_batch_id = NULL and the
// Batches tab shows them as "Legacy (ungrouped)" rather than a fabricated
// grouping. Run from the command line: php scripts/backfill-restock-batches.php
// Command line only (security audit 2026-12-15): opened in a browser this
// ran the backfill for anyone, without signing in.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/inventory_helpers.php';

function backfill_source(mysqli $conn, string $sourceType): void
{
    [$parentTable, $itemsTable, $idCol, $receivedAtCol, $receivedByCol] = $sourceType === 'pr'
        ? ['purchase_requests', 'purchase_request_items', 'pr_id', 'received_at', 'received_by']
        : ['purchase_orders', 'purchase_order_items', 'po_id', 'received_at', 'received_by'];

    $sql = "SELECT p.{$idCol} AS parent_id, p.{$receivedAtCol} AS received_at, p.{$receivedByCol} AS received_by
            FROM {$parentTable} p
            WHERE p.{$receivedAtCol} IS NOT NULL AND p.{$receivedByCol} IS NOT NULL";
    $res = $conn->query($sql);
    $count = 0;
    while ($parent = $res->fetch_assoc()) {
        $parentId = (int) $parent['parent_id'];

        // Batch ids this PR/PO's items actually point at, excluding any
        // already grouped (idempotent -- safe to re-run).
        $batchIdsStmt = $conn->prepare(
            "SELECT DISTINCT mb.batch_id
             FROM {$itemsTable} it
             JOIN medicine_batches mb ON mb.batch_id = it.batch_id
             WHERE it.{$idCol} = ? AND it.batch_id IS NOT NULL AND mb.restock_batch_id IS NULL"
        );
        $batchIdsStmt->bind_param('i', $parentId);
        $batchIdsStmt->execute();
        $batchIds = [];
        $r = $batchIdsStmt->get_result();
        while ($row = $r->fetch_assoc()) {
            $batchIds[] = (int) $row['batch_id'];
        }
        $batchIdsStmt->close();

        if (empty($batchIds)) {
            continue;
        }

        $conn->begin_transaction();
        try {
            $restockBatchId = create_restock_batch($conn, $sourceType, $parentId, (int) $parent['received_by']);
            // Backdate restocked_at to the actual historical receiving
            // time, not NOW() (create_restock_batch defaults to NOW()
            // for live restocks, which isn't right for a backfill).
            $update = $conn->prepare('UPDATE restock_batches SET restocked_at = ? WHERE restock_batch_id = ?');
            $update->bind_param('si', $parent['received_at'], $restockBatchId);
            $update->execute();
            $update->close();

            $placeholders = implode(',', array_fill(0, count($batchIds), '?'));
            $link = $conn->prepare("UPDATE medicine_batches SET restock_batch_id = ? WHERE batch_id IN ({$placeholders})");
            $types = 'i' . str_repeat('i', count($batchIds));
            $link->bind_param($types, $restockBatchId, ...$batchIds);
            $link->execute();
            $link->close();

            $conn->commit();
            $count++;
        } catch (Throwable $e) {
            $conn->rollback();
            fwrite(STDERR, "Failed to backfill {$sourceType} #{$parentId}: {$e->getMessage()}\n");
        }
    }
    echo ucfirst($sourceType) . ": backfilled {$count} restock batch(es).\n";
}

backfill_source($conn, 'pr');
backfill_source($conn, 'po');

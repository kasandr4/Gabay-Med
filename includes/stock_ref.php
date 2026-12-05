<?php
// includes/stock_ref.php
//
// Automatic internal reference for every medicine batch, e.g. STK-00369.
//
// Generated from the batch's database ID, so every batch has one,
// including the imported INVENTORY_STOCKS batches that never had a
// batch number. It is GabayMed's own reference, not the manufacturer's
// lot number (medicine_batches.batch_no, still stored but not shown on
// Inventory View or Expiry Tracking).
//
// Derived at display time rather than stored: batch_id is unique and never
// changes, so the ref is stable forever, and no insert path (Record Stock
// Batch, stock import, PR/PO stock-in, receiving, inventory count, backup
// restore) needs to change for new batches to get one.

function stock_ref(int $batchId): string
{
    return 'STK-' . str_pad((string) $batchId, 5, '0', STR_PAD_LEFT);
}

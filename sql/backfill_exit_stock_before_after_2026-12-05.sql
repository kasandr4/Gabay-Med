-- sql/backfill_exit_stock_before_after_2026-12-05.sql
--
-- Fills in "Stock Before" / "Stock After" on stock-out records saved before
-- those columns existed (046_dispense_stock_before_after.sql, 2026-09-29).
-- Newer records already have them; this only touches rows where they are NULL.
--
-- The numbers are RECONSTRUCTED from the system's own records, not guessed.
-- A medicine's stock just before a stock-out =
--     units received in batches delivered up to that moment
--   - units taken out by earlier stock-outs
--   - units removed as expired up to that moment
--   - inventory-count corrections confirmed up to that moment
--     (system count minus final count)
-- and Stock After = Stock Before - units taken out.
--
-- Safe to run more than once (only NULL rows are filled). Run it in
-- phpMyAdmin on the gabaymed-og database.

DROP TEMPORARY TABLE IF EXISTS tmp_exit_stock;
CREATE TEMPORARY TABLE tmp_exit_stock AS
SELECT l.log_id,
       ( (SELECT COALESCE(SUM(b.units_received), 0) FROM medicine_batches b
           WHERE b.medicine_id = l.medicine_id AND b.received_at <= l.scanned_at)
       - (SELECT COALESCE(SUM(e.units_deducted), 0) FROM medicine_exit_log e
           WHERE e.medicine_id = l.medicine_id
             AND (e.scanned_at < l.scanned_at OR (e.scanned_at = l.scanned_at AND e.log_id < l.log_id)))
       - (SELECT COALESCE(SUM(b.expired_units), 0) FROM medicine_batches b
           WHERE b.medicine_id = l.medicine_id AND b.expired_at IS NOT NULL AND b.expired_at <= l.scanned_at)
       - (SELECT COALESCE(SUM(i.system_count - i.final_count), 0)
            FROM inventory_count_items i
            JOIN inventory_count_batches c ON c.batch_id = i.batch_id
           WHERE i.medicine_id = l.medicine_id AND c.status = 'confirmed'
             AND c.confirmed_at <= l.scanned_at AND i.final_count IS NOT NULL)
       ) AS stock_before,
       l.units_deducted
FROM medicine_exit_log l
WHERE l.stock_before IS NULL OR l.stock_after IS NULL;

UPDATE medicine_exit_log l
JOIN tmp_exit_stock t ON t.log_id = l.log_id
SET l.stock_before = t.stock_before,
    l.stock_after  = t.stock_before - t.units_deducted
WHERE t.stock_before >= t.units_deducted;   -- never write a negative stock

DROP TEMPORARY TABLE IF EXISTS tmp_exit_stock;

-- Check: every stock-out now shows its numbers.
SELECT l.log_id, m.name, l.scanned_at, l.stock_before, l.units_deducted, l.stock_after
FROM medicine_exit_log l JOIN inventory_medicines m ON m.medicine_id = l.medicine_id
ORDER BY l.scanned_at;

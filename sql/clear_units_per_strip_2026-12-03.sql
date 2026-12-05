-- Strips removed from packaging (2026-12-03).
-- Medicines are now packed as boxes + pieces only. The app no longer reads
-- inventory_medicines.units_per_strip or .strip_label, so this clears the old
-- strip sizes. The columns themselves are NOT dropped (drop them after the
-- defense); nothing here touches stock, batches or units_per_box.
--
-- Safe to run more than once. If your migrations folder numbers its files,
-- rename this one to the next number (e.g. 0xx_clear_units_per_strip.sql).

-- 1) Keep what was cleared so it can be put back if needed.
CREATE TABLE IF NOT EXISTS inventory_medicines_strip_backup AS
SELECT medicine_id, units_per_strip, strip_label
FROM inventory_medicines
WHERE units_per_strip IS NOT NULL;

-- 2) Clear the strip sizes.
UPDATE inventory_medicines
SET units_per_strip = NULL
WHERE units_per_strip IS NOT NULL;

-- 3) Check: this should return 0.
SELECT COUNT(*) AS medicines_still_with_strip
FROM inventory_medicines
WHERE units_per_strip IS NOT NULL;

-- ROLLBACK (only if ever needed):
--   UPDATE inventory_medicines im
--   JOIN inventory_medicines_strip_backup b ON b.medicine_id = im.medicine_id
--   SET im.units_per_strip = b.units_per_strip, im.strip_label = b.strip_label;

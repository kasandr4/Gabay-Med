-- sql/donation_new_medicine_2026-12-07.sql
-- Receive Donations: a donated medicine that is NOT in the catalog yet can be
-- inspected as a "New medicine" line. The line is saved without a
-- medicine_id, with what the inspector typed; the Head Pharmacist adds it to
-- the catalog (or matches it to an existing medicine) in Incoming Stock
-- before the receipt can be confirmed.
--
--   medicine_id        now NULL-able: NULL = a new medicine not resolved yet
--   new_medicine_name  generic name typed by the inspector
--   new_strength       e.g. 500mg
--   new_form           dosage form, from the catalog's existing forms
--   new_unit           unit (from medicine_units)
--   new_units_per_box  pcs per box (NULL = not given)
--   new_resolution     how the pharmacist resolved it: 'added' to the
--                      catalog or 'matched' to an existing medicine
--                      (medicine_id is set at the same time)
--
-- Safe to run more than once. Existing rows are untouched (all new columns
-- are NULL; every existing row keeps its medicine_id).

ALTER TABLE inspection_items
    MODIFY COLUMN medicine_id INT(11) NULL;

ALTER TABLE inspection_items
    ADD COLUMN IF NOT EXISTS new_medicine_name VARCHAR(150) NULL AFTER medicine_id,
    ADD COLUMN IF NOT EXISTS new_strength VARCHAR(50) NULL AFTER new_medicine_name,
    ADD COLUMN IF NOT EXISTS new_form VARCHAR(40) NULL AFTER new_strength,
    ADD COLUMN IF NOT EXISTS new_unit VARCHAR(30) NULL AFTER new_form,
    ADD COLUMN IF NOT EXISTS new_units_per_box INT(11) NULL AFTER new_unit,
    ADD COLUMN IF NOT EXISTS new_resolution ENUM('added','matched') NULL AFTER new_units_per_box;

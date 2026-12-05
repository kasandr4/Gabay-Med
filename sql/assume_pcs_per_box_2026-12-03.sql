-- ASSUMED box sizes for demo / testing (2026-12-03).
-- Fills "PCS / Box" for every medicine that has no box size yet, so the
-- "Boxes Left" column in Inventory View shows a number (stock DIV box size).
-- These are made-up, typical pack sizes - set the real ones per medicine in
-- Packaging (Storage Inspector) when you have the actual boxes.
--
--   Tablet / Capsule ................ 100 per box
--   Sachet / Powder ................. 50 per box
--   Vial / Ampule / Ampoule / Bottle  10 per box
--   anything else ................... 50 per box
--
-- Medicines that already have a box size (Amoxicillin 1,000, Paracetamol 500mg
-- 100, Losartan 100, Cetirizine 100, Salbutamol Nebule 30) are NOT changed.
-- Only units_per_box changes - never stock, batches or anything else.
-- Safe to run more than once.

UPDATE inventory_medicines
SET units_per_box = CASE
    WHEN LOWER(name) LIKE "%tablet%" OR LOWER(name) LIKE "%capsule%"
         OR unit IN ("Tablet", "Capsule")                                  THEN 100
    WHEN LOWER(name) LIKE "%sachet%" OR LOWER(name) LIKE "%powder%"        THEN 50
    WHEN LOWER(name) LIKE "%vial%" OR LOWER(name) LIKE "%ampule%"
         OR LOWER(name) LIKE "%ampoule%" OR LOWER(name) LIKE "%polyamp%"
         OR LOWER(name) LIKE "%carpule%"
         OR unit IN ("Vial", "Ampule", "Bottle")                           THEN 10
    ELSE 50
END
WHERE units_per_box <= 1;

-- Check: how many medicines now have a box size.
SELECT units_per_box, COUNT(*) AS medicines
FROM inventory_medicines
GROUP BY units_per_box
ORDER BY units_per_box;

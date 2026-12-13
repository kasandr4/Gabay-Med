-- sql/remove_medicine_dosing_2026-12-13.sql
-- Removes the Recommended Dosing data (2026-12-13).
--
-- The Recommended Dosing feature was removed from the code on 2026-12-13:
-- doctors now always pick the dose, frequency, food and schedule by hand, and
-- nothing reads this table any more. No other table points to it (it only
-- points to inventory_medicines), so dropping it breaks nothing.
--
-- BACK UP THE DATABASE FIRST. The recommended doses in this table are lost
-- once it is dropped.

DROP TABLE IF EXISTS medicine_dosing;

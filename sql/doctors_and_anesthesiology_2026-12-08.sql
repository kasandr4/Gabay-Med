-- sql/doctors_and_anesthesiology_2026-12-08.sql
-- The hospital's current doctors + a new Anesthesiology department.
-- Schema and departments only; the doctor accounts themselves are made by
-- scripts/import-hospital-doctors.php (it needs the app's username and
-- temporary-password code). Run THIS file first, then the script.
--
-- departments.short_code: the short label on the duty calendar
--   (IM, OB, PEDIA, PULMO, SURG, ANES). Existing departments are mapped by
--   name.
-- Anesthesiology: is_active = 0 = NOT bookable by patients or the front
--   desk - the same rule as Surgery (includes/slot_grid.php,
--   bookable_departments()). Its doctors are found by short_code 'ANES'
--   (includes/doctor_portal.php).
-- users.short_code: a doctor's 2-letter code (initials of first name +
--   surname, e.g. JB), unique, editable by admin in User Management.
--
-- Safe to run twice (IF NOT EXISTS / ON DUPLICATE KEY / plain UPDATEs).

ALTER TABLE departments
  ADD COLUMN IF NOT EXISTS short_code VARCHAR(10) NULL
    COMMENT 'Short label for the duty calendar, e.g. IM, SURG, ANES'
    AFTER department_name,
  ADD UNIQUE KEY IF NOT EXISTS uq_departments_short_code (short_code);

UPDATE departments SET short_code = 'IM'    WHERE department_name = 'Internal Medicine';
UPDATE departments SET short_code = 'OB'    WHERE department_name = 'OB-GYN';
UPDATE departments SET short_code = 'PEDIA' WHERE department_name = 'Pediatrics';
UPDATE departments SET short_code = 'PULMO' WHERE department_name = 'Pulmonology';
UPDATE departments SET short_code = 'SURG'  WHERE department_name = 'Surgery';

-- is_active = 0: not bookable by patients or the front desk (same as Surgery).
INSERT INTO departments (department_name, short_code, description, default_duration_minutes, is_active)
VALUES ('Anesthesiology', 'ANES', 'Anesthesia care for surgeries and procedures', 30, 0)
ON DUPLICATE KEY UPDATE short_code = 'ANES', is_active = 0;

ALTER TABLE users
  ADD COLUMN IF NOT EXISTS short_code VARCHAR(4) NULL
    COMMENT 'Doctor code for the duty calendar (initials, e.g. JB); unique; set in User Management'
    AFTER department_id,
  ADD UNIQUE KEY IF NOT EXISTS uq_users_short_code (short_code);

INSERT IGNORE INTO schema_migrations (migration_name) VALUES ('doctors_and_anesthesiology_2026-12-08.sql');

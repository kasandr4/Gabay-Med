-- sql/doctor_duty_days_from_weekly_2026-12-08.sql
-- One-time: convert each doctor's ACTIVE weekly schedule (doctor_weekly_schedules)
-- into duty dates (doctor_duty_days) from the month of the earliest active weekly
-- row (so past weeks still show who was on duty) through the current month + 2,
-- so the duty calendar becomes the ONLY schedule (no weekly fallback).
--
--   * Only active, not archived weekly rows, inside their effective_from / effective_to.
--   * Dates with a leave override (emergency_leave, training, meeting,
--     unavailable) are skipped.
--   * INSERT IGNORE + the unique key (doctor_id, duty_date): no duplicates;
--     dates already in doctor_duty_days are kept as they are.
--   * doctor_weekly_schedules is NOT dropped or changed (kept for history).
--   * duty_schedule (legacy demo rows) is NOT read or changed.
--   * Each converted month also gets a doctor_duty_months row with
--     published_by = NULL, which Set up by doctor shows as "converted from the
--     weekly schedule".
-- Same as scripts/migrate-weekly-to-duty-days.php (which also prints before/after).
-- Requires sql/doctor_duty_calendar_2026-12-08.sql (already run). MariaDB 10.2+.

-- ---- 1. Preview (changes nothing): dates that WOULD be created per doctor ----
WITH RECURSIVE d AS (
    SELECT (SELECT DATE_FORMAT(MIN(effective_from), '%Y-%m-01') FROM doctor_weekly_schedules WHERE status = 'active' AND archived_at IS NULL) AS dt
    UNION ALL
    SELECT dt + INTERVAL 1 DAY FROM d
    WHERE dt < LAST_DAY(DATE_FORMAT(CURDATE(), '%Y-%m-01') + INTERVAL 2 MONTH)
)
SELECT w.doctor_id, CONCAT(u.first_name, ' ', u.last_name) AS doctor,
       DATE_FORMAT(d.dt, '%Y-%m') AS month, COUNT(*) AS dates_to_create
FROM d
JOIN doctor_weekly_schedules w
  ON w.day_of_week = WEEKDAY(d.dt) + 1
 AND w.status = 'active' AND w.archived_at IS NULL
 AND w.effective_from <= d.dt AND (w.effective_to IS NULL OR w.effective_to >= d.dt)
JOIN users u ON u.user_id = w.doctor_id
LEFT JOIN doctor_schedule_overrides o
  ON o.doctor_id = w.doctor_id AND o.override_date = d.dt
 AND o.status IN ('emergency_leave', 'training', 'meeting', 'unavailable')
LEFT JOIN doctor_duty_days x ON x.doctor_id = w.doctor_id AND x.duty_date = d.dt
WHERE o.override_id IS NULL AND x.duty_day_id IS NULL
GROUP BY w.doctor_id, month
ORDER BY w.doctor_id, month;

-- ---- 2. Convert ----
START TRANSACTION;

INSERT IGNORE INTO doctor_duty_days (doctor_id, duty_date, created_by)
WITH RECURSIVE d AS (
    SELECT (SELECT DATE_FORMAT(MIN(effective_from), '%Y-%m-01') FROM doctor_weekly_schedules WHERE status = 'active' AND archived_at IS NULL) AS dt
    UNION ALL
    SELECT dt + INTERVAL 1 DAY FROM d
    WHERE dt < LAST_DAY(DATE_FORMAT(CURDATE(), '%Y-%m-01') + INTERVAL 2 MONTH)
)
SELECT DISTINCT w.doctor_id, d.dt, NULL
FROM d
JOIN doctor_weekly_schedules w
  ON w.day_of_week = WEEKDAY(d.dt) + 1
 AND w.status = 'active' AND w.archived_at IS NULL
 AND w.effective_from <= d.dt AND (w.effective_to IS NULL OR w.effective_to >= d.dt)
LEFT JOIN doctor_schedule_overrides o
  ON o.doctor_id = w.doctor_id AND o.override_date = d.dt
 AND o.status IN ('emergency_leave', 'training', 'meeting', 'unavailable')
WHERE o.override_id IS NULL;

INSERT IGNORE INTO doctor_duty_months (doctor_id, month_start, published_by, published_at)
SELECT DISTINCT doctor_id, DATE_FORMAT(duty_date, '%Y-%m-01'), NULL, NOW()
FROM doctor_duty_days
WHERE duty_date <= LAST_DAY(DATE_FORMAT(CURDATE(), '%Y-%m-01') + INTERVAL 2 MONTH);

COMMIT;

-- ---- 3. After: duty dates per doctor and month ----
SELECT dd.doctor_id, CONCAT(u.first_name, ' ', u.last_name) AS doctor,
       DATE_FORMAT(dd.duty_date, '%Y-%m') AS month, COUNT(*) AS duty_dates
FROM doctor_duty_days dd JOIN users u ON u.user_id = dd.doctor_id
GROUP BY dd.doctor_id, month
ORDER BY dd.doctor_id, month;

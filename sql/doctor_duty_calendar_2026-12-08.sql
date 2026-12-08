-- sql/doctor_duty_calendar_2026-12-08.sql
-- Date-based monthly duty calendar for doctors (admin Doctor Schedules,
-- "Set up by doctor" + "Monthly Calendar"), like the hospital's printed
-- duty schedule.
--
-- doctor_duty_months: a doctor's month that admin PUBLISHED. When a row
--   exists, only that month's doctor_duty_days are on duty (the recurring
--   weekly pattern is ignored for that month) - even if the month has no
--   days at all (e.g. away the whole month). Months without a row fall
--   back to doctor_weekly_schedules as before.
-- doctor_duty_days: one row per on-duty date. Every duty day is a whole
--   day, 8:00 AM - 5:00 PM; the patient limit comes from the doctor's
--   current limit (includes/schedule_resolver.php).
-- Leave stays in doctor_schedule_overrides and wins over both.
-- The old duty_schedule table (demo data, read by nothing) is left as is.

CREATE TABLE doctor_duty_months (
  doctor_id    INT NOT NULL,
  month_start  DATE NOT NULL COMMENT 'first day of the month',
  published_by INT NULL COMMENT 'admin user_id',
  published_at DATETIME NOT NULL,
  PRIMARY KEY (doctor_id, month_start),
  CONSTRAINT fk_ddm_doctor FOREIGN KEY (doctor_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE doctor_duty_days (
  duty_day_id INT NOT NULL AUTO_INCREMENT,
  doctor_id   INT NOT NULL,
  duty_date   DATE NOT NULL,
  created_by  INT NULL,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (duty_day_id),
  UNIQUE KEY uniq_doctor_duty_date (doctor_id, duty_date),
  KEY idx_ddd_date (duty_date),
  CONSTRAINT fk_ddd_doctor FOREIGN KEY (doctor_id) REFERENCES users (user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

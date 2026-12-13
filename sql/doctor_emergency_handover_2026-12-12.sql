-- sql/doctor_emergency_handover_2026-12-12.sql
-- Emergency hand-over of a doctor's remaining appointments for TODAY
-- (includes/doctor_emergency.php, "I can't attend today").
--
-- doctor_emergency_reports  one row per report: which doctor, today's
--                           date, scope (from now on / whole day /
--                           afternoon), the time the leave starts, the
--                           reason (the detail is shown to admin only)
--                           and who reported it (the doctor, admin or
--                           front desk).
-- appointment_handovers     one row per appointment handed to another
--                           doctor: from / to doctor, old / new time,
--                           whether the patient had already arrived, who
--                           did it, and the patient's later choice in the
--                           portal (keep the new doctor / reschedule with
--                           their own doctor). The appointment row keeps
--                           its id (and so its reference number); only
--                           doctor_id (and the time, if it moved) change.
--                           A separate table rather than new columns on
--                           appointments: it keeps every hand-over (not
--                           just the last), carries the patient's choice
--                           and reaches the reason through report_id, and
--                           leaves appointments' unique slot keys alone.
--
-- doctor_schedule_overrides.start_time: no new column. For
-- status = 'emergency_leave' it now means the time the leave starts
-- (NULL = the whole day, as every existing row has). The doctor is on duty
-- from 8:00 AM until then (includes/schedule_resolver.php).
--
-- Only adds tables and changes a column comment; no existing data changes.

CREATE TABLE IF NOT EXISTS doctor_emergency_reports (
  report_id         INT NOT NULL AUTO_INCREMENT,
  doctor_id         INT NOT NULL,
  report_date       DATE NOT NULL,
  scope             ENUM('from_now','whole_day','afternoon') NOT NULL,
  leave_from        TIME DEFAULT NULL COMMENT 'NULL = whole day',
  reason_key        ENUM('personal','emergency_case','sick','other') NOT NULL,
  reason_text       VARCHAR(255) DEFAULT NULL COMMENT 'Other: typed text; shown to admin only',
  reported_by       INT NOT NULL,
  reported_by_role  VARCHAR(30) NOT NULL,
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (report_id),
  KEY idx_der_doctor_date (doctor_id, report_date),
  CONSTRAINT fk_der_doctor FOREIGN KEY (doctor_id)   REFERENCES users (user_id),
  CONSTRAINT fk_der_by     FOREIGN KEY (reported_by) REFERENCES users (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS appointment_handovers (
  handover_id        INT NOT NULL AUTO_INCREMENT,
  appointment_id     INT NOT NULL,
  report_id          INT NOT NULL,
  original_doctor_id INT NOT NULL,
  new_doctor_id      INT NOT NULL,
  old_slot_start     DATETIME NOT NULL,
  new_slot_start     DATETIME NOT NULL,
  was_checked_in     TINYINT(1) NOT NULL DEFAULT 0,
  handed_over_by     INT NOT NULL,
  handed_over_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  patient_choice     ENUM('keep','reschedule') DEFAULT NULL COMMENT 'NULL = no answer: the new doctor sees them',
  patient_choice_at  DATETIME DEFAULT NULL,
  PRIMARY KEY (handover_id),
  UNIQUE KEY uq_ah_appt_report (appointment_id, report_id),
  KEY idx_ah_appointment (appointment_id),
  KEY idx_ah_new_doctor (new_doctor_id, handed_over_at),
  CONSTRAINT fk_ah_appointment FOREIGN KEY (appointment_id)     REFERENCES appointments (appointment_id),
  CONSTRAINT fk_ah_report      FOREIGN KEY (report_id)          REFERENCES doctor_emergency_reports (report_id),
  CONSTRAINT fk_ah_from        FOREIGN KEY (original_doctor_id) REFERENCES users (user_id),
  CONSTRAINT fk_ah_to          FOREIGN KEY (new_doctor_id)      REFERENCES users (user_id),
  CONSTRAINT fk_ah_by          FOREIGN KEY (handed_over_by)     REFERENCES users (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE doctor_schedule_overrides
  MODIFY start_time TIME DEFAULT NULL
  COMMENT 'Hours start; for emergency_leave = the time the leave starts (NULL = whole day)';

INSERT IGNORE INTO schema_migrations (migration_name, applied_at)
VALUES ('doctor_emergency_handover_2026-12-12', NOW());

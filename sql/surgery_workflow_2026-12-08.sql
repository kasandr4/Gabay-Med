-- sql/surgery_workflow_2026-12-08.sql
-- Surgery referral + anesthesia clearance workflow.
--
-- Every surgery now starts as a REQUEST from the attending doctor of an
-- active confinement (includes/surgery.php). The surgeon accepts and
-- schedules it (or declines); the system assigns the anesthesiologist on
-- duty that date; the anesthesiologist clears it or puts it on hold.
--
-- surgery_schedules.status:
--   requested  attending doctor sent it; no date/time yet
--   scheduled  surgeon accepted: procedure, date, time set; waiting for
--              the anesthesia evaluation
--   cleared    latest anesthesia evaluation = cleared (surgeon may complete)
--   on_hold    latest anesthesia evaluation = on hold (with a reason)
--   declined   surgeon declined the request (decline_reason)
--   completed  surgeon marked it done (only from cleared)
--   cancelled  cancelled with a reason (as before)
-- Existing 'scheduled' / 'completed' / 'cancelled' rows keep their value.
--
-- procedure_name / scheduled_start become NULL-able: a request has a
-- reason/diagnosis and a suggested date, but no procedure or time until
-- the surgeon accepts it.
--
-- anesthesia_evaluations keeps EVERY evaluation (a re-evaluation adds a
-- row); the newest row (evaluated_at, then evaluation_id) is the one that
-- counts. surgery_anesthesia_handovers logs each hand-over between
-- anesthesiologists (with the reason).
--
-- Safe to run twice (IF NOT EXISTS everywhere; the MODIFYs are idempotent).

ALTER TABLE surgery_schedules
  MODIFY COLUMN status ENUM('requested','scheduled','cleared','on_hold','declined','completed','cancelled')
    NOT NULL DEFAULT 'requested',
  MODIFY COLUMN procedure_name VARCHAR(150) NULL
    COMMENT 'Set by the surgeon when accepting',
  MODIFY COLUMN scheduled_start DATETIME NULL
    COMMENT 'Set by the surgeon when accepting',
  MODIFY COLUMN requested_by INT(11) NOT NULL
    COMMENT 'Attending doctor who requested it',
  ADD COLUMN IF NOT EXISTS reason_diagnosis VARCHAR(255) NULL
    COMMENT 'Reason for surgery / diagnosis, from the request' AFTER procedure_name,
  ADD COLUMN IF NOT EXISTS urgency ENUM('elective','urgent','emergency') NOT NULL DEFAULT 'elective'
    AFTER reason_diagnosis,
  ADD COLUMN IF NOT EXISTS suggested_date DATE NULL
    COMMENT 'Date the attending doctor suggested' AFTER urgency,
  ADD COLUMN IF NOT EXISTS accepted_at DATETIME NULL
    COMMENT 'When the surgeon accepted and scheduled it' AFTER status,
  ADD COLUMN IF NOT EXISTS decline_reason VARCHAR(255) NULL AFTER accepted_at,
  ADD COLUMN IF NOT EXISTS declined_at DATETIME NULL AFTER decline_reason,
  ADD COLUMN IF NOT EXISTS anesthesiologist_id INT(11) NULL
    COMMENT 'ANES doctor on duty that date, assigned automatically on accept' AFTER surgeon_id,
  ADD COLUMN IF NOT EXISTS anesthesia_assigned_at DATETIME NULL AFTER anesthesiologist_id,
  ADD KEY IF NOT EXISTS idx_surgery_status (status),
  ADD KEY IF NOT EXISTS idx_surgery_anes_start (anesthesiologist_id, scheduled_start),
  ADD CONSTRAINT fk_surgery_anesthesiologist FOREIGN KEY IF NOT EXISTS (anesthesiologist_id) REFERENCES users (user_id);

CREATE TABLE IF NOT EXISTS anesthesia_evaluations (
  evaluation_id       INT(11) NOT NULL AUTO_INCREMENT,
  surgery_id          INT(11) NOT NULL,
  anesthesiologist_id INT(11) NOT NULL,
  asa_class           ENUM('I','II','III','IV','V') NOT NULL,
  asa_emergency       TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'ASA "E" suffix',
  mallampati          ENUM('I','II','III','IV') NULL,
  npo_since           DATETIME NULL COMMENT 'Fasting since',
  anesthesia_plan     ENUM('general','spinal','epidural','regional','local_sedation') NOT NULL,
  blood_type_units    VARCHAR(60) NULL COMMENT 'e.g. O+ / 1 unit',
  notes               TEXT NULL,
  consent_signed      TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Paper anesthesia consent on file',
  result              ENUM('cleared','on_hold') NOT NULL,
  hold_reason         VARCHAR(255) NULL COMMENT 'Required when result = on_hold',
  evaluated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (evaluation_id),
  KEY idx_anes_eval_surgery (surgery_id, evaluated_at),
  KEY idx_anes_eval_doctor (anesthesiologist_id),
  CONSTRAINT fk_anes_eval_surgery FOREIGN KEY (surgery_id) REFERENCES surgery_schedules (surgery_id),
  CONSTRAINT fk_anes_eval_doctor FOREIGN KEY (anesthesiologist_id) REFERENCES users (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS surgery_anesthesia_handovers (
  handover_id   INT(11) NOT NULL AUTO_INCREMENT,
  surgery_id    INT(11) NOT NULL,
  from_doctor_id INT(11) NOT NULL,
  to_doctor_id  INT(11) NOT NULL,
  reason        VARCHAR(255) NOT NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (handover_id),
  KEY idx_handover_surgery (surgery_id),
  CONSTRAINT fk_handover_surgery FOREIGN KEY (surgery_id) REFERENCES surgery_schedules (surgery_id),
  CONSTRAINT fk_handover_from FOREIGN KEY (from_doctor_id) REFERENCES users (user_id),
  CONSTRAINT fk_handover_to FOREIGN KEY (to_doctor_id) REFERENCES users (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO schema_migrations (migration_name, applied_at)
VALUES ('surgery_workflow_2026-12-08.sql', NOW());

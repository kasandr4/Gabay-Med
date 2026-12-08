-- sql/lab_request_lf001_2026-12-08.sql
-- The lab request as on OMCDH's paper form LF-001
-- (docs/omcdh-lab-forms/request-form.jpg). Run AFTER
-- lab_catalog_omcdh_lf001_2026-12-08.sql (it adds lab_requests.fasting).
--
-- lab_requests gets:
--   clinical_info  "Admitting diagnosis / complaints" - filled in from the
--                  consultation's diagnosis or chief complaint, editable
--   remarks        "Other tests / remarks"
--   received_by / received_at
--                  "Request received": the lab's first "Sample collected"
--                  (or "Refer out") on any test of the request
--   sample_id      "26-12345" (YY-NNNNN): given when the first specimen of
--                  the request is collected; numbers restart every year
--                  (lab_sample_counters), unique
--
-- Not stored (worked out from lab_orders, which already records them):
--   Station        Out-patient = a consultation's request, In-patient = a
--                  confinement's request
--   Collected by / at   lab_orders.accepted_by / collected_at
--   Encoded by / at     lab_orders.entered_by / entered_at
--
-- Safe to run twice: IF NOT EXISTS everywhere; the one data statement only
-- fills empty values and runs once (schema_migrations).

SET NAMES utf8mb4;

ALTER TABLE lab_requests
    ADD COLUMN IF NOT EXISTS clinical_info VARCHAR(255) NULL DEFAULT NULL COMMENT 'LF-001 Admitting diagnosis / complaints' AFTER fasting,
    ADD COLUMN IF NOT EXISTS remarks VARCHAR(255) NULL DEFAULT NULL COMMENT 'LF-001 Other tests / remarks' AFTER clinical_info,
    ADD COLUMN IF NOT EXISTS received_by INT(11) NULL DEFAULT NULL COMMENT 'lab staff whose first action received the request' AFTER remarks,
    ADD COLUMN IF NOT EXISTS received_at DATETIME NULL DEFAULT NULL COMMENT 'LF-001 Request received date/time' AFTER received_by,
    ADD COLUMN IF NOT EXISTS sample_id VARCHAR(12) NULL DEFAULT NULL COMMENT 'YY-NNNNN, given at the first specimen collection' AFTER received_at;

ALTER TABLE lab_requests
    ADD UNIQUE KEY IF NOT EXISTS uq_lab_requests_sample_id (sample_id),
    ADD CONSTRAINT fk_lab_requests_received_by FOREIGN KEY IF NOT EXISTS (received_by) REFERENCES users (user_id) ON DELETE SET NULL;

-- One row per year: the last sample number given that year.
CREATE TABLE IF NOT EXISTS lab_sample_counters (
    sample_year SMALLINT NOT NULL,
    last_no INT(11) NOT NULL DEFAULT 0,
    PRIMARY KEY (sample_year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Requests the lab has already started on: received = the first
-- "Sample collected". Sample IDs are NOT given to past requests (they
-- were never labelled with one).
UPDATE lab_requests r
JOIN (
    SELECT lab_request_id, MIN(accepted_at) AS first_at
    FROM lab_orders
    WHERE lab_request_id IS NOT NULL AND accepted_at IS NOT NULL
    GROUP BY lab_request_id
) f ON f.lab_request_id = r.lab_request_id
JOIN lab_orders o ON o.lab_request_id = r.lab_request_id AND o.accepted_at = f.first_at
SET r.received_at = f.first_at, r.received_by = o.accepted_by
WHERE r.received_at IS NULL
  AND NOT EXISTS (SELECT 1 FROM schema_migrations m WHERE m.migration_name = 'lab_request_lf001_2026-12-08.sql');

INSERT IGNORE INTO schema_migrations (migration_name, applied_at)
VALUES ('lab_request_lf001_2026-12-08.sql', NOW());

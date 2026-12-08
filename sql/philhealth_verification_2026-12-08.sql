-- sql/philhealth_verification_2026-12-08.sql
-- PhilHealth verification (2026-12-08, includes/philhealth.php).
--
-- PhilHealth is its own REQUIRED item at sign-up (Health section), not a
-- Valid ID type. The patient types the 12-digit PIN and uploads either the
-- PhilHealth ID card (front + back) or the MDR (Member Data Record, one
-- page). The front desk checks the number against the document on the ID
-- Verification screen; approving marks it verified.
--
--   philhealth_status   not_verified - on file but never checked (every number
--                                      that existed before this migration)
--                       pending      - a document was uploaded, waiting for
--                                      the front desk
--                       verified     - checked against the card / MDR
--   philhealth_doc_type card = front + back, mdr = one page (front_path)
--   philhealth_*_path   files in uploads/valid_ids/ (blocked from the web),
--                       deleted REG_KEEP_ID_DAYS after the decision
--
-- users.philhealth_id / registration_requests.philhealth_id now hold the 12
-- digits only (shown as 12-345678901-2). Existing values are converted by
-- scripts/philhealth-digits.php, not here.
--
-- Safe to run twice (IF NOT EXISTS everywhere). MariaDB 10.4.

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS philhealth_status ENUM('not_verified','pending','verified') NOT NULL DEFAULT 'not_verified' AFTER philhealth_id,
    ADD COLUMN IF NOT EXISTS philhealth_verified_by INT(11) NULL DEFAULT NULL AFTER philhealth_status,
    ADD COLUMN IF NOT EXISTS philhealth_verified_at DATETIME NULL DEFAULT NULL AFTER philhealth_verified_by,
    ADD COLUMN IF NOT EXISTS philhealth_doc_type ENUM('card','mdr') NULL DEFAULT NULL AFTER philhealth_verified_at,
    ADD COLUMN IF NOT EXISTS philhealth_front_path VARCHAR(255) NULL DEFAULT NULL AFTER philhealth_doc_type,
    ADD COLUMN IF NOT EXISTS philhealth_front_mime VARCHAR(50) NULL DEFAULT NULL AFTER philhealth_front_path,
    ADD COLUMN IF NOT EXISTS philhealth_back_path VARCHAR(255) NULL DEFAULT NULL AFTER philhealth_front_mime,
    ADD COLUMN IF NOT EXISTS philhealth_back_mime VARCHAR(50) NULL DEFAULT NULL AFTER philhealth_back_path,
    -- A change sent from My Profile: when it was sent, and the front desk's
    -- decision (time + reason when not verified). The 30-day file deletion
    -- counts from philhealth_reviewed_at.
    ADD COLUMN IF NOT EXISTS philhealth_submitted_at DATETIME NULL DEFAULT NULL AFTER philhealth_back_mime,
    ADD COLUMN IF NOT EXISTS philhealth_reviewed_at DATETIME NULL DEFAULT NULL AFTER philhealth_submitted_at,
    ADD COLUMN IF NOT EXISTS philhealth_reject_reason VARCHAR(255) NULL DEFAULT NULL AFTER philhealth_reviewed_at,
    ADD INDEX IF NOT EXISTS idx_users_philhealth (philhealth_id),
    ADD INDEX IF NOT EXISTS idx_users_philhealth_status (philhealth_status);

ALTER TABLE registration_requests
    ADD COLUMN IF NOT EXISTS philhealth_status ENUM('not_verified','pending','verified') NOT NULL DEFAULT 'pending' AFTER philhealth_id,
    ADD COLUMN IF NOT EXISTS philhealth_verified_by INT(11) NULL DEFAULT NULL AFTER philhealth_status,
    ADD COLUMN IF NOT EXISTS philhealth_verified_at DATETIME NULL DEFAULT NULL AFTER philhealth_verified_by,
    ADD COLUMN IF NOT EXISTS philhealth_doc_type ENUM('card','mdr') NULL DEFAULT NULL AFTER philhealth_verified_at,
    ADD COLUMN IF NOT EXISTS philhealth_front_path VARCHAR(255) NULL DEFAULT NULL AFTER philhealth_doc_type,
    ADD COLUMN IF NOT EXISTS philhealth_front_mime VARCHAR(50) NULL DEFAULT NULL AFTER philhealth_front_path,
    ADD COLUMN IF NOT EXISTS philhealth_back_path VARCHAR(255) NULL DEFAULT NULL AFTER philhealth_front_mime,
    ADD COLUMN IF NOT EXISTS philhealth_back_mime VARCHAR(50) NULL DEFAULT NULL AFTER philhealth_back_path,
    -- "Correct number" on the review screen: who and when (the check then
    -- counts as ticked; old / new last 4 digits go to the audit log).
    ADD COLUMN IF NOT EXISTS philhealth_corrected_by INT(11) NULL DEFAULT NULL AFTER philhealth_back_mime,
    ADD COLUMN IF NOT EXISTS philhealth_corrected_at DATETIME NULL DEFAULT NULL AFTER philhealth_corrected_by,
    ADD INDEX IF NOT EXISTS idx_reg_philhealth (philhealth_id);

-- Sign-ups made before this migration never uploaded a PhilHealth document:
-- their number is "not verified" (only runs on rows without a document, so
-- running it again changes nothing new).
UPDATE registration_requests
   SET philhealth_status = 'not_verified'
 WHERE philhealth_status = 'pending' AND philhealth_doc_type IS NULL;

INSERT IGNORE INTO schema_migrations (migration_name, applied_at)
VALUES ('philhealth_verification_2026-12-08.sql', NOW());

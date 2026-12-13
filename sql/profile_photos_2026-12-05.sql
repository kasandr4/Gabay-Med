-- sql/profile_photos_2026-12-05.sql
-- Patient profile photos (2026-12-05).
--
-- Doctors need to see the patient's face, but the sign-up ID scans are
-- deleted REG_KEEP_ID_DAYS after the decision (includes/registration.php,
-- reg_cleanup). So the profile photo is stored SEPARATELY, on the account,
-- and kept as long as the account exists.
--
-- Where a photo comes from:
--   signup   - the selfie taken during online sign-up, copied to the account
--              when the front desk approves the ID (reg_approve)
--   walk_in  - taken by the front desk at the walk-in desk (webcam / upload),
--              only when the patient has no photo yet
--   staff    - replaced by the admin from the patient View panel
--   request  - the patient asked for a new photo on My Profile and the front
--              desk approved it
--
-- Files live in uploads/profile_photos/ (blocked from the web by .htaccess)
-- and are only served through role-checked PHP files
-- (admin|doctor|staff/patient-photo.php, patient/my-photo.php,
-- staff/id-file.php?side=selfie). All files are re-encoded 600x600 JPEGs.
--
-- Safe to run once; it is recorded in schema_migrations.

ALTER TABLE users
    ADD COLUMN profile_photo_path   VARCHAR(255) NULL DEFAULT NULL AFTER emergency_contact_number,
    ADD COLUMN profile_photo_set_at DATETIME NULL DEFAULT NULL AFTER profile_photo_path,
    ADD COLUMN profile_photo_set_by INT(11) NULL DEFAULT NULL AFTER profile_photo_set_at,
    ADD COLUMN profile_photo_source ENUM('signup','walk_in','staff','request') NULL DEFAULT NULL AFTER profile_photo_set_by,
    ADD CONSTRAINT fk_users_photo_set_by FOREIGN KEY (profile_photo_set_by) REFERENCES users (user_id) ON DELETE SET NULL;

-- The sign-up selfie. Unlike the ID scans it is NOT deleted 30 days after an
-- approval (it is the profile photo's source). It IS deleted with the ID
-- scans when the sign-up was rejected, and with the row when the email was
-- never verified.
ALTER TABLE registration_requests
    ADD COLUMN selfie_path       VARCHAR(255) NULL DEFAULT NULL AFTER id_back_mime,
    ADD COLUMN selfie_mime       VARCHAR(50)  NULL DEFAULT NULL AFTER selfie_path,
    ADD COLUMN selfie_consent_at DATETIME     NULL DEFAULT NULL AFTER selfie_mime;

-- A patient's request to change their photo. The current photo stays until
-- the front desk approves; a patient has at most one pending request.
CREATE TABLE profile_photo_requests (
    request_id     INT(11) NOT NULL AUTO_INCREMENT,
    patient_id     INT(11) NOT NULL,
    photo_path     VARCHAR(255) NULL DEFAULT NULL,   -- NULL once the file is deleted (rejected / cancelled)
    requested_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    status         ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
    reviewed_by    INT(11) NULL DEFAULT NULL,
    reviewed_at    DATETIME NULL DEFAULT NULL,
    reject_reason  VARCHAR(255) NULL DEFAULT NULL,
    PRIMARY KEY (request_id),
    KEY idx_ppr_patient (patient_id, status),
    KEY idx_ppr_status (status, requested_at),
    CONSTRAINT fk_ppr_patient  FOREIGN KEY (patient_id)  REFERENCES users (user_id) ON DELETE CASCADE,
    CONSTRAINT fk_ppr_reviewer FOREIGN KEY (reviewed_by) REFERENCES users (user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT IGNORE INTO schema_migrations (migration_name) VALUES ('profile_photos_2026-12-05.sql');

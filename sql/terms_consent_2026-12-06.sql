-- sql/terms_consent_2026-12-06.sql
-- Privacy Notice + Terms of Use consent at sign-up (2026-12-06).
--
-- register.php now has a required box: "I have read and agree to the
-- Privacy Notice and Terms of Use." (privacy.php, terms.php). The time it
-- was ticked is saved on the sign-up request, and copied to the account
-- when the front desk approves the ID (includes/registration.php,
-- reg_approve). NULL = agreed before this box existed (older accounts,
-- walk-in records the front desk created).
--
-- Safe to run more than once (MariaDB 10.0.2+: ADD COLUMN IF NOT EXISTS).

ALTER TABLE registration_requests
    ADD COLUMN IF NOT EXISTS terms_accepted_at DATETIME NULL DEFAULT NULL AFTER consent_at;

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS terms_accepted_at DATETIME NULL DEFAULT NULL AFTER profile_photo_source;

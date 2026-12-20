-- sql/philhealth_membership_2026-12-20.sql
-- PhilHealth answer (2026-12-20, includes/philhealth.php).
--
-- Booking never needed a PhilHealth number, and the number stays optional,
-- but every patient now gives ONE of three answers, so no PhilHealth field is
-- left blank and OMCDH can count its OPD patients by PhilHealth status:
--
--   has_pin        - has a PhilHealth number (PIN): it is typed, plus the
--                    card or MDR at sign-up
--   member_no_pin  - a member (or dependent) without the number right now:
--                    reminded to bring the PhilHealth ID or MDR
--   not_member     - not a PhilHealth member yet: reminded to bring a birth
--                    (or marriage) certificate and a valid ID if they want
--                    the hospital's PhilHealth desk to help them register
--   NULL           - not answered yet (accounts made before this): asked on
--                    My Profile, at walk-in and at check-in
--
-- This is NOT philhealth_status, which is the verification of the number
-- (not verified / pending / verified). A saved number always counts as
-- has_pin in the code (ph_membership()), whatever this column says.
--
-- Asked at: Create Account (required), My Profile, Walk-In Booking (new
-- patient, or an older record that has no answer), Patient Admission.
--
-- Safe to run twice. MariaDB 10.4.

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS philhealth_membership ENUM('has_pin','member_no_pin','not_member') NULL DEFAULT NULL AFTER philhealth_status,
    ADD INDEX IF NOT EXISTS idx_users_philhealth_membership (philhealth_membership);

ALTER TABLE registration_requests
    ADD COLUMN IF NOT EXISTS philhealth_membership ENUM('has_pin','member_no_pin','not_member') NULL DEFAULT NULL AFTER philhealth_status;

-- Everyone with a number on file has answered "has_pin" already.
UPDATE users SET philhealth_membership = 'has_pin'
WHERE philhealth_membership IS NULL AND philhealth_id IS NOT NULL AND TRIM(philhealth_id) <> '';

UPDATE registration_requests SET philhealth_membership = 'has_pin'
WHERE philhealth_membership IS NULL AND philhealth_id IS NOT NULL AND TRIM(philhealth_id) <> '';

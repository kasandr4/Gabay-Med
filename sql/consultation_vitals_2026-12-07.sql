-- sql/consultation_vitals_2026-12-07.sql
-- Chief Complaint & Vital Signs on the doctor's Patient Consultation page.
--
-- Stored as columns on `consultations` rather than a separate
-- consultation_vitals table: there is exactly one set of vitals per
-- consultation, every page that shows a consultation already reads this
-- row (no extra join), and older consultations simply keep NULLs, which
-- the pages show as "Not recorded".
--
-- vitals_not_taken: JSON object, field -> reason, only for the required
-- vitals the doctor ticked "Not taken", e.g.
--   {"temp_c": "Patient refused", "bp": "Arm in a cast"}
-- Keys used: temp_c, weight_kg, bp.
--
-- Safe to run more than once (IF NOT EXISTS everywhere).

ALTER TABLE consultations
    ADD COLUMN IF NOT EXISTS chief_complaint    VARCHAR(500)  NULL AFTER outcome,
    ADD COLUMN IF NOT EXISTS temp_c             DECIMAL(4,1)  NULL AFTER chief_complaint,
    ADD COLUMN IF NOT EXISTS pulse_rate         SMALLINT      NULL AFTER temp_c,
    ADD COLUMN IF NOT EXISTS resp_rate          SMALLINT      NULL AFTER pulse_rate,
    ADD COLUMN IF NOT EXISTS bp_systolic        SMALLINT      NULL AFTER resp_rate,
    ADD COLUMN IF NOT EXISTS bp_diastolic       SMALLINT      NULL AFTER bp_systolic,
    ADD COLUMN IF NOT EXISTS weight_kg          DECIMAL(5,1)  NULL AFTER bp_diastolic,
    ADD COLUMN IF NOT EXISTS height_cm          DECIMAL(5,1)  NULL AFTER weight_kg,
    ADD COLUMN IF NOT EXISTS o2_sat             TINYINT       NULL AFTER height_cm,
    ADD COLUMN IF NOT EXISTS vitals_not_taken   JSON          NULL AFTER o2_sat,
    ADD COLUMN IF NOT EXISTS vitals_recorded_by INT           NULL AFTER vitals_not_taken,
    ADD COLUMN IF NOT EXISTS vitals_recorded_at DATETIME      NULL AFTER vitals_recorded_by,
    -- "Last recorded ..." line on the consultation page: latest earlier
    -- consultation of this patient that has vitals.
    ADD INDEX IF NOT EXISTS idx_consult_patient_vitals (patient_id, vitals_recorded_at);

ALTER TABLE consultations
    ADD CONSTRAINT fk_consult_vitals_by FOREIGN KEY IF NOT EXISTS (vitals_recorded_by)
        REFERENCES users (user_id) ON DELETE SET NULL;

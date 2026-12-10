-- sql/lab_in_house_referred_lf001_2026-12-10.sql
-- In-house vs referred-out lab tests, from OMCDH's Laboratory Request Form
-- (OMCDH LF-001, docs/omcdh-lab-forms/request-form.jpg).
--
--   * A test ON the form is done at OMCDH:
--       lab_tests.performed_where = 'in_house', referred_to = NULL
--     (incl. FT3 / FT4 / TSH and the old, switched-off Thyroid Panel THY).
--   * Every other ACTIVE laboratory test is referred out:
--       performed_where = 'referred', referred_to kept when a place is already
--       set (e.g. "Pinamalayan RHU (TB DOTS)", "Provincial Hospital
--       laboratory (Calapan)"), otherwise "Outside laboratory".
--     e.g. COVID-19 Antigen, COVID-19 RT-PCR, Culture & Sensitivity,
--     Histopathology / Biopsy.
--   * Imaging & ECG and Blood Station tests are NOT laboratory tests and are
--     left as they are (to confirm with OMCDH).
--   * "Sputum AFB / GeneXpert (TB)" (code AFB) becomes "GeneXpert MTB/RIF (TB)"
--     (code GXP, referred to Pinamalayan RHU (TB DOTS)) - same row, so past
--     orders and diagnosis suggestions stay linked to it. AFB Stain (code AFBS,
--     Microbiology, in-house, as on the form) is added if it is missing.
--
-- Past orders keep their own test name, status and results (lab_orders is
-- not touched).
--
-- Safe to run twice: AFB Stain is INSERT IGNORE, the rename only matches code
-- AFB, and the in-house / referred settings only run while this file is not
-- yet in schema_migrations (a second run never overwrites an admin's later
-- edits in Admin > Lab Tests). MariaDB 10.4.

SET NAMES utf8mb4;

-- ------------------------------------------------ AFB Stain (if missing)
INSERT IGNORE INTO
    lab_tests (
        code,
        test_name,
        price,
        category,
        section_id,
        result_template,
        specimen,
        performed_where,
        referred_to,
        sort_order,
        is_active
    )
SELECT 'AFBS', 'AFB Stain', 400.00, 'Microbiology', s.section_id, 'single', 'Sputum', 'in_house', NULL, 20, 1
FROM lab_sections s
WHERE
    s.code = 'MICRO'
    AND NOT EXISTS (
        SELECT 1
        FROM lab_tests t
        WHERE
            t.code = 'AFBS'
            OR t.test_name = 'AFB Stain'
    );

-- --------------------------------- Sputum AFB / GeneXpert -> GeneXpert only
UPDATE lab_tests
SET
    code = 'GXP',
    test_name = 'GeneXpert MTB/RIF (TB)',
    performed_where = 'referred',
    referred_to = COALESCE(
        NULLIF(TRIM(referred_to), ''),
        'Pinamalayan RHU (TB DOTS)'
    )
WHERE
    code = 'AFB'
    AND NOT EXISTS (
        SELECT 1
        FROM (
                SELECT lab_test_id
                FROM lab_tests
                WHERE
                    code = 'GXP'
                    OR test_name = 'GeneXpert MTB/RIF (TB)'
            ) AS taken
    );

-- ------------------------------------- on the form -> done at OMCDH
UPDATE lab_tests
SET
    performed_where = 'in_house',
    referred_to = NULL
WHERE
    code IN (
        -- Hematology
        'CBC', 'RBS', 'HH', 'PLT', 'ABO', 'CTBT', 'PBS', 'RETIC', 'ESR', 'PROTIME', 'APTT', 'MAL',
        -- Chemistry
        'CHEM10', 'CHEM8', 'CHEM5', 'LIPID', 'FBS', 'BUN', 'CREA', 'TCHOL', 'TRIG', 'URIC', 'TPAG',
        'AMY', 'LIPASE', 'LDH', 'SGOT', 'SGPT', 'LYTES', 'MG', 'PHOS', 'ALP', 'A1C', 'OGTT', 'BILI',
        'ALB', 'ABG',
        -- Microscopy
        'UA', 'PT', 'KOH', 'FA', 'FOBT', 'KATO',
        -- Microbiology
        'GRAM', 'AFBS',
        -- Serology
        'HBSAG', 'HIV', 'SYPH', 'HCV', 'TYPH', 'LEPTO', 'DENGUE', 'HPYL', 'FT3', 'FT4', 'TSH', 'TFT',
        'PSA', 'CEA', 'CA125', 'CA199', 'FERR', 'PCT', 'AFP', 'HSCRP', 'CKMB', 'HSTROP', 'NTBNP',
        'ASO', 'C3',
        -- Thyroid Panel (TSH, FT4): switched off, but on the form
        'THY'
    )
    AND NOT EXISTS (
        SELECT 1
        FROM schema_migrations m
        WHERE
            m.migration_name = 'lab_in_house_referred_lf001_2026-12-10.sql'
    );

-- ------------------- every other active laboratory test -> referred out
UPDATE lab_tests t
LEFT JOIN lab_sections s ON s.section_id = t.section_id
SET
    t.performed_where = 'referred',
    t.referred_to = COALESCE(
        NULLIF(TRIM(t.referred_to), ''),
        'Outside laboratory'
    )
WHERE
    t.is_active = 1
    AND (
        t.code IS NULL
        OR t.code NOT IN (
            'CBC', 'RBS', 'HH', 'PLT', 'ABO', 'CTBT', 'PBS', 'RETIC', 'ESR', 'PROTIME', 'APTT', 'MAL',
            'CHEM10', 'CHEM8', 'CHEM5', 'LIPID', 'FBS', 'BUN', 'CREA', 'TCHOL', 'TRIG', 'URIC', 'TPAG',
            'AMY', 'LIPASE', 'LDH', 'SGOT', 'SGPT', 'LYTES', 'MG', 'PHOS', 'ALP', 'A1C', 'OGTT', 'BILI',
            'ALB', 'ABG',
            'UA', 'PT', 'KOH', 'FA', 'FOBT', 'KATO',
            'GRAM', 'AFBS',
            'HBSAG', 'HIV', 'SYPH', 'HCV', 'TYPH', 'LEPTO', 'DENGUE', 'HPYL', 'FT3', 'FT4', 'TSH', 'TFT',
            'PSA', 'CEA', 'CA125', 'CA199', 'FERR', 'PCT', 'AFP', 'HSCRP', 'CKMB', 'HSTROP', 'NTBNP',
            'ASO', 'C3', 'THY'
        )
    )
    -- Imaging & ECG and Blood Station are not laboratory tests: left alone.
    AND (
        s.code IS NULL
        OR s.code NOT IN ('IMAGING', 'BLOOD')
    )
    AND NOT EXISTS (
        SELECT 1
        FROM schema_migrations m
        WHERE
            m.migration_name = 'lab_in_house_referred_lf001_2026-12-10.sql'
    );

INSERT IGNORE INTO
    schema_migrations (migration_name, applied_at)
VALUES (
        'lab_in_house_referred_lf001_2026-12-10.sql',
        NOW()
    );

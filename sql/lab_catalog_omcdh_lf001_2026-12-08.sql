-- sql/lab_catalog_omcdh_lf001_2026-12-08.sql
-- Lab test catalog = OMCDH's Laboratory Request Form (OMCDH LF-001,
-- docs/omcdh-lab-forms/request-form.jpg).
--
--   * lab_tests.price            the form's price (PHP), information only - no
--                                billing. Copied to lab_orders.price when a test
--                                is ordered, so a later price change never
--                                rewrites an old request or slip.
--   * lab_tests.run_days         days the test is run, e.g. 'TUE,FRI'
--                                (NULL = every day)
--   * lab_tests.requires_fasting the request then needs Fasting / Non-fasting
--                                (lab_requests.fasting)
--   * lab_tests.is_composite +   Chem 5 / 8 / 10: panels made of other tests,
--     lab_test_components        chosen by the admin in Lab Tests (empty until
--                                OMCDH confirms them; the lab attaches the
--                                result file meanwhile)
--   * tests renamed to the form's wording, moved to the form's sections, the
--     missing ones added (with result fields, no normal ranges - the lab enters
--     its own in Admin > Lab Tests), prices and run days set
--   * Blood Chemistry Panel, Liver Function Test and Thyroid Panel (TSH, FT4)
--     switched off after their diagnosis suggestions are moved to the
--     form's single tests. Past orders keep their own test name.
--
-- Safe to run twice: columns / tables use IF NOT EXISTS, and every data
-- change only runs while this file is not yet in schema_migrations (so a
-- second run never overwrites an admin's later edits). Never deletes a test.
-- MariaDB 10.4.

SET NAMES utf8mb4;

-- ---------------------------------------------------------------- schema
ALTER TABLE lab_tests
    ADD COLUMN IF NOT EXISTS price DECIMAL(10,2) NULL DEFAULT NULL COMMENT 'PHP, from OMCDH LF-001; information only' AFTER test_name,
    ADD COLUMN IF NOT EXISTS run_days VARCHAR(30) NULL DEFAULT NULL COMMENT 'e.g. TUE,FRI; NULL = every day' AFTER price,
    ADD COLUMN IF NOT EXISTS requires_fasting TINYINT(1) NOT NULL DEFAULT 0 AFTER run_days,
    ADD COLUMN IF NOT EXISTS is_composite TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'made of other tests (lab_test_components)' AFTER requires_fasting;

ALTER TABLE lab_orders
    ADD COLUMN IF NOT EXISTS price DECIMAL(10,2) NULL DEFAULT NULL COMMENT 'lab_tests.price when ordered' AFTER test_name;

ALTER TABLE lab_requests
    ADD COLUMN IF NOT EXISTS fasting ENUM('fasting','non_fasting') NULL DEFAULT NULL COMMENT 'set when a test requires fasting' AFTER priority;

CREATE TABLE IF NOT EXISTS lab_test_components (
    panel_test_id INT(11) NOT NULL,
    component_test_id INT(11) NOT NULL,
    sort_order INT(11) NOT NULL DEFAULT 0,
    PRIMARY KEY (panel_test_id, component_test_id),
    KEY idx_ltc_component (component_test_id),
    CONSTRAINT fk_ltc_panel FOREIGN KEY (panel_test_id) REFERENCES lab_tests (lab_test_id) ON DELETE CASCADE,
    CONSTRAINT fk_ltc_component FOREIGN KEY (component_test_id) REFERENCES lab_tests (lab_test_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------- the new tests (by code)
-- code, name, section, template, specimen, composite. INSERT IGNORE: a code
-- that already exists is left alone (its name / section are set below).
INSERT IGNORE INTO lab_tests (code, test_name, category, section_id, result_template, specimen, is_composite, performed_where)
SELECT v.code, v.name, s.name, s.section_id, v.tpl, v.specimen, v.comp, 'in_house'
FROM (
              SELECT 'PBS' code, 'Peripheral Blood Smear' name, 'HEMA' sec, 'narrative' tpl, 'Whole blood (EDTA)' specimen, 0 comp
    UNION ALL SELECT 'RETIC', 'Retic Count', 'HEMA', 'single', 'Whole blood (EDTA)', 0
    UNION ALL SELECT 'PROTIME', 'Protime', 'HEMA', 'panel', 'Citrated plasma', 0
    UNION ALL SELECT 'APTT', 'APTT', 'HEMA', 'panel', 'Citrated plasma', 0
    UNION ALL SELECT 'KATO', 'Stool Kato Katz', 'CM', 'exam', 'Stool', 0
    UNION ALL SELECT 'AFBS', 'AFB Stain', 'MICRO', 'posneg', 'Sputum', 0
    UNION ALL SELECT 'HCV', 'Anti-HCV (Rapid Test)', 'IMMUNO', 'posneg', 'Serum', 0
    UNION ALL SELECT 'LEPTO', 'Leptospira (IgG, IgM)', 'IMMUNO', 'posneg', 'Serum', 0
    UNION ALL SELECT 'HPYL', 'H. pylori (Qualitative)', 'IMMUNO', 'posneg', 'Serum', 0
    UNION ALL SELECT 'FT3', 'FT3', 'IMMUNO', 'single', 'Serum', 0
    UNION ALL SELECT 'FT4', 'FT4', 'IMMUNO', 'single', 'Serum', 0
    UNION ALL SELECT 'TSH', 'TSH', 'IMMUNO', 'single', 'Serum', 0
    UNION ALL SELECT 'TFT', 'FT3, FT4, TSH', 'IMMUNO', 'panel', 'Serum', 0
    UNION ALL SELECT 'PSA', 'PSA', 'IMMUNO', 'single', 'Serum', 0
    UNION ALL SELECT 'CEA', 'CEA', 'IMMUNO', 'single', 'Serum', 0
    UNION ALL SELECT 'CA125', 'CA 125', 'IMMUNO', 'single', 'Serum', 0
    UNION ALL SELECT 'CA199', 'CA 19-9', 'IMMUNO', 'single', 'Serum', 0
    UNION ALL SELECT 'FERR', 'Ferritin', 'IMMUNO', 'single', 'Serum', 0
    UNION ALL SELECT 'PCT', 'Procalcitonin', 'IMMUNO', 'single', 'Serum', 0
    UNION ALL SELECT 'AFP', 'AFP', 'IMMUNO', 'single', 'Serum', 0
    UNION ALL SELECT 'HSCRP', 'HS CRP', 'IMMUNO', 'single', 'Serum', 0
    UNION ALL SELECT 'CKMB', 'CKMB', 'IMMUNO', 'single', 'Serum', 0
    UNION ALL SELECT 'HSTROP', 'HS Trop-I', 'IMMUNO', 'single', 'Serum', 0
    UNION ALL SELECT 'NTBNP', 'NT-proBNP', 'IMMUNO', 'single', 'Serum', 0
    UNION ALL SELECT 'ASO', 'ASO', 'IMMUNO', 'single', 'Serum', 0
    UNION ALL SELECT 'C3', 'C3', 'IMMUNO', 'single', 'Serum', 0
    UNION ALL SELECT 'CHEM10', 'Chem 10', 'CHEM', 'panel', 'Serum (fasting)', 1
    UNION ALL SELECT 'CHEM8', 'Chem 8', 'CHEM', 'panel', 'Serum (fasting)', 1
    UNION ALL SELECT 'CHEM5', 'Chem 5', 'CHEM', 'panel', 'Serum (fasting)', 1
    UNION ALL SELECT 'TCHOL', 'Total Cholesterol', 'CHEM', 'single', 'Serum (fasting)', 0
    UNION ALL SELECT 'TRIG', 'Triglyceride', 'CHEM', 'single', 'Serum (fasting)', 0
    UNION ALL SELECT 'TPAG', 'TPAG', 'CHEM', 'panel', 'Serum', 0
    UNION ALL SELECT 'AMY', 'Amylase', 'CHEM', 'single', 'Serum', 0
    UNION ALL SELECT 'LIPASE', 'Lipase', 'CHEM', 'single', 'Serum', 0
    UNION ALL SELECT 'LDH', 'LDH', 'CHEM', 'single', 'Serum', 0
    UNION ALL SELECT 'SGOT', 'SGOT (AST)', 'CHEM', 'single', 'Serum', 0
    UNION ALL SELECT 'SGPT', 'SGPT (ALT)', 'CHEM', 'single', 'Serum', 0
    UNION ALL SELECT 'MG', 'Magnesium', 'CHEM', 'single', 'Serum', 0
    UNION ALL SELECT 'PHOS', 'Phosphorus', 'CHEM', 'single', 'Serum', 0
    UNION ALL SELECT 'ALP', 'Alkaline Phosphatase', 'CHEM', 'single', 'Serum', 0
    UNION ALL SELECT 'BILI', 'Bilirubin (TB, B1, B2)', 'CHEM', 'panel', 'Serum', 0
    UNION ALL SELECT 'ALB', 'Albumin', 'CHEM', 'single', 'Serum', 0
    UNION ALL SELECT 'ABG', 'ABG', 'CHEM', 'panel', 'Arterial blood (heparinized)', 0
) v
JOIN lab_sections s ON s.code = v.sec
WHERE NOT EXISTS (SELECT 1 FROM schema_migrations m WHERE m.migration_name = 'lab_catalog_omcdh_lf001_2026-12-08.sql');

-- ------------------------------------- every form test: name, section, order
-- (existing tests renamed to the form's wording; RBS + Blood Typing to
-- Hematology and KOH to Clinical Microscopy, as on the form)
UPDATE lab_tests t
JOIN (
              SELECT 'CBC' code, 'CBC' name, 'HEMA' sec, 10 so
    UNION ALL SELECT 'RBS', 'RBS', 'HEMA', 20
    UNION ALL SELECT 'HH', 'HGB/HCT', 'HEMA', 30
    UNION ALL SELECT 'PLT', 'Platelet Count', 'HEMA', 40
    UNION ALL SELECT 'ABO', 'Blood Typing', 'HEMA', 50
    UNION ALL SELECT 'CTBT', 'Bleeding/Clotting Time', 'HEMA', 60
    UNION ALL SELECT 'PBS', 'Peripheral Blood Smear', 'HEMA', 70
    UNION ALL SELECT 'RETIC', 'Retic Count', 'HEMA', 80
    UNION ALL SELECT 'ESR', 'ESR', 'HEMA', 90
    UNION ALL SELECT 'PROTIME', 'Protime', 'HEMA', 100
    UNION ALL SELECT 'APTT', 'APTT', 'HEMA', 110
    UNION ALL SELECT 'MAL', 'Malarial Smear', 'HEMA', 120
    UNION ALL SELECT 'UA', 'Automated Urinalysis', 'CM', 10
    UNION ALL SELECT 'PT', 'Pregnancy Test', 'CM', 20
    UNION ALL SELECT 'KOH', 'KOH', 'CM', 30
    UNION ALL SELECT 'FA', 'Fecalysis', 'CM', 40
    UNION ALL SELECT 'FOBT', 'Fecal Occult Blood Test', 'CM', 50
    UNION ALL SELECT 'KATO', 'Stool Kato Katz', 'CM', 60
    UNION ALL SELECT 'GRAM', 'Gram Stain', 'MICRO', 10
    UNION ALL SELECT 'AFBS', 'AFB Stain', 'MICRO', 20
    UNION ALL SELECT 'HBSAG', 'HBsAg', 'IMMUNO', 10
    UNION ALL SELECT 'HIV', 'HIV (Rapid Test)', 'IMMUNO', 20
    UNION ALL SELECT 'SYPH', 'Syphilis (Rapid Test)', 'IMMUNO', 30
    UNION ALL SELECT 'HCV', 'Anti-HCV (Rapid Test)', 'IMMUNO', 40
    UNION ALL SELECT 'TYPH', 'S. Typhi (IgG, IgM)', 'IMMUNO', 50
    UNION ALL SELECT 'LEPTO', 'Leptospira (IgG, IgM)', 'IMMUNO', 60
    UNION ALL SELECT 'DENGUE', 'Dengue Duo', 'IMMUNO', 70
    UNION ALL SELECT 'HPYL', 'H. pylori (Qualitative)', 'IMMUNO', 80
    UNION ALL SELECT 'FT3', 'FT3', 'IMMUNO', 90
    UNION ALL SELECT 'FT4', 'FT4', 'IMMUNO', 100
    UNION ALL SELECT 'TSH', 'TSH', 'IMMUNO', 110
    UNION ALL SELECT 'TFT', 'FT3, FT4, TSH', 'IMMUNO', 120
    UNION ALL SELECT 'PSA', 'PSA', 'IMMUNO', 130
    UNION ALL SELECT 'CEA', 'CEA', 'IMMUNO', 140
    UNION ALL SELECT 'CA125', 'CA 125', 'IMMUNO', 150
    UNION ALL SELECT 'CA199', 'CA 19-9', 'IMMUNO', 160
    UNION ALL SELECT 'FERR', 'Ferritin', 'IMMUNO', 170
    UNION ALL SELECT 'PCT', 'Procalcitonin', 'IMMUNO', 180
    UNION ALL SELECT 'AFP', 'AFP', 'IMMUNO', 190
    UNION ALL SELECT 'HSCRP', 'HS CRP', 'IMMUNO', 200
    UNION ALL SELECT 'CKMB', 'CKMB', 'IMMUNO', 210
    UNION ALL SELECT 'HSTROP', 'HS Trop-I', 'IMMUNO', 220
    UNION ALL SELECT 'NTBNP', 'NT-proBNP', 'IMMUNO', 230
    UNION ALL SELECT 'ASO', 'ASO', 'IMMUNO', 240
    UNION ALL SELECT 'C3', 'C3', 'IMMUNO', 250
    UNION ALL SELECT 'CHEM10', 'Chem 10', 'CHEM', 10
    UNION ALL SELECT 'CHEM8', 'Chem 8', 'CHEM', 20
    UNION ALL SELECT 'CHEM5', 'Chem 5', 'CHEM', 30
    UNION ALL SELECT 'LIPID', 'Lipid Profile', 'CHEM', 40
    UNION ALL SELECT 'FBS', 'FBS', 'CHEM', 50
    UNION ALL SELECT 'BUN', 'BUN', 'CHEM', 60
    UNION ALL SELECT 'CREA', 'Creatinine', 'CHEM', 70
    UNION ALL SELECT 'TCHOL', 'Total Cholesterol', 'CHEM', 80
    UNION ALL SELECT 'TRIG', 'Triglyceride', 'CHEM', 90
    UNION ALL SELECT 'URIC', 'BUA', 'CHEM', 100
    UNION ALL SELECT 'TPAG', 'TPAG', 'CHEM', 110
    UNION ALL SELECT 'AMY', 'Amylase', 'CHEM', 120
    UNION ALL SELECT 'LIPASE', 'Lipase', 'CHEM', 130
    UNION ALL SELECT 'LDH', 'LDH', 'CHEM', 140
    UNION ALL SELECT 'SGOT', 'SGOT (AST)', 'CHEM', 150
    UNION ALL SELECT 'SGPT', 'SGPT (ALT)', 'CHEM', 160
    UNION ALL SELECT 'LYTES', 'Electrolytes (Na, Ca, K, Cl)', 'CHEM', 170
    UNION ALL SELECT 'MG', 'Magnesium', 'CHEM', 180
    UNION ALL SELECT 'PHOS', 'Phosphorus', 'CHEM', 190
    UNION ALL SELECT 'ALP', 'Alkaline Phosphatase', 'CHEM', 200
    UNION ALL SELECT 'A1C', 'HbA1c', 'CHEM', 210
    UNION ALL SELECT 'OGTT', '75g OGTT', 'CHEM', 220
    UNION ALL SELECT 'BILI', 'Bilirubin (TB, B1, B2)', 'CHEM', 230
    UNION ALL SELECT 'ALB', 'Albumin', 'CHEM', 240
    UNION ALL SELECT 'ABG', 'ABG', 'CHEM', 250
    -- not on the form: kept, listed after the form's tests
    UNION ALL SELECT 'AFB', 'Sputum AFB / GeneXpert (TB)', 'MICRO', 30
    UNION ALL SELECT 'CS', 'Culture & Sensitivity', 'MICRO', 40
    UNION ALL SELECT 'HISTO', 'Histopathology / Biopsy', 'MICRO', 50
    UNION ALL SELECT 'COVAG', 'COVID-19 Antigen', 'IMMUNO', 300
    UNION ALL SELECT 'COVPCR', 'COVID-19 RT-PCR', 'IMMUNO', 310
    UNION ALL SELECT 'BCP', 'Blood Chemistry Panel (Creatinine, BUN, Cholesterol)', 'CHEM', 900
    UNION ALL SELECT 'LFT', 'Liver Function Test', 'CHEM', 910
    UNION ALL SELECT 'THY', 'Thyroid Panel (TSH, FT4)', 'CHEM', 920
) v ON v.code = t.code
JOIN lab_sections s ON s.code = v.sec
SET t.test_name = v.name, t.section_id = s.section_id, t.category = s.name, t.sort_order = v.so
WHERE NOT EXISTS (SELECT 1 FROM schema_migrations m WHERE m.migration_name = 'lab_catalog_omcdh_lf001_2026-12-08.sql');

-- ------------------------------------------------- prices (PHP) + run days
UPDATE lab_tests t
JOIN (
              SELECT 'CBC' code, 350 price, NULL days
    UNION ALL SELECT 'RBS', 200, NULL
    UNION ALL SELECT 'HH', 180, NULL
    UNION ALL SELECT 'PLT', 180, NULL
    UNION ALL SELECT 'ABO', 300, NULL
    UNION ALL SELECT 'CTBT', 150, NULL
    UNION ALL SELECT 'PBS', 170, NULL
    UNION ALL SELECT 'RETIC', 650, NULL
    UNION ALL SELECT 'ESR', 500, NULL
    UNION ALL SELECT 'PROTIME', 900, NULL
    UNION ALL SELECT 'APTT', 900, NULL
    UNION ALL SELECT 'MAL', 360, NULL
    UNION ALL SELECT 'UA', 260, NULL
    UNION ALL SELECT 'PT', 200, NULL
    UNION ALL SELECT 'KOH', 150, NULL
    UNION ALL SELECT 'FA', 100, NULL
    UNION ALL SELECT 'FOBT', 250, NULL
    UNION ALL SELECT 'KATO', 170, NULL
    UNION ALL SELECT 'GRAM', 400, NULL
    UNION ALL SELECT 'AFBS', 400, NULL
    UNION ALL SELECT 'HBSAG', 250, NULL
    UNION ALL SELECT 'HIV', 450, NULL
    UNION ALL SELECT 'SYPH', 400, NULL
    UNION ALL SELECT 'HCV', 800, NULL
    UNION ALL SELECT 'TYPH', 900, NULL
    UNION ALL SELECT 'LEPTO', 1000, NULL
    UNION ALL SELECT 'DENGUE', 1800, NULL
    UNION ALL SELECT 'HPYL', 900, NULL
    UNION ALL SELECT 'FT3', 900, 'TUE,FRI'
    UNION ALL SELECT 'FT4', 900, 'TUE,FRI'
    UNION ALL SELECT 'TSH', 900, 'TUE,FRI'
    UNION ALL SELECT 'TFT', 2500, 'TUE,FRI'
    UNION ALL SELECT 'PSA', 1500, 'TUE,FRI'
    UNION ALL SELECT 'CEA', 2800, 'MON,THU'
    UNION ALL SELECT 'CA125', 2800, 'MON,THU'
    UNION ALL SELECT 'CA199', 2800, 'MON,THU'
    UNION ALL SELECT 'FERR', 2900, 'MON,THU'
    UNION ALL SELECT 'PCT', 1400, NULL
    UNION ALL SELECT 'AFP', 2800, NULL
    UNION ALL SELECT 'HSCRP', 1000, NULL
    UNION ALL SELECT 'CKMB', 1000, NULL
    UNION ALL SELECT 'HSTROP', 1900, NULL
    UNION ALL SELECT 'NTBNP', 2300, NULL
    UNION ALL SELECT 'ASO', 1000, NULL
    UNION ALL SELECT 'C3', 1500, NULL
    UNION ALL SELECT 'CHEM10', 2100, NULL
    UNION ALL SELECT 'CHEM8', 1600, NULL
    UNION ALL SELECT 'CHEM5', 1000, NULL
    UNION ALL SELECT 'LIPID', 800, NULL
    UNION ALL SELECT 'FBS', 200, NULL
    UNION ALL SELECT 'BUN', 200, NULL
    UNION ALL SELECT 'CREA', 200, NULL
    UNION ALL SELECT 'TCHOL', 200, NULL
    UNION ALL SELECT 'TRIG', 200, NULL
    UNION ALL SELECT 'URIC', 200, NULL
    UNION ALL SELECT 'TPAG', 700, NULL
    UNION ALL SELECT 'AMY', 550, NULL
    UNION ALL SELECT 'LIPASE', 1300, NULL
    UNION ALL SELECT 'LDH', 300, NULL
    UNION ALL SELECT 'SGOT', 250, NULL
    UNION ALL SELECT 'SGPT', 250, NULL
    UNION ALL SELECT 'LYTES', 800, NULL
    UNION ALL SELECT 'MG', 700, NULL
    UNION ALL SELECT 'PHOS', 400, NULL
    UNION ALL SELECT 'ALP', 300, NULL
    UNION ALL SELECT 'A1C', 750, NULL
    UNION ALL SELECT 'OGTT', 1200, NULL
    UNION ALL SELECT 'BILI', 800, NULL
    UNION ALL SELECT 'ALB', 250, NULL
    UNION ALL SELECT 'ABG', 1900, NULL
) v ON v.code = t.code
SET t.price = v.price, t.run_days = v.days
WHERE NOT EXISTS (SELECT 1 FROM schema_migrations m WHERE m.migration_name = 'lab_catalog_omcdh_lf001_2026-12-08.sql');

-- ------------------------------------------------------------- fasting
UPDATE lab_tests
   SET requires_fasting = IF(code IN ('FBS', 'LIPID', 'TCHOL', 'TRIG', 'OGTT', 'CHEM5', 'CHEM8', 'CHEM10'), 1, 0)
 WHERE NOT EXISTS (SELECT 1 FROM schema_migrations m WHERE m.migration_name = 'lab_catalog_omcdh_lf001_2026-12-08.sql');

-- Chem 5 / 8 / 10 are made of other tests (components chosen in Lab Tests).
UPDATE lab_tests SET is_composite = 1
 WHERE code IN ('CHEM5', 'CHEM8', 'CHEM10')
   AND NOT EXISTS (SELECT 1 FROM schema_migrations m WHERE m.migration_name = 'lab_catalog_omcdh_lf001_2026-12-08.sql');

-- ------------------------------------------- result fields for the new tests
-- Only for a test that has no fields yet. No normal ranges: the lab enters
-- its own in Admin > Lab Tests.
INSERT INTO lab_test_parameters (lab_test_id, name, unit, input_type, choices, normal_choices, normal_text, decimals, is_required, sort_order)
SELECT t.lab_test_id, v.name, v.unit, v.it, v.choices, v.nc, v.nt, v.decs, v.req, v.so
FROM (
              SELECT 'PBS' code, 'RBC morphology' name, NULL unit, 'longtext' it, NULL choices, NULL nc, NULL nt, NULL decs, 1 req, 10 so
    UNION ALL SELECT 'PBS', 'WBC morphology', NULL, 'longtext', NULL, NULL, NULL, NULL, 1, 20
    UNION ALL SELECT 'PBS', 'Platelet morphology', NULL, 'longtext', NULL, NULL, NULL, NULL, 1, 30
    UNION ALL SELECT 'PBS', 'Impression', NULL, 'longtext', NULL, NULL, NULL, NULL, 1, 40
    UNION ALL SELECT 'RETIC', 'Reticulocyte count', '%', 'number', NULL, NULL, NULL, 1, 1, 10
    UNION ALL SELECT 'PROTIME', 'Prothrombin time (patient)', 'sec', 'number', NULL, NULL, NULL, 1, 1, 10
    UNION ALL SELECT 'PROTIME', 'Control', 'sec', 'number', NULL, NULL, NULL, 1, 1, 20
    UNION ALL SELECT 'PROTIME', 'INR', NULL, 'number', NULL, NULL, NULL, 2, 1, 30
    UNION ALL SELECT 'PROTIME', 'Activity', '%', 'number', NULL, NULL, NULL, 0, 0, 40
    UNION ALL SELECT 'APTT', 'APTT (patient)', 'sec', 'number', NULL, NULL, NULL, 1, 1, 10
    UNION ALL SELECT 'APTT', 'Control', 'sec', 'number', NULL, NULL, NULL, 1, 1, 20
    UNION ALL SELECT 'KATO', 'Result', NULL, 'choice', 'No ova seen|Ova seen', 'No ova seen', 'No ova seen', NULL, 1, 10
    UNION ALL SELECT 'KATO', 'Parasite seen', NULL, 'text', NULL, NULL, NULL, NULL, 0, 20
    UNION ALL SELECT 'KATO', 'Eggs per gram (EPG)', NULL, 'number', NULL, NULL, NULL, 0, 0, 30
    UNION ALL SELECT 'AFBS', 'Result', NULL, 'choice', 'Negative|Scanty|+1|+2|+3', 'Negative', 'Negative', NULL, 1, 10
    UNION ALL SELECT 'HCV', 'Anti-HCV', NULL, 'choice', 'Reactive|Non-reactive|Invalid', 'Non-reactive', 'Non-reactive', NULL, 1, 10
    UNION ALL SELECT 'HCV', 'Kit lot no.', NULL, 'text', NULL, NULL, NULL, NULL, 0, 20
    UNION ALL SELECT 'LEPTO', 'IgG', NULL, 'choice', 'Positive|Negative|Invalid', 'Negative', 'Negative', NULL, 1, 10
    UNION ALL SELECT 'LEPTO', 'IgM', NULL, 'choice', 'Positive|Negative|Invalid', 'Negative', 'Negative', NULL, 1, 20
    UNION ALL SELECT 'LEPTO', 'Kit lot no.', NULL, 'text', NULL, NULL, NULL, NULL, 0, 30
    UNION ALL SELECT 'HPYL', 'H. pylori', NULL, 'choice', 'Positive|Negative|Invalid', 'Negative', 'Negative', NULL, 1, 10
    UNION ALL SELECT 'HPYL', 'Kit lot no.', NULL, 'text', NULL, NULL, NULL, NULL, 0, 20
    UNION ALL SELECT 'FT3', 'FT3', 'pmol/L', 'number', NULL, NULL, NULL, 2, 1, 10
    UNION ALL SELECT 'FT4', 'FT4', 'pmol/L', 'number', NULL, NULL, NULL, 2, 1, 10
    UNION ALL SELECT 'TSH', 'TSH', 'mIU/L', 'number', NULL, NULL, NULL, 2, 1, 10
    UNION ALL SELECT 'TFT', 'FT3', 'pmol/L', 'number', NULL, NULL, NULL, 2, 1, 10
    UNION ALL SELECT 'TFT', 'FT4', 'pmol/L', 'number', NULL, NULL, NULL, 2, 1, 20
    UNION ALL SELECT 'TFT', 'TSH', 'mIU/L', 'number', NULL, NULL, NULL, 2, 1, 30
    UNION ALL SELECT 'PSA', 'PSA', 'ng/mL', 'number', NULL, NULL, NULL, 2, 1, 10
    UNION ALL SELECT 'CEA', 'CEA', 'ng/mL', 'number', NULL, NULL, NULL, 2, 1, 10
    UNION ALL SELECT 'CA125', 'CA 125', 'U/mL', 'number', NULL, NULL, NULL, 1, 1, 10
    UNION ALL SELECT 'CA199', 'CA 19-9', 'U/mL', 'number', NULL, NULL, NULL, 1, 1, 10
    UNION ALL SELECT 'FERR', 'Ferritin', 'ng/mL', 'number', NULL, NULL, NULL, 1, 1, 10
    UNION ALL SELECT 'PCT', 'Procalcitonin', 'ng/mL', 'number', NULL, NULL, NULL, 2, 1, 10
    UNION ALL SELECT 'AFP', 'AFP', 'ng/mL', 'number', NULL, NULL, NULL, 2, 1, 10
    UNION ALL SELECT 'HSCRP', 'HS CRP', 'mg/L', 'number', NULL, NULL, NULL, 2, 1, 10
    UNION ALL SELECT 'CKMB', 'CKMB', 'ng/mL', 'number', NULL, NULL, NULL, 2, 1, 10
    UNION ALL SELECT 'HSTROP', 'HS Troponin I', 'ng/L', 'number', NULL, NULL, NULL, 1, 1, 10
    UNION ALL SELECT 'NTBNP', 'NT-proBNP', 'pg/mL', 'number', NULL, NULL, NULL, 0, 1, 10
    UNION ALL SELECT 'ASO', 'ASO', 'IU/mL', 'number', NULL, NULL, NULL, 0, 1, 10
    UNION ALL SELECT 'C3', 'C3', 'g/L', 'number', NULL, NULL, NULL, 2, 1, 10
    UNION ALL SELECT 'TCHOL', 'Total cholesterol', 'mmol/L', 'number', NULL, NULL, NULL, 2, 1, 10
    UNION ALL SELECT 'TRIG', 'Triglyceride', 'mmol/L', 'number', NULL, NULL, NULL, 2, 1, 10
    UNION ALL SELECT 'TPAG', 'Total protein', 'g/L', 'number', NULL, NULL, NULL, 0, 1, 10
    UNION ALL SELECT 'TPAG', 'Albumin', 'g/L', 'number', NULL, NULL, NULL, 0, 1, 20
    UNION ALL SELECT 'TPAG', 'Globulin', 'g/L', 'number', NULL, NULL, NULL, 0, 1, 30
    UNION ALL SELECT 'TPAG', 'A/G ratio', NULL, 'number', NULL, NULL, NULL, 2, 1, 40
    UNION ALL SELECT 'AMY', 'Amylase', 'U/L', 'number', NULL, NULL, NULL, 0, 1, 10
    UNION ALL SELECT 'LIPASE', 'Lipase', 'U/L', 'number', NULL, NULL, NULL, 0, 1, 10
    UNION ALL SELECT 'LDH', 'LDH', 'U/L', 'number', NULL, NULL, NULL, 0, 1, 10
    UNION ALL SELECT 'SGOT', 'SGOT (AST)', 'U/L', 'number', NULL, NULL, NULL, 0, 1, 10
    UNION ALL SELECT 'SGPT', 'SGPT (ALT)', 'U/L', 'number', NULL, NULL, NULL, 0, 1, 10
    UNION ALL SELECT 'MG', 'Magnesium', 'mmol/L', 'number', NULL, NULL, NULL, 2, 1, 10
    UNION ALL SELECT 'PHOS', 'Phosphorus', 'mmol/L', 'number', NULL, NULL, NULL, 2, 1, 10
    UNION ALL SELECT 'ALP', 'Alkaline phosphatase', 'U/L', 'number', NULL, NULL, NULL, 0, 1, 10
    UNION ALL SELECT 'BILI', 'Total bilirubin (TB)', 'µmol/L', 'number', NULL, NULL, NULL, 1, 1, 10
    UNION ALL SELECT 'BILI', 'Direct bilirubin (B1)', 'µmol/L', 'number', NULL, NULL, NULL, 1, 1, 20
    UNION ALL SELECT 'BILI', 'Indirect bilirubin (B2)', 'µmol/L', 'number', NULL, NULL, NULL, 1, 1, 30
    UNION ALL SELECT 'ALB', 'Albumin', 'g/L', 'number', NULL, NULL, NULL, 0, 1, 10
    UNION ALL SELECT 'ABG', 'pH', NULL, 'number', NULL, NULL, NULL, 2, 1, 10
    UNION ALL SELECT 'ABG', 'pCO2', 'mmHg', 'number', NULL, NULL, NULL, 0, 1, 20
    UNION ALL SELECT 'ABG', 'pO2', 'mmHg', 'number', NULL, NULL, NULL, 0, 1, 30
    UNION ALL SELECT 'ABG', 'HCO3', 'mmol/L', 'number', NULL, NULL, NULL, 1, 1, 40
    UNION ALL SELECT 'ABG', 'O2 saturation', '%', 'number', NULL, NULL, NULL, 0, 1, 50
) v
JOIN lab_tests t ON t.code = v.code
WHERE NOT EXISTS (SELECT 1 FROM lab_test_parameters p WHERE p.lab_test_id = t.lab_test_id)
  AND NOT EXISTS (SELECT 1 FROM schema_migrations m WHERE m.migration_name = 'lab_catalog_omcdh_lf001_2026-12-08.sql');

-- FT3 may already have its one field (added earlier today with sort 1).
UPDATE lab_test_parameters p JOIN lab_tests t ON t.lab_test_id = p.lab_test_id
   SET p.sort_order = 10
 WHERE t.code = 'FT3' AND p.name = 'FT3' AND p.sort_order = 1
   AND NOT EXISTS (SELECT 1 FROM schema_migrations m WHERE m.migration_name = 'lab_catalog_omcdh_lf001_2026-12-08.sql');

-- Electrolytes (Na, Ca, K, Cl): add calcium after sodium.
INSERT INTO lab_test_parameters (lab_test_id, name, unit, input_type, decimals, is_required, sort_order)
SELECT t.lab_test_id, 'Calcium (Ca)', 'mmol/L', 'number', 2, 1, 15
FROM lab_tests t
WHERE t.code = 'LYTES'
  AND NOT EXISTS (SELECT 1 FROM lab_test_parameters p WHERE p.lab_test_id = t.lab_test_id AND p.name = 'Calcium (Ca)')
  AND NOT EXISTS (SELECT 1 FROM schema_migrations m WHERE m.migration_name = 'lab_catalog_omcdh_lf001_2026-12-08.sql');

-- ------------------------------- diagnosis suggestions, then switch off
-- Each old test's suggestion is replaced, in its place, by the form's single
-- tests (same note, except Total Cholesterol, whose note would be about the
-- kidneys). Rows a diagnosis already has are kept (INSERT IGNORE).
INSERT IGNORE INTO diagnosis_lab_tests (diagnosis_id, lab_test_id, note, sort_order)
SELECT dl.diagnosis_id, n.lab_test_id, IF(n.code = 'TCHOL', '', dl.note), dl.sort_order
FROM diagnosis_lab_tests dl
JOIN lab_tests o ON o.lab_test_id = dl.lab_test_id
JOIN (
              SELECT 'LFT' old_code, 'SGOT' new_code, 1 pos
    UNION ALL SELECT 'LFT', 'SGPT', 2
    UNION ALL SELECT 'LFT', 'ALP', 3
    UNION ALL SELECT 'LFT', 'BILI', 4
    UNION ALL SELECT 'LFT', 'ALB', 5
    UNION ALL SELECT 'BCP', 'CREA', 1
    UNION ALL SELECT 'BCP', 'BUN', 2
    UNION ALL SELECT 'BCP', 'TCHOL', 3
    UNION ALL SELECT 'THY', 'TSH', 1
    UNION ALL SELECT 'THY', 'FT4', 2
) m ON m.old_code = o.code
JOIN lab_tests n ON n.code = m.new_code
WHERE NOT EXISTS (SELECT 1 FROM schema_migrations s WHERE s.migration_name = 'lab_catalog_omcdh_lf001_2026-12-08.sql')
ORDER BY dl.diagnosis_id, m.pos;

DELETE dl FROM diagnosis_lab_tests dl
JOIN lab_tests o ON o.lab_test_id = dl.lab_test_id
WHERE o.code IN ('BCP', 'LFT', 'THY')
  AND NOT EXISTS (SELECT 1 FROM schema_migrations s WHERE s.migration_name = 'lab_catalog_omcdh_lf001_2026-12-08.sql');

UPDATE lab_tests SET is_active = 0
 WHERE code IN ('BCP', 'LFT', 'THY')
   AND NOT EXISTS (SELECT 1 FROM schema_migrations s WHERE s.migration_name = 'lab_catalog_omcdh_lf001_2026-12-08.sql');

INSERT IGNORE INTO schema_migrations (migration_name, applied_at)
VALUES ('lab_catalog_omcdh_lf001_2026-12-08.sql', NOW());

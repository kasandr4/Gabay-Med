-- sql/lab_result_forms_omcdh_2026-12-08.sql
-- Result entry and printed results = OMCDH's own result sheets
-- (docs/omcdh-lab-forms/: cbc, urinalysis, fecalysis, hba1c, troponin,
-- syphilis, hbsag).
--
--   * lab_tests.print_layout   which printed sheet the test uses:
--                              cbc | urinalysis | fecalysis | chemistry |
--                              screening | standard (every other test)
--   * lab_tests.result_title   the grey title bar, e.g. 'URINALYSIS RESULT'
--                              (NULL = '<TEST NAME> RESULT')
--   * lab_tests.method         e.g. HPLC, ECLIA, Qualitative Immunochromatography
--   * lab_tests.print_code     TEST column of a chemistry sheet, e.g. 'HBA1C (HPLC)'
--   * lab_orders.result_method the method printed for this order (filled from
--                              lab_tests.method; the RMT can change it)
--   * lab_orders.analyzed_at   "Time analyzed" on the CBC sheet
--   * CBC: OMCDH's units (Hct and differential in %), MCV / MCH / MCHC added
--     under "Others", the female adult ranges printed on OMCDH's sheet
--     (male and child ranges are left as they are), units in plain ASCII
--     ('x10^9/L' - the page prints the ^9 as a superscript)
--   * Urinalysis: Macroscopic / Chemical / Microscopic with OMCDH's fields
--     and choices; Blood, Casts and Crystals switched off ('Others' instead)
--   * Fecalysis: OMCDH's fields + 'Result' (multi-line); 'Parasites / ova'
--     and 'Parasite seen' switched off (written in 'Result' instead)
--   * HbA1c and Troponin I: method, print code, OMCDH's units and ranges
--   * Syphilis and HBsAg: REACTIVE / NON-REACTIVE, method
--
-- No result of these seven tests exists yet; saved results keep their own
-- name / unit / range snapshot in lab_results anyway. Nothing is deleted:
-- replaced fields are switched off (is_active = 0).
--
-- Safe to run twice: columns use IF NOT EXISTS; every data change only runs
-- while this file is not yet in schema_migrations. MariaDB 10.4.

SET NAMES utf8mb4;

-- ---------------------------------------------------------------- schema
ALTER TABLE lab_tests
    ADD COLUMN IF NOT EXISTS print_layout ENUM('standard','cbc','urinalysis','fecalysis','chemistry','screening') NOT NULL DEFAULT 'standard' COMMENT 'printed result sheet' AFTER result_template,
    ADD COLUMN IF NOT EXISTS result_title VARCHAR(120) NULL DEFAULT NULL COMMENT 'title bar; NULL = <TEST NAME> RESULT' AFTER print_layout,
    ADD COLUMN IF NOT EXISTS method VARCHAR(80) NULL DEFAULT NULL COMMENT 'e.g. HPLC, ECLIA' AFTER result_title,
    ADD COLUMN IF NOT EXISTS print_code VARCHAR(40) NULL DEFAULT NULL COMMENT 'e.g. HBA1C (HPLC)' AFTER method;

ALTER TABLE lab_orders
    ADD COLUMN IF NOT EXISTS result_method VARCHAR(80) NULL DEFAULT NULL COMMENT 'method printed on the result' AFTER result_remarks,
    ADD COLUMN IF NOT EXISTS analyzed_at DATETIME NULL DEFAULT NULL COMMENT 'Time analyzed (CBC sheet)' AFTER collected_at;

SET @done = (SELECT COUNT(*) FROM schema_migrations WHERE migration_name = 'lab_result_forms_omcdh_2026-12-08.sql');

-- ------------------------------------------------------------ tests
UPDATE lab_tests SET print_layout = 'cbc', result_title = 'HEMATOLOGY RESULT' WHERE code = 'CBC' AND @done = 0;
UPDATE lab_tests SET print_layout = 'urinalysis', result_title = 'URINALYSIS RESULT' WHERE code = 'UA' AND @done = 0;
UPDATE lab_tests SET print_layout = 'fecalysis', result_title = 'FECALYSIS RESULT' WHERE code = 'FA' AND @done = 0;
UPDATE lab_tests SET print_layout = 'chemistry', result_title = 'CHEMISTRY RESULT', method = 'HPLC', print_code = 'HBA1C (HPLC)' WHERE code = 'A1C' AND @done = 0;
UPDATE lab_tests SET print_layout = 'chemistry', result_title = 'IMMUNOCHEMISTRY RESULT', method = 'ECLIA', print_code = 'TROP-I (ECLIA)' WHERE code = 'HSTROP' AND @done = 0;
UPDATE lab_tests SET print_layout = 'screening', result_title = 'SYPHILIS ANTIBODY (ANTI-TP) SCREENING RESULT', method = 'Qualitative Immunochromatography' WHERE code = 'SYPH' AND @done = 0;
UPDATE lab_tests SET print_layout = 'screening', result_title = 'HEPATITIS B VIRUS SURFACE ANTIGEN SCREENING RESULT', method = 'Qualitative Immunochromatography' WHERE code = 'HBSAG' AND @done = 0;

-- ------------------------------------------------------------ CBC
-- Hematocrit L/L -> %, differential fraction -> %: ranges x 100 first
-- (only while the unit is still the old one, so never twice).
UPDATE lab_reference_ranges r
JOIN lab_test_parameters p ON p.parameter_id = r.parameter_id
JOIN lab_tests t ON t.lab_test_id = p.lab_test_id AND t.code = 'CBC'
SET r.low = r.low * 100, r.high = r.high * 100,
    r.critical_low = r.critical_low * 100, r.critical_high = r.critical_high * 100
WHERE @done = 0
  AND ((p.name = 'Hematocrit' AND p.unit = 'L/L')
       OR (p.name IN ('Neutrophils','Lymphocytes','Monocytes','Eosinophils','Basophils') AND p.unit IS NULL));

UPDATE lab_test_parameters p JOIN lab_tests t ON t.lab_test_id = p.lab_test_id AND t.code = 'CBC'
SET p.group_label = NULL,
    p.unit = CASE p.name
        WHEN 'Hemoglobin' THEN 'g/L'
        WHEN 'Hematocrit' THEN '%'
        WHEN 'RBC count' THEN 'x10^12/L'
        WHEN 'WBC count' THEN 'x10^9/L'
        WHEN 'Platelet count' THEN 'x10^9/L'
        ELSE '%' END,
    p.decimals = CASE p.name
        WHEN 'Hemoglobin' THEN 0 WHEN 'Hematocrit' THEN 1 WHEN 'RBC count' THEN 2
        WHEN 'WBC count' THEN 1 WHEN 'Platelet count' THEN 0 ELSE 0 END,
    p.sort_order = CASE p.name
        WHEN 'Hemoglobin' THEN 10 WHEN 'Hematocrit' THEN 20 WHEN 'RBC count' THEN 30
        WHEN 'WBC count' THEN 40 WHEN 'Neutrophils' THEN 50 WHEN 'Lymphocytes' THEN 60
        WHEN 'Monocytes' THEN 70 WHEN 'Eosinophils' THEN 80 WHEN 'Basophils' THEN 90
        WHEN 'Platelet count' THEN 100 ELSE p.sort_order END,
    -- renamed last: the CASEs above read the old names
    p.name = CASE p.name WHEN 'RBC count' THEN 'Red cell count' WHEN 'WBC count' THEN 'White cell count' ELSE p.name END
WHERE @done = 0
  AND p.name IN ('Hemoglobin','Hematocrit','RBC count','WBC count','Neutrophils','Lymphocytes','Monocytes','Eosinophils','Basophils','Platelet count');

INSERT INTO lab_test_parameters (lab_test_id, group_label, name, unit, input_type, decimals, is_required, sort_order, is_active)
SELECT t.lab_test_id, 'Others', v.name, v.unit, 'number', v.decs, 1, v.so, 1
FROM lab_tests t
JOIN (SELECT 'MCV' name, 'fL' unit, 1 decs, 110 so
      UNION ALL SELECT 'MCH', 'pg', 1, 120
      UNION ALL SELECT 'MCHC', 'g/L', 0, 130) v
WHERE t.code = 'CBC' AND @done = 0
  AND NOT EXISTS (SELECT 1 FROM lab_test_parameters x WHERE x.lab_test_id = t.lab_test_id AND x.name = v.name);

-- Female adult (12 years and over) ranges from OMCDH's CBC sheet.
-- Existing female rows: changed. 'any' adult rows (WBC, differential) stay
-- for males; a female row is added beside them.
UPDATE lab_reference_ranges r
JOIN lab_test_parameters p ON p.parameter_id = r.parameter_id
JOIN lab_tests t ON t.lab_test_id = p.lab_test_id AND t.code = 'CBC'
SET r.low  = CASE p.name WHEN 'Hemoglobin' THEN 120 WHEN 'Hematocrit' THEN 35 WHEN 'Red cell count' THEN 4.5 END,
    r.high = CASE p.name WHEN 'Hemoglobin' THEN 153 WHEN 'Hematocrit' THEN 47 WHEN 'Red cell count' THEN 5.1 END
WHERE @done = 0 AND r.sex = 'female' AND r.age_from = 12 AND r.age_from_unit = 'year' AND r.age_to IS NULL
  AND p.name IN ('Hemoglobin','Hematocrit','Red cell count');

INSERT INTO lab_reference_ranges (parameter_id, sex, age_from, age_from_unit, age_to, age_to_unit, low, high, critical_low, critical_high)
SELECT p.parameter_id, v.sex, 12, 'year', NULL, NULL, v.lo, v.hi, v.cl, v.ch
FROM lab_test_parameters p
JOIN lab_tests t ON t.lab_test_id = p.lab_test_id AND t.code = 'CBC'
JOIN (SELECT 'White cell count' name, 'female' sex, 4.4 lo, 11.0 hi, 2 cl, 30 ch
      UNION ALL SELECT 'Neutrophils', 'female', 55, 70, NULL, NULL
      UNION ALL SELECT 'Lymphocytes', 'female', 25, 40, NULL, NULL
      UNION ALL SELECT 'Monocytes',   'female', 10, 30, NULL, NULL
      UNION ALL SELECT 'Eosinophils', 'female', 0, 4, NULL, NULL
      UNION ALL SELECT 'Basophils',   'female', 0, 1, NULL, NULL
      -- MCV / MCH / MCHC are new: one adult range for both sexes, none for children yet
      UNION ALL SELECT 'MCV',  'any', 80, 100, NULL, NULL
      UNION ALL SELECT 'MCH',  'any', 28, 32, NULL, NULL
      UNION ALL SELECT 'MCHC', 'any', 310, 350, NULL, NULL) v ON v.name = p.name
WHERE @done = 0
  AND NOT EXISTS (SELECT 1 FROM lab_reference_ranges x WHERE x.parameter_id = p.parameter_id AND x.sex = v.sex AND x.age_from = 12 AND x.age_from_unit = 'year');

-- ------------------------------------------------------------ Urinalysis
UPDATE lab_test_parameters p JOIN lab_tests t ON t.lab_test_id = p.lab_test_id AND t.code = 'UA'
SET p.is_active = 0
WHERE @done = 0 AND p.name IN ('Blood','Casts','Crystals');

UPDATE lab_test_parameters p JOIN lab_tests t ON t.lab_test_id = p.lab_test_id AND t.code = 'UA'
SET p.group_label = CASE WHEN p.name IN ('Color','Transparency') THEN 'Macroscopic analysis'
                         WHEN p.name IN ('pH','Specific gravity','Protein','Glucose','Ketone','Nitrite') THEN 'Chemical analysis'
                         ELSE 'Microscopic analysis' END,
    p.choices = CASE p.name
        WHEN 'Color' THEN 'COLORLESS|LIGHT YELLOW|YELLOW|DARK YELLOW|AMBER|ORANGE|RED|BROWN'
        WHEN 'Transparency' THEN 'CLEAR|SLIGHTLY HAZY|HAZY|SLIGHTLY TURBID|TURBID'
        WHEN 'Protein' THEN 'NEGATIVE|TRACE|+|++|+++|++++'
        WHEN 'Glucose' THEN 'NEGATIVE|TRACE|+|++|+++|++++'
        WHEN 'Ketone' THEN 'NEGATIVE|TRACE|+|++|+++|++++'
        WHEN 'Nitrite' THEN 'NEGATIVE|POSITIVE'
        WHEN 'Epithelial cells' THEN 'NONE|RARE|FEW|MODERATE|MANY'
        WHEN 'Bacteria' THEN 'NONE|FEW|MODERATE|MANY'
        ELSE p.choices END,
    p.normal_choices = CASE p.name
        WHEN 'Color' THEN 'LIGHT YELLOW|YELLOW|DARK YELLOW'
        WHEN 'Transparency' THEN 'CLEAR|SLIGHTLY HAZY'
        WHEN 'Protein' THEN 'NEGATIVE|TRACE'
        WHEN 'Glucose' THEN 'NEGATIVE'
        WHEN 'Ketone' THEN 'NEGATIVE'
        WHEN 'Nitrite' THEN 'NEGATIVE'
        WHEN 'Epithelial cells' THEN 'NONE|RARE|FEW'
        WHEN 'Bacteria' THEN 'NONE|FEW'
        ELSE p.normal_choices END,
    p.normal_text = CASE p.name
        WHEN 'Color' THEN 'YELLOW' WHEN 'Transparency' THEN 'CLEAR'
        WHEN 'Protein' THEN 'NEGATIVE' WHEN 'Glucose' THEN 'NEGATIVE' WHEN 'Ketone' THEN 'NEGATIVE' WHEN 'Nitrite' THEN 'NEGATIVE'
        WHEN 'Epithelial cells' THEN 'NONE – FEW' WHEN 'Bacteria' THEN 'NONE – FEW'
        ELSE p.normal_text END,
    p.unit = CASE p.name
        WHEN 'Pus cells (WBC)' THEN '/HPF' WHEN 'RBC' THEN '/HPF'
        WHEN 'Epithelial cells' THEN '/LPF' WHEN 'Bacteria' THEN '/HPF'
        ELSE p.unit END,
    p.is_required = 1,
    p.sort_order = CASE p.name
        WHEN 'Color' THEN 10 WHEN 'Transparency' THEN 20 WHEN 'pH' THEN 30 WHEN 'Specific gravity' THEN 40
        WHEN 'Protein' THEN 50 WHEN 'Glucose' THEN 60 WHEN 'Ketone' THEN 80 WHEN 'Nitrite' THEN 100
        WHEN 'Pus cells (WBC)' THEN 110 WHEN 'RBC' THEN 120 WHEN 'Epithelial cells' THEN 130 WHEN 'Bacteria' THEN 150
        ELSE p.sort_order END,
    p.name = CASE p.name
        WHEN 'Specific gravity' THEN 'Sp. Gravity' WHEN 'Ketone' THEN 'Ketones'
        WHEN 'Pus cells (WBC)' THEN 'Pus cells' WHEN 'RBC' THEN 'Red cells'
        ELSE p.name END
WHERE @done = 0
  AND p.name IN ('Color','Transparency','pH','Specific gravity','Protein','Glucose','Ketone','Nitrite','Pus cells (WBC)','RBC','Epithelial cells','Bacteria');

INSERT INTO lab_test_parameters (lab_test_id, group_label, name, unit, input_type, choices, normal_choices, normal_text, is_required, sort_order, is_active)
SELECT t.lab_test_id, v.grp, v.name, v.unit, v.it, v.ch, v.nc, v.nt, v.req, v.so, 1
FROM lab_tests t
JOIN (SELECT 'Chemical analysis' grp, 'Urobilinogen' name, NULL unit, 'choice' it, 'NORMAL|+|++|+++|++++' ch, 'NORMAL' nc, 'NORMAL' nt, 1 req, 70 so
      UNION ALL SELECT 'Chemical analysis', 'Bilirubin', NULL, 'choice', 'NEGATIVE|+|++|+++', 'NEGATIVE', 'NEGATIVE', 1, 90
      UNION ALL SELECT 'Microscopic analysis', 'Amorphous urates', '/LPF', 'choice', 'NONE|FEW|MODERATE|MANY', 'NONE|FEW', 'NONE – FEW', 1, 140
      UNION ALL SELECT 'Microscopic analysis', 'Mucus threads', '/HPF', 'choice', 'NONE|FEW|MODERATE|MANY', 'NONE|FEW', 'NONE – FEW', 1, 160
      UNION ALL SELECT 'Microscopic analysis', 'Others', NULL, 'text', NULL, NULL, NULL, 0, 170) v
WHERE t.code = 'UA' AND @done = 0
  AND NOT EXISTS (SELECT 1 FROM lab_test_parameters x WHERE x.lab_test_id = t.lab_test_id AND x.name = v.name);

-- ------------------------------------------------------------ Fecalysis
UPDATE lab_test_parameters p JOIN lab_tests t ON t.lab_test_id = p.lab_test_id AND t.code = 'FA'
SET p.is_active = 0
WHERE @done = 0 AND p.name IN ('Parasites / ova','Parasite seen');

UPDATE lab_test_parameters p JOIN lab_tests t ON t.lab_test_id = p.lab_test_id AND t.code = 'FA'
SET p.group_label = CASE WHEN p.name IN ('Color','Consistency') THEN 'Macroscopic' ELSE 'Microscopic' END,
    p.choices = CASE p.name
        WHEN 'Color' THEN 'BROWN|LIGHT BROWN|DARK BROWN|YELLOW|GREEN|BLACK|RED'
        WHEN 'Consistency' THEN 'FORMED|SEMI-FORMED|SOFT|SOFT WITH MUCUS|MUSHY|MUSHY WITH MUCUS|WATERY|WATERY WITH MUCUS'
        WHEN 'Fat globules' THEN 'NONE|FEW|MODERATE|MANY'
        ELSE p.choices END,
    p.normal_choices = CASE p.name
        WHEN 'Color' THEN 'BROWN|LIGHT BROWN|DARK BROWN|YELLOW'
        WHEN 'Consistency' THEN 'FORMED|SEMI-FORMED|SOFT'
        WHEN 'Fat globules' THEN 'NONE|FEW'
        ELSE p.normal_choices END,
    p.normal_text = CASE p.name
        WHEN 'Color' THEN 'BROWN' WHEN 'Consistency' THEN 'FORMED' WHEN 'Fat globules' THEN 'NONE'
        ELSE p.normal_text END,
    p.unit = CASE p.name WHEN 'Fat globules' THEN '/LPF' ELSE '/HPF' END,
    p.is_required = 1,
    p.sort_order = CASE p.name
        WHEN 'Color' THEN 10 WHEN 'Consistency' THEN 20 WHEN 'RBC' THEN 30 WHEN 'Pus cells (WBC)' THEN 40 WHEN 'Fat globules' THEN 50
        ELSE p.sort_order END,
    p.name = CASE p.name WHEN 'Pus cells (WBC)' THEN 'WBC' ELSE p.name END
WHERE @done = 0
  AND p.name IN ('Color','Consistency','RBC','Pus cells (WBC)','Fat globules');

-- Color / Consistency have no unit
UPDATE lab_test_parameters p JOIN lab_tests t ON t.lab_test_id = p.lab_test_id AND t.code = 'FA'
SET p.unit = NULL
WHERE @done = 0 AND p.name IN ('Color','Consistency');

INSERT INTO lab_test_parameters (lab_test_id, group_label, name, unit, input_type, choices, normal_choices, normal_text, is_required, sort_order, is_active)
SELECT t.lab_test_id, v.grp, v.name, v.unit, v.it, v.ch, v.nc, v.nt, v.req, v.so, 1
FROM lab_tests t
JOIN (SELECT 'Microscopic' grp, 'Muscle fibers' name, '/LPF' unit, 'choice' it, 'NONE|FEW|MODERATE|MANY' ch, 'NONE|FEW' nc, 'NONE' nt, 1 req, 60 so
      UNION ALL SELECT 'Result', 'Result', NULL, 'longtext', NULL, NULL, NULL, 1, 70) v
WHERE t.code = 'FA' AND @done = 0
  AND NOT EXISTS (SELECT 1 FROM lab_test_parameters x WHERE x.lab_test_id = t.lab_test_id AND x.name = v.name);

-- ------------------------------------------------------------ HbA1c
UPDATE lab_test_parameters p JOIN lab_tests t ON t.lab_test_id = p.lab_test_id AND t.code = 'A1C'
SET p.name = 'Glycosylated Hemoglobin', p.unit = '%', p.decimals = 1
WHERE @done = 0 AND p.name = 'HbA1c';

-- OMCDH's range 4.5 - 6.5 % for women 12 and over; the existing 'any'
-- row (4.0 - 5.6) stays for men and children - see the note in the plan.
INSERT INTO lab_reference_ranges (parameter_id, sex, age_from, age_from_unit, low, high)
SELECT p.parameter_id, 'female', 12, 'year', 4.5, 6.5
FROM lab_test_parameters p JOIN lab_tests t ON t.lab_test_id = p.lab_test_id AND t.code = 'A1C'
WHERE @done = 0 AND p.name = 'Glycosylated Hemoglobin'
  AND NOT EXISTS (SELECT 1 FROM lab_reference_ranges x WHERE x.parameter_id = p.parameter_id AND x.sex = 'female');

-- ------------------------------------------------------------ Troponin I
UPDATE lab_test_parameters p JOIN lab_tests t ON t.lab_test_id = p.lab_test_id AND t.code = 'HSTROP'
SET p.name = 'Troponin - I', p.unit = 'ng/mL', p.decimals = 3
WHERE @done = 0 AND p.name = 'HS Troponin I';

-- No range existed: OMCDH's 0 - 0.03 ng/mL for adults (both sexes).
INSERT INTO lab_reference_ranges (parameter_id, sex, age_from, age_from_unit, low, high)
SELECT p.parameter_id, 'any', 12, 'year', 0, 0.03
FROM lab_test_parameters p JOIN lab_tests t ON t.lab_test_id = p.lab_test_id AND t.code = 'HSTROP'
WHERE @done = 0 AND p.name = 'Troponin - I'
  AND NOT EXISTS (SELECT 1 FROM lab_reference_ranges x WHERE x.parameter_id = p.parameter_id);

-- ------------------------------------------------------------ Syphilis, HBsAg
UPDATE lab_test_parameters p JOIN lab_tests t ON t.lab_test_id = p.lab_test_id AND t.code IN ('SYPH','HBSAG')
SET p.choices = 'REACTIVE|NON-REACTIVE', p.normal_choices = 'NON-REACTIVE', p.normal_text = 'NON-REACTIVE'
WHERE @done = 0 AND p.input_type = 'choice' AND p.name IN ('Syphilis','HBsAg');

INSERT IGNORE INTO schema_migrations (migration_name, applied_at) VALUES ('lab_result_forms_omcdh_2026-12-08.sql', NOW());

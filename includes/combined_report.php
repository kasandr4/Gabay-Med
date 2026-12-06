<?php
// includes/combined_report.php
// The combined Reports page (admin/reports-combined.php) and its print sheet
// (admin/reports-combined-print.php), 2026-12-06. Approved design:
// docs/reports-draft.html.
//
// Two tabs, each one filter bar over one table:
//   Records   - one row per appointment (visit) AND per confinement in the
//               period, mixed, newest first: patient, age on that date,
//               barangay, doctor, symptoms, diagnoses, medicines + lab tests,
//               status (see RECORDS ROWS below).
//   Inventory - one row per medicine: received / issued in the period, stock
//               left today, nearest expiry, funding sources, stock status.
//
// Everything here is shared by the page and the print sheet, so the printed
// table is exactly the one on screen (all rows instead of one page).
// Filter state lives in the URL (GET); every value is checked against its
// option list or range before it reaches SQL, and every query is a prepared
// statement.
//
// DOCTOR SCOPE: cr_records_*() take ['doctor_id' => N] to limit the rows to
// that doctor's own appointments (for a doctor-portal copy of this page). The
// admin page passes nothing and sees every visit.

require_once __DIR__ . '/admin_list.php';   // al_like_escape(), al_exec(), al_truncate()
require_once __DIR__ . '/age_groups.php';

const CR_PER_PAGE = 25;
const CR_PRINT_MAX = 5000;
const CR_MAX_WORDS = 6;
const CR_MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

const CR_SEARCH_IN = [
    'all'  => 'Anything',
    'name' => 'Patient name',
    'sym'  => 'Symptom',
    'dx'   => 'Diagnosis',
    'med'  => 'Medicine',
    'lab'  => 'Lab test',
];
const CR_STATUS_LABELS = [
    'pending'   => 'Pending',
    'confirmed' => 'Confirmed',
    'completed' => 'Completed',
    'no_show'   => 'No-Show',
    'cancelled' => 'Cancelled',
];
const CR_STATUS_TONES = ['pending' => 'gray', 'confirmed' => 'blue', 'completed' => 'green', 'no_show' => 'amber', 'cancelled' => 'red'];
const CR_CLASS_LABELS = ['regular' => 'Regular', 'senior' => 'Senior Citizen', 'pwd' => 'PWD', 'ip' => 'Indigenous People'];
const CR_SEX_LABELS = ['female' => 'Female', 'male' => 'Male'];
// Patient history: has / has never been confined (whole history, any date).
const CR_CONF_LABELS = ['y' => 'Was confined', 'n' => 'Outpatient only'];
// "Show": which kind of row (2026-12-06, confinement rows).
const CR_KIND_LABELS = ['visit' => 'Visits only', 'confinement' => 'Confinements only'];
// Visit status filter extras that apply to confinement rows only.
const CR_CONF_STATUS_LABELS = ['confined' => 'Confined', 'discharged' => 'Discharged'];
const CR_DISCHARGE_LABELS = ['recovered' => 'Recovered', 'transferred' => 'Transferred', 'dama' => 'Discharged against advice', 'deceased' => 'Deceased'];
const CR_DISCHARGE_TONES = ['recovered' => 'green', 'transferred' => 'teal', 'dama' => 'amber', 'deceased' => 'gray'];
// Funding = where a batch came from. Count adjustments are corrections, not
// funding: they're left out of Received and of the funding filter.
const CR_FUND_LABELS = ['maip' => 'MAIP', 'philhealth' => 'PhilHealth', 'pho' => 'PHO', 'purchase_order' => 'Purchase order', 'donated' => 'Donated'];
const CR_STOCK_LABELS = ['ok' => 'In stock', 'low' => 'Low stock', 'out' => 'Out of stock'];
const CR_STOCK_TONES = ['ok' => 'green', 'low' => 'amber', 'out' => 'red'];
const CR_EXP_LABELS = ['90' => 'Expiring within 90 days', 'x' => 'Has expired batches'];

// ============================================================
// Period
// ============================================================

/** Year options for the pickers: this year back 10 years (+ a picked year outside that). */
function cr_years(array ...$picked): array
{
    $now = (int) date('Y');
    $years = range($now, $now - 10);
    foreach ($picked as $p) {
        foreach ($p as $y) {
            if (!in_array($y, $years, true)) $years[] = $y;
        }
    }
    rsort($years);
    return $years;
}

/**
 * Reads the period from GET.
 *   period = year | month | mrange | yrange | all  (default: this year)
 *   y1, m1, y2, m2 = the pickers (month 1-12)
 * A range picked backwards is swapped. Returns
 *   [mode, start 'Y-m-d'|null, end 'Y-m-d'|null (inclusive), title (after "as of"),
 *    y1, m1, y2, m2 (what the pickers show), params (for links), error|null]
 */
function cr_period(array $get): array
{
    $nowY = (int) date('Y');
    $nowM = (int) date('n');
    $mode = (string) ($get['period'] ?? 'year');
    if (!in_array($mode, ['year', 'month', 'mrange', 'yrange', 'all'], true)) $mode = 'year';

    $year = function ($v, int $def): int {
        return (is_string($v) || is_int($v)) && preg_match('/^\d{4}$/', (string) $v) && (int) $v >= 1990 && (int) $v <= 2100 ? (int) $v : $def;
    };
    $month = function ($v, int $def): int {
        return (is_string($v) || is_int($v)) && preg_match('/^\d{1,2}$/', (string) $v) && (int) $v >= 1 && (int) $v <= 12 ? (int) $v : $def;
    };
    $y1 = $year($get['y1'] ?? null, $nowY);
    $m1 = $month($get['m1'] ?? null, $mode === 'month' ? $nowM : 1);
    $y2 = $year($get['y2'] ?? null, $nowY);
    $m2 = $month($get['m2'] ?? null, 12);
    $name = fn(int $m) => CR_MONTHS[$m - 1];
    $last = fn(int $y, int $m) => (new DateTime(sprintf('%04d-%02d-01', $y, $m)))->format('Y-m-t');

    $out = ['mode' => $mode, 'start' => null, 'end' => null, 'title' => '', 'y1' => $y1, 'm1' => $m1, 'y2' => $y2, 'm2' => $m2, 'error' => null];
    switch ($mode) {
        case 'year':
            $out['start'] = "$y1-01-01";
            $out['end'] = "$y1-12-31";
            $out['title'] = (string) $y1;
            break;
        case 'month':
            $out['start'] = sprintf('%04d-%02d-01', $y1, $m1);
            $out['end'] = $last($y1, $m1);
            $out['title'] = $name($m1) . ' ' . $y1;
            break;
        case 'mrange':
            if ($y1 * 12 + $m1 > $y2 * 12 + $m2) {
                [$y1, $m1, $y2, $m2] = [$y2, $m2, $y1, $m1];
            }
            if (($y2 * 12 + $m2) - ($y1 * 12 + $m1) + 1 > AL_MAX_MONTH_SPAN) {
                $y2 = $y1 + intdiv($m1 - 1 + AL_MAX_MONTH_SPAN - 1, 12);
                $m2 = ($m1 - 1 + AL_MAX_MONTH_SPAN - 1) % 12 + 1;
                $out['error'] = 'A month range can cover at most ' . AL_MAX_MONTH_SPAN . ' months - showing the first ' . AL_MAX_MONTH_SPAN . '.';
            }
            $out['start'] = sprintf('%04d-%02d-01', $y1, $m1);
            $out['end'] = $last($y2, $m2);
            if ($y1 === $y2 && $m1 === $m2) {
                $out['title'] = $name($m1) . ' ' . $y1;                                   // September 2026
            } elseif ($y1 === $y2) {
                $out['title'] = $name($m1) . " \u{2013} " . $name($m2) . ' ' . $y1;      // January – February 2026
            } else {
                $out['title'] = $name($m1) . ' ' . $y1 . " \u{2013} " . $name($m2) . ' ' . $y2; // November 2025 – February 2026
            }
            break;
        case 'yrange':
            if ($y1 > $y2) [$y1, $y2] = [$y2, $y1];
            if ($y2 - $y1 + 1 > AL_MAX_YEAR_SPAN) {
                $y2 = $y1 + AL_MAX_YEAR_SPAN - 1;
                $out['error'] = 'A year range can cover at most ' . AL_MAX_YEAR_SPAN . ' years - showing the first ' . AL_MAX_YEAR_SPAN . '.';
            }
            $out['start'] = "$y1-01-01";
            $out['end'] = "$y2-12-31";
            $out['title'] = $y1 === $y2 ? (string) $y1 : $y1 . " \u{2013} " . $y2;      // 2024 – 2026
            break;
        default: // all
            $out['title'] = date('F j, Y');                                               // December 6, 2026
    }
    [$out['y1'], $out['m1'], $out['y2'], $out['m2']] = [$y1, $m1, $y2, $m2];
    $out['params'] = ['period' => $mode];
    if ($mode === 'year') $out['params'] += ['y1' => $y1];
    if ($mode === 'month') $out['params'] += ['m1' => $m1, 'y1' => $y1];
    if ($mode === 'mrange') $out['params'] += ['m1' => $m1, 'y1' => $y1, 'm2' => $m2, 'y2' => $y2];
    if ($mode === 'yrange') $out['params'] += ['y1' => $y1, 'y2' => $y2];
    return $out;
}

/** [sql, types, params] limiting $column (a DATETIME/DATE column) to the period, or null for all dates. */
function cr_period_where(array $period, string $column): ?array
{
    if ($period['start'] === null) return null;
    $endExclusive = (new DateTime($period['end']))->modify('+1 day')->format('Y-m-d');
    return ["$column >= ? AND $column < ?", 'ss', [$period['start'], $endExclusive]];
}

// ============================================================
// Search helpers
// ============================================================

/**
 * The search split into words (max CR_MAX_WORDS), lower-cased. One-letter
 * words ("i have fever") are dropped when there are longer ones - they match
 * almost everything and would highlight every letter.
 */
function cr_words(string $q): array
{
    $words = array_values(array_unique(preg_split('/\s+/u', mb_strtolower(trim($q)), -1, PREG_SPLIT_NO_EMPTY) ?: []));
    $long = array_values(array_filter($words, fn($w) => mb_strlen($w) > 1));
    return array_slice($long ?: $words, 0, CR_MAX_WORDS);
}

/**
 * $text escaped for HTML, with every search word wrapped in <mark>.
 * Matching runs on the plain text; only the pieces are escaped, so a word
 * like "amp" can never break an entity.
 */
function cr_mark(?string $text, array $words): string
{
    $text = (string) $text;
    if ($text === '' || !$words) return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    $alts = array_map(fn($w) => preg_quote($w, '/'), $words);
    usort($alts, fn($a, $b) => strlen($b) <=> strlen($a)); // longest first
    $parts = preg_split('/(' . implode('|', $alts) . ')/iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    $h = '';
    foreach ($parts as $i => $p) {
        $e = htmlspecialchars($p, ENT_QUOTES, 'UTF-8');
        $h .= ($i % 2 === 1) ? '<mark>' . $e . '</mark>' : $e;
    }
    return $h;
}

/** Whole numbers only, within min..max, else null. */
function cr_int($v, int $min, int $max): ?int
{
    $v = trim((string) ($v ?? ''));
    return ctype_digit($v) && (int) $v >= $min && (int) $v <= $max ? (int) $v : null;
}

/** Collects WHERE pieces: [[sql, types, params], ...] -> [sql, types, params]. */
function cr_join_where(array $pieces): array
{
    $sql = [];
    $types = '';
    $params = [];
    foreach ($pieces as [$s, $t, $p]) {
        $sql[] = '(' . $s . ')';
        $types .= $t;
        array_push($params, ...$p);
    }
    return [$sql ? 'WHERE ' . implode(' AND ', $sql) : '', $types, $params];
}

/** A prepared query (al_exec) that may have no parameters. */
function cr_query(mysqli $conn, string $sql, string $types = '', array $params = []): mysqli_result
{
    return al_exec($conn, $sql, $types, $params);
}

// ============================================================
// Records tab
// ============================================================

/** Option lists for the Records filters (from the database). */
function cr_records_options(mysqli $conn, array $scope = []): array
{
    $depts = [];
    foreach (cr_query($conn, "SELECT department_id, department_name FROM departments ORDER BY department_name")->fetch_all(MYSQLI_ASSOC) as $r) {
        $depts[(string) $r['department_id']] = $r['department_name'];
    }
    $docs = [];
    $docSql = "SELECT user_id, CONCAT('Dr. ', TRIM(CONCAT_WS(' ', first_name, last_name))) AS n FROM users WHERE role = 'doctor'";
    $docTypes = '';
    $docParams = [];
    if (!empty($scope['doctor_id'])) {
        $docSql .= ' AND user_id = ?';
        $docTypes = 'i';
        $docParams = [(int) $scope['doctor_id']];
    }
    foreach (cr_query($conn, $docSql . ' ORDER BY last_name, first_name', $docTypes, $docParams)->fetch_all(MYSQLI_ASSOC) as $r) {
        $docs[(string) $r['user_id']] = $r['n'];
    }
    // Barangays of patients who have a visit or a confinement.
    $brgys = [];
    foreach (cr_query($conn, "SELECT DISTINCT p.address_barangay AS b FROM users p
                              WHERE p.address_barangay IS NOT NULL AND p.address_barangay <> ''
                                AND (EXISTS (SELECT 1 FROM appointments a WHERE a.patient_id = p.user_id)
                                     OR EXISTS (SELECT 1 FROM confinements cf WHERE cf.patient_id = p.user_id))
                              ORDER BY b")->fetch_all(MYSQLI_ASSOC) as $r) {
        $brgys[$r['b']] = $r['b'];
    }
    return [
        'dept' => $depts,
        'doc'  => $docs,
        'sex'  => CR_SEX_LABELS,
        'cls'  => CR_CLASS_LABELS,
        'brgy' => $brgys,
        'kind' => CR_KIND_LABELS,
        'st'   => CR_STATUS_LABELS + CR_CONF_STATUS_LABELS,   // visit statuses, then Confined / Discharged
        'conf' => CR_CONF_LABELS,
    ];
}

/** Normalized Records state from GET (unknown values dropped). */
function cr_records_state(mysqli $conn, array $get, array $scope = []): array
{
    $opts = cr_records_options($conn, $scope);
    $f = [];
    foreach (['dept', 'doc', 'sex', 'cls', 'brgy', 'kind', 'st', 'conf'] as $k) {
        $v = trim((string) ($get[$k] ?? ''));
        if ($v !== '' && array_key_exists($v, $opts[$k])) $f[$k] = $v;
    }
    $af = cr_int($get['af'] ?? '', 0, 120);
    $at = cr_int($get['at'] ?? '', 0, 120);
    if ($af !== null && $at !== null && $af > $at) [$af, $at] = [$at, $af];
    $q = al_truncate(trim((string) ($get['q'] ?? '')));
    $in = (string) ($get['in'] ?? 'all');
    if (!isset(CR_SEARCH_IN[$in])) $in = 'all';
    return [
        'q' => $q,
        'words' => cr_words($q),
        'in' => $in,
        'f' => $f,
        'af' => $af,
        'at' => $at,
        'period' => cr_period($get),
        'page' => max(1, (int) ($get['page'] ?? 1)),
        'opts' => $opts,
        'scope' => $scope,
    ];
}

/** GET params that reproduce a Records state (for links, paging, print). */
function cr_records_params(array $s, bool $withPage = false): array
{
    $p = ['tab' => 'records'] + $s['period']['params'];
    if ($s['q'] !== '') $p['q'] = $s['q'];
    if ($s['q'] !== '' && $s['in'] !== 'all') $p['in'] = $s['in'];
    foreach ($s['f'] as $k => $v) $p[$k] = $v;
    if ($s['af'] !== null) $p['af'] = $s['af'];
    if ($s['at'] !== null) $p['at'] = $s['at'];
    if ($withPage && $s['page'] > 1) $p['page'] = $s['page'];
    return $p;
}

/*
 * RECORDS ROWS (2026-12-06, confinements added): the table mixes two kinds of
 * row, built as ONE "SELECT ... UNION ALL SELECT ..." with the same columns:
 *   visit        - an appointment (date = slot_start; department = the
 *                  appointment's; medicines + lab tests of its consultation)
 *   confinement  - a confinement whose date_confined is in the period
 *                  (doctor = attending doctor, department = that doctor's;
 *                  diagnosis = final_diagnosis - confinements have no coded
 *                  diagnosis link; medicines = confinement_discharge_medications;
 *                  lab tests = lab_orders.confinement_id)
 * Each part gets its own WHERE (the same filters, mapped to its columns).
 * A part a filter rules out entirely (Show: Visits only, a visit status, the
 * Symptom search) is simply left out of the UNION.
 */

/** Column names each row kind uses for the shared filters. */
function cr_part_columns(string $kind): array
{
    return $kind === 'visit'
        ? ['date' => 'a.slot_start', 'age_on' => 'DATE(a.slot_start)', 'dept' => 'a.department_id', 'doc' => 'a.doctor_id', 'patient' => 'a.patient_id']
        : ['date' => 'cf.date_confined', 'age_on' => 'cf.date_confined', 'dept' => 'dd.department_id', 'doc' => 'cf.attending_doctor_id', 'patient' => 'cf.patient_id'];
}

/** Search fields per row kind ([sql with one ? each]). Symptoms exist only on visits. */
function cr_part_search_fields(string $kind): array
{
    $name = "CONCAT_WS(' ', p.first_name, p.middle_name, p.last_name) LIKE ?";
    if ($kind === 'visit') {
        return [
            'name' => $name,
            'sym'  => "a.symptom_description LIKE ?",
            'dx'   => "EXISTS (SELECT 1 FROM consultations cx JOIN consultation_diagnoses cd ON cd.consultation_id = cx.consultation_id
                               LEFT JOIN diagnoses dg ON dg.diagnosis_id = cd.diagnosis_id
                               WHERE cx.appointment_id = a.appointment_id
                                 AND CONCAT_WS(' ', cd.name, cd.icd10, dg.name, dg.icd10, dg.search_terms) LIKE ?)",
            'med'  => "EXISTS (SELECT 1 FROM consultations cx JOIN prescriptions pr ON pr.consultation_id = cx.consultation_id
                               WHERE cx.appointment_id = a.appointment_id AND pr.medicine_name LIKE ?)",
            'lab'  => "EXISTS (SELECT 1 FROM consultations cx JOIN lab_orders lo ON lo.consultation_id = cx.consultation_id
                               WHERE cx.appointment_id = a.appointment_id AND lo.test_name LIKE ?)",
        ];
    }
    return [
        'name' => $name,
        'dx'   => "cf.final_diagnosis LIKE ?",
        'med'  => "EXISTS (SELECT 1 FROM confinement_discharge_medications cdm
                           WHERE cdm.confinement_id = cf.confinement_id AND cdm.medicine_name LIKE ?)",
        'lab'  => "EXISTS (SELECT 1 FROM lab_orders lo WHERE lo.confinement_id = cf.confinement_id AND lo.test_name LIKE ?)",
    ];
}

/** One part of the UNION: [select sql, types, params], or null when the filters rule it out. */
function cr_records_part(array $s, string $kind): ?array
{
    $f = $s['f'];
    if (isset($f['kind']) && $f['kind'] !== $kind) return null;
    if (isset($f['st'])) {
        $stIsVisit = isset(CR_STATUS_LABELS[$f['st']]);
        if ($stIsVisit !== ($kind === 'visit')) return null;   // visit statuses -> visits only; Confined/Discharged -> confinements only
    }
    $fields = cr_part_search_fields($kind);
    $use = $s['in'] === 'all' ? array_keys($fields) : [$s['in']];
    $use = array_values(array_filter($use, fn($k) => isset($fields[$k])));
    if ($s['words'] && !$use) return null;                       // e.g. Symptom search: no confinement rows

    $c = cr_part_columns($kind);
    $w = [];
    if (!empty($s['scope']['doctor_id'])) $w[] = [$c['doc'] . ' = ?', 'i', [(int) $s['scope']['doctor_id']]];
    if ($pw = cr_period_where($s['period'], $c['date'])) $w[] = $pw;
    if (isset($f['dept'])) $w[] = [$c['dept'] . ' = ?', 'i', [(int) $f['dept']]];
    if (isset($f['doc'])) $w[] = [$c['doc'] . ' = ?', 'i', [(int) $f['doc']]];
    if (isset($f['sex'])) $w[] = ['p.sex = ?', 's', [$f['sex']]];
    if (isset($f['cls'])) $w[] = ['p.priority_type = ?', 's', [$f['cls']]];
    if (isset($f['brgy'])) $w[] = ['p.address_barangay = ?', 's', [$f['brgy']]];
    if (isset($f['st'])) {
        if ($kind === 'visit') {
            $w[] = ['a.status = ?', 's', [$f['st']]];
        } else {
            $w[] = [$f['st'] === 'confined' ? 'cf.discharge_date IS NULL' : 'cf.discharge_date IS NOT NULL', '', []];
        }
    }
    // Patient history (unchanged meaning): has / has never been confined.
    if (isset($f['conf'])) {
        $w[] = [($f['conf'] === 'y' ? '' : 'NOT ') . 'EXISTS (SELECT 1 FROM confinements cfx WHERE cfx.patient_id = p.user_id)', '', []];
    }
    $age = 'TIMESTAMPDIFF(YEAR, p.birthdate, ' . $c['age_on'] . ')';   // age on the visit / confinement date
    if ($s['af'] !== null) $w[] = ["p.birthdate IS NOT NULL AND $age >= ?", 'i', [$s['af']]];
    if ($s['at'] !== null) $w[] = ["p.birthdate IS NOT NULL AND $age <= ?", 'i', [$s['at']]];
    foreach ($s['words'] as $word) {
        $like = '%' . al_like_escape($word) . '%';
        $or = [];
        foreach ($use as $k) $or[] = $fields[$k];
        $w[] = [implode(' OR ', $or), str_repeat('s', count($use)), array_fill(0, count($use), $like)];
    }
    [$where, $types, $params] = cr_join_where($w);

    $patientCols = "TRIM(CONCAT_WS(' ', p.first_name, p.middle_name, p.last_name)) AS patient_name,
                    p.priority_type, p.sex, p.address_barangay, p.address AS address_text,
                    CASE WHEN p.birthdate IS NULL THEN NULL ELSE TIMESTAMPDIFF(YEAR, p.birthdate, {$c['age_on']}) END AS age";
    if ($kind === 'visit') {
        $sql = "SELECT 'visit' AS row_type, a.appointment_id AS row_id, a.patient_id, a.slot_start AS row_date,
                       CAST(a.status AS CHAR(20)) AS status, CAST(NULL AS CHAR(20)) AS discharge_status, CAST(NULL AS DATE) AS discharge_date,
                       a.symptom_description, CAST(NULL AS CHAR(1)) AS final_diagnosis,
                       $patientCols,
                       CASE WHEN d.user_id IS NULL THEN NULL ELSE CONCAT('Dr. ', TRIM(CONCAT_WS(' ', d.first_name, d.last_name))) END AS doctor_name,
                       dep.department_name,
                       EXISTS (SELECT 1 FROM confinements cfw WHERE cfw.patient_id = a.patient_id) AS was_confined
                FROM appointments a
                JOIN users p ON p.user_id = a.patient_id
                LEFT JOIN users d ON d.user_id = a.doctor_id
                LEFT JOIN departments dep ON dep.department_id = a.department_id
                $where";
    } else {
        $sql = "SELECT 'confinement' AS row_type, cf.confinement_id AS row_id, cf.patient_id, CAST(cf.date_confined AS DATETIME) AS row_date,
                       CASE WHEN cf.discharge_date IS NULL THEN 'confined' ELSE 'discharged' END AS status,
                       CAST(cf.discharge_status AS CHAR(20)) AS discharge_status, cf.discharge_date,
                       NULL AS symptom_description, cf.final_diagnosis,
                       $patientCols,
                       CASE WHEN dd.user_id IS NULL THEN NULL ELSE CONCAT('Dr. ', TRIM(CONCAT_WS(' ', dd.first_name, dd.last_name))) END AS doctor_name,
                       ddep.department_name,
                       1 AS was_confined
                FROM confinements cf
                JOIN users p ON p.user_id = cf.patient_id
                LEFT JOIN users dd ON dd.user_id = cf.attending_doctor_id
                LEFT JOIN departments ddep ON ddep.department_id = dd.department_id
                $where";
    }
    return [$sql, $types, $params];
}

/** The whole UNION ALL: [sql, types, params], or null when no row kind is left. */
function cr_records_union(array $s): ?array
{
    $parts = array_values(array_filter([cr_records_part($s, 'visit'), cr_records_part($s, 'confinement')]));
    if (!$parts) return null;
    $sql = implode("\nUNION ALL\n", array_map(fn($p) => '(' . $p[0] . ')', $parts));
    return [$sql, implode('', array_column($parts, 1)), array_merge(...array_column($parts, 2))];
}

/** ['visits' => int, 'confinements' => int, 'patients' => int] */
function cr_records_count(mysqli $conn, array $s): array
{
    $u = cr_records_union($s);
    if (!$u) return ['visits' => 0, 'confinements' => 0, 'patients' => 0];
    $r = cr_query($conn, "SELECT COALESCE(SUM(t.row_type = 'visit'), 0) AS v, COALESCE(SUM(t.row_type = 'confinement'), 0) AS c,
                                 COUNT(DISTINCT t.patient_id) AS p FROM ({$u[0]}) t", $u[1], $u[2])->fetch_assoc();
    return ['visits' => (int) $r['v'], 'confinements' => (int) $r['c'], 'patients' => (int) $r['p']];
}

/**
 * One page of rows (visits + confinements), newest first, each with its
 * diagnoses, medicines and lab tests ($limit null = every row up to
 * CR_PRINT_MAX, for printing).
 */
function cr_records_rows(mysqli $conn, array $s, ?int $limit = CR_PER_PAGE, int $offset = 0): array
{
    $u = cr_records_union($s);
    if (!$u) return [];
    $limit = $limit ?? CR_PRINT_MAX;
    $rows = cr_query($conn, "SELECT t.* FROM ({$u[0]}) t ORDER BY t.row_date DESC, t.row_type DESC, t.row_id DESC LIMIT ? OFFSET ?",
        $u[1] . 'ii', array_merge($u[2], [$limit, $offset]))->fetch_all(MYSQLI_ASSOC);
    if (!$rows) return [];

    $visitIds = $confIds = [];
    foreach ($rows as $r) {
        if ($r['row_type'] === 'visit') $visitIds[] = (int) $r['row_id'];
        else $confIds[] = (int) $r['row_id'];
    }
    $in = fn(array $ids) => [implode(',', array_fill(0, count($ids), '?')), str_repeat('i', count($ids))];
    $dx = $med = $lab = ['visit' => [], 'confinement' => []];

    if ($visitIds) {
        [$marks, $it] = $in($visitIds);
        foreach (cr_query($conn, "SELECT cx.appointment_id AS id, COALESCE(NULLIF(cd.name, ''), dg.name) AS name, COALESCE(NULLIF(cd.icd10, ''), dg.icd10) AS icd10
                                  FROM consultations cx JOIN consultation_diagnoses cd ON cd.consultation_id = cx.consultation_id
                                  LEFT JOIN diagnoses dg ON dg.diagnosis_id = cd.diagnosis_id
                                  WHERE cx.appointment_id IN ($marks) ORDER BY cx.consultation_id, cd.sort_order, cd.id", $it, $visitIds)->fetch_all(MYSQLI_ASSOC) as $r) {
            $dx['visit'][(int) $r['id']][] = ['name' => (string) $r['name'], 'icd10' => (string) $r['icd10']];
        }
        foreach (cr_query($conn, "SELECT cx.appointment_id AS id, pr.medicine_name AS n FROM consultations cx JOIN prescriptions pr ON pr.consultation_id = cx.consultation_id
                                  WHERE cx.appointment_id IN ($marks) ORDER BY pr.prescription_id", $it, $visitIds)->fetch_all(MYSQLI_ASSOC) as $r) {
            $med['visit'][(int) $r['id']][] = (string) $r['n'];
        }
        foreach (cr_query($conn, "SELECT cx.appointment_id AS id, lo.test_name AS n FROM consultations cx JOIN lab_orders lo ON lo.consultation_id = cx.consultation_id
                                  WHERE cx.appointment_id IN ($marks) ORDER BY lo.lab_order_id", $it, $visitIds)->fetch_all(MYSQLI_ASSOC) as $r) {
            $lab['visit'][(int) $r['id']][] = (string) $r['n'];
        }
    }
    if ($confIds) {
        [$marks, $it] = $in($confIds);
        foreach (cr_query($conn, "SELECT confinement_id AS id, medicine_name AS n FROM confinement_discharge_medications
                                  WHERE confinement_id IN ($marks) ORDER BY discharge_medication_id", $it, $confIds)->fetch_all(MYSQLI_ASSOC) as $r) {
            $med['confinement'][(int) $r['id']][] = (string) $r['n'];
        }
        foreach (cr_query($conn, "SELECT confinement_id AS id, test_name AS n FROM lab_orders
                                  WHERE confinement_id IN ($marks) ORDER BY lab_order_id", $it, $confIds)->fetch_all(MYSQLI_ASSOC) as $r) {
            $lab['confinement'][(int) $r['id']][] = (string) $r['n'];
        }
    }
    foreach ($rows as &$r) {
        $k = $r['row_type'];
        $id = (int) $r['row_id'];
        $r['diagnoses'] = $dx[$k][$id] ?? [];
        if ($k === 'confinement' && trim((string) $r['final_diagnosis']) !== '') {
            $r['diagnoses'][] = ['name' => trim((string) $r['final_diagnosis']), 'icd10' => ''];
        }
        $r['medicines'] = array_values(array_unique($med[$k][$id] ?? []));
        $r['labs'] = array_values(array_unique($lab[$k][$id] ?? []));
    }
    unset($r);
    return $rows;
}

/**
 * Status of a row: [label, pill tone].
 *   visit       - Completed / No-Show / Cancelled / ...
 *   confinement - Confined (not discharged yet), or Discharged + how:
 *                 "Discharged · Recovered", "Discharged against advice", ...
 */
function cr_row_status(array $r): array
{
    if ($r['row_type'] !== 'confinement') {
        return [CR_STATUS_LABELS[$r['status']] ?? ucfirst((string) $r['status']), CR_STATUS_TONES[$r['status']] ?? 'gray'];
    }
    if ($r['discharge_date'] === null) return ['Confined', 'blue'];
    $ds = (string) ($r['discharge_status'] ?? '');
    if ($ds === '') return ['Discharged', 'green'];
    if ($ds === 'dama') return [CR_DISCHARGE_LABELS['dama'], 'amber'];
    $how = CR_DISCHARGE_LABELS[$ds] ?? ucfirst(str_replace('_', ' ', $ds));
    return ['Discharged · ' . $how, CR_DISCHARGE_TONES[$ds] ?? 'green'];
}

/** "Patient Records as of 2026 — Ages 0 to 17: Infant to Teen (minors) · Lumambayan" */
function cr_records_title(array $s): string
{
    $t = ($s['q'] !== '' ? "Patients matching \u{201C}" . $s['q'] . "\u{201D}" : 'Patient Records') . ' as of ' . $s['period']['title'];
    $parts = [];
    if ($s['af'] !== null || $s['at'] !== null) {
        $band = age_range_label($s['af'], $s['at']);
        $parts[] = 'Ages ' . age_range_text($s['af'], $s['at']) . ($band !== '' ? ': ' . $band : '');
    }
    foreach (['dept', 'doc', 'cls', 'brgy', 'sex', 'kind', 'st', 'conf'] as $k) {
        if (isset($s['f'][$k])) $parts[] = $s['opts'][$k][$s['f'][$k]] ?? $s['f'][$k];
    }
    return $t . ($parts ? " \u{2014} " . implode(' · ', $parts) : '');
}

/** "38 visits · 6 confinements · 8 patients" - a part is left out when it's 0 (+ " · searched in diagnosis"). */
function cr_records_count_line(array $s, array $count): string
{
    $plural = fn(int $n, string $word) => number_format($n) . ' ' . $word . ($n === 1 ? '' : 's');
    $parts = [];
    if ($count['visits']) $parts[] = $plural($count['visits'], 'visit');
    if ($count['confinements']) $parts[] = $plural($count['confinements'], 'confinement');
    if ($count['patients']) $parts[] = $plural($count['patients'], 'patient');
    $line = $parts ? implode(' · ', $parts) : 'No visits or confinements';
    return $line . ($s['q'] !== '' && $s['in'] !== 'all' ? ' · searched in ' . strtolower(CR_SEARCH_IN[$s['in']]) : '');
}

/** How many of the "More filters" are set (for the badge, and to open it). */
function cr_records_more_count(array $s): int
{
    return count(array_intersect_key($s['f'], array_flip(['sex', 'cls', 'brgy', 'kind', 'st', 'conf'])));
}

// ============================================================
// Inventory tab
// ============================================================

function cr_inventory_state(array $get): array
{
    $f = [];
    foreach (['stock' => CR_STOCK_LABELS, 'exp' => CR_EXP_LABELS, 'fund' => CR_FUND_LABELS] as $k => $opts) {
        $v = trim((string) ($get[$k] ?? ''));
        if ($v !== '' && array_key_exists($v, $opts)) $f[$k] = $v;
    }
    $q = al_truncate(trim((string) ($get['q'] ?? '')));
    return [
        'q' => $q,
        'words' => cr_words($q),
        'f' => $f,
        'period' => cr_period($get),
        'page' => max(1, (int) ($get['page'] ?? 1)),
    ];
}

function cr_inventory_params(array $s, bool $withPage = false): array
{
    $p = ['tab' => 'inventory'] + $s['period']['params'];
    if ($s['q'] !== '') $p['q'] = $s['q'];
    foreach ($s['f'] as $k => $v) $p[$k] = $v;
    if ($withPage && $s['page'] > 1) $p['page'] = $s['page'];
    return $p;
}

function cr_inventory_where(array $s): array
{
    $w = [];
    $status = "CASE WHEN im.current_stock <= 0 THEN 'out' WHEN im.current_stock <= im.minimum_stock THEN 'low' ELSE 'ok' END";
    if (isset($s['f']['stock'])) $w[] = ["$status = ?", 's', [$s['f']['stock']]];
    if (($s['f']['exp'] ?? '') === '90') {
        $w[] = ["EXISTS (SELECT 1 FROM medicine_batches b WHERE b.medicine_id = im.medicine_id AND b.units_remaining > 0
                        AND b.expiry_date IS NOT NULL AND b.expiry_date >= CURDATE() AND b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 90 DAY))", '', []];
    } elseif (($s['f']['exp'] ?? '') === 'x') {
        $w[] = ["EXISTS (SELECT 1 FROM medicine_batches b WHERE b.medicine_id = im.medicine_id AND b.units_remaining > 0
                        AND b.expiry_date IS NOT NULL AND b.expiry_date < CURDATE())", '', []];
    }
    if (isset($s['f']['fund'])) {
        $w[] = ['EXISTS (SELECT 1 FROM medicine_batches b WHERE b.medicine_id = im.medicine_id AND b.source = ?)', 's', [$s['f']['fund']]];
    }
    foreach ($s['words'] as $word) {
        $like = '%' . al_like_escape($word) . '%';
        $w[] = ["im.name LIKE ? OR mn.name LIKE ? OR im.barcode LIKE ?
                 OR EXISTS (SELECT 1 FROM medicine_batches b WHERE b.medicine_id = im.medicine_id AND (b.brand LIKE ? OR b.batch_no LIKE ?))",
            'sssss', [$like, $like, $like, $like, $like]];
    }
    return cr_join_where($w);
}

function cr_inventory_count(mysqli $conn, array $s): int
{
    [$where, $types, $params] = cr_inventory_where($s);
    return (int) cr_query($conn, "SELECT COUNT(*) FROM inventory_medicines im LEFT JOIN medicine_names mn ON mn.generic_id = im.generic_id $where", $types, $params)->fetch_row()[0];
}

/** Medicines A-Z with received / issued in the period and today's stock. */
function cr_inventory_rows(mysqli $conn, array $s, ?int $limit = CR_PER_PAGE, int $offset = 0): array
{
    [$where, $types, $params] = cr_inventory_where($s);
    $limit = $limit ?? CR_PRINT_MAX;
    $selTypes = '';
    $selParams = [];
    $recDate = $issDate = '';
    if ($pw = cr_period_where($s['period'], 'b.received_at')) {
        $recDate = ' AND ' . $pw[0];
        $selTypes .= $pw[1];
        array_push($selParams, ...$pw[2]);
    }
    if ($pw = cr_period_where($s['period'], 'l.scanned_at')) {
        $issDate = ' AND ' . $pw[0];
        $selTypes .= $pw[1];
        array_push($selParams, ...$pw[2]);
    }
    $sql = "SELECT im.medicine_id, im.name, im.units_per_box, im.current_stock, im.minimum_stock,
                   CASE WHEN im.current_stock <= 0 THEN 'out' WHEN im.current_stock <= im.minimum_stock THEN 'low' ELSE 'ok' END AS stock_status,
                   (SELECT COALESCE(SUM(b.units_received), 0) FROM medicine_batches b
                     WHERE b.medicine_id = im.medicine_id AND b.source <> 'count_adjustment'$recDate) AS received,
                   (SELECT COALESCE(SUM(l.units_deducted), 0) FROM medicine_exit_log l
                     WHERE l.medicine_id = im.medicine_id$issDate) AS issued,
                   (SELECT MIN(b.expiry_date) FROM medicine_batches b
                     WHERE b.medicine_id = im.medicine_id AND b.units_remaining > 0 AND b.expiry_date IS NOT NULL) AS nearest_expiry,
                   (SELECT CONCAT_WS(' · ', NULLIF(b.brand, ''), NULLIF(b.batch_no, '')) FROM medicine_batches b
                     WHERE b.medicine_id = im.medicine_id
                     ORDER BY b.units_remaining > 0 DESC, b.expiry_date IS NULL, b.expiry_date, b.batch_id DESC LIMIT 1) AS brand_batch,
                   (SELECT GROUP_CONCAT(DISTINCT b.source ORDER BY b.source) FROM medicine_batches b
                     WHERE b.medicine_id = im.medicine_id AND b.units_remaining > 0 AND b.source <> 'count_adjustment') AS sources
            FROM inventory_medicines im LEFT JOIN medicine_names mn ON mn.generic_id = im.generic_id
            $where
            ORDER BY im.name, im.medicine_id
            LIMIT ? OFFSET ?";
    $rows = cr_query($conn, $sql, $selTypes . $types . 'ii', array_merge($selParams, $params, [$limit, $offset]))->fetch_all(MYSQLI_ASSOC);
    foreach ($rows as &$r) {
        $r['funding'] = implode(', ', array_map(fn($k) => CR_FUND_LABELS[$k] ?? ucfirst(str_replace('_', ' ', $k)), array_filter(explode(',', (string) $r['sources']))));
        $r['expired'] = $r['nearest_expiry'] !== null && $r['nearest_expiry'] < date('Y-m-d');
        $per = (int) $r['units_per_box'];
        $r['boxes_left'] = $per > 1 ? intdiv(max(0, (int) $r['current_stock']), $per) : null;
    }
    unset($r);
    return $rows;
}

/** PCS issued in the period across every medicine matching the filters. */
function cr_inventory_issued_total(mysqli $conn, array $s): int
{
    [$where, $types, $params] = cr_inventory_where($s);
    $date = '';
    $dTypes = '';
    $dParams = [];
    if ($pw = cr_period_where($s['period'], 'l.scanned_at')) {
        [$date, $dTypes, $dParams] = [' AND ' . $pw[0], $pw[1], $pw[2]];
    }
    $sql = "SELECT COALESCE(SUM(l.units_deducted), 0) FROM medicine_exit_log l
            WHERE l.medicine_id IN (SELECT im.medicine_id FROM inventory_medicines im LEFT JOIN medicine_names mn ON mn.generic_id = im.generic_id $where)$date";
    return (int) cr_query($conn, $sql, $types . $dTypes, array_merge($params, $dParams))->fetch_row()[0];
}

/** "Medicine Stock as of September – November 2026 — Low stock" */
function cr_inventory_title(array $s): string
{
    $t = ($s['q'] !== '' ? "Medicines matching \u{201C}" . $s['q'] . "\u{201D}" : 'Medicine Stock') . ' as of ' . $s['period']['title'];
    $parts = [];
    if (isset($s['f']['stock'])) $parts[] = CR_STOCK_LABELS[$s['f']['stock']];
    if (isset($s['f']['exp'])) $parts[] = CR_EXP_LABELS[$s['f']['exp']];
    if (isset($s['f']['fund'])) $parts[] = CR_FUND_LABELS[$s['f']['fund']];
    return $t . ($parts ? " \u{2014} " . implode(' · ', $parts) : '');
}

// ============================================================
// Display helpers
// ============================================================

function cr_url(string $base, array $params): string
{
    return $base . ($params ? '?' . http_build_query($params) : '');
}

function cr_date(?string $d): string
{
    return $d ? date('M j, Y', strtotime($d)) : '—';
}

/**
 * Barangay cell. Older accounts only have the free-text address (no
 * structured barangay); that is shown in grey instead, never guessed into a
 * barangay. Returns HTML; $plain = true returns text for the print sheet.
 */
function cr_barangay(array $r, bool $plain = false)
{
    $b = trim((string) ($r['address_barangay'] ?? ''));
    if ($b !== '') return $plain ? $b : htmlspecialchars($b);
    $a = trim((string) ($r['address_text'] ?? ''));
    if ($a === '') return $plain ? '—' : '<span class="cr-dim">—</span>';
    return $plain ? $a : '<span class="cr-dim" title="Address as typed - no barangay recorded">' . htmlspecialchars($a) . '</span>';
}

/** Diagnoses as "name" + small ICD-10, or a grey dash. */
function cr_diagnosis_html(array $dx, array $words): string
{
    if (!$dx) return '<span class="cr-dim">—</span>';
    $h = '';
    foreach ($dx as $d) {
        $h .= '<span class="cr-item">' . cr_mark($d['name'], $words)
            . ($d['icd10'] !== '' ? '<small>' . cr_mark($d['icd10'], $words) . '</small>' : '') . '</span>';
    }
    return $h;
}

/** Medicines + lab tests one per line, or a grey dash. */
function cr_list_html(array $items, array $words): string
{
    if (!$items) return '<span class="cr-dim">—</span>';
    return implode('', array_map(fn($x) => '<span class="cr-item">' . cr_mark($x, $words) . '</span>', $items));
}

function cr_pill(string $label, string $tone): string
{
    return '<span class="status-pill al-pill al-pill-' . htmlspecialchars($tone) . '">' . htmlspecialchars($label) . '</span>';
}

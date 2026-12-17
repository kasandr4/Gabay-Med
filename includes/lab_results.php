<?php
// includes/lab_results.php
// Laboratory result forms (2026-10-14, 056_lab_results.sql).
//
// Everything about a lab RESULT lives here so the Laboratory, Doctor,
// Patient and Admin pages can't disagree with each other:
//   - a test's form definition (lab_tests + lab_test_parameters)
//   - picking the normal range for THIS patient's sex and age
//     (lab_reference_ranges) and flagging a value against it
//   - LDL / VLDL worked out from the lipid values
//   - saving what the medical technologist entered (lab_results)
//   - the automated "possible findings" (never shown to the patient - the
//     doctor confirms an interpretation first)
//   - releasing a result (notifications, blood type on file)
//   - the shared HTML for a results table, flag badges and the flag key
//
// Six form templates (panel, single, posneg, exam, choice, narrative) are
// one generic form: every parameter row is drawn from its input_type
// (number, count, choice, text, longtext, computed), so adding a test in
// Admin > Lab Tests is data only.
//
// Flags (lab_results.flag):
//   H  above normal      L  below normal
//   HH critical high     LL critical low   (doctor alerted on submit)
//   A  abnormal choice   (e.g. Positive, Reactive, Protein +1)
//   '' within normal range - deliberately blank, not a check mark, so the
//      abnormal values are what stands out (2026-10-14 draft review).

require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/lab_sections.php';
require_once __DIR__ . '/reference_number.php';

const LAB_TEMPLATES = [
    'panel'     => ['A', 'Numeric panel', 'Several values, each with a unit and range — CBC, lipid profile'],
    'single'    => ['B', 'Single numeric', 'One value — FBS, creatinine, HbA1c'],
    'posneg'    => ['C', 'Positive / Negative', 'Rapid tests — pregnancy, dengue, HBsAg'],
    'exam'      => ['D', 'Structured exam', 'Physical · chemical · microscopic — urinalysis, fecalysis'],
    'choice'    => ['E', 'Option pick', 'A fixed choice — blood typing (ABO + Rh)'],
    'narrative' => ['F', 'Narrative report', 'Findings + impression — X-ray, ultrasound, ECG'],
];

const LAB_INPUT_TYPES = [
    'number'   => 'Number',
    'count'    => 'Count (10-15)',
    'choice'   => 'Pick one',
    'text'     => 'Short text',
    'longtext' => 'Paragraph',
    'computed' => 'Computed',
];

/** Printed result sheets (lab_tests.print_layout, 2026-12-08 OMCDH result sheets). */
const LAB_PRINT_LAYOUTS = [
    'standard'   => 'Standard results table',
    'cbc'        => 'CBC — two columns (main values | Others)',
    'urinalysis' => 'Urinalysis — Macroscopic, Chemical | Microscopic',
    'fecalysis'  => 'Fecalysis — with the Result (findings) text',
    'chemistry'  => 'Chemistry — Test · Full name · Result · Unit · Remarks · Ref. range',
    'screening'  => 'Screening — Result and Method',
];

const LAB_ATTACHMENT_MAX_BYTES = 5 * 1024 * 1024;
const LAB_ATTACHMENT_TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

// ---------------------------------------------------------------------------
// Who is this lab user?
// ---------------------------------------------------------------------------

/** 'pathologist' or 'medtech' (NULL / anything else counts as medtech). */
function lab_user_position(mysqli $conn, int $userId): string
{
    $stmt = $conn->prepare("SELECT lab_position FROM users WHERE user_id = ? AND role = 'laboratory'");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return ($row['lab_position'] ?? '') === 'pathologist' ? 'pathologist' : 'medtech';
}

function lab_position_label(?string $position): string
{
    return $position === 'pathologist' ? 'Pathologist' : 'Medical Technologist';
}

/**
 * Can this lab user work on a test of $sectionId? A pathologist sees every
 * section (they verify for the whole lab); a medical technologist follows
 * the section rule in includes/lab_sections.php.
 */
function lab_user_can_handle(mysqli $conn, int $userId, ?int $sectionId): bool
{
    if (lab_user_position($conn, $userId) === 'pathologist') {
        return true;
    }
    $mine = get_lab_user_section($conn, $userId);
    return lab_section_can_handle($mine['section_id'] ?? null, $sectionId);
}

// ---------------------------------------------------------------------------
// Test definitions and normal ranges
// ---------------------------------------------------------------------------

/**
 * One catalog test with its active parameters (ordered).
 *
 * A composite panel (Chem 5 / 8 / 10, lab_tests.is_composite, 2026-12-08)
 * has no fields of its own: its form is its component tests' fields, in
 * the admin's component order, each group headed by the component's name.
 * The saved rows keep each field's own parameter_id, so ranges and flags
 * work as for the single tests. No components yet = no fields, and the
 * lab attaches the result file (result-entry.php). $ownOnly = true gives
 * the test's own fields (Admin > Lab Tests edits those).
 */
function lab_test_definition(mysqli $conn, int $labTestId, bool $ownOnly = false): ?array
{
    $stmt = $conn->prepare("SELECT * FROM lab_tests WHERE lab_test_id = ?");
    $stmt->bind_param('i', $labTestId);
    $stmt->execute();
    $test = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$test) {
        return null;
    }
    if (!$ownOnly && (int) ($test['is_composite'] ?? 0) === 1) {
        $stmt = $conn->prepare(
            "SELECT p.*, ct.test_name AS component_name, c.sort_order AS component_sort
             FROM lab_test_components c
             JOIN lab_tests ct ON ct.lab_test_id = c.component_test_id
             JOIN lab_test_parameters p ON p.lab_test_id = ct.lab_test_id AND p.is_active = 1
             WHERE c.panel_test_id = ?
             ORDER BY c.sort_order, ct.test_name, p.sort_order, p.parameter_id"
        );
        $stmt->bind_param('i', $labTestId);
        $stmt->execute();
        $params = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        foreach ($params as $i => $p) {
            $p['group_label'] = $p['component_name'];
            $p['sort_order'] = $i + 1;
            $params[$i] = $p;
        }
        $test['parameters'] = $params;
        return $test;
    }
    $stmt = $conn->prepare("SELECT * FROM lab_test_parameters WHERE lab_test_id = ? AND is_active = 1 ORDER BY sort_order, parameter_id");
    $stmt->bind_param('i', $labTestId);
    $stmt->execute();
    $test['parameters'] = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $test;
}

/** Choices of a 'choice' parameter as a list. */
function lab_param_choices(array $param): array
{
    return array_values(array_filter(array_map('trim', explode('|', (string) ($param['choices'] ?? ''))), 'strlen'));
}

/** True when $birthdate + $n $unit is on or before $at. */
function lab_age_reached(DateTime $birth, int $n, string $unit, DateTime $at): bool
{
    if ($n <= 0) {
        return true;
    }
    $mark = (clone $birth)->modify('+' . $n . ' ' . $unit);
    return $mark <= $at;
}

/**
 * The range that applies to a patient: right age, and the patient's sex
 * before 'any'. No birthdate on file -> adult rows (age_to NULL) only.
 */
function lab_pick_range(array $ranges, ?string $sex, ?string $birthdate, ?string $atDate = null): ?array
{
    $at = new DateTime($atDate ?: 'now');
    $birth = $birthdate && strtotime($birthdate) ? new DateTime($birthdate) : null;
    $best = null;
    foreach ($ranges as $r) {
        if ($r['sex'] !== 'any' && $r['sex'] !== $sex) {
            continue;
        }
        if ($birth) {
            if (!lab_age_reached($birth, (int) $r['age_from'], $r['age_from_unit'], $at)) {
                continue;
            }
            if ($r['age_to'] !== null && lab_age_reached($birth, (int) $r['age_to'], $r['age_to_unit'] ?: 'year', $at)) {
                continue;
            }
        } elseif ($r['age_to'] !== null) {
            continue;
        }
        if ($best === null || ($best['sex'] === 'any' && $r['sex'] !== 'any')) {
            $best = $r;
        }
    }
    return $best;
}

/** parameter_id => the range for this patient (or null), for one test. */
function lab_ranges_for_test(mysqli $conn, array $test, ?string $sex, ?string $birthdate, ?string $atDate = null): array
{
    $ids = array_map(fn($p) => (int) $p['parameter_id'], $test['parameters']);
    $out = array_fill_keys($ids, null);
    if (!$ids) {
        return $out;
    }
    $res = $conn->query("SELECT * FROM lab_reference_ranges WHERE parameter_id IN (" . implode(',', $ids) . ") ORDER BY range_id");
    $byParam = [];
    while ($r = $res->fetch_assoc()) {
        $byParam[(int) $r['parameter_id']][] = $r;
    }
    foreach ($ids as $id) {
        $out[$id] = lab_pick_range($byParam[$id] ?? [], $sex, $birthdate, $atDate);
    }
    return $out;
}

/** Trim trailing zeros: 115.0000 -> 115, 0.3500 -> 0.35. */
function lab_num($v): string
{
    if ($v === null || $v === '') {
        return '';
    }
    $s = rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
    return $s === '-0' ? '0' : $s;
}

/** The normal range / value as printed: "115 – 155", "< 5.2", "> 1.0", "Negative". */
function lab_ref_text(array $param, ?array $range): string
{
    if (in_array($param['input_type'], ['number', 'count', 'computed'], true)) {
        if (!$range) {
            return '';
        }
        // Printed with the field's decimals (pH 4.5 – 8.0, SG 1.005 – 1.030)
        // when it has them, else without trailing zeros.
        $dec = $param['decimals'] ?? null;
        $fmt = fn($v) => $dec !== null && $dec !== '' ? number_format((float) $v, (int) $dec, '.', '') : lab_num($v);
        $lo = $range['low'];
        $hi = $range['high'];
        if ($lo !== null && $hi !== null) {
            return $fmt($lo) . ' – ' . $fmt($hi);
        }
        if ($hi !== null) {
            return '< ' . $fmt($hi);
        }
        if ($lo !== null) {
            return '> ' . $fmt($lo);
        }
        return '';
    }
    return (string) ($param['normal_text'] ?? '');
}

/** "10-15" / "10 - 15" / "8" -> [10, 15] / [8, 8]; anything else -> null. */
function lab_parse_count(string $value): ?array
{
    if (!preg_match('/^\s*(\d+(?:\.\d+)?)\s*(?:[-–to]+\s*(\d+(?:\.\d+)?))?\s*$/u', $value, $m)) {
        return null;
    }
    $a = (float) $m[1];
    $b = isset($m[2]) && $m[2] !== '' ? (float) $m[2] : $a;
    return [min($a, $b), max($a, $b)];
}

/** Is a typed numeric value valid? Accepts "7.4", "-1", ".5". */
function lab_is_number(string $value): bool
{
    return (bool) preg_match('/^\s*-?(\d+(\.\d*)?|\.\d+)\s*$/', $value);
}

/** Flag one value: '', H, L, HH, LL or A. */
function lab_flag_value(array $param, ?string $value, ?array $range): string
{
    $value = trim((string) $value);
    if ($value === '') {
        return '';
    }
    $type = $param['input_type'];
    if ($type === 'choice') {
        $normal = trim((string) ($param['normal_choices'] ?? ''));
        if ($normal === '') {
            return '';
        }
        $normals = array_map('mb_strtolower', array_map('trim', explode('|', $normal)));
        return in_array(mb_strtolower($value), $normals, true) ? '' : 'A';
    }
    if (!in_array($type, ['number', 'computed', 'count'], true) || !$range) {
        return '';
    }
    if ($type === 'count') {
        $pair = lab_parse_count($value);
        if (!$pair) {
            return '';
        }
        [$min, $max] = $pair;
    } else {
        if (!lab_is_number($value)) {
            return '';
        }
        $min = $max = (float) $value;
    }
    if ($range['critical_low'] !== null && $max < (float) $range['critical_low']) {
        return 'LL';
    }
    if ($range['critical_high'] !== null && $min > (float) $range['critical_high']) {
        return 'HH';
    }
    if ($range['low'] !== null && $max < (float) $range['low']) {
        return 'L';
    }
    if ($range['high'] !== null && $min > (float) $range['high']) {
        return 'H';
    }
    return '';
}

/**
 * Fill in computed parameters from the other values (by parameter name).
 * Friedewald, mmol/L: VLDL = TG / 2.2, LDL = TC - HDL - TG / 2.2. Not
 * valid when TG > 4.5 mmol/L - left blank then (the lab reports a direct
 * LDL instead).
 *
 * @param array $values parameter_id => string
 */
function lab_apply_formulas(array $test, array $values): array
{
    $byName = [];
    foreach ($test['parameters'] as $p) {
        $byName[mb_strtolower($p['name'])] = $values[(int) $p['parameter_id']] ?? '';
    }
    $num = fn($k) => isset($byName[$k]) && lab_is_number((string) $byName[$k]) ? (float) $byName[$k] : null;
    $tc = $num('total cholesterol');
    $tg = $num('triglycerides');
    $hdl = $num('hdl');
    foreach ($test['parameters'] as $p) {
        if ($p['input_type'] !== 'computed') {
            continue;
        }
        $dec = $p['decimals'] !== null ? (int) $p['decimals'] : 2;
        $v = null;
        if ($p['formula'] === 'vldl' && $tg !== null && $tg <= 4.5) {
            $v = $tg / 2.2;
        } elseif ($p['formula'] === 'ldl_friedewald' && $tc !== null && $tg !== null && $hdl !== null && $tg <= 4.5) {
            $v = $tc - $hdl - $tg / 2.2;
        }
        $values[(int) $p['parameter_id']] = $v === null ? '' : number_format($v, $dec, '.', '');
    }
    return $values;
}

/**
 * Build result rows (not saved) from posted values: flags, ref text, the
 * range snapshot. Used for the live preview, for saving, and for the
 * findings.
 *
 * @param array $values parameter_id => string
 * @return array list of rows shaped like lab_results
 */
function lab_build_result_rows(array $test, array $values, array $ranges): array
{
    $values = lab_apply_formulas($test, $values);
    $rows = [];
    foreach ($test['parameters'] as $i => $p) {
        $pid = (int) $p['parameter_id'];
        $v = trim((string) ($values[$pid] ?? ''));
        $range = $ranges[$pid] ?? null;
        $rows[] = [
            'parameter_id' => $pid,
            'group_label' => $p['group_label'],
            'name' => $p['name'],
            'unit' => $p['unit'],
            'input_type' => $p['input_type'],
            'value' => $v,
            'ref_low' => $range['low'] ?? null,
            'ref_high' => $range['high'] ?? null,
            'ref_text' => lab_ref_text($p, $range),
            'flag' => lab_flag_value($p, $v, $range),
            'sort_order' => (int) $p['sort_order'],
        ];
    }
    return $rows;
}

/**
 * Checks posted values. $forSubmit = every required row filled in.
 * Numbers must be numbers, choices one of the options, counts like 10-15.
 *
 * @return string[] error messages (empty = fine)
 */
function lab_validate_values(array $test, array $values, bool $forSubmit): array
{
    $errors = [];
    foreach ($test['parameters'] as $p) {
        if ($p['input_type'] === 'computed') {
            continue;
        }
        $v = trim((string) ($values[(int) $p['parameter_id']] ?? ''));
        if ($v === '') {
            if ($forSubmit && (int) $p['is_required'] === 1) {
                $errors[] = "Please enter {$p['name']}.";
            }
            continue;
        }
        if ($p['input_type'] === 'number' && !lab_is_number($v)) {
            $errors[] = "{$p['name']} must be a number.";
        } elseif ($p['input_type'] === 'count' && !lab_parse_count($v)) {
            $errors[] = "{$p['name']} must be a number or a range like 10-15.";
        } elseif ($p['input_type'] === 'choice' && !in_array($v, lab_param_choices($p), true)) {
            $errors[] = "Please pick one of the options for {$p['name']}.";
        } elseif (mb_strlen($v) > 5000) {
            $errors[] = "{$p['name']} is too long.";
        }
    }
    return $errors;
}

/** Replace an order's saved values with $rows. Caller owns the transaction. */
function lab_save_result_rows(mysqli $conn, int $labOrderId, array $rows): void
{
    $stmt = $conn->prepare("DELETE FROM lab_results WHERE lab_order_id = ?");
    $stmt->bind_param('i', $labOrderId);
    $stmt->execute();
    $stmt->close();

    $stmt = $conn->prepare(
        "INSERT INTO lab_results (lab_order_id, parameter_id, group_label, name, unit, input_type, value, ref_low, ref_high, ref_text, flag, sort_order)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    foreach ($rows as $r) {
        $value = $r['value'] === '' ? null : $r['value'];
        $lo = $r['ref_low'];
        $hi = $r['ref_high'];
        $stmt->bind_param(
            'iisssssddssi',
            $labOrderId,
            $r['parameter_id'],
            $r['group_label'],
            $r['name'],
            $r['unit'],
            $r['input_type'],
            $value,
            $lo,
            $hi,
            $r['ref_text'],
            $r['flag'],
            $r['sort_order']
        );
        $stmt->execute();
    }
    $stmt->close();
}

/** Saved values of one order, in form order. */
function lab_order_results(mysqli $conn, int $labOrderId): array
{
    $stmt = $conn->prepare("SELECT * FROM lab_results WHERE lab_order_id = ? ORDER BY sort_order, result_id");
    $stmt->bind_param('i', $labOrderId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

// ---------------------------------------------------------------------------
// Loading an order with everything the pages show
// ---------------------------------------------------------------------------

/** One lab order with patient, doctor, request, test and staff names. */
function lab_load_order(mysqli $conn, int $labOrderId): ?array
{
    $stmt = $conn->prepare(
        "SELECT lo.*, lr.request_no, lr.priority, lr.created_at AS request_created_at,
                lr.results_reviewed_at, lr.interpretation, lr.sample_id,
                cf.room_location AS confinement_room,
                t.code AS test_code, t.result_template, t.specimen AS default_specimen, t.performed_where,
                t.print_layout, t.result_title, t.method AS default_method, t.print_code,
                t.referred_to AS default_referred_to, t.is_confidential, t.needs_verification, t.requires_attachment,
                ls.name AS section_name, ls.code AS section_code,
                p.first_name AS patient_first, p.middle_name AS patient_middle, p.last_name AS patient_last,
                p.birthdate, p.sex, p.guardian_id, p.guardian_relationship, p.blood_type,
                d.first_name AS doctor_first, d.last_name AS doctor_last, d.prc_license_no AS doctor_prc,
                dep.department_name AS doctor_department,
                en.first_name AS entered_first, en.last_name AS entered_last, en.prc_license_no AS entered_prc, en.lab_position AS entered_position,
                rel.first_name AS released_first, rel.last_name AS released_last, rel.prc_license_no AS released_prc, rel.lab_position AS released_position, rel.role AS released_role,
                rt.first_name AS returned_first, rt.last_name AS returned_last
         FROM lab_orders lo
         LEFT JOIN lab_requests lr ON lr.lab_request_id = lo.lab_request_id
         LEFT JOIN lab_tests t ON t.lab_test_id = lo.lab_test_id
         LEFT JOIN lab_sections ls ON ls.section_id = lo.section_id
         LEFT JOIN confinements cf ON cf.confinement_id = COALESCE(lo.confinement_id, lr.confinement_id)
         JOIN users p ON p.user_id = lo.patient_id
         JOIN users d ON d.user_id = lo.doctor_id
         LEFT JOIN departments dep ON dep.department_id = d.department_id
         LEFT JOIN users en ON en.user_id = lo.entered_by
         LEFT JOIN users rel ON rel.user_id = lo.completed_by
         LEFT JOIN users rt ON rt.user_id = lo.returned_by
         WHERE lo.lab_order_id = ?"
    );
    $stmt->bind_param('i', $labOrderId);
    $stmt->execute();
    $o = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$o) {
        return null;
    }
    $o['patient_name'] = trim($o['patient_first'] . ' ' . $o['patient_last']);
    $o['doctor_name'] = 'Dr. ' . trim($o['doctor_first'] . ' ' . $o['doctor_last']);
    $o['entered_name'] = $o['entered_first'] ? trim($o['entered_first'] . ' ' . $o['entered_last']) : null;
    $o['released_name'] = $o['released_first'] ? trim($o['released_first'] . ' ' . $o['released_last']) : null;
    $o['has_results'] = (bool) $conn->query("SELECT 1 FROM lab_results WHERE lab_order_id = " . (int) $labOrderId . " LIMIT 1")->fetch_row();
    $o['is_inpatient'] = !empty($o['confinement_id']) || !empty($o['confinement_room']);
    return $o;
}

/**
 * Age on a given day as on OMCDH's result sheets: "24Y 8M 2D". '' without
 * a birthdate.
 */
function lab_age_ymd(?string $birthdate, ?string $at = null): string
{
    if (!$birthdate || !strtotime($birthdate)) {
        return '';
    }
    $d = (new DateTime($birthdate))->diff(new DateTime($at ? date('Y-m-d', strtotime($at)) : 'today'));
    return $d->y . 'Y ' . $d->m . 'M ' . $d->d . 'D';
}

/**
 * A unit as HTML: "x10^9/L" -> x10<sup>9</sup>/L. Units are stored in plain
 * ASCII so no font can turn them into boxes (2026-12-08).
 */
function lab_unit_html(?string $unit): string
{
    $h = htmlspecialchars((string) $unit);
    return preg_replace('/\^(-?\d+)/', '<sup>$1</sup>', $h);
}

/** Remarks column of a chemistry sheet: HIGH / LOW / NORMAL ('' when there is no value or range). */
function lab_chem_remark(array $r): string
{
    if (in_array($r['flag'] ?? '', ['H', 'HH'], true)) {
        return 'HIGH';
    }
    if (in_array($r['flag'] ?? '', ['L', 'LL'], true)) {
        return 'LOW';
    }
    if (trim((string) ($r['value'] ?? '')) !== '' && trim((string) ($r['ref_text'] ?? '')) !== '' && in_array($r['input_type'], ['number', 'count', 'computed'], true)) {
        return 'NORMAL';
    }
    return '';
}

/** "6 years · Male", "8 months · Female". */
function lab_age_sex_label(?string $birthdate, ?string $sex): string
{
    $parts = [];
    if ($birthdate && strtotime($birthdate)) {
        $d = (new DateTime($birthdate))->diff(new DateTime('today'));
        $parts[] = $d->y >= 1 ? $d->y . ' year' . ($d->y === 1 ? '' : 's')
            : ($d->m >= 1 ? $d->m . ' month' . ($d->m === 1 ? '' : 's') : $d->d . ' day' . ($d->d === 1 ? '' : 's'));
    }
    if ($sex) {
        $parts[] = ucfirst($sex);
    }
    return implode(' · ', $parts);
}

/** Parent / guardian line for a child, e.g. "Nora Santos (mother)", or null. */
function lab_guardian_line(mysqli $conn, array $order): ?string
{
    if (empty($order['guardian_id'])) {
        return null;
    }
    $stmt = $conn->prepare("SELECT first_name, last_name, sex FROM users WHERE user_id = ?");
    $gid = (int) $order['guardian_id'];
    $stmt->bind_param('i', $gid);
    $stmt->execute();
    $g = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$g) {
        return null;
    }
    $label = 'parent';
    if (function_exists('family_guardian_label')) {
        $label = family_guardian_label($order['guardian_relationship'], $g['sex']);
    }
    return trim($g['first_name'] . ' ' . $g['last_name']) . ' (' . $label . ')';
}

// ---------------------------------------------------------------------------
// Statuses
// ---------------------------------------------------------------------------

/**
 * What the LAB sees for an order: [label, css class]. (Patients see the
 * shorter shared labels from includes/status_labels.php.)
 */
function lab_queue_status(array $o): array
{
    switch ($o['status']) {
        case 'pending':
            // 2026-12-10: a test done outside OMCDH needs no sample here.
            if (($o['performed_where'] ?? '') === 'referred') {
                return ['Waiting to be referred out', 'lab-pill-wait'];
            }
            return ['Waiting for sample', 'lab-pill-wait'];
        case 'accepted':
            if (!empty($o['return_reason'])) {
                return ['Returned for correction', 'lab-pill-ret'];
            }
            return [!empty($o['has_results']) ? 'Results in progress' : 'Sample collected', 'lab-pill-prog'];
        case 'for_verification':
            return ['Waiting for pathologist', 'lab-pill-ver'];
        case 'referred':
            return ['Referred out' . (!empty($o['referred_to']) ? ' — ' . $o['referred_to'] : ''), 'lab-pill-refd'];
        case 'completed':
            return ['Released', 'lab-pill-done'];
    }
    return [ucfirst((string) $o['status']), 'lab-pill-wait'];
}

// ---------------------------------------------------------------------------
// Possible findings (automated, for the lab and the doctor only)
// ---------------------------------------------------------------------------

/**
 * @param string $testCode lab_tests.code
 * @param array  $rows     result rows (saved or built)
 * @return array list of ['text' => string, 'basis' => string, 'critical' => bool]
 */
function lab_findings(?string $testCode, array $rows, string $testName = ''): array
{
    $by = [];
    foreach ($rows as $r) {
        $by[mb_strtolower($r['name'])] = $r;
    }
    $val = fn($k) => $by[$k]['value'] ?? '';
    $flag = fn($k) => $by[$k]['flag'] ?? '';
    $num = fn($k) => isset($by[$k]) && lab_is_number((string) $by[$k]['value']) ? (float) $by[$k]['value'] : null;
    $basis = fn($k) => isset($by[$k]) ? $by[$k]['name'] . ' ' . $by[$k]['value'] . ($by[$k]['unit'] ? ' ' . $by[$k]['unit'] : '') : '';
    $covered = [];
    $out = [];
    $add = function (string $text, array $keys, bool $critical = false) use (&$out, &$covered, $basis) {
        $out[] = ['text' => $text, 'basis' => implode(', ', array_filter(array_map($basis, $keys))), 'critical' => $critical];
        foreach ($keys as $k) {
            $covered[$k] = true;
        }
    };
    $crit = fn($k) => in_array($flag($k), ['HH', 'LL'], true);
    $code = strtoupper((string) $testCode);
    // 2026-12-08 OMCDH result sheets renamed some fields; results saved
    // before keep the old names, so the rules accept both.
    $pick = function (string ...$keys) use ($by): string {
        foreach ($keys as $k) {
            if (isset($by[$k])) {
                return $k;
            }
        }
        return $keys[0];
    };
    $is = fn($k, array $choices) => in_array(mb_strtoupper(trim($val($k))), $choices, true);
    $wbc = $pick('white cell count', 'wbc count');

    if (in_array($code, ['CBC', 'HH', 'PLT'], true)) {
        if (in_array($flag('platelet count'), ['L', 'LL'], true)) {
            $add('Low platelet count (thrombocytopenia)' . ($crit('platelet count') ? ' — critical, call the doctor now' : ''), ['platelet count'], $crit('platelet count'));
        }
        if (in_array($flag('platelet count'), ['H', 'HH'], true)) {
            $add('High platelet count (thrombocytosis)', ['platelet count'], $crit('platelet count'));
        }
        if (in_array($flag('hemoglobin'), ['L', 'LL'], true)) {
            $add('Low hemoglobin — possible anemia' . ($crit('hemoglobin') ? ' (critical)' : ''), ['hemoglobin', 'hematocrit'], $crit('hemoglobin'));
        }
        if (in_array($flag('hemoglobin'), ['H', 'HH'], true)) {
            $add('High hemoglobin — possible dehydration or polycythemia', ['hemoglobin', 'hematocrit'], $crit('hemoglobin'));
        }
        if (in_array($flag($wbc), ['L', 'LL'], true)) {
            $add('Low white blood cells (leukopenia)', [$wbc], $crit($wbc));
            if (in_array($flag('lymphocytes'), ['H'], true)) {
                $add('Leukopenia with relative lymphocytosis — pattern seen in viral infection (e.g. dengue)', [$wbc, 'lymphocytes']);
            }
        }
        if (in_array($flag($wbc), ['H', 'HH'], true)) {
            $add('High white blood cells (leukocytosis) — possible infection', [$wbc], $crit($wbc));
            if ($flag('neutrophils') === 'H') {
                $add('Leukocytosis with neutrophilia — pattern seen in bacterial infection', [$wbc, 'neutrophils']);
            }
        }
        if ($flag('eosinophils') === 'H') {
            $add('High eosinophils — seen in allergy or parasitic infection', ['eosinophils']);
        }
    }
    if (in_array($code, ['FBS', 'BCP'], true) && ($g = $num('fasting blood sugar')) !== null) {
        if ($g >= 7.0) {
            $add('Fasting blood sugar ≥ 7.0 mmol/L — meets the diabetes threshold; repeat test to confirm', ['fasting blood sugar'], $crit('fasting blood sugar'));
        } elseif ($g >= 5.6) {
            $add('Fasting blood sugar 5.6 – 6.9 mmol/L — impaired fasting glucose (prediabetes range)', ['fasting blood sugar']);
        } elseif ($flag('fasting blood sugar') !== '') {
            $add('Low blood sugar (hypoglycemia)' . ($crit('fasting blood sugar') ? ' — critical' : ''), ['fasting blood sugar'], $crit('fasting blood sugar'));
        }
    }
    if ($code === 'RBS' && ($g = $num('random blood sugar')) !== null) {
        if ($g >= 11.1) {
            $add('Random blood sugar ≥ 11.1 mmol/L — meets the diabetes threshold if with symptoms', ['random blood sugar'], $crit('random blood sugar'));
        } elseif ($flag('random blood sugar') === 'LL' || $flag('random blood sugar') === 'L') {
            $add('Low blood sugar (hypoglycemia)', ['random blood sugar'], $crit('random blood sugar'));
        }
    }
    if ($code === 'OGTT' && ($g = $num('2 hours')) !== null) {
        if ($g >= 11.1) {
            $add('2-hour glucose ≥ 11.1 mmol/L — meets the diabetes threshold', ['2 hours']);
        } elseif ($g >= 7.8) {
            $add('2-hour glucose 7.8 – 11.0 mmol/L — impaired glucose tolerance', ['2 hours']);
        }
    }
    $a1c = $pick('glycosylated hemoglobin', 'hba1c');
    if ($code === 'A1C' && ($g = $num($a1c)) !== null) {
        if ($g >= 6.5) {
            $add('HbA1c ≥ 6.5% — meets the diabetes threshold', [$a1c]);
        } elseif ($g >= 5.7) {
            $add('HbA1c 5.7 – 6.4% — prediabetes range', [$a1c]);
        }
    }
    if (in_array($code, ['LIPID', 'BCP'], true)) {
        if ($flag('total cholesterol') === 'H') {
            $add('High total cholesterol', ['total cholesterol']);
        }
        if ($flag('ldl') === 'H') {
            $add('High LDL ("bad") cholesterol', ['ldl']);
        }
        if ($flag('triglycerides') === 'H') {
            $add('High triglycerides', ['triglycerides']);
        }
        if ($flag('hdl') === 'L') {
            $add('Low HDL ("good") cholesterol', ['hdl']);
        }
    }
    if (in_array($flag('creatinine'), ['H', 'HH'], true)) {
        $add('High creatinine — possible reduced kidney function', ['creatinine', 'bun'], $crit('creatinine'));
    } elseif ($flag('bun') === 'H') {
        $add('High BUN — possible dehydration or reduced kidney function', ['bun']);
    }
    if ($flag('uric acid') === 'H') {
        $add('High uric acid (hyperuricemia) — seen in gout', ['uric acid']);
    }
    if ($flag('sgpt (alt)') === 'H' || $flag('sgot (ast)') === 'H') {
        $add('Raised liver enzymes — possible liver inflammation', ['sgpt (alt)', 'sgot (ast)']);
    }
    foreach (['sodium (na)' => 'sodium (hypo/hypernatremia)', 'potassium (k)' => 'potassium (hypo/hyperkalemia)'] as $k => $label) {
        if (($f = $flag($k)) !== '') {
            $add((in_array($f, ['L', 'LL'], true) ? 'Low ' : 'High ') . $label . ($crit($k) ? ' — critical' : ''), [$k], $crit($k));
        }
    }
    if ($code === 'UA') {
        $pus = $pick('pus cells', 'pus cells (wbc)');
        $urbc = $pick('red cells', 'rbc');
        $bact = $is('bacteria', ['MODERATE', 'MANY']);
        if ($flag($pus) === 'H' && ($bact || $is('nitrite', ['POSITIVE']))) {
            $add('Pus cells and bacteria above normal — consistent with urinary tract infection', [$pus, 'bacteria', 'nitrite']);
        } elseif ($flag($pus) === 'H') {
            $add('Pus cells above normal — possible urinary tract inflammation or infection', [$pus]);
        }
        if ($flag('protein') === 'A') {
            $add('Protein in the urine (proteinuria)', ['protein']);
        }
        if ($flag('glucose') === 'A') {
            $add('Sugar in the urine (glycosuria) — check blood sugar', ['glucose']);
        }
        if ($flag($urbc) === 'H' || $flag('blood') === 'A') {
            $add('Blood in the urine (hematuria)', [$urbc, 'blood']);
        }
    }
    if ($code === 'FA') {
        if ($flag('parasites / ova') === 'A') {
            $p = trim($val('parasite seen'));
            $add('Intestinal parasite seen' . ($p !== '' ? ' — ' . $p : ''), ['parasites / ova', 'parasite seen']);
        }
        // OMCDH sheet: findings are written in "Result", e.g. "POSITIVE for Ascaris lumbricoides ova".
        $res = trim($val('result'));
        if ($res !== '' && preg_match('/\b(positive|ova|cyst|trophozoite|larva)/i', $res) && !preg_match('/\bno\s+(ova|parasite)/i', $res)) {
            $add('Stool finding — ' . preg_replace('/\s*\R\s*/u', '; ', $res), ['result']);
        }
        $fwbc = $pick('wbc', 'pus cells (wbc)');
        if ($flag($fwbc) === 'H') {
            $add('Pus cells in the stool — possible bacterial diarrhea', [$fwbc]);
        }
    }
    if ($code === 'DENGUE') {
        $ns1 = $val('ns1 antigen') === 'Positive';
        $igm = $val('igm') === 'Positive';
        $igg = $val('igg') === 'Positive';
        if ($ns1 && !$igm && !$igg) {
            $add('NS1 positive, IgG/IgM negative — early (primary) dengue infection', ['ns1 antigen', 'igg', 'igm']);
        } elseif (($ns1 || $igm) && $igg) {
            $add('Dengue positive with IgG — possible secondary dengue infection', ['ns1 antigen', 'igm', 'igg']);
        } elseif ($ns1 || $igm) {
            $add('Dengue positive — current or recent dengue infection', ['ns1 antigen', 'igm']);
        } elseif ($igg) {
            $add('IgG positive only — past dengue infection', ['igg']);
        }
    }
    if ($code === 'ABO') {
        $covered['abo group'] = $covered['rh (d)'] = true;
    }

    // Anything flagged that no rule above explained: a plain line.
    foreach ($rows as $r) {
        $k = mb_strtolower($r['name']);
        if ($r['flag'] === '' || isset($covered[$k])) {
            continue;
        }
        $critical = in_array($r['flag'], ['HH', 'LL'], true);
        if ($r['flag'] === 'A') {
            $text = $r['name'] . ': ' . $r['value'];
        } else {
            $text = (in_array($r['flag'], ['H', 'HH'], true) ? 'High ' : 'Low ') . mb_strtolower($r['name']);
        }
        $add($text . ($critical ? ' — critical' : ''), [$k], $critical);
    }
    return $out;
}

/** HTML for the findings box. */
function lab_findings_html(array $findings, bool $forDoctor = false): string
{
    $h = '<div class="lab-findings"><h3>Possible findings (automated)</h3>';
    if (!$findings) {
        $h .= '<p>All values within normal range.</p>';
    } else {
        $h .= '<ul>';
        foreach ($findings as $f) {
            $h .= '<li>' . ($f['critical'] ? '<b>' : '') . htmlspecialchars($f['text']) . ($f['critical'] ? '</b>' : '')
                . ($f['basis'] !== '' ? ' <small>— ' . htmlspecialchars($f['basis']) . '</small>' : '') . '</li>';
        }
        $h .= '</ul>';
    }
    $h .= '<small>Shown to the lab and the doctor only. The doctor confirms the interpretation before anything reaches the patient.</small></div>';
    return $h;
}

// ---------------------------------------------------------------------------
// Shared HTML: flags, key, results table
// ---------------------------------------------------------------------------

function lab_flag_badge(string $flag): string
{
    $map = ['H' => ['H', 'lab-flag-h'], 'L' => ['L', 'lab-flag-l'], 'HH' => ['! HIGH', 'lab-flag-c'], 'LL' => ['! LOW', 'lab-flag-c'], 'A' => ['ABN', 'lab-flag-a']];
    if (!isset($map[$flag])) {
        return '';
    }
    return '<span class="lab-flag ' . $map[$flag][1] . '">' . $map[$flag][0] . '</span>';
}

/**
 * The flag key shown under every results table. $audience 'patient' says
 * what a critical value means for them in plain words.
 */
function lab_flag_legend_html(string $audience = 'staff'): string
{
    $crit = $audience === 'patient' ? 'very high / very low — your doctor has been told' : 'critical';
    return '<p class="lab-legend">Flag: ' . lab_flag_badge('H') . ' above normal · ' . lab_flag_badge('L') . ' below normal · '
        . lab_flag_badge('LL') . ' / ' . lab_flag_badge('HH') . ' ' . $crit . ' · ' . lab_flag_badge('A') . ' abnormal (e.g. Positive, +1) · blank = within normal range</p>';
}

/** Value as shown: number + unit, long text with line breaks. */
function lab_value_html(array $r, bool $withUnit = false): string
{
    $v = (string) ($r['value'] ?? '');
    if ($v === '') {
        return '<span class="lab-muted">—</span>';
    }
    // .num (2026-12-14): numeric results get the slashed zero + equal-width digits.
    $num = preg_match('/^[<>≤≥]?\s*-?[0-9][0-9.,]*/u', $v) ? 'num ' : '';
    $tone = in_array($r['flag'], ['H', 'HH', 'A'], true) ? 'lab-val-hi' : (in_array($r['flag'], ['L', 'LL'], true) ? 'lab-val-lo' : '');
    $cls = trim($num . $tone) !== '' ? ' class="' . trim($num . $tone) . '"' : '';
    $html = $r['input_type'] === 'longtext' ? nl2br(htmlspecialchars($v)) : htmlspecialchars($v);
    if ($r['input_type'] === 'longtext') {
        return '<div class="lab-longtext">' . $html . '</div>';
    }
    return '<b' . $cls . '>' . $html . '</b>' . ($withUnit && $r['unit'] ? ' ' . lab_unit_html($r['unit']) : '');
}

/**
 * Read-only results table. Rows are lab_results rows. Narrative rows
 * (longtext) span the table. Flag column only when any row can be flagged.
 */
function lab_results_table_html(array $rows, string $audience = 'staff'): string
{
    $numeric = false;
    $hasUnits = false;
    foreach ($rows as $r) {
        if ($r['input_type'] !== 'longtext' && ($r['ref_text'] !== null && $r['ref_text'] !== '' || $r['flag'] !== '')) {
            $numeric = true;
        }
        if (!empty($r['unit'])) {
            $hasUnits = true;
        }
    }
    $cols = 2 + ($hasUnits ? 1 : 0) + ($numeric ? 2 : 0);
    $h = '<table class="lab-res-table"><thead><tr><th>Test</th><th>Result</th>' . ($hasUnits ? '<th>Unit</th>' : '')
        . ($numeric ? '<th>Normal range</th><th>Flag</th>' : '') . '</tr></thead><tbody>';
    $group = null;
    foreach ($rows as $r) {
        if (($r['group_label'] ?? null) !== $group) {
            $group = $r['group_label'];
            if ($group !== null && $group !== '') {
                $h .= '<tr><td class="lab-grp" colspan="' . $cols . '">' . htmlspecialchars($group) . '</td></tr>';
            }
        }
        if ($r['input_type'] === 'longtext') {
            $h .= '<tr><td>' . htmlspecialchars($r['name']) . '</td><td colspan="' . ($cols - 1) . '">' . lab_value_html($r) . '</td></tr>';
            continue;
        }
        if (($r['value'] ?? '') === '' && $r['input_type'] === 'text') {
            continue; // optional text left blank (kit lot no., casts) - nothing to show
        }
        $h .= '<tr><td>' . htmlspecialchars($r['name']) . '</td><td>' . lab_value_html($r) . '</td>'
            . ($hasUnits ? '<td>' . lab_unit_html($r['unit']) . '</td>' : '')
            . ($numeric ? '<td class="lab-ref">' . htmlspecialchars((string) $r['ref_text']) . '</td><td>' . lab_flag_badge($r['flag']) . '</td>' : '')
            . '</tr>';
    }
    $h .= '</tbody></table>';
    if ($numeric) {
        $h .= lab_flag_legend_html($audience);
    }
    return $h;
}

// ---------------------------------------------------------------------------
// Attachments (signed reading, machine printout, outside lab's result)
// ---------------------------------------------------------------------------

function lab_upload_dir(): string
{
    return dirname(__DIR__) . '/uploads/lab_results';
}

/**
 * Store an uploaded file. Returns [relative path, original name, error].
 * PDF / JPG / PNG only, checked by content (finfo), not the file name.
 */
function lab_store_attachment(array $file): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return [null, null, null];
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return [null, null, 'The file could not be uploaded. Please try again (PDF, JPG or PNG, up to 5 MB).'];
    }
    if ($file['size'] > LAB_ATTACHMENT_MAX_BYTES) {
        return [null, null, 'The file is larger than 5 MB.'];
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!isset(LAB_ATTACHMENT_TYPES[$mime])) {
        return [null, null, 'Only PDF, JPG or PNG files can be attached.'];
    }
    $dir = lab_upload_dir() . '/' . date('Y-m');
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
        return [null, null, 'The upload folder could not be created on the server.'];
    }
    $guard = lab_upload_dir() . '/.htaccess';
    if (!is_file($guard)) {
        @file_put_contents($guard, "Require all denied\nDeny from all\n");
    }
    $name = bin2hex(random_bytes(16)) . '.' . LAB_ATTACHMENT_TYPES[$mime];
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) {
        return [null, null, 'The file could not be saved on the server.'];
    }
    $original = mb_substr(preg_replace('/[^\w.\- ()]+/u', '_', (string) $file['name']), 0, 150);
    return [date('Y-m') . '/' . $name, $original, null];
}

/** Send an order's attachment to the browser (caller has checked access). */
function lab_send_attachment(array $order): void
{
    $rel = (string) ($order['attachment_path'] ?? '');
    if ($rel === '' || str_contains($rel, '..')) {
        http_response_code(404);
        exit('No file attached.');
    }
    $path = lab_upload_dir() . '/' . $rel;
    if (!is_file($path)) {
        http_response_code(404);
        exit('The attached file is missing on the server.');
    }
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $type = array_search($ext, LAB_ATTACHMENT_TYPES, true) ?: 'application/octet-stream';
    header('Content-Type: ' . $type);
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: inline; filename="' . str_replace('"', '', $order['attachment_name'] ?: basename($path)) . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

// ---------------------------------------------------------------------------
// Release
// ---------------------------------------------------------------------------

/**
 * Notify the doctor once about a critical value in this order's saved
 * results. Returns true when a notice was sent.
 */
function lab_alert_critical(mysqli $conn, array $order, array $rows): bool
{
    if (!empty($order['critical_notified_at'])) {
        return false;
    }
    $crit = array_values(array_filter($rows, fn($r) => in_array($r['flag'], ['HH', 'LL'], true)));
    if (!$crit) {
        return false;
    }
    $what = implode(', ', array_map(fn($r) => $r['name'] . ' ' . $r['value'] . ($r['unit'] ? ' ' . $r['unit'] : ''), $crit));
    create_notification(
        $conn,
        (int) $order['doctor_id'],
        "CRITICAL lab value for {$order['patient_name']}" . ($order['request_no'] ? " ({$order['request_no']})" : '') . ": {$what}. Please check the patient now.",
        $order['lab_request_id'] ? 'lab-results.php?lab_request_id=' . (int) $order['lab_request_id'] : 'dashboard.php',
        'warning'
    );
    $id = (int) $order['lab_order_id'];
    $conn->query("UPDATE lab_orders SET critical_notified_at = NOW() WHERE lab_order_id = {$id}");
    return true;
}

/**
 * Mark an order released (status completed) and tell the patient and the
 * ordering doctor. $fromStatus guards against a double release. Returns
 * false when the order was no longer in $fromStatus.
 */
function lab_release_order(mysqli $conn, array $order, int $releasedBy, string $fromStatus): bool
{
    $id = (int) $order['lab_order_id'];
    $stmt = $conn->prepare("UPDATE lab_orders SET status = 'completed', completed_by = ?, completed_at = NOW() WHERE lab_order_id = ? AND status = ?");
    $stmt->bind_param('iis', $releasedBy, $id, $fromStatus);
    $stmt->execute();
    $ok = $stmt->affected_rows > 0;
    $stmt->close();
    if (!$ok) {
        return false;
    }

    // Blood typing: the patient's blood type on file follows the result.
    if (($order['test_code'] ?? '') === 'ABO') {
        $vals = [];
        foreach (lab_order_results($conn, $id) as $r) {
            $vals[mb_strtolower($r['name'])] = $r['value'];
        }
        $abo = $vals['abo group'] ?? '';
        $rh = $vals['rh (d)'] ?? '';
        if (in_array($abo, ['A', 'B', 'AB', 'O'], true) && in_array($rh, ['Positive', 'Negative'], true)) {
            $type = $abo . ($rh === 'Positive' ? '+' : '-');
            $pid = (int) $order['patient_id'];
            $stmt = $conn->prepare("UPDATE users SET blood_type = ? WHERE user_id = ?");
            $stmt->bind_param('si', $type, $pid);
            $stmt->execute();
            $stmt->close();
        }
    }

    // Confidential tests (HIV) are never named in a notification.
    $testLabel = !empty($order['is_confidential']) ? 'a laboratory test' : $order['test_name'];
    $reqId = $order['lab_request_id'] ? (int) $order['lab_request_id'] : 0;
    create_notification(
        $conn,
        (int) $order['patient_id'],
        "Your results for {$testLabel}" . ($order['request_no'] ? " ({$order['request_no']})" : '') . " are ready. You can view them in Laboratory.",
        $reqId ? 'lab-result.php?lab_request_id=' . $reqId : 'lab-orders.php'
    );
    create_notification(
        $conn,
        (int) $order['doctor_id'],
        "Lab results ready: {$testLabel} for {$order['patient_name']}.",
        $reqId ? 'lab-results.php?lab_request_id=' . $reqId : 'dashboard.php#labReview'
    );
    if (function_exists('lab_notify_if_request_complete')) {
        lab_notify_if_request_complete($conn, $id);
    }
    return true;
}

/**
 * The details list for a "Nothing to print yet" page (gm_not_found(),
 * 2026-12-17): the request number and how many of its tests are still in
 * progress, e.g. [['Lab request', 'LR-0042'], ['Status', '2 of 3 tests in progress']].
 */
function lab_request_wait_details(mysqli $conn, int $requestId): array
{
    $stmt = $conn->prepare("SELECT COUNT(*), COALESCE(SUM(status = 'completed'), 0) FROM lab_orders WHERE lab_request_id = ?");
    $stmt->bind_param('i', $requestId);
    $stmt->execute();
    [$total, $done] = array_map('intval', $stmt->get_result()->fetch_row());
    $stmt->close();
    $waiting = $total - $done;
    $status = $total === 0
        ? 'No tests on this request'
        : $waiting . ' of ' . $total . ' test' . ($total === 1 ? '' : 's') . ' in progress';
    return [['Lab request', format_lab_request_number($requestId)], ['Status', $status]];
}

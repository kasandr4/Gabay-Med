<?php
// includes/vital_ranges.php
//
// Chief Complaint & Vital Signs (2026-12-07, sql/consultation_vitals_2026-12-07.sql).
//
// The ONE place the vital-sign ranges live. vital_config() is used here by
// PHP (grading, validation, printouts, records) and is passed as JSON to
// assets/js/consultation-vitals.js (window.GM_VITALS), which grades with the
// same numbers and the same rules. Change a number here and both follow.
//
// Grading rule for temp / pulse / resp / O2 ("cuts" = [c0, c1, c2, c3]):
//   value <  c0  -> level 0      value <= c2 -> level 2 (normal)
//   value <  c1  -> level 1      value <= c3 -> level 3
//   otherwise    -> level 4
// Each level has a label, a tone (ok / warn / bad) and whether it goes in
// the red "Needs attention" bar.
//
// Age bands use the patient's age ON THE APPOINTMENT DATE:
//   under6 = under 6 years, under18 = 6-17, adult = 18+ (or age unknown).

/** Shared ranges, labels and limits. JSON-safe (goes to the browser as-is). */
function vital_config(): array
{
    $pulseRespLabels = ['Very low', 'Low', 'Normal', 'High', 'Very high'];
    $pulseRespTones  = ['bad', 'warn', 'ok', 'bad', 'bad'];
    $pulseRespAlert  = [true, false, false, false, true];

    return [
        // Fields, in display order. int = whole numbers only.
        // min/max = plausibility limits ("Check the ... value").
        'fields' => [
            'temp_c'       => ['label' => 'Temperature',       'abbr' => 'Temp',   'unit' => '°C',   'step' => 0.1, 'int' => false, 'min' => 30,  'max' => 45,  'noun' => 'temperature'],
            'pulse_rate'   => ['label' => 'Pulse Rate',        'abbr' => 'PR',     'unit' => 'bpm',  'step' => 1,   'int' => true,  'min' => 20,  'max' => 250, 'noun' => 'pulse rate'],
            'resp_rate'    => ['label' => 'Respiratory Rate',  'abbr' => 'RR',     'unit' => '/min', 'step' => 1,   'int' => true,  'min' => 5,   'max' => 80,  'noun' => 'respiratory rate'],
            'bp_systolic'  => ['label' => 'Systolic',          'abbr' => 'Sys',    'unit' => 'mmHg', 'step' => 1,   'int' => true,  'min' => 50,  'max' => 260, 'noun' => 'blood pressure'],
            'bp_diastolic' => ['label' => 'Diastolic',         'abbr' => 'Dia',    'unit' => 'mmHg', 'step' => 1,   'int' => true,  'min' => 30,  'max' => 160, 'noun' => 'blood pressure'],
            'weight_kg'    => ['label' => 'Weight',            'abbr' => 'Wt',     'unit' => 'kg',   'step' => 0.1, 'int' => false, 'min' => 0.5, 'max' => 300, 'noun' => 'weight'],
            'height_cm'    => ['label' => 'Height',            'abbr' => 'Ht',     'unit' => 'cm',   'step' => 0.1, 'int' => false, 'min' => 30,  'max' => 250, 'noun' => 'height'],
            'o2_sat'       => ['label' => 'Oxygen Saturation', 'abbr' => 'O2 Sat', 'unit' => '%',    'step' => 1,   'int' => true,  'min' => 50,  'max' => 100, 'noun' => 'oxygen saturation'],
        ],
        'graded' => [
            'temp_c' => [
                'cuts'   => ['under6' => [35, 36.5, 37.5, 38.5], 'under18' => [35, 36.5, 37.5, 38.5], 'adult' => [35, 36.5, 37.5, 38.5]],
                'labels' => ['Very low', 'Low', 'Normal', 'Slight fever', 'Fever'],
                'tones'  => ['bad', 'warn', 'ok', 'warn', 'bad'],
                'alert'  => [true, false, false, false, true],
                'normal' => ['under6' => '36.5–37.5 °C', 'under18' => '36.5–37.5 °C', 'adult' => '36.5–37.5 °C'],
            ],
            'pulse_rate' => [
                'cuts'   => ['under6' => [60, 80, 140, 170], 'under18' => [50, 70, 120, 150], 'adult' => [40, 60, 100, 130]],
                'labels' => $pulseRespLabels,
                'tones'  => $pulseRespTones,
                'alert'  => $pulseRespAlert,
                'normal' => ['under6' => '80–140 bpm', 'under18' => '70–120 bpm', 'adult' => '60–100 bpm'],
            ],
            'resp_rate' => [
                'cuts'   => ['under6' => [16, 20, 30, 40], 'under18' => [14, 18, 25, 35], 'adult' => [8, 12, 20, 28]],
                'labels' => $pulseRespLabels,
                'tones'  => $pulseRespTones,
                'alert'  => $pulseRespAlert,
                'normal' => ['under6' => '20–30 /min', 'under18' => '18–25 /min', 'adult' => '12–20 /min'],
            ],
            'o2_sat' => [
                'cuts'   => ['under6' => [90, 95, 100, 100], 'under18' => [90, 95, 100, 100], 'adult' => [90, 95, 100, 100]],
                'labels' => ['Very low', 'Low', 'Normal', 'Normal', 'Normal'],
                'tones'  => ['bad', 'warn', 'ok', 'ok', 'ok'],
                'alert'  => [true, false, false, false, false],
                'normal' => ['under6' => '95–100 %', 'under18' => '95–100 %', 'adult' => '95–100 %'],
            ],
        ],
        // Blood pressure, 18+: checked top to bottom, first match wins.
        // Under 18: "Recorded", or "Low" when systolic < child_low_sys.
        'bp' => [
            'very_high'     => [180, 120], // sys >= or dia >=  -> bad + attention
            'high'          => [140, 90],  // -> bad "High (hypertension)"
            'elevated'      => [120, 80],  // -> warn
            'low'           => [90, 60],   // sys <  or dia <   -> warn
            'child_low_sys' => 90,
            'normal'        => ['adult' => 'below 120/80 mmHg', 'child' => 'compare with age (recorded only)'],
        ],
        // BMI, 18+ (Asian cut-offs): < 18.5 / < 23 / < 25 / 25 and up.
        'bmi' => [
            'cuts'   => [18.5, 23, 25],
            'labels' => ['Underweight', 'Normal', 'Overweight', 'Obese'],
            'tones'  => ['warn', 'ok', 'warn', 'bad'],
            'normal' => '18.5–22.9 (Asian cut-offs)',
            'child'  => 'Compare on a growth chart',
        ],
        // "Not taken" reasons for the required vitals.
        'reasons' => [
            'refused'   => 'Patient refused',
            'equipment' => 'Equipment unavailable',
            'unable'    => 'Patient unable',
            'other'     => 'Other',
        ],
    ];
}

/** Age in whole years on a given date (the appointment date), or null. */
function vital_age_on(?string $birthdate, ?string $onDate): ?int
{
    if (empty($birthdate)) {
        return null;
    }
    try {
        $on = new DateTime($onDate ? date('Y-m-d', strtotime($onDate)) : 'today');
        return (new DateTime($birthdate))->diff($on)->y;
    } catch (Exception $e) {
        return null;
    }
}

/** under6 / under18 / adult. Unknown age is treated as adult. */
function vital_age_band(?int $age): string
{
    if ($age === null) {
        return 'adult';
    }
    if ($age < 6) {
        return 'under6';
    }
    return $age < 18 ? 'under18' : 'adult';
}

/** Blood pressure is required from 18 (or when the age is unknown). */
function vital_bp_required(?int $age): bool
{
    return vital_age_band($age) === 'adult';
}

/**
 * Grade temp_c / pulse_rate / resp_rate / o2_sat.
 * @return array{tone:string,label:string,alert:bool}
 */
function vital_grade(string $key, float $value, ?int $age): array
{
    $cfg = vital_config();
    $f = $cfg['fields'][$key];
    if ($value < $f['min'] || $value > $f['max']) {
        return ['tone' => 'bad', 'label' => 'Check value', 'alert' => false];
    }
    $g = $cfg['graded'][$key];
    $c = $g['cuts'][vital_age_band($age)];
    if ($value < $c[0])       $i = 0;
    elseif ($value < $c[1])   $i = 1;
    elseif ($value <= $c[2])  $i = 2;
    elseif ($value <= $c[3])  $i = 3;
    else                      $i = 4;
    return ['tone' => $g['tones'][$i], 'label' => $g['labels'][$i], 'alert' => $g['alert'][$i]];
}

/** @return array{tone:string,label:string,alert:bool} */
function vital_bp_grade(int $sys, int $dia, ?int $age): array
{
    $cfg = vital_config();
    $b = $cfg['bp'];
    $fs = $cfg['fields'];
    if ($sys < $fs['bp_systolic']['min'] || $sys > $fs['bp_systolic']['max']
        || $dia < $fs['bp_diastolic']['min'] || $dia > $fs['bp_diastolic']['max'] || $dia >= $sys) {
        return ['tone' => 'bad', 'label' => 'Check value', 'alert' => false];
    }
    if (!vital_bp_required($age)) {
        return $sys < $b['child_low_sys']
            ? ['tone' => 'warn', 'label' => 'Low', 'alert' => false]
            : ['tone' => 'ok', 'label' => 'Recorded', 'alert' => false];
    }
    if ($sys >= $b['very_high'][0] || $dia >= $b['very_high'][1]) return ['tone' => 'bad', 'label' => 'Very high', 'alert' => true];
    if ($sys >= $b['high'][0] || $dia >= $b['high'][1])           return ['tone' => 'bad', 'label' => 'High (hypertension)', 'alert' => false];
    if ($sys >= $b['elevated'][0] || $dia >= $b['elevated'][1])   return ['tone' => 'warn', 'label' => 'Elevated', 'alert' => false];
    if ($sys < $b['low'][0] || $dia < $b['low'][1])               return ['tone' => 'warn', 'label' => 'Low', 'alert' => false];
    return ['tone' => 'ok', 'label' => 'Normal', 'alert' => false];
}

/** BMI to 1 decimal, or null when weight or height is missing. */
function vital_bmi($weightKg, $heightCm): ?float
{
    if ($weightKg === null || $heightCm === null || (float) $heightCm < 30 || (float) $weightKg <= 0) {
        return null;
    }
    $m = (float) $heightCm / 100;
    return round((float) $weightKg / ($m * $m), 1);
}

/** @return array{tone:string,label:string} */
function vital_bmi_grade(float $bmi, ?int $age): array
{
    $b = vital_config()['bmi'];
    if (vital_age_band($age) !== 'adult') {
        return ['tone' => 'none', 'label' => $b['child']];
    }
    $i = $bmi < $b['cuts'][0] ? 0 : ($bmi < $b['cuts'][1] ? 1 : ($bmi < $b['cuts'][2] ? 2 : 3));
    return ['tone' => $b['tones'][$i], 'label' => $b['labels'][$i]];
}

/** "Normal: ..." text for a field at this age. */
function vital_normal_text(string $key, ?int $age): ?string
{
    $cfg = vital_config();
    if ($key === 'bp') {
        return $cfg['bp']['normal'][vital_bp_required($age) ? 'adult' : 'child'];
    }
    if ($key === 'bmi') {
        return vital_age_band($age) === 'adult' ? $cfg['bmi']['normal'] : null;
    }
    return $cfg['graded'][$key]['normal'][vital_age_band($age)] ?? null;
}

/** 38.0 -> "38.0" for temperature; 52.0 -> "52", 52.5 -> "52.5" otherwise. */
function vital_num(string $key, $value): string
{
    if ($key === 'temp_c') {
        return number_format((float) $value, 1);
    }
    $f = (float) $value;
    return floor($f) == $f ? (string) (int) $f : rtrim(rtrim(number_format($f, 1, '.', ''), '0'), '.');
}

/** Decoded vitals_not_taken (field -> reason text). */
function vital_not_taken(?string $json): array
{
    if ($json === null || $json === '') {
        return [];
    }
    $d = json_decode($json, true);
    return is_array($d) ? $d : [];
}

/** Does this consultation row carry vitals? (older ones don't) */
function vital_has_record(array $c): bool
{
    return !empty($c['vitals_recorded_at']) || ($c['chief_complaint'] ?? null) !== null;
}

/**
 * Display rows for one consultation, in paper-form order:
 * Temp / PR / RR / BP / Weight / Height / BMI / O2 Sat.
 * Each: key, label, abbr, text (value + unit, "Not taken (reason)" or ""),
 * tone (ok/warn/bad/none) and flag label - flags only when $withFlags.
 */
function vital_display_rows(array $c, ?int $age, bool $withFlags = true): array
{
    $cfg = vital_config();
    $nt = vital_not_taken($c['vitals_not_taken'] ?? null);
    $rows = [];
    $one = function (string $key) use ($c, $cfg, $nt, $age, $withFlags) {
        $f = $cfg['fields'][$key];
        $row = ['key' => $key, 'label' => $f['label'], 'abbr' => $f['abbr'], 'text' => '', 'short' => '', 'tone' => 'none', 'flag' => '', 'alert' => false];
        if (isset($nt[$key])) {
            $row['text'] = 'Not taken (' . $nt[$key] . ')';
            $row['short'] = 'not taken';
        } elseif (($c[$key] ?? null) !== null) {
            $n = vital_num($key, $c[$key]);
            $row['text'] = $n . ($f['unit'] === '%' ? '%' : ' ' . $f['unit']);
            $row['short'] = $n . ($f['unit'] === '%' ? '%' : ($key === 'temp_c' || $key === 'weight_kg' || $key === 'height_cm' ? ' ' . $f['unit'] : ''));
            if ($withFlags && isset($cfg['graded'][$key])) {
                $g = vital_grade($key, (float) $c[$key], $age);
                $row['tone'] = $g['tone'];
                $row['flag'] = $g['label'];
                $row['alert'] = $g['alert'];
            }
        }
        return $row;
    };

    $rows[] = $one('temp_c');
    $rows[] = $one('pulse_rate');
    $rows[] = $one('resp_rate');

    $bp = ['key' => 'bp', 'label' => 'Blood Pressure', 'abbr' => 'BP', 'text' => '', 'short' => '', 'tone' => 'none', 'flag' => '', 'alert' => false];
    if (isset($nt['bp'])) {
        $bp['text'] = 'Not taken (' . $nt['bp'] . ')';
        $bp['short'] = 'not taken';
    } elseif (($c['bp_systolic'] ?? null) !== null && ($c['bp_diastolic'] ?? null) !== null) {
        $bp['short'] = (int) $c['bp_systolic'] . '/' . (int) $c['bp_diastolic'];
        $bp['text'] = $bp['short'] . ' mmHg';
        if ($withFlags) {
            $g = vital_bp_grade((int) $c['bp_systolic'], (int) $c['bp_diastolic'], $age);
            $bp['tone'] = $g['tone'];
            $bp['flag'] = $g['label'];
            $bp['alert'] = $g['alert'];
        }
    }
    $rows[] = $bp;

    $rows[] = $one('weight_kg');
    $rows[] = $one('height_cm');

    $bmiRow = ['key' => 'bmi', 'label' => 'Body Mass Index', 'abbr' => 'BMI', 'text' => '', 'short' => '', 'tone' => 'none', 'flag' => '', 'alert' => false];
    $bmi = vital_bmi($c['weight_kg'] ?? null, $c['height_cm'] ?? null);
    if ($bmi !== null) {
        $bmiRow['text'] = $bmiRow['short'] = number_format($bmi, 1);
        if ($withFlags) {
            $g = vital_bmi_grade($bmi, $age);
            $bmiRow['tone'] = $g['tone'];
            $bmiRow['flag'] = $g['label'];
        }
    }
    $rows[] = $bmiRow;

    $rows[] = $one('o2_sat');
    return $rows;
}

/**
 * Compact one-line parts for record tables:
 * [['t' => 'Temp 38.7 °C', 'tone' => 'bad', 'title' => 'Fever'], ...]
 * Only the vitals that were taken or marked not taken.
 */
function vital_compact_parts(array $c, ?int $age, bool $withFlags = true): array
{
    $parts = [];
    foreach (vital_display_rows($c, $age, $withFlags) as $r) {
        if ($r['short'] === '') {
            continue;
        }
        $parts[] = [
            't' => $r['abbr'] . ' ' . $r['short'],
            'tone' => in_array($r['tone'], ['warn', 'bad'], true) ? $r['tone'] : null,
            'title' => $r['flag'] !== '' ? $r['flag'] : null,
        ];
    }
    return $parts;
}

/**
 * Rich value for the records drawer (assets/js/admin-list.js "lines"):
 * line 1 = chief complaint, line 2 = compact vitals with amber/red flags.
 * Older consultations: "Not recorded".
 */
function vital_drawer_value(array $c, ?int $age): array
{
    if (!vital_has_record($c)) {
        return ['lines' => [[['t' => 'Not recorded', 'tone' => 'muted']]]];
    }
    $lines = [];
    if (($c['chief_complaint'] ?? '') !== '') {
        $lines[] = [['t' => 'CC: ' . $c['chief_complaint']]];
    }
    $parts = vital_compact_parts($c, $age, true);
    $lines[] = $parts ?: [['t' => 'No vital signs entered', 'tone' => 'muted']];
    return ['lines' => $lines];
}

/** "Temp 36.8 °C · PR 78 · RR 16 · BP 110/70 · Wt 52 kg · Ht 158 cm · O2 98%" (no flags). */
function vital_plain_line(array $c): string
{
    $out = [];
    foreach (vital_display_rows($c, null, false) as $r) {
        if ($r['key'] === 'bmi' || $r['short'] === '' || $r['short'] === 'not taken') {
            continue;
        }
        $out[] = ($r['key'] === 'o2_sat' ? 'O2 ' : $r['abbr'] . ' ') . $r['short'];
    }
    return implode(' · ', $out);
}

/**
 * Turns the booked symptom text into a chief complaint: one item per
 * picked symptom ("; "-separated), Filipino part in brackets removed,
 * "Child has " dropped. "Other ..." / "None of these fit ..." picks are
 * replaced by the patient's own words when they gave them.
 */
function vital_cc_from_booking(?string $symptoms, ?string $ownWords): string
{
    $items = [];
    $own = trim((string) $ownWords);
    $usedOwn = false;
    foreach (preg_split('/\s*;\s*/', (string) $symptoms) as $item) {
        $t = trim(preg_replace('/\s*\([^)]*\)/u', '', $item));
        $t = preg_replace('/^Child has\s+/i', '', $t);
        if ($t === '') {
            continue;
        }
        if (preg_match('/^(Other\b|None of these fit)/i', $t)) {
            if ($own !== '' && !$usedOwn) {
                $items[] = $own;
                $usedOwn = true;
            } elseif ($own === '') {
                $items[] = $t;
            }
            continue;
        }
        $items[] = $t;
    }
    $cc = implode('; ', $items);
    if ($cc === '' && $own !== '') {
        $cc = $own;
    }
    $cc = mb_strtoupper(mb_substr($cc, 0, 1)) . mb_substr($cc, 1);
    return mb_substr($cc, 0, 500);
}

/**
 * Server-side check of the posted card (consultation-process.php).
 *
 * Required: chief complaint, temperature, weight, and blood pressure from
 * 18 years old - each a value OR "Not taken" + a reason. Optional: pulse,
 * respiratory rate, height, O2 sat. Every entered value must be within the
 * plausibility limits; pulse, resp, BP and O2 must be whole numbers.
 *
 * @return array{values: array, not_taken: array, errors: array<string,string>}
 *   values: column => value (string for decimals, int, or null)
 *   errors: field => message (fields: chief_complaint, temp_c, pulse_rate,
 *           resp_rate, bp, weight_kg, height_cm, o2_sat)
 */
function vital_validate(array $post, ?int $age): array
{
    $cfg = vital_config();
    $fields = $cfg['fields'];
    $errors = [];
    $values = [];
    $notTaken = [];

    $cc = trim((string) ($post['chief_complaint'] ?? ''));
    if ($cc === '') {
        $errors['chief_complaint'] = 'Enter the chief complaint.';
    } elseif (mb_strlen($cc) > 500) {
        $errors['chief_complaint'] = 'The chief complaint can be up to 500 characters.';
    }
    $values['chief_complaint'] = $cc;

    $ntPost = is_array($post['nt'] ?? null) ? $post['nt'] : [];
    $reasonPost = is_array($post['nt_reason'] ?? null) ? $post['nt_reason'] : [];
    $otherPost = is_array($post['nt_other'] ?? null) ? $post['nt_other'] : [];

    // "Not taken" + reason, for a required vital. Returns the reason text,
    // '' if not ticked, or null after recording an error.
    $notTakenReason = function (string $key, string $noun) use ($ntPost, $reasonPost, $otherPost, $cfg, &$errors) {
        if (empty($ntPost[$key])) {
            return '';
        }
        $r = (string) ($reasonPost[$key] ?? '');
        if (!isset($cfg['reasons'][$r])) {
            $errors[$key] = "Choose why the {$noun} was not taken.";
            return null;
        }
        if ($r === 'other') {
            $txt = trim((string) ($otherPost[$key] ?? ''));
            if ($txt === '') {
                $errors[$key] = "Type the reason the {$noun} was not taken.";
                return null;
            }
            if (mb_strlen($txt) > 100) {
                $errors[$key] = 'The reason can be up to 100 characters.';
                return null;
            }
            return $txt;
        }
        return $cfg['reasons'][$r];
    };

    // One number. Returns [ok, value].
    $number = function (string $key) use ($post, $fields) {
        $raw = trim((string) ($post[$key] ?? ''));
        if ($raw === '') {
            return [true, null];
        }
        $f = $fields[$key];
        $pattern = $f['int'] ? '/^\d{1,3}$/' : '/^\d{1,3}(\.\d{1,2})?$/';
        if (!preg_match($pattern, $raw)) {
            return [false, null];
        }
        $v = $f['int'] ? (int) $raw : round((float) $raw, 1);
        if ($v < $f['min'] || $v > $f['max']) {
            return [false, null];
        }
        return [true, $f['int'] ? $v : number_format($v, 1, '.', '')];
    };
    $rangeMsg = function (string $key) use ($fields) {
        $f = $fields[$key];
        $min = vital_num($key === 'temp_c' ? 'x' : $key, $f['min']);
        return "Check the {$f['noun']} value (" . ($f['int'] ? 'whole number, ' : '') . "{$min}–{$f['max']} {$f['unit']}).";
    };

    $required = ['temp_c' => true, 'weight_kg' => true, 'pulse_rate' => false, 'resp_rate' => false, 'height_cm' => false, 'o2_sat' => false];
    foreach ($required as $key => $isRequired) {
        $values[$key] = null;
        $noun = $fields[$key]['noun'];
        if ($isRequired) {
            $reason = $notTakenReason($key, $noun);
            if ($reason === null) {
                continue;
            }
            if ($reason !== '') {
                $notTaken[$key] = $reason;
                continue;
            }
        }
        [$ok, $v] = $number($key);
        if (!$ok) {
            $errors[$key] = $rangeMsg($key);
        } elseif ($v === null && $isRequired) {
            $errors[$key] = "Enter the {$noun}, or tick Not taken and give a reason.";
        } else {
            $values[$key] = $v;
        }
    }

    // Blood pressure.
    $values['bp_systolic'] = null;
    $values['bp_diastolic'] = null;
    $bpRequired = vital_bp_required($age);
    $bpReason = $bpRequired ? $notTakenReason('bp', 'blood pressure') : '';
    if ($bpReason !== null && $bpReason !== '') {
        $notTaken['bp'] = $bpReason;
    } elseif ($bpReason === '') {
        [$okS, $sys] = $number('bp_systolic');
        [$okD, $dia] = $number('bp_diastolic');
        $rawS = trim((string) ($post['bp_systolic'] ?? ''));
        $rawD = trim((string) ($post['bp_diastolic'] ?? ''));
        if (!$okS || !$okD) {
            $errors['bp'] = 'Check the blood pressure value (whole numbers, upper 50–260, lower 30–160 mmHg).';
        } elseif ($rawS === '' && $rawD === '') {
            if ($bpRequired) {
                $errors['bp'] = 'Enter the blood pressure, or tick Not taken and give a reason.';
            }
        } elseif ($rawS === '' || $rawD === '') {
            $errors['bp'] = 'Enter both blood pressure numbers.';
        } elseif ($dia >= $sys) {
            $errors['bp'] = 'Check the blood pressure value (the lower number must be below the upper number).';
        } else {
            $values['bp_systolic'] = $sys;
            $values['bp_diastolic'] = $dia;
        }
    }

    return ['values' => $values, 'not_taken' => $notTaken, 'errors' => $errors];
}

/**
 * Patient's latest consultation with at least one vital-sign reading
 * (not only "Not taken"), for the "Last recorded" line.
 * @return array|null consultation row + created_at
 */
function vital_last_recorded(mysqli $conn, int $patientId): ?array
{
    $stmt = $conn->prepare(
        "SELECT chief_complaint, temp_c, pulse_rate, resp_rate, bp_systolic, bp_diastolic,
                weight_kg, height_cm, o2_sat, vitals_not_taken, vitals_recorded_at, created_at
         FROM consultations
         WHERE patient_id = ? AND vitals_recorded_at IS NOT NULL
           AND (temp_c IS NOT NULL OR pulse_rate IS NOT NULL OR resp_rate IS NOT NULL OR bp_systolic IS NOT NULL
                OR weight_kg IS NOT NULL OR height_cm IS NOT NULL OR o2_sat IS NOT NULL)
         ORDER BY vitals_recorded_at DESC, consultation_id DESC
         LIMIT 1"
    );
    $stmt->bind_param('i', $patientId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

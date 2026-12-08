<?php
// includes/lab_result_print.php
// The printed laboratory result (2026-10-14, 056_lab_results.sql), shared
// by the Laboratory, Doctor, Patient and Admin portals so all of them print
// the same sheet. One sheet (page) per test (DOH AO 2021-0037: every report
// carries the name, license number and signature of the medical
// technologist who performed it and of the pathologist).
//
// 2026-12-08 - OMCDH's own result sheets (docs/omcdh-lab-forms/, migration
// sql/lab_result_forms_omcdh_2026-12-08.sql):
//   * header: hospital logo, ORIENTAL MINDORO CENTRAL DISTRICT HOSPITAL, the
//     laboratory's address, name and email (includes/hospital_info.php);
//   * patient block: Patient's Name (LAST, FIRST MIDDLE), Sample ID at the
//     right, Station/Ward, Age "24Y 8M 2D", Gender, Date of Birth
//     "05-Apr-02", Requesting Physician;
//   * grey title bar from lab_tests.result_title ("URINALYSIS RESULT"),
//     else "<TEST NAME> RESULT";
//   * body by lab_tests.print_layout:
//       cbc         two columns - main values | OTHERS (MCV, MCH, MCHC),
//                   Results with a red H / L, Reference Range with the unit
//       urinalysis  Macroscopic + Chemical (two columns) | Microscopic
//       fecalysis   Color, Consistency, Result (findings) | RBC, WBC, ...
//       chemistry   TEST | FULL NAME | RESULT | UNIT | REMARKS | REF. RANGE,
//                   Remarks HIGH / LOW / NORMAL
//       screening   Result: / Method:
//       standard    the results table every other test uses
//   * footer: Time, Date ("Monday, 7 December 2026"), Remarks; the medical
//     technologist (who entered the result) with Lic. No. at the left and
//     the pathologist (hospital_info) at the right; the CBC adds Date
//     released, Time analyzed and Time released.
// The CSS page footer (note | Page X of Y | request no. and patient) stays
// on every printed page.
//
// Signature lines are signed by hand on the printed copy; the on-screen
// verification is the system's record. A legally valid digital signature
// (PNPKI) is out of scope and noted on the sheet.

require_once __DIR__ . '/lab_results.php';
require_once __DIR__ . '/hospital_info.php';

const LAB_PRINT_HOSPITAL = [
    'name'    => 'Oriental Mindoro Central District Hospital',
    'short'   => 'OMCDH',
    'address' => '', // e.g. 'Barangay ..., [Municipality], Oriental Mindoro'
    'contact' => '', // e.g. 'Tel. (043) ... · omcdh@example.gov.ph'
];

/** The hospital's round logo when it is in assets/img, else the provincial seal. */
const LAB_RESULT_LOGO = 'assets/img/omcdh-logo.png';
const LAB_RESULT_LOGO_FALLBACK = 'assets/img/omcdh-seal.jpg';

/** Who is printing, for "Printed ... by ...". */
function lab_print_by(): string
{
    $name = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
    $role = $_SESSION['role'] ?? '';
    if ($role === 'doctor') {
        return $name !== '' ? 'Dr. ' . $name : 'Doctor';
    }
    if ($role === 'laboratory') {
        return $name !== '' ? $name . ', Laboratory' : 'Laboratory';
    }
    if ($role === 'patient') {
        return $name !== '' ? $name . ' (patient portal)' : 'Patient portal';
    }
    return $name !== '' ? $name : 'GabayMed';
}

/** Letterhead + stripes + title strip (referral slip). */
function lab_letterhead_html(string $title, string $factsHtml): string
{
    $hosp = LAB_PRINT_HOSPITAL;
    if (trim($hosp['address']) === '') {
        $hosp['address'] = hospital_info()['address'];
    }
    $contact = implode(' · ', array_filter([$hosp['address'], $hosp['contact']], fn($v) => trim($v) !== ''));
    return '<header><div class="lp-lh">'
        . '<img class="lp-seal" src="../assets/img/omcdh-seal.jpg" alt="Official seal of the Province of Oriental Mindoro">'
        . '<div class="lp-text"><span class="lp-gov">Republic of the Philippines &middot; Province of Oriental Mindoro</span>'
        . '<p class="lp-name">' . htmlspecialchars($hosp['name']) . '</p>'
        . ($contact !== '' ? '<span class="lp-contact">' . htmlspecialchars($contact) . '</span>' : '')
        . '<span class="lp-gov">Department of Laboratory</span></div>'
        . '<div class="lp-generated"><span>Printed <strong>' . date('F j, Y g:i A') . '</strong></span><span>by <strong>' . htmlspecialchars(lab_print_by()) . '</strong></span></div>'
        . '</div>'
        . '<div class="lp-stripes" aria-hidden="true"><span class="s-green"></span><span class="s-red"></span><span class="s-gold"></span></div>'
        . '<div class="lp-title"><h1>' . htmlspecialchars($title) . '</h1><span class="facts">' . $factsHtml . '</span></div>'
        . '</header>';
}

/** On-screen footer under a sheet (in print the page margin boxes draw it). */
function lab_sheet_footer_html(string $note, string $right): string
{
    return '<footer class="lp-foot"><span>' . htmlspecialchars($note) . '</span><span class="page">OMCDH</span><span class="right">' . htmlspecialchars($right) . '</span></footer>';
}

/** Footer note used on screen and on every printed page. */
const LAB_PRINT_NOTE = 'System-generated result from OMCDH.';

// ---------------------------------------------------------------------------
// OMCDH result sheet (2026-12-08)
// ---------------------------------------------------------------------------

/** Upper case, multibyte-safe. */
function lab_up(?string $s): string
{
    return mb_strtoupper(trim((string) $s), 'UTF-8');
}

/** "SANTOS, JUAN DELA CRUZ" (Last, First Middle). */
function lab_print_patient_name(array $o): string
{
    $first = trim(($o['patient_first'] ?? '') . ' ' . ($o['patient_middle'] ?? ''));
    return lab_up(trim(($o['patient_last'] ?? '') . ', ' . $first, ', '));
}

/** Station/Ward: the confinement's room, IN PATIENT, or OUT PATIENT. */
function lab_print_station(array $o): string
{
    if (!empty($o['confinement_room'])) {
        return lab_up($o['confinement_room']);
    }
    return !empty($o['is_inpatient']) ? 'IN PATIENT' : 'OUT PATIENT';
}

/** "JUAN SANTOS, MD". */
function lab_print_physician(array $o): string
{
    $n = trim(($o['doctor_first'] ?? '') . ' ' . ($o['doctor_last'] ?? ''));
    return $n === '' ? '' : lab_up($n) . ', MD';
}

/** Value with the red H / L of the CBC sheet. */
function lab_print_value_flag(array $r): string
{
    $v = (string) ($r['value'] ?? '');
    if ($v === '') {
        return '';
    }
    $mark = ['H' => 'H', 'HH' => 'HH', 'L' => 'L', 'LL' => 'LL'][$r['flag'] ?? ''] ?? '';
    return htmlspecialchars($v) . ($mark !== '' ? '<span class="lo-hl">' . $mark . '</span>' : '');
}

/**
 * Reference range as OMCDH prints it, without trailing zeros: "35 - 47",
 * "0 - 0.03" (from the saved low / high; else the saved text).
 */
function lab_print_ref(array $r): string
{
    $lo = $r['ref_low'] ?? null;
    $hi = $r['ref_high'] ?? null;
    if ($lo !== null && $hi !== null) {
        return lab_num($lo) . ' - ' . lab_num($hi);
    }
    if ($hi !== null) {
        return '< ' . lab_num($hi);
    }
    if ($lo !== null) {
        return '> ' . lab_num($lo);
    }
    return str_replace(' – ', ' - ', trim((string) ($r['ref_text'] ?? '')));
}

/** Reference range with its unit: "120 - 153 g/L". */
function lab_print_range(array $r): string
{
    $ref = lab_print_ref($r);
    if ($ref === '') {
        return '';
    }
    return htmlspecialchars($ref) . (!empty($r['unit']) ? ' <span class="lo-unit">' . lab_unit_html($r['unit']) . '</span>' : '');
}

/** "Label: VALUE unit" lines (urinalysis / fecalysis). */
function lab_print_pairs(array $rows, bool $units = true): string
{
    $h = '<table class="lo-pairs">';
    foreach ($rows as $r) {
        $h .= '<tr><th>' . htmlspecialchars($r['name']) . ':</th><td class="v">' . htmlspecialchars((string) $r['value']) . '</td>'
            . ($units ? '<td class="u">' . lab_unit_html($r['unit'] ?? '') . '</td>' : '') . '</tr>';
    }
    return $h . '</table>';
}

/** Rows grouped by group_label, in order: [label => rows]. */
function lab_print_groups(array $rows): array
{
    $g = [];
    foreach ($rows as $r) {
        $g[(string) ($r['group_label'] ?? '')][] = $r;
    }
    return $g;
}

function lab_print_body_cbc(array $rows): string
{
    $main = $others = [];
    foreach ($rows as $r) {
        if (mb_strtolower((string) $r['group_label']) === 'others') {
            $others[] = $r;
        } else {
            $main[] = $r;
        }
    }
    $table = function (string $head, array $list): string {
        $h = '<table class="lo-cbc"><thead><tr><th>' . $head . '</th><th>Results</th><th>Reference range</th></tr></thead><tbody>';
        foreach ($list as $r) {
            $h .= '<tr><td class="n">' . htmlspecialchars(lab_up($r['name'])) . '</td><td class="r">' . lab_print_value_flag($r) . '</td><td class="rr">' . lab_print_range($r) . '</td></tr>';
        }
        return $h . '</tbody></table>';
    };
    return '<div class="lo-cols lo-cbc-cols"><div>' . $table('Test', $main) . '</div><div>' . $table('Others', $others) . '</div></div>';
}

function lab_print_body_urinalysis(array $rows): string
{
    $left = $right = '';
    foreach (lab_print_groups($rows) as $label => $list) {
        $list = array_values(array_filter($list, fn($r) => $r['value'] !== '' || $r['input_type'] !== 'text' || mb_strtolower($r['name']) === 'others'));
        $head = $label !== '' ? '<p class="lo-grp">' . htmlspecialchars(lab_up($label)) . ':</p>' : '';
        if (preg_match('/micro/i', $label) && !preg_match('/macro/i', $label)) {
            $right .= $head . lab_print_pairs($list);
            continue;
        }
        $hasUnits = (bool) array_filter($list, fn($r) => !empty($r['unit']));
        if (preg_match('/chem/i', $label) && count($list) > 4) {
            $half = (int) ceil(count($list) / 2);
            $left .= $head . '<div class="lo-cols tight"><div>' . lab_print_pairs(array_slice($list, 0, $half), $hasUnits) . '</div><div>' . lab_print_pairs(array_slice($list, $half), $hasUnits) . '</div></div>';
        } else {
            $left .= $head . lab_print_pairs($list, $hasUnits);
        }
    }
    return '<div class="lo-cols lo-ua"><div>' . $left . '</div><div>' . $right . '</div></div>';
}

function lab_print_body_fecalysis(array $rows): string
{
    $left = $right = [];
    $findings = '';
    foreach ($rows as $r) {
        if ($r['input_type'] === 'longtext') {
            $findings .= '<p class="lo-grp plain">' . htmlspecialchars($r['name']) . ':</p><div class="lo-findings">' . nl2br(htmlspecialchars((string) $r['value'])) . '</div>';
        } elseif (!empty($r['unit'])) {
            $right[] = $r;
        } elseif ($r['value'] !== '' || $r['input_type'] !== 'text') {
            $left[] = $r;
        }
    }
    return '<div class="lo-cols lo-fa"><div>' . lab_print_pairs($left, false) . $findings . '</div><div>' . lab_print_pairs($right) . '</div></div>';
}

function lab_print_body_chemistry(array $o, array $rows): string
{
    $rows = array_values(array_filter($rows, fn($r) => $r['input_type'] !== 'text' || $r['value'] !== ''));
    $code = trim((string) ($o['print_code'] ?: $o['test_code'] ?: ''));
    $h = '<table class="lo-chem"><thead><tr><th>Test</th><th>Full name</th><th>Result</th><th>Unit</th><th>Remarks</th><th>Ref. range</th></tr></thead><tbody>';
    foreach ($rows as $i => $r) {
        $test = count($rows) === 1 || $i === 0 ? $code : '';
        $h .= '<tr><td class="c">' . htmlspecialchars(lab_up($test)) . '</td><td>' . htmlspecialchars(lab_up($r['name'])) . '</td>'
            . '<td class="r">' . htmlspecialchars((string) $r['value']) . '</td><td>' . lab_unit_html($r['unit'] ?? '') . '</td>'
            . '<td class="rem">' . lab_chem_remark($r) . '</td><td>' . htmlspecialchars(lab_print_ref($r)) . '</td></tr>';
    }
    return $h . '</tbody></table>';
}

function lab_print_body_screening(array $o, array $rows): string
{
    $result = null;
    $extra = [];
    foreach ($rows as $r) {
        if ($result === null && $r['input_type'] === 'choice') {
            $result = $r;
        } elseif ((string) $r['value'] !== '') {
            $extra[] = $r;
        }
    }
    $method = trim((string) ($o['result_method'] ?: $o['default_method']));
    $h = '<table class="lo-screen">';
    $h .= '<tr><th>Result:</th><td class="big">' . htmlspecialchars(lab_up($result['value'] ?? '')) . '</td></tr>';
    if ($method !== '') {
        $h .= '<tr><th>Method:</th><td>' . htmlspecialchars($method) . '</td></tr>';
    }
    foreach ($extra as $r) {
        $h .= '<tr><th>' . htmlspecialchars($r['name']) . ':</th><td>' . htmlspecialchars((string) $r['value']) . '</td></tr>';
    }
    return $h . '</table>';
}

/** One printed result sheet for a RELEASED order. */
function lab_print_sheet_html(mysqli $conn, array $o): string
{
    $info = hospital_info();
    $rows = lab_order_results($conn, (int) $o['lab_order_id']);
    $isOutside = !empty($o['referred_at']);
    $isImaging = ($o['section_code'] ?? '') === 'IMAGING' || (isset($o['needs_verification']) && (int) $o['needs_verification'] === 0);
    $layout = $rows && !$isOutside ? (string) ($o['print_layout'] ?? 'standard') : 'standard';
    $releasedTs = $o['completed_at'] ? strtotime($o['completed_at']) : null;

    if ($isOutside) {
        $title = 'LABORATORY RESULT (REFERRED OUT)';
    } elseif ($isImaging) {
        $title = 'DIAGNOSTIC REPORT';
    } else {
        $title = trim((string) ($o['result_title'] ?? '')) ?: lab_up($o['test_name']) . ' RESULT';
    }

    $logo = is_file(dirname(__DIR__) . '/' . LAB_RESULT_LOGO) ? LAB_RESULT_LOGO : LAB_RESULT_LOGO_FALLBACK;
    $h = '<section class="lab-print lo-sheet lo-' . htmlspecialchars($layout) . '">';
    $h .= '<header class="lo-head"><img class="lo-logo" src="../' . $logo . '" alt="' . htmlspecialchars($info['short']) . ' logo">'
        . '<div><p class="lo-hosp">' . htmlspecialchars(lab_up($info['name'])) . '</p>'
        . '<span>' . htmlspecialchars($info['lab_address'] ?? $info['address']) . '</span>'
        . '<span>' . htmlspecialchars($info['lab_name'] ?? 'Clinical Laboratory') . '</span>'
        . '<span>' . htmlspecialchars($info['lab_email'] ?? '') . '</span></div></header>';

    // Patient block
    $dob = $o['birthdate'] && strtotime($o['birthdate']) ? date('d-M-y', strtotime($o['birthdate'])) : '';
    $h .= '<div class="lo-patient">'
        . '<div class="lo-pname"><small>Patient\'s Name (Last, First Middle Name):</small><b>' . htmlspecialchars(lab_print_patient_name($o)) . '</b></div>'
        . '<div class="lo-sid"><small>Sample ID:</small><b>' . htmlspecialchars((string) ($o['sample_id'] ?? '')) . '</b></div>'
        . '<div><small>Station/Ward:</small>' . htmlspecialchars(lab_print_station($o)) . '</div>'
        . '<div><small>Age:</small>' . htmlspecialchars(lab_age_ymd($o['birthdate'], $o['completed_at'] ?: null)) . '</div>'
        . '<div><small>Gender:</small>' . htmlspecialchars(lab_up($o['sex'] ?? '')) . '</div>'
        . '<div><small>Date of Birth:</small>' . htmlspecialchars($dob) . '</div>'
        . '<div class="lo-doc"><small>Requesting Physician:</small>' . htmlspecialchars(lab_print_physician($o)) . '</div>'
        . '</div>';
    $guardian = lab_guardian_line($conn, $o);
    if ($guardian) {
        $h .= '<p class="lo-guardian">Parent / guardian: ' . htmlspecialchars($guardian) . '</p>';
    }
    $h .= '<div class="lo-title">' . htmlspecialchars($title) . '</div>';

    // Body
    $h .= '<div class="lo-body">';
    if (!$rows) {
        $h .= $isOutside
            ? '<p>Performed at <b>' . htmlspecialchars($o['referred_to'] ?? 'an outside laboratory') . '</b>. The outside laboratory\'s signed result is attached to the patient\'s record.</p>'
            : '<p>Result attached to the patient\'s record.</p>';
    } else {
        switch ($layout) {
            case 'cbc':
                $h .= lab_print_body_cbc($rows);
                break;
            case 'urinalysis':
                $h .= lab_print_body_urinalysis($rows);
                break;
            case 'fecalysis':
                $h .= lab_print_body_fecalysis($rows);
                break;
            case 'chemistry':
                $h .= lab_print_body_chemistry($o, $rows);
                break;
            case 'screening':
                $h .= lab_print_body_screening($o, $rows);
                break;
            default:
                $h .= lab_results_table_html($rows);
                $method = trim((string) ($o['result_method'] ?? ''));
                if ($method !== '') {
                    $h .= '<p class="lo-method"><b>Method:</b> ' . htmlspecialchars($method) . '</p>';
                }
        }
    }
    $h .= '</div>';

    // Footer: Time / Date / Remarks
    $h .= '<div class="lo-foot">'
        . '<div class="lo-when"><div><small>Time:</small>' . ($releasedTs ? date('g:i A', $releasedTs) : '') . '</div>'
        . '<div><small>Date:</small><b>' . ($releasedTs ? date('l, j F Y', $releasedTs) : '') . '</b></div></div>'
        . '<div class="lo-remarks"><small>Remarks:</small><b>' . nl2br(htmlspecialchars((string) ($o['result_remarks'] ?? ''))) . '</b></div>';
    if ($layout === 'cbc') {
        $analyzed = $o['analyzed_at'] ?: $o['entered_at'];
        $h .= '<div class="lo-cbc-times"><div><small>Date released:</small>' . ($releasedTs ? date('M d, Y', $releasedTs) : '') . '</div>'
            . '<div><small>Time analyzed:</small>' . ($analyzed ? date('g:i A', strtotime($analyzed)) : '') . '</div>'
            . '<div><small>Time released:</small>' . ($releasedTs ? date('g:i A', $releasedTs) : '') . '</div></div>';
    }
    $h .= '</div>';

    // Signatures
    $mt = $o['entered_name'] ? htmlspecialchars(lab_up($o['entered_name'])) : '&nbsp;';
    $mtLic = htmlspecialchars((string) ($o['entered_prc'] ?? ''));
    if ($isOutside) {
        $right = '<b>' . htmlspecialchars(lab_up($o['referred_to'] ?? '')) . '</b><span>Performed at (see attached signed result)</span>';
        $leftRole = 'Uploaded by';
    } elseif ($isImaging) {
        $right = '<b>&nbsp;</b><span>Radiologist / reading physician (see attached signed reading)</span>';
        $leftRole = 'Entered by';
    } else {
        $right = '<b>' . htmlspecialchars($info['pathologist_name'] ?? '') . '</b><span>Pathologist &nbsp; Lic. No.: ' . htmlspecialchars($info['pathologist_license'] ?? '') . '</span>';
        $leftRole = lab_position_label($o['entered_position'] ?? 'medtech');
    }
    $h .= '<div class="lo-sig"><div><b>' . $mt . '</b><span>Lic. No.: ' . $mtLic . '</span><span>' . htmlspecialchars($leftRole) . '</span></div><div>' . $right . '</div></div>';
    $h .= '<p class="lo-note">Signature lines are signed by hand on the printed copy. The on-screen verification is the system\'s record (not a PNPKI digital signature).</p>';
    $h .= lab_sheet_footer_html(LAB_PRINT_NOTE, lab_print_footer_right($o));
    return $h . '</section>';
}

/** Referral slip for a test sent to another laboratory. */
function lab_referral_slip_html(mysqli $conn, array $o): string
{
    $age = lab_age_sex_label($o['birthdate'], $o['sex']);
    $facts = htmlspecialchars($o['section_name'] ?? 'Laboratory')
        . ' &middot; Request No. <strong>' . htmlspecialchars($o['request_no'] ?? '—') . '</strong>'
        . ' &middot; Referred <strong>' . date('M j, Y', strtotime($o['referred_at'] ?: 'now')) . '</strong>';
    $h = '<section class="lab-print">' . lab_letterhead_html('Laboratory Referral', $facts) . '<div class="lp-body">';
    $h .= '<table class="meta" style="margin:0 0 12px">';
    $h .= '<tr><td><b>Name:</b> ' . htmlspecialchars($o['patient_name']) . '</td><td><b>Age/Sex:</b> ' . htmlspecialchars($age ?: '—') . '</td><td><b>Request No.:</b> ' . htmlspecialchars($o['request_no'] ?? '—') . '</td></tr>';
    $h .= '<tr><td><b>Requested by:</b> ' . htmlspecialchars($o['doctor_name']) . '</td><td><b>Date:</b> ' . date('M j, Y', strtotime($o['referred_at'] ?: 'now')) . '</td><td><b>Specimen:</b> ' . htmlspecialchars($o['specimen'] ?: ($o['default_specimen'] ?? '—')) . '</td></tr>';
    $h .= '</table>';
    $h .= '<table class="lp-table"><thead><tr><th>Test referred</th><th>Referred to</th><th>Doctor\'s note</th></tr></thead><tbody><tr><td>' . htmlspecialchars($o['test_name'])
        . '</td><td>' . htmlspecialchars($o['referred_to'] ?? '') . '</td><td>' . htmlspecialchars($o['notes'] ?? '—') . '</td></tr></tbody></table>';
    $h .= '<p style="font-size:12.5px;margin-top:14px">Please return the signed result with the request number <b>' . htmlspecialchars($o['request_no'] ?? '') . '</b> so it can be attached to the patient\'s record.</p>';
    $h .= '<div class="lab-sig"><div>&nbsp;<br><small>Referred by (Laboratory)</small></div><div>&nbsp;<br><small>Received by (receiving laboratory) / date</small></div></div>';
    $h .= '</div>' . lab_sheet_footer_html('Laboratory referral from OMCDH.', lab_print_footer_right($o));
    return $h . '</section>';
}

/** Right-hand footer text: "LR-0002 · Juan Santos". */
function lab_print_footer_right(array $o): string
{
    return trim(($o['request_no'] ?? '') . ' · ' . $o['patient_name'], ' ·');
}

/** A PHP string as a CSS string literal (for the page margin boxes). */
function lab_css_str(string $s): string
{
    $s = str_replace(['\\', '"', "\n", "\r", '<'], ['\\\\', '\\"', ' ', ' ', '\\3C '], $s);
    return '"' . $s . '"';
}

/**
 * A complete print page around one or more sheets. $footerRight is shown at
 * the bottom right of every printed page (request no. and patient).
 */
function lab_print_page(string $title, string $sheets, ?string $backHref = null, string $footerRight = '', string $note = LAB_PRINT_NOTE): void
{
    $css = '../assets/css/lab-results.css?v=' . @filemtime(__DIR__ . '/../assets/css/lab-results.css');
    $box = 'font: 8.5pt "Segoe UI", Tahoma, sans-serif; color: #3d4650; vertical-align: top; padding-top: 2mm; border-top: 1px solid #1d5c34;';
    $page = '@page { size: A4 portrait; margin: 12mm 12mm 16mm;'
        . ' @bottom-left { content: ' . lab_css_str($note) . '; ' . $box . ' width: 42%; }'
        . ' @bottom-center { content: "Page " counter(page) " of " counter(pages); ' . str_replace('font: 8.5pt', 'font: bold 8.5pt', $box) . ' color: #1a1f24; width: 16%; text-align: center; }'
        . ' @bottom-right { content: ' . lab_css_str($footerRight) . '; ' . $box . ' text-align: right; width: 42%; } }';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<title>' . htmlspecialchars($title) . '</title><link rel="stylesheet" href="' . $css . '">'
        . '<style>body{margin:0;background:#eef2ef;font-family:"Segoe UI",Arial,sans-serif;padding:0 12px 12px}' . $page . '</style></head><body>'
        . '<div class="lab-print-bar">' . ($backHref ? '<a class="lab-btn" href="' . htmlspecialchars($backHref) . '">Back</a>' : '')
        . '<button class="lab-btn primary" type="button" onclick="window.print()">Print / Save as PDF</button></div>'
        . $sheets . '</body></html>';
}

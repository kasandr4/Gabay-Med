<?php
// includes/lab_result_print.php
// The printed laboratory result (2026-10-14, 056_lab_results.sql), shared
// by the Laboratory, Doctor and Patient portals so all three print the
// same sheet. One sheet per test (DOH AO 2021-0037: every report carries
// the name, license number and signature of the medical technologist who
// performed it and of the pathologist).
//
// LETTERHEAD (2026-10-14): the same header and footer as the admin
// reports (admin/report-print.php, "seal-colour band"):
//   * provincial seal, Republic / Province line, hospital name in seal
//     green, optional address line, and who printed it and when;
//   * green / red / gold stripes, then a shaded strip with the sheet's
//     title (LABORATORY RESULT / DIAGNOSTIC REPORT / LABORATORY REFERRAL),
//     the section and the request number;
//   * footer on EVERY printed page (CSS page margin boxes, Chromium 2024+):
//     note | Page X of Y | request no. and patient. On screen the same
//     footer is shown once under each sheet.
// Keep LAB_PRINT_HOSPITAL in step with $reportHospital in
// admin/report-print.php.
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

/** Letterhead + stripes + title strip for one sheet. */
function lab_letterhead_html(string $title, string $factsHtml): string
{
    $hosp = LAB_PRINT_HOSPITAL;
    // 2026-10-17: the address comes from includes/hospital_info.php (one
    // place for every page). Phone and email are left off official
    // results until the hospital confirms them.
    if (trim($hosp['address']) === '') {
        $hosp['address'] = hospital_info()['address'];
    }
    $contact = implode(' · ', array_filter([$hosp['address'], $hosp['contact']], fn($v) => trim($v) !== ''));
    $h = '<header><div class="lp-lh">'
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
    return $h;
}

/** On-screen footer under a sheet (in print the page margin boxes draw it). */
function lab_sheet_footer_html(string $note, string $right): string
{
    return '<footer class="lp-foot"><span>' . htmlspecialchars($note) . '</span><span class="page">OMCDH</span><span class="right">' . htmlspecialchars($right) . '</span></footer>';
}

/** Footer note used on screen and on every printed page. */
const LAB_PRINT_NOTE = 'System-generated result from OMCDH.';

/** One printed result sheet for a RELEASED order. */
function lab_print_sheet_html(mysqli $conn, array $o): string
{
    $rows = lab_order_results($conn, (int) $o['lab_order_id']);
    $guardian = lab_guardian_line($conn, $o);
    $age = lab_age_sex_label($o['birthdate'], $o['sex']);
    $released = $o['completed_at'] ? date('M j, Y g:i A', strtotime($o['completed_at'])) : '—';
    $collected = $o['collected_at'] ? date('M j, Y g:i A', strtotime($o['collected_at'])) : '—';
    $isOutside = !empty($o['referred_at']);
    $isImaging = ($o['section_code'] ?? '') === 'IMAGING' || (isset($o['needs_verification']) && (int) $o['needs_verification'] === 0);

    $title = $isImaging && !$isOutside ? 'Diagnostic Report' : 'Laboratory Result';
    $facts = htmlspecialchars($o['section_name'] ?? 'Laboratory')
        . ' &middot; Request No. <strong>' . htmlspecialchars($o['request_no'] ?? '—') . '</strong>'
        . ' &middot; Released <strong>' . $released . '</strong>';

    $h = '<section class="lab-print">' . lab_letterhead_html($title, $facts) . '<div class="lp-body">';
    $h .= '<table class="meta" style="margin:0 0 12px">';
    $h .= '<tr><td><b>Name:</b> ' . htmlspecialchars($o['patient_name']) . '</td><td><b>Age/Sex:</b> ' . htmlspecialchars($age ?: '—') . '</td><td><b>Test:</b> ' . htmlspecialchars($o['test_name']) . '</td></tr>';
    $h .= '<tr><td>' . ($guardian ? '<b>Parent / guardian:</b> ' . htmlspecialchars($guardian) : '<b>Patient No.:</b> ' . (int) $o['patient_id']) . '</td><td><b>Requested by:</b> ' . htmlspecialchars($o['doctor_name']) . '</td><td><b>Specimen:</b> ' . htmlspecialchars($o['specimen'] ?: '—') . '</td></tr>';
    $h .= '<tr><td colspan="2"><b>Collected:</b> ' . $collected . '</td><td><b>Released:</b> ' . $released . '</td></tr>';
    $h .= '</table>';

    if ($rows) {
        $h .= lab_results_table_html($rows);
    } elseif ($isOutside) {
        $h .= '<p>Performed at <b>' . htmlspecialchars($o['referred_to'] ?? 'an outside laboratory') . '</b>. The outside laboratory\'s signed result is attached to the patient\'s record.</p>';
    } else {
        $h .= '<p>Result attached to the patient\'s record.</p>';
    }
    if (!empty($o['result_remarks'])) {
        $h .= '<p style="font-size:12.5px;margin-top:10px"><b>Remarks:</b> ' . nl2br(htmlspecialchars($o['result_remarks'])) . '</p>';
    }

    $entered = $o['entered_name'] ? htmlspecialchars($o['entered_name']) : '&nbsp;';
    $enteredPrc = $o['entered_prc'] ? ' · PRC ' . htmlspecialchars($o['entered_prc']) : '';
    $rel = $o['released_name'] ? htmlspecialchars($o['released_name']) : '&nbsp;';
    $relPrc = $o['released_prc'] ? ' · PRC ' . htmlspecialchars($o['released_prc']) : '';
    if ($isOutside) {
        $h .= '<div class="lab-sig"><div>' . $entered . '<br><small>Uploaded by' . $enteredPrc . '</small></div><div>' . htmlspecialchars($o['referred_to'] ?? '') . '<br><small>Performed at (see attached signed result)</small></div></div>';
    } elseif ($isImaging) {
        $h .= '<div class="lab-sig"><div>' . $entered . '<br><small>Entered by' . $enteredPrc . '</small></div><div>&nbsp;<br><small>Radiologist / reading physician (see attached signed reading)</small></div></div>';
    } else {
        $h .= '<div class="lab-sig"><div>' . $entered . '<br><small>' . lab_position_label($o['entered_position'] ?? 'medtech') . $enteredPrc . '</small></div>'
            . '<div>' . $rel . '<br><small>Pathologist' . $relPrc . '</small></div></div>';
    }
    $h .= '<p style="font-size:10.5px;color:#5b6470;text-align:center;margin:16px 0 0">Signature lines are signed by hand on the printed copy. The on-screen verification is the system\'s record (not a PNPKI digital signature).</p>';
    $h .= '</div>' . lab_sheet_footer_html(LAB_PRINT_NOTE, lab_print_footer_right($o));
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

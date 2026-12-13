<?php
// includes/report_header.php
//
// THE report letterhead (2026-12-08), used by every generated or printed
// report and document so they can never drift apart again. Before this the
// same header was copied into admin/report-print.php,
// admin/reports-combined-print.php and includes/report_sheet.php, and other
// prints each had a home-made one.
//
//   seal | Republic of the Philippines · Province of Oriental Mindoro
//        | Oriental Mindoro Central District Hospital   (green serif)
//        | address                                      (hospital_info)
//        | email                                        (hospital_info)
//   green / red / gold stripes
//   grey title band: title (+ optional facts at the right)
//
// Use:
//   inside the page's <style>:  echo report_letterhead_css();
//   at the top of the sheet:    echo report_letterhead_html('Medicine Stock as of December 2026', $factsHtml);
// Excel / Word exports (no images): report_letterhead_text_html().
//
// Not used by (they keep a layout of their own): the laboratory RESULT
// sheets (OMCDH lab header, includes/lab_result_print.php), the
// prescription slips (Rx layout; same address + email lines), the
// government forms (Purchase Request / Order - PGOM form, RPCI Appendix 66,
// IAR Appendix 62), the LF-001 lab request slip and the walk-in ticket.
//
// The details come from includes/hospital_info.php - change them there.

require_once __DIR__ . '/hospital_info.php';

const REPORT_SEAL = 'assets/img/omcdh-seal.jpg';

/** The letterhead's text lines (address / email left out when empty). */
function report_letterhead_lines(): array
{
    $h = hospital_info();
    return [
        'gov'     => 'Republic of the Philippines · Province of Oriental Mindoro',
        'name'    => $h['name'],
        'address' => trim((string) ($h['address'] ?? '')),
        'email'   => trim((string) ($h['email'] ?? '')),
    ];
}

/**
 * Letterhead + stripes + title band. $title is plain text; $factsHtml is
 * already-escaped HTML for the right side of the band ('' = none).
 * $seal is relative to the page (all print pages are one folder deep).
 * $flush: for pages that already have their own side margins (no extra
 * padding at the left and right of the letterhead).
 */
function report_letterhead_html(string $title, string $factsHtml = '', string $seal = '../' . REPORT_SEAL, bool $flush = false): string
{
    $l = report_letterhead_lines();
    $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    return '<header class="rh-letterhead' . ($flush ? ' rh-flush' : '') . '">'
        . '<div class="lh">'
        . '<img class="lh-seal" src="' . $e($seal) . '" alt="Official seal of the Province of Oriental Mindoro">'
        . '<div class="lh-text">'
        . '<span class="lh-gov">' . $e($l['gov']) . '</span>'
        . '<p class="lh-name">' . $e($l['name']) . '</p>'
        . ($l['address'] !== '' ? '<span class="lh-contact">' . $e($l['address']) . '</span>' : '')
        . ($l['email'] !== '' ? '<span class="lh-contact lh-email">' . $e($l['email']) . '</span>' : '')
        . '</div></div>'
        . '<div class="stripes" aria-hidden="true"><span class="s-green"></span><span class="s-red"></span><span class="s-gold"></span></div>'
        . '<div class="title-strip"><h1>' . $e($title) . '</h1>'
        . (trim($factsHtml) !== '' ? '<span class="facts">' . $factsHtml . '</span>' : '')
        . '</div></header>';
}

/**
 * The letterhead's styles (screen + print). Colours are fixed here so a
 * page doesn't need the report sheet's CSS variables.
 */
function report_letterhead_css(): string
{
    return <<<'CSS'
.rh-letterhead { --rh-ink: #1a1f24; --rh-ink-soft: #3d4650; --rh-green: #1d5c34; --rh-red: #b8322a; --rh-gold: #d8a928; --rh-strip: #f3f6f2;
  font-family: "Segoe UI", Tahoma, "Helvetica Neue", sans-serif; line-height: normal; color: var(--rh-ink); text-align: left; }
.lh { display: flex; align-items: center; gap: 18px; padding: 24px 40px 18px; }
.lh-seal { width: 76px; height: 76px; object-fit: contain; flex: none; }
.lh-text { flex: 1 1 auto; display: flex; flex-direction: column; gap: 2px; min-width: 0; }
.lh-gov, .lh-contact { font-size: 12px; color: var(--rh-ink-soft); }
.lh-name { font-family: Georgia, "Times New Roman", serif; font-size: 23px; font-weight: 700; color: var(--rh-green); margin: 0; }
.stripes span { display: block; height: 3px; }
.stripes .s-green { background: var(--rh-green); }
.stripes .s-red { background: var(--rh-red); }
.stripes .s-gold { background: var(--rh-gold); }
.title-strip { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 6px 24px; padding: 14px 40px; background: var(--rh-strip); }
.title-strip h1 { margin: 0; font-family: Georgia, "Times New Roman", serif; font-size: 20px; color: var(--rh-ink); }
.title-strip .facts { font-size: 13px; color: var(--rh-ink-soft); }
.title-strip .facts strong { color: var(--rh-ink); }
.rh-flush .lh { padding: 0 0 14px; }
.rh-flush .title-strip { padding: 12px 14px; margin-bottom: 14px; }
@media print {
  .lh { padding: 0 0 12px; }
  .title-strip { padding: 10px 12px; }
  .stripes span, .title-strip { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
}
CSS;
}

/**
 * Header rows for Excel / Word exports (HTML opened by Excel or Word; no
 * seal - an image path would not travel with the file).
 */
function report_letterhead_text_html(): string
{
    $l = report_letterhead_lines();
    $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    return '<div class="rh-text-letterhead">'
        . '<p style="margin:0;font-size:12px;color:#3d4650">' . $e($l['gov']) . '</p>'
        . '<p style="margin:2px 0;font-family:Georgia,serif;font-size:18px;font-weight:bold;color:#1d5c34">' . $e($l['name']) . '</p>'
        . ($l['address'] !== '' ? '<p style="margin:0;font-size:12px;color:#3d4650">' . $e($l['address']) . '</p>' : '')
        . ($l['email'] !== '' ? '<p style="margin:0 0 10px;font-size:12px;color:#3d4650">' . $e($l['email']) . '</p>' : '')
        . '</div>';
}

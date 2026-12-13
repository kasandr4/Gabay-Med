<?php
// pharmacist/medicine-catalog-action.php
// Manages the controlled Unit list used by the Medicine Catalog and
// Record Stock Batch pages. Medicine + batch creation itself lives in
// record-stock-batch-actions.php.
//
// CATEGORY RETIRED: this endpoint used to also manage medicine_categories
// (add_category/remove_category). The pharmacy only manages medicine
// stock (no equipment/supplies in the real inventory), and clinical
// category was never functionally used beyond an equipment/supplies
// exclusion — see the migration dropping medicine_categories and
// medicine_names.category. Units are still tracked, so that half of
// this endpoint is unchanged.
//
// Barcodes (2026-12-09, "Link barcodes" / "Import barcodes" on Medicine
// Catalog, assets/js/barcode-link.js):
//   link_barcode            one product code -> one medicine (scan + pick)
//   unlink_barcode          takes it off again ("Unlink" / "Undo")
//   barcode_import_preview  reads an .xlsx / .csv, changes nothing
//   barcode_import_apply    links only the rows that are still valid
//   GET ?action=barcode_template  .xlsx template (Barcode column as Text)
// A code is 8, 12, 13 or 14 digits with a correct check digit; stored as
// expiry_clean_gtin() gives it and compared as GTIN-14 (LPAD 14), the same
// as the Storage Inspector's scanner. One code belongs to one medicine and
// a medicine has one code. Every link, unlink and import is audit-logged
// (who = the session user; medicine; code).

ob_start();
require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/audit_log.php';

function respond($data, $status = 200)
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

// ---------------------------------------------------------------------
// Barcode helpers (2026-12-09)
// ---------------------------------------------------------------------
const BC_MAX_ROWS = 1000;
const BC_ALIASES = [
    'id' => ['catalog_id', 'medicine_id', 'med_id', 'id'],
    'name' => ['medicine_name', 'medicine', 'name', 'generic_name', 'description'],
    'code' => ['barcode', 'product_code', 'gtin', 'ean', 'upc', 'code', 'product_code_gtin'],
];

/** MED-0016 label used across the catalog. */
function bc_med_label(int $id): string
{
    return 'MED-' . str_pad((string) $id, 4, '0', STR_PAD_LEFT);
}

/**
 * Cleans one barcode as typed / scanned / read from a file.
 * Returns ['digits' => stored form | null, 'key' => GTIN-14 | null,
 *          'problem' => 'blank' | 'bad_format' | 'bad_check' | null, 'msg', 'note'].
 */
function bc_clean_code($raw): array
{
    $out = ['digits' => null, 'key' => null, 'problem' => null, 'msg' => '', 'note' => ''];
    $s = trim((string) $raw);
    if ($s === '') {
        $out['problem'] = 'blank';
        $out['msg'] = 'No barcode on this row';
        return $out;
    }
    // Excel shows long numbers as 4.80652E+12 and may SAVE them that way:
    // the digits are gone. Taken only when every digit is still there.
    if (preg_match('/^(\d)(?:\.(\d+))?e\+?(\d+)$/i', $s, $m)) {
        $frac = $m[2] ?? '';
        if (strlen($frac) === (int) $m[3]) {
            $s = $m[1] . $frac;
        } else {
            $out['problem'] = 'bad_format';
            $out['msg'] = 'Excel shortened this number to ' . $s . ' - format the Barcode column as Text and type the number again';
            return $out;
        }
    }
    $s = preg_replace('/\.0+$/', '', $s);                      // 4806520350771.0 (a number cell)
    if (preg_match('/^\(01\)\s*(\d{14})/', $s, $m)) {         // "(01)04806520350771(17)..."
        $s = $m[1];
    }
    $s = preg_replace('/[\s\-]/', '', $s);
    if (!preg_match('/^\d+$/', $s)) {
        $out['problem'] = 'bad_format';
        $out['msg'] = 'Not a barcode number (digits only)';
        return $out;
    }
    // Excel drops a leading zero (UPC-A 012345678905 -> 12345678905).
    if (strlen($s) === 11 || strlen($s) === 7) {
        $s = '0' . $s;
        $out['note'] = 'leading 0 restored';
    }
    if (!in_array(strlen($s), [8, 12, 13, 14], true)) {
        $out['problem'] = 'bad_format';
        $out['msg'] = 'Has ' . strlen($s) . ' digits - a barcode has 8, 12, 13 or 14';
        return $out;
    }
    if (!expiry_gtin_check_ok($s)) {
        $out['problem'] = 'bad_check';
        $out['msg'] = 'Invalid check digit - check the number under the barcode';
        return $out;
    }
    $out['digits'] = expiry_clean_gtin($s);
    $out['key'] = expiry_gtin14($s);
    return $out;
}

/** Every medicine: [id => ['name', 'unit', 'barcode', 'key']]. */
function bc_catalog(mysqli $conn): array
{
    $cat = [];
    $res = $conn->query("SELECT medicine_id, name, unit, barcode FROM inventory_medicines ORDER BY name");
    while ($m = $res->fetch_assoc()) {
        $code = (string) $m['barcode'];
        $cat[(int) $m['medicine_id']] = [
            'name' => $m['name'],
            'unit' => $m['unit'],
            'barcode' => $code,
            'key' => $code === '' ? null : expiry_gtin14($code),
        ];
    }
    return $cat;
}

function bc_norm_name(string $s): string
{
    $s = strtolower(trim($s));
    $s = preg_replace('/\s+/', ' ', $s);
    return trim($s, " \t,;.-");
}

/**
 * Checks import rows against the catalog (and each other). Each input:
 * ['line', 'id' (raw), 'name' (raw), 'code' (raw)]. Returns the rows with
 * 'medicine_id', 'medicine', 'code', 'key', 'status', 'msg'. Statuses:
 *   ok         will be linked
 *   same       already linked to this medicine (or a repeated row) - nothing to do
 *   blank      no barcode on the row - skipped
 *   not_found / ambiguous            the medicine
 *   bad_format / bad_check           the code
 *   taken      the code is linked to another medicine
 *   has_other  the medicine already has another code
 *   dup_file   the file gives one code to two medicines, or two codes to one
 */
function bc_evaluate(array $inputs, array $cat): array
{
    $short = function (string $name): string {
        return bc_norm_name(preg_replace('/\s*\([^)]*\)\s*$/', '', $name)); // without "(Tablet)"
    };
    $byName = [];
    $byShort = [];
    $owner = [];
    foreach ($cat as $id => $m) {
        $byName[bc_norm_name($m['name'])][] = $id;
        $byShort[$short($m['name'])][] = $id;
        if ($m['key'] !== null) {
            $owner[$m['key']] = $id;
        }
    }

    $rows = [];
    foreach ($inputs as $in) {
        $r = [
            'line' => (int) ($in['line'] ?? 0),
            'file_name' => trim((string) ($in['name'] ?? '')),
            'file_id' => trim((string) ($in['id'] ?? '')),
            'file_code' => trim((string) ($in['code'] ?? '')),
            'medicine_id' => null,
            'medicine' => '',
            'current' => '',
            'code' => null,
            'key' => null,
            'status' => '',
            'msg' => '',
        ];
        // The medicine: catalog ID first (16, 16.0 or MED-0016), else the name.
        $idRaw = preg_replace('/\.0+$/', '', preg_replace('/^med-?/i', '', $r['file_id']));
        if ($r['file_id'] !== '') {
            if (ctype_digit($idRaw) && isset($cat[(int) $idRaw])) {
                $r['medicine_id'] = (int) $idRaw;
            } else {
                $r['status'] = 'not_found';
                $r['msg'] = 'No medicine with catalog ID ' . $r['file_id'];
            }
        } elseif ($r['file_name'] !== '') {
            $n = bc_norm_name($r['file_name']);
            $ids = $byName[$n] ?? ($byShort[$n] ?? ($byShort[$short($r['file_name'])] ?? []));
            if (count($ids) === 1) {
                $r['medicine_id'] = $ids[0];
            } elseif (count($ids) > 1) {
                $r['status'] = 'ambiguous';
                $r['msg'] = 'The name matches ' . count($ids) . ' medicines - use the catalog ID instead';
            } else {
                $r['status'] = 'not_found';
                $r['msg'] = 'Medicine not found in the catalog';
            }
        } else {
            $r['status'] = 'not_found';
            $r['msg'] = 'No catalog ID or medicine name';
        }
        if ($r['medicine_id'] !== null) {
            $m = $cat[$r['medicine_id']];
            $r['medicine'] = $m['name'];
            $r['current'] = $m['barcode'];
        }
        $c = bc_clean_code($r['file_code']);
        $r['code'] = $c['digits'];
        $r['key'] = $c['key'];
        if ($r['status'] === '' && $c['problem'] !== null) {
            $r['status'] = $c['problem'];
            $r['msg'] = $c['msg'];
        }
        if ($c['note'] !== '' && $r['status'] === '') {
            $r['msg'] = $c['note'];
        }
        $rows[] = $r;
    }

    // Within the file: one code -> several medicines, or one medicine -> several codes.
    // A row that only repeats the catalog's own link (code already on that
    // medicine) is "nothing to do", not one side of a duplicate: the other
    // row is then "already linked to another medicine".
    $codeMeds = [];
    $medCodes = [];
    $isSame = function (array $r) use ($cat): bool {
        return $cat[$r['medicine_id']]['key'] !== null && $cat[$r['medicine_id']]['key'] === $r['key'];
    };
    foreach ($rows as $r) {
        if ($r['status'] !== '' || $r['key'] === null || $isSame($r)) {
            continue;
        }
        $codeMeds[$r['key']][$r['medicine_id']][] = $r['line'];
        $medCodes[$r['medicine_id']][$r['key']][] = $r['line'];
    }
    $firstSeen = [];
    foreach ($rows as $i => $r) {
        if ($r['status'] !== '' || $r['key'] === null || $isSame($r)) {
            continue;
        }
        if (count($codeMeds[$r['key']]) > 1) {
            $others = [];
            foreach ($codeMeds[$r['key']] as $mid => $lines) {
                if ($mid !== $r['medicine_id']) {
                    $others[] = $cat[$mid]['name'] . ' (line ' . implode(', ', $lines) . ')';
                }
            }
            $rows[$i]['status'] = 'dup_file';
            $rows[$i]['msg'] = 'Duplicate: the same barcode is also given to ' . implode('; ', $others);
            continue;
        }
        if (count($medCodes[$r['medicine_id']]) > 1) {
            $lines = [];
            foreach ($medCodes[$r['medicine_id']] as $ls) {
                $lines = array_merge($lines, $ls);
            }
            sort($lines);
            $rows[$i]['status'] = 'dup_file';
            $rows[$i]['msg'] = 'Duplicate: this medicine has different barcodes on lines ' . implode(', ', $lines);
            continue;
        }
        $pair = $r['key'] . '|' . $r['medicine_id'];
        if (isset($firstSeen[$pair])) {
            $rows[$i]['status'] = 'same';
            $rows[$i]['msg'] = 'Repeats line ' . $firstSeen[$pair] . ' - counted once';
            continue;
        }
        $firstSeen[$pair] = $r['line'];
    }

    // Against the catalog.
    foreach ($rows as $i => $r) {
        if ($r['status'] !== '') {
            continue;
        }
        $m = $cat[$r['medicine_id']];
        if ($m['key'] !== null && $m['key'] === $r['key']) {
            $rows[$i]['status'] = 'same';
            $rows[$i]['msg'] = 'Already linked to this medicine - nothing to do';
        } elseif (isset($owner[$r['key']]) && $owner[$r['key']] !== $r['medicine_id']) {
            $o = $owner[$r['key']];
            $rows[$i]['status'] = 'taken';
            $rows[$i]['msg'] = 'Already linked to another medicine: ' . $cat[$o]['name'] . ' (' . bc_med_label($o) . ')';
        } elseif ($m['key'] !== null) {
            $rows[$i]['status'] = 'has_other';
            $rows[$i]['msg'] = 'This medicine already has barcode ' . $m['barcode'] . ' (unlink it first)';
        } else {
            $rows[$i]['status'] = 'ok';
            $rows[$i]['msg'] = $r['msg'] !== '' ? 'Will be linked (' . $r['msg'] . ')' : 'Will be linked';
        }
    }
    return $rows;
}

/** First sheet of an uploaded .xlsx as rows keyed by normalized header, plus '_line'. */
function bc_read_xlsx(string $path): array
{
    $cellsByRow = xlsx_read_first_sheet($path);
    $headerRow = null;
    $headers = [];
    foreach ($cellsByRow as $rowNum => $cells) {
        if ($rowNum > 30) {
            break;
        }
        $found = [];
        foreach ($cells as $col => $value) {
            $found[$col] = normalize_csv_header((string) $value);
        }
        if (array_intersect($found, BC_ALIASES['code'])) {
            $headerRow = $rowNum;
            $headers = $found;
            break;
        }
    }
    if ($headerRow === null) {
        throw new RuntimeException('No header row was found. The first row needs the column names "Catalog ID" or "Medicine name", and "Barcode". Download the template to see the layout.');
    }
    $rows = [];
    foreach ($cellsByRow as $rowNum => $cells) {
        if ($rowNum <= $headerRow) {
            continue;
        }
        $row = ['_line' => $rowNum];
        $any = false;
        foreach ($headers as $col => $key) {
            if ($key === '') {
                continue;
            }
            $v = $cells[$col] ?? '';
            // A number cell: whole numbers as plain digits (never 4.8E+12).
            if (is_float($v) && floor($v) == $v && abs($v) < 1e15) {
                $v = sprintf('%.0f', $v);
            }
            $v = trim((string) $v);
            if ($v !== '') {
                $any = true;
            }
            $row[$key] = $v;
        }
        if ($any) {
            $rows[] = $row;
        }
        if (count($rows) > BC_MAX_ROWS) {
            throw new RuntimeException('This file has more than ' . BC_MAX_ROWS . ' rows. Please split it into smaller files.');
        }
    }
    if (!$rows) {
        throw new RuntimeException('The file has a header row but no data rows.');
    }
    return $rows;
}

function bc_pick(array $row, string $field): string
{
    foreach (BC_ALIASES[$field] as $alias) {
        if (array_key_exists($alias, $row) && trim((string) $row[$alias]) !== '') {
            return trim((string) $row[$alias]);
        }
    }
    return '';
}

function bc_xml(string $s): string
{
    return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

/**
 * Sends a one-sheet .xlsx and exits (ZipArchive, no library). Column C
 * (Barcode) is formatted as Text, so Excel keeps all 13 digits and a
 * leading 0 instead of turning them into 4.80652E+12.
 */
function bc_xlsx_download(string $filename, array $header, array $rows): void
{
    $sheetRows = '';
    foreach (array_merge([$header], $rows) as $r => $cells) {
        $n = $r + 1;
        $sheetRows .= '<row r="' . $n . '">';
        foreach (array_values($cells) as $c => $v) {
            $style = $r === 0 ? ' s="2"' : ($c === 2 ? ' s="1"' : '');
            $ref = chr(65 + $c) . $n;
            if ($v === '' || $v === null) {
                $sheetRows .= $style !== '' ? '<c r="' . $ref . '"' . $style . '/>' : '';
            } elseif (is_int($v)) {
                $sheetRows .= '<c r="' . $ref . '"' . $style . '><v>' . $v . '</v></c>';
            } else {
                $sheetRows .= '<c r="' . $ref . '"' . $style . ' t="inlineStr"><is><t>' . bc_xml((string) $v) . '</t></is></c>';
            }
        }
        $sheetRows .= '</row>';
    }
    $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $ns = 'http://schemas.openxmlformats.org/';
    $sheet = $x . '<worksheet xmlns="' . $ns . 'spreadsheetml/2006/main">'
        . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
        . '<cols><col min="1" max="1" width="12" customWidth="1"/><col min="2" max="2" width="48" customWidth="1"/><col min="3" max="3" width="22" style="1" customWidth="1"/></cols>'
        . '<sheetData>' . $sheetRows . '</sheetData></worksheet>';
    $styles = $x . '<styleSheet xmlns="' . $ns . 'spreadsheetml/2006/main">'
        . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
        . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
        . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
        . '</styleSheet>';
    $tmp = tempnam(sys_get_temp_dir(), 'bcx');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', $x . '<Types xmlns="' . $ns . 'package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '</Types>');
    $zip->addFromString('_rels/.rels', $x . '<Relationships xmlns="' . $ns . 'package/2006/relationships">'
        . '<Relationship Id="rId1" Type="' . $ns . 'officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>');
    $zip->addFromString('xl/workbook.xml', $x . '<workbook xmlns="' . $ns . 'spreadsheetml/2006/main" xmlns:r="' . $ns . 'officeDocument/2006/relationships">'
        . '<sheets><sheet name="Barcodes" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', $x . '<Relationships xmlns="' . $ns . 'package/2006/relationships">'
        . '<Relationship Id="rId1" Type="' . $ns . 'officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="' . $ns . 'officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>');
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
    $zip->addFromString('xl/styles.xml', $styles);
    $zip->close();
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . filesize($tmp));
    header('Cache-Control: no-store');
    readfile($tmp);
    @unlink($tmp);
    exit;
}

// ---------------------------------------------------------------------
// GET: barcode import template - every medicine with no barcode yet, the
// Barcode column empty (and formatted as Text) to fill in.
// ---------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'barcode_template') {
    $rows = [];
    $res = $conn->query("SELECT medicine_id, name FROM inventory_medicines WHERE barcode IS NULL OR barcode = '' ORDER BY name");
    while ($m = $res->fetch_assoc()) {
        $rows[] = [(int) $m['medicine_id'], $m['name'], ''];
    }
    if (!$rows) {
        $rows[] = ['', '', ''];
    }
    bc_xlsx_download('medicine_barcodes_template.xlsx', ['Catalog ID', 'Medicine name', 'Barcode'], $rows);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['success' => false, 'error' => 'Invalid request method.'], 405);
}

$submittedToken = $_POST['csrf_token'] ?? '';
$expectedToken = $_SESSION['csrf_token'] ?? '';
if ($expectedToken === '' || !hash_equals($expectedToken, (string) $submittedToken)) {
    respond(['success' => false, 'error' => 'Your session expired. Please refresh the page and try again.'], 403);
}

$action = $_POST['action'] ?? '';
$pharmacistId = (int) $_SESSION['user_id'];

function catalogName(string $value, int $maxLength): string
{
    $value = trim($value);
    if ($value === '' || strlen($value) > $maxLength) {
        respond(['success' => false, 'error' => 'Enter a valid catalog name.', 'field' => 'name'], 422);
    }
    return $value;
}

if ($action === 'add_unit') {
    $name = catalogName($_POST['name'] ?? '', 30);

    $check = $conn->prepare("SELECT unit_id FROM medicine_units WHERE LOWER(name) = LOWER(?) LIMIT 1");
    $check->bind_param('s', $name);
    $check->execute();
    $exists = $check->get_result()->fetch_assoc();
    $check->close();
    if ($exists) {
        respond(['success' => false, 'error' => 'That entry already exists.', 'field' => 'name'], 422);
    }

    $insert = $conn->prepare("INSERT INTO medicine_units (name) VALUES (?)");
    $insert->bind_param('s', $name);
    try {
        $insert->execute();
    } catch (Throwable $e) {
        $insert->close();
        respond(['success' => false, 'error' => 'Could not add that entry.'], 500);
    }
    $insert->close();
    write_audit_log($conn, $pharmacistId, 'pharmacist', 'unit_added', 'medicine_catalog', "Added unit '{$name}'.");
    respond(['success' => true, 'message' => 'Unit added.']);
}

if ($action === 'remove_unit') {
    $id = (int) ($_POST['id'] ?? 0);
    if ($id <= 0) {
        respond(['success' => false, 'error' => 'Invalid catalog entry.'], 422);
    }

    $lookup = $conn->prepare("SELECT name FROM medicine_units WHERE unit_id = ?");
    $lookup->bind_param('i', $id);
    $lookup->execute();
    $entry = $lookup->get_result()->fetch_assoc();
    $lookup->close();
    if (!$entry) respond(['success' => false, 'error' => 'Unit not found.'], 404);

    $used = $conn->prepare("SELECT COUNT(*) AS total FROM inventory_medicines WHERE LOWER(unit) = LOWER(?)");
    $used->bind_param('s', $entry['name']);
    $used->execute();
    $usageCount = (int) $used->get_result()->fetch_assoc()['total'];
    $used->close();
    if ($usageCount > 0) {
        respond(['success' => false, 'error' => 'This entry is in use by existing medicines and cannot be removed.'], 409);
    }

    $delete = $conn->prepare("DELETE FROM medicine_units WHERE unit_id = ?");
    $delete->bind_param('i', $id);
    $delete->execute();
    $delete->close();
    write_audit_log($conn, $pharmacistId, 'pharmacist', 'unit_removed', 'medicine_catalog', "Removed unit '{$entry['name']}'.");
    respond(['success' => true, 'message' => 'Unit removed.']);
}

// Prescription classification (2026-10-01): Rx (needs a prescription, gets
// the Rx symbol on the reseta) or OTC. Saving it counts as the pharmacist's
// confirmation, so a "To confirm" note is replaced.
if ($action === 'set_rx') {
    $medicineId = (int) ($_POST['medicine_id'] ?? 0);
    $requiresRx = ($_POST['requires_rx'] ?? '') === '0' ? 0 : 1;
    $find = $conn->prepare("SELECT name FROM inventory_medicines WHERE medicine_id = ?");
    $find->bind_param('i', $medicineId);
    $find->execute();
    $medicine = $find->get_result()->fetch_assoc();
    $find->close();
    if (!$medicine) {
        respond(['success' => false, 'error' => 'Medicine not found.'], 404);
    }
    $note = 'Confirmed by pharmacist ' . date('M j, Y');
    $update = $conn->prepare("UPDATE inventory_medicines SET requires_rx = ?, rx_note = ? WHERE medicine_id = ?");
    $update->bind_param('isi', $requiresRx, $note, $medicineId);
    $update->execute();
    $update->close();
    write_audit_log(
        $conn,
        $pharmacistId,
        'pharmacist',
        'medicine_rx_class',
        'catalog',
        $medicine['name'] . ' set to ' . ($requiresRx ? 'prescription-only (Rx)' : 'over-the-counter (OTC)') . '.'
    );
    respond(['success' => true, 'requires_rx' => $requiresRx, 'note' => $note]);
}

// Shelf life + product code (2026-10-14, 057_expiry_from_box.sql): shelf
// life in months (1-120, blank = not checked) and the product code (GTIN,
// 8-14 digits; a GTIN-14 starting with 0 is kept as its EAN-13). One product
// code belongs to one medicine.
if ($action === 'set_shelf') {
    require_once '../includes/expiry_scan.php';
    $medicineId = (int) ($_POST['medicine_id'] ?? 0);
    $shelfRaw = trim((string) ($_POST['shelf_life_months'] ?? ''));
    if ($shelfRaw !== '' && (!preg_match('/^\d{1,3}$/', $shelfRaw) || (int) $shelfRaw < 1 || (int) $shelfRaw > 120)) {
        // 'field': which box of the row the page marks red (2026-12-12).
        respond(['success' => false, 'error' => 'Shelf life: 1 to 120 months.', 'field' => 'months'], 422);
    }
    $shelf = $shelfRaw === '' ? null : (int) $shelfRaw;
    $codeRaw = trim((string) ($_POST['barcode'] ?? ''));
    $code = $codeRaw === '' ? null : expiry_clean_gtin($codeRaw);
    if ($codeRaw !== '' && ($code === null || preg_match('/\D/', $codeRaw))) {
        respond(['success' => false, 'error' => 'Product code: 8 to 14 digits.', 'field' => 'code'], 422);
    }
    $find = $conn->prepare("SELECT name, shelf_life_months, barcode FROM inventory_medicines WHERE medicine_id = ?");
    $find->bind_param('i', $medicineId);
    $find->execute();
    $medicine = $find->get_result()->fetch_assoc();
    $find->close();
    if (!$medicine) {
        respond(['success' => false, 'error' => 'Medicine not found.'], 404);
    }
    if ($code !== null) {
        // Compared as GTIN-14: 4806520350771 and 04806520350771 are one product.
        $codeKey = expiry_gtin14($code);
        $dup = $conn->prepare("SELECT name FROM inventory_medicines WHERE LPAD(barcode, 14, '0') = ? AND medicine_id <> ? LIMIT 1");
        $dup->bind_param('si', $codeKey, $medicineId);
        $dup->execute();
        $other = $dup->get_result()->fetch_row();
        $dup->close();
        if ($other) {
            respond(['success' => false, 'error' => 'Already used by ' . $other[0] . '.', 'field' => 'code'], 409);
        }
    }
    $update = $conn->prepare("UPDATE inventory_medicines SET shelf_life_months = ?, barcode = ? WHERE medicine_id = ?");
    $update->bind_param('isi', $shelf, $code, $medicineId);
    $update->execute();
    $update->close();
    $changes = [];
    if ((string) $medicine['shelf_life_months'] !== (string) $shelf) {
        $changes[] = 'shelf life ' . ($shelf === null ? 'cleared' : $shelf . ' months');
    }
    if ((string) $medicine['barcode'] !== (string) $code) {
        $changes[] = 'product code ' . ($code ?? 'cleared');
    }
    if ($changes) {
        write_audit_log($conn, $pharmacistId, 'pharmacist', 'medicine_shelf_life', 'catalog', $medicine['name'] . ': ' . implode(', ', $changes) . '.');
    }
    respond(['success' => true, 'shelf_life_months' => $shelf, 'barcode' => $code]);
}

// ---------------------------------------------------------------------
// Link barcodes (2026-12-09): one scanned / typed code -> the medicine picked.
// ---------------------------------------------------------------------
if ($action === 'link_barcode') {
    require_once '../includes/expiry_scan.php';
    $medicineId = (int) ($_POST['medicine_id'] ?? 0);
    $c = bc_clean_code($_POST['barcode'] ?? '');
    if ($c['problem'] !== null) {
        respond(['success' => false, 'error' => $c['msg'] . '.'], 422);
    }
    $find = $conn->prepare("SELECT name, barcode FROM inventory_medicines WHERE medicine_id = ?");
    $find->bind_param('i', $medicineId);
    $find->execute();
    $medicine = $find->get_result()->fetch_assoc();
    $find->close();
    if (!$medicine) {
        respond(['success' => false, 'error' => 'Medicine not found.'], 404);
    }
    $current = (string) $medicine['barcode'];
    if ($current !== '' && expiry_gtin14($current) === $c['key']) {
        respond(['success' => true, 'already' => true, 'medicine_id' => $medicineId, 'name' => $medicine['name'], 'barcode' => $current]);
    }
    if ($current !== '') {
        respond(['success' => false, 'error' => $medicine['name'] . ' already has barcode ' . $current . '. Unlink it first if it is wrong.'], 409);
    }
    $dup = $conn->prepare("SELECT medicine_id, name FROM inventory_medicines WHERE LPAD(barcode, 14, '0') = ? AND medicine_id <> ? LIMIT 1");
    $dup->bind_param('si', $c['key'], $medicineId);
    $dup->execute();
    $other = $dup->get_result()->fetch_row();
    $dup->close();
    if ($other) {
        respond(['success' => false, 'error' => 'This barcode is already linked to ' . $other[1] . ' (' . bc_med_label((int) $other[0]) . ').'], 409);
    }
    // Only while it still has no code (two pharmacists at once).
    $upd = $conn->prepare("UPDATE inventory_medicines SET barcode = ? WHERE medicine_id = ? AND (barcode IS NULL OR barcode = '')");
    $upd->bind_param('si', $c['digits'], $medicineId);
    $upd->execute();
    $changed = $upd->affected_rows;
    $upd->close();
    if ($changed !== 1) {
        respond(['success' => false, 'error' => 'Someone else just gave ' . $medicine['name'] . ' a barcode. Refresh the page.'], 409);
    }
    write_audit_log($conn, $pharmacistId, 'pharmacist', 'barcode_linked', 'catalog', 'Linked barcode ' . $c['digits'] . ' to ' . $medicine['name'] . ' (' . bc_med_label($medicineId) . ').');
    respond(['success' => true, 'medicine_id' => $medicineId, 'name' => $medicine['name'], 'barcode' => $c['digits']]);
}

// "Unlink" (a wrong link found by scanning) and "Undo" (this session's list).
if ($action === 'unlink_barcode') {
    require_once '../includes/expiry_scan.php';
    $medicineId = (int) ($_POST['medicine_id'] ?? 0);
    $expect = expiry_gtin14((string) ($_POST['barcode'] ?? ''));
    $undo = ($_POST['reason'] ?? '') === 'undo';
    $find = $conn->prepare("SELECT name, barcode FROM inventory_medicines WHERE medicine_id = ?");
    $find->bind_param('i', $medicineId);
    $find->execute();
    $medicine = $find->get_result()->fetch_assoc();
    $find->close();
    if (!$medicine) {
        respond(['success' => false, 'error' => 'Medicine not found.'], 404);
    }
    $current = (string) $medicine['barcode'];
    if ($current === '' || $expect === null || expiry_gtin14($current) !== $expect) {
        respond(['success' => false, 'error' => $medicine['name'] . ' no longer has that barcode' . ($current !== '' ? ' (it has ' . $current . ')' : '') . '.'], 409);
    }
    $upd = $conn->prepare("UPDATE inventory_medicines SET barcode = NULL WHERE medicine_id = ? AND barcode = ?");
    $upd->bind_param('is', $medicineId, $current);
    $upd->execute();
    $upd->close();
    write_audit_log($conn, $pharmacistId, 'pharmacist', 'barcode_unlinked', 'catalog', 'Unlinked barcode ' . $current . ' from ' . $medicine['name'] . ' (' . bc_med_label($medicineId) . ')' . ($undo ? ' - undo of a link made this session.' : '.'));
    respond(['success' => true, 'medicine_id' => $medicineId, 'name' => $medicine['name'], 'barcode' => $current]);
}

// ---------------------------------------------------------------------
// Import barcodes (2026-12-09): preview changes nothing; apply re-checks
// every row against the catalog as it is now and links only valid ones.
// ---------------------------------------------------------------------
if ($action === 'barcode_import_preview') {
    require_once '../includes/expiry_scan.php';
    require_once '../includes/excel_helper.php';
    require_once '../includes/xlsx_helper.php';
    if (!isset($_FILES['import_file']) || $_FILES['import_file']['error'] === UPLOAD_ERR_NO_FILE) {
        respond(['success' => false, 'error' => 'Please choose a file to import.'], 422);
    }
    $file = $_FILES['import_file'];
    $ext = strtolower((string) pathinfo((string) $file['name'], PATHINFO_EXTENSION));
    try {
        if ($file['error'] !== UPLOAD_ERR_OK) {
            throw new RuntimeException('The file could not be uploaded. Please try again.');
        }
        if ($file['size'] > 5 * 1024 * 1024) {
            throw new RuntimeException('The file is too large (5MB max).');
        }
        if ($ext === 'xlsx') {
            $rows = bc_read_xlsx($file['tmp_name']);
        } elseif ($ext === 'csv' || $ext === 'txt') {
            $rows = csv_parse_upload('import_file', BC_MAX_ROWS);
            foreach ($rows as $i => $r) {
                $rows[$i]['_line'] = $i + 2;
            }
        } else {
            throw new RuntimeException('Please upload an Excel (.xlsx) or .csv file.');
        }
    } catch (RuntimeException $e) {
        respond(['success' => false, 'error' => $e->getMessage()], 422);
    }
    $keys = array_keys($rows[0]);
    if (!array_intersect(BC_ALIASES['code'], $keys)) {
        respond(['success' => false, 'error' => 'The file needs a "Barcode" column. Download the template to see the layout.'], 422);
    }
    if (!array_intersect(array_merge(BC_ALIASES['id'], BC_ALIASES['name']), $keys)) {
        respond(['success' => false, 'error' => 'The file needs a "Catalog ID" or a "Medicine name" column. Download the template to see the layout.'], 422);
    }
    $inputs = [];
    foreach ($rows as $r) {
        $inputs[] = ['line' => $r['_line'], 'id' => bc_pick($r, 'id'), 'name' => bc_pick($r, 'name'), 'code' => bc_pick($r, 'code')];
    }
    $items = bc_evaluate($inputs, bc_catalog($conn));
    $counts = [];
    foreach ($items as $it) {
        $counts[$it['status']] = ($counts[$it['status']] ?? 0) + 1;
    }
    respond(['success' => true, 'file' => (string) $file['name'], 'items' => $items, 'counts' => $counts]);
}

if ($action === 'barcode_import_apply') {
    require_once '../includes/expiry_scan.php';
    $list = json_decode((string) ($_POST['rows'] ?? ''), true);
    if (!is_array($list) || !$list || count($list) > BC_MAX_ROWS) {
        respond(['success' => false, 'error' => 'Nothing to import. Preview the file first.'], 422);
    }
    $fileName = mb_substr(preg_replace('/[^\w .()\-]/u', '', (string) ($_POST['file'] ?? '')), 0, 120);
    $inputs = [];
    foreach ($list as $r) {
        $inputs[] = ['line' => (int) ($r['line'] ?? 0), 'id' => (string) (int) ($r['medicine_id'] ?? 0), 'name' => '', 'code' => (string) ($r['code'] ?? '')];
    }
    $applied = [];
    $skipped = [];
    $conn->begin_transaction();
    try {
        // Locks the catalog rows while their codes are checked and written.
        $conn->query("SELECT medicine_id FROM inventory_medicines FOR UPDATE");
        $items = bc_evaluate($inputs, bc_catalog($conn));
        $upd = $conn->prepare("UPDATE inventory_medicines SET barcode = ? WHERE medicine_id = ? AND (barcode IS NULL OR barcode = '')");
        foreach ($items as $it) {
            if ($it['status'] !== 'ok') {
                $skipped[] = ['line' => $it['line'], 'medicine' => $it['medicine'], 'msg' => $it['msg']];
                continue;
            }
            $upd->bind_param('si', $it['code'], $it['medicine_id']);
            $upd->execute();
            if ($upd->affected_rows !== 1) {
                $skipped[] = ['line' => $it['line'], 'medicine' => $it['medicine'], 'msg' => 'Changed meanwhile'];
                continue;
            }
            $applied[] = ['line' => $it['line'], 'medicine_id' => $it['medicine_id'], 'medicine' => $it['medicine'], 'barcode' => $it['code']];
        }
        $upd->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        respond(['success' => false, 'error' => 'The import could not be saved. Nothing was changed.'], 500);
    }
    foreach ($applied as $a) {
        write_audit_log($conn, $pharmacistId, 'pharmacist', 'barcode_imported', 'catalog', 'Linked barcode ' . $a['barcode'] . ' to ' . $a['medicine'] . ' (' . bc_med_label($a['medicine_id']) . ') by import' . ($fileName !== '' ? ' of ' . $fileName : '') . ', line ' . $a['line'] . '.');
    }
    write_audit_log($conn, $pharmacistId, 'pharmacist', 'barcode_import', 'catalog', 'Barcode import' . ($fileName !== '' ? ' (' . $fileName . ')' : '') . ': ' . count($applied) . ' linked, ' . count($skipped) . ' skipped.');
    respond(['success' => true, 'applied' => $applied, 'skipped' => $skipped]);
}

// Recommended dosing moved to doctor/recommended-dosing-actions.php (2026-10-06): doctors only.

// Packaging moved to the Storage Inspector (2026-10-10): staff/packaging-actions.php.

respond(['success' => false, 'error' => 'Unknown action.'], 400);

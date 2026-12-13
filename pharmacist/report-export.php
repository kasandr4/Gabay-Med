<?php
// pharmacist/report-export.php
// Server-side dependency-free export for immutable inventory count reports.
//
//   format=excel : HTML table served as .xls
//   format=word  : HTML table served as .doc
//   format=pdf   : print-ready page that opens the browser's print dialog -
//                  choose "Save as PDF" (same approach as
//                  monthly-report-export.php's format=print).
//
// PDF FIXED 2026-09-24: format=pdf used to hand-write a PDF file that
// could only hold ONE page - every line was drawn on it 12pt apart from
// the top, so beyond roughly 65 rows the rest of the count ran off the
// bottom of the page and silently disappeared (and each line was cut at
// 145 characters). It's now the same print-ready HTML the Excel/Word
// exports already use, which the browser paginates properly, with the
// table header repeated on every printed page. No PDF library is needed.
require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/audit_log.php';
require_once '../includes/unit_label.php'; // 'PCS' shown as 'pcs' (2026-12-06)
require_once '../includes/report_header.php'; // shared letterhead (2026-12-08)

$reportId = filter_var($_GET['report_id'] ?? null, FILTER_VALIDATE_INT);
$format = strtolower(trim($_GET['format'] ?? ''));
if (!$reportId || !in_array($format, ['excel', 'pdf', 'word'], true)) {
    http_response_code(400);
    exit('Invalid report request.');
}

$stmt = $conn->prepare(
    "SELECT r.report_id, r.report_name, r.saved_at, r.total_items, r.total_count,
            r.snapshot_data, CONCAT(u.first_name, ' ', u.last_name) AS saved_by
     FROM inventory_count_reports r
     JOIN users u ON u.user_id = r.saved_by
     WHERE r.report_id = ? AND r.saved_by = ?"
);
$pharmacistId = (int) $_SESSION['user_id'];
$stmt->bind_param('ii', $reportId, $pharmacistId);
$stmt->execute();
$report = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$report) {
    http_response_code(404);
    exit('Report not found.');
}

$lines = json_decode($report['snapshot_data'], true);
if (!is_array($lines)) {
    http_response_code(500);
    exit('Report snapshot is invalid.');
}

$headers = ['Item #', 'Medicine', 'Unit', 'System Count', 'Staff Count', 'Final Count', 'Difference', 'Remarks'];
$rows = [];
foreach ($lines as $line) {
    $rows[] = [
        (string) ($line['item_number'] ?? ''),
        (string) ($line['medicine'] ?? ''),
        unit_label((string) ($line['unit'] ?? '')),
        (string) (int) ($line['system_count'] ?? 0),
        (string) (int) ($line['staff_count'] ?? 0),
        (string) (int) ($line['final_count'] ?? 0),
        (string) (int) ($line['difference'] ?? 0),
        (string) ($line['remarks'] ?? ''),
    ];
}

$baseName = preg_replace('/[^A-Za-z0-9_-]+/', '-', $report['report_name']) ?: 'inventory-count-report';
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
write_audit_log($conn, $pharmacistId, 'pharmacist', 'report_exported', 'reports', "Exported {$report['report_name']} as {$format}.");

function reportHtml(array $report, array $headers, array $rows, callable $escape, bool $forPrint = false): string
{
    $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>' . $escape((string) $report['report_name']) . '</title><style>'
        . 'body{font-family:Arial,sans-serif;color:#1c2733;padding:24px}h1{font-size:20px;color:#0f9c8d}'
        . 'p{font-size:12px;color:#6b7785}.closing{margin-top:18px;color:#3d4650}table{width:100%;border-collapse:collapse;font-size:11px}'
        . 'th,td{text-align:left;padding:7px;border:1px solid #dfe5ea}th{background:#e6fbf8;color:#0f766e}'
        . '.bar{margin-bottom:14px}.bar button{padding:8px 14px;font-size:13px;cursor:pointer}'
        . '@media print{.bar{display:none}body{padding:0}thead{display:table-header-group}tr{page-break-inside:avoid}}'
        // Shared letterhead (includes/report_header.php, 2026-12-08): the full
        // one with the seal on the PDF; text rows (name, address, email) in
        // Excel / Word, where an image path would not travel with the file.
        . ($forPrint ? report_letterhead_css() . '.rh-letterhead{margin-bottom:12px}' : '')
        . '</style></head><body>'
        . ($forPrint ? '<div class="bar"><button type="button" onclick="window.print()">Print / Save as PDF</button></div>' : '')
        . ($forPrint
            ? report_letterhead_html((string) $report['report_name'], '', '../' . REPORT_SEAL, true)
            : report_letterhead_text_html() . '<h1>' . $escape((string) $report['report_name']) . '</h1>')
        // 2026-12-09: no "Saved … | Total items | Total count" line under the
        // title - only the title; who saved it and when print after the table.
        . '<table><thead><tr>';
    foreach ($headers as $header) $html .= '<th>' . $escape($header) . '</th>';
    $html .= '</tr></thead><tbody>';
    foreach ($rows as $row) {
        $html .= '<tr>';
        foreach ($row as $cell) $html .= '<td>' . $escape($cell) . '</td>';
        $html .= '</tr>';
    }
    $html .= '</tbody></table>';
    $html .= '<p class="closing">Prepared by: <strong>' . $escape((string) $report['saved_by']) . '</strong> &nbsp;&middot;&nbsp; Saved <strong>'
        . $escape(date('F j, Y g:i A', strtotime((string) $report['saved_at']))) . '</strong></p>';
    if ($forPrint) {
        $html .= '<script>window.addEventListener("load",function(){window.print();});</script>';
    }
    return $html . '</body></html>';
}

if ($format === 'excel' || $format === 'word') {
    $extension = $format === 'excel' ? 'xls' : 'doc';
    $contentType = $format === 'excel' ? 'application/vnd.ms-excel' : 'application/msword';
    header('Content-Type: ' . $contentType . '; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $baseName . '.' . $extension . '"');
    echo reportHtml($report, $headers, $rows, $escape);
    exit;
}

// format=pdf: print-ready page (see the header comment).
header('Content-Type: text/html; charset=UTF-8');
echo reportHtml($report, $headers, $rows, $escape, true);

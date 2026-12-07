<?php
// includes/inspection_reports.php
// Search + filters for the Storage Inspector's Inspection History and
// Inspection Reports, and the Generate Report / Export PDF page
// (2026-10-07). Filters live in the URL (GET) - like the admin portal - so
// the report prints exactly what is on screen.

require_once __DIR__ . '/inspections.php';

/** Filters from the URL. */
function insp_filters(): array
{
    $g = fn(string $k) => trim((string) ($_GET[$k] ?? ''));
    $date = fn(string $v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
    return [
        'q'        => mb_substr($g('q'), 0, 80),
        'type'     => in_array($g('type'), ['po', 'donation'], true) ? $g('type') : '',
        'status'   => array_key_exists($g('status'), INSPECTION_STATUS) ? $g('status') : '',
        'from'     => $date($g('from')),
        'to'       => $date($g('to')),
        'supplier' => mb_substr($g('supplier'), 0, 150),
        'result'   => in_array($g('result'), ['complete', 'partial'], true) ? $g('result') : '',
        'problem'  => array_key_exists($g('problem'), INSPECTION_PROBLEMS) ? $g('problem') : '',
        'quick'    => in_array($g('quick'), ['complete', 'partial', 'problems'], true) ? $g('quick') : '',
    ];
}

/** URL query for the current filters (+ extra). */
function insp_query(array $f, array $extra = []): string
{
    return http_build_query(array_filter(array_merge($f, $extra), fn($v) => $v !== '' && $v !== null));
}

/**
 * Inspections matching the filters, newest first. $scope 'history' = every
 * status except draft; 'report' = inspected ones (waiting + confirmed).
 * $ignore: filter keys to skip (the panels count without the result filter).
 */
function insp_find(mysqli $conn, array $f, string $scope = 'history', array $ignore = []): array
{
    $where = ["i.status <> 'draft'"];
    if ($scope === 'report') {
        $where = ["i.status IN ('waiting','confirmed')"];
    }
    $types = '';
    $args = [];
    $use = fn(string $k) => !in_array($k, $ignore, true) && $f[$k] !== '';
    if ($use('q')) {
        $like = '%' . $f['q'] . '%';
        $where[] = "(i.iar_no LIKE ? OR COALESCE(i.po_no, po.po_no) LIKE ? OR i.donation_ref LIKE ? OR i.supplier_name LIKE ? OR i.donor_name LIKE ? OR i.dr_no LIKE ?
                     OR i.return_note LIKE ? OR EXISTS (SELECT 1 FROM inspection_items s JOIN inventory_medicines sm ON sm.medicine_id = s.medicine_id
                     WHERE s.inspection_id = i.inspection_id AND (sm.name LIKE ? OR s.lot_no LIKE ? OR s.problem_note LIKE ?))
                     OR EXISTS (SELECT 1 FROM inspection_items s WHERE s.inspection_id = i.inspection_id AND s.new_medicine_name LIKE ?))";
        $types .= str_repeat('s', 11);
        array_push($args, ...array_fill(0, 11, $like));
    }
    if ($use('type')) {
        $where[] = 'i.type = ?';
        $types .= 's';
        $args[] = $f['type'];
    }
    if ($use('status')) {
        $where[] = 'i.status = ?';
        $types .= 's';
        $args[] = $f['status'];
    }
    if ($use('from')) {
        $where[] = 'COALESCE(DATE(i.inspected_at), i.delivered_date) >= ?';
        $types .= 's';
        $args[] = $f['from'];
    }
    if ($use('to')) {
        $where[] = 'COALESCE(DATE(i.inspected_at), i.delivered_date) <= ?';
        $types .= 's';
        $args[] = $f['to'];
    }
    if ($use('supplier')) {
        $where[] = 'COALESCE(i.supplier_name, i.donor_name) = ?';
        $types .= 's';
        $args[] = $f['supplier'];
    }
    if ($use('result')) {
        $where[] = 'i.result = ?';
        $types .= 's';
        $args[] = $f['result'];
    }
    // Short / Excess come from the numbers (requested vs received) on PO lines.
    if ($use('problem')) {
        if ($f['problem'] === 'short' || $f['problem'] === 'excess') {
            $where[] = "EXISTS (SELECT 1 FROM inspection_items p WHERE p.inspection_id = i.inspection_id AND i.type = 'po' AND p.qty_delivered " . ($f['problem'] === 'short' ? '<' : '>') . " p.qty_ordered)";
        } else {
            $where[] = 'EXISTS (SELECT 1 FROM inspection_items p WHERE p.inspection_id = i.inspection_id AND p.problem_type = ?)';
            $types .= 's';
            $args[] = $f['problem'];
        }
    }
    if (!in_array('quick', $ignore, true)) {
        if ($f['quick'] === 'complete' || $f['quick'] === 'partial') {
            $where[] = 'i.result = ?';
            $types .= 's';
            $args[] = $f['quick'];
        }
        if ($f['quick'] === 'problems') {
            $where[] = "EXISTS (SELECT 1 FROM inspection_items p WHERE p.inspection_id = i.inspection_id AND (p.problem_type IS NOT NULL OR p.qty_rejected > 0 OR (i.type = 'po' AND p.qty_delivered <> p.qty_ordered)))";
        }
    }
    $sql = "SELECT i.inspection_id, i.iar_no, i.type, i.status, i.result, i.return_note, i.inspected_at, i.delivered_date, i.confirmed_at,
                   COALESCE(i.po_no, po.po_no) AS po_no, pr.pr_no, i.donation_ref, COALESCE(i.supplier_name, i.donor_name) AS who,
                   CONCAT_WS(' ', cu.first_name, cu.last_name) AS confirmed_name,
                   (SELECT COUNT(*) FROM inspection_items a WHERE a.inspection_id = i.inspection_id) AS items,
                   (SELECT COALESCE(SUM(a.qty_ordered), 0) FROM inspection_items a WHERE a.inspection_id = i.inspection_id) AS ordered,
                   (SELECT COALESCE(SUM(a.qty_delivered), 0) FROM inspection_items a WHERE a.inspection_id = i.inspection_id) AS delivered,
                   (SELECT COALESCE(SUM(a.qty_accepted), 0) FROM inspection_items a WHERE a.inspection_id = i.inspection_id) AS accepted,
                   (SELECT COALESCE(SUM(a.qty_rejected), 0) FROM inspection_items a WHERE a.inspection_id = i.inspection_id) AS rejected
            FROM inspections i
            LEFT JOIN purchase_orders po ON po.po_id = i.po_id
            LEFT JOIN purchase_requests pr ON pr.pr_id = i.pr_id
            LEFT JOIN users cu ON cu.user_id = i.confirmed_by
            WHERE " . implode(' AND ', $where) . "
            ORDER BY COALESCE(i.inspected_at, i.created_at) DESC, i.inspection_id DESC";
    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$args);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    foreach ($rows as &$r) {
        $r['short'] = $r['type'] === 'po' ? max(0, (int) $r['ordered'] - (int) $r['delivered']) : 0;
    }
    unset($r);
    return $rows;
}

/** Item-level problems (rejected / short / flagged) for the given inspections. */
function insp_problems(mysqli $conn, array $rows, array $f): array
{
    $ids = array_map(fn($r) => (int) $r['inspection_id'], $rows);
    if (!$ids) {
        return [];
    }
    $sql = "SELECT i.iar_no, i.type, COALESCE(DATE(i.inspected_at), i.delivered_date) AS day, COALESCE(i.po_no, po.po_no) AS po_no, i.donation_ref,
                   COALESCE(i.supplier_name, i.donor_name) AS who,
                   COALESCE(m.name, CONCAT(ii.new_medicine_name, ' ', COALESCE(ii.new_strength, ''), ' (', COALESCE(ii.new_form, ''), ')')) AS medicine,
                   COALESCE(m.unit, ii.new_unit) AS unit, ii.lot_no, ii.problem_type, ii.problem_note,
                   ii.item_condition, ii.qty_ordered, ii.qty_delivered,
                   ii.qty_rejected, GREATEST(ii.qty_ordered - ii.qty_delivered, 0) AS short_qty, i.type = 'po' AS is_po
            FROM inspection_items ii
            JOIN inspections i ON i.inspection_id = ii.inspection_id
            LEFT JOIN inventory_medicines m ON m.medicine_id = ii.medicine_id -- NULL: a new donated medicine (2026-12-07)
            LEFT JOIN purchase_orders po ON po.po_id = i.po_id
            WHERE ii.inspection_id IN (" . implode(',', $ids) . ") AND (ii.problem_type IS NOT NULL OR ii.qty_rejected > 0 OR (i.type = 'po' AND ii.qty_delivered <> ii.qty_ordered))
            ORDER BY day DESC, i.iar_no DESC, ii.item_id";
    $out = [];
    foreach ($conn->query($sql)->fetch_all(MYSQLI_ASSOC) as $p) {
        // 2026-10-09: a PO line can be off in quantity AND condition; the
        // variance (short / excess) is worked out from the numbers.
        $variance = '';
        if ($p['is_po']) {
            $variance = (int) $p['qty_delivered'] < (int) $p['qty_ordered'] ? 'short' : ((int) $p['qty_delivered'] > (int) $p['qty_ordered'] ? 'excess' : '');
        }
        $p['variance'] = $variance;
        $p['excess_qty'] = max(0, (int) $p['qty_delivered'] - (int) $p['qty_ordered']);
        if ($f['problem'] === 'short' || $f['problem'] === 'excess') {
            if ($variance !== $f['problem']) {
                continue;
            }
        } elseif ($f['problem'] !== '' && $p['problem_type'] !== $f['problem']) {
            continue;
        }
        if ($f['q'] !== '') {
            $hay = mb_strtolower(implode(' ', [$p['iar_no'], $p['po_no'], $p['donation_ref'], $p['who'], $p['medicine'], $p['lot_no'], $p['problem_note'], INSPECTION_PROBLEMS[$p['problem_type']] ?? '']));
            if (mb_strpos($hay, mb_strtolower($f['q'])) === false) {
                continue;
            }
        }
        $p['qty'] = (int) $p['qty_rejected'] > 0 ? (int) $p['qty_rejected'] : ((int) $p['short_qty'] ?: $p['excess_qty']);
        // What the problem column shows: condition, then variance.
        $parts = [];
        if ($p['item_condition'] !== null && $p['item_condition'] !== 'good' && $p['is_po']) {
            $parts[] = inspection_condition_label($p['item_condition']);
        } elseif ($p['problem_type'] !== null && !in_array($p['problem_type'], ['short', 'excess'], true)) {
            $parts[] = INSPECTION_PROBLEMS[$p['problem_type']] ?? 'Rejected';
        }
        if ($variance !== '') {
            $parts[] = $variance === 'short' ? 'Short ' . number_format((int) $p['short_qty']) : 'Excess ' . number_format($p['excess_qty']);
        }
        $p['problem_label'] = $parts ? implode(' · ', $parts) : (INSPECTION_PROBLEMS[$p['problem_type']] ?? 'Rejected');
        $out[] = $p;
    }
    return $out;
}

/** Suppliers and donors seen in inspections (for the filter list). */
function insp_parties(mysqli $conn): array
{
    return array_column($conn->query(
        "SELECT DISTINCT COALESCE(supplier_name, donor_name) AS w FROM inspections WHERE COALESCE(supplier_name, donor_name) IS NOT NULL ORDER BY w"
    )->fetch_all(MYSQLI_ASSOC), 'w');
}

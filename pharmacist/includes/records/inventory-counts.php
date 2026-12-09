<?php
// pharmacist/includes/records/inventory-counts.php
// Inventory Counts module for the PHARMACIST portal (2026-12-08), for the
// "Inventory Counts" tab of My Reports (pharmacist/reports.php). There was
// no records module for inventory counts, so this one follows the others.
//
// One row per count batch (inventory_count_batches) THIS pharmacist
// assigned - the same scope as pharmacist/inventory-count.php ("My Assigned
// Counts"), so the number of rows here is the number of counts on that page.
//
// Status is the same as on that page (includes/inventory_count_rules.php):
// Pending Count, Awaiting Review, Confirmed, plus Overdue (pending past its
// due date) and Too old to confirm (submitted more than IC_REVIEW_DAYS days
// ago) - worked out in SQL with the same rules.
//
// Variance compares the shelf count with the stock the count is checked
// against (expected_count, the stock when it was submitted; system_count
// for older counts): the staff count while awaiting review, the final count
// once confirmed. Shown as "2 items off (net -5)" or "No variance"; nothing
// for a count not yet submitted.
//
// Export: a confirmed count's saved report (inventory_count_reports) keeps
// its Excel / Word / PDF exports (report-export.php) and the RPCI form
// (print-rpci.php) as buttons in the row - only for reports this
// pharmacist saved, the same rule report-export.php enforces. These buttons
// are screen-only (the 'links' column type); a printed report leaves them out.

require_once __DIR__ . '/../../../includes/inventory_count_rules.php';
require_once __DIR__ . '/../../../includes/unit_label.php';

$me = (int) ($_SESSION['user_id'] ?? 0);

// The count's state, as ic_state() works it out in PHP.
$stateSql = "CASE
    WHEN icb.status = 'pending' AND icb.due_date IS NOT NULL AND icb.due_date < CURDATE() THEN 'overdue'
    WHEN icb.status = 'submitted' AND icb.submitted_at IS NOT NULL
         AND NOW() > DATE_ADD(icb.submitted_at, INTERVAL " . (int) IC_REVIEW_DAYS . " DAY) THEN 'stale'
    ELSE icb.status END";

// Per line: the shelf count (final once confirmed) and what it is checked against.
$shelf = "CASE WHEN icb.status = 'confirmed' THEN COALESCE(i.final_count, i.staff_count) ELSE i.staff_count END";
$expected = 'COALESCE(i.expected_count, i.system_count)';
$offSql = "(SELECT COUNT(*) FROM inventory_count_items i WHERE i.batch_id = icb.batch_id
            AND ($shelf) IS NOT NULL AND ($shelf) <> $expected)";
$netSql = "(SELECT COALESCE(SUM(($shelf) - $expected), 0) FROM inventory_count_items i
            WHERE i.batch_id = icb.batch_id AND ($shelf) IS NOT NULL)";
$totalSql = '(SELECT COUNT(*) FROM inventory_count_items i WHERE i.batch_id = icb.batch_id)';
$countedSql = '(SELECT COUNT(*) FROM inventory_count_items i WHERE i.batch_id = icb.batch_id AND i.staff_count IS NOT NULL)';

$labels = ic_state_labels();

return [
    'key' => 'inventory-counts',
    'title' => 'Inventory Counts',
    'singular' => 'Inventory Count',
    'report_name' => 'Inventory Counts',
    'page' => 'inventory-count.php',

    'from' => 'inventory_count_batches icb
               JOIN users su ON su.user_id = icb.assigned_to
               LEFT JOIN users cu ON cu.user_id = icb.confirmed_by
               LEFT JOIN inventory_count_reports r ON r.batch_id = icb.batch_id',
    'base_where' => ["icb.assigned_by = $me"],
    'id_column' => 'icb.batch_id',

    'date_column' => 'icb.assigned_at',
    'date_label' => 'Date Assigned',

    'search' => [
        'cols' => ['icb.batch_number', "CONCAT(su.first_name, ' ', su.last_name)"],
        'raw' => ['EXISTS (SELECT 1 FROM inventory_count_items si JOIN inventory_medicines sm ON sm.medicine_id = si.medicine_id
                   WHERE si.batch_id = icb.batch_id AND sm.name LIKE ?)'],
        'placeholder' => 'Search count number, staff or medicine...',
    ],

    'filters' => [
        'status' => [
            'label' => 'Status',
            'options' => $labels,
            'where' => fn($v) => ["($stateSql) = ?", 's', [$v]],
        ],
        'staff' => [
            'label' => 'Counted By',
            'all_label' => 'All staff',
            'options_fn' => function (mysqli $conn) use ($me): array {
                $out = [];
                $res = $conn->query(
                    "SELECT DISTINCT u.user_id, u.first_name, u.last_name
                     FROM inventory_count_batches b JOIN users u ON u.user_id = b.assigned_to
                     WHERE b.assigned_by = $me ORDER BY u.first_name, u.last_name"
                );
                while ($res && ($r = $res->fetch_assoc())) {
                    $out[(string) $r['user_id']] = trim($r['first_name'] . ' ' . $r['last_name']);
                }
                return $out;
            },
            'where' => fn($v) => ['icb.assigned_to = ?', 'i', [(int) $v]],
        ],
        'variance' => [
            'label' => 'Variance',
            'all_label' => 'Any',
            'options' => ['with' => 'With variance', 'none' => 'No variance'],
            'where' => fn($v) => $v === 'with'
                ? ["icb.status <> 'pending' AND $offSql > 0", '', []]
                : ["icb.status <> 'pending' AND $offSql = 0", '', []],
        ],
    ],

    'columns' => [
        ['key' => 'batch_number', 'label' => 'Count No.', 'sql' => 'icb.batch_number'],
        ['key' => 'staff', 'label' => 'Counted By', 'sql' => "CONCAT(su.first_name, ' ', su.last_name)"],
        ['key' => 'items', 'label' => 'Items Counted', 'sql' => "CONCAT($countedSql, ' of ', $totalSql)"],
        ['key' => 'assigned', 'label' => 'Assigned', 'sql' => 'icb.assigned_at', 'type' => 'date'],
        ['key' => 'due', 'label' => 'Due', 'sql' => 'icb.due_date', 'type' => 'date'],
        [
            'key' => 'state',
            'label' => 'Status',
            'sql' => $stateSql,
            'type' => 'pill',
            'pill_map' => [
                'pending' => [$labels['pending'], 'amber'],
                'submitted' => [$labels['submitted'], 'blue'],
                'confirmed' => [$labels['confirmed'], 'green'],
                'overdue' => [$labels['overdue'], 'red'],
                'stale' => [$labels['stale'], 'gray'],
            ],
        ],
        [
            'key' => 'variance',
            'label' => 'Variance',
            'sql' => "CASE WHEN icb.status = 'pending' THEN NULL
                           WHEN $offSql = 0 THEN 'No variance'
                           ELSE CONCAT($offSql, IF($offSql = 1, ' item', ' items'), ' off (net ',
                                       IF($netSql > 0, '+', ''), $netSql, ')') END",
        ],
        ['key' => 'confirmed', 'label' => 'Confirmed', 'sql' => 'icb.confirmed_at', 'type' => 'datetime'],
        [
            'key' => 'export',
            'label' => 'Export',
            'sql' => "CASE WHEN icb.status = 'confirmed' AND r.saved_by = $me THEN r.report_id END",
            'type' => 'links',
            'links' => [
                ['Excel', 'report-export.php?report_id={v}&format=excel'],
                ['Word', 'report-export.php?report_id={v}&format=word'],
                ['PDF', 'report-export.php?report_id={v}&format=pdf', true, 'Opens a print-ready page. Choose Save as PDF in the print dialog.'],
                ['RPCI', 'print-rpci.php?report_id={v}', true, 'Report on the Physical Count of Inventories (COA form)'],
            ],
        ],
    ],

    // Same order as the Inventory Count page: newest assignment first.
    'default_sort' => 'icb.assigned_at DESC, icb.batch_id DESC',
    'default_sort_label' => 'Newest first',
    'sorts' => [
        'oldest' => ['label' => 'Oldest first', 'sql' => 'icb.assigned_at ASC, icb.batch_id ASC'],
        'due' => ['label' => 'Due date (soonest)', 'sql' => 'icb.due_date IS NULL, icb.due_date ASC, icb.batch_id ASC'],
        'variance' => ['label' => 'Most items off', 'sql' => "$offSql DESC, icb.assigned_at DESC"],
    ],

    'empty_text' => 'No inventory counts match your search or filters.',

    'detail' => function (mysqli $conn, int $id) use ($me, $labels): ?array {
        $stmt = $conn->prepare(
            "SELECT icb.*, CONCAT(su.first_name, ' ', su.last_name) AS staff,
                    CONCAT(cu.first_name, ' ', cu.last_name) AS confirmer, r.report_name, r.saved_by
             FROM inventory_count_batches icb
             JOIN users su ON su.user_id = icb.assigned_to
             LEFT JOIN users cu ON cu.user_id = icb.confirmed_by
             LEFT JOIN inventory_count_reports r ON r.batch_id = icb.batch_id
             WHERE icb.batch_id = ? AND icb.assigned_by = ?"
        );
        $stmt->bind_param('ii', $id, $me);
        $stmt->execute();
        $b = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$b) {
            return null; // not one of this pharmacist's counts
        }
        $state = ic_state($b);
        $tone = ['pending' => 'gray', 'submitted' => 'blue', 'confirmed' => 'green', 'overdue' => 'danger', 'stale' => 'gray'][$state] ?? 'gray';
        $fmt = fn($d, $f = 'M j, Y g:i A') => $d ? date($f, strtotime($d)) : null;

        $stmt = $conn->prepare(
            'SELECT m.name, m.unit, i.system_count, i.expected_count, i.staff_count, i.final_count, i.remarks
             FROM inventory_count_items i JOIN inventory_medicines m ON m.medicine_id = i.medicine_id
             WHERE i.batch_id = ? ORDER BY m.name'
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $submitted = $b['status'] !== 'pending';
        $rows = [];
        $off = 0;
        $counted = 0;
        foreach ($items as $it) {
            $exp = (int) ($it['expected_count'] ?? $it['system_count']);
            $shelf = $b['status'] === 'confirmed' ? ($it['final_count'] ?? $it['staff_count']) : $it['staff_count'];
            if ($it['staff_count'] !== null) {
                $counted++;
            }
            $var = $shelf === null ? null : (int) $shelf - $exp;
            if ($var) {
                $off++;
            }
            $rows[] = [
                $it['name'],
                $submitted ? number_format($exp) . ' ' . unit_label($it['unit']) : '—',
                $it['staff_count'] !== null ? number_format((int) $it['staff_count']) : '—',
                $it['final_count'] !== null ? number_format((int) $it['final_count']) : '—',
                $var === null || !$submitted ? '—' : ($var > 0 ? '+' : '') . number_format($var),
                (string) ($it['remarks'] ?? ''),
            ];
        }

        return [
            'title' => $b['batch_number'],
            'subtitle' => 'Inventory count · ' . $b['staff'],
            'badge' => ['label' => $labels[$state] ?? ucfirst($state), 'tone' => $tone],
            'facts' => [
                ['Counted by', $b['staff']],
                ['Items', $counted . ' of ' . count($items) . ' counted'],
                ['Variance', $submitted ? ($off === 0 ? 'No variance' : $off . ($off === 1 ? ' item' : ' items') . ' off') : null],
                ['Due', $fmt($b['due_date'], 'M j, Y')],
            ],
            'sections' => [
                ['title' => 'Count', 'rows' => [
                    ['Count no.', $b['batch_number']],
                    ['Status', $labels[$state] ?? ucfirst($state)],
                    ['Counted by', $b['staff']],
                    ['Assigned', $fmt($b['assigned_at'])],
                    ['Due', $fmt($b['due_date'], 'M j, Y')],
                    ['Submitted', $fmt($b['submitted_at'])],
                    ['Confirmed', $b['confirmed_at'] ? $fmt($b['confirmed_at']) . ($b['confirmer'] ? ' by ' . $b['confirmer'] : '') : null],
                    ['Saved report', ($b['report_name'] && (int) $b['saved_by'] === $me) ? $b['report_name'] : null],
                    ['Instructions', $b['notes']],
                ]],
                ['title' => 'Items', 'table' => [
                    'headers' => ['Medicine', 'Expected', 'Staff Count', 'Final Count', 'Variance', 'Remarks'],
                    'rows' => $rows,
                ]],
            ],
            'link' => ['label' => 'Open Inventory Count', 'href' => 'inventory-count.php'],
        ];
    },
];

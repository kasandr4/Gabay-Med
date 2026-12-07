<?php
require_once __DIR__ . '/../../../includes/unit_label.php'; // 'PCS' shown as 'pcs' (2026-12-06)
// admin/includes/records/stock-issued.php
// Stock Issued module (EXIT LOG LEVEL) for the shared admin records
// engine - CHECKPOINT 6, 2026-09-22.
//
// The plan's "Stock Issued" report. One row per medicine_exit_log entry:
// stock leaving the pharmacy, who released it, and why.
//
// SCHEMA NOTES:
//   * Every exit is tied to EITHER a prescription (out-patient dispensing)
//     or a confinement discharge medication (take-home meds at discharge),
//     or neither, in which case it was recorded directly at the counter.
//     There is no "reason" column - the reason is which of those two
//     foreign keys is set, which is what the Reason filter uses.
//   * There is no damaged-stock or wastage concept anywhere in this
//     schema, so issued stock is dispensing only. Count corrections are
//     medicine_batches rows with source 'count_adjustment' and are
//     reported on the Stock Batches page instead.
//   * boxes_scanned exists alongside units_deducted from the barcode
//     workflow; units are what actually moves, so units are reported.

return [
    'key'      => 'stock-issued',
    // Plural reads in sentences like "Showing 1-5 of 5 stock issues",
    // so the module's plural is "Stock Issues"; the page heading stays
    // "Stock Issued" because that is what the report is called.
    'title'    => 'Stock Issues',
    'singular' => 'Stock Issue',
    'page'     => 'stock-issued.php',

    'from' => 'medicine_exit_log l
               JOIN inventory_medicines im ON im.medicine_id = l.medicine_id
               LEFT JOIN medicine_names mn ON mn.generic_id = im.generic_id
               LEFT JOIN users s ON s.user_id = l.staff_id
               LEFT JOIN medicine_batches b ON b.batch_id = l.batch_id',
    'base_where' => [],
    'id_column'  => 'l.log_id',

    'date_column' => 'l.scanned_at',
    'date_label'  => 'Date Issued',

    'search' => [
        'cols' => ['im.name', 'mn.name', 'l.barcode', "CONCAT(s.first_name, ' ', s.last_name)", 'b.batch_no'],
        'id_column'   => 'l.log_id',
        'placeholder' => 'Search medicine, generic, staff, barcode or batch no...',
    ],

    'filters' => [
        'reason' => [
            'label'     => 'Reason',
            'all_label' => 'All Reasons',
            'type'      => 'select',
            'options'   => [
                'prescription' => 'Prescription (out-patient)',
                'discharge'    => 'Discharge medication',
                'manual'       => 'Recorded at the counter',
            ],
            'where' => function ($v) {
                switch ($v) {
                    case 'prescription': return ['l.prescription_id IS NOT NULL', '', []];
                    case 'discharge':    return ['l.confinement_discharge_medication_id IS NOT NULL', '', []];
                    default: return ['l.prescription_id IS NULL AND l.confinement_discharge_medication_id IS NULL', '', []];
                }
            },
        ],

        'staff' => [
            'label'     => 'Released By',
            'all_label' => 'All Staff',
            'type'      => 'select',
            'options_fn' => function (mysqli $conn) {
                $out = [];
                $res = $conn->query(
                    "SELECT DISTINCT u.user_id, u.first_name, u.last_name
                     FROM medicine_exit_log l JOIN users u ON u.user_id = l.staff_id
                     ORDER BY u.last_name, u.first_name"
                );
                while ($r = $res->fetch_assoc()) {
                    $out[(string) $r['user_id']] = $r['first_name'] . ' ' . $r['last_name'];
                }
                return $out;
            },
            'where' => fn($v) => ['l.staff_id = ?', 'i', [(int) $v]],
        ],

        'medicine' => [
            'label'       => 'Medicine',
            'type'        => 'text',
            'placeholder' => 'Medicine name contains...',
            'where'       => fn($v) => ['im.name LIKE ?', 's', ['%' . al_like_escape($v) . '%']],
        ],
    ],

    'columns' => [
        ['key' => 'log_id',   'label' => 'ID',       'sql' => 'l.log_id'],
        ['key' => 'issued',   'label' => 'Issued',   'sql' => 'l.scanned_at', 'type' => 'datetime'],
        ['key' => 'medicine', 'label' => 'Medicine', 'sql' => 'im.name'],
        ['key' => 'units',    'label' => 'Units',    'sql' => 'l.units_deducted', 'type' => 'number'],
        ['key' => 'batch_no', 'label' => 'Batch No', 'sql' => 'b.batch_no'],
        ['key' => 'reason',   'label' => 'Reason',   'type' => 'pill',
            'sql' => "CASE WHEN l.prescription_id IS NOT NULL THEN 'prescription'
                           WHEN l.confinement_discharge_medication_id IS NOT NULL THEN 'discharge'
                           ELSE 'manual' END",
            'pill_map' => [
                'prescription' => ['Prescription', 'blue'],
                'discharge'    => ['Discharge medication', 'purple'],
                'manual'       => ['Counter', 'gray'],
            ]],
        ['key' => 'staff',    'label' => 'Released By', 'sql' => "CONCAT(s.first_name, ' ', s.last_name)"],
    ],

    'default_sort' => 'l.scanned_at DESC, l.log_id DESC',
    'sorts' => [
        'oldest'   => ['label' => 'Oldest first', 'sql' => 'l.scanned_at ASC, l.log_id ASC'],
        'units'    => ['label' => 'Most units first', 'sql' => 'l.units_deducted DESC'],
        'medicine' => ['label' => 'Medicine (A–Z)', 'sql' => 'im.name ASC, l.scanned_at DESC'],
    ],

    'metrics' => [
        ['key' => 'total',        'label' => 'Stock Issues', 'preset' => [], 'accent' => 'teal', 'icon' => 'box'],
        ['key' => 'prescription', 'label' => 'From Prescriptions', 'preset' => ['reason' => 'prescription'], 'accent' => 'blue', 'icon' => 'file'],
        ['key' => 'discharge',    'label' => 'Discharge Medication', 'preset' => ['reason' => 'discharge'], 'accent' => 'purple', 'icon' => 'bed'],
        ['key' => 'manual',       'label' => 'Recorded at Counter', 'preset' => ['reason' => 'manual'], 'accent' => 'amber', 'icon' => 'box'],
    ],

    'summary_groups' => [
        ['label' => 'By Reason', 'sql' =>
            "CASE WHEN l.prescription_id IS NOT NULL THEN 'Prescription (out-patient)'
                  WHEN l.confinement_discharge_medication_id IS NOT NULL THEN 'Discharge medication'
                  ELSE 'Recorded at the counter' END"],
        ['label' => 'By Medicine', 'sql' => 'im.name'],
        ['label' => 'By Staff', 'sql' => "CONCAT(s.first_name, ' ', s.last_name)"],
    ],

    'detail' => function (mysqli $conn, int $id): ?array {
        $stmt = $conn->prepare(
            "SELECT l.*, im.name AS medicine, im.unit, im.current_stock,
                    mn.name AS generic_name,
                    CONCAT(s.first_name, ' ', s.last_name) AS staff,
                    b.batch_no, b.brand, b.expiry_date, b.units_remaining
             FROM medicine_exit_log l
             JOIN inventory_medicines im ON im.medicine_id = l.medicine_id
             LEFT JOIN medicine_names mn ON mn.generic_id = im.generic_id
             LEFT JOIN users s ON s.user_id = l.staff_id
             LEFT JOIN medicine_batches b ON b.batch_id = l.batch_id
             WHERE l.log_id = ? LIMIT 1"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $e = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$e) return null;

        // Where it went, if it is linked to a prescription.
        $rxRows = [];
        if ($e['prescription_id']) {
            $stmt = $conn->prepare(
                "SELECT rx.medicine_name, rx.quantity, rx.instructions, rx.status,
                        CONCAT(p.first_name, ' ', p.last_name) AS patient,
                        CONCAT('Dr. ', d.first_name, ' ', d.last_name) AS doctor
                 FROM prescriptions rx
                 LEFT JOIN users p ON p.user_id = rx.patient_id
                 LEFT JOIN users d ON d.user_id = rx.doctor_id
                 WHERE rx.prescription_id = ? LIMIT 1"
            );
            $stmt->bind_param('i', $e['prescription_id']);
            $stmt->execute();
            $rx = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($rx) {
                $rxRows = [
                    ['Reason', 'Prescription'],
                    ['Patient', $rx['patient']],
                    ['Prescribed by', $rx['doctor']],
                    ['Prescribed quantity', (string) $rx['quantity']],
                    ['Instructions', $rx['instructions']],
                    ['Prescription status', ucfirst($rx['status'])],
                ];
            }
        } elseif ($e['confinement_discharge_medication_id']) {
            $rxRows = [['Reason', 'Discharge medication'],
                       ['Discharge medication ID', (string) (int) $e['confinement_discharge_medication_id']]];
        } else {
            $rxRows = [['Reason', 'Recorded at the counter (not linked to a prescription)']];
        }

        return [
            'title'    => $e['medicine'],
            'subtitle' => 'Stock issue #' . $e['log_id'] . ' · ' . (int) $e['units_deducted'] . ' ' . unit_label($e['unit']),
            'badge'    => ['label' => date('M j, Y', strtotime($e['scanned_at'])), 'tone' => 'blue'],
            'facts'    => [
                ['Units', number_format((int) $e['units_deducted']) . ' ' . unit_label($e['unit'])],
                ['Reason', ($rxRows[0][0] ?? '') === 'Reason' ? $rxRows[0][1] : 'Prescription'],
                ['Released by', $e['staff']],
                ['Batch', $e['batch_no']],
            ],
            'sections' => [
                ['title' => 'Issue', 'rows' => [
                    ['Issued', date('M j, Y g:i A', strtotime($e['scanned_at']))],
                    ['Units deducted', number_format((int) $e['units_deducted']) . ' ' . unit_label($e['unit'])],
                    ['Boxes scanned', (string) (int) $e['boxes_scanned']],
                    ['Released by', $e['staff']],
                    ['Barcode', $e['barcode']],
                ]],
                ['title' => 'Destination', 'rows' => $rxRows],
                ['title' => 'Batch', 'rows' => [
                    ['Batch number', $e['batch_no']],
                    ['Brand', $e['brand']],
                    ['Batch expiry', $e['expiry_date'] ? date('M j, Y', strtotime($e['expiry_date'])) : null],
                    ['Units left in batch', $e['units_remaining'] !== null ? number_format((int) $e['units_remaining']) : null],
                ]],
                ['title' => 'Medicine', 'rows' => [
                    ['Medicine', $e['medicine']],
                    ['Generic', $e['generic_name']],
                    ['Stock on hand now', number_format((int) $e['current_stock']) . ' ' . unit_label($e['unit'])],
                ]],
            ],
        ];
    },
];

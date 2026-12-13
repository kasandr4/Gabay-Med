<?php
// admin/includes/records/laboratory.php
// Laboratory module definition for the shared admin records engine
// (includes/admin_list.php) - CHECKPOINT 5, 2026-09-22.
//
// Read-only. Accepting and completing lab requests stays in
// laboratory/queue.php (Laboratory portal), and ordering stays with the
// doctor; this page is the hospital-wide laboratory record: search,
// filters, metrics, detail panel, reports.
//
// SCHEMA NOTES (Checkpoint 0 audit):
//
//   * Status labels come from includes/status_labels.php
//     (get_lab_status_labels()), the single place that owns them, so this
//     page can't drift from laboratory/queue.php: 'accepted' displays as
//     "In Progress" and 'completed' as "Results Ready".
//
//   * lab_orders HAS NO DEPARTMENT COLUMN. Department here is the ordering
//     doctor's current department, which is an approximation: if a doctor
//     is later moved to another department, their old lab orders follow
//     them. Noted because the appointment module does NOT have this
//     problem (appointments store their own department_id).
//
//   * An order comes from EITHER a consultation (out-patient visit) or a
//     confinement (in-patient stay) - both columns are nullable and
//     exactly one is set in practice. That gives the "Ordered from" filter.
//
//   * RESULT VALUES (2026-10-14, 056_lab_results.sql) now live in
//     lab_results and are shown to the doctor and the patient. This admin
//     record still shows only the handling trail (collected, entered,
//     verified, released, referred out) and how many values were flagged -
//     never the values themselves, and nothing at all for a confidential
//     test (HIV). Two more statuses: Being Verified (waiting for the
//     pathologist) and Referred Out.
//
//   * Current data is 4 orders, all completed, so Pending and In Progress
//     legitimately show empty states.
//
//   * LR No. + Section columns (2026-09-23, lab rework Phase 3): each row
//     is still one test; LR No. is the doctor order it belongs to
//     (lab_requests, 035_laboratory_role_and_sections.sql) and Section is
//     the lab bench it was routed to. Both LEFT JOINs are one-to-one, so
//     counts/metrics are unchanged. A test with no section shows
//     "Unassigned" rather than a dash, because that's a real state the
//     lab needs to see, not missing data. A test ordered before LR
//     numbers existed shows a dash until the backfill script is re-run.

require_once __DIR__ . '/../../../includes/status_labels.php';

$labStatusLabels = get_lab_status_labels();
$labStatusPills = [
    'pending'   => [$labStatusLabels['pending'], 'amber'],
    'accepted'  => [$labStatusLabels['accepted'], 'blue'],
    'for_verification' => [$labStatusLabels['for_verification'], 'amber'],
    'referred'  => [$labStatusLabels['referred'], 'purple'],
    'completed' => [$labStatusLabels['completed'], 'green'],
];

return [
    'key'      => 'laboratory',
    'title'    => 'Laboratory Requests',
    'singular' => 'Laboratory Request',
    'page'     => 'laboratory.php',

    'from' => 'lab_orders l
               JOIN users p ON p.user_id = l.patient_id
               JOIN users d ON d.user_id = l.doctor_id
               LEFT JOIN departments dep ON dep.department_id = d.department_id
               LEFT JOIN lab_tests t ON t.lab_test_id = l.lab_test_id
               LEFT JOIN lab_requests lr ON lr.lab_request_id = l.lab_request_id
               LEFT JOIN lab_sections ls ON ls.section_id = l.section_id',
    'base_where' => [],
    'id_column'  => 'l.lab_order_id',

    'date_column' => 'l.created_at',
    'date_label'  => 'Date Ordered',

    'search' => [
        'cols' => [
            'l.test_name',
            "CONCAT(p.first_name, ' ', p.last_name)",
            "CONCAT(d.first_name, ' ', d.last_name)",
            't.category',
            'l.notes',
        ],
        'id_column'   => 'l.lab_order_id',
        'placeholder' => 'Search test, patient, doctor, category or request ID...',
    ],

    'filters' => [
        'status' => [
            'label'     => 'Status',
            'all_label' => 'All Statuses',
            'type'      => 'select',
            'options'   => $labStatusLabels,
            'where'     => fn($v) => ['l.status = ?', 's', [$v]],
        ],

        // Catalogue test, matched by name so orders written before a test
        // was catalogued (lab_test_id NULL) still line up with it.
        'test' => [
            'label'     => 'Test',
            'all_label' => 'All Tests',
            'type'      => 'select',
            'options_fn' => function (mysqli $conn) {
                $out = [];
                $res = $conn->query('SELECT test_name, is_active FROM lab_tests ORDER BY test_name');
                while ($r = $res->fetch_assoc()) {
                    $out[$r['test_name']] = $r['test_name'] . ((int) $r['is_active'] ? '' : ' (inactive)');
                }
                return $out;
            },
            'where' => fn($v) => ['l.test_name = ?', 's', [$v]],
        ],

        'category' => [
            'label'     => 'Category',
            'all_label' => 'All Categories',
            'type'      => 'select',
            'options_fn' => function (mysqli $conn) {
                $out = [];
                $res = $conn->query('SELECT DISTINCT category FROM lab_tests ORDER BY category');
                while ($r = $res->fetch_assoc()) {
                    $out[$r['category']] = $r['category'];
                }
                return $out;
            },
            'where' => fn($v) => ['t.category = ?', 's', [$v]],
        ],

        'doctor' => [
            'label'     => 'Ordering Doctor',
            'all_label' => 'All Doctors',
            'type'      => 'select',
            'options_fn' => function (mysqli $conn) {
                $out = [];
                $res = $conn->query(
                    "SELECT u.user_id, u.first_name, u.last_name, u.is_active
                     FROM users u WHERE u.role = 'doctor' AND u.archived_at IS NULL
                     ORDER BY u.last_name, u.first_name"
                );
                while ($r = $res->fetch_assoc()) {
                    $out[(string) $r['user_id']] = 'Dr. ' . $r['first_name'] . ' ' . $r['last_name']
                        . ((int) $r['is_active'] ? '' : ' (deactivated)');
                }
                return $out;
            },
            'where' => fn($v) => ['l.doctor_id = ?', 'i', [(int) $v]],
        ],

        // Doctor's current department - see the schema note above.
        'department' => [
            'label'     => 'Department',
            'all_label' => 'All Departments',
            'type'      => 'select',
            'options_fn' => function (mysqli $conn) {
                $out = [];
                $res = $conn->query('SELECT department_id, department_name, is_active FROM departments ORDER BY department_name');
                while ($r = $res->fetch_assoc()) {
                    $out[(string) $r['department_id']] = $r['department_name']
                        . ((int) $r['is_active'] ? '' : ' (inactive)');
                }
                return $out;
            },
            'where' => fn($v) => ['d.department_id = ?', 'i', [(int) $v]],
        ],

        // (2026-12-05: the separate "Patient" name filter was removed - the main
        // search box already finds a patient by name.)

        'origin' => [
            'label'     => 'Ordered From',
            'all_label' => 'Any Source',
            'type'      => 'select',
            'options'   => ['consultation' => 'Out-patient consultation', 'confinement' => 'Confinement (in-patient)'],
            'where'     => fn($v) => $v === 'consultation'
                ? ['l.consultation_id IS NOT NULL', '', []]
                : ['l.confinement_id IS NOT NULL', '', []],
        ],
    ],

    'columns' => [
        ['key' => 'order_id',   'label' => 'ID',       'sql' => 'l.lab_order_id'],
        ['key' => 'request_no', 'label' => 'LR No.',   'sql' => 'lr.request_no'],
        ['key' => 'ordered',    'label' => 'Ordered',  'sql' => 'l.created_at', 'type' => 'datetime'],
        ['key' => 'test',       'label' => 'Test',     'sql' => 'l.test_name'],
        ['key' => 'category',   'label' => 'Category', 'sql' => 't.category'],
        ['key' => 'section',    'label' => 'Section',  'sql' => "COALESCE(ls.name, 'Unassigned')"],
        ['key' => 'patient',    'label' => 'Patient',  'sql' => "CONCAT(p.first_name, ' ', p.last_name)"],
        ['key' => 'doctor',     'label' => 'Ordered By', 'sql' => "CONCAT('Dr. ', d.first_name, ' ', d.last_name)"],
        ['key' => 'department', 'label' => 'Department', 'sql' => 'dep.department_name'],
        [
            'key' => 'origin',
            'label' => 'Source',
            'type' => 'pill',
            'sql' => "IF(l.confinement_id IS NOT NULL, 'confinement', 'consultation')",
            'pill_map' => ['confinement' => ['In-patient', 'purple'], 'consultation' => ['Out-patient', 'blue']]
        ],
        [
            'key' => 'status',
            'label' => 'Status',
            'sql' => 'l.status',
            'type' => 'pill',
            'pill_map' => $labStatusPills
        ],
    ],

    'default_sort' => 'l.created_at DESC, l.lab_order_id DESC',
    'sorts' => [
        'oldest'  => ['label' => 'Oldest first',  'sql' => 'l.created_at ASC, l.lab_order_id ASC'],
        'test'    => ['label' => 'Test (A–Z)',    'sql' => 'l.test_name ASC, l.created_at DESC'],
        'patient' => ['label' => 'Patient (A–Z)', 'sql' => 'p.last_name ASC, p.first_name ASC'],
    ],

    'metrics' => [
        ['key' => 'total',     'label' => 'Total Requests', 'preset' => [], 'accent' => 'teal', 'icon' => 'flask'],
        ['key' => 'pending',   'label' => 'Pending Requests', 'preset' => ['status' => 'pending'], 'accent' => 'amber', 'icon' => 'clock'],
        ['key' => 'accepted',  'label' => 'In Progress', 'preset' => ['status' => 'accepted'], 'accent' => 'blue', 'icon' => 'flask'],
        ['key' => 'for_verification', 'label' => 'Being Verified', 'preset' => ['status' => 'for_verification'], 'accent' => 'amber', 'icon' => 'clock'],
        ['key' => 'completed', 'label' => 'Results Ready', 'preset' => ['status' => 'completed'], 'accent' => 'green', 'icon' => 'check'],
        // ("From Confinement" removed 2026-12-05 - the Ordered From filter covers it.)
    ],

    'summary_groups' => [
        ['label' => 'By Status', 'sql' => 'l.status', 'labels' => $labStatusLabels],
        ['label' => 'By Test', 'sql' => 'l.test_name'],
        ['label' => 'By Category', 'sql' => 't.category'],
        ['label' => 'By Ordering Doctor', 'sql' => "CONCAT('Dr. ', d.first_name, ' ', d.last_name)"],
        ['label' => 'By Source', 'sql' => "IF(l.confinement_id IS NOT NULL, 'Confinement (in-patient)', 'Out-patient consultation')"],
    ],

    // ------------------------------------------------------------------
    // Detail panel: the request, its timeline, and the visit it came from.
    // ------------------------------------------------------------------
    'detail' => function (mysqli $conn, int $id) use ($labStatusPills): ?array {
        $stmt = $conn->prepare(
            "SELECT l.*, t.category,
                    CONCAT(p.first_name, ' ', p.last_name) AS patient_name,
                    p.phone_number AS patient_phone,
                    CONCAT('Dr. ', d.first_name, ' ', d.last_name) AS doctor_name,
                    dep.department_name,
                    CONCAT(acc.first_name, ' ', acc.last_name) AS accepted_by_name,
                    CONCAT(com.first_name, ' ', com.last_name) AS completed_by_name,
                    CONCAT(ent.first_name, ' ', ent.last_name) AS entered_by_name,
                    t.is_confidential,
                    (SELECT COUNT(*) FROM lab_results r WHERE r.lab_order_id = l.lab_order_id AND r.value IS NOT NULL) AS result_count,
                    (SELECT COUNT(*) FROM lab_results r WHERE r.lab_order_id = l.lab_order_id AND r.flag <> '') AS flagged_count
             FROM lab_orders l
             JOIN users p ON p.user_id = l.patient_id
             JOIN users d ON d.user_id = l.doctor_id
             LEFT JOIN departments dep ON dep.department_id = d.department_id
             LEFT JOIN lab_tests t ON t.lab_test_id = l.lab_test_id
             LEFT JOIN users acc ON acc.user_id = l.accepted_by
             LEFT JOIN users com ON com.user_id = l.completed_by
             LEFT JOIN users ent ON ent.user_id = l.entered_by
             WHERE l.lab_order_id = ? LIMIT 1"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $o = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$o) return null;

        $dt = fn($v) => $v ? date('M j, Y g:i A', strtotime($v)) : null;

        // Where the order came from: consultation or confinement.
        $originRows = [];
        if ($o['consultation_id']) {
            $stmt = $conn->prepare(
                "SELECT c.created_at, c.findings, c.outcome, a.slot_start, dep.department_name
                 FROM consultations c
                 LEFT JOIN appointments a ON a.appointment_id = c.appointment_id
                 LEFT JOIN departments dep ON dep.department_id = a.department_id
                 WHERE c.consultation_id = ? LIMIT 1"
            );
            $stmt->bind_param('i', $o['consultation_id']);
            $stmt->execute();
            $c = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $originRows = [
                ['Source', 'Out-patient consultation'],
                ['Visit date', $c && $c['slot_start'] ? $dt($c['slot_start']) : ($c ? $dt($c['created_at']) : null)],
                ['Visit department', $c['department_name'] ?? null],
                ['Findings', $c['findings'] ?? null],
            ];
        } elseif ($o['confinement_id']) {
            $stmt = $conn->prepare(
                "SELECT f.date_confined, f.discharge_date, f.room_location, f.clinical_status
                 FROM confinements f WHERE f.confinement_id = ? LIMIT 1"
            );
            $stmt->bind_param('i', $o['confinement_id']);
            $stmt->execute();
            $f = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $originRows = [
                ['Source', 'Confinement (in-patient)'],
                ['Admitted', $f ? date('M j, Y', strtotime($f['date_confined'])) : null],
                ['Discharged', $f && $f['discharge_date'] ? date('M j, Y', strtotime($f['discharge_date'])) : 'Still confined'],
                ['Room', $f['room_location'] ?? null],
            ];
        } else {
            $originRows = [['Source', 'Not linked to a consultation or confinement']];
        }

        // Other tests ordered in the same batch (same visit, same moment).
        $siblings = [];
        $stmt = $conn->prepare(
            "SELECT l2.lab_order_id, l2.test_name, l2.status, l2.created_at
             FROM lab_orders l2
             WHERE l2.patient_id = ? AND l2.lab_order_id <> ?
               AND ((l2.consultation_id IS NOT NULL AND l2.consultation_id = ?)
                 OR (l2.confinement_id IS NOT NULL AND l2.confinement_id = ?))
             ORDER BY l2.created_at ASC"
        );
        $consId = $o['consultation_id'] !== null ? (int) $o['consultation_id'] : 0;
        $confId = $o['confinement_id'] !== null ? (int) $o['confinement_id'] : 0;
        $patientId = (int) $o['patient_id'];
        $stmt->bind_param('iiii', $patientId, $id, $consId, $confId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $siblings[] = [
                '#' . $r['lab_order_id'],
                $r['test_name'],
                $labStatusPills[$r['status']][0] ?? $r['status'],
                date('M j, Y', strtotime($r['created_at'])),
            ];
        }
        $stmt->close();

        // The patient's other lab history, most recent first.
        $history = [];
        $stmt = $conn->prepare(
            "SELECT created_at, test_name, status FROM lab_orders
             WHERE patient_id = ? AND lab_order_id <> ?
             ORDER BY created_at DESC LIMIT 5"
        );
        $stmt->bind_param('ii', $patientId, $id);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $history[] = [date('M j, Y', strtotime($r['created_at'])), $r['test_name'], $labStatusPills[$r['status']][0] ?? $r['status']];
        }
        $stmt->close();

        return [
            'title'    => $o['test_name'],
            'subtitle' => 'Request #' . $o['lab_order_id'] . ' · ' . $o['patient_name'],
            'badge'    => [
                'label' => $labStatusPills[$o['status']][0] ?? $o['status'],
                'tone'  => $labStatusPills[$o['status']][1] ?? 'gray'
            ],
            'facts'    => [
                ['Patient', $o['patient_name']],
                ['Ordered by', $o['doctor_name']],
                ['Ordered', $dt($o['created_at'])],
                ['Category', $o['category']],
            ],
            'sections' => [
                ['title' => 'Request', 'rows' => [
                    ['Test', $o['test_name']],
                    ['Category', $o['category']],
                    ['Ordered', $dt($o['created_at'])],
                    ['Ordered by', $o['doctor_name']],
                    ['Department', $o['department_name']],
                    ['Notes', $o['notes']],
                ]],
                ['title' => 'Patient', 'rows' => [
                    ['Name', $o['patient_name']],
                    ['Patient ID', (string) $patientId],
                    ['Phone', $o['patient_phone']],
                ]],
                // The handling trail only - result VALUES are for the
                // doctor and the patient (2026-10-14), never shown here.
                ['title' => 'Processing Timeline', 'rows' => [
                    ['Requested', $dt($o['created_at'])],
                    ['Sample collected', $o['accepted_at'] ? $dt($o['accepted_at']) : 'Not yet collected'],
                    ['Collected by', $o['accepted_by_name']],
                    ['Results entered', $o['entered_at'] ? $dt($o['entered_at']) : null],
                    ['Entered by', $o['entered_by_name']],
                    ['Returned for correction', $o['return_reason'] ? $dt($o['returned_at']) . ' — ' . $o['return_reason'] : null],
                    ['Referred out', $o['referred_at'] ? $dt($o['referred_at']) . ' — ' . $o['referred_to'] : null],
                    ['Released', $o['completed_at'] ? $dt($o['completed_at']) : 'Not yet released'],
                    ['Released by', $o['completed_by_name']],
                    ['Result', (int) $o['is_confidential'] === 1 ? 'Confidential test — not shown'
                        : ((int) $o['result_count'] > 0 ? $o['result_count'] . ' values entered · ' . $o['flagged_count'] . ' outside the normal range' : null)],
                    ['Critical value alert', $o['critical_notified_at'] ? 'Doctor alerted ' . $dt($o['critical_notified_at']) : null],
                ]],
                ['title' => 'Ordered From', 'rows' => $originRows],
                [
                    'title' => 'Other Tests From This Visit',
                    'empty' => 'No other tests were ordered with this one.',
                    'table' => ['headers' => ['Request', 'Test', 'Status', 'Ordered'], 'rows' => $siblings]
                ],
                [
                    'title' => "Patient's Other Laboratory Requests",
                    'empty' => 'No other laboratory requests for this patient.',
                    'table' => ['headers' => ['Ordered', 'Test', 'Status'], 'rows' => $history]
                ],
            ],
        ];
    },
];

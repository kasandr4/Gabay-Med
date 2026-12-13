<?php
// admin/includes/records/appointments.php
// Appointment module definition for the shared admin records engine
// (includes/admin_list.php) - CHECKPOINT 4, 2026-09-22.
//
// Read-only. Rescheduling and bulk reschedule stay in
// admin/doctor-schedule.php; check-in and walk-in booking stay in the
// staff portal. This page is the hospital-wide appointment record:
// search, filters, metrics, detail panel, reports.
//
// SCHEMA NOTES (Checkpoint 0 audit):
//
//   * The date everything hangs off is appointments.slot_start (the
//     scheduled visit), NOT created_at (when it was booked) - "today's
//     appointments" and every report period mean the visit date.
//
//   * status enum is pending | confirmed | completed | no_show |
//     cancelled. NOTHING in the current data uses 'pending': booking
//     writes 'confirmed' directly (the column default). The Pending
//     filter and metric card are kept anyway - decided 2026-09-22 - so
//     the status stays visible if the workflow ever writes it; it just
//     shows an empty state today.
//
//   * A cancelled appointment carries cancellation_reason since
//     024_direct_cancellation_with_reason.sql replaced the old
//     admin-approved cancellation-request flow.
//
//   * department_id is stored on the appointment itself, so department
//     filtering does not depend on the doctor's current department (a
//     doctor could be moved later without rewriting history).
//
//   * There is no billing, no room and no result data on an appointment -
//     nothing of that sort is surfaced here.

/** Options shared by the doctor filter and the detail panel. */
function appointments_doctor_options(mysqli $conn): array
{
    $out = [];
    $res = $conn->query(
        "SELECT u.user_id, u.first_name, u.last_name, u.is_active
         FROM users u WHERE u.role = 'doctor' AND u.archived_at IS NULL
         ORDER BY u.last_name, u.first_name"
    );
    while ($r = $res->fetch_assoc()) {
        // Deactivated doctors still own historical appointments, so they
        // stay filterable and are marked rather than hidden.
        $out[(string) $r['user_id']] = 'Dr. ' . $r['first_name'] . ' ' . $r['last_name']
            . ((int) $r['is_active'] ? '' : ' (deactivated)');
    }
    return $out;
}

$statusPills = [
    'pending'   => ['Pending', 'gray'],
    'confirmed' => ['Confirmed', 'blue'],
    'completed' => ['Completed', 'green'],
    'no_show'   => ['No-Show', 'amber'],
    'cancelled' => ['Cancelled', 'red'],
];

return [
    'key'      => 'appointments',
    'title'    => 'Appointments',
    'singular' => 'Appointment',
    'page'     => 'appointments.php',

    'from' => 'appointments a
               JOIN users p ON p.user_id = a.patient_id
               JOIN users d ON d.user_id = a.doctor_id
               JOIN departments dep ON dep.department_id = a.department_id',
    'base_where' => [],
    'id_column'  => 'a.appointment_id',

    'date_column' => 'a.slot_start',
    'date_label'  => 'Appointment Date',

    'search' => [
        'cols' => [
            "CONCAT(p.first_name, ' ', p.last_name)",
            "CONCAT(d.first_name, ' ', d.last_name)",
            'dep.department_name',
            'a.symptom_description',
            'a.symptom_details',
            'p.phone_number',
        ],
        'id_column'   => 'a.appointment_id',
        'placeholder' => 'Search patient, doctor, department, symptoms or appointment ID...',
    ],

    'filters' => [
        'status' => [
            'label'     => 'Status',
            'all_label' => 'All Statuses',
            'type'      => 'select',
            'options'   => [
                'pending'   => 'Pending',
                'confirmed' => 'Confirmed',
                'completed' => 'Completed',
                'no_show'   => 'No-Show',
                'cancelled' => 'Cancelled',
            ],
            'where' => fn($v) => ['a.status = ?', 's', [$v]],
        ],

        'doctor' => [
            'label'      => 'Doctor',
            'all_label'  => 'All Doctors',
            'type'       => 'select',
            'options_fn' => 'appointments_doctor_options',
            'where'      => fn($v) => ['a.doctor_id = ?', 'i', [(int) $v]],
        ],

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
            'where' => fn($v) => ['a.department_id = ?', 'i', [(int) $v]],
        ],

        // (2026-12-05: the separate "Patient" name filter was removed - the main
        // search box already finds a patient by name, and the box only crowded
        // the filter bar.)

        'source' => [
            'label'     => 'Booked By',
            'all_label' => 'All Sources',
            'type'      => 'select',
            'options'   => ['patient' => 'Patient (online)', 'walk_in' => 'Walk-in (front desk)'],
            'where'     => fn($v) => ['a.booking_source = ?', 's', [$v]],
        ],

        'checkin' => [
            'label'     => 'Admission',
            'all_label' => 'Any Admission',
            'type'      => 'select',
            'options'   => ['yes' => 'Admitted', 'no' => 'Not admitted'],
            'where'     => fn($v) => [$v === 'yes' ? 'a.checked_in_at IS NOT NULL' : 'a.checked_in_at IS NULL', '', []],
        ],

        'visit' => [
            'label'     => 'Visit Type',
            'all_label' => 'All Visit Types',
            'type'      => 'select',
            'options'   => ['follow_up' => 'Follow-up', 'new' => 'New visit'],
            'where'     => fn($v) => ['a.is_follow_up = ?', 'i', [$v === 'follow_up' ? 1 : 0]],
        ],
    ],

    'columns' => [
        ['key' => 'appt_id',    'label' => 'ID',         'sql' => 'a.appointment_id'],
        ['key' => 'slot',       'label' => 'Schedule',   'sql' => 'a.slot_start', 'type' => 'datetime'],
        ['key' => 'patient',    'label' => 'Patient',    'sql' => "CONCAT(p.first_name, ' ', p.last_name)"],
        ['key' => 'doctor',     'label' => 'Doctor',     'sql' => "CONCAT('Dr. ', d.first_name, ' ', d.last_name)"],
        ['key' => 'department', 'label' => 'Department', 'sql' => 'dep.department_name'],
        ['key' => 'symptoms',   'label' => 'Symptoms',   'sql' => 'a.symptom_description'],
        [
            'key' => 'source',
            'label' => 'Booked By',
            'sql' => 'a.booking_source',
            'type' => 'pill',
            'pill_map' => ['patient' => ['Online', 'blue'], 'walk_in' => ['Walk-in', 'purple']]
        ],
        [
            'key' => 'status',
            'label' => 'Status',
            'sql' => 'a.status',
            'type' => 'pill',
            'pill_map' => $statusPills
        ],
    ],

    'default_sort' => 'a.slot_start DESC, a.appointment_id DESC',
    'sorts' => [
        'oldest'  => ['label' => 'Oldest first',  'sql' => 'a.slot_start ASC, a.appointment_id ASC'],
        'patient' => ['label' => 'Patient (A–Z)', 'sql' => 'p.last_name ASC, p.first_name ASC'],
        'doctor'  => ['label' => 'Doctor (A–Z)',  'sql' => 'd.last_name ASC, a.slot_start DESC'],
    ],

    // "Today" presets use a custom range pinned to today's date, so the
    // card links to the same state its count was taken from.
    'metrics' => [
        [
            'key' => 'today',
            'label' => 'Appointments Today',
            'accent' => 'teal',
            'icon' => 'calendar',
            'preset' => ['range' => 'custom', 'from' => date('Y-m-d'), 'to' => date('Y-m-d')]
        ],
        [
            'key' => 'completed_today',
            'label' => 'Completed Today',
            'accent' => 'green',
            'icon' => 'check',
            'preset' => ['status' => 'completed', 'range' => 'custom', 'from' => date('Y-m-d'), 'to' => date('Y-m-d')]
        ],
        [
            'key' => 'pending',
            'label' => 'Pending',
            'accent' => 'amber',
            'icon' => 'clock',
            'preset' => ['status' => 'pending']
        ],
        [
            'key' => 'upcoming',
            'label' => 'Confirmed Upcoming',
            'accent' => 'blue',
            'icon' => 'calendar',
            'preset' => ['status' => 'confirmed']
        ],
        [
            'key' => 'no_show',
            'label' => 'No-Shows',
            'accent' => 'red',
            'icon' => 'alert',
            'preset' => ['status' => 'no_show']
        ],
    ],

    'summary_groups' => [
        [
            'label' => 'By Status',
            'sql' => 'a.status',
            'labels' => [
                'pending' => 'Pending',
                'confirmed' => 'Confirmed',
                'completed' => 'Completed',
                'no_show' => 'No-Show',
                'cancelled' => 'Cancelled'
            ]
        ],
        ['label' => 'By Department', 'sql' => 'dep.department_name'],
        ['label' => 'By Doctor', 'sql' => "CONCAT('Dr. ', d.first_name, ' ', d.last_name)"],
        [
            'label' => 'By Booking Source',
            'sql' => 'a.booking_source',
            'labels' => ['patient' => 'Patient (online)', 'walk_in' => 'Walk-in (front desk)']
        ],
    ],

    // ------------------------------------------------------------------
    // Detail panel: the whole visit, from booking through consultation.
    // ------------------------------------------------------------------
    'detail' => function (mysqli $conn, int $id) use ($statusPills): ?array {
        require_once __DIR__ . '/../../../includes/family.php';
        $stmt = $conn->prepare(
            "SELECT a.*, dep.department_name,
                    CONCAT(p.first_name, ' ', p.last_name) AS patient_name,
                    p.phone_number AS patient_phone, p.priority_type, p.birthdate AS patient_birthdate,
                    p.guardian_relationship,
                    CONCAT(g.first_name, ' ', g.last_name) AS guardian_name, g.phone_number AS guardian_phone, g.sex AS guardian_sex,
                    CONCAT('Dr. ', d.first_name, ' ', d.last_name) AS doctor_name,
                    rec.department_name AS recommended_department
             FROM appointments a
             JOIN users p ON p.user_id = a.patient_id
             LEFT JOIN users g ON g.user_id = p.guardian_id
             JOIN users d ON d.user_id = a.doctor_id
             JOIN departments dep ON dep.department_id = a.department_id
             LEFT JOIN departments rec ON rec.department_id = a.recommended_department_id
             WHERE a.appointment_id = ? LIMIT 1"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $a = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$a) return null;
        // "Covering for Dr. A" (doctor emergency hand-over, 2026-12-12).
        require_once __DIR__ . '/../../../includes/doctor_emergency.php';
        $cover = de_covering_for($conn, [(int) $a['appointment_id']])[(int) $a['appointment_id']] ?? null;
        if ($cover) {
            $a['doctor_name'] .= ' (covering for ' . $cover['name'] . ')';
        }

        $dt = fn($v) => $v ? date('M j, Y g:i A', strtotime($v)) : null;
        $priorityLabels = ['regular' => 'Regular', 'senior' => 'Senior Citizen', 'pwd' => 'PWD', 'ip' => 'Indigenous Person'];

        // Consultation written off the back of this appointment, if any.
        $stmt = $conn->prepare(
            "SELECT consultation_id, findings, clinical_notes, outcome, created_at,
                    chief_complaint, temp_c, pulse_rate, resp_rate, bp_systolic, bp_diastolic,
                    weight_kg, height_cm, o2_sat, vitals_not_taken, vitals_recorded_at
             FROM consultations WHERE appointment_id = ?
             ORDER BY created_at DESC, consultation_id DESC LIMIT 1"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $cons = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $outcomeLabels = [
            'consultation_only' => 'Consultation only',
            'prescribed'        => 'Prescribed medication',
            'follow_up'         => 'Follow-up scheduled',
            'admitted'          => 'Admitted (confined)',
        ];

        // Orders that came out of that consultation.
        $labs = [];
        $meds = [];
        if ($cons) {
            $stmt = $conn->prepare(
                "SELECT created_at, test_name, status FROM lab_orders
                 WHERE consultation_id = ? ORDER BY created_at ASC"
            );
            $stmt->bind_param('i', $cons['consultation_id']);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $labs[] = [date('M j, Y', strtotime($r['created_at'])), $r['test_name'], ucfirst($r['status'])];
            }
            $stmt->close();

            $stmt = $conn->prepare(
                "SELECT medicine_name, quantity, instructions, status FROM prescriptions
                 WHERE consultation_id = ? ORDER BY prescription_id ASC"
            );
            $stmt->bind_param('i', $cons['consultation_id']);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $meds[] = [$r['medicine_name'], (string) $r['quantity'], $r['instructions'], ucfirst($r['status'])];
            }
            $stmt->close();
        }

        // Reschedule trail.
        $history = [];
        $stmt = $conn->prepare(
            "SELECT changed_at, old_slot_start, new_slot_start, emergency_reason
             FROM appointment_reschedule_history WHERE appointment_id = ?
             ORDER BY changed_at ASC"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $history[] = [
                date('M j, Y', strtotime($r['changed_at'])),
                $dt($r['old_slot_start']),
                $dt($r['new_slot_start']),
                $r['emergency_reason'],
            ];
        }
        $stmt->close();

        $visitRows = [
            ['Scheduled', $dt($a['slot_start'])],
            ['Ends', $a['slot_end'] ? date('g:i A', strtotime($a['slot_end'])) : null],
            ['Department', $a['department_name']],
            ['Doctor', $a['doctor_name']],
            ['Visit type', (int) $a['is_follow_up'] ? 'Follow-up' : 'New visit'],
            ['Booked by', $a['booking_source'] === 'walk_in' ? 'Walk-in (front desk)' : 'Patient (online)'],
            ['Booked on', $dt($a['created_at'])],
            ['Time admitted', $a['checked_in_at'] ? $dt($a['checked_in_at']) : 'Not admitted'],
        ];
        if ($a['recommended_department'] && (int) $a['department_override']) {
            $visitRows[] = ['Department override', 'Booked into ' . $a['department_name']
                . ' instead of the suggested ' . $a['recommended_department']];
        }
        if ($a['status'] === 'cancelled') {
            $visitRows[] = ['Cancellation reason', $a['cancellation_reason']];
        }

        // Chief Complaint & Vital Signs (2026-12-07): one row per vital,
        // flagged readings amber / red for the patient's age on the visit
        // date; older consultations show "Not recorded".
        $vitalsSection = null;
        if ($cons) {
            require_once __DIR__ . '/../../../includes/vital_ranges.php';
            if (!vital_has_record($cons)) {
                $vitalsSection = ['title' => 'Chief Complaint & Vital Signs', 'text' => '', 'empty' => 'Not recorded'];
            } else {
                $vRows = [['Chief complaint', $cons['chief_complaint']]];
                foreach (vital_display_rows($cons, vital_age_on($a['patient_birthdate'], $a['slot_start']), true) as $vr) {
                    if ($vr['text'] === '') {
                        $vRows[] = [$vr['label'], null];
                        continue;
                    }
                    $tone = in_array($vr['tone'], ['warn', 'bad'], true) ? $vr['tone'] : null;
                    $vRows[] = [$vr['label'], ['lines' => [[[
                        't' => $vr['text'] . ($vr['flag'] !== '' ? ' — ' . $vr['flag'] : ''),
                        'tone' => $tone,
                    ]]]]];
                }
                $vitalsSection = ['title' => 'Chief Complaint & Vital Signs', 'rows' => $vRows];
            }
        }

        $consultationSection = $cons
            ? ['title' => 'Consultation', 'rows' => [
                ['Recorded', $dt($cons['created_at'])],
                ['Outcome', $outcomeLabels[$cons['outcome']] ?? $cons['outcome']],
                ['Findings', $cons['findings']],
                ['Clinical notes', $cons['clinical_notes']],
            ]]
            : [
                'title' => 'Consultation',
                'text' => '',
                'empty' => 'No consultation was recorded for this appointment.'
            ];

        return [
            'title'    => $a['patient_name'],
            'subtitle' => 'Appointment #' . $a['appointment_id'] . ' · ' . $a['department_name'],
            'badge'    => [
                'label' => $statusPills[$a['status']][0] ?? $a['status'],
                'tone'  => $statusPills[$a['status']][1] ?? 'gray'
            ],
            'facts'    => [
                ['Scheduled', $dt($a['slot_start'])],
                ['Doctor', $a['doctor_name']],
                ['Visit type', (int) $a['is_follow_up'] ? 'Follow-up' : 'New visit'],
                ['Booked by', $a['booking_source'] === 'walk_in' ? 'Walk-in' : 'Online'],
            ],
            // array_filter: the vital-signs section only exists when a
            // consultation was recorded.
            'sections' => array_values(array_filter([
                ['title' => 'Visit', 'rows' => $visitRows],
                ['title' => 'Patient', 'rows' => array_values(array_filter([
                    ['Name', $a['patient_name']],
                    ['Patient ID', (string) (int) $a['patient_id']],
                    // A child (2026-10-12, family members): their age, and
                    // the parent / guardian who booked and gets the updates.
                    $a['guardian_name'] ? ['Age', family_age_label($a['patient_birthdate']) . (family_is_minor($a['patient_birthdate']) ? ' (minor)' : '')] : null,
                    $a['guardian_name'] ? ['Parent / guardian', $a['guardian_name'] . ' (' . family_guardian_label($a['guardian_relationship'], $a['guardian_sex']) . ')'] : null,
                    ['Phone', $a['patient_phone'] ?? ($a['guardian_phone'] ? $a['guardian_phone'] . ' (parent)' : null)],
                    ['Classification', $priorityLabels[$a['priority_type']] ?? $a['priority_type']],
                ]))],
                [
                    'title' => 'Reported Symptoms',
                    'text' => $a['symptom_description']
                        . (!empty($a['symptom_details']) ? "\n\nPatient's own words: " . $a['symptom_details'] : '')
                        . (!empty($a['patient_notes']) ? "\n\nAnything else: " . $a['patient_notes'] : ''),
                    'empty' => 'No symptoms recorded.'
                ],
                $vitalsSection,
                $consultationSection,
                [
                    'title' => 'Laboratory Orders',
                    'empty' => 'No laboratory orders from this visit.',
                    'table' => ['headers' => ['Ordered', 'Test', 'Status'], 'rows' => $labs]
                ],
                [
                    'title' => 'Prescriptions',
                    'empty' => 'No prescriptions from this visit.',
                    'table' => ['headers' => ['Medicine', 'Qty', 'Instructions', 'Status'], 'rows' => $meds]
                ],
                [
                    'title' => 'Reschedule History',
                    'empty' => 'Never rescheduled.',
                    'table' => ['headers' => ['Changed', 'From', 'To', 'Reason'], 'rows' => $history]
                ],
            ])),
        ];
    },
];

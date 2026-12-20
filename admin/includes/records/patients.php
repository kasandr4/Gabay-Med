<?php
// admin/includes/records/patients.php
// Patient module definition for the shared admin records engine
// (includes/admin_list.php) - CHECKPOINT 2, 2026-09-22.
//
// Read-only. Creating, editing, archiving and blocking patient accounts
// stays in User Management, which already owns every one of those actions;
// this page is the hospital-wide patient record view: search, filters,
// metrics, detail panel and reports.
//
// SCHEMA NOTES (from the Checkpoint 0 audit - read before changing a query):
//
//   * "Patient" = users.role='patient' AND archived_at IS NULL. Same
//     definition as the dashboard's Total Patients card and User
//     Management's Patients tab. Archived accounts are excluded, matching
//     um_fetch_users().
//     EXCEPT (2026-12-06): a patient whose login was closed through an
//     approved "Close my account" request (includes/account_closure.php) is
//     archived but still listed here - only the login is closed, the medical
//     records are kept (DOH retention). Status "Account closed".
//
//   * "Currently confined" = confinements.discharge_date IS NULL. Same
//     condition the generated active_lock column enforces and the one
//     admin/dashboard.php and hospital-census.php now use.
//
//   * users.status='confined' is the ACCOUNT flag set at admit time, which
//     is a different thing from having an open confinement record. Both are
//     offered, as two clearly separate filters (Account Status vs
//     Confinement), rather than being silently merged.

return [
    'key'      => 'patients',
    'title'    => 'Patients',
    'singular' => 'Patient',
    'page'     => 'patients.php',

    // No joins: every filter below is an EXISTS subquery, so one users row
    // stays one result row and counts need no DISTINCT.
    'from'       => 'users u',
    'base_where' => ["u.role = 'patient'", "(u.archived_at IS NULL OR EXISTS (SELECT 1 FROM account_closure_requests acr WHERE acr.user_id = u.user_id AND acr.status = 'approved'))"],
    'id_column'  => 'u.user_id',

    'date_column' => 'u.created_at',
    'date_label'  => 'Date Registered',

    'search' => [
        'cols' => [
            // Full name with the optional middle name (043_middle_name.sql).
            "CONCAT_WS(' ', u.first_name, NULLIF(u.middle_name, ''), u.last_name)",
            'u.phone_number',
            'u.email',
            'u.philhealth_id',
            // A child is found by the parent's number too (2026-10-12).
            '(SELECT g.phone_number FROM users g WHERE g.user_id = u.guardian_id)',
        ],
        // PhilHealth numbers are saved as 12 digits (2026-12-08): a search
        // typed with dashes (12-3456...) is also tried without them.
        'digits_cols' => ['u.philhealth_id'],
        'id_column'   => 'u.user_id',
        'placeholder' => 'Search name, phone, email, PhilHealth or patient ID...',
    ],

    'filters' => [
        // Account status. Mirrors the same precedence User Management's
        // drawer uses (deactivated > guest > users.status).
        'status' => [
            'label'     => 'Account Status',
            'all_label' => 'All Statuses',
            'type'      => 'select',
            'options'   => [
                'active'      => 'Active',
                'guest'       => 'Guest (walk-in)',
                'family'      => 'Family member (child)',
                'blocked'     => 'Blocked',
                'confined'    => 'Confined',
                'deceased'    => 'Deceased',
                'deactivated' => 'Deactivated',
                'closed'      => 'Account closed',
            ],
            'where' => fn($v) => [
                "CASE WHEN u.archived_at IS NOT NULL THEN 'closed'
                  WHEN u.is_active = 0 THEN 'deactivated'
                      WHEN u.status <> 'active' THEN u.status
                      WHEN u.guardian_id IS NOT NULL AND u.password IS NULL THEN 'family'
                      WHEN u.account_status = 'guest' THEN 'guest'
                      ELSE 'active' END = ?",
                's',
                [$v],
            ],
        ],

        'confinement' => [
            'label'     => 'Confinement',
            'all_label' => 'Any Confinement',
            'type'      => 'select',
            'options'   => [
                'current' => 'Currently confined',
                'ever'    => 'Has been confined',
                'never'   => 'Never confined',
            ],
            'where' => function ($v) {
                if ($v === 'current') {
                    return ['EXISTS (SELECT 1 FROM confinements c WHERE c.patient_id = u.user_id AND c.discharge_date IS NULL)', '', []];
                }
                if ($v === 'ever') {
                    return ['EXISTS (SELECT 1 FROM confinements c WHERE c.patient_id = u.user_id)', '', []];
                }
                return ['NOT EXISTS (SELECT 1 FROM confinements c WHERE c.patient_id = u.user_id)', '', []];
            },
        ],

        // Called Classification since 2026-12-05 (filter, column, report breakdown).
        'priority' => [
            'label'     => 'Classification',
            'all_label' => 'All Classifications',
            'type'      => 'select',
            'options'   => [
                'any'     => 'Any special classification (Senior/PWD/IP)',
                'senior'  => 'Senior Citizen',
                'pwd'     => 'PWD',
                'ip'      => 'Indigenous Person',
                'regular' => 'Regular',
            ],
            'where' => fn($v) => $v === 'any'
                ? ["u.priority_type <> 'regular'", '', []]
                : ['u.priority_type = ?', 's', [$v]],
        ],

        // Age range (2026-12-05; replaced the Minors / Adults dropdown): "from 12
        // to 15". Two number filters that the grid toolbar draws as ONE "Age
        // range" cell. Age is whole years today; a patient with no birthdate
        // never matches.
        'age_from' => [
            'label' => 'Age from',
            'group' => 'age',
            'group_label' => 'Age range',
            'placeholder' => 'From',
            'hint' => 'age',
            'type' => 'number',
            'min' => 0,
            'max' => 120,
            'where' => fn($v) => ['u.birthdate IS NOT NULL AND TIMESTAMPDIFF(YEAR, u.birthdate, CURDATE()) >= ?', 'i', [(int) $v]],
        ],
        'age_to' => [
            'label' => 'Age to',
            'group' => 'age',
            'placeholder' => 'To',
            'type' => 'number',
            'min' => 0,
            'max' => 120,
            'where' => fn($v) => ['u.birthdate IS NOT NULL AND TIMESTAMPDIFF(YEAR, u.birthdate, CURDATE()) <= ?', 'i', [(int) $v]],
        ],

        // Children of one account - reached from User Management's
        // "N children" link (?guardian=ID). No dropdown of its own.
        'guardian' => [
            'label'   => 'Children of',
            'type'    => 'hidden',
            'where'   => fn($v) => ['u.guardian_id = ?', 'i', [(int) $v]],
            'display' => function (mysqli $conn, $v) {
                $st = $conn->prepare("SELECT CONCAT(first_name, ' ', last_name) FROM users WHERE user_id = ?");
                $id = (int) $v;
                $st->bind_param('i', $id);
                $st->execute();
                $name = $st->get_result()->fetch_row()[0] ?? ('#' . $id);
                $st->close();
                return $name;
            },
        ],

        'sex' => [
            'label'     => 'Sex',
            'all_label' => 'All Sexes',
            'type'      => 'select',
            'options'   => ['female' => 'Female', 'male' => 'Male'],
            'where'     => fn($v) => ['u.sex = ?', 's', [$v]],
        ],
    ],

    'columns' => [
        ['key' => 'patient_id', 'label' => 'Patient ID', 'sql' => 'u.user_id'],
        ['key' => 'name',       'label' => 'Patient',    'sql' => "CONCAT_WS(' ', u.first_name, NULLIF(u.middle_name, ''), u.last_name)"],
        // Babies show months ("11 mo") instead of "0" (2026-10-12).
        ['key' => 'age',        'label' => 'Age',        'sql' => "CASE WHEN u.birthdate IS NULL THEN NULL
                                                                     WHEN TIMESTAMPDIFF(YEAR, u.birthdate, CURDATE()) < 1 THEN CONCAT(TIMESTAMPDIFF(MONTH, u.birthdate, CURDATE()), ' mo')
                                                                     ELSE TIMESTAMPDIFF(YEAR, u.birthdate, CURDATE()) END"],
        ['key' => 'sex',        'label' => 'Sex',        'sql' => "CASE u.sex WHEN 'female' THEN 'Female' WHEN 'male' THEN 'Male' ELSE NULL END"],
        [
            'key' => 'priority',
            'label' => 'Classification',
            'sql' => 'u.priority_type',
            'type' => 'pill',
            'pill_map' => [
                'regular' => ['Regular', 'gray'],
                'senior'  => ['Senior Citizen', 'purple'],
                'pwd'     => ['PWD', 'blue'],
                'ip'      => ['Indigenous Person', 'teal'],
            ]
        ],
        // A child has no number of their own: the parent's, marked so.
        ['key' => 'contact',    'label' => 'Contact',    'sql' => "COALESCE(u.phone_number, CONCAT((SELECT g.phone_number FROM users g WHERE g.user_id = u.guardian_id), ' (parent)'))"],
        [
            'key' => 'confined',
            'label' => 'Confinement',
            'sql' =>
            "CASE WHEN EXISTS (SELECT 1 FROM confinements c WHERE c.patient_id = u.user_id AND c.discharge_date IS NULL)
                  THEN 'current'
                  WHEN EXISTS (SELECT 1 FROM confinements c WHERE c.patient_id = u.user_id)
                  THEN 'past' ELSE 'none' END",
            'type' => 'pill',
            'pill_map' => [
                'current' => ['Confined', 'green'],
                'past'    => ['Previously confined', 'gray'],
                'none'    => ['Outpatient only', 'gray'],
            ]
        ],
        [
            'key' => 'status',
            'label' => 'Status',
            'sql' =>
            "CASE WHEN u.archived_at IS NOT NULL THEN 'closed'
                  WHEN u.is_active = 0 THEN 'deactivated'
                  WHEN u.status <> 'active' THEN u.status
                  WHEN u.guardian_id IS NOT NULL AND u.password IS NULL THEN 'family'
                  WHEN u.account_status = 'guest' THEN 'guest'
                  ELSE 'active' END",
            'type' => 'pill',
            'pill_map' => [
                'active'      => ['Active', 'teal'],
                'guest'       => ['Guest', 'amber'],
                'family'      => ['Family member', 'blue'],
                'blocked'     => ['Blocked', 'red'],
                'confined'    => ['Confined', 'blue'],
                'deceased'    => ['Deceased', 'gray'],
                'deactivated' => ['Deactivated', 'gray'],
                'closed'      => ['Account closed', 'gray'],
            ]
        ],
        ['key' => 'registered', 'label' => 'Registered', 'sql' => 'u.created_at', 'type' => 'date'],
    ],

    'default_sort' => 'u.created_at DESC, u.user_id DESC',
    'sorts' => [
        'oldest'    => ['label' => 'Oldest registered', 'sql' => 'u.created_at ASC, u.user_id ASC'],
        'name_asc'  => ['label' => 'Name (A–Z)',        'sql' => 'u.last_name ASC, u.first_name ASC'],
        'name_desc' => ['label' => 'Name (Z–A)',        'sql' => 'u.last_name DESC, u.first_name DESC'],
    ],

    // Each preset is exactly what the card links to, so the number on the
    // card and the destination's result count are the same query.
    'metrics' => [
        ['key' => 'total',    'label' => 'Total Patients',   'preset' => [], 'accent' => 'teal',   'icon' => 'users'],
        ['key' => 'confined', 'label' => 'Confined Patients', 'preset' => ['confinement' => 'current'], 'accent' => 'green', 'icon' => 'bed'],
        ['key' => 'priority', 'label' => 'Special Classification', 'preset' => ['priority' => 'any'], 'accent' => 'purple', 'icon' => 'user'],
        ['key' => 'blocked',  'label' => 'Blocked Accounts',  'preset' => ['status' => 'blocked'], 'accent' => 'red',   'icon' => 'alert'],
        // ("Minors (under 18)" removed 2026-12-05 - the Age range filter covers it.)
        [
            'key' => 'new',
            'label' => 'Registered This Month',
            'preset' => ['range' => 'month', 'month' => date('Y-m')],
            'accent' => 'blue',
            'icon' => 'calendar'
        ],
    ],

    'summary_groups' => [
        ['label' => 'By Account Status', 'sql' =>
        "CASE WHEN u.is_active = 0 THEN 'Deactivated'
                  WHEN u.status <> 'active' THEN CONCAT(UPPER(SUBSTRING(u.status,1,1)), SUBSTRING(u.status,2))
                  WHEN u.guardian_id IS NOT NULL AND u.password IS NULL THEN 'Family member (child)'
                  WHEN u.account_status = 'guest' THEN 'Guest (walk-in)'
                  ELSE 'Active' END"],
        [
            'label' => 'By Classification',
            'sql' => 'u.priority_type',
            'labels' => ['regular' => 'Regular', 'senior' => 'Senior Citizen', 'pwd' => 'PWD', 'ip' => 'Indigenous Person']
        ],
        ['label' => 'By Sex', 'sql' => 'u.sex', 'labels' => ['female' => 'Female', 'male' => 'Male']],
    ],

    // ------------------------------------------------------------------
    // Detail panel. Same data the Hospital Census record modal shows
    // (admin/patient-record-ajax.php), reshaped for the shared drawer.
    // ------------------------------------------------------------------
    // $opts (optional, set only by the doctor-portal wrappers - the engine
    // itself calls detail($conn, $id)):
    //   'hide_doctors' => true  drop the "Attending Doctors" section (admin only)
    //   'for_doctor'   => int   Appointment History lists only this doctor's visits
    //   'show_id'      => true  doctor portal: the photo pop-up shows the sign-up ID scan
    //                           thumbnails and the photo is view-only (2026-12-05)
    'detail' => function (mysqli $conn, int $id, array $opts = []): ?array {
        $hideDoctors = !empty($opts['hide_doctors']);
        $forDoctor   = (int) ($opts['for_doctor'] ?? 0);

        $stmt = $conn->prepare(
            "SELECT u.user_id, u.first_name, u.middle_name, u.last_name, u.sex, u.birthdate, u.phone_number,
                    u.email, u.address, u.philhealth_id, u.philhealth_status, u.philhealth_membership, u.status, u.account_status, u.is_active, u.archived_at,
                    u.priority_type, u.priority_status, u.no_show_count, u.created_at,
                    u.guardian_id, u.guardian_relationship, u.password IS NULL AS no_login,
                    pp.blood_type, pp.civil_status, pp.emergency_contact_name,
                    pp.emergency_contact_number, pp.allergies, pp.current_medications
             FROM users u
             LEFT JOIN patient_profiles pp ON pp.patient_id = u.user_id
             WHERE u.user_id = ? AND u.role = 'patient' AND (u.archived_at IS NULL OR EXISTS (SELECT 1 FROM account_closure_requests acr WHERE acr.user_id = u.user_id AND acr.status = 'approved'))
             LIMIT 1"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $p = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$p) return null;

        $fmtDate = fn($d) => $d ? date('M j, Y', strtotime($d)) : null;
        // PhilHealth (2026-12-08, includes/philhealth.php): 12-345678901-2 with
        // its status; a "PhilHealth verified" pill in the header once checked.
        require_once __DIR__ . '/../../../includes/philhealth.php';
        // No number: the patient's PhilHealth answer instead (2026-12-20).
        $phShown = trim((string) $p['philhealth_id']) === '' ? 'No number · ' . ph_membership_label(ph_membership($p))
            : ph_format($p['philhealth_id']) . ' · ' . PH_STATUS_LABELS[$p['philhealth_status'] ?? 'not_verified'];
        require_once __DIR__ . '/../../../includes/family.php';
        $age = $p['birthdate'] ? family_age_label($p['birthdate']) : null;
        $isChild = !empty($p['guardian_id']) && (int) $p['no_login'] === 1;
        if ($isChild && family_is_minor($p['birthdate'])) {
            $age .= ' (minor)';
        }

        // Parent / guardian of a child, or the children of a parent
        // (2026-10-12, family members).
        $guardianSection = null;
        if (!empty($p['guardian_id'])) {
            $st = $conn->prepare("SELECT user_id, first_name, last_name, sex, phone_number, email FROM users WHERE user_id = ?");
            $gid = (int) $p['guardian_id'];
            $st->bind_param('i', $gid);
            $st->execute();
            $g = $st->get_result()->fetch_assoc();
            $st->close();
            if ($g) {
                $guardianSection = ['title' => 'Parent / Guardian', 'rows' => [
                    ['Name', trim($g['first_name'] . ' ' . $g['last_name']) . ' (Patient #' . (int) $g['user_id'] . ')'],
                    ['Relationship', ucfirst(family_guardian_label($p['guardian_relationship'], $g['sex'])) . ' — child is their ' . strtolower($p['guardian_relationship'] ?? 'child')],
                    ['Phone', $g['phone_number']],
                    ['Email', $g['email']],
                ]];
            }
        }
        $childRows = [];
        $st = $conn->prepare("SELECT user_id, first_name, last_name, birthdate, guardian_relationship FROM users WHERE guardian_id = ? AND archived_at IS NULL ORDER BY birthdate");
        $st->bind_param('i', $id);
        $st->execute();
        foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $c) {
            $childRows[] = ['#' . (int) $c['user_id'], trim($c['first_name'] . ' ' . $c['last_name']), $c['guardian_relationship'], family_age_label($c['birthdate'])];
        }
        $st->close();

        // Precedence, and the reason it differs from User Management's:
        // there a guest (never-activated walk-in) account is labelled
        // "Pending" ahead of users.status, which would hide the fact that a
        // walk-in patient is currently CONFINED or BLOCKED - exactly the
        // thing this page exists to surface. So users.status wins over
        // guest here, and the Status column, the Account Status filter and
        // this badge all use the identical CASE.
        if (!empty($p['archived_at']))            $status = ['Account closed', 'gray']; // 2026-12-06
        elseif (!(int) $p['is_active'])           $status = ['Deactivated', 'gray'];
        elseif ($p['status'] === 'blocked')       $status = ['Blocked', 'red'];
        elseif ($p['status'] === 'confined')      $status = ['Confined', 'blue'];
        elseif ($p['status'] === 'deceased')      $status = ['Deceased', 'gray'];
        elseif ($isChild)                         $status = ['Family member', 'blue'];
        elseif ($p['account_status'] === 'guest') $status = ['Guest (walk-in)', 'amber'];
        else                                      $status = ['Active', 'teal'];

        $priorityLabels = ['regular' => 'Regular', 'senior' => 'Senior Citizen', 'pwd' => 'PWD', 'ip' => 'Indigenous Person'];
        $priority = $priorityLabels[$p['priority_type']] ?? $p['priority_type'];
        if ($p['priority_type'] !== 'regular') {
            $priority .= ' (' . ucfirst($p['priority_status']) . ')';
        }

        // Appointment history (most recent 50), each with the findings and,
        // when the visit reached a consultation, the medicines prescribed and
        // the lab request numbers raised at that visit.
        $apptRows = [];
        $consultIds = [];
        $stmt = $conn->prepare(
            "SELECT a.appointment_id, a.slot_start, a.status, dep.department_name,
                    CONCAT('Dr. ', d.first_name, ' ', d.last_name) AS doctor,
                    c.consultation_id, c.findings,
                    c.chief_complaint, c.temp_c, c.pulse_rate, c.resp_rate, c.bp_systolic, c.bp_diastolic,
                    c.weight_kg, c.height_cm, c.o2_sat, c.vitals_not_taken, c.vitals_recorded_at
             FROM appointments a
             JOIN departments dep ON dep.department_id = a.department_id
             JOIN users d ON d.user_id = a.doctor_id
             LEFT JOIN consultations c ON c.consultation_id = (
                 SELECT c2.consultation_id FROM consultations c2
                 WHERE c2.appointment_id = a.appointment_id
                 ORDER BY c2.created_at DESC, c2.consultation_id DESC LIMIT 1
             )
             WHERE a.patient_id = ?" . ($forDoctor > 0 ? ' AND a.doctor_id = ?' : '') . "
             ORDER BY a.slot_start DESC
             LIMIT 50"
        );
        if ($forDoctor > 0) {
            $stmt->bind_param('ii', $id, $forDoctor);
        } else {
            $stmt->bind_param('i', $id);
        }
        $stmt->execute();
        $apptRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        // "Covering for Dr. A" (doctor emergency hand-over, 2026-12-12).
        require_once __DIR__ . '/../../../includes/doctor_emergency.php';
        $covering = de_covering_for($conn, array_column($apptRows, 'appointment_id'));
        foreach ($apptRows as &$r) {
            if (isset($covering[(int) $r['appointment_id']])) {
                $r['doctor'] .= ' (covering for ' . $covering[(int) $r['appointment_id']]['name'] . ')';
            }
        }
        unset($r);
        foreach ($apptRows as $r) {
            if ($r['consultation_id'] !== null) $consultIds[(int) $r['consultation_id']] = true;
        }

        $rxByConsult = [];
        $lrByConsult = [];
        if ($consultIds) {
            $ids = array_keys($consultIds);
            $ph  = implode(',', array_fill(0, count($ids), '?'));
            $ty  = str_repeat('i', count($ids));

            $stmt = $conn->prepare("SELECT consultation_id, medicine_name, quantity FROM prescriptions WHERE consultation_id IN ($ph) ORDER BY prescription_id");
            $stmt->bind_param($ty, ...$ids);
            $stmt->execute();
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
                $rxByConsult[(int) $r['consultation_id']][] = $r['medicine_name'] . ($r['quantity'] ? ' — ' . $r['quantity'] : '');
            }
            $stmt->close();

            $stmt = $conn->prepare("SELECT consultation_id, lab_request_id, request_no FROM lab_requests WHERE consultation_id IN ($ph) ORDER BY lab_request_id");
            $stmt->bind_param($ty, ...$ids);
            $stmt->execute();
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
                $lrByConsult[(int) $r['consultation_id']][] = $r['request_no'] ?: ('#' . (int) $r['lab_request_id']);
            }
            $stmt->close();
        }

        // Chief complaint + compact vital signs per visit (2026-12-07), flagged
        // readings amber / red - graded for the patient's age on that date.
        require_once __DIR__ . '/../../../includes/vital_ranges.php';
        $appts = [];
        foreach ($apptRows as $r) {
            $cid = $r['consultation_id'] !== null ? (int) $r['consultation_id'] : 0;
            $appts[] = [
                date('M j, Y g:i A', strtotime($r['slot_start'])),
                $r['department_name'],
                $r['doctor'],
                $r['status'] === 'no_show' ? 'Missed (No Show)' : ucwords(str_replace('_', ' ', $r['status'])),
                $cid ? vital_drawer_value($r, vital_age_on($p['birthdate'], $r['slot_start'])) : null,
                $r['findings'],
                isset($rxByConsult[$cid]) ? implode("\n", $rxByConsult[$cid]) : null,
                isset($lrByConsult[$cid]) ? implode(', ', $lrByConsult[$cid]) : null,
            ];
        }

        // Confinement history.
        $confs = [];
        $stmt = $conn->prepare(
            "SELECT c.date_confined, c.discharge_date, c.room_location, c.clinical_status,
                    c.discharge_status, c.final_diagnosis,
                    CONCAT('Dr. ', d.first_name, ' ', d.last_name) AS doctor
             FROM confinements c
             JOIN users d ON d.user_id = c.attending_doctor_id
             WHERE c.patient_id = ?
             ORDER BY c.date_confined DESC"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $confs[] = [
                $fmtDate($r['date_confined']),
                $r['discharge_date'] ? $fmtDate($r['discharge_date']) : 'Ongoing',
                $r['room_location'],
                $r['doctor'],
                $r['discharge_status'] ? ucfirst($r['discharge_status']) : ucfirst($r['clinical_status']),
                $r['final_diagnosis'],
            ];
        }
        $stmt->close();

        // Laboratory: lab requests (LR-####) with their tests and how many
        // are released, then any older single lab orders that were never
        // grouped into a request.
        $labs = [];
        $stmt = $conn->prepare(
            "SELECT lr.lab_request_id, lr.request_no, lr.created_at,
                    CONCAT('Dr. ', d.first_name, ' ', d.last_name) AS doctor,
                    (SELECT GROUP_CONCAT(lo.test_name ORDER BY lo.lab_order_id SEPARATOR ', ')
                       FROM lab_orders lo WHERE lo.lab_request_id = lr.lab_request_id) AS tests,
                    (SELECT COUNT(*) FROM lab_orders lo WHERE lo.lab_request_id = lr.lab_request_id) AS total,
                    (SELECT COUNT(*) FROM lab_orders lo WHERE lo.lab_request_id = lr.lab_request_id AND lo.status = 'completed') AS done
             FROM lab_requests lr
             JOIN users d ON d.user_id = lr.doctor_id
             WHERE lr.patient_id = ?
             ORDER BY lr.created_at DESC
             LIMIT 30"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $labs[] = [
                $r['request_no'] ?: ('#' . (int) $r['lab_request_id']),
                $fmtDate($r['created_at']),
                $r['doctor'],
                $r['tests'],
                (int) $r['total'] > 0 ? ((int) $r['done'] . ' of ' . (int) $r['total'] . ' released') : null,
            ];
        }
        $stmt->close();

        $stmt = $conn->prepare(
            "SELECT lo.created_at, lo.test_name, lo.status,
                    CONCAT('Dr. ', d.first_name, ' ', d.last_name) AS doctor
             FROM lab_orders lo
             JOIN users d ON d.user_id = lo.doctor_id
             WHERE lo.patient_id = ? AND lo.lab_request_id IS NULL
             ORDER BY lo.created_at DESC
             LIMIT 20"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $labs[] = ['—', $fmtDate($r['created_at']), $r['doctor'], $r['test_name'], ucwords(str_replace('_', ' ', $r['status']))];
        }
        $stmt->close();

        // Attending doctors (admin-only view; the doctor portal's record
        // modal does not have this section). Derived from real history:
        // doctors with a completed appointment or a confinement for this
        // patient - no "assigned doctor" column exists, so none is invented.
        $docs = [];
        if (!$hideDoctors) {
            $stmt = $conn->prepare(
                "SELECT CONCAT('Dr. ', u.first_name, ' ', u.last_name) AS doctor, dep.department_name,
                    SUM(x.src = 'appt') AS visits, SUM(x.src = 'conf') AS stays, MAX(x.dt) AS last_seen
             FROM (
                 SELECT a.doctor_id AS doctor_id, 'appt' AS src, a.slot_start AS dt
                   FROM appointments a WHERE a.patient_id = ? AND a.status = 'completed'
                 UNION ALL
                 SELECT c.attending_doctor_id, 'conf', c.date_confined
                   FROM confinements c WHERE c.patient_id = ?
             ) x
             JOIN users u ON u.user_id = x.doctor_id
             LEFT JOIN departments dep ON dep.department_id = u.department_id
             GROUP BY u.user_id, u.first_name, u.last_name, dep.department_name
             ORDER BY MAX(x.dt) DESC"
            );
            $stmt->bind_param('ii', $id, $id);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $docs[] = [$r['doctor'], $r['department_name'], (string) (int) $r['visits'], (string) (int) $r['stays'], $fmtDate($r['last_seen'])];
            }
            $stmt->close();
        }

        $hasAllergy = trim((string) $p['allergies']) !== '';

        // Profile photo + sign-up ID (2026-12-05, sql/profile_photos_2026-12-05.sql).
        // The photo replaces the initials avatar in the panel header and
        // opens the "Patient photo & ID" pop-up (assets/js/admin-list.js).
        // It is kept with the account (users.profile_photo_*), unlike the ID
        // scans, which the front desk deletes REG_KEEP_ID_DAYS after approval.
        //   * photo  - served by <portal>/patient-photo.php (admin or doctor);
        //              VIEW ONLY for both. Only the front desk (in person,
        //              staff/walk-in.php) or the patient (request + front desk
        //              approval) can change it - includes/profile_photos.php.
        //   * id_info - ID type / number / who verified it; the scan
        //              thumbnails only in the doctor portal ('show_id'), from
        //              doctor/patient-id-file.php. Replaces the old "Valid ID" card.
        require_once __DIR__ . '/../../../includes/registration.php';
        $isDoctorPortal = !empty($opts['show_id']);

        $pp = pp_patient($conn, $id);
        $ppMeta = $pp ? pp_photo_meta($pp) : ['set_at' => null, 'set_by' => null, 'source' => null];
        $photo = [
            'src'      => ($pp && $pp['profile_photo_path'])
                ? 'patient-photo.php?' . http_build_query(['patient_id' => $id, 'v' => strtotime((string) $pp['profile_photo_set_at'])])
                : null,
            'set_at'   => $ppMeta['set_at'],
            'set_by'   => $ppMeta['set_by'],
            'source'   => $ppMeta['source'],
            'patient_id' => $id,
            'note'     => ($isDoctorPortal ? 'Doctors' : 'Admins') . ' can view the photo only. The front desk changes it, with the patient present or on the patient\'s request.',
        ];

        $stmt = $conn->prepare(
            "SELECT r.id_type, r.id_number, r.reviewed_at, r.id_front_path, r.id_back_path, r.id_front_mime, r.id_back_mime,
                    r.id_files_deleted_at, rv.first_name AS rv_first, rv.last_name AS rv_last
             FROM registration_requests r LEFT JOIN users rv ON rv.user_id = r.reviewed_by
             WHERE r.user_id = ? AND r.status = 'approved'
             ORDER BY r.request_id DESC LIMIT 1"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $req = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$req) {
            $idInfo = [
                'status' => 'none',
                'note'   => 'This account was not created through online sign-up, so there is no sign-up ID on file.',
            ];
        } else {
            $verifiedBy = trim(($req['rv_first'] ?? '') . ' ' . ($req['rv_last'] ?? ''));
            $idInfo = [
                'status'   => $req['id_files_deleted_at'] ? 'deleted' : 'kept',
                'type'     => reg_id_label($req['id_type']),
                'number'   => $req['id_number'],
                'verified' => $req['reviewed_at'] ? $fmtDate($req['reviewed_at']) . ($verifiedBy !== '' ? ' by ' . $verifiedBy : '') : null,
            ];
            if ($req['id_files_deleted_at']) {
                $idInfo['note'] = 'ID scan deleted ' . $fmtDate($req['id_files_deleted_at']) . ', ' . REG_KEEP_ID_DAYS
                    . ' days after approval (Data Privacy Act). The details above and the profile photo stay.';
            } else {
                $deleteOn = $req['reviewed_at'] ? $fmtDate(date('Y-m-d H:i:s', strtotime($req['reviewed_at'] . ' +' . REG_KEEP_ID_DAYS . ' days'))) : null;
                $idInfo['note'] = 'ID scan kept' . ($deleteOn ? ' until ' . $deleteOn : '') . ' (' . REG_KEEP_ID_DAYS
                    . ' days after approval), then deleted. The profile photo stays.';
                if ($isDoctorPortal) {
                    $images = [];
                    foreach (['front' => 'Front', 'back' => 'Back'] as $side => $label) {
                        $file = $req['id_' . $side . '_path'];
                        $mime = $req['id_' . $side . '_mime'];
                        if (!$file || !is_file(REG_ID_DIR . '/' . basename($file))) {
                            continue;
                        }
                        $images[] = [
                            'label' => $label,
                            'type'  => $mime === 'application/pdf' ? 'pdf' : 'image',
                            'src'   => 'patient-id-file.php?' . http_build_query(['patient_id' => $id, 'side' => $side]),
                        ];
                    }
                    if ($images) {
                        $idInfo['images'] = $images;
                        // Shown in the full-size viewer (admin-list.js openViewer).
                        $idInfo['viewer'] = [
                            'subtitle' => reg_id_label($req['id_type']),
                            'note'     => 'Confidential. For identifying the patient only. Scans are deleted ' . REG_KEEP_ID_DAYS . ' days after approval.',
                        ];
                    } else {
                        $idInfo['note'] = 'The ID file could not be found on the server.';
                    }
                } else {
                    $idInfo['note'] .= ' The scan itself is shown to doctors only.';
                }
            }
        }

        return [
            'title'    => trim(preg_replace('/\s+/', ' ', $p['first_name'] . ' ' . ($p['middle_name'] ?? '') . ' ' . $p['last_name'])),
            'subtitle' => 'Patient #' . $p['user_id'],
            'badge'    => ['label' => $status[0], 'tone' => $status[1]],
            // "PhilHealth verified" next to the status (2026-12-08; admin-list.js d.badges).
            'badges'   => ($p['philhealth_status'] ?? '') === 'verified'
                ? [['label' => '✓ PhilHealth verified', 'tone' => 'green', 'title' => 'PhilHealth number checked against the card or MDR']]
                : [],
            // Key facts shown as chips under the title (floating panel, 2026-12-05).
            'facts'    => [
                ['Age', $age],
                ['Sex', $p['sex'] ? ucfirst($p['sex']) : null],
                ['Classification', $priority],
                ['PhilHealth', $phShown],
                ['Phone', $p['phone_number']],
            ],
            // Profile photo in the header + the "Patient photo & ID" pop-up (2026-12-05).
            'photo'    => $photo,
            'id_info'  => $idInfo,
            // array_filter: the Parent / Guardian and Children sections
            // only appear when they apply.
            'sections' => array_values(array_filter([
                ['title' => 'Personal Information', 'rows' => [
                    ['Age', $age],
                    ['Sex', $p['sex'] ? ucfirst($p['sex']) : null],
                    ['Birthdate', $fmtDate($p['birthdate'])],
                    ['Civil Status', $p['civil_status']],
                    ['Blood Type', $p['blood_type']],
                    ['Classification', $priority],
                    ['PhilHealth ID', $phShown],
                ]],
                $guardianSection,
                ['title' => 'Contact', 'rows' => [
                    ['Phone', $p['phone_number'] ?? ($isChild ? 'None — uses the parent\'s' : null)],
                    ['Email', $p['email'] ?? ($isChild ? 'None — uses the parent\'s' : null)],
                    ['Address', $p['address']],
                    ['Emergency Contact', $p['emergency_contact_name']],
                    ['Emergency Number', $p['emergency_contact_number']],
                ]],
                ['title' => 'Medical Notes', 'tone' => $hasAllergy ? 'warn' : null, 'rows' => [
                    ['Allergies', $p['allergies']],
                    ['Current Medications', $p['current_medications']],
                ]],
                $childRows ? [
                    'title' => 'Children (My Family)',
                    'table' => ['headers' => ['Patient ID', 'Name', 'Relationship', 'Age'], 'rows' => $childRows],
                ] : null,
                $hideDoctors ? null : [
                    'title' => 'Attending Doctors',
                    'empty' => 'No doctor has attended this patient yet.',
                    'table' => ['headers' => ['Doctor', 'Department', 'Completed visits', 'Confinements', 'Last seen'], 'rows' => $docs]
                ],
            ])),
            'tabs' => [
                [
                    'label' => $forDoctor > 0 ? 'Visits With Me' : 'Appointment History',
                    'count' => count($appts),
                    'sections' => [[
                        'empty' => $forDoctor > 0 ? 'No appointments with you on record.' : 'No appointments on record.',
                        'table' => ['headers' => ['Date', 'Department', 'Doctor', 'Status', 'Complaint & Vitals', 'Findings', 'Prescription', 'Lab Request'], 'rows' => $appts]
                    ]],
                ],
                [
                    'label' => 'Laboratory',
                    'count' => count($labs),
                    'sections' => [[
                        'empty' => 'No laboratory requests on record.',
                        'table' => ['headers' => ['Request', 'Date', 'Requested by', 'Tests', 'Status'], 'rows' => $labs]
                    ]],
                ],
                [
                    'label' => 'Confinement History',
                    'count' => count($confs),
                    'sections' => [[
                        'empty' => 'Never confined.',
                        'table' => ['headers' => ['Admitted', 'Discharged', 'Room', 'Doctor', 'Outcome', 'Final Diagnosis'], 'rows' => $confs]
                    ]],
                ],
            ],
        ];
    },
];

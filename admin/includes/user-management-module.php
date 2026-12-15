<?php
// admin/includes/user-management-module.php
// User Management as a module of the shared records engine
// (includes/admin_list.php), 2026-12-05 - so its search, filters, stat
// cards, pagination, Generate Report / Export PDF and floating details
// panel are the same as Patient Records, Doctor Records, etc.
//
// Two module keys share this definition:
//   users           - the active roster   (admin/includes/records/users.php)
//   users-archived  - the Archived view   (admin/includes/records/users-archived.php)
// Archived is a separate key rather than a filter so "Archived" never shows
// up as a removable filter chip, and every count / report of one view can't
// include the other.
//
// Family members (a child added under a parent with no login of their own)
// are patient records, not users - they're left out here, exactly as
// um_fetch_users() always did; the parent's panel lists them.
//
// The page (admin/user-management.php) keeps its own role tabs, table
// (avatar, row menu) and Add / Edit / Reset / Archive pop-ups; only the
// detail panel content and the queries live here.

require_once __DIR__ . '/user-management-data.php';
require_once __DIR__ . '/../../includes/username.php';

/**
 * SQL for the one display status (same order as um_resolve_status()).
 * $ignoreArchived (2026-12-05): the status the account had underneath the
 * archive - the Archived view's Status filter uses it, so a filter carried
 * over from the Active view still means something there.
 */
function um_status_sql(bool $ignoreArchived = false): string
{
    return "CASE " . ($ignoreArchived ? '' : "WHEN u.archived_at IS NOT NULL THEN 'archived'
                 ") . "WHEN u.is_active = 0 THEN 'deactivated'
                 WHEN u.account_status = 'guest' THEN 'pending'
                 WHEN u.status IN ('blocked', 'confined', 'deceased') THEN u.status
                 ELSE 'active' END";
}

/** Pill colour of each display status in the floating panel. */
const UM_STATUS_TONES = [
    'active' => 'teal', 'pending' => 'amber', 'blocked' => 'red', 'confined' => 'blue',
    'deceased' => 'gray', 'deactivated' => 'gray', 'archived' => 'gray',
];

function um_records_module(bool $archived): array
{
    $statusSql = um_status_sql();
    $statusFilterSql = um_status_sql($archived);
    $rolePill = [];
    foreach (UM_ROLE_LABELS as $k => $label) {
        $rolePill[$k] = [$label, ['patient' => 'blue', 'doctor' => 'purple', 'pharmacist' => 'green', 'admin' => 'teal', 'staff' => 'amber', 'laboratory' => 'gray'][$k] ?? 'gray'];
    }
    $statusPill = [];
    foreach (UM_STATUS_LABELS as $k => $label) {
        $statusPill[$k] = [$label, UM_STATUS_TONES[$k] ?? 'gray'];
    }

    return [
        'key'      => $archived ? 'users-archived' : 'users',
        'title'    => $archived ? 'Archived Users' : 'Users',
        'singular' => 'User',
        'page'     => 'user-management.php',
        // Add User is this page's one primary action; Export PDF is tinted.
        'report_secondary' => true,
        // Links and the filter form stay on the Archived view.
        'carry'    => $archived ? ['view' => 'archived'] : [],
        'from'     => 'users u
                       LEFT JOIN departments dep ON dep.department_id = u.department_id
                       LEFT JOIN lab_sections ls ON ls.section_id = u.lab_section_id',
        'base_where' => [
            'NOT (u.guardian_id IS NOT NULL AND u.password IS NULL)',
            $archived ? 'u.archived_at IS NOT NULL' : 'u.archived_at IS NULL',
        ],
        'id_column'   => 'u.user_id',
        'date_column' => 'u.created_at',
        'date_label'  => 'Date Registered',
        'report_scope' => $archived ? 'archived accounts' : null,

        'search' => [
            'cols' => ["CONCAT_WS(' ', u.first_name, u.middle_name, u.last_name)", 'u.username', 'u.email', 'u.phone_number'],
            'placeholder' => 'Search name, username, email or phone...',
            'id_column' => 'u.user_id',
        ],

        'filters' => [
            // Set by the role tabs, not the filter bar (2026-12-05): a
            // 'hidden' filter keeps ?role= in the URL, the form and the
            // reports. Unknown roles match nothing.
            'role' => [
                'label'     => 'Role',
                'type'      => 'hidden',
                'options'   => UM_ROLE_LABELS,
                'where'     => fn($v) => isset(UM_ROLE_LABELS[$v]) ? ['u.role = ?', 's', [$v]] : ['1 = 0', '', []],
                'display'   => fn($conn, $v) => UM_ROLE_LABELS[$v] ?? $v,
            ],
            'department' => [
                'label'     => 'Department',
                'all_label' => 'All Departments',
                'type'      => 'select',
                'options_fn' => function (mysqli $conn) {
                    $out = [];
                    $res = $conn->query('SELECT department_id, department_name, is_active FROM departments ORDER BY department_name');
                    while ($r = $res->fetch_assoc()) {
                        $out[(string) $r['department_id']] = $r['department_name'] . ((int) $r['is_active'] ? '' : ' (not bookable)');
                    }
                    $out['none'] = 'No department';
                    return $out;
                },
                'where' => fn($v) => $v === 'none'
                    ? ['u.department_id IS NULL', '', []]
                    : ['u.department_id = ?', 'i', [(int) $v]],
            ],
            'status' => [
                'label'     => 'Status',
                'all_label' => 'All Statuses',
                'type'      => 'select',
                'options'   => array_diff_key(UM_STATUS_LABELS, ['archived' => 1]),
                'where'     => fn($v) => ["($statusFilterSql) = ?", 's', [$v]],
            ],
        ],

        // Used by Generate Report / Export PDF (report-print.php); the page
        // draws its own table with the avatar and the row menu.
        'columns' => [
            ['key' => 'name', 'label' => 'Name', 'sql' => "TRIM(CONCAT_WS(' ', u.first_name, NULLIF(u.middle_name, ''), u.last_name))"],
            ['key' => 'username', 'label' => 'Username', 'sql' => 'u.username'],
            ['key' => 'email', 'label' => 'Email', 'sql' => 'u.email'],
            ['key' => 'phone', 'label' => 'Phone', 'sql' => 'u.phone_number'],
            ['key' => 'role', 'label' => 'Role', 'sql' => 'u.role', 'type' => 'pill', 'pill_map' => $rolePill],
            ['key' => 'department', 'label' => 'Department', 'sql' => 'dep.department_name'],
            ['key' => 'status', 'label' => 'Status', 'sql' => $statusSql, 'type' => 'pill', 'pill_map' => $statusPill],
            $archived
                ? ['key' => 'archived', 'label' => 'Archived on', 'sql' => 'u.archived_at', 'type' => 'date']
                : ['key' => 'registered', 'label' => 'Date Registered', 'sql' => 'u.created_at', 'type' => 'date'],
        ],

        'default_sort' => 'u.created_at DESC, u.user_id DESC',
        'sorts' => [
            'oldest'    => ['label' => 'Oldest registered', 'sql' => 'u.created_at ASC, u.user_id ASC'],
            'name_asc'  => ['label' => 'Name (A–Z)', 'sql' => 'u.last_name ASC, u.first_name ASC'],
            'name_desc' => ['label' => 'Name (Z–A)', 'sql' => 'u.last_name DESC, u.first_name DESC'],
            'status'    => ['label' => 'Status', 'sql' => "($statusSql) ASC, u.last_name ASC"],
        ],

        // Always the ACTIVE roster (the page shows these on both views).
        'metrics' => $archived ? [] : [
            ['key' => 'total', 'label' => 'Total Users', 'preset' => [], 'accent' => 'teal', 'icon' => 'users'],
            ['key' => 'patients', 'label' => 'Patients', 'preset' => ['role' => 'patient'], 'accent' => 'blue', 'icon' => 'user'],
            ['key' => 'doctors', 'label' => 'Doctors', 'preset' => ['role' => 'doctor'], 'accent' => 'purple', 'icon' => 'user-md'],
            ['key' => 'pharmacists', 'label' => 'Head Pharmacists', 'preset' => ['role' => 'pharmacist'], 'accent' => 'green', 'icon' => 'box'],
            ['key' => 'staff', 'label' => 'Hospital Staff', 'preset' => ['role' => 'staff'], 'accent' => 'amber', 'icon' => 'user'],
        ],

        'summary_groups' => [
            ['label' => 'By Role', 'sql' => 'u.role', 'labels' => UM_ROLE_LABELS],
            ['label' => 'By Status', 'sql' => $statusSql, 'labels' => UM_STATUS_LABELS],
        ],

        'detail' => function (mysqli $conn, int $id): ?array {
            return um_user_detail($conn, $id);
        },
    ];
}

/**
 * The floating details panel for one user (assets/js/admin-list.js):
 * header (photo for patients, initials otherwise), "Role · Department",
 * status, Username / Phone / Date registered chips, the action buttons
 * the page handles (Reset Password, Edit, Archive / Restore), three fact
 * cards and the Recent Activity (+ Children) lists.
 */
function um_user_detail(mysqli $conn, int $id): ?array
{
    $u = um_fetch_user($conn, $id);
    // Family members without a login aren't users (see the header note).
    if (!$u) {
        return null;
    }
    $fmtDate = fn($d) => $d ? date('M j, Y', strtotime($d)) : null;
    $fmtWhen = fn($d) => $d ? date('M j, Y · g:i A', strtotime($d)) : null;
    $isArchived = $u['status_key'] === 'archived';
    $hasDept = !empty($u['department_id']);

    $age = null;
    if (!empty($u['birthdate'])) {
        $age = (new DateTime($u['birthdate']))->diff(new DateTime('today'))->y . ' years';
    }

    // Last sign-in from the audit trail (login.php writes 'login').
    $stmt = $conn->prepare("SELECT MAX(logged_at) FROM audit_log WHERE user_id = ? AND module = 'auth' AND action = 'login'");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $lastLogin = $stmt->get_result()->fetch_row()[0] ?? null;
    $stmt->close();

    // Recent Activity: what the user did, and what was done to their
    // account / record (audit_log.patient_id), newest first.
    $stmt = $conn->prepare(
        "SELECT a.logged_at, a.action, a.module, a.details, a.user_id, actor.first_name AS by_first, actor.last_name AS by_last
         FROM audit_log a
         LEFT JOIN users actor ON actor.user_id = a.user_id
         WHERE a.user_id = ? OR a.patient_id = ?
         ORDER BY a.logged_at DESC, a.audit_id DESC
         LIMIT 25"
    );
    $stmt->bind_param('ii', $id, $id);
    $stmt->execute();
    $activity = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $a) {
        $what = trim((string) $a['details']) !== '' ? $a['details'] : ucfirst(str_replace('_', ' ', $a['action']));
        $by = (int) $a['user_id'] === $id ? 'This user' : trim(($a['by_first'] ?? '') . ' ' . ($a['by_last'] ?? ''));
        $activity[] = [$fmtWhen($a['logged_at']), $what, $by !== '' ? $by : '—'];
    }
    $stmt->close();

    $tabs = [[
        'label' => 'Recent Activity',
        'count' => count($activity),
        'sections' => [[
            'empty' => 'No activity recorded for this account yet.',
            'table' => ['headers' => ['When', 'What', 'By'], 'rows' => $activity],
        ]],
    ]];

    // Children added under this account (patients only).
    if ($u['role'] === 'patient' && (int) ($u['children_count'] ?? 0) > 0) {
        $stmt = $conn->prepare(
            "SELECT user_id, first_name, last_name, guardian_relationship, birthdate
             FROM users WHERE guardian_id = ? AND password IS NULL AND archived_at IS NULL
             ORDER BY birthdate"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $kids = [];
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $c) {
            $kids[] = [
                '#' . $c['user_id'],
                trim($c['first_name'] . ' ' . $c['last_name']),
                $c['guardian_relationship'] ? ucfirst((string) $c['guardian_relationship']) : null,
                $c['birthdate'] ? (new DateTime($c['birthdate']))->diff(new DateTime('today'))->y . ' yrs' : null,
            ];
        }
        $stmt->close();
        $tabs[] = [
            'label' => 'Children',
            'count' => count($kids),
            'sections' => [[
                'empty' => 'No children under this account.',
                'table' => ['headers' => ['Patient ID', 'Name', 'Relationship', 'Age'], 'rows' => $kids],
            ]],
        ];
    }

    // Role details for the Account card.
    $assignment = [];
    if ($u['role'] === 'doctor') {
        $assignment[] = ['Department', $hasDept ? $u['department_name'] . ((int) ($u['department_bookable'] ?? 1) ? '' : ' (not bookable)') : null];
        $assignment[] = ['Doctor code', $u['short_code'] ?? null];
        $assignment[] = ['PRC License No.', $u['prc_license_no']];
        $assignment[] = ['PTR No.', $u['ptr_no']];
    } elseif ($u['role'] === 'laboratory') {
        $assignment[] = ['Position', ($u['lab_position'] ?? '') === 'pathologist' ? 'Pathologist' : 'Medical Technologist'];
        $assignment[] = ['Lab Section', $u['lab_section_name'] ?: 'All Sections'];
        $assignment[] = ['PRC License No.', $u['prc_license_no']];
    }

    $data = [
        'id'       => (int) $u['id'],
        'title'    => $u['full_name'],
        'subtitle' => $u['role_label'] . ($hasDept ? ' · ' . $u['department_name'] : ''),
        'badge'    => ['label' => $u['status_label'], 'tone' => UM_STATUS_TONES[$u['status_key']] ?? 'gray'],
        'facts'    => [
            ['Username', $u['username']],
            ['Phone', $u['phone']],
            ['Date registered', $fmtDate($u['date_registered'])],
        ],
        'sections' => [
            ...(!empty($u['missing_fields']) ? [[
                'title' => 'Incomplete profile',
                'tone'  => 'amber',
                'rows'  => [
                    ['Missing', implode(', ', $u['missing_fields'])],
                    ['To fix', 'Edit this user and fill these in. Other changes can be saved meanwhile.'],
                ],
            ]] : []),
            ['title' => 'Personal Information', 'rows' => [
                ['Sex', $u['sex'] ? ucfirst($u['sex']) : null],
                ['Birthdate', $fmtDate($u['birthdate'])],
                ['Age', $age],
                ['Address', $u['address']],
            ]],
            ['title' => 'Contact Information', 'rows' => [
                ['Email', $u['email']],
                ['Phone', $u['phone']],
            ]],
            ['title' => 'Account Information', 'rows' => array_merge([
                ['Username', $u['username']],
                ['Role', $u['role_label']],
            ], $assignment, [
                ['Status', $u['status_label']],
                ['Date Registered', $fmtDate($u['date_registered'])],
                ['Last Sign-in', $lastLogin ? $fmtWhen($lastLogin) : 'Never'],
                ['Password', (int) ($u['must_change_password'] ?? 0) ? 'Temporary - must be changed at next sign-in' : 'Set by the user'],
            ])],
        ],
        // "Incomplete profile" (2026-12-08): a second pill next to the
        // status, and an amber card listing what's still missing.
        'badges' => !empty($u['missing_fields']) ? [['label' => 'Incomplete profile', 'tone' => 'amber', 'title' => 'Missing: ' . implode(', ', $u['missing_fields'])]] : [],
        'tabs' => $tabs,
        // Buttons in the panel header; admin/user-management.php opens
        // its own pop-ups for them (admin-list.js sends "al:action").
        'actions' => $isArchived
            ? [['key' => 'restore', 'label' => 'Restore', 'tone' => 'primary']]
            : array_values(array_filter([
                ['key' => 'reset', 'label' => 'Reset Password'],
                ['key' => 'edit', 'label' => 'Edit'],
                $id !== (int) ($_SESSION['user_id'] ?? 0) ? ['key' => 'archive', 'label' => 'Archive', 'tone' => 'danger'] : null,
            ])),
    ];

    // Patients: the profile photo in the header and the same view-only
    // "Patient photo & ID" pop-up as Patient Records.
    if ($u['role'] === 'patient') {
        $patients = al_load_module('patients');
        $pd = ($patients && !$isArchived) ? $patients['detail']($conn, $id) : null;
        if ($pd && isset($pd['photo'])) {
            $data['photo'] = $pd['photo'];
            $data['id_info'] = $pd['id_info'] ?? ['status' => 'none'];
        } else {
            require_once __DIR__ . '/../../includes/profile_photos.php';
            $pp = pp_patient($conn, $id);
            $meta = $pp ? pp_photo_meta($pp) : ['set_at' => null, 'set_by' => null, 'source' => null];
            $data['photo'] = [
                'src' => ($pp && $pp['profile_photo_path'])
                    ? 'patient-photo.php?' . http_build_query(['patient_id' => $id, 'v' => strtotime((string) $pp['profile_photo_set_at'])])
                    : null,
                'set_at' => $meta['set_at'], 'set_by' => $meta['set_by'], 'source' => $meta['source'], 'patient_id' => $id,
            ];
            $data['id_info'] = ['status' => 'none'];
        }
    }
    return $data;
}

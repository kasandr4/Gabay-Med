<?php
// admin/includes/records/user-closures.php
// User Management - "Closure requests" view (records engine module key
// 'user-closures'), 2026-12-06. Patients ask for their account to be closed
// on patient/profile.php (includes/account_closure.php); the admin reviews
// them here with the same grid filter, pagination, reports and floating
// details panel as the rest of User Management.
//
// The panel's Approve / Reject buttons are handled by the page
// (assets/js/user-management.js, "al:action") and post to
// admin/user-management-actions.php (closure_approve / closure_reject).
// Approving archives the login with um_archive_user(); records are kept.

require_once __DIR__ . '/../user-management-data.php';
require_once __DIR__ . '/../../../includes/account_closure.php';

$statusPill = [
    'pending'   => ['Pending', 'amber'],
    'approved'  => ['Approved', 'gray'],
    'rejected'  => ['Rejected', 'red'],
    'cancelled' => ['Cancelled', 'gray'],
];
$reasonPill = [];
foreach (AC_REASONS as $k => $label) {
    $reasonPill[$k] = [$label, 'blue'];
}

return [
    'key'      => 'user-closures',
    'title'    => 'Closure Requests',
    'singular' => 'Closure request',
    'page'     => 'user-management.php',
    'carry'    => ['view' => 'closures'],
    'from'     => 'account_closure_requests r
                   JOIN users u ON u.user_id = r.user_id
                   LEFT JOIN users rv ON rv.user_id = r.reviewed_by',
    'base_where' => [],
    'id_column'   => 'r.id',
    'date_column' => 'r.requested_at',
    'date_label'  => 'Date Requested',
    'report_scope' => 'account closure requests',

    'search' => [
        'cols' => ["CONCAT_WS(' ', u.first_name, u.middle_name, u.last_name)", 'u.username', 'u.email', 'r.note'],
        'placeholder' => 'Search name, username, email or note...',
        'id_column' => 'r.id',
    ],

    'filters' => [
        'status' => [
            'label'     => 'Status',
            'all_label' => 'All Statuses',
            'type'      => 'select',
            'options'   => AC_STATUS_LABELS,
            'where'     => fn($v) => isset(AC_STATUS_LABELS[$v]) ? ['r.status = ?', 's', [$v]] : ['1 = 0', '', []],
        ],
        'reason' => [
            'label'     => 'Reason',
            'all_label' => 'All Reasons',
            'type'      => 'select',
            'options'   => AC_REASONS,
            'where'     => fn($v) => isset(AC_REASONS[$v]) ? ['r.reason = ?', 's', [$v]] : ['1 = 0', '', []],
        ],
    ],

    'columns' => [
        ['key' => 'name', 'label' => 'Patient', 'sql' => "TRIM(CONCAT_WS(' ', u.first_name, NULLIF(u.middle_name, ''), u.last_name))"],
        ['key' => 'username', 'label' => 'Username', 'sql' => 'u.username'],
        ['key' => 'reason', 'label' => 'Reason', 'sql' => 'r.reason', 'type' => 'pill', 'pill_map' => $reasonPill],
        ['key' => 'requested', 'label' => 'Requested', 'sql' => 'r.requested_at', 'type' => 'datetime'],
        ['key' => 'status', 'label' => 'Status', 'sql' => 'r.status', 'type' => 'pill', 'pill_map' => $statusPill],
        ['key' => 'reviewer', 'label' => 'Reviewed by', 'sql' => "NULLIF(TRIM(CONCAT_WS(' ', rv.first_name, rv.last_name)), '')"],
        ['key' => 'reviewed', 'label' => 'Reviewed on', 'sql' => 'r.reviewed_at', 'type' => 'date'],
    ],

    // Pending first, then newest.
    'default_sort' => "(r.status = 'pending') DESC, r.requested_at DESC, r.id DESC",
    'sorts' => [
        'newest'    => ['label' => 'Newest first', 'sql' => 'r.requested_at DESC, r.id DESC'],
        'oldest'    => ['label' => 'Oldest first', 'sql' => 'r.requested_at ASC, r.id ASC'],
        'name_asc'  => ['label' => 'Name (A–Z)', 'sql' => 'u.last_name ASC, u.first_name ASC'],
    ],

    'metrics' => [],

    'summary_groups' => [
        ['label' => 'By Status', 'sql' => 'r.status', 'labels' => AC_STATUS_LABELS],
        ['label' => 'By Reason', 'sql' => 'r.reason', 'labels' => AC_REASONS],
    ],

    'detail' => function (mysqli $conn, int $id) use ($statusPill): ?array {
        $stmt = $conn->prepare(
            "SELECT r.*, u.first_name, u.middle_name, u.last_name, u.username, u.email, u.phone_number, u.archived_at,
                    TRIM(CONCAT_WS(' ', rv.first_name, rv.last_name)) AS reviewer
             FROM account_closure_requests r
             JOIN users u ON u.user_id = r.user_id
             LEFT JOIN users rv ON rv.user_id = r.reviewed_by
             WHERE r.id = ?"
        );
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $r = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$r) {
            return null;
        }
        $when = fn($d) => $d ? date('M j, Y · g:i A', strtotime($d)) : null;
        $name = trim(preg_replace('/\s+/', ' ', $r['first_name'] . ' ' . ($r['middle_name'] ?? '') . ' ' . $r['last_name']));
        $pending = $r['status'] === 'pending';
        [$label, $tone] = $statusPill[$r['status']] ?? [ucfirst($r['status']), 'gray'];

        $sections = [
            ['title' => 'Request', 'rows' => [
                ['Reason', AC_REASONS[$r['reason']] ?? $r['reason']],
                ['Note from the patient', $r['note']],
                ['Requested on', $when($r['requested_at'])],
            ]],
            ['title' => 'Patient', 'rows' => [
                ['Patient ID', '#' . $r['user_id']],
                ['Username', $r['username']],
                ['Email', $r['email']],
                ['Phone', $r['phone_number']],
                ['Account', $r['archived_at'] ? 'Archived (closed) on ' . date('M j, Y', strtotime($r['archived_at'])) : 'Open'],
            ]],
        ];
        if ($pending) {
            // What would stop the approval right now.
            $blockers = ac_blockers($conn, (int) $r['user_id']);
            $blockers = array_map(fn($b) => str_replace(['You have', 'You are', 'your account', ' then ask again'], ['The patient has', 'The patient is', 'their account', ' then approve'], $b), $blockers);
            $sections[] = ['title' => 'Can it be closed now?', 'rows' => $blockers
                ? array_map(fn($b) => ['Not yet', $b], $blockers)
                : [['Yes', 'No upcoming booked appointment and no active confinement.']]];
        } else {
            $sections[] = ['title' => 'Review', 'rows' => [
                ['Status', $label],
                ['Reviewed by', $r['status'] === 'cancelled' ? 'Cancelled by the patient' : ($r['reviewer'] ?: null)],
                ['Reviewed on', $when($r['reviewed_at'])],
                ['Reason given', $r['review_note']],
            ]];
        }

        return [
            'id'       => (int) $r['id'],
            'title'    => $name,
            'subtitle' => 'Account closure request #' . $r['id'],
            'badge'    => ['label' => $label, 'tone' => $tone],
            'facts'    => [
                ['Reason', AC_REASONS[$r['reason']] ?? $r['reason']],
                ['Requested', date('M j, Y', strtotime($r['requested_at']))],
                ['Username', $r['username']],
            ],
            'sections' => $sections,
            'tabs'     => [],
            'actions'  => $pending ? [
                ['key' => 'closure_approve', 'label' => 'Approve & close account', 'tone' => 'primary'],
                ['key' => 'closure_reject', 'label' => 'Reject', 'tone' => 'danger'],
            ] : [],
            // For the page's confirm pop-ups.
            'patient'  => $name,
        ];
    },
];

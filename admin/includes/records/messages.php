<?php
// admin/includes/records/messages.php
// Messages - records engine module 'messages' (2026-12-14). Questions sent
// from the landing page's "Send a message" form (contact-message.php,
// includes/contact_messages.php). Same search, filters, pagination, reports
// and floating details panel as every other admin list.
//
// Opening a NEW message marks it read (read_at). The panel's buttons
// (Reply by email / Internal note / Mark closed) are handled by
// assets/js/admin-messages.js ("al:action") and post to
// admin/messages-actions.php.

require_once __DIR__ . '/../../../includes/contact_messages.php';

$statusPill = [
    'new'     => ['New', 'amber'],
    'read'    => ['Read', 'blue'],
    'replied' => ['Replied', 'green'],
    'closed'  => ['Closed', 'gray'],
];
$topicOptions = array_combine(CM_TOPICS, CM_TOPICS);

return [
    'key'      => 'messages',
    'title'    => 'Messages',
    'singular' => 'Message',
    'page'     => 'messages.php',
    'from'     => 'contact_messages m
                   LEFT JOIN users rb ON rb.user_id = m.replied_by',
    'base_where' => [],
    'id_column'   => 'm.id',
    'date_column' => 'm.created_at',
    'date_label'  => 'Date Received',
    'report_scope' => 'messages from the landing page',

    'search' => [
        'cols' => ['m.ref_no', "CONCAT_WS(' ', m.first_name, m.last_name)", 'm.email', 'm.phone', 'm.message'],
        'placeholder' => 'Search reference, name, email or message...',
        'id_column' => 'm.id',
    ],

    'filters' => [
        'status' => [
            'label'     => 'Status',
            'all_label' => 'All Statuses',
            'type'      => 'select',
            'options'   => CM_STATUS_LABELS,
            'where'     => fn($v) => isset(CM_STATUS_LABELS[$v]) ? ['m.status = ?', 's', [$v]] : ['1 = 0', '', []],
        ],
        'topic' => [
            'label'     => 'Topic',
            'all_label' => 'All Topics',
            'type'      => 'select',
            'options'   => $topicOptions,
            'where'     => fn($v) => isset($topicOptions[$v]) ? ['m.topic = ?', 's', [$v]] : ['1 = 0', '', []],
        ],
    ],

    'columns' => [
        ['key' => 'ref', 'label' => 'Reference', 'sql' => 'm.ref_no'],
        ['key' => 'name', 'label' => 'From', 'sql' => "CONCAT_WS(' ', m.first_name, m.last_name)"],
        ['key' => 'email', 'label' => 'Email', 'sql' => 'm.email'],
        ['key' => 'topic', 'label' => 'Topic', 'sql' => 'm.topic'],
        ['key' => 'preview', 'label' => 'Message', 'sql' => "IF(CHAR_LENGTH(m.message) > 70, CONCAT(LEFT(m.message, 70), '…'), m.message)"],
        ['key' => 'received', 'label' => 'Received', 'sql' => 'm.created_at', 'type' => 'datetime'],
        ['key' => 'status', 'label' => 'Status', 'sql' => 'm.status', 'type' => 'pill', 'pill_map' => $statusPill],
    ],

    // New first, then newest.
    'default_sort' => "(m.status = 'new') DESC, m.created_at DESC, m.id DESC",
    'sorts' => [
        'newest' => ['label' => 'Newest first', 'sql' => 'm.created_at DESC, m.id DESC'],
        'oldest' => ['label' => 'Oldest first', 'sql' => 'm.created_at ASC, m.id ASC'],
    ],
    'default_sort_label' => 'New first',
    'empty_text' => 'No messages match your search or filters.',

    'metrics' => [],

    'summary_groups' => [
        ['label' => 'By Status', 'sql' => 'm.status', 'labels' => CM_STATUS_LABELS],
        ['label' => 'By Topic', 'sql' => 'm.topic'],
    ],

    'detail' => function (mysqli $conn, int $id) use ($statusPill): ?array {
        $m = cm_load($conn, $id);
        if (!$m) {
            return null;
        }
        // Opening a new message marks it read.
        if ($m['status'] === 'new') {
            $stmt = $conn->prepare("UPDATE contact_messages SET status = 'read', read_at = NOW() WHERE id = ? AND status = 'new'");
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $stmt->close();
            $m['status'] = 'read';
            $m['read_at'] = date('Y-m-d H:i:s');
        }
        $when = fn($d) => $d ? date('M j, Y · g:i A', strtotime($d)) : null;
        $name = trim($m['first_name'] . ' ' . $m['last_name']);
        [$label, $tone] = $statusPill[$m['status']] ?? [ucfirst($m['status']), 'gray'];
        $closed = $m['status'] === 'closed';

        return [
            'id'       => (int) $m['id'],
            'title'    => $name,
            'subtitle' => 'Message ' . $m['ref_no'],
            'badge'    => ['label' => $label, 'tone' => $tone],
            'facts'    => [
                ['Topic', $m['topic']],
                ['Received', date('M j, Y', strtotime($m['created_at']))],
                ['Reference', $m['ref_no']],
            ],
            'sections' => [
                ['title' => 'Message', 'rows' => [
                    ['Topic', $m['topic']],
                    ['Message', $m['message']],
                    ['Received', $when($m['created_at'])],
                ]],
                ['title' => 'Sender', 'rows' => [
                    ['Name', $name],
                    ['Email', $m['email']],
                    ['Mobile', $m['phone']],
                ]],
                ['title' => 'Handling', 'rows' => [
                    ['Status', $label],
                    ['First opened', $when($m['read_at'])],
                    ['Replied', $m['replied_at'] ? $when($m['replied_at']) . ($m['replied_by_name'] ? ' by ' . $m['replied_by_name'] : '') : null],
                    ['Internal note', $m['admin_note']],
                ]],
            ],
            'tabs'     => [],
            'actions'  => array_values(array_filter([
                $closed ? null : ['key' => 'reply', 'label' => 'Reply by email', 'tone' => 'primary'],
                ['key' => 'note', 'label' => $m['admin_note'] ? 'Edit internal note' : 'Add internal note', 'tone' => 'secondary'],
                $closed ? null : ['key' => 'close', 'label' => 'Mark closed', 'tone' => 'secondary'],
            ])),
            // For the page's pop-ups.
            'ref'      => $m['ref_no'],
            'email'    => $m['email'],
            'sender'   => $name,
            'topic'    => $m['topic'],
            'note'     => (string) ($m['admin_note'] ?? ''),
        ];
    },
];

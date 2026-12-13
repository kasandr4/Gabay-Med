<?php
// staff/includes/records/submitted-inventory.php
// "Submitted Inventory" records module for the PHARMACY STAFF portal
// (2026-12-07). Drawn by the shared records engine (includes/admin_list.php
// + admin_list_ui.php, grid layout) on staff/submitted-inventory.php.
//
// SCOPE (server-side, always on): only inventory-count batches assigned to
// the logged-in staff member that have been submitted. base_where is applied
// by al_where() to every count, list and page query, so no other staff
// member's batch can appear. The staff id is cast to int before it goes
// into the SQL (same pattern as doctor/includes/records/my-patients.php);
// no session user matches nothing. Every search / filter value is bound as
// a prepared-statement parameter by the engine, and select values are
// whitelisted against the option lists below.
//
// BLIND COUNT: this module never selects, outputs or searches
// system_count, expected_count or final_count (nor staff_count). The only
// item-level data used is a COUNT of items and the medicine names, for the
// "which count had Amoxicillin" search.
//
// No detail panel: staff have no records-actions endpoint (no_detail), and
// no Generate Report / Export PDF (hide_report_buttons).

$staffId = (int) ($_SESSION['user_id'] ?? 0);

$itemCount = '(SELECT COUNT(*) FROM inventory_count_items cnt WHERE cnt.batch_id = icb.batch_id)';

return [
    'key' => 'submitted-inventory',
    'title' => 'Submitted Counts',      // "Showing 1–5 of 5 submitted counts"
    'singular' => 'Submitted Count',
    'page' => 'submitted-inventory.php',
    'layout' => 'grid',
    'hide_metrics' => true,
    'hide_report_buttons' => true,
    'no_detail' => true,
    'per_page' => 20,
    'empty_text' => 'No submitted counts match these filters.',

    'from' => 'inventory_count_batches icb',
    'base_where' => [
        $staffId > 0 ? "icb.assigned_to = {$staffId}" : '1 = 0',
        'icb.submitted_at IS NOT NULL',
    ],
    'id_column' => 'icb.batch_id',

    'date_column' => 'icb.submitted_at',
    'date_label' => 'Submitted',

    // Batch number, or a medicine (brand/display name or generic name)
    // counted in the batch.
    'search' => [
        'cols' => ['icb.batch_number'],
        'raw' => [
            "EXISTS (SELECT 1 FROM inventory_count_items sci
                     JOIN inventory_medicines sim ON sim.medicine_id = sci.medicine_id
                     LEFT JOIN medicine_names smn ON smn.generic_id = sim.generic_id
                     WHERE sci.batch_id = icb.batch_id AND (sim.name LIKE ? OR smn.name LIKE ?))",
        ],
        'placeholder' => 'Search batch no. or medicine…',
    ],

    'filters' => [
        'status' => [
            'label' => 'Status',
            'all_label' => 'All',
            'type' => 'select',
            'options' => [
                'submitted' => 'Waiting for review',
                'confirmed' => 'Confirmed',
            ],
            'where' => fn($v) => ['icb.status = ?', 's', [$v]],
        ],
    ],

    'columns' => [
        ['key' => 'batch_number', 'label' => 'Batch #', 'sql' => 'icb.batch_number'],
        ['key' => 'items', 'label' => 'Items', 'sql' => $itemCount, 'type' => 'number'],
        ['key' => 'submitted', 'label' => 'Submitted', 'sql' => 'icb.submitted_at', 'type' => 'datetime'],
        ['key' => 'confirmed', 'label' => 'Confirmed', 'sql' => 'icb.confirmed_at', 'type' => 'datetime'],
        [
            'key' => 'status',
            'label' => 'Status',
            'sql' => 'icb.status',
            'type' => 'pill',
            'pill_map' => [
                'submitted' => ['Waiting for review', 'amber'],
                'confirmed' => ['Confirmed', 'teal'],
            ],
        ],
    ],

    'default_sort' => 'icb.submitted_at DESC, icb.batch_id DESC',
    'default_sort_label' => 'Newest submitted',
    'sorts' => [
        'oldest' => ['label' => 'Oldest submitted', 'sql' => 'icb.submitted_at ASC, icb.batch_id ASC'],
        'batch' => ['label' => 'Batch no.', 'sql' => 'icb.batch_number ASC'],
        'items' => ['label' => 'Most items', 'sql' => "{$itemCount} DESC, icb.submitted_at DESC"],
    ],
];

<?php
// includes/inventory_count_rules.php
//
// The rules of an Inventory Count, in one place (2026-10-17, panel revision:
// "the due date for inventory counting is not restricted - an August count
// was confirmed in October"). Used by pharmacist/inventory-count*.php,
// staff/inventory-count*.php and pharmacist/print-rpci.php.
//
//   1. Every count has a due date (default: 7 days after it's assigned).
//   2. After the due date the staff can no longer save or submit it - the
//      count is OVERDUE. The pharmacist extends the due date or cancels it.
//   3. A submitted count must be confirmed within 7 days of submission.
//      After that it is TOO OLD TO CONFIRM (the shelf has changed since) -
//      the only way forward is to send it back for a recount.
//   4. A medicine can be in only one open count (pending or awaiting review)
//      at a time, so it is never corrected twice.
//   5. The review compares the shelf count with the stock at the moment the
//      count was SUBMITTED (inventory_count_items.expected_count, 063_...),
//      not the stock when it was assigned.

const IC_DUE_DAYS = 7;     // default due date: assigned + 7 days
const IC_REVIEW_DAYS = 7;  // a submitted count must be confirmed within 7 days

/** Default due date for a count assigned on $assignedDate ('Y-m-d'). */
function ic_default_due(string $assignedDate): string
{
    return date('Y-m-d', strtotime($assignedDate . ' +' . IC_DUE_DAYS . ' days'));
}

/** True when a pending count is past its due date. */
function ic_is_overdue(array $batch): bool
{
    return ($batch['status'] ?? '') === 'pending'
        && !empty($batch['due_date'])
        && substr((string) $batch['due_date'], 0, 10) < date('Y-m-d');
}

/** The last moment a submitted count can still be confirmed ('Y-m-d H:i:s'), or null. */
function ic_review_deadline(?string $submittedAt): ?string
{
    return $submittedAt ? date('Y-m-d H:i:s', strtotime($submittedAt . ' +' . IC_REVIEW_DAYS . ' days')) : null;
}

/** True when a submitted count is older than the review window. */
function ic_is_stale(array $batch): bool
{
    if (($batch['status'] ?? '') !== 'submitted' || empty($batch['submitted_at'])) {
        return false;
    }
    return date('Y-m-d H:i:s') > ic_review_deadline($batch['submitted_at']);
}

/** 'overdue', 'stale' or the stored status - what to show on a pill. */
function ic_state(array $batch): string
{
    if (ic_is_overdue($batch)) {
        return 'overdue';
    }
    if (ic_is_stale($batch)) {
        return 'stale';
    }
    return (string) ($batch['status'] ?? '');
}

/** Labels for every state, shared by the pages. */
function ic_state_labels(): array
{
    return [
        'pending'   => 'Pending Count',
        'submitted' => 'Awaiting Review',
        'confirmed' => 'Confirmed',
        'overdue'   => 'Overdue',
        'stale'     => 'Too old to confirm',
    ];
}

/** Does inventory_count_items have expected_count yet (063 run)? Cached per request. */
function ic_has_expected(mysqli $conn): bool
{
    static $has = null;
    if ($has === null) {
        $res = $conn->query("SHOW COLUMNS FROM inventory_count_items LIKE 'expected_count'");
        $has = $res && $res->num_rows > 0;
    }
    return $has;
}

/**
 * Medicines (from $medicineIds) already in another open count:
 * [medicine_id => ['name' => ..., 'batch' => 'IC-2026-000012']].
 */
function ic_open_conflicts(mysqli $conn, array $medicineIds): array
{
    $ids = array_values(array_filter(array_map('intval', $medicineIds), fn($i) => $i > 0));
    if (!$ids) {
        return [];
    }
    $in = implode(',', $ids);
    $res = $conn->query(
        "SELECT ici.medicine_id, im.name, icb.batch_number
           FROM inventory_count_items ici
           JOIN inventory_count_batches icb ON icb.batch_id = ici.batch_id
           JOIN inventory_medicines im ON im.medicine_id = ici.medicine_id
          WHERE icb.status IN ('pending', 'submitted') AND ici.medicine_id IN ($in)"
    );
    $out = [];
    while ($res && ($r = $res->fetch_assoc())) {
        $out[(int) $r['medicine_id']] = ['name' => $r['name'], 'batch' => $r['batch_number']];
    }
    return $out;
}

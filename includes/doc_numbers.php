<?php
// includes/doc_numbers.php
// Yearly document numbers like PR-2026-0010 and RB-2026-0003 (2026-09-24).
//
// WHY THIS EXISTS: every numbering site used to compute "how many rows
// exist this year + 1". That breaks as soon as a row is deleted: with
// PR-2026-0003 and PR-2026-0008 gone, 8 rows remain, so the next request
// was numbered PR-2026-0009 - which already existed. pr_no is UNIQUE, so
// the insert failed and NO purchase request could be submitted at all.
//
// NOW: the next number is the HIGHEST existing number for the year + 1,
// so gaps left by deleted rows never cause a clash. If two people save at
// the same moment and both pick the same number, the second insert hits
// the UNIQUE key; that attempt is retried with a fresh number (up to 5
// times), so neither person sees an error.
//
// Numbers restart at 0001 each year (the year is part of the prefix) and
// grow past 9999 instead of wrapping. A number freed by deleting the
// newest row can be handed out again - that's harmless, it's unique again
// the moment it's reused.
//
// Used by: staff/restock-actions.php and pharmacist/purchase-request-
// actions.php (PR-), includes/inventory_helpers.php create_restock_batch()
// (RB-). capitol/purchase-order-actions.php (PO-) still has the old
// formula - the Capitol portal is retired and nobody can reach it.

const DOC_NUMBER_MAX_ATTEMPTS = 5;

// Only these table/column pairs may be numbered. They're interpolated
// into SQL, so they're never taken from input - this list is the guard.
const DOC_NUMBER_TARGETS = [
    'purchase_requests' => 'pr_no',
    'restock_batches'   => 'restock_no',
];

/**
 * The next free number for $prefix (e.g. "PR-2026-"), 4 digits minimum.
 *
 * $currentRead = true reads the latest COMMITTED rows (a locking read)
 * instead of this transaction's snapshot. It's used on retries: after a
 * clash with someone who just committed, a plain read inside the same
 * transaction would still see the old snapshot and pick the same number
 * again forever.
 */
function next_doc_number(mysqli $conn, string $table, string $prefix, bool $currentRead = false): string
{
    if (!isset(DOC_NUMBER_TARGETS[$table])) {
        throw new InvalidArgumentException("Document numbers are not configured for {$table}.");
    }
    $column = DOC_NUMBER_TARGETS[$table];

    // Only well-formed numbers count ("PR-2026-" followed by digits), so a
    // hand-edited odd value can't derail the sequence.
    $sql = "SELECT MAX(CAST(SUBSTRING({$column}, ?) AS UNSIGNED)) AS max_seq
            FROM {$table}
            WHERE {$column} LIKE ? AND SUBSTRING({$column}, ?) REGEXP '^[0-9]+$'"
        . ($currentRead ? ' FOR UPDATE' : '');
    $start = strlen($prefix) + 1;
    $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix) . '%';

    $stmt = $conn->prepare($sql);
    $stmt->bind_param('isi', $start, $like, $start);
    $stmt->execute();
    $max = (int) ($stmt->get_result()->fetch_assoc()['max_seq'] ?? 0);
    $stmt->close();

    return $prefix . str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
}

/**
 * Picks the next number and runs $insert($number) - the caller's own
 * INSERT of the numbered row - retrying with a fresh number if that
 * number was taken in the meantime. Returns the number actually used.
 *
 * Call it inside the caller's transaction, as the FIRST write: a
 * duplicate-key failure only undoes that one INSERT statement, so the
 * transaction is still usable for the retry.
 *
 * Any other database error (or a clash on some other unique key) is
 * re-thrown untouched for the caller's own error handling.
 */
function insert_with_doc_number(mysqli $conn, string $table, string $prefix, callable $insert): string
{
    for ($attempt = 1; $attempt <= DOC_NUMBER_MAX_ATTEMPTS; $attempt++) {
        $number = next_doc_number($conn, $table, $prefix, $attempt > 1);
        try {
            $insert($number);
            return $number;
        } catch (\Throwable $e) {
            // 1062 = duplicate entry. Retry only when it's THIS number that
            // clashed; the message quotes the duplicate value. (\Throwable +
            // instanceof, 2026-10-16: same as inventory-count-actions.php, so
            // the editor doesn't flag the `throw $e;` below.)
            $isOurClash = $e instanceof \mysqli_sql_exception && $e->getCode() === 1062 && str_contains($e->getMessage(), "'" . $number . "'");
            if (!$isOurClash || $attempt === DOC_NUMBER_MAX_ATTEMPTS) {
                throw $e;
            }
        }
    }
    throw new RuntimeException('Could not assign a document number.'); // unreachable
}

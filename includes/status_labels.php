<?php
// includes/status_labels.php
//
// Single source of truth for how prescription and lab-order statuses are
// DISPLAYED to a person - never for what they mean to the database
// (those are just the plain enum values: prescriptions.status is
// pending/dispensed/void, lab_orders.status is pending/accepted/
// completed - nothing here changes what gets stored or how the backend
// decides transitions, only how each value reads on screen).
//
// FIXED 2026-09-20: before this file existed, the same label -> text
// mapping was hand-copied into patient/appointment-history.php,
// staff/lab-queue.php, and the JS files for prescriptions.php and
// lab-orders.php separately - four places that had to be kept in sync
// by hand, with nothing enforcing that they actually were. Now there's
// exactly one place each side (PHP callers use the functions below
// directly; JS callers read the same array via a page-embedded JSON
// global instead of hardcoding their own copy - see prescriptions.js/
// lab-orders.js's own header comments for that half of it).
//
// NOT consolidated here: appointment status (admin/includes/records/appointments.php),
// schedule-override status (doctor-schedule.js), and user account status
// (user-management.js) each have their own, genuinely different, label
// set - they were never actually duplicated with each other or with
// these two, just superficially similar-looking hardcoded arrays. Folding
// unrelated domains into one file because they rhyme would make this
// file responsible for things it has no real business knowing about.

/**
 * @return array<string,string> prescriptions.status / confinement_discharge_
 *   medications.status value => display label.
 */
function get_rx_status_labels(): array
{
    // 2026-09-27 (panel revision): 'void' reads "Not Available" - a line is
    // only ever voided because the medicine isn't in the pharmacy catalog.
    // 'out_of_stock' is shown for a pending line with no stock left (see
    // rx_display_status() below) and, since 2026-10-15
    // (060_rx_out_of_stock.sql), is also STORED when the pharmacy marks the
    // line Out of Stock on Dispense Medicines (closed - bought outside).
    return [
        'pending' => 'Pending',
        'dispensed' => 'Dispensed',
        'void' => 'Not Available',
        'out_of_stock' => 'Out of Stock',
    ];
}

/**
 * What to show for one prescription / discharge-medicine line
 * (2026-09-27, panel revision "if there are no stocks, 'out of stock'").
 * A line still PENDING whose catalog medicine has no stock left reads
 * "Out of Stock" instead of "Pending". Display only - the stored status
 * stays 'pending', so it can still be dispensed the moment stock
 * arrives, exactly as before. Lines with no catalog link keep 'pending'
 * (the pharmacy marks those Not Available).
 */
function rx_display_status(string $status, $medicineId, $currentStock): string
{
    if ($status === 'pending' && $medicineId !== null && $currentStock !== null && (int) $currentStock <= 0) {
        return 'out_of_stock';
    }
    return $status;
}

/**
 * @return array<string,string> lab_orders.status value => display label.
 *
 * 2026-10-14 (056_lab_results.sql): two more statuses - for_verification
 * (entered, waiting for the pathologist) and referred (sent to another
 * laboratory). The Laboratory portal shows its own, more detailed words
 * (lab_queue_status() in includes/lab_results.php); these are the short
 * ones patients, doctors and the admin records see.
 */
function get_lab_status_labels(): array
{
    return [
        'pending' => 'Pending',
        'accepted' => 'In Progress',
        'for_verification' => 'Being Verified',
        'referred' => 'Referred Out',
        'completed' => 'Results Ready',
    ];
}

/**
 * Background/foreground colors for the lab status badge on
 * laboratory/queue.php. Only 'pending'/'accepted' are ever actually
 * rendered there (a completed order drops off that queue entirely - see
 * that file's own query, status IN ('pending','accepted')) but
 * 'completed' is included anyway so this stays a complete, reusable
 * color set rather than one that would silently need a third entry
 * added the moment somewhere else wants to show a completed badge too.
 *
 * @return array<string,array{bg:string,fg:string}>
 */
function get_lab_status_colors(): array
{
    return [
        'pending' => ['bg' => 'var(--gm-amber-50)', 'fg' => 'var(--gm-amber-700)'],
        'accepted' => ['bg' => 'var(--gm-blue-50)', 'fg' => 'var(--gm-blue-700)'],
        'for_verification' => ['bg' => 'var(--gm-amber-50)', 'fg' => 'var(--gm-amber-700)'],
        'referred' => ['bg' => 'var(--gm-purple-50)', 'fg' => 'var(--gm-purple-700)'],
        'completed' => ['bg' => 'var(--gm-green-50)', 'fg' => 'var(--gm-green-700)'],
    ];
}

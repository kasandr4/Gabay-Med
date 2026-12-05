<?php
// pharmacist/includes/pr_status_helpers.php
// Shared purchase_requests.status -> display label, so the Pending/
// Returned list (purchase-requests.php) and the Approved Purchase
// Requests list (purchase-orders.php) never drift into showing
// different wording for the same status.

function pr_status_label(string $status): string
{
    $labels = [
        'open' => 'Pending',
        'approved' => 'Approved',
        'rejected' => 'Returned',
        'cancelled' => 'Cancelled',
    ];
    return $labels[$status] ?? ucfirst($status);
}

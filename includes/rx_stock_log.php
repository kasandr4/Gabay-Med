<?php
// includes/rx_stock_log.php
//
// "Out of Stock" in the audit trail (2026-10-05, panel revision on the
// "Void" wording). Two different reasons a prescribed medicine can't be
// given, now recorded and shown differently:
//
//   Not Available - the medicine is NOT IN THE PHARMACY CATALOG. The pharmacy
//                   marks the line Not Available (stored status 'void', audit
//                   action 'prescription_line_voided'; staff/dispense-actions.php).
//   Out of Stock  - the medicine IS in the catalog but there is nothing to
//                   dispense: none left, or only expired stock (expired
//                   batches are taken out of stock automatically,
//                   includes/expiry_sweep.php). The line stays 'pending' so it
//                   can still be dispensed when stock arrives; this records
//                   it once (action 'prescription_line_out_of_stock') the
//                   first time the dispensing page finds it blocked.

require_once __DIR__ . '/audit_log.php';

/** 'expired' when the only stock left has expired, otherwise 'none'. */
function rx_out_of_stock_reason(mysqli $conn, int $medicineId): string
{
    $stmt = $conn->prepare(
        "SELECT COALESCE(SUM(expired_units), 0) AS expired FROM medicine_batches WHERE medicine_id = ?"
    );
    $stmt->bind_param('i', $medicineId);
    $stmt->execute();
    $expired = (int) ($stmt->get_result()->fetch_assoc()['expired'] ?? 0);
    $stmt->close();
    return $expired > 0 ? 'expired' : 'none';
}

/** The words shown on the dispensing page and in the audit trail. */
function rx_out_of_stock_text(string $reason): string
{
    return $reason === 'expired'
        ? 'Out of stock — the remaining stock has expired.'
        : 'Out of stock — none left to dispense.';
}

/**
 * Record "Out of Stock" for one line, once. $kind: 'prescription' or
 * 'discharge'. Returns the reason ('none' / 'expired').
 */
function rx_log_out_of_stock_once(mysqli $conn, int $userId, string $userRole, string $kind, int $lineId, int $medicineId, string $medicineName, ?int $patientId): string
{
    $reason = rx_out_of_stock_reason($conn, $medicineId);
    $label = ($kind === 'discharge' ? 'Discharge medicine #' : 'Prescription #') . $lineId;

    $prefix = $label . ' (%';
    $stmt = $conn->prepare("SELECT 1 FROM audit_log WHERE action = 'prescription_line_out_of_stock' AND details LIKE ? LIMIT 1");
    $stmt->bind_param('s', $prefix);
    $stmt->execute();
    $already = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();

    if (!$already) {
        write_audit_log(
            $conn,
            $userId,
            $userRole,
            'prescription_line_out_of_stock',
            'dispensing',
            $label . ' (' . $medicineName . ') — ' . ($reason === 'expired' ? 'the remaining stock has expired.' : 'none left to dispense.'),
            $patientId
        );
    }
    return $reason;
}

<?php
// includes/expiry_sweep.php
//
// Takes expired batches out of usable stock (2026-09-27, panel revision
// "if the medicine is expired move it to another module ... it should be
// 0 already"; column added by 042_expired_stock.sql).
//
// For every batch still holding stock whose expiry date has passed:
//   medicine_batches.expired_units  += units_remaining
//   medicine_batches.units_remaining = 0, expired_at = NOW()
//   inventory_medicines.current_stock -= the same amount
// so current_stock stays equal to SUM(units_remaining) and the expired
// quantity is still on record (Expired Medicines page). One audit-trail
// line per batch, and one notification to the pharmacists per run.
//
// There is no cron in this project, so - like the no-show sweep - it runs
// when pages load: the pharmacist / staff / admin sidebars call it on
// every page, and the pages whose numbers must be right on the very first
// load (dashboards, Inventory View, Expiry Tracking, Expired Medicines,
// dispensing) call it before their own queries. It runs at most once per
// request and does nothing (one indexed lookup) when nothing has expired.
// "Expired" means the expiry DATE is before today - medicine is still
// usable on its expiry date itself.
//
// Dispensing also refuses expired batches on its own (staff/
// dispense-actions.php), so nothing expired can be handed out even in the
// moment before a sweep has run.

require_once __DIR__ . '/audit_log.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/unit_label.php'; // 'PCS' written as 'pcs' in the messages (2026-12-06)

/** Returns how many batches were moved out of stock by this call. */
function run_expiry_sweep(mysqli $conn): int
{
    static $ran = false;
    if ($ran) {
        return 0;
    }
    $ran = true;

    // Before 042_expired_stock.sql is run there's nowhere to move them to.
    $hasColumn = $conn->query("SHOW COLUMNS FROM medicine_batches LIKE 'expired_units'");
    if (!$hasColumn || $hasColumn->num_rows === 0) {
        return 0;
    }

    $due = $conn->query(
        "SELECT 1 FROM medicine_batches
         WHERE units_remaining > 0 AND expiry_date IS NOT NULL AND expiry_date < CURDATE()
         LIMIT 1"
    );
    if (!$due || $due->num_rows === 0) {
        return 0;
    }

    $userId = (int) ($_SESSION['user_id'] ?? 0);
    $userRole = (string) ($_SESSION['role'] ?? '');
    $moved = [];

    $conn->begin_transaction();
    try {
        $rows = $conn->query(
            "SELECT b.batch_id, b.medicine_id, b.units_remaining, b.expiry_date, im.name, im.unit
             FROM medicine_batches b
             JOIN inventory_medicines im ON im.medicine_id = b.medicine_id
             WHERE b.units_remaining > 0 AND b.expiry_date IS NOT NULL AND b.expiry_date < CURDATE()
             ORDER BY b.expiry_date ASC, b.batch_id ASC
             FOR UPDATE"
        )->fetch_all(MYSQLI_ASSOC);

        $expireBatch = $conn->prepare(
            "UPDATE medicine_batches
             SET expired_units = expired_units + units_remaining, units_remaining = 0, expired_at = NOW()
             WHERE batch_id = ? AND units_remaining = ?"
        );
        $lowerStock = $conn->prepare(
            "UPDATE inventory_medicines SET current_stock = GREATEST(current_stock - ?, 0) WHERE medicine_id = ?"
        );

        foreach ($rows as $r) {
            $batchId = (int) $r['batch_id'];
            $units = (int) $r['units_remaining'];
            $expireBatch->bind_param('ii', $batchId, $units);
            $expireBatch->execute();
            if ($expireBatch->affected_rows !== 1) {
                continue; // changed under us - the next sweep picks it up
            }
            $medicineId = (int) $r['medicine_id'];
            $lowerStock->bind_param('ii', $units, $medicineId);
            $lowerStock->execute();
            $moved[] = $r;
        }
        $expireBatch->close();
        $lowerStock->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('Expiry sweep failed: ' . $e->getMessage());
        return 0;
    }

    if (!$moved) {
        return 0;
    }

    $totalUnits = 0;
    foreach ($moved as $r) {
        $totalUnits += (int) $r['units_remaining'];
        if ($userId > 0) {
            $ref = 'STK-' . str_pad((string) $r['batch_id'], 5, '0', STR_PAD_LEFT);
            write_audit_log(
                $conn,
                $userId,
                $userRole,
                'batch_expired',
                'inventory',
                "{$ref}: {$r['units_remaining']} " . unit_label($r['unit']) . " of {$r['name']} expired on "
                    . date('M j, Y', strtotime($r['expiry_date'])) . " and were removed from stock."
            );
        }
    }

    $count = count($moved);
    $message = $count === 1
        ? "{$moved[0]['name']} ({$totalUnits} " . unit_label($moved[0]['unit']) . ") expired and was removed from stock."
        : "{$count} expired batches (" . number_format($totalUnits) . " units) were removed from stock.";
    foreach (all_pharmacist_ids($conn) as $pharmacistId) {
        create_notification($conn, $pharmacistId, $message . ' See Expired Medicines.', '../pharmacist/expired-medicines.php', 'warning');
    }

    return $count;
}

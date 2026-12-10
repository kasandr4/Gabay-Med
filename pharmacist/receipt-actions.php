<?php
// pharmacist/receipt-actions.php
// Confirm or return an inspected receipt (2026-10-07). Form POST -> redirect
// back to receipts-to-confirm.php with a message. Logic:
// inspection_confirm() / inspection_return() in includes/inspections.php.
// 2026-12-07 (sql/donation_new_medicine_2026-12-07.sql): a donation's "New
// medicine" lines are resolved here first - add_new_medicine (put it in the
// catalog) or match_new_medicine (it is already there) - see
// includes/new_medicine.php. Confirm is refused until every one is done.
// 2026-12-09: every form posts "back" - the Incoming Stock list's filters
// (q, type, status, result, from, to, who, quick, page) the review was opened
// from. A successful Confirm / Return goes back to THAT list with the message;
// anything that went wrong (e.g. Return without a reason) stays on the review
// (?id=N, list filters kept) with the message. Add / Match stay on the review.

require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/inspections.php';
require_once '../includes/new_medicine.php';

require_csrf('receipts-to-confirm.php', 'receipt_flash');

$pharmacistId = (int) $_SESSION['user_id'];
$id = (int) ($_POST['inspection_id'] ?? 0);
$action = $_POST['action'] ?? '';

/** The list's filters from "back", only the known keys (the page re-checks every value). */
function rc_back_query(string $back): string
{
    parse_str($back, $in);
    $keep = [];
    foreach (['q', 'type', 'status', 'result', 'from', 'to', 'who', 'quick', 'page'] as $k) {
        if (isset($in[$k]) && is_string($in[$k]) && $in[$k] !== '') {
            $keep[$k] = mb_substr($in[$k], 0, 150);
        }
    }
    return http_build_query($keep);
}
$back = rc_back_query((string) ($_POST['back'] ?? ''));
$toList = 'receipts-to-confirm.php' . ($back !== '' ? '?' . $back : '');
$toReview = 'receipts-to-confirm.php?id=' . $id . ($back !== '' ? '&' . $back : '');

if ($action === 'add_new_medicine' || $action === 'match_new_medicine') {
    $itemId = (int) ($_POST['item_id'] ?? 0);
    // The line must belong to the receipt the form was on.
    $stmt = $conn->prepare("SELECT 1 FROM inspection_items WHERE item_id = ? AND inspection_id = ?");
    $stmt->bind_param('ii', $itemId, $id);
    $stmt->execute();
    $belongs = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    if (!$belongs) {
        $r = ['ok' => false, 'error' => 'That line is not on this receipt. Please reload the page.'];
    } elseif ($action === 'add_new_medicine') {
        $r = new_med_add_to_catalog($conn, $itemId, $pharmacistId, $_POST);
        if ($r['ok']) {
            $r['message'] = "{$r['name']} added to the catalog.";
        }
    } else {
        $r = new_med_match($conn, $itemId, $pharmacistId, (int) ($_POST['medicine_id'] ?? 0));
        if ($r['ok']) {
            $r['message'] = "Matched to {$r['name']}." . $r['note'];
        }
    }
    if ($r['ok']) {
        $left = (int) $conn->query("SELECT COUNT(*) FROM inspection_items WHERE inspection_id = " . (int) $id . " AND medicine_id IS NULL")->fetch_row()[0];
        $_SESSION['receipt_flash'] = ['type' => 'success', 'message' => $r['message'] . ($left ? " {$left} new medicine" . ($left === 1 ? '' : 's') . ' left.' : ' You can confirm the receipt now.')];
    } else {
        $_SESSION['receipt_flash'] = ['type' => 'error', 'message' => $r['error']];
        // Keep what was typed so the form doesn't have to be filled in again.
        $keep = array_intersect_key($_POST, array_flip(['action', 'generic', 'strength', 'form', 'unit', 'units_per_box', 'barcode', 'shelf_life_months', 'minimum_stock', 'requires_rx', 'medicine_id']));
        $_SESSION['rc_new_old'] = [$itemId => array_map(fn($x) => mb_substr((string) $x, 0, 150), $keep)];
    }
    header('Location: ' . $toReview . ($r['ok'] ? '' : '#newMedicines'));
    exit;
}

if ($action === 'confirm') {
    $r = inspection_confirm($conn, $id, $pharmacistId);
    $_SESSION['receipt_flash'] = $r['ok']
        ? ['type' => 'success', 'message' => "{$r['iar_no']} confirmed - the stock is in." . (!empty($r['po_closed']) ? ' The PO is now fully received.' : '')]
        : ['type' => 'error', 'message' => $r['error']];
} elseif ($action === 'return') {
    $r = inspection_return($conn, $id, $pharmacistId, (string) ($_POST['note'] ?? ''));
    $_SESSION['receipt_flash'] = $r['ok']
        ? ['type' => 'success', 'message' => "{$r['iar_no']} returned to the Storage Inspector."]
        : ['type' => 'error', 'message' => $r['error']];
} else {
    $_SESSION['receipt_flash'] = ['type' => 'error', 'message' => 'Unknown action.'];
}
header('Location: ' . (($r['ok'] ?? false) ? $toList : $toReview));
exit;

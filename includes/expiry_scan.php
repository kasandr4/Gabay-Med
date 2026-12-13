<?php
// includes/expiry_scan.php
//
// Expiry from the box (2026-10-14, 057_expiry_from_box.sql) - shared by the
// Storage Inspector's Inspect Deliveries / Receive Donations saves, the
// pharmacist's confirm, Incoming Stock, Expiry Tracking and the catalog.
//
// An expiry date is never typed and never worked out from the delivery date:
//   scanned - read from the box's 2D code (GS1 DataMatrix)
//   label   - Month + Year picked from what is printed on the box, saved as
//             the last day of that month
// The medicine's shelf life only CHECKS it (expiry_shelf_problem): a date
// further away than the shelf life is almost always a wrong scan or a wrong
// pick, so the inspector can't send it until it is fixed.
//
// Batch no. = GabayMed's (given on confirm). Lot no. = the manufacturer's.
// The browser side is assets/js/expiry-scan.js.

/**
 * Short expiry: under this many months to go (2026-12-09). The same rule as
 * the saves (staff/inspection-actions.php, pharmacist/receipts-to-confirm.php:
 * '+12 months'); the pages pass it to ExpiryScan.setRules() for the
 * Expired / Expires in N days / OK badge on each line.
 */
const EXPIRY_SHORT_MONTHS = 12;

const EXPIRY_SOURCES = [
    'scanned' => ['Scanned', 'src-scan'],
    'label'   => ['Picked from label', 'src-pick'],
];

/** Label + CSS class for where an expiry came from; NULL = typed before 2026-10-14. */
function expiry_source_pill(?string $source): array
{
    return EXPIRY_SOURCES[$source ?? ''] ?? ['Typed', 'src-typed'];
}

function expiry_source_html(?string $source): string
{
    [$label, $class] = expiry_source_pill($source);
    return '<span class="exp-src ' . $class . '">' . htmlspecialchars($label) . '</span>';
}

/** Whole calendar months from today to the expiry (Oct 14 -> Oct 31 = 0, -> Nov 30 = 1). */
function expiry_months_left(string $expiry, ?string $today = null): int
{
    $t = $today ?? date('Y-m-d');
    return ((int) substr($expiry, 0, 4) - (int) substr($t, 0, 4)) * 12 + ((int) substr($expiry, 5, 2) - (int) substr($t, 5, 2));
}

/** "2028-08-xx" -> "2028-08-31": a month / year from the label means the end of that month. */
function expiry_month_end(string $ymd): string
{
    return date('Y-m-t', strtotime(substr($ymd, 0, 7) . '-01'));
}

/**
 * Why this expiry can't be sent, or null when it is fine. Only the shelf
 * life is checked here (expired / short expiry are conditions, handled by
 * the caller): months to expiry longer than the medicine's shelf life.
 */
function expiry_shelf_problem(string $expiry, ?int $shelfMonths): ?string
{
    if ($shelfMonths === null || $shelfMonths <= 0) {
        return null;
    }
    $left = expiry_months_left($expiry);
    if ($left > $shelfMonths) {
        return "the expiry (" . date('M Y', strtotime($expiry)) . ") is {$left} months away - longer than its {$shelfMonths}-month shelf life. Check the box: the scan or the month / year picked may be wrong";
    }
    return null;
}

/** Manufacturer's lot no.: printable, trimmed, max 50 (GS1 AI 10 allows 20). */
function expiry_clean_lot(?string $lot): ?string
{
    $lot = trim(preg_replace('/[^\x20-\x7E]/', '', (string) $lot));
    return $lot === '' ? null : mb_substr($lot, 0, 50);
}

/** GTIN as stored in inventory_medicines.barcode: digits; a GTIN-14 starting with 0 is kept as its EAN-13. */
function expiry_clean_gtin(?string $gtin): ?string
{
    $g = preg_replace('/\D/', '', (string) $gtin);
    if (strlen($g) < 8 || strlen($g) > 14) {
        return null;
    }
    if (strlen($g) === 14 && $g[0] === '0') {
        $g = substr($g, 1);
    }
    return $g;
}

/**
 * The product code as a GTIN-14 (2026-12-09): digits, left-padded with
 * zeros (4806520350771 -> 04806520350771) - the form a 2D code carries.
 * Codes are COMPARED in this form (SQL: LPAD(barcode, 14, '0')), so a
 * medicine linked by its 1D barcode is found by its 2D code and the other
 * way round, whether the catalog holds 13 or 14 digits.
 */
function expiry_gtin14(?string $gtin): ?string
{
    $g = preg_replace('/\D/', '', (string) $gtin);
    if (strlen($g) < 8 || strlen($g) > 14) {
        return null;
    }
    return str_pad($g, 14, '0', STR_PAD_LEFT);
}

/**
 * GTIN check digit (2026-12-09) - the same test as ExpiryScan.checkDigitOk():
 * 8 to 14 digits, the last one the mod-10 check digit of the rest. Leading
 * zeros don't change it, so a code and its GTIN-14 pass or fail together.
 */
function expiry_gtin_check_ok(string $digits): bool
{
    if (!preg_match('/^\d{8,14}$/', $digits)) {
        return false;
    }
    $sum = 0;
    $w = 3;
    for ($i = strlen($digits) - 2; $i >= 0; $i--) {
        $sum += (int) $digits[$i] * $w;
        $w = 4 - $w;
    }
    return (10 - $sum % 10) % 10 === (int) $digits[strlen($digits) - 1];
}

/** Lots already in stock records: [medicine_id => [LOT (upper) => expiry]]. $medicineIds = null for all. */
function expiry_known_lots(mysqli $conn, ?array $medicineIds = null): array
{
    $sql = "SELECT medicine_id, lot_no, expiry_date FROM medicine_batches WHERE lot_no IS NOT NULL AND lot_no <> '' AND expiry_date IS NOT NULL";
    if ($medicineIds !== null) {
        $ids = array_values(array_filter(array_map('intval', $medicineIds)));
        if (!$ids) {
            return [];
        }
        $sql .= ' AND medicine_id IN (' . implode(',', $ids) . ')';
    }
    $out = [];
    $res = $conn->query($sql . ' ORDER BY batch_id');
    while ($res && ($r = $res->fetch_assoc())) {
        $out[(int) $r['medicine_id']][strtoupper($r['lot_no'])] = $r['expiry_date'];
    }
    return $out;
}

/** The expiry a lot of this medicine is already on record with (null = new lot). */
function expiry_lot_on_record(mysqli $conn, int $medicineId, string $lot): ?string
{
    $stmt = $conn->prepare("SELECT expiry_date FROM medicine_batches WHERE medicine_id = ? AND UPPER(lot_no) = UPPER(?) AND expiry_date IS NOT NULL ORDER BY batch_id LIMIT 1");
    $stmt->bind_param('is', $medicineId, $lot);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_row();
    $stmt->close();
    return $row[0] ?? null;
}

/**
 * Learn a product code the first time a box is scanned: saved on the
 * medicine only when it has none yet and no other medicine uses it.
 */
function expiry_learn_gtin(mysqli $conn, int $medicineId, ?string $gtin): void
{
    $code = expiry_clean_gtin($gtin);
    if ($code === null) {
        return;
    }
    $key = expiry_gtin14($code);
    $stmt = $conn->prepare("SELECT 1 FROM inventory_medicines WHERE LPAD(barcode, 14, '0') = ? LIMIT 1");
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $taken = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    if ($taken) {
        return;
    }
    $stmt = $conn->prepare("UPDATE inventory_medicines SET barcode = ? WHERE medicine_id = ? AND (barcode IS NULL OR barcode = '')");
    $stmt->bind_param('si', $code, $medicineId);
    $stmt->execute();
    $stmt->close();
}

/**
 * Checks one line before it goes to the pharmacist. Returns the problems
 * (empty = OK to send). $line: label, medicine_id, accepted, expiry,
 * source, lot, shelf (months or null).
 */
function expiry_send_problems(mysqli $conn, array $line): array
{
    $problems = [];
    if ((int) $line['accepted'] <= 0) {
        return $problems; // not going into stock - nothing to check
    }
    if ($line['expiry'] === null || $line['source'] === null) {
        return ["{$line['label']}: no expiry yet - scan the box or pick the month / year from its label"];
    }
    $shelf = expiry_shelf_problem($line['expiry'], $line['shelf']);
    if ($shelf !== null) {
        $problems[] = "{$line['label']}: {$shelf}";
    }
    if ($line['lot'] !== null) {
        $onRecord = expiry_lot_on_record($conn, (int) $line['medicine_id'], $line['lot']);
        if ($onRecord !== null && $onRecord !== $line['expiry']) {
            $problems[] = "{$line['label']}: lot {$line['lot']} is already in stock with expiry " . date('M j, Y', strtotime($onRecord)) . ' - check the box';
        }
    }
    return $problems;
}

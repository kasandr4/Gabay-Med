<?php
// pharmacist/receipts-to-confirm.php
// Shown as "Incoming Stock" in the sidebar and page title (2026-10-10).
// Receipts to Confirm (2026-10-07, 052_storage_inspector.sql): deliveries and
// donations the Storage Inspector inspected. Stock only goes in when the
// pharmacist confirms here (two-person control, the IAR's Acceptance);
// "Return" sends it back to the inspector with a note.
// 2026-10-09: deliveries show Requested / Received / Variance + Condition;
// donations (2026-10-10, bulk) show Received / Expiry / Condition.
// 2026-10-10: clickable icon panels (includes/stat_icons.php), search +
// filters in the address bar, and ONE Receipts list (waiting first) instead
// of "Waiting for you" + "Recently decided".
// 2026-10-14 (057_expiry_from_box.sql): each line shows Batch no. (GabayMed's,
// given when you confirm), Lot no. (the manufacturer's, from the box), Expiry
// and where it came from (Scanned / Picked from label). The inspector can't
// send a line whose expiry doesn't fit the medicine's shelf life, so there is
// no check to do here - Confirm and Return work as before.
// 2026-12-07 (sql/donation_new_medicine_2026-12-07.sql): a donation can carry
// "New medicine" lines (not in the catalog yet). Each needs "Add to catalog"
// (pre-filled with what the inspector typed + shelf life, reorder point, Rx)
// or "Match to existing medicine" (typo / duplicate) before Confirm works
// (receipt-actions.php, includes/new_medicine.php). Return still works.
// 2026-12-09 (docs/incoming-stock-draft.html): two views, chosen here on the
// server.
//   LIST    (no ?id): panels, Search & filter, Receipts.
//   REVIEW  (?id=N):  breadcrumb, "<IAR> — Donation from / Delivery from",
//           View IAR + Back to list, the lines, the note and the actions -
//           nothing of the list is rendered.
// The list's filters (q, type, status, result, from, to, who, quick, page)
// ride along in the URL: Review links carry them, "Back to list" and the
// breadcrumb return to them, and every action form posts them as "back" so
// receipt-actions.php returns to the same list after Confirm / Return (or to
// this review, with the message, when something was wrong). Old links with
// #receiptDetail still open the review.

require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/inspections.php';
require_once '../includes/unit_label.php'; // 'PCS' shown as 'pcs' (2026-12-06)
require_once '../includes/expiry_scan.php';
require_once '../includes/new_medicine.php';
require_once '../includes/stat_icons.php';

$flash = $_SESSION['receipt_flash'] ?? null;
unset($_SESSION['receipt_flash']);

// ---- The list's filters (2026-10-10), in the address bar (GET) -------------
// With no filters at all the list opens on "Waiting for you".
$g = fn(string $k) => trim((string) ($_GET[$k] ?? ''));
$ymd = fn(string $v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
$f = [
    'q'      => mb_substr($g('q'), 0, 80),
    'type'   => in_array($g('type'), ['po', 'donation'], true) ? $g('type') : '',
    'status' => in_array($g('status'), ['waiting', 'confirmed', 'returned'], true) ? $g('status') : '',
    'result' => in_array($g('result'), ['complete', 'partial'], true) ? $g('result') : '',
    'from'   => $ymd($g('from')),
    'to'     => $ymd($g('to')),
    'who'    => mb_substr($g('who'), 0, 150),
    'quick'  => in_array($g('quick'), ['waiting', 'po', 'donation', 'returned', 'confirmed', 'all'], true) ? $g('quick') : '',
];
$page = ctype_digit($g('page')) && (int) $g('page') > 1 ? (int) $g('page') : 0;
$filtered = array_filter($f, fn($v) => $v !== '');

// What the list was opened with, exactly ("quick=all" kept): carried to the
// review and back. Empty = the default list (Waiting for you).
$listArgs = array_filter($f + ['page' => $page ?: ''], fn($v) => $v !== '');
$listUrl = function (array $extra = []) use ($listArgs): string {
    $qs = http_build_query(array_merge($listArgs, $extra));
    return 'receipts-to-confirm.php' . ($qs !== '' ? '?' . $qs : '');
};
$backQuery = http_build_query($listArgs);
$backField = '<input type="hidden" name="back" value="' . htmlspecialchars($backQuery) . '">';

// ---- REVIEW: one receipt ---------------------------------------------------
$detail = null;
if (isset($_GET['id'])) {
    $detail = inspection_load($conn, (int) $_GET['id']);
    if ($detail && !in_array($detail['status'], ['waiting', 'confirmed', 'returned'], true)) {
        $detail = null; // a draft is the inspector's, not shown here
    }
    if ($detail) {
        // Typed PO no. (paper PO); an old purchase_orders record otherwise.
        if (empty($detail['po_no']) && $detail['po_id']) {
            $detail['po_no'] = $conn->query("SELECT po_no FROM purchase_orders WHERE po_id = " . (int) $detail['po_id'])->fetch_row()[0] ?? '';
        }
        $detail['pr_no'] = $detail['pr_id'] ? ($conn->query("SELECT pr_no FROM purchase_requests WHERE pr_id = " . (int) $detail['pr_id'])->fetch_row()[0] ?? '') : '';
        $u = $conn->query("SELECT first_name, last_name FROM users WHERE user_id = " . (int) $detail['inspected_by'])->fetch_assoc();
        $detail['inspector'] = $u ? trim($u['first_name'] . ' ' . $u['last_name']) : '';
    } elseif (!$flash) {
        $flash = ['type' => 'error', 'message' => 'That receipt was not found. Here is the list.'];
    }
}
$review = $detail !== null;

if ($review) {
    // New medicines on a waiting donation (2026-12-07): what the pharmacist must
    // add to the catalog or match before confirming, and the lists the forms use.
    $newLines = [];
    $catalogList = $formList = $unitList = [];
    if ($detail['type'] === 'donation' && $detail['status'] === 'waiting') {
        $newLines = array_values(array_filter($detail['items'], fn($it) => $it['unresolved']));
        if ($newLines) {
            $catalogList = $conn->query("SELECT medicine_id, name, unit, barcode FROM inventory_medicines ORDER BY name")->fetch_all(MYSQLI_ASSOC);
            $formList = catalog_forms($conn);
            $unitList = catalog_units($conn);
        }
    }
    $newOld = $_SESSION['rc_new_old'] ?? []; // what was typed, when adding failed
    unset($_SESSION['rc_new_old']);
    // Best guess for "Match": the catalog medicine whose name shares the most words with the typed one.
    // Only names sharing the generic name's first 5 letters count (a typo like
    // "Amoxicilin" still finds Amoxicillin); strength / form words then break ties.
    $guessMatch = function (array $it) use (&$catalogList): int {
        $words = fn(string $s) => array_values(array_filter(preg_split('/[^a-z0-9]+/', mb_strtolower($s)), fn($w) => strlen($w) > 1));
        $generic = $words((string) $it['new_medicine_name']);
        if (!$generic) {
            return 0;
        }
        $stem = substr($generic[0], 0, 5);
        $extra = $words($it['new_strength'] . ' ' . $it['new_form']);
        $best = 0;
        $bestScore = 0;
        foreach ($catalogList as $m) {
            $name = mb_strtolower($m['name']);
            if (!str_contains($name, $stem)) {
                continue;
            }
            $score = 10;
            foreach (array_merge($generic, $extra) as $w) {
                if (str_contains($name, $w)) {
                    $score++;
                }
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = (int) $m['medicine_id'];
            }
        }
        return $best;
    };
    $soon = date('Y-m-d', strtotime('+12 months'));
    // Batch no. is GabayMed's: given on confirm (PR-2026-0009-01, or the donation's STK-#####).
    $batchCell = function (array $it) use ($detail): string {
        if (($detail['status'] ?? '') === 'confirmed' && $it['lot_no']) {
            return htmlspecialchars($it['lot_no']);
        }
        return (int) $it['qty_accepted'] > 0 ? '<span class="muted-t">Given on confirm</span>' : '<span class="muted-t">—</span>';
    };
    $lotCell = fn(array $it): string => $it['mfr_lot_no'] ? htmlspecialchars($it['mfr_lot_no']) : '<span class="muted-t">—</span>';
    $srcCell = fn(array $it): string => $it['expiry_date'] ? expiry_source_html($it['expiry_source']) : '<span class="muted-t">—</span>';
    $from = $detail['type'] === 'po'
        ? 'Delivery from ' . ($detail['supplier_name'] ?: 'the supplier')
        : 'Donation from ' . ($detail['donor_name'] ?: 'a donor');
    $refs = $detail['type'] === 'po'
        ? array_filter([
            $detail['pr_no'] ? $detail['pr_no'] : '',
            'PO ' . ($detail['po_no'] ?: '—'),
            'DR ' . ($detail['dr_no'] ?: '—'),
            $detail['invoice_no'] ? 'Invoice ' . $detail['invoice_no'] : '',
        ])
        : ['Ref. ' . ($detail['donation_ref'] ?: '—')];
} else {
    // ---- LIST: panels + search + filters + receipts ------------------------
    if (!$filtered) {
        $f['quick'] = 'waiting';
    }
    if ($f['quick'] === 'all') {
        $f['quick'] = '';
    }
    $rq = fn(array $extra = []) => 'receipts-to-confirm.php?' . http_build_query(array_filter(array_merge($f, $extra), fn($v) => $v !== '' && $v !== null));

    $monthStart = date('Y-m-01');
    $panel = $conn->query(
        "SELECT SUM(status = 'waiting') AS waiting, SUM(status = 'waiting' AND type = 'po') AS po, SUM(status = 'waiting' AND type = 'donation') AS donation,
                SUM(status = 'returned') AS returned, SUM(status = 'confirmed' AND confirmed_at >= '{$monthStart}') AS confirmed
         FROM inspections"
    )->fetch_assoc();
    $panel = array_map('intval', $panel);

    $where = ["i.status IN ('waiting','confirmed','returned')"];
    $types = '';
    $args = [];
    if ($f['q'] !== '') {
        $like = '%' . $f['q'] . '%';
        $where[] = "(i.iar_no LIKE ? OR COALESCE(i.po_no, po.po_no) LIKE ? OR pr.pr_no LIKE ? OR i.dr_no LIKE ? OR i.donation_ref LIKE ? OR i.supplier_name LIKE ? OR i.donor_name LIKE ? OR i.return_note LIKE ?
                     OR EXISTS (SELECT 1 FROM inspection_items s JOIN inventory_medicines sm ON sm.medicine_id = s.medicine_id WHERE s.inspection_id = i.inspection_id AND (sm.name LIKE ? OR s.lot_no LIKE ? OR s.mfr_lot_no LIKE ?))
                     OR EXISTS (SELECT 1 FROM inspection_items s WHERE s.inspection_id = i.inspection_id AND s.new_medicine_name LIKE ?))";
        $types .= str_repeat('s', 12);
        array_push($args, ...array_fill(0, 12, $like));
    }
    foreach (['type' => 'i.type', 'status' => 'i.status', 'result' => 'i.result'] as $k => $col) {
        if ($f[$k] !== '') {
            $where[] = "{$col} = ?";
            $types .= 's';
            $args[] = $f[$k];
        }
    }
    if ($f['from'] !== '') {
        $where[] = 'COALESCE(DATE(i.inspected_at), i.delivered_date) >= ?';
        $types .= 's';
        $args[] = $f['from'];
    }
    if ($f['to'] !== '') {
        $where[] = 'COALESCE(DATE(i.inspected_at), i.delivered_date) <= ?';
        $types .= 's';
        $args[] = $f['to'];
    }
    if ($f['who'] !== '') {
        $where[] = 'COALESCE(i.supplier_name, i.donor_name) = ?';
        $types .= 's';
        $args[] = $f['who'];
    }
    $quickWhere = [
        'waiting'   => "i.status = 'waiting'",
        'po'        => "i.status = 'waiting' AND i.type = 'po'",
        'donation'  => "i.status = 'waiting' AND i.type = 'donation'",
        'returned'  => "i.status = 'returned'",
        'confirmed' => "i.status = 'confirmed' AND i.confirmed_at >= '{$monthStart}'",
    ];
    if ($f['quick'] !== '') {
        $where[] = $quickWhere[$f['quick']];
    }
    $stmt = $conn->prepare(
        "SELECT i.inspection_id, i.iar_no, i.type, i.status, COALESCE(i.supplier_name, i.donor_name) AS who, i.donation_ref, i.dr_no, i.result, i.inspected_at,
                i.return_note, COALESCE(i.confirmed_at, i.returned_at) AS decided_at,
                COALESCE(i.po_no, po.po_no) AS po_no, pr.pr_no, u.first_name, u.last_name,
                (SELECT COUNT(*) FROM inspection_items ii WHERE ii.inspection_id = i.inspection_id) AS items,
                (SELECT COUNT(*) FROM inspection_items ii WHERE ii.inspection_id = i.inspection_id AND ii.qty_rejected > 0) AS not_added
         FROM inspections i
         LEFT JOIN purchase_orders po ON po.po_id = i.po_id
         LEFT JOIN purchase_requests pr ON pr.pr_id = i.pr_id
         LEFT JOIN users u ON u.user_id = i.inspected_by
         WHERE " . implode(' AND ', $where) . "
         ORDER BY i.status = 'waiting' DESC,
                  CASE WHEN i.status = 'waiting' THEN i.inspected_at END ASC,
                  COALESCE(i.confirmed_at, i.returned_at, i.inspected_at) DESC"
    );
    if ($types !== '') {
        $stmt->bind_param($types, ...$args);
    }
    $stmt->execute();
    $receipts = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $parties = array_column($conn->query(
        "SELECT DISTINCT COALESCE(supplier_name, donor_name) AS w FROM inspections WHERE status <> 'draft' AND COALESCE(supplier_name, donor_name) IS NOT NULL ORDER BY w"
    )->fetch_all(MYSQLI_ASSOC), 'w');
    $quickLabels = ['waiting' => 'Waiting for you', 'po' => 'Deliveries waiting', 'donation' => 'Donations waiting', 'returned' => 'Returned to inspector', 'confirmed' => 'Confirmed this month'];
    // A panel link: its filter, or back to everything when it is already on.
    $panelHref = fn(string $q) => $rq(['quick' => $f['quick'] === $q ? 'all' : $q]);
    // Review / View: this receipt, with the list exactly as it is now (quick=all
    // and page kept) so "Back to list" returns here.
    $reviewHref = fn(int $id) => $listUrl(['id' => $id]);
}

$current_page = 'receipts-to-confirm';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?php echo $review ? htmlspecialchars($detail['iar_no']) . ' - ' : ''; ?>Incoming Stock - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/inspector.css?v=<?= @filemtime(__DIR__ . '/../assets/css/inspector.css') ?>">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <?php if ($review): $isWaiting = $detail['status'] === 'waiting'; ?>
                <!-- ===== REVIEW VIEW (2026-12-09): this receipt only ===== -->
                <nav class="breadcrumb rc-crumb" aria-label="Breadcrumb">
                    <ol>
                        <li><a href="dashboard.php">Home</a></li>
                        <li><a href="<?php echo htmlspecialchars($listUrl()); ?>" data-back>Incoming Stock</a></li>
                        <li><span aria-current="page"><span class="num"><?php echo htmlspecialchars($detail['iar_no']); ?></span></span></li>
                    </ol>
                </nav>
                <header class="page-header rc-review-head">
                    <div class="rc-review-title">
                        <h1><span class="num"><?php echo htmlspecialchars($detail['iar_no']); ?></span> — <?php echo htmlspecialchars($from); ?></h1>
                        <p class="page-subtitle">
                            Inspected by <?php echo htmlspecialchars($detail['inspector'] ?: '—'); ?><?php echo $detail['inspected_at'] ? ' on ' . date('M j, Y g:i A', strtotime($detail['inspected_at'])) : ''; ?>
                            · <?php echo htmlspecialchars(implode(' · ', $refs)); ?>
                            · delivered <?php echo date('M j, Y', strtotime($detail['delivered_date'])); ?>
                        </p>
                    </div>
                    <div class="rc-review-acts">
                        <a class="btn btn-secondary" target="_blank" rel="noopener" href="print-iar.php?id=<?php echo (int) $detail['inspection_id']; ?>">View IAR</a>
                        <a class="btn btn-secondary" href="<?php echo htmlspecialchars($listUrl()); ?>" data-back>&larr; Back to list</a>
                    </div>
                </header>

                <?php if ($flash): ?>
                    <div class="insp-flash <?php echo $flash['type'] === 'success' ? 'ok' : 'bad'; ?>" role="<?php echo $flash['type'] === 'success' ? 'status' : 'alert'; ?>"><?php echo htmlspecialchars($flash['message']); ?></div>
                <?php endif; ?>

                <section class="card" id="receiptDetail">
                    <div class="insp-items-wrap">
                        <?php if ($detail['type'] === 'po'): ?>
                            <!-- 2026-10-09: same Requested / Received / Variance as the inspector's form. -->
                            <table class="insp-table">
                                <thead>
                                    <tr>
                                        <th>Medicine</th>
                                        <th class="insp-cmp first">Requested</th>
                                        <th class="insp-cmp">Received</th>
                                        <th class="insp-cmp last">Variance</th>
                                        <th>Batch no. <small class="th-sub">(GabayMed)</small></th>
                                        <th>Lot no. <small class="th-sub">(manufacturer)</small></th>
                                        <th>Expiry</th>
                                        <th>Source</th>
                                        <th>Condition</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($detail['items'] as $it): $shortExp = $it['expiry_date'] && $it['expiry_date'] < $soon;
                                        [$vLabel, $vTone] = inspection_variance((int) $it['qty_ordered'], (int) $it['qty_delivered']);
                                        $adds = inspection_condition_adds($it['item_condition']); ?>
                                        <tr>
                                            <td><strong><?php echo htmlspecialchars($it['medicine_name']); ?></strong></td>
                                            <td class="insp-cmp first"><?php echo number_format((int) $it['qty_ordered']); ?></td>
                                            <td class="insp-cmp"><?php echo number_format((int) $it['qty_delivered']); ?></td>
                                            <td class="insp-cmp last"><span class="insp-var <?php echo $vTone; ?>"><?php echo $vLabel; ?></span></td>
                                            <td><?php echo $batchCell($it); ?></td>
                                            <td><?php echo $lotCell($it); ?></td>
                                            <td><?php echo $it['expiry_date'] ? date('M j, Y', strtotime($it['expiry_date'])) : '—'; ?><?php if ($shortExp): ?><small class="warn-t">under 12 months</small><?php endif; ?></td>
                                            <td><?php echo $srcCell($it); ?></td>
                                            <td><span class="<?php echo $adds ? ($it['item_condition'] === 'good' ? '' : 'warn-t') : 'bad-t'; ?>"><?php echo htmlspecialchars(inspection_condition_label($it['item_condition'])); ?></span><?php if (!$adds): ?><small class="bad-t">not added to stock</small><?php endif; ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php else: ?>
                            <!-- Donation (2026-10-10): bulk rows - Received, Expiry, Condition. One
                             batch number (STK-#####) for the whole donation, shown once confirmed. -->
                            <table class="insp-table">
                                <thead>
                                    <tr>
                                        <th>Medicine</th>
                                        <th>Received</th>
                                        <th>Batch no. <small class="th-sub">(GabayMed)</small></th>
                                        <th>Lot no. <small class="th-sub">(manufacturer)</small></th>
                                        <th>Expiry</th>
                                        <th>Source</th>
                                        <th>Condition</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($detail['items'] as $it): $shortExp = $it['expiry_date'] && $it['expiry_date'] < $soon;
                                        $adds = inspection_condition_adds($it['item_condition']); ?>
                                        <tr<?php echo $it['unresolved'] ? ' class="rc-row-new"' : ''; ?>>
                                            <td><strong><?php echo htmlspecialchars($it['medicine_name']); ?></strong><?php if ($it['is_new']): ?><span class="nm-tag">New medicine</span><?php endif; ?>
                                                <?php if ($it['unresolved']): ?><small class="warn-t">Add to the catalog or match it below</small>
                                                <?php elseif ($it['is_new'] && $it['new_resolution'] === 'added'): ?><span class="rc-done">&#10003; Added to the catalog</span>
                                                <?php elseif ($it['is_new'] && $it['new_resolution'] === 'matched'): ?><span class="rc-done">&#10003; Matched to an existing medicine (typed: <?php echo htmlspecialchars(new_med_display_name((string) $it['new_medicine_name'], $it['new_strength'], $it['new_form'])); ?>)</span><?php endif; ?>
                                                <?php if ($it['is_new'] && $it['gtin']): ?><small>Product code <span class="num"><?php echo htmlspecialchars($it['gtin']); ?></span></small><?php endif; ?></td>
                                            <td><?php echo number_format((int) $it['qty_delivered']); ?> <?php echo htmlspecialchars(unit_label($it['med_unit'])); ?></td>
                                            <td><?php echo $batchCell($it); ?></td>
                                            <td><?php echo $lotCell($it); ?></td>
                                            <td><?php echo $it['expiry_date'] ? date('M j, Y', strtotime($it['expiry_date'])) : '—'; ?><?php if ($shortExp): ?><small class="warn-t">under 12 months</small><?php endif; ?></td>
                                            <td><?php echo $srcCell($it); ?></td>
                                            <td><span class="<?php echo $adds ? ($it['item_condition'] === 'good' ? '' : 'warn-t') : 'bad-t'; ?>"><?php echo htmlspecialchars(inspection_condition_label($it['item_condition'])); ?></span><?php if (!$adds): ?><small class="bad-t">not added to stock</small><?php endif; ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php endif; ?>
                    </div>
                    <p class="insp-note">Batch no. = GabayMed's, given when you confirm. Lot no. = the manufacturer's, read from the box. Expiries come from the box (scanned, or month / year picked from the label) and were checked against each medicine's shelf life before the inspector could send this.</p>
                    <?php if ($isWaiting && $newLines): ?>
                        <?php include __DIR__ . '/includes/receipt-new-medicines.php'; ?>
                    <?php endif; ?>
                    <?php if ($isWaiting): ?>
                        <div class="insp-decide">
                            <form method="POST" action="receipt-actions.php">
                                <?php echo csrf_field(); ?>
                                <?php echo $backField; ?>
                                <input type="hidden" name="inspection_id" value="<?php echo (int) $detail['inspection_id']; ?>">
                                <input type="hidden" name="action" value="confirm">
                                <?php if ($newLines): ?>
                                    <button type="submit" class="btn btn-primary" disabled title="Add or match every new medicine first">Confirm &amp; add to stock</button>
                                    <small class="warn-t">Add or match the <?php echo count($newLines); ?> new medicine<?php echo count($newLines) === 1 ? '' : 's'; ?> above first.</small>
                                <?php else: ?>
                                    <button type="submit" class="btn btn-primary" onclick="return confirm('Add the accepted quantities to stock?');">Confirm &amp; add to stock</button>
                                <?php endif; ?>
                            </form>
                            <form method="POST" action="receipt-actions.php" class="insp-return">
                                <?php echo csrf_field(); ?>
                                <?php echo $backField; ?>
                                <input type="hidden" name="inspection_id" value="<?php echo (int) $detail['inspection_id']; ?>">
                                <input type="hidden" name="action" value="return">
                                <input aria-label="What should the inspector fix?" type="text" name="note" maxlength="255" required placeholder="What should the inspector fix? (e.g. recount the Ranitidine)">
                                <button type="submit" class="btn btn-secondary">Return to inspector</button>
                            </form>
                        </div>
                    <?php else: [$label, $tone] = INSPECTION_STATUS[$detail['status']]; ?>
                        <p class="insp-note">Status: <span class="insp-pill <?php echo $tone; ?>"><?php echo $label; ?></span></p>
                    <?php endif; ?>
                </section>

            <?php else: ?>
                <!-- ===== LIST VIEW ===== -->
                <header class="page-header">
                    <div>
                        <h1>Incoming Stock</h1>
                        <p class="page-subtitle">Deliveries and donations the Storage Inspector checked. Stock goes in only when you confirm.</p>
                    </div>
                </header>

                <?php if ($flash): ?>
                    <div class="insp-flash <?php echo $flash['type'] === 'success' ? 'ok' : 'bad'; ?>" role="<?php echo $flash['type'] === 'success' ? 'status' : 'alert'; ?>"><?php echo htmlspecialchars($flash['message']); ?></div>
                <?php endif; ?>

                <section class="stats-grid stats-5">
                    <?php echo stat_panel($panelHref('waiting'), 'amber', 'clock', $panel['waiting'], 'Waiting for you', $f['quick'] === 'waiting'); ?>
                    <?php echo stat_panel($panelHref('po'), 'teal', 'truck', $panel['po'], 'Deliveries waiting', $f['quick'] === 'po'); ?>
                    <?php echo stat_panel($panelHref('donation'), 'blue', 'gift', $panel['donation'], 'Donations waiting', $f['quick'] === 'donation'); ?>
                    <?php echo stat_panel($panelHref('returned'), 'red', 'return', $panel['returned'], 'Returned to inspector', $f['quick'] === 'returned'); ?>
                    <?php echo stat_panel($panelHref('confirmed'), 'green', 'check', $panel['confirmed'], 'Confirmed this month', $f['quick'] === 'confirmed'); ?>
                </section>

                <section class="card">
                    <div class="card-header">
                        <div>
                            <h2>Search &amp; filter</h2><span class="card-subtitle">Search by IAR, PR, PO, DR, supplier, donor or medicine.</span>
                        </div>
                    </div>
                    <form id="rcFilters" method="GET" class="insp-filters">
                        <input type="hidden" name="quick" value="<?php echo htmlspecialchars($f['quick'] !== '' ? $f['quick'] : 'all'); ?>">
                        <label>Search<input type="text" data-search-box name="q" value="<?php echo htmlspecialchars($f['q']); ?>" placeholder="e.g. IAR-2026-0003, PHO, Amoxicillin"></label>
                        <label>Type<select name="type">
                                <option value="">All</option>
                                <option value="po" <?php echo $f['type'] === 'po' ? ' selected' : ''; ?>>Delivery</option>
                                <option value="donation" <?php echo $f['type'] === 'donation' ? ' selected' : ''; ?>>Donation</option>
                            </select></label>
                        <label>Status<select name="status">
                                <option value="">All</option><?php foreach (['waiting' => 'Waiting', 'confirmed' => 'Confirmed', 'returned' => 'Returned'] as $k => $l): ?><option value="<?php echo $k; ?>" <?php echo $f['status'] === $k ? ' selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?>
                            </select></label>
                        <label>Result<select name="result">
                                <option value="">All</option>
                                <option value="complete" <?php echo $f['result'] === 'complete' ? ' selected' : ''; ?>>Complete</option>
                                <option value="partial" <?php echo $f['result'] === 'partial' ? ' selected' : ''; ?>>Partial</option>
                            </select></label>
                        <label>From<input type="date" name="from" value="<?php echo htmlspecialchars($f['from']); ?>"></label>
                        <label>To<input type="date" name="to" value="<?php echo htmlspecialchars($f['to']); ?>"></label>
                        <label>Supplier / donor<select name="who">
                                <option value="">All</option><?php foreach ($parties as $p): ?><option<?php echo $f['who'] === $p ? ' selected' : ''; ?>><?php echo htmlspecialchars($p); ?></option><?php endforeach; ?>
                            </select></label>
                    </form>
                    <div class="insp-filterbar">
                        <span><?php echo count($receipts); ?> receipt<?php echo count($receipts) === 1 ? '' : 's'; ?></span>
                        <span><a class="btn btn-secondary btn-sm" href="receipts-to-confirm.php?quick=all">Clear filters</a></span>
                    </div>
                </section>

                <section class="card">
                    <div class="card-header">
                        <div>
                            <h2>Receipts<?php if ($f['quick'] !== ''): ?> <a class="rc-chip" href="<?php echo htmlspecialchars($rq(['quick' => 'all'])); ?>" title="Show all"><?php echo htmlspecialchars($quickLabels[$f['quick']]); ?> &times;</a><?php endif; ?></h2>
                            <span class="card-subtitle">Waiting ones first (oldest first), then the rest newest first.</span>
                        </div>
                    </div>
                    <?php if (!$receipts): ?>
                        <p class="insp-empty"><?php echo $f['quick'] === 'waiting' && count($filtered) <= 1 ? 'Nothing is waiting for confirmation.' : 'No receipts match. Try a different word or filter.'; ?></p>
                    <?php else: ?>
                        <div class="insp-items-wrap">
                            <table class="insp-table rc-list">
                                <thead>
                                    <tr>
                                        <th>IAR</th>
                                        <th>Type</th>
                                        <th>From</th>
                                        <th>Items</th>
                                        <th>Result</th>
                                        <th>Inspected by</th>
                                        <th>Status</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($receipts as $w): [$label, $tone] = INSPECTION_STATUS[$w['status']]; ?>
                                        <tr class="<?php echo $w['status'] === 'waiting' ? 'rc-wait' : ''; ?>">
                                            <td><strong><span class="num"><?php echo htmlspecialchars($w['iar_no']); ?></span></strong></td>
                                            <td><?php if ($w['type'] === 'po'): ?>Delivery · <?php echo htmlspecialchars($w['pr_no'] ?? ''); ?><small><?php echo $w['po_no'] ? 'PO ' . htmlspecialchars($w['po_no']) : ''; ?><?php echo $w['dr_no'] ? ' · DR ' . htmlspecialchars($w['dr_no']) : ''; ?></small><?php else: ?>Donation<small>Ref. <?php echo htmlspecialchars($w['donation_ref'] ?: '—'); ?></small><?php endif; ?></td>
                                            <td><?php echo htmlspecialchars($w['who'] ?? ''); ?></td>
                                            <td><?php echo (int) $w['items']; ?><?php if ((int) $w['not_added'] > 0): ?><small class="bad-t"><?php echo (int) $w['not_added']; ?> not added</small><?php endif; ?></td>
                                            <td><span class="insp-pill <?php echo $w['result'] === 'complete' ? 'ok' : 'warn'; ?>"><?php echo $w['result'] === 'complete' ? 'Complete' : 'Partial'; ?></span></td>
                                            <td><?php echo htmlspecialchars(inspection_person($w['first_name'], $w['last_name'])); ?><small><?php echo $w['inspected_at'] ? date('M j, g:i A', strtotime($w['inspected_at'])) : ''; ?></small></td>
                                            <td><span class="insp-pill <?php echo $tone; ?>"><?php echo $w['status'] === 'waiting' ? 'Waiting for you' : $label; ?></span><?php if ($w['status'] !== 'waiting' && $w['decided_at']): ?><small><span class="num"><?php echo date('M j, g:i A', strtotime($w['decided_at'])); ?></span><?php echo $w['status'] === 'returned' && $w['return_note'] ? ' · "' . htmlspecialchars($w['return_note']) . '"' : ''; ?></small><?php endif; ?></td>
                                            <td class="insp-act">
                                                <?php if ($w['status'] === 'waiting'): ?>
                                                    <a class="btn btn-primary btn-sm" href="<?php echo htmlspecialchars($reviewHref((int) $w['inspection_id'])); ?>">Review</a>
                                                <?php else: ?>
                                                    <a class="btn btn-secondary btn-sm" href="<?php echo htmlspecialchars($reviewHref((int) $w['inspection_id'])); ?>">View</a>
                                                    <?php if ($w['status'] === 'confirmed'): ?><a class="btn btn-secondary btn-sm" target="_blank" rel="noopener" href="print-iar.php?id=<?php echo (int) $w['inspection_id']; ?>">Print IAR</a><?php endif; ?>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>
    <script>
        // Old links ended in #receiptDetail (2026-12-09: the review is its own
        // view now) - drop the anchor so the page opens at the top.
        if (location.hash === '#receiptDetail') {
            history.replaceState(null, '', location.pathname + location.search);
            window.scrollTo(0, 0);
        }
        // Filters apply as you type / pick (GET), like Inspection Reports.
        (function() {
            const form = document.getElementById('rcFilters');
            if (!form) return;
            form.addEventListener('submit', function() {
                form.querySelectorAll('input, select').forEach(function(el) {
                    if (!el.value) el.disabled = true;
                });
            });
            const submit = function() {
                form.requestSubmit ? form.requestSubmit() : form.submit();
            };
            let t = null;
            form.querySelectorAll('select, input[type=date]').forEach(function(el) {
                el.addEventListener('change', submit);
            });
            const q = form.querySelector('input[name=q]');
            q.addEventListener('input', function() {
                clearTimeout(t);
                t = setTimeout(submit, 450);
            });
            q.addEventListener('keydown', function(e) {
                if (e.key === 'Escape') {
                    q.value = '';
                    submit();
                }
            });
            if (new URLSearchParams(location.search).has('q')) {
                q.focus();
                const v = q.value;
                q.value = '';
                q.value = v;
            }
        })();
    </script>
</body>

</html>

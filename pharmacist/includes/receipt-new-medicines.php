<?php
// pharmacist/includes/receipt-new-medicines.php
// Included by pharmacist/receipts-to-confirm.php (2026-12-07,
// sql/donation_new_medicine_2026-12-07.sql) for a waiting donation with
// "New medicine" lines: one block per line with two choices, posted to
// receipt-actions.php:
//   Add to catalog            - pre-filled with what the inspector typed
//                               (name, strength, form, unit, pcs/box, product
//                               code) + shelf life, reorder point, Rx / OTC
//   Match to existing medicine - it is really already in the catalog
// Expects: $detail, $newLines, $catalogList, $formList, $unitList, $newOld,
// $guessMatch (all set by receipts-to-confirm.php), and $backField (2026-12-09:
// the list's filters, so the review keeps them after Add / Match).

if (!isset($detail, $newLines) || !$newLines) {
    return;
}
?>
<div class="rc-new" id="newMedicines">
    <h3><span class="nm-tag" style="margin:0 6px 0 0">New medicine</span><?php echo count($newLines); ?> line<?php echo count($newLines) === 1 ? '' : 's'; ?> not in the catalog yet</h3>
    <p>Add each one to the catalog, or match it to a medicine that is already there (typo / duplicate). Then confirm: the stock goes in as a new batch with the lot and expiry from the box, and the product code is saved to the medicine.</p>
    <datalist id="rcForms">
        <?php foreach ($formList as $fm): ?><option value="<?php echo htmlspecialchars($fm); ?>"></option><?php endforeach; ?>
    </datalist>
    <?php foreach ($newLines as $it):
        $iid = (int) $it['item_id'];
        $old = $newOld[$iid] ?? [];
        $mode = ($old['action'] ?? '') === 'match_new_medicine' ? 'match' : 'add';
        $v = fn(string $k, $default) => htmlspecialchars((string) ($old[$k] ?? $default));
        $form = (string) ($it['new_form'] ?? '');
        $guess = (int) ($old['medicine_id'] ?? 0) ?: $guessMatch($it);
    ?>
        <div class="rc-new-line" data-new-line>
            <div class="rc-new-head">
                <strong><?php echo htmlspecialchars($it['medicine_name']); ?></strong>
                <small><?php echo number_format((int) $it['qty_delivered']); ?> <?php echo htmlspecialchars(unit_label($it['new_unit'])); ?>
                    · lot <?php echo htmlspecialchars($it['mfr_lot_no'] ?: '—'); ?>
                    · expiry <?php echo $it['expiry_date'] ? date('M j, Y', strtotime($it['expiry_date'])) : '—'; ?>
                    <?php if ($it['expiry_date']): ?>(<?php echo expiry_months_left($it['expiry_date']); ?> months away)<?php endif; ?>
                    · product code <?php echo htmlspecialchars($it['gtin'] ?: 'none (not scanned)'); ?></small>
            </div>
            <div class="rc-new-tabs" role="tablist" aria-label="How to handle <?php echo htmlspecialchars($it['medicine_name']); ?>">
                <button type="button" role="tab" id="rcTabAdd<?php echo $iid; ?>" aria-controls="rcAdd<?php echo $iid; ?>" aria-selected="<?php echo $mode === 'add' ? 'true' : 'false'; ?>" data-tab="add">Add to catalog</button>
                <button type="button" role="tab" id="rcTabMatch<?php echo $iid; ?>" aria-controls="rcMatch<?php echo $iid; ?>" aria-selected="<?php echo $mode === 'match' ? 'true' : 'false'; ?>" data-tab="match">Match to existing medicine</button>
            </div>

            <form method="POST" action="receipt-actions.php" class="rc-new-form" id="rcAdd<?php echo $iid; ?>" role="tabpanel" aria-labelledby="rcTabAdd<?php echo $iid; ?>" data-pane="add" <?php echo $mode === 'add' ? '' : 'hidden'; ?>>
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="add_new_medicine">
                <input type="hidden" name="inspection_id" value="<?php echo (int) $detail['inspection_id']; ?>">
                <input type="hidden" name="item_id" value="<?php echo $iid; ?>">
                <?php echo $backField ?? ''; ?>
                <label>Generic name *<input type="text" name="generic" maxlength="120" required value="<?php echo $v('generic', $it['new_medicine_name']); ?>"></label>
                <label>Strength *<input type="text" name="strength" maxlength="50" required value="<?php echo $v('strength', $it['new_strength']); ?>"></label>
                <label>Form *<input type="text" name="form" maxlength="40" required list="rcForms" value="<?php echo $v('form', $form); ?>"><span class="rc-hint">Saved in the name: "Generic Strength (Form)"</span></label>
                <label>Unit *<select name="unit" required>
                        <?php $selUnit = (string) ($old['unit'] ?? $it['new_unit']);
                        foreach ($unitList as $u): ?><option value="<?php echo htmlspecialchars($u); ?>" <?php echo strcasecmp($u, $selUnit) === 0 ? ' selected' : ''; ?>><?php echo htmlspecialchars(unit_label($u)); ?></option><?php endforeach; ?>
                    </select></label>
                <label>Pcs per box<input type="number" name="units_per_box" min="1" max="99999" step="1" value="<?php echo $v('units_per_box', $it['new_units_per_box'] ?? ''); ?>" placeholder="1"></label>
                <label>Product code<input type="text" name="barcode" inputmode="numeric" maxlength="14" pattern="\d{8,14}" value="<?php echo $v('barcode', $it['gtin'] ?? ''); ?>" placeholder="8-14 digits"><span class="rc-hint">From the box the inspector scanned</span></label>
                <label>Shelf life (months) *<input type="number" name="shelf_life_months" min="1" max="120" step="1" required value="<?php echo $v('shelf_life_months', new_med_default_shelf($form)); ?>"><span class="rc-hint">From the label / package insert (pre-filled by form)</span></label>
                <label>Reorder point<input type="number" name="minimum_stock" min="0" step="1" value="<?php echo $v('minimum_stock', '0'); ?>"><span class="rc-hint">Minimum stock before reordering (in <?php echo htmlspecialchars(unit_label($it['new_unit'])); ?>)</span></label>
                <label>Prescription<select name="requires_rx">
                        <option value="1" <?php echo ($old['requires_rx'] ?? '1') === '1' ? ' selected' : ''; ?>>Rx (prescription-only)</option>
                        <option value="0" <?php echo ($old['requires_rx'] ?? '1') === '0' ? ' selected' : ''; ?>>OTC (over the counter)</option>
                    </select></label>
                <div class="rc-acts">
                    <button type="submit" class="btn btn-primary btn-sm">Add to catalog</button>
                    <small>It is added with 0 in stock; the stock goes in when you confirm the receipt.</small>
                </div>
            </form>

            <form method="POST" action="receipt-actions.php" class="rc-match" id="rcMatch<?php echo $iid; ?>" role="tabpanel" aria-labelledby="rcTabMatch<?php echo $iid; ?>" data-pane="match" <?php echo $mode === 'match' ? '' : 'hidden'; ?>>
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="match_new_medicine">
                <input type="hidden" name="inspection_id" value="<?php echo (int) $detail['inspection_id']; ?>">
                <input type="hidden" name="item_id" value="<?php echo $iid; ?>">
                <?php echo $backField ?? ''; ?>
                <label>Find<input type="text" data-search-box data-match-filter placeholder="Type to narrow the list…" aria-label="Filter the medicine list"></label>
                <label>Medicine in the catalog *<select name="medicine_id" required data-match-select>
                        <option value="">Choose…</option>
                        <?php foreach ($catalogList as $m): ?><option value="<?php echo (int) $m['medicine_id']; ?>" <?php echo (int) $m['medicine_id'] === $guess ? ' selected' : ''; ?>><?php echo htmlspecialchars($m['name'] . ' · ' . unit_label($m['unit']) . ($m['barcode'] ? ' · code ' . $m['barcode'] : '')); ?></option><?php endforeach; ?>
                    </select></label>
                <button type="submit" class="btn btn-primary btn-sm">Match</button>
            </form>
        </div>
    <?php endforeach; ?>
</div>
<script>
    // Tabs + the match list filter (2026-12-07).
    (function() {
        document.querySelectorAll('[data-new-line]').forEach(function(box) {
            const tabs = box.querySelectorAll('[role=tab]');
            tabs.forEach(function(t) {
                t.addEventListener('click', function() {
                    tabs.forEach(function(o) {
                        o.setAttribute('aria-selected', o === t ? 'true' : 'false');
                    });
                    box.querySelectorAll('[data-pane]').forEach(function(p) {
                        p.hidden = p.dataset.pane !== t.dataset.tab;
                    });
                });
                t.addEventListener('keydown', function(e) {
                    if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
                    const other = Array.from(tabs).find(function(o) {
                        return o !== t;
                    });
                    other.focus();
                    other.click();
                });
            });
            const filter = box.querySelector('[data-match-filter]'),
                sel = box.querySelector('[data-match-select]');
            if (filter && sel) filter.addEventListener('input', function() {
                const words = filter.value.toLowerCase().split(/\s+/).filter(Boolean);
                let first = null;
                Array.from(sel.options).forEach(function(o) {
                    if (!o.value) return;
                    const hit = words.every(function(w) {
                        return o.text.toLowerCase().indexOf(w) !== -1;
                    });
                    o.hidden = !hit;
                    if (hit && !first) first = o;
                });
                const cur = sel.selectedOptions[0];
                if (first && (!sel.value || (cur && cur.hidden))) sel.value = first.value;
            });
        });
    })();
</script>

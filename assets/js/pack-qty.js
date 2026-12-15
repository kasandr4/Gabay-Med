/* assets/js/pack-qty.js
   GabayMed — entering quantities in boxes / pieces (2026-10-06,
   051_packaging_boxes_strips.sql; strips removed 2026-12-03; PHP side:
   includes/pack_units.php).
   Stock is always SAVED in pieces: these widgets only fill the page's
   existing pieces field, so the server receives exactly what it did before.

   window.GabayPack.linked(container, piecesInput, pack)
       Purchase requests: "[6] boxes = [600] pcs". Type in either, the other
       follows. A pieces amount that isn't whole boxes shows "Not a whole box
       (6 boxes + 50 pcs)" with a Round-up button - it never rounds by itself.
   window.GabayPack.breakdown(container, piecesInput, pack)
       Receiving / counts: "[5] boxes + [24] pcs = 524 pcs".
       The pieces field is filled with the total (and stays in sync if the
       page sets it).
   window.GabayPack.text(pieces, pack) -> "4 boxes + 32 pcs"
   window.GabayPack.fromData(el) -> pack read from data-per-box,
       data-box-label, data-unit.

   pack = {box: pieces per box (0 = none), boxLabel, unit}. A strip /
   stripLabel passed by an older page is ignored. With no box size the widgets do
   nothing and the plain pieces field is used, as before. */
(function () {
    'use strict';

    function n(v) { const x = parseInt(v, 10); return isNaN(x) || x < 0 ? 0 : x; }
    function word(k, label) {
        const w = String(label || '').toLowerCase();
        if (k === 1) return w;
        return /(x|s|ch|sh)$/.test(w) ? w + 'es' : w + 's';
    }
    function unitWord(k, unit) { var u = gmUnitLabel(unit); return (u === 'pcs' || k === 1) ? u : u + 's'; } // 'pcs' shown lower case (2026-12-06)

    function fromData(el) {
        const box = n(el.getAttribute('data-per-box'));
        return {
            box: box > 1 ? box : 0,
            boxLabel: el.getAttribute('data-box-label') || 'Box',
            unit: el.getAttribute('data-unit') || 'PCS'
        };
    }

    function text(pieces, p) {
        let rest = Math.max(0, pieces | 0);
        const parts = [];
        if (p.box) { const b = Math.floor(rest / p.box); rest -= b * p.box; if (b) parts.push(b + ' ' + word(b, p.boxLabel)); }
        if (rest || !parts.length) parts.push(rest.toLocaleString() + ' ' + unitWord(rest, p.unit));
        return parts.join(' + ');
    }

    (function styles() {
        if (document.getElementById('pack-qty-styles')) return;
        const css = [
            '.pq{display:flex;flex-wrap:wrap;gap:6px;align-items:center}',
            '.pq input{width:74px;min-width:0;height:36px;padding:0 8px;border:1px solid var(--border,var(--gm-n-200));border-radius:8px;font:inherit;font-size:13.5px;background:var(--gm-white)}',
            '.pq input:focus{outline:none;border-color:var(--teal,var(--gm-primary));box-shadow:0 0 0 3px rgb(var(--gm-primary-rgb) / .12)}',
            '.pq span{font-size:12.5px;color:var(--text-secondary,var(--gm-n-700));white-space:nowrap;font-weight:500}',
            '.pq-total{flex-basis:100%;font-size:12.5px;font-weight:700;color:var(--gm-primary-700)}',
            '.pq-round{flex-basis:100%;font-size:12px;color:var(--gm-amber-700);background:var(--gm-amber-50);border:1px solid var(--gm-amber-200);border-radius:8px;padding:5px 8px;display:flex;gap:8px;align-items:center;flex-wrap:wrap;font-weight:500}',
            // [hidden] must win over display:flex above.
            '.pq-round[hidden],.pq [hidden]{display:none!important}',
            '.pq-round button{border:1px solid var(--gm-amber-400);background:var(--gm-white);border-radius:6px;padding:2px 8px;font:inherit;font-size:12px;font-weight:700;color:var(--gm-amber-700);cursor:pointer}',
            '.pq-hidden-pieces{position:absolute!important;width:1px!important;height:1px!important;opacity:0!important;pointer-events:none!important}',
            // Inside table cells: one tight line + the total under it.
            'td.pq-cell{min-width:250px}',
            // Each input stays on one line with its label ("[5] boxes").
            '.pq-pair{display:inline-flex;align-items:center;gap:5px;white-space:nowrap}',
            '.pq-plus{color:var(--gm-n-600)}',
            '.pq.pq-line{flex-wrap:nowrap;gap:6px}',
            '.pq.pq-line .pq-total{flex-basis:auto;margin-left:8px}',
            '.pq.pq-compact{display:grid;grid-template-columns:auto;gap:4px;justify-items:start}',
            '.pq.pq-compact .pq-plus{display:none}',
            '.pq.pq-compact input{width:58px;height:32px;padding:0 6px;font-size:13px}',
            '.pq.pq-compact span{font-size:12px;font-weight:500}',
            '.pq.pq-compact .pq-total,.pq.pq-compact .pq-round{font-size:12px;font-weight:500}'
        ].join('');
        const st = document.createElement('style');
        st.id = 'pack-qty-styles';
        st.textContent = css;
        document.head.appendChild(st);
    })();

    function fire(input) {
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    // ---- Purchase requests: boxes <-> pieces ---------------------------------
    // opts.into: put "[6] boxes = 600 pcs" on a separate line (that element)
    // and leave the pieces field where it is (e.g. a narrow grid column).
    function linked(container, pieces, p, opts) {
        opts = opts || {};
        if (!p.box || !container || !pieces || container.dataset.pq) return null;
        container.dataset.pq = 'linked';
        const wrap = document.createElement('div');
        const inCell = !opts.into && (container.tagName === 'TD' || !!container.closest('td'));
        wrap.className = 'pq' + (inCell ? ' pq-compact' : '');
        if (inCell) (container.tagName === 'TD' ? container : container.closest('td')).classList.add('pq-cell');
        wrap.innerHTML = '<input type="number" min="0" step="1" class="pq-boxes" aria-label="' + word(2, p.boxLabel) + '"><span>' + word(2, p.boxLabel) + ' =</span>';
        if (opts.into) {
            wrap.classList.add('pq-line');
            opts.into.appendChild(wrap);
            const eq = document.createElement('span');
            eq.className = 'pq-eq';
            wrap.appendChild(eq);
            const sync = function () {
                const v = pieces.value === '' ? 0 : n(pieces.value);
                eq.textContent = v.toLocaleString() + ' ' + unitWord(2, p.unit);
            };
            pieces.addEventListener('input', sync);
            wrap._sync = sync;
        } else {
            pieces.parentNode.insertBefore(wrap, pieces);
            wrap.appendChild(pieces);
            const unit = document.createElement('span');
            unit.textContent = unitWord(2, p.unit);
            wrap.appendChild(unit);
        }
        const note = document.createElement('div');
        note.className = 'pq-round';
        note.hidden = true;
        wrap.appendChild(note);
        const boxes = wrap.querySelector('.pq-boxes');

        function check() {
            const v = pieces.value === '' ? null : n(pieces.value);
            if (v === null || v % p.box === 0) { note.hidden = true; return; }
            const up = Math.ceil(v / p.box);
            note.innerHTML = 'Not a whole ' + p.boxLabel.toLowerCase() + ' (' + text(v, { box: p.box, boxLabel: p.boxLabel, unit: p.unit }) + '). ' +
                '<button type="button">Round up to ' + up + ' ' + word(up, p.boxLabel) + ' (' + (up * p.box).toLocaleString() + ' ' + unitWord(2, p.unit) + ')</button>';
            note.hidden = false;
            note.querySelector('button').onclick = function () {
                boxes.value = up; pieces.value = up * p.box; check(); fire(pieces);
            };
        }
        function fromPieces() {
            const v = pieces.value === '' ? null : n(pieces.value);
            boxes.value = v === null ? '' : (v % p.box === 0 ? v / p.box : Math.round(v / p.box * 10) / 10);
            check();
        }
        boxes.addEventListener('input', function () {
            pieces.value = boxes.value === '' ? '' : n(boxes.value) * p.box;
            check();
            fire(pieces);
        });
        pieces.addEventListener('input', function (e) { if (e.isTrusted) fromPieces(); });
        fromPieces();
        if (wrap._sync) wrap._sync();
        return { refresh: fromPieces };
    }

    // ---- Receiving / counts: boxes + pieces -> total pieces --------------------
    // opts.into: put the boxes / pieces line in that element (e.g. a
    // full-width row under a narrow table row) and keep the pieces field
    // visible but read-only, showing the total.
    // opts.totalOnly: the total line shows just "= 600 pcs" (no "(20 boxes)"),
    // for the one-line Received cell of Inspect Deliveries (2026-10-10).
    function breakdown(container, pieces, p, opts) {
        opts = opts || {};
        if (!p.box || !container || !pieces || container.dataset.pq) return null;
        container.dataset.pq = 'breakdown';
        const wrap = document.createElement('div');
        const inCell = !opts.into && (container.tagName === 'TD' || !!container.closest('td'));
        wrap.className = 'pq' + (inCell ? ' pq-compact' : '');
        if (inCell) (container.tagName === 'TD' ? container : container.closest('td')).classList.add('pq-cell');
        if (opts.into) wrap.classList.add('pq-line');
        const boxes = word(2, p.boxLabel).toLowerCase();
        wrap.innerHTML =
            '<span class="pq-pair"><input type="number" min="0" step="1" class="pq-b" aria-label="' + boxes + '"><span>' + boxes + '</span></span>' +
            '<span class="pq-plus">+</span><span class="pq-pair"><input type="number" min="0" step="1" class="pq-p" aria-label="loose ' + unitWord(2, p.unit) + '"><span>' + (p.box ? 'loose ' : '') + unitWord(2, p.unit) + '</span></span>' +
            '<div class="pq-total"></div>';
        if (opts.into) {
            opts.into.appendChild(wrap);
            pieces.readOnly = true;
            pieces.setAttribute('tabindex', '-1');
            pieces.title = 'Total in pieces - enter boxes and pieces below';
        } else {
            pieces.parentNode.insertBefore(wrap, pieces);
            // The original pieces field stays in the form (it's what gets
            // saved) but is driven by the three boxes.
            pieces.classList.add('pq-hidden-pieces');
            pieces.setAttribute('tabindex', '-1');
        }
        const b = wrap.querySelector('.pq-b'), lp = wrap.querySelector('.pq-p'), total = wrap.querySelector('.pq-total');

        function show(v) { total.textContent = '= ' + v.toLocaleString() + ' ' + unitWord(2, p.unit) + (v && !inCell && !opts.totalOnly ? ' (' + text(v, p) + ')' : ''); }
        function fromParts() {
            const any = b.value !== '' || lp.value !== '';
            const v = n(b.value) * p.box + n(lp.value);
            pieces.value = any ? v : '';
            show(v);
            fire(pieces);
        }
        function fromPieces() {
            const v = pieces.value === '' ? null : n(pieces.value);
            if (v === null) { b.value = ''; lp.value = ''; show(0); return; }
            const bb = Math.floor(v / p.box), rest = v - bb * p.box;
            b.value = bb; lp.value = rest;
            show(v);
        }
        [b, lp].forEach(function (x) { x.addEventListener('input', fromParts); });
        fromPieces();
        return { refresh: fromPieces };
    }

    window.GabayPack = { linked: linked, breakdown: breakdown, text: text, fromData: fromData };
})();

// 'PCS' is SHOWN as 'pcs' (2026-12-06; PHP twin: includes/unit_label.php).
// Display only - values sent back to the server are never passed through it.
function gmUnitLabel(u) {
    var s = String(u == null ? '' : u).trim();
    return /^(pcs|piece)$/i.test(s) ? 'pcs' : s;
}

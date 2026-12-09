/*
 * assets/js/barcode-link.js - "Link barcodes" and "Import barcodes" on the
 * Head Pharmacist's Medicine Catalog (2026-12-09).
 *
 * Link barcodes: the Storage Inspector's scanner (ExpiryScan.scanBar from
 * expiry-scan.js - USB scanner, camera, typing; GS1 / 13-14 digit GTIN
 * normalising and the check-digit test) with a different handler:
 *   - a code already linked  -> green "Already linked: <medicine>" + Unlink
 *   - a new code             -> the catalog search opens with the cursor in
 *     it; 2+ letters, pick (arrows / click), Enter -> linked, and the Scan
 *     box gets the focus back for the next box
 * A medicine that already has another code can't be picked (its code is
 * shown); a code linked to one medicine is "Already linked" for every other.
 * "Linked this session" lists each link with Undo.
 *
 * Import barcodes: .xlsx / .csv (Catalog ID or Medicine name + Barcode) ->
 * preview (nothing changes) -> "Link N barcodes" applies only the valid rows.
 * The server (pharmacist/medicine-catalog-action.php) re-checks everything
 * and writes the audit log.
 *
 * Page contract: <script type="application/json" id="bcData">{ csrf,
 * medicines: [{ id, name, unit, code }] }</script>, the #bc* elements in
 * medicine-catalog.php. After every change it fires "bc:changed" on document
 * ({ detail: { id, code } }) so the page's lists and counts follow.
 */
(function () {
    'use strict';
    const ES = window.ExpiryScan;
    const dataEl = document.getElementById('bcData');
    if (!ES || !dataEl) return;
    const DATA = JSON.parse(dataEl.textContent);
    const esc = ES.esc;
    const ACTIONS = 'medicine-catalog-action.php';

    const meds = DATA.medicines.map(function (m) {
        return { id: +m.id, name: m.name, unit: m.unit || '', code: m.code || '' };
    });
    const byId = {};
    const byKey = {};
    meds.forEach(function (m) {
        byId[m.id] = m;
        const k = ES.gtinKey(m.code);
        if (k) byKey[k] = m;
    });
    const label = function (id) { return 'MED-' + String(id).padStart(4, '0'); };
    const leftCount = function () { return meds.filter(function (m) { return !m.code; }).length; };

    async function post(fields, file) {
        const body = new FormData();
        Object.keys(fields).forEach(function (k) { body.append(k, fields[k]); });
        if (file) body.append('import_file', file);
        body.append('csrf_token', DATA.csrf);
        let res, out;
        try {
            res = await fetch(ACTIONS, { method: 'POST', body: body });
            out = await res.json();
        } catch (e) {
            throw new Error('Could not reach the server. Check the connection and try again.');
        }
        if (!res.ok || !out.success) throw new Error(out.error || 'Could not save.');
        return out;
    }

    // One place that keeps the in-page catalog in step with a link / unlink.
    function setCode(id, code) {
        const m = byId[id];
        if (!m) return;
        const oldKey = ES.gtinKey(m.code);
        if (oldKey && byKey[oldKey] === m) delete byKey[oldKey];
        m.code = code || '';
        const k = ES.gtinKey(m.code);
        if (k) byKey[k] = m;
        const left = document.getElementById('bcLeft');
        if (left) left.textContent = leftCount();
        document.dispatchEvent(new CustomEvent('bc:changed', { detail: { id: id, code: m.code } }));
    }

    // ---- Modes: Link barcodes / Import barcodes ---------------------------
    const linkBtn = document.getElementById('bcLinkBtn');
    const importBtn = document.getElementById('bcImportBtn');
    const linkCard = document.getElementById('bcLinkCard');
    const importCard = document.getElementById('bcImportCard');
    const scanIn = document.getElementById('bcScan');
    let bar = null;

    function openLink(on) {
        linkCard.hidden = !on;
        linkBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
        if (on) {
            importCard.hidden = true;
            importBtn.setAttribute('aria-pressed', 'false');
            linkCard.scrollIntoView({ block: 'nearest' });
            scanIn.focus({ preventScroll: true });
        }
    }
    function openImport(on) {
        importCard.hidden = !on;
        importBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
        if (on) {
            openLink(false);
            importCard.scrollIntoView({ block: 'nearest' });
        }
    }
    linkBtn.addEventListener('click', function () { openLink(linkCard.hidden); });
    importBtn.addEventListener('click', function () { openImport(importCard.hidden); });
    linkCard.querySelector('[data-bc-done]').addEventListener('click', function () { openLink(false); linkBtn.focus(); });
    importCard.querySelector('[data-bc-done]').addEventListener('click', function () { openImport(false); importBtn.focus(); });
    const showLeft = document.getElementById('bcShowLeft');
    if (showLeft) showLeft.addEventListener('click', function () {
        document.dispatchEvent(new CustomEvent('bc:show-left'));
    });

    // ---- Link barcodes ------------------------------------------------------
    const msg = document.getElementById('bcMsg');
    const pick = document.getElementById('bcPick');
    const pickHead = document.getElementById('bcPickHead');
    const pickSearch = document.getElementById('bcPickSearch');
    const pickList = document.getElementById('bcPickList');
    const pickErr = document.getElementById('bcPickErr');
    const sessBody = document.querySelector('#bcSession tbody');
    const sessCount = document.getElementById('bcSessionCount');
    let pending = null;   // { digits, key } waiting for a medicine
    let results = [];     // medicines listed in the picker
    let active = -1;      // index into results
    let linkedCount = 0;

    function say(kind, html) {
        msg.className = 'exp-toast ' + kind;
        msg.innerHTML = html;
        msg.hidden = false;
    }
    function backToScan() {
        setTimeout(function () { scanIn.focus({ preventScroll: true }); }, 0);
    }
    // The code as stored / shown: a GTIN-14 starting with 0 shown as its 13 digits.
    function shownCode(key) {
        return key.charAt(0) === '0' ? key.slice(1) : key;
    }

    function closePick() {
        pending = null;
        pick.hidden = true;
        pickSearch.value = '';
        pickList.innerHTML = '';
        pickErr.hidden = true;
        pickSearch.removeAttribute('aria-activedescendant');
    }
    function openPick(key, why) {
        pending = { key: key, digits: shownCode(key) };
        pickHead.innerHTML = (why || 'New barcode') + ' <b>' + esc(pending.digits) + '</b>: type 2 or more letters of the medicine\'s name (or its catalog ID), pick it, then press Enter.';
        pickSearch.value = '';
        pickErr.hidden = true;
        render();
        pick.hidden = false;
        pickSearch.focus({ preventScroll: true });
    }

    function search(q) {
        q = q.trim().toLowerCase();
        const idm = q.match(/^(?:med-?)?0*(\d+)$/);
        if (!idm && q.replace(/\s/g, '').length < 2) return [];
        const words = q.split(/\s+/).filter(Boolean);
        const hits = meds.filter(function (m) {
            if (idm && m.id === +idm[1]) return true;
            const n = m.name.toLowerCase();
            return words.every(function (w) { return n.indexOf(w) !== -1; });
        });
        const blocked = function (m) { return !!m.code && ES.gtinKey(m.code) !== pending.key; };
        hits.sort(function (a, b) {
            return (blocked(a) - blocked(b)) ||
                ((a.name.toLowerCase().indexOf(words[0] || '') === 0 ? 0 : 1) - (b.name.toLowerCase().indexOf(words[0] || '') === 0 ? 0 : 1)) ||
                a.name.localeCompare(b.name);
        });
        return hits.slice(0, 8);
    }
    function pickable(m) {
        return !m.code || ES.gtinKey(m.code) === pending.key;
    }
    function render() {
        results = pending ? search(pickSearch.value) : [];
        active = results.findIndex(pickable);
        const q = pickSearch.value.trim();
        if (!results.length) {
            pickList.innerHTML = q.replace(/\s/g, '').length >= 2 ? '<li class="bc-none">No medicine matches &ldquo;' + esc(q) + '&rdquo;.</li>' : '';
        } else {
            pickList.innerHTML = results.map(function (m, i) {
                const ok = pickable(m);
                return '<li role="option" id="bcOpt' + i + '" data-i="' + i + '" aria-disabled="' + (ok ? 'false' : 'true') + '" aria-selected="' + (i === active ? 'true' : 'false') + '" class="' + (ok ? '' : 'bc-blocked ') + (i === active ? 'bc-active' : '') + '">' +
                    '<span class="bc-opt-name">' + esc(m.name) + '</span> <span class="bc-opt-meta">' + esc(label(m.id)) + (m.unit ? ' &middot; ' + esc(m.unit) : '') + '</span>' +
                    (ok ? '' : '<span class="bc-opt-has">has barcode ' + esc(m.code) + '</span>') + '</li>';
            }).join('');
        }
        if (active >= 0) pickSearch.setAttribute('aria-activedescendant', 'bcOpt' + active);
        else pickSearch.removeAttribute('aria-activedescendant');
    }
    function move(step) {
        if (!results.length) return;
        let i = active;
        for (let n = 0; n < results.length; n++) {
            i = (i + step + results.length) % results.length;
            if (pickable(results[i])) break;
        }
        if (!pickable(results[i])) return;
        active = i;
        pickList.querySelectorAll('li[role=option]').forEach(function (li) {
            const on = +li.dataset.i === active;
            li.classList.toggle('bc-active', on);
            li.setAttribute('aria-selected', on ? 'true' : 'false');
            if (on) li.scrollIntoView({ block: 'nearest' });
        });
        pickSearch.setAttribute('aria-activedescendant', 'bcOpt' + active);
    }

    let linking = false;
    async function link(m) {
        if (!pending || linking) return;
        if (!pickable(m)) {
            pickErr.textContent = m.name + ' already has barcode ' + m.code + '. Unlink it first (scan that box) if it is wrong.';
            pickErr.hidden = false;
            return;
        }
        const p = pending;
        linking = true;
        try {
            const out = await post({ action: 'link_barcode', medicine_id: m.id, barcode: p.digits });
            setCode(m.id, out.barcode);
            closePick();
            if (out.already) {
                say('ok', '&#10003; Already linked: <b>' + esc(m.name) + '</b> (' + esc(out.barcode) + ').');
            } else {
                addSession(m, out.barcode);
                say('ok', '&#10003; Linked <b>' + esc(out.barcode) + '</b> to <b>' + esc(m.name) + '</b>. Scan the next box.');
            }
            bar.say('ok', '&#10003; Linked: <b>' + esc(out.barcode) + '</b> &middot; ' + esc(m.name));
            backToScan();
        } catch (err) {
            pickErr.textContent = err.message;
            pickErr.hidden = false;
            pickSearch.focus({ preventScroll: true });
        } finally {
            linking = false;
        }
    }
    pickSearch.addEventListener('input', render);
    pickSearch.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowDown') { e.preventDefault(); move(1); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); move(-1); }
        else if (e.key === 'Enter') {
            e.preventDefault();
            if (active >= 0) link(results[active]);
            else if (results.length) {
                pickErr.textContent = 'That medicine already has another barcode and can\'t be picked.';
                pickErr.hidden = false;
            }
        } else if (e.key === 'Escape') {
            e.preventDefault();
            closePick();
            say('info', 'Not linked. Scan the next box.');
            backToScan();
        }
    });
    pickList.addEventListener('mousedown', function (e) { e.preventDefault(); }); // keep the cursor in the search
    pickList.addEventListener('click', function (e) {
        const li = e.target.closest('li[role=option]');
        if (!li) return;
        const m = results[+li.dataset.i];
        if (m) link(m);
    });
    pick.querySelector('[data-bc-cancel]').addEventListener('click', function () {
        closePick();
        say('info', 'Not linked. Scan the next box.');
        backToScan();
    });

    function addSession(m, code) {
        linkedCount++;
        sessCount.textContent = linkedCount;
        const d = new Date();
        const t = String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0') + ':' + String(d.getSeconds()).padStart(2, '0');
        const tr = document.createElement('tr');
        tr.dataset.id = m.id;
        tr.dataset.code = code;
        tr.innerHTML = '<td>' + esc(m.name) + ' <span class="bc-opt-meta">' + esc(label(m.id)) + '</span></td><td><code>' + esc(code) + '</code></td><td>' + t + '</td>' +
            '<td><button type="button" class="btn btn-secondary btn-sm" data-undo>Undo</button></td>';
        sessBody.insertBefore(tr, sessBody.firstChild);
        document.getElementById('bcSessionEmpty').hidden = true;
    }
    sessBody.addEventListener('click', async function (e) {
        const b = e.target.closest('[data-undo]');
        if (!b) return;
        const tr = b.closest('tr');
        const m = byId[+tr.dataset.id];
        b.disabled = true;
        try {
            await post({ action: 'unlink_barcode', medicine_id: m.id, barcode: tr.dataset.code, reason: 'undo' });
            setCode(m.id, '');
            linkedCount--;
            sessCount.textContent = linkedCount;
            tr.classList.add('bc-undone');
            b.replaceWith(Object.assign(document.createElement('span'), { className: 'bc-undone-tag', textContent: 'Undone' }));
            say('info', 'Undone: <b>' + esc(tr.dataset.code) + '</b> is no longer linked to <b>' + esc(m.name) + '</b>.');
        } catch (err) {
            b.disabled = false;
            say('err', '&#10007; ' + esc(err.message));
        }
        backToScan();
    });

    // Unlink from the "Already linked" line (a wrong link): then pick the right medicine.
    msg.addEventListener('click', async function (e) {
        const b = e.target.closest('[data-unlink]');
        if (!b) return;
        const m = byId[+b.dataset.unlink];
        const code = b.dataset.code;
        b.disabled = true;
        try {
            await post({ action: 'unlink_barcode', medicine_id: m.id, barcode: code, reason: 'unlink' });
            setCode(m.id, '');
            sessBody.querySelectorAll('tr').forEach(function (tr) {
                if (+tr.dataset.id === m.id && tr.dataset.code === code && !tr.classList.contains('bc-undone')) {
                    linkedCount--;
                    sessCount.textContent = linkedCount;
                    tr.classList.add('bc-undone');
                    const u = tr.querySelector('[data-undo]');
                    if (u) u.replaceWith(Object.assign(document.createElement('span'), { className: 'bc-undone-tag', textContent: 'Unlinked' }));
                }
            });
            say('ask', 'Unlinked <b>' + esc(code) + '</b> from <b>' + esc(m.name) + '</b>. Which medicine is this box? Pick the right one below, or press Esc.');
            openPick(ES.gtinKey(code), 'Barcode');
        } catch (err) {
            b.disabled = false;
            say('err', '&#10007; ' + esc(err.message));
        }
    });

    function handleCode(code) {
        const g = ES.parse(code);
        const key = g ? ES.gtinKey(g.gtin) : '';
        if (!key) {
            if (!pending) msg.hidden = true; // the red line under the Scan box says why
            return false;
        }
        const m = byKey[key];
        if (m) {
            closePick();
            say('ok', '&#10003; Already linked: <b>' + esc(m.name) + '</b> (' + esc(m.code) + ', ' + esc(label(m.id)) + '). ' +
                '<button type="button" class="btn btn-secondary btn-sm bc-unlink" data-unlink="' + m.id + '" data-code="' + esc(m.code) + '">Unlink</button>' +
                ' <span class="bc-hint">if this box isn\'t ' + esc(m.name) + '.</span>');
            return true;
        }
        say('ask', 'New barcode <b>' + esc(shownCode(key)) + '</b>. Which medicine is this box?');
        openPick(key);
        return 'asked';
    }

    bar = ES.scanBar(scanIn, handleCode, {
        result: msg,
        failHint: 'type the number under the barcode',
        confirmTyped: false,
        // Camera reads of a code not linked yet are checked first ("Is this the number...?").
        isKnown: function (key) { return !!byKey[key]; }
    });
    document.getElementById('bcCam').addEventListener('click', function () { bar.camera(); });

    // ---- Import barcodes ----------------------------------------------------
    const form = document.getElementById('bcImportForm');
    const fileIn = document.getElementById('bcFile');
    const out = document.getElementById('bcImportOut');
    const STATUS = {
        ok: ['Will be linked', 'ok'],
        same: ['Nothing to do', 'gray'],
        blank: ['No barcode', 'gray'],
        not_found: ['Not found', 'bad'],
        ambiguous: ['Not found', 'bad'],
        bad_check: ['Invalid check digit', 'bad'],
        bad_format: ['Not a barcode', 'bad'],
        taken: ['Linked to another medicine', 'warn'],
        has_other: ['Has another barcode', 'warn'],
        dup_file: ['Duplicate', 'warn']
    };
    let preview = null;

    form.addEventListener('submit', async function (e) {
        e.preventDefault();
        const f = fileIn.files[0];
        if (!f) { out.innerHTML = '<p class="bc-err">Choose an Excel (.xlsx) or .csv file first.</p>'; return; }
        const btn = form.querySelector('[type=submit]');
        btn.disabled = true;
        out.innerHTML = '<p class="bc-wait">Reading ' + esc(f.name) + '&hellip;</p>';
        try {
            preview = await post({ action: 'barcode_import_preview' }, f);
            showPreview();
        } catch (err) {
            preview = null;
            out.innerHTML = '<p class="bc-err">&#10007; ' + esc(err.message) + '</p>';
        } finally {
            btn.disabled = false;
        }
    });

    function showPreview() {
        const items = preview.items;
        const n = function (list) { return items.filter(function (it) { return list.indexOf(it.status) !== -1; }).length; };
        const okRows = items.filter(function (it) { return it.status === 'ok'; });
        const chips = [
            ['ok', 'Matched &mdash; will be linked', n(['ok'])],
            ['bad', 'Not found', n(['not_found', 'ambiguous'])],
            ['bad', 'Invalid check digit', n(['bad_check'])],
            ['bad', 'Not a barcode', n(['bad_format'])],
            ['warn', 'Already linked to another medicine / duplicate', n(['taken', 'has_other', 'dup_file'])],
            ['gray', 'Nothing to do', n(['same', 'blank'])]
        ].filter(function (c) { return c[2] > 0 || c[0] === 'ok'; });
        out.innerHTML =
            '<div class="bc-sum">' + chips.map(function (c) { return '<span class="insp-pill ' + c[0] + '">' + c[1] + ': <b>' + c[2] + '</b></span>'; }).join(' ') + '</div>' +
            '<div class="bc-prev-wrap"><table class="data-table bc-prev"><thead><tr><th>Line</th><th>In the file</th><th>Catalog medicine</th><th>Barcode</th><th>Result</th></tr></thead><tbody>' +
            items.map(function (it) {
                const s = STATUS[it.status] || [it.status, 'gray'];
                return '<tr data-status="' + esc(it.status) + '"><td>' + it.line + '</td>' +
                    '<td>' + esc(it.file_id || it.file_name || '—') + '</td>' +
                    '<td>' + (it.medicine ? esc(it.medicine) + ' <span class="bc-opt-meta">' + esc(label(it.medicine_id)) + '</span>' : '—') + '</td>' +
                    '<td><code>' + esc(it.code || it.file_code || '—') + '</code></td>' +
                    '<td><span class="insp-pill ' + s[1] + '">' + esc(s[0]) + '</span> <span class="bc-why">' + esc(it.msg) + '</span></td></tr>';
            }).join('') + '</tbody></table></div>' +
            '<div class="bc-apply-row"><button type="button" class="btn btn-primary" id="bcApply"' + (okRows.length ? '' : ' disabled') + '>' +
            (okRows.length ? 'Link ' + okRows.length + ' barcode' + (okRows.length === 1 ? '' : 's') : 'Nothing to link') + '</button>' +
            '<span class="bc-hint">Only the &ldquo;Will be linked&rdquo; rows are saved; fix the others in the file and import it again.</span></div>';
        const apply = document.getElementById('bcApply');
        apply.addEventListener('click', async function () {
            apply.disabled = true;
            apply.textContent = 'Linking…';
            try {
                const res = await post({
                    action: 'barcode_import_apply',
                    file: preview.file,
                    rows: JSON.stringify(okRows.map(function (it) { return { line: it.line, medicine_id: it.medicine_id, code: it.code }; }))
                });
                res.applied.forEach(function (a) { setCode(a.medicine_id, a.barcode); });
                out.innerHTML = '<p class="bc-done">&#10003; Linked <b>' + res.applied.length + '</b> barcode' + (res.applied.length === 1 ? '' : 's') + ' from ' + esc(preview.file) + '.' +
                    (res.skipped.length ? ' ' + res.skipped.length + ' row' + (res.skipped.length === 1 ? ' was' : 's were') + ' skipped because the catalog changed meanwhile: ' +
                        res.skipped.map(function (s) { return 'line ' + s.line + ' (' + esc(s.msg) + ')'; }).join('; ') + '.' : '') + '</p>';
                preview = null;
                form.reset();
            } catch (err) {
                apply.disabled = false;
                apply.textContent = 'Link ' + okRows.length + ' barcodes';
                out.insertAdjacentHTML('beforeend', '<p class="bc-err">&#10007; ' + esc(err.message) + '</p>');
            }
        });
    }
})();

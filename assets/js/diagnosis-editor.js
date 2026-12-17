/* assets/js/diagnosis-editor.js
   GabayMed — Diagnosis Suggestions editor (2026-10-05), doctor portal only
   (doctors are the only ones who may edit). Data + save rules:
   includes/diagnosis_editor.php.

   Left: searchable list (filters: all / not reviewed / switched off).
   Right: the chosen diagnosis - name, ICD-10, search terms (English +
   Filipino), guideline note, the Switch off / Switch back on button, and its medicines (role, adult/child,
   note) and its suggested laboratory tests. "Save" records who changed it (and clears "reviewed" when content
   changed); "Save & mark reviewed" also signs it off. */
(function () {
    'use strict';
    const cfg = window.dxEditor;
    if (!cfg) return;
    const D = cfg.data.diagnoses;
    const MEDS = cfg.data.medicines;
    const medName = {};
    MEDS.forEach(function (m) { medName[m.id] = m.name; });
    // Laboratory tests (2026-10-05, 050_lab_with_every_outcome.sql)
    const TESTS = cfg.data.tests || [];
    const testName = {};
    TESTS.forEach(function (t) { testName[t.id] = t.name; });

    const listEl = document.getElementById('dxeItems');
    const search = document.getElementById('dxeSearch');
    const editor = document.getElementById('dxeEditor');
    let filter = 'all';
    let current = null;   // diagnosis being edited (copy)
    let dirty = false;
    let confirmOff = false; // showing the "Switch off ...?" question

    const ROLES = [['first', 'First-line'], ['if_needed', 'If needed'], ['alternative', 'Alternative'], ['avoid', 'Avoid']];
    const FOR = [['all', 'Everyone'], ['adult', 'Adults'], ['child', 'Children (under 12)']];

    function esc(s) {
        return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
    function opts(list, val) {
        return list.map(function (o) { return '<option value="' + o[0] + '"' + (o[0] === val ? ' selected' : '') + '>' + o[1] + '</option>'; }).join('');
    }

    (function styles() {
        const css = [
            '.dxe-layout{display:grid;grid-template-columns:340px minmax(0,1fr);min-height:560px}',
            '.dxe-list{border-right:1px solid var(--border,var(--gm-n-200));display:flex;flex-direction:column;min-height:0}',
            '.dxe-list-tools{display:flex;gap:8px;padding:14px}',
            '.dxe-list-tools input{flex:1;min-width:0;height:38px;padding:0 10px;border:1px solid var(--border,var(--gm-n-200));border-radius:10px;font:inherit}',
            '.dxe-filter{display:flex;gap:4px;padding:0 14px 10px;flex-wrap:wrap}',
            '.dxe-filter button{border:1px solid var(--border,var(--gm-n-200));background:var(--gm-white);border-radius:999px;padding:4px 10px;font:inherit;font-size:12px;font-weight:600;cursor:pointer;color:var(--text-secondary,var(--gm-n-700))}',
            '.dxe-filter button.on{background:var(--teal,var(--gm-primary));border-color:var(--teal,var(--gm-primary));color:var(--gm-white)}',
            '.dxe-items{list-style:none;margin:0;padding:0 8px 12px;overflow:auto;max-height:640px}',
            '.dxe-items li{padding:9px 10px;border-radius:10px;cursor:pointer;display:flex;justify-content:space-between;gap:8px;align-items:center}',
            '.dxe-items li:hover{background:var(--gm-n-50)}.dxe-items li.on{background:var(--gm-primary-50)}',
            '.dxe-items .n{font-size:13.5px;font-weight:600}.dxe-items .c{font-size:12px;color:var(--text-muted,var(--gm-n-600));font-weight:500}',
            '.dxe-badge{font-size:12px;font-weight:700;border-radius:999px;padding:2px 7px;white-space:nowrap}',
            '.dxe-badge.ok{background:var(--gm-green-50);color:var(--gm-green-700)}.dxe-badge.no{background:var(--gm-amber-50);color:var(--gm-amber-700)}.dxe-badge.off{background:var(--gm-n-75);color:var(--gm-n-600)}',
            '.dxe-editor{padding:18px 22px;min-width:0}',
            '.dxe-empty{color:var(--text-muted,var(--gm-n-600));padding:40px 0;text-align:center}',
            '.dxe-grid{display:grid;grid-template-columns:2fr 1fr;gap:12px 14px}',
            '.dxe-grid .full{grid-column:1/-1}',
            '.dxe-editor label{display:block;font-size:12px;font-weight:700;color:var(--text-secondary,var(--gm-n-700));margin-bottom:5px}',
            '.dxe-editor input[type=text],.dxe-editor textarea,.dxe-editor select{width:100%;box-sizing:border-box;border:1px solid var(--border,var(--gm-n-200));border-radius:8px;font:inherit;font-size:13.5px;padding:8px 10px;background:var(--gm-white)}',
            '.dxe-editor textarea{min-height:60px;resize:vertical}',
            '.dxe-meta{font-size:12px;color:var(--text-muted,var(--gm-n-600));margin:4px 0 14px;font-weight:500}',
            '.dxe-meds{width:100%;border-collapse:collapse;margin-top:6px;font-size:13px}',
            '.dxe-meds th{text-align:left;font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:var(--text-muted,var(--gm-n-600));padding:6px}',
            '.dxe-meds td{padding:5px 6px;border-top:1px solid var(--gm-n-75);vertical-align:middle}',
            '.dxe-meds td:first-child{font-weight:600;min-width:180px}',
            '.dxe-meds td:nth-child(2) select{min-width:128px}.dxe-meds td:nth-child(3) select{min-width:170px}',
            '.dxe-meds select{height:34px;padding:0 6px}.dxe-meds input{height:34px;min-width:140px}',
            '.dxe-rm{border:0;background:var(--gm-red-50);color:var(--gm-red-700);border-radius:8px;width:30px;height:30px;cursor:pointer;font-size:16px}',
            '.dxe-addmed{display:flex;gap:8px;margin-top:10px}.dxe-addmed input{flex:1}',
            '.dxe-actions{display:flex;justify-content:flex-end;gap:8px;margin-top:18px;flex-wrap:wrap}',
            '.dxe-msg{font-size:13px;margin-top:10px}.dxe-msg.ok{color:var(--gm-green-700)}.dxe-msg.err{color:var(--gm-red-700)}',
            '.dxe-section{font-size:14px;margin:18px 0 4px}',
            // Switch off / switch back on bar (2026-10-16)
            '.dxe-status{grid-column:1/-1;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:10px 12px;border-radius:10px;border:1px solid var(--gm-n-200);background:var(--gm-n-50)}',
            '.dxe-status.off{border-color:var(--gm-n-200);background:var(--gm-n-25)}',
            '.dxe-status-text{display:flex;align-items:center;gap:8px;font-size:13px;color:var(--text-secondary,var(--gm-n-700))}',
            '.dxe-status-text strong{color:var(--text-primary,var(--gm-n-900))}',
            '.dxe-dot{width:9px;height:9px;border-radius:50%;background:var(--gm-primary);flex-shrink:0}.dxe-status.off .dxe-dot{background:var(--gm-n-400)}',
            '.dxe-status-btns{display:flex;gap:8px;flex-wrap:wrap}',
            '.dxe-btn-off{border:1px solid var(--gm-red-200);background:var(--gm-white);color:var(--gm-red-700);border-radius:8px;padding:7px 14px;font:inherit;font-size:13px;font-weight:600;cursor:pointer}',
            '.dxe-btn-off:hover{background:var(--gm-red-50)}',
            '.dxe-btn-off.solid{background:var(--gm-red);border-color:var(--gm-red);color:var(--gm-white)}.dxe-btn-off.solid:hover{background:var(--gm-red-700)}',
            '.dxe-btn-on{border:1px solid var(--teal,var(--gm-primary));background:var(--teal,var(--gm-primary));color:var(--gm-white);border-radius:8px;padding:7px 14px;font:inherit;font-size:13px;font-weight:600;cursor:pointer}',
            '.dxe-btn-plain{border:1px solid var(--border,var(--gm-n-200));background:var(--gm-white);color:var(--text-secondary,var(--gm-n-700));border-radius:8px;padding:7px 14px;font:inherit;font-size:13px;font-weight:600;cursor:pointer}',
            '.dxe-status button:disabled{opacity:.6;cursor:wait}',
            '@media (max-width:900px){.dxe-layout{grid-template-columns:minmax(0,1fr)}.dxe-list{border-right:0;border-bottom:1px solid var(--border,var(--gm-n-200))}.dxe-items{max-height:320px}}',
            // Phones: one column of fields, and the medicine / test tables scroll inside the card instead of being cut off.
            '@media (max-width:600px){.dxe-editor{padding:16px 14px}.dxe-grid{grid-template-columns:minmax(0,1fr)}.dxe-meds{display:block;overflow-x:auto;-webkit-overflow-scrolling:touch}.dxe-addmed{flex-wrap:wrap}.dxe-addmed input,.dxe-addmed select{flex:1 1 100%}.dxe-status-btns{width:100%}.dxe-status-btns button{flex:1}}'
        ].join('');
        const st = document.createElement('style');
        st.textContent = css;
        document.head.appendChild(st);
    })();

    function renderList() {
        const q = search.value.trim().toLowerCase();
        const items = D.filter(function (d) {
            if (filter === 'unreviewed' && (d.reviewed || !d.active)) return false;
            if (filter === 'off' && d.active) return false;
            if (filter === 'all' && !d.active && !q) { /* still listed */ }
            return !q || (d.name + ' ' + (d.code || '') + ' ' + (d.terms || '')).toLowerCase().indexOf(q) !== -1;
        });
        listEl.innerHTML = items.map(function (d) {
            const badge = !d.active ? '<span class="dxe-badge off">Off</span>' : d.reviewed ? '<span class="dxe-badge ok">Reviewed</span>' : '<span class="dxe-badge no">Not reviewed</span>';
            return '<li data-id="' + d.id + '" class="' + (current && current.id === d.id ? 'on' : '') + '"><div><div class="n">' + esc(d.name) + '</div><div class="c">' +
                esc(d.code || 'no code') + ' · ' + d.meds.length + ' medicine' + (d.meds.length === 1 ? '' : 's') + '</div></div>' + badge + '</li>';
        }).join('') || '<li style="cursor:default;color:var(--gm-n-600)">No diagnoses match.</li>';
        document.getElementById('dxeUnrevCount').textContent = D.filter(function (d) { return d.active && !d.reviewed; }).length;
        const offCount = document.getElementById('dxeOffCount');
        if (offCount) offCount.textContent = D.filter(function (d) { return !d.active; }).length;
    }

    function open(d) {
        if (dirty && !confirm('You have unsaved changes. Discard them?')) return;
        current = JSON.parse(JSON.stringify(d || { id: 0, name: '', code: '', terms: '', note: '', active: true, meds: [], labs: [], updated: '', reviewed: '', used: 0 }));
        if (!current.labs) current.labs = [];
        dirty = false;
        confirmOff = false;
        renderEditor();
        renderList();
    }

    // The on/off bar. A new (unsaved) diagnosis is always shown to doctors,
    // so it has no button until it has been saved once.
    function statusBar(d) {
        if (!d.id) {
            return '<div class="dxe-status"><span class="dxe-status-text"><span class="dxe-dot"></span>New diagnoses are shown to doctors once saved.</span></div>';
        }
        if (confirmOff) {
            return '<div class="dxe-status off" role="alert"><span class="dxe-status-text"><span><strong>Switch off ' + esc(d.name) + '?</strong> Doctors won\'t be able to choose it in new consultations. Past consultations keep it, and you can switch it back on any time.</span></span>' +
                '<span class="dxe-status-btns"><button type="button" class="dxe-btn-plain" id="dxeOffCancel">Cancel</button><button type="button" class="dxe-btn-off solid" id="dxeOffConfirm">Switch off</button></span></div>';
        }
        if (d.active) {
            return '<div class="dxe-status"><span class="dxe-status-text"><span class="dxe-dot"></span><span><strong>Shown to doctors.</strong> It appears in the consultation page\'s diagnosis search.</span></span>' +
                '<span class="dxe-status-btns"><button type="button" class="dxe-btn-off" id="dxeOff">Switch off</button></span></div>';
        }
        return '<div class="dxe-status off"><span class="dxe-status-text"><span class="dxe-dot"></span><span><strong>Switched off.</strong> Hidden from new consultations; past consultations keep it.</span></span>' +
            '<span class="dxe-status-btns"><button type="button" class="dxe-btn-on" id="dxeOn">Switch back on</button></span></div>';
    }

    async function setActive(active, btn) {
        btn.disabled = true;
        const body = new FormData();
        body.append('action', 'set_active');
        body.append('csrf_token', cfg.csrf);
        body.append('diagnosis_id', String(current.id));
        body.append('active', active ? '1' : '0');
        try {
            const res = await fetch(cfg.actionsUrl, { method: 'POST', body: body });
            const data = await res.json();
            if (!data.ok) throw new Error(data.error || 'Could not change it. Please try again.');
            const i = D.findIndex(function (x) { return x.id === data.diagnosis.id; });
            if (i !== -1) D[i] = data.diagnosis;
            // Only the on/off flag changed - keep any unsaved edits on screen.
            current.active = data.diagnosis.active;
            confirmOff = false;
            renderEditor(active ? 'Switched back on. Doctors can choose it again.' : 'Switched off. Doctors can no longer choose it in new consultations.', true);
            renderList();
        } catch (err) {
            confirmOff = false;
            renderEditor(err.message, false);
        }
    }

    function renderEditor(msg, ok) {
        const d = current;
        editor.innerHTML =
            '<div class="dxe-grid">' +
            '<div><label for="dxeName">Diagnosis name</label><input type="text" id="dxeName" maxlength="150" placeholder="e.g. Acute bronchitis" value="' + esc(d.name) + '"></div>' +
            '<div><label for="dxeCode">ICD-10 code</label><input type="text" id="dxeCode" maxlength="10" placeholder="e.g. J20.9" value="' + esc(d.code || '') + '"></div>' +
            '<div class="full"><label for="dxeTerms">Search terms (English and Filipino, separated by commas)</label><input type="text" id="dxeTerms" maxlength="255" placeholder="e.g. ubo, plema, cough" value="' + esc(d.terms) + '"></div>' +
            '<div class="full"><label for="dxeNote">Guideline note shown to the doctor</label><textarea id="dxeNote" maxlength="300">' + esc(d.note) + '</textarea></div>' +
            statusBar(d) +
            '</div>' +
            '<div class="dxe-meta">' + (d.id ? (d.updated ? 'Last changed by ' + esc(d.updated) + '. ' : 'Not changed since it was added. ') +
                (d.reviewed ? '<strong style="color:var(--gm-green-700)">Reviewed by ' + esc(d.reviewed) + '.</strong>' : '<strong style="color:var(--gm-amber-700)">Not reviewed yet.</strong>') +
                (d.used ? ' Used in ' + d.used + ' consultation' + (d.used === 1 ? '' : 's') + '.' : '') : 'New diagnosis.') + '</div>' +
            '<h3 class="dxe-section">Medicines</h3>' +
            '<table class="dxe-meds"><thead><tr><th>Medicine</th><th>Role</th><th>For</th><th>Note for the doctor</th><th></th></tr></thead><tbody>' +
            d.meds.map(function (m, i) {
                return '<tr data-i="' + i + '"><td>' + esc(medName[m.id] || ('#' + m.id)) + '</td>' +
                    '<td><select aria-label="Role of this medicine" data-k="role">' + opts(ROLES, m.role) + '</select></td>' +
                    '<td><select aria-label="Who it is for" data-k="for">' + opts(FOR, m.for) + '</select></td>' +
                    '<td><input aria-label="Note for this medicine" type="text" data-k="note" maxlength="150" value="' + esc(m.note) + '" placeholder="e.g. Only if wheezing"></td>' +
                    '<td><button type="button" class="dxe-rm" aria-label="Remove">&times;</button></td></tr>';
            }).join('') + (d.meds.length ? '' : '<tr><td colspan="5" style="color:var(--gm-n-600);font-weight:400">No medicines yet - add one below.</td></tr>') +
            '</tbody></table>' +
            '<div class="dxe-addmed"><input aria-label="Medicine to add" type="text" id="dxeMedPick" list="dxeMedList" placeholder="Type a medicine name, then press Add..."><button type="button" class="btn btn-secondary" id="dxeMedAdd">+ Add</button></div>' +
            '<datalist id="dxeMedList">' + MEDS.map(function (m) { return '<option value="' + esc(m.name) + '">'; }).join('') + '</datalist>' +
            '<h3 class="dxe-section">Laboratory tests</h3>' +
            '<table class="dxe-meds dxe-labs"><thead><tr><th>Test</th><th>When / note for the doctor</th><th></th></tr></thead><tbody>' +
            d.labs.map(function (l, i) {
                return '<tr data-l="' + i + '"><td>' + esc(testName[l.id] || ('#' + l.id)) + '</td>' +
                    '<td><input aria-label="Note for this test" type="text" data-lk="note" maxlength="150" value="' + esc(l.note) + '" placeholder="e.g. If fever lasts more than 3 days"></td>' +
                    '<td><button type="button" class="dxe-rm dxe-rm-lab" aria-label="Remove">&times;</button></td></tr>';
            }).join('') + (d.labs.length ? '' : '<tr><td colspan="3" style="color:var(--gm-n-600);font-weight:400">No tests suggested.</td></tr>') +
            '</tbody></table>' +
            '<div class="dxe-addmed"><select aria-label="Laboratory test to add" id="dxeTestPick"><option value="">Choose a laboratory test...</option>' +
            TESTS.map(function (t) { return '<option value="' + t.id + '">' + esc(t.name) + '</option>'; }).join('') + '</select><button type="button" class="btn btn-secondary" id="dxeTestAdd">+ Add test</button></div>' +
            '<div class="dxe-actions"><button type="button" class="btn btn-secondary" id="dxeSave">Save</button><button type="button" class="btn btn-primary" id="dxeSaveReview">Save &amp; mark reviewed</button></div>' +
            (msg ? '<div class="dxe-msg ' + (ok ? 'ok' : 'err') + '">' + esc(msg) + '</div>' : '');
    }

    // Edits
    editor.addEventListener('input', function (e) {
        const t = e.target;
        if (!current) return;
        if (t.id === 'dxeMedPick') return;
        dirty = true;
        if (t.id === 'dxeName') current.name = t.value;
        else if (t.id === 'dxeCode') current.code = t.value;
        else if (t.id === 'dxeTerms') current.terms = t.value;
        else if (t.id === 'dxeNote') current.note = t.value;
        else if (t.dataset.k) current.meds[+t.closest('tr').dataset.i][t.dataset.k] = t.value;
        else if (t.dataset.lk) current.labs[+t.closest('tr').dataset.l].note = t.value;
    });
    editor.addEventListener('change', function (e) {
        const t = e.target;
        if (!current) return;
        if (t.dataset && t.dataset.k) { current.meds[+t.closest('tr').dataset.i][t.dataset.k] = t.value; dirty = true; }
    });
    editor.addEventListener('click', function (e) {
        if (!current) return;
        if (e.target.id === 'dxeOff') { confirmOff = true; renderEditor(); document.getElementById('dxeOffCancel').focus(); return; }
        if (e.target.id === 'dxeOffCancel') { confirmOff = false; renderEditor(); return; }
        if (e.target.id === 'dxeOffConfirm') { setActive(false, e.target); return; }
        if (e.target.id === 'dxeOn') { setActive(true, e.target); return; }
        const rmLab = e.target.closest('.dxe-rm-lab');
        if (rmLab) { current.labs.splice(+rmLab.closest('tr').dataset.l, 1); dirty = true; renderEditor(); return; }
        const rm = e.target.closest('.dxe-rm');
        if (rm) { current.meds.splice(+rm.closest('tr').dataset.i, 1); dirty = true; renderEditor(); return; }
        if (e.target.id === 'dxeTestAdd') {
            const id = +document.getElementById('dxeTestPick').value;
            if (!id) { renderEditor('Choose a laboratory test first.', false); return; }
            if (current.labs.some(function (x) { return x.id === id; })) { renderEditor(testName[id] + ' is already listed.', false); return; }
            current.labs.push({ id: id, note: '' });
            dirty = true;
            renderEditor();
            return;
        }
        if (e.target.id === 'dxeMedAdd') {
            const pick = document.getElementById('dxeMedPick').value.trim().toLowerCase();
            const m = MEDS.find(function (x) { return x.name.toLowerCase() === pick; });
            if (!m) { renderEditor('Pick a medicine from the list (start typing its name).', false); return; }
            if (current.meds.some(function (x) { return x.id === m.id; })) { renderEditor(m.name + ' is already listed.', false); return; }
            const child = /syrup|suspension|drops|sachet/i.test(m.name);
            current.meds.push({ id: m.id, role: 'first', for: child ? 'child' : 'adult', note: '' });
            dirty = true;
            renderEditor();
            return;
        }
        if (e.target.id === 'dxeSave' || e.target.id === 'dxeSaveReview') save(e.target.id === 'dxeSaveReview', e.target);
    });
    editor.addEventListener('keydown', function (e) {
        if (e.target.id === 'dxeMedPick' && e.key === 'Enter') { e.preventDefault(); document.getElementById('dxeMedAdd').click(); }
    });

    async function save(review, btn) {
        btn.disabled = true;
        const body = new FormData();
        body.append('action', 'save_diagnosis');
        body.append('csrf_token', cfg.csrf);
        body.append('payload', JSON.stringify(Object.assign({}, current, { review: review })));
        try {
            const res = await fetch(cfg.actionsUrl, { method: 'POST', body: body });
            const data = await res.json();
            if (!data.ok) throw new Error(data.error || 'Could not save.');
            const fresh = data.diagnosis;
            const i = D.findIndex(function (x) { return x.id === fresh.id; });
            if (i === -1) D.push(fresh); else D[i] = fresh;
            D.sort(function (a, b) { return a.name.localeCompare(b.name); });
            current = JSON.parse(JSON.stringify(fresh));
            dirty = false;
            renderEditor(review ? 'Saved and marked reviewed.' : 'Saved. (Mark it reviewed once a doctor has checked it.)', true);
            renderList();
        } catch (err) {
            btn.disabled = false;
            renderEditor(err.message, false);
        }
    }

    listEl.addEventListener('click', function (e) {
        const li = e.target.closest('li[data-id]');
        if (li) open(D.find(function (d) { return d.id === +li.dataset.id; }));
    });
    document.getElementById('dxeNew').addEventListener('click', function () { open(null); document.getElementById('dxeName').focus(); });
    search.addEventListener('input', renderList);
    document.querySelectorAll('.dxe-filter button').forEach(function (b) {
        b.addEventListener('click', function () {
            filter = b.dataset.f;
            document.querySelectorAll('.dxe-filter button').forEach(function (x) { x.classList.toggle('on', x === b); });
            renderList();
        });
    });
    window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });

    renderList();
    const startId = new URLSearchParams(location.search).get('id');
    // 2026-10-17: the page opens on the blank "new diagnosis" form, unless a
    // link asks for a particular one (?id=...). Picking one on the left
    // switches to it as before.
    const startDx = startId ? D.find(function (d) { return d.id === +startId; }) : null;
    open(startDx || null);
    if (!startDx && window.matchMedia('(min-width: 901px)').matches) {
        document.getElementById('dxeName').focus({ preventScroll: true });
    }
})();
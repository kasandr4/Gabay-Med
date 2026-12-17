/* assets/js/diagnosis-suggest.js
   GabayMed — Diagnosis + suggested medicines on the consultation page
   (2026-10-05, panel revision "suggesting medicine according to diagnosis";
   data from 049_diagnosis_suggestions.sql via doctor/consultation.php).

   1. Diagnosis field: search the list (name, ICD-10 code, English / Filipino
      terms - "ubo", "LBM"...), pick one or more (chips), or press Enter to
      use what was typed. Sent as diagnosis_ids[] / diagnosis_names[].
   2. Suggestions panel (Prescription section): per chosen diagnosis, the
      guideline note and the medicines usually given - first-line / if needed
      / alternative - with stock and Rx mark. "Add" puts the medicine in a
      prescription row; the doctor then picks the dose by hand. NOTHING is
      added without the doctor clicking.
      Child forms (syrups / drops) for patients under 12, adult forms
      otherwise; out-of-stock ones are dimmed.
   3. "Avoid" list per diagnosis (e.g. dengue: no NSAIDs / aspirin): shown in
      the panel, and a warning appears on any prescription row that uses one
      (never blocks - the doctor decides).
   4. Ghost text: the first empty medicine row shows "Suggested: ..." - Tab or
      Enter on it accepts.
   5. Suggested laboratory tests (2026-10-05, 050_lab_with_every_outcome.sql)
      at the top of the Laboratory Tests section - shown with EVERY outcome;
      Add / Add all put the test in a lab row.

   window.gabayDiagnoses = [{id, code, name, terms, note, meds:[{id, role,
   for, note}]}]; window.gabayPatientAge = years or null;
   window.medicineOptions = [{id, name, available, unit, rx}]. */
(function () {
    'use strict';

    const DX = window.gabayDiagnoses || [];
    const field = document.getElementById('dxField');
    const input = document.getElementById('dxInput');
    const chipsEl = document.getElementById('dxChips');
    const dropdown = document.getElementById('dxDropdown');
    const panel = document.getElementById('dxSuggest');
    const list = document.getElementById('medicinesList');
    const addBtn = document.getElementById('addMedicineBtn');
    // Suggested laboratory tests (2026-10-05) - in the Laboratory Tests
    // section, which shows with every outcome.
    const labPanel = document.getElementById('dxLabSuggest');
    const labList = document.getElementById('labTestsList');
    const addLabBtn = document.getElementById('addLabTestBtn');
    if (!field || !input) return;

    const isChild = typeof window.gabayPatientAge === 'number' && window.gabayPatientAge < 12;
    const ROLE = { first: 'First-line', if_needed: 'If needed', alternative: 'Alternative', avoid: 'Avoid' };
    const chosen = []; // {id|null, name, code}
    let active = -1;
    let options = [];

    function med(id) {
        return (window.medicineOptions || []).find(function (m) { return String(m.id) === String(id); }) || null;
    }
    function esc(s) {
        return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
    function forPatient(m) {
        return m.for === 'all' || (isChild ? m.for === 'child' : m.for === 'adult');
    }

    // ---- Styles -----------------------------------------------------------
    (function injectStyles() {
        if (document.getElementById('dx-suggest-styles')) return;
        const css = [
            '.dx-field{position:relative;display:flex;flex-wrap:wrap;gap:6px;align-items:center;min-height:44px;padding:6px 8px;border:1px solid var(--border,var(--gm-n-200));border-radius:10px;background:var(--gm-white)}',
            '.dx-field:focus-within{border-color:var(--teal,var(--gm-primary));box-shadow:0 0 0 3px rgb(var(--gm-primary-rgb) / .12)}',
            '.dx-chips{display:contents}',
            '.dx-chip{display:inline-flex;align-items:center;gap:6px;background:var(--gm-primary-50);border:1px solid var(--gm-primary-200);color:var(--gm-primary-800);border-radius:999px;padding:3px 6px 3px 10px;font-size:13px;font-weight:600}',
            '.dx-chip code{font-size:12px;background:var(--gm-white);border-radius:6px;padding:1px 5px;color:var(--gm-n-700);font-weight:500}',
            '.dx-chip.free{background:var(--gm-n-75);border-color:var(--gm-n-200);color:var(--gm-n-800)}',
            '.dx-chip button{border:0;background:none;cursor:pointer;color:var(--gm-n-700);font-size:15px;line-height:1;padding:0 4px}',
            '.dx-input{flex:1;min-width:200px;border:0;outline:0;font:inherit;font-size:14px;padding:6px 4px;background:transparent}',
            '.dx-dropdown{position:absolute;left:0;right:0;top:calc(100% + 6px);background:var(--gm-white);border:1px solid var(--border,var(--gm-n-200));border-radius:10px;box-shadow:0 12px 28px rgb(var(--gm-deep-rgb) / .1);z-index:30;max-height:320px;overflow:auto}',
            '.dx-opt{display:flex;justify-content:space-between;gap:12px;padding:9px 12px;font-size:13.5px;cursor:pointer}',
            '.dx-opt small{color:var(--text-muted,var(--gm-n-600));white-space:nowrap}',
            '.dx-opt.on,.dx-opt:hover{background:var(--gm-n-50)}',
            '.dx-opt.free{border-top:1px solid var(--gm-n-75);color:var(--gm-n-800)}',
            '.dx-suggest{margin:0 0 14px}',
            '.dx-box{border:1px solid var(--gm-n-300);background:var(--gm-n-50);border-radius:12px;padding:14px 16px}',
            '.dx-box + .dx-box{margin-top:10px}',
            '.dx-head{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:8px}',
            '.dx-head h3{margin:0;font-size:14px}',
            '.dx-note{font-size:12.5px;color:var(--gm-green-900);background:var(--gm-green-50);border:1px solid var(--gm-green-200);border-radius:8px;padding:7px 10px;margin-bottom:8px;font-weight:500}',
            '.dx-avoid{font-size:12.5px;color:var(--gm-amber-700);background:var(--gm-amber-50);border:1px solid var(--gm-amber-200);border-radius:8px;padding:7px 10px;margin-top:8px;font-weight:500}',
            '.dx-table{width:100%;border-collapse:collapse;font-size:13px}',
            '.dx-table td{padding:7px 6px;border-top:1px solid var(--gm-sage-50);vertical-align:middle}',
            '.dx-table td:last-child{text-align:right;white-space:nowrap}',
            '.dx-table small{display:block;color:var(--gm-n-600);font-size:12px;margin-top:2px;font-weight:500}',
            '.dx-role{font-size:12px;font-weight:700;border-radius:999px;padding:2px 8px;white-space:nowrap}',
            '.dx-role.first{background:var(--gm-green-50);color:var(--gm-green-700)}.dx-role.if_needed{background:var(--gm-blue-50);color:var(--gm-purple-700)}.dx-role.alternative{background:var(--gm-n-75);color:var(--gm-n-700)}',
            '.dx-rx{font-weight:800;color:var(--gm-red-700);margin-right:4px}',
            '.dx-stock{font-size:12px;color:var(--gm-green-700);white-space:nowrap;font-weight:500}.dx-stock.out{color:var(--gm-red-700)}',
            '.dx-table tr.dim td:not(:last-child){opacity:.55}',
            '.dx-add,.dx-addall{height:30px;padding:0 12px;border-radius:8px;border:1px solid var(--border,var(--gm-n-200));background:var(--gm-white);font:inherit;font-size:12.5px;font-weight:600;cursor:pointer}',
            '.dx-addall{background:var(--teal,var(--gm-primary));border-color:var(--teal,var(--gm-primary));color:var(--gm-white)}',
            '.dx-added{color:var(--gm-green-700);font-weight:700;font-size:12.5px}',
            '.dx-row-avoid{grid-column:1/-1;font-size:12.5px;color:var(--gm-amber-700);background:var(--gm-amber-50);border:1px solid var(--gm-amber-200);border-radius:8px;padding:6px 10px;font-weight:500}',
            'select.dx-ghost{color:var(--gm-n-600)}'
        ].join('');
        const st = document.createElement('style');
        st.id = 'dx-suggest-styles';
        st.textContent = css;
        document.head.appendChild(st);
    })();

    // ---- Diagnosis search -------------------------------------------------
    function search(q) {
        const words = q.toLowerCase().split(/\s+/).filter(Boolean);
        if (!words.length) return [];
        const taken = chosen.map(function (c) { return c.id; });
        return DX.filter(function (d) {
            if (taken.indexOf(d.id) !== -1) return false;
            const hay = (d.name + ' ' + (d.code || '') + ' ' + (d.terms || '')).toLowerCase();
            return words.every(function (w) { return hay.indexOf(w) !== -1; });
        }).sort(function (a, b) {
            const q0 = words[0];
            return (a.name.toLowerCase().indexOf(q0) === 0 ? 0 : 1) - (b.name.toLowerCase().indexOf(q0) === 0 ? 0 : 1);
        }).slice(0, 8);
    }

    function renderDropdown() {
        const q = input.value.trim();
        if (!q) { dropdown.hidden = true; return; }
        options = search(q).map(function (d) { return { dx: d }; });
        options.push({ free: q });
        active = 0;
        dropdown.innerHTML = options.map(function (o, i) {
            return o.dx
                ? '<div class="dx-opt" role="option" data-i="' + i + '"><span>' + esc(o.dx.name) + '</span><small>' + esc(o.dx.code || '') + '</small></div>'
                : '<div class="dx-opt free" role="option" data-i="' + i + '"><span>Use &ldquo;' + esc(o.free) + '&rdquo; as typed</span><small>not in list</small></div>';
        }).join('');
        dropdown.hidden = false;
        highlight();
    }
    function highlight() {
        Array.prototype.forEach.call(dropdown.children, function (el, i) { el.classList.toggle('on', i === active); });
    }
    function choose(o) {
        if (!o) return;
        if (o.dx) chosen.push({ id: o.dx.id, name: o.dx.name, code: o.dx.code });
        else if (o.free && !chosen.some(function (c) { return !c.id && c.name.toLowerCase() === o.free.toLowerCase(); })) chosen.push({ id: null, name: o.free.slice(0, 150), code: null });
        input.value = '';
        dropdown.hidden = true;
        renderChips();
        refresh();
    }

    input.addEventListener('input', renderDropdown);
    input.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowDown' && !dropdown.hidden) { e.preventDefault(); active = Math.min(active + 1, options.length - 1); highlight(); }
        else if (e.key === 'ArrowUp' && !dropdown.hidden) { e.preventDefault(); active = Math.max(active - 1, 0); highlight(); }
        else if (e.key === 'Enter') { e.preventDefault(); if (!dropdown.hidden) choose(options[active]); }
        else if (e.key === 'Escape') { dropdown.hidden = true; }
        else if (e.key === 'Backspace' && input.value === '' && chosen.length) { chosen.pop(); renderChips(); refresh(); }
    });
    dropdown.addEventListener('mousedown', function (e) {
        const el = e.target.closest('.dx-opt');
        if (el) { e.preventDefault(); choose(options[+el.dataset.i]); }
    });
    input.addEventListener('blur', function () { setTimeout(function () { dropdown.hidden = true; }, 120); });
    field.addEventListener('click', function (e) { if (e.target === field) input.focus(); });

    function renderChips() {
        chipsEl.innerHTML = chosen.map(function (c, i) {
            return '<span class="dx-chip' + (c.id ? '' : ' free') + '">' + esc(c.name) + (c.code ? ' <code>' + esc(c.code) + '</code>' : '') +
                '<button type="button" data-i="' + i + '" aria-label="Remove ' + esc(c.name) + '">&times;</button>' +
                '<input type="hidden" name="diagnosis_ids[]" value="' + (c.id || '') + '">' +
                '<input type="hidden" name="diagnosis_names[]" value="' + esc(c.name) + '"></span>';
        }).join('');
    }
    chipsEl.addEventListener('click', function (e) {
        const b = e.target.closest('button[data-i]');
        if (b) { chosen.splice(+b.dataset.i, 1); renderChips(); refresh(); input.focus(); }
    });

    // ---- Prescription rows ------------------------------------------------
    function rows() {
        return list ? Array.prototype.slice.call(list.querySelectorAll('.medicine-row')) : [];
    }
    function rowSelect(r) { return r.querySelector('select[name="medicine_id[]"]'); }
    function usedIds() { return rows().map(function (r) { return rowSelect(r) ? rowSelect(r).value : ''; }).filter(Boolean); }

    function addMedicine(id) {
        let row = rows().find(function (r) { return rowSelect(r) && rowSelect(r).value === ''; });
        if (!row && addBtn) { addBtn.click(); const all = rows(); row = all[all.length - 1]; }
        const sel = row && rowSelect(row);
        if (!sel) return;
        sel.value = String(id);
        sel.classList.remove('dx-ghost');
        sel.dispatchEvent(new Event('change', { bubbles: true }));
        refresh();
    }

    // ---- Suggestions panel ------------------------------------------------
    function chosenWithData() {
        return chosen.map(function (c) { return c.id ? DX.find(function (d) { return d.id === c.id; }) : null; }).filter(Boolean);
    }

    function refresh() {
        const dxs = chosenWithData();
        const used = usedIds();
        if (panel) {
            panel.hidden = dxs.length === 0;
            panel.innerHTML = dxs.map(function (d) {
                const meds = d.meds.filter(forPatient);
                const give = meds.filter(function (m) { return m.role !== 'avoid'; });
                const avoid = meds.filter(function (m) { return m.role === 'avoid'; });
                const firsts = give.filter(function (m) { return m.role === 'first' && used.indexOf(String(m.id)) === -1 && (med(m.id) || {}).available !== false; });
                let html = '<div class="dx-box"><div class="dx-head"><h3>Suggested for ' + esc(d.name) + (d.code ? ' (' + esc(d.code) + ')' : '') + '</h3>' +
                    (firsts.length ? '<button type="button" class="dx-addall" data-dx="' + d.id + '">+ Add all first-line</button>' : '') + '</div>';
                if (d.note) html += '<div class="dx-note">&#9432; ' + esc(d.note) + '</div>';
                if (give.length) {
                    html += '<table class="dx-table">' + give.map(function (m) {
                        const o = med(m.id);
                        if (!o) return '';
                        const added = used.indexOf(String(m.id)) !== -1;
                        const out = o.available === false;
                        return '<tr class="' + (out ? 'dim' : '') + '"><td><span class="dx-role ' + m.role + '">' + ROLE[m.role] + '</span></td>' +
                            '<td>' + (o.rx ? '<span class="dx-rx" title="Prescription medicine">&#8478;</span>' : '') + esc(o.name) +
                            (m.note ? '<small>' + esc(m.note) + '</small>' : '') + '</td>' +
                            '<td><span class="dx-stock' + (out ? ' out' : '') + '">' + (out ? 'Out of stock' : 'In stock') + '</span></td>' +
                            '<td>' + (added ? '<span class="dx-added">&#10003; Added</span>' : '<button type="button" class="dx-add" data-id="' + m.id + '">' + (out ? 'Add anyway' : '+ Add') + '</button>') + '</td></tr>';
                    }).join('') + '</table>';
                } else {
                    html += '<div class="dx-note" style="background:var(--gm-n-75);border-color:var(--gm-n-200);color:var(--gm-n-800)">No medicines listed for this diagnosis' + (isChild ? ' for children' : '') + '.</div>';
                }
                if (avoid.length) {
                    html += '<div class="dx-avoid">&#9888; Avoid: ' + avoid.map(function (m) { const o = med(m.id); return o ? esc(o.name) + (m.note ? ' (' + esc(m.note) + ')' : '') : ''; }).filter(Boolean).join(', ') + '</div>';
                }
                return html + '</div>';
            }).join('');
        }
        markAvoidRows(dxs);
        ghost(dxs);
        renderLabSuggestions(dxs);
    }

    // ---- Suggested laboratory tests ----------------------------------------
    function labRows() {
        return labList ? Array.prototype.slice.call(labList.querySelectorAll('select[name="labTestName[]"]')) : [];
    }
    function usedTests() { return labRows().map(function (s) { return s.value; }).filter(Boolean); }
    function addLabTest(name) {
        let sel = labRows().find(function (s) { return s.value === ''; });
        if (!sel && addLabBtn) { addLabBtn.click(); const all = labRows(); sel = all[all.length - 1]; }
        if (!sel) return;
        const opt = Array.prototype.find.call(sel.options, function (o) { return o.value === name; });
        if (!opt) return; // test switched off since the page loaded
        sel.value = name;
        sel.dispatchEvent(new Event('change', { bubbles: true }));
        renderLabSuggestions(chosenWithData());
    }
    function renderLabSuggestions(dxs) {
        if (!labPanel) return;
        const used = usedTests();
        const withLabs = dxs.filter(function (d) { return d.labs && d.labs.length; });
        labPanel.hidden = withLabs.length === 0;
        labPanel.innerHTML = withLabs.map(function (d) {
            const open = d.labs.filter(function (t) { return used.indexOf(t.test) === -1; });
            return '<div class="dx-box"><div class="dx-head"><h3>Tests suggested for ' + esc(d.name) + '</h3>' +
                (open.length > 1 ? '<button type="button" class="dx-addall" data-labs="' + d.id + '">+ Add all</button>' : '') + '</div>' +
                '<table class="dx-table">' + d.labs.map(function (t) {
                    const added = used.indexOf(t.test) !== -1;
                    return '<tr><td>' + esc(t.test) + (t.note ? '<small>' + esc(t.note) + '</small>' : '') + '</td>' +
                        '<td>' + (added ? '<span class="dx-added">&#10003; Added</span>' : '<button type="button" class="dx-add" data-test="' + esc(t.test) + '">+ Add</button>') + '</td></tr>';
                }).join('') + '</table></div>';
        }).join('');
    }
    if (labPanel) {
        labPanel.addEventListener('click', function (e) {
            const b = e.target.closest('.dx-add');
            if (b) { addLabTest(b.dataset.test); return; }
            const all = e.target.closest('.dx-addall');
            if (all) {
                const d = DX.find(function (x) { return x.id === +all.dataset.labs; });
                const used = usedTests();
                d.labs.filter(function (t) { return used.indexOf(t.test) === -1; }).forEach(function (t) { addLabTest(t.test); });
            }
        });
    }
    if (labList) {
        labList.addEventListener('change', function () { renderLabSuggestions(chosenWithData()); });
        new MutationObserver(function () { renderLabSuggestions(chosenWithData()); }).observe(labList, { childList: true });
    }

    if (panel) {
        panel.addEventListener('click', function (e) {
            const b = e.target.closest('.dx-add');
            if (b) { addMedicine(b.dataset.id); return; }
            const all = e.target.closest('.dx-addall');
            if (all) {
                const d = DX.find(function (x) { return x.id === +all.dataset.dx; });
                const used = usedIds();
                d.meds.filter(forPatient).filter(function (m) {
                    return m.role === 'first' && used.indexOf(String(m.id)) === -1 && (med(m.id) || {}).available !== false;
                }).forEach(function (m) { addMedicine(m.id); });
            }
        });
    }

    // Rows using an "avoid" medicine get a warning (never blocks).
    function markAvoidRows(dxs) {
        rows().forEach(function (r) {
            const sel = rowSelect(r);
            let warn = r.querySelector('.dx-row-avoid');
            const hits = [];
            if (sel && sel.value) {
                dxs.forEach(function (d) {
                    d.meds.forEach(function (m) {
                        if (m.role === 'avoid' && String(m.id) === sel.value) hits.push(d.name + (m.note ? ' - ' + m.note : ''));
                    });
                });
            }
            if (hits.length) {
                if (!warn) {
                    warn = document.createElement('div');
                    warn.className = 'dx-row-avoid';
                    r.insertBefore(warn, r.querySelector('.dz') || null);
                }
                warn.textContent = '\u26A0 Listed to AVOID for ' + hits.join('; ') + '. Please double-check.';
            } else if (warn) {
                warn.remove();
            }
        });
    }

    // Ghost text in the first empty row: "Suggested: ..." - Tab / Enter accepts.
    function ghost(dxs) {
        const used = usedIds();
        let next = null;
        dxs.some(function (d) {
            next = d.meds.filter(forPatient).find(function (m) {
                return m.role === 'first' && used.indexOf(String(m.id)) === -1 && (med(m.id) || {}).available !== false;
            }) || null;
            return !!next;
        });
        rows().forEach(function (r, i) {
            const sel = rowSelect(r);
            if (!sel) return;
            const first = sel.options[0];
            if (first && first.dataset.original === undefined) first.dataset.original = first.textContent;
            const empty = rows().findIndex(function (x) { return rowSelect(x) && rowSelect(x).value === ''; });
            if (next && sel.value === '' && i === empty) {
                first.textContent = 'Suggested: ' + med(next.id).name + '  (Tab or Enter to use)';
                sel.dataset.suggest = next.id;
                sel.classList.add('dx-ghost');
            } else {
                if (first && first.dataset.original !== undefined) first.textContent = first.dataset.original;
                delete sel.dataset.suggest;
                sel.classList.remove('dx-ghost');
            }
        });
    }
    if (list) {
        list.addEventListener('keydown', function (e) {
            const sel = e.target;
            if (!sel.matches || !sel.matches('select[name="medicine_id[]"]') || sel.value !== '' || !sel.dataset.suggest) return;
            if (e.key === 'Tab' || e.key === 'Enter') {
                if (e.key === 'Enter') e.preventDefault();
                sel.value = sel.dataset.suggest;
                sel.classList.remove('dx-ghost');
                sel.dispatchEvent(new Event('change', { bubbles: true }));
            }
        });
        list.addEventListener('change', function () { refresh(); });
        new MutationObserver(function () { refresh(); }).observe(list, { childList: true });
    }

    refresh();
})();
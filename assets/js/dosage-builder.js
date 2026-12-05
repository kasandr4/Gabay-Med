/* assets/js/dosage-builder.js
   GabayMed — dosage dropdowns for prescriptions (2026-10-01, panel revision:
   "dropdown for day and night use, how many days in a week, every 3 days or
   daily").

   Upgrades a medicine row (doctor/consultation.php via consultation.js, and
   discharge medicines in doctor/confinement-record.php via
   confinement-record.js) that has select[name="medicine_id[]"],
   input[name="quantity[]"] and input[name="instructions[]"]:

     Dose [1] tablet(s)  |  How often [3 times a day]  |  With food [After meals]
     When  [x] Morning [x] Noon [x] Evening [ ] Bedtime
     Days  [Daily | Every other day | Every 3 days | __ days a week]  For [7] days
     Notes [free text]

   The choices are turned into ONE instruction line - e.g. "1 tablet 3 times
   a day (morning, noon, evening), after meals, daily for 7 days" - written
   into the row's instructions[] field (now hidden, shown as a live preview),
   so the server, the pharmacy, the patient's pages and the reseta keep
   working exactly as before. The quantity is suggested (dose x times a day x
   days; liquids in bottles from the bottle size in the medicine's name;
   creams 1) until the doctor types their own.

   The medicine's form (tablet, syrup, cream, inhaler...) is read from its
   name, then its unit (window.medicineOptions[].unit).

   RECOMMENDED DOSE (2026-10-04, 048_medicine_dosing.sql): a medicine with a
   recommendation (window.medicineOptions[].dosing) pre-fills the dropdowns
   with its usual adult dose when it is picked - unless the doctor already
   adjusted this row's dose, in which case a "Use recommended dose" button
   is offered instead of overwriting. The usual dose (and a children's
   weight/age hint for pediatric liquids) is shown under the row, and an
   amber warning appears when the chosen dose goes over the usual daily
   maximum. Nothing is enforced: the doctor decides. */
(function () {
    'use strict';

    const FREQ = [
        { key: '1x', label: 'Once a day', text: 'once a day', perDay: 1, when: ['morning'] },
        { key: '2x', label: 'Twice a day', text: 'twice a day', perDay: 2, when: ['morning', 'evening'] },
        { key: '3x', label: '3 times a day', text: '3 times a day', perDay: 3, when: ['morning', 'noon', 'evening'] },
        { key: '4x', label: '4 times a day', text: '4 times a day', perDay: 4, when: ['morning', 'noon', 'evening', 'bedtime'] },
        { key: 'hs', label: 'At bedtime only', text: 'at bedtime', perDay: 1, when: ['bedtime'], fixed: true },
        { key: 'q4', label: 'Every 4 hours', text: 'every 4 hours', perDay: 6, hourly: true },
        { key: 'q6', label: 'Every 6 hours', text: 'every 6 hours', perDay: 4, hourly: true },
        { key: 'q8', label: 'Every 8 hours', text: 'every 8 hours', perDay: 3, hourly: true },
        { key: 'q12', label: 'Every 12 hours', text: 'every 12 hours', perDay: 2, hourly: true },
        { key: 'prn', label: 'As needed', text: 'as needed', perDay: 0, hourly: true },
        { key: 'once', label: 'Single dose (once only)', text: 'once only', perDay: 1, single: true, hourly: true }
    ];
    const WHEN = [['morning', 'Morning'], ['noon', 'Noon'], ['evening', 'Evening'], ['bedtime', 'Bedtime']];
    const FOOD = [['', '—'], ['before meals', 'Before meals'], ['after meals', 'After meals'], ['with meals', 'With meals'], ['on an empty stomach', 'Empty stomach']];

    function injectStyles() {
        if (document.getElementById('dosage-builder-styles')) return;
        const css = [
            '.medicine-row[data-dosage="1"]{grid-template-columns:minmax(0,1fr) 130px minmax(0,1fr) 40px}',
            '.medicine-row[data-dosage="1"] select{min-width:0;max-width:100%}',
            '.medicine-row>.dz{grid-column:1/-1;display:grid !important;flex-direction:initial;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px 12px;padding:12px;margin-top:2px;border-top:1px dashed var(--border,#dce6e6)}',
            '.dz label{display:block;font-size:12px;font-weight:600;color:var(--text-secondary,#55666b);margin-bottom:4px}',
            '.dz select,.dz input[type=number],.dz input[type=text]{width:100%;box-sizing:border-box;height:36px;padding:0 8px;border:1px solid var(--border,#dce6e6);border-radius:8px;font:inherit;font-size:13.5px;background:#fff}',
            '.dz .dz-dose{display:flex;gap:6px;align-items:center}.dz .dz-dose input{max-width:80px}.dz .dz-unit{font-size:13px;color:var(--text-secondary,#55666b);white-space:nowrap}',
            '.dz .dz-wide{grid-column:span 2}.dz .dz-full{grid-column:1/-1}',
            '.dz .dz-chips{display:flex;flex-wrap:wrap;gap:6px}',
            '.dz .dz-chips label{display:inline-flex;align-items:center;gap:5px;margin:0;padding:6px 10px;border:1px solid var(--border,#dce6e6);border-radius:999px;font-size:12.5px;font-weight:600;cursor:pointer;background:#fff;color:var(--text-primary,#1f2d2d)}',
            '.dz .dz-chips input{margin:0;accent-color:var(--teal,#14b8a6)}',
            '.dz .dz-chips label:has(input:checked){background:#E8F6F3;border-color:var(--teal,#14b8a6)}',
            '.dz .dz-chips.is-off{opacity:.45;pointer-events:none}',
            '.dz .dz-days{display:flex;gap:6px}',
            '.dz .dz-days select:last-child{max-width:110px}',
            '.dz-preview{min-height:36px;padding:8px 10px;border:1px solid var(--border,#dce6e6);border-radius:8px;background:#F6FBFA;font-size:13px;line-height:1.35;color:var(--text-primary,#1f2d2d)}',
            '.dz-preview.is-empty{color:var(--text-muted,#8a9a9a);font-style:italic}',
            '.dz-qty-hint{display:block;font-size:11px;color:var(--text-muted,#8a9a9a);margin-top:3px}',
            '.dz-rec{grid-column:1/-1;display:flex;flex-wrap:wrap;align-items:flex-start;gap:6px 12px;padding:9px 12px;border-radius:8px;background:#EEF7FB;border:1px solid #CFE5EE;font-size:12.5px;line-height:1.45;color:#174a5c}',
            '.dz-rec[hidden]{display:none}',
            '.dz-rec .dz-rec-text{flex:1 1 320px}',
            '.dz-rec button{flex:none;height:30px;padding:0 12px;border-radius:8px;border:1px solid #0B8FAC;background:#fff;color:#097a93;font:inherit;font-size:12.5px;font-weight:700;cursor:pointer}',
            '.dz-warn{grid-column:1/-1;padding:8px 12px;border-radius:8px;background:#FFF8E6;border:1px solid #F5DFA0;color:#7a5600;font-size:12.5px;font-weight:600}',
            '.dz-warn[hidden]{display:none}',
            '@media (max-width:760px){.medicine-row>.dz{grid-template-columns:1fr 1fr}.dz .dz-wide{grid-column:1/-1}}'
        ].join('');
        const style = document.createElement('style');
        style.id = 'dosage-builder-styles';
        style.textContent = css;
        document.head.appendChild(style);
    }

    function medicineFor(id) {
        return (window.medicineOptions || []).find(function (m) { return String(m.id) === String(id); }) || null;
    }

    /** What kind of medicine this is, from its name first, then its unit. */
    function kindOf(med) {
        if (!med) return { kind: 'count', one: 'unit', many: 'units' };
        const n = (med.name + ' ' + (med.unit || '')).toLowerCase();
        if (/\b(cream|ointment|gel)\b/.test(n) && !/oral gel/.test(n)) return { kind: 'topical' };
        if (/\b(mdi|inhaler|actuation|puff)/.test(n)) return { kind: 'count', one: 'puff', many: 'puffs' };
        if (/eye drops|ear drops|nasal drops/.test(n)) return { kind: 'count', one: 'drop', many: 'drops' };
        if (/sachet/.test(n)) return { kind: 'count', one: 'sachet', many: 'sachets' }; // before liquids: "Powder for oral solution) Sachet"
        if (/syrup|suspension|oral drops|oral solution|elixir|powder for (oral )?susp|granules for susp|oral gel|\bml\b.*\(?drops\)?/.test(n)) return { kind: 'liquid' };
        if (/suppositor/.test(n)) return { kind: 'count', one: 'suppository', many: 'suppositories' };
        if (/capsule/.test(n)) return { kind: 'count', one: 'capsule', many: 'capsules' };
        if (/tablet|\btab\b|carpule/.test(n)) return { kind: 'count', one: 'tablet', many: 'tablets' };
        if (/nebule|solution for inhalation/.test(n)) return { kind: 'count', one: 'nebule', many: 'nebules' };
        if (/ampul/.test(n)) return { kind: 'count', one: 'ampule', many: 'ampules' };
        if (/vial/.test(n)) return { kind: 'count', one: 'vial', many: 'vials' };
        if (/syrup|bottle/.test((med.unit || '').toLowerCase())) return { kind: 'liquid' };
        return { kind: 'count', one: 'piece', many: 'pieces' };
    }

    /** Bottle size in mL from the name ("Ambroxol 30mg/5ml, 60ml (Syrup)" -> 60). */
    function bottleMl(med) {
        if (!med) return 0;
        let best = 0;
        String(med.name).replace(/(\d+(?:\.\d+)?)\s*ml\b/gi, function (_, v) {
            const n = parseFloat(v);
            if (n >= 10 && n > best) best = n;
            return _;
        });
        return best;
    }

    function fmt(n) {
        return Number.isInteger(n) ? String(n) : String(Math.round(n * 100) / 100);
    }

    function el(html) {
        const t = document.createElement('template');
        t.innerHTML = html.trim();
        return t.content.firstChild;
    }

    function enhance(row) {
        if (!row || row.dataset.dosage === '1') return;
        const select = row.querySelector('select[name="medicine_id[]"]');
        const qty = row.querySelector('input[name="quantity[]"]');
        const instr = row.querySelector('input[name="instructions[]"]');
        if (!select || !qty || !instr) return;
        row.dataset.dosage = '1';
        injectStyles();

        // The typed instructions box becomes a hidden field + live preview.
        instr.type = 'hidden';
        const preview = el('<div class="dz-preview is-empty" aria-live="polite">Choose the dose and how often below.</div>');
        instr.insertAdjacentElement('afterend', preview);
        const instrLabel = instr.parentElement.querySelector('label');
        if (instrLabel) instrLabel.textContent = 'Instructions (sig)';
        qty.inputMode = 'numeric';
        qty.placeholder = 'auto';
        // Whole pieces / bottles only, up to 9999 (2026-10-17) - the server
        // checks the same (consultation-process.php, confinement-discharge-process.php).
        qty.maxLength = 4;
        qty.setAttribute('pattern', '[0-9]{1,4}');
        qty.title = 'Whole number from 1 to 9999';
        const qtyHint = el('<span class="dz-qty-hint"></span>');
        qty.insertAdjacentElement('afterend', qtyHint);

        const id = 'dz' + Math.random().toString(36).slice(2, 8);
        const box = el(
            '<div class="dz">' +
            '<div><label for="' + id + 'd">Dose</label><div class="dz-dose"><input type="number" id="' + id + 'd" class="dz-dose-n" min="0.25" max="1000" step="0.25" value="1" required aria-label="Dose"><span class="dz-unit">tablet</span></div></div>' +
            '<div><label for="' + id + 'f">How often</label><select id="' + id + 'f" class="dz-freq" required>' +
            '<option value="">Choose...</option>' + FREQ.map(function (f) { return '<option value="' + f.key + '">' + f.label + '</option>'; }).join('') +
            '</select></div>' +
            '<div><label for="' + id + 'm">With food</label><select id="' + id + 'm" class="dz-food">' +
            FOOD.map(function (f) { return '<option value="' + f[0] + '">' + f[1] + '</option>'; }).join('') + '</select></div>' +
            '<div><label for="' + id + 'n">For how many days</label><input type="number" id="' + id + 'n" class="dz-dur" min="1" max="365" step="1" placeholder="e.g. 7"></div>' +
            '<div class="dz-wide"><label>When (day and night use)</label><div class="dz-chips">' +
            WHEN.map(function (w) { return '<label><input type="checkbox" value="' + w[0] + '">' + w[1] + '</label>'; }).join('') + '</div></div>' +
            '<div class="dz-wide"><label for="' + id + 's">Which days</label><div class="dz-days"><select id="' + id + 's" class="dz-sched">' +
            '<option value="daily">Daily</option><option value="eod">Every other day</option><option value="q3d">Every 3 days</option><option value="week">Some days a week</option></select>' +
            '<select class="dz-week" hidden aria-label="Days a week">' + [1, 2, 3, 4, 5, 6].map(function (n) { return '<option value="' + n + '">' + n + ' day' + (n > 1 ? 's' : '') + ' a week</option>'; }).join('') + '</select></div></div>' +
            '<div class="dz-full"><label for="' + id + 'x">Notes <span style="font-weight:400">(optional)</span></label><input type="text" id="' + id + 'x" class="dz-notes" maxlength="100" placeholder="e.g. Shake well. Finish the whole course."></div>' +
            '<div class="dz-warn" role="alert" hidden></div>' +
            '<div class="dz-rec" hidden><div class="dz-rec-text"></div><button type="button" class="dz-rec-use" hidden>Use recommended dose</button></div>' +
            '</div>'
        );
        row.appendChild(box);

        const dose = box.querySelector('.dz-dose-n');
        const unitEl = box.querySelector('.dz-unit');
        const freq = box.querySelector('.dz-freq');
        const food = box.querySelector('.dz-food');
        const dur = box.querySelector('.dz-dur');
        const chipsWrap = box.querySelector('.dz-chips');
        const chips = Array.prototype.slice.call(chipsWrap.querySelectorAll('input'));
        const sched = box.querySelector('.dz-sched');
        const week = box.querySelector('.dz-week');
        const notes = box.querySelector('.dz-notes');
        const recBox = box.querySelector('.dz-rec');
        const recText = box.querySelector('.dz-rec-text');
        const recUse = box.querySelector('.dz-rec-use');
        const warn = box.querySelector('.dz-warn');
        let chipsTouched = false;
        let qtyTyped = false;
        // Has the doctor adjusted the dose fields themselves since the last
        // recommendation was applied? Then a new medicine doesn't overwrite.
        let doseEdited = false;
        [dose, freq, food, dur, sched, week].forEach(function (x) {
            x.addEventListener('change', function (e) { if (e.isTrusted) doseEdited = true; });
            x.addEventListener('input', function (e) { if (e.isTrusted) doseEdited = true; });
        });
        chips.forEach(function (c) { c.addEventListener('change', function (e) { if (e.isTrusted) doseEdited = true; }); });

        function applyRecommendation(rec) {
            if (!rec || rec.dose === null || !rec.freq) return false;
            dose.value = rec.dose;
            freq.value = rec.freq;
            food.value = rec.food || '';
            dur.value = rec.days ? rec.days : '';
            sched.value = 'daily';
            week.hidden = true;
            const f = FREQ.find(function (x) { return x.key === rec.freq; });
            chipsTouched = false;
            chips.forEach(function (c) { c.checked = !!(f && f.when && f.when.indexOf(c.value) !== -1); });
            doseEdited = false;
            return true;
        }
        recUse.addEventListener('click', function () {
            const med = medicineFor(select.value);
            if (med && applyRecommendation(med.dosing)) update();
        });

        qty.addEventListener('input', function () {
            const digits = qty.value.replace(/\D/g, '').slice(0, 4);
            if (digits !== qty.value) qty.value = digits;
            // Typed by the doctor = theirs (cleared = back to the suggestion).
            qtyTyped = qty.value.trim() !== '';
            update();
        });
        chips.forEach(function (c) { c.addEventListener('change', function () { chipsTouched = true; update(); }); });
        freq.addEventListener('change', function () {
            const f = FREQ.find(function (x) { return x.key === freq.value; });
            if (f && !chipsTouched) chips.forEach(function (c) { c.checked = !!(f.when && f.when.indexOf(c.value) !== -1); });
            update();
        });
        [dose, food, dur, notes, week].forEach(function (x) { x.addEventListener('input', update); x.addEventListener('change', update); });
        sched.addEventListener('change', function () { week.hidden = sched.value !== 'week'; update(); });
        select.addEventListener('change', function () {
            const med = medicineFor(select.value);
            if (med && med.dosing && !doseEdited) {
                if (!applyRecommendation(med.dosing) && med.dosing.peds) {
                    // Children's medicine: the dose depends on weight / age,
                    // so start EMPTY (not the generic "1") - the doctor works
                    // it out from the hint shown under the row.
                    dose.value = '';
                }
            }
            update();
        });

        function update() {
            const med = medicineFor(select.value);
            const k = kindOf(med);
            const f = FREQ.find(function (x) { return x.key === freq.value; });
            const d = parseFloat(dose.value);
            const days = parseInt(dur.value, 10);

            // Dose wording for this kind of medicine.
            const doseBox = dose.closest('div');
            if (k.kind === 'topical') {
                doseBox.parentElement.querySelector('label').textContent = 'Dose';
                dose.hidden = true;
                dose.required = false;
                unitEl.textContent = 'Apply to the affected area';
            } else {
                dose.hidden = false;
                dose.required = true;
                unitEl.textContent = k.kind === 'liquid' ? 'mL' : ((d === 1 ? k.one : k.many) || 'units');
            }

            // Chips only mean something for "x times a day".
            const hourly = !f || f.hourly || f.fixed;
            chipsWrap.classList.toggle('is-off', !!(f && (f.hourly)));
            if (f && f.fixed && !chipsTouched) chips.forEach(function (c) { c.checked = f.when.indexOf(c.value) !== -1; });
            const whenList = f && !f.hourly ? chips.filter(function (c) { return c.checked; }).map(function (c) { return c.value; }) : [];

            // Recommendation + daily maximum (048_medicine_dosing.sql).
            const rec = med && med.dosing ? med.dosing : null;
            if (rec && (rec.note || rec.peds)) {
                recText.innerHTML = '';
                if (rec.note) { const b = document.createElement('div'); b.innerHTML = '<strong>Recommended:</strong> '; b.appendChild(document.createTextNode(rec.note)); recText.appendChild(b); }
                if (rec.peds) {
                    // The hint usually starts with who it's for ("Children: ...", "Infants: ...").
                    const c = document.createElement('div');
                    const m = /^([A-Z][^:]{2,30}):\s*(.*)$/.exec(rec.peds);
                    const strong = document.createElement('strong');
                    strong.textContent = (m ? m[1] : 'Children') + ': ';
                    c.appendChild(strong);
                    c.appendChild(document.createTextNode(m ? m[2] : rec.peds));
                    recText.appendChild(c);
                }
                recBox.hidden = false;
                const atRec = rec.dose !== null && parseFloat(dose.value) === rec.dose && freq.value === rec.freq && (food.value || '') === (rec.food || '');
                recUse.hidden = rec.dose === null || !rec.freq || atRec;
            } else {
                recBox.hidden = true;
            }
            let overMax = '';
            if (rec && rec.max && f && f.perDay > 0 && d > 0 && k.kind !== 'topical') {
                const perDay = f.single ? d : d * f.perDay;
                if (perDay > rec.max + 1e-9) {
                    const u = k.kind === 'liquid' ? 'mL' : (rec.max === 1 ? k.one : k.many);
                    overMax = '\u26A0 ' + fmt(perDay) + ' ' + (k.kind === 'liquid' ? 'mL' : (perDay === 1 ? k.one : k.many)) +
                        ' a day is above the usual maximum of ' + fmt(rec.max) + ' ' + u + ' a day for this medicine. Please double-check.';
                }
            }
            warn.textContent = overMax;
            warn.hidden = !overMax;

            // The instruction line.
            let sig = '';
            if (f) {
                const part = [];
                if (k.kind === 'topical') part.push('Apply to the affected area ' + f.text);
                else if (d > 0) part.push(fmt(d) + ' ' + (k.kind === 'liquid' ? 'mL' : (d === 1 ? k.one : k.many)) + ' ' + f.text);
                if (part.length) {
                    if (whenList.length && f.key !== 'hs') part[0] += ' (' + whenList.join(', ') + ')';
                    if (food.value) part.push(food.value);
                    if (!f.single) {
                        let dayText = sched.value === 'daily' ? 'daily' : sched.value === 'eod' ? 'every other day' :
                            sched.value === 'q3d' ? 'every 3 days' : week.value + ' day' + (week.value === '1' ? '' : 's') + ' a week';
                        if (f.key === 'prn') dayText = '';
                        if (days > 0) dayText = (dayText ? dayText + ' ' : '') + 'for ' + days + ' day' + (days === 1 ? '' : 's');
                        if (dayText) part.push(dayText);
                    }
                    sig = part.join(', ');
                    sig = sig.charAt(0).toUpperCase() + sig.slice(1) + '.';
                }
            }
            const extra = notes.value.trim();
            if (sig && extra) sig += ' ' + extra.replace(/\.?$/, '.');
            instr.value = sig.slice(0, 255);
            preview.textContent = sig || 'Choose the dose and how often below.';
            preview.classList.toggle('is-empty', !sig);

            // Suggested quantity (until the doctor types their own).
            let suggest = null, hint = '';
            if (f && k.kind === 'topical') {
                suggest = 1; hint = 'tube / pack';
            } else if (f && d > 0 && f.single) {
                suggest = k.kind === 'liquid' ? null : Math.ceil(d);
            } else if (f && d > 0 && f.perDay > 0 && days > 0) {
                const doseDays = sched.value === 'daily' ? days : sched.value === 'eod' ? Math.ceil(days / 2) :
                    sched.value === 'q3d' ? Math.ceil(days / 3) : Math.ceil(days * parseInt(week.value, 10) / 7);
                const total = d * f.perDay * doseDays;
                if (k.kind === 'liquid') {
                    const size = bottleMl(med);
                    if (size) { suggest = Math.ceil(total / size); hint = fmt(total) + ' mL total \u2248 ' + suggest + ' bottle' + (suggest === 1 ? '' : 's') + ' of ' + size + ' mL'; }
                    else hint = fmt(total) + ' mL total';
                } else {
                    suggest = Math.ceil(total);
                    hint = fmt(d) + ' \u00d7 ' + f.perDay + '/day \u00d7 ' + doseDays + ' day' + (doseDays === 1 ? '' : 's');
                }
            }
            if (!qtyTyped && document.activeElement !== qty) qty.value = suggest !== null ? String(suggest) : '';
            qtyHint.textContent = qtyTyped ? 'entered by you' : (hint ? 'suggested: ' + hint : '');
        }
        update();
    }

    window.GabayDosage = { enhance: enhance };
})();
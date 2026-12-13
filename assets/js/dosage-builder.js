/* assets/js/dosage-builder.js
   GabayMed — dosage dropdowns for prescriptions (2026-10-01, panel revision:
   "dropdown for day and night use, how many days in a week, every 3 days or
   daily").

   Upgrades a medicine row (doctor/consultation.php via consultation.js, and
   discharge medicines in doctor/confinement-record.php via
   confinement-record.js) that has select[name="medicine_id[]"],
   input[name="quantity[]"] and input[name="instructions[]"].

   LAYOUT (2026-12-08, docs/prescription-row-draft.html):

     Medicine [..........................]  Quantity [21]  [x]
                                            Suggested: 3 a day x 7 days
     Dose for intake [1] capsule | How often | With food | For how many days
     When  (o) Morning (o) Noon ...         | Which days [Daily]
     Notes (optional) [free text]
     Instructions (Sig) · generated from the choices above
     [ 1 capsule every 8 hours, daily for 7 days. ]
     Use usual dose (1 capsule)        <- only when the dose differs
     [ amber over-maximum warning ]    <- only when over the usual maximum

   The choices are turned into ONE instruction line - e.g. "1 tablet 3 times
   a day (morning, noon, evening), after meals, daily for 7 days" - written
   into the row's instructions[] field (hidden, shown as a live preview),
   so the server, the pharmacy, the patient's pages and the reseta keep
   working exactly as before. The quantity is suggested (dose x times a day x
   days; liquids in bottles from the bottle size in the medicine's name;
   creams 1) until the doctor types their own.

   The medicine's form (tablet, syrup, cream, inhaler...) is read from its
   name, then its unit (window.medicineOptions[].unit).

   RECOMMENDED DOSE (2026-10-04, 048_medicine_dosing.sql): a medicine with a
   recommendation (window.medicineOptions[].dosing) pre-fills the dropdowns
   with its usual adult dose when it is picked - unless the doctor already
   adjusted this row's dose, in which case it is not overwritten. When the
   row differs from the usual dose a small "Use usual dose" link restores it.
   A children's weight/age hint for pediatric liquids is shown under the
   dose, and an amber warning appears when the chosen dose goes over the
   usual daily maximum. Nothing is enforced: the doctor decides.

   Until a medicine is picked the dose fields are disabled. */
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

    const EMPTY_NO_MED = 'Select a medicine first.';
    const EMPTY_NO_DOSE = 'Choose the dose and how often above.';

    function injectStyles() {
        if (document.getElementById('dosage-builder-styles')) return;
        const R = '.medicine-row[data-dosage="1"]';
        const css = [
            // Row 1: Medicine | Quantity | x - labels one height (16px), so
            // the inputs and the x line up (x top = label 16px + gap 6px).
            R + '{grid-template-columns:minmax(0,1fr) 180px 40px;align-items:start;gap:14px;padding:16px}',
            R + '>div{gap:6px;min-width:0}',
            R + ' label{line-height:16px;min-height:16px}',
            R + '>div>select,' + R + '>div>input{height:40px;padding:0 12px;box-sizing:border-box;width:100%;min-width:0;max-width:100%}',
            R + '>.medicine-remove-btn{width:40px;height:40px;padding:0;margin-top:22px}',
            // One line: starts under the Quantity input and, when longer
            // (liquids), grows to the left under Medicine - never wraps.
            R + ' .dz-qty-hint{display:block;align-self:flex-end;margin-right:-54px;min-width:calc(100% + 54px);width:max-content;max-width:480px;box-sizing:border-box;font-size:12px;line-height:16px;color:var(--text-muted,#8a9a9a);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}',
            R + ' .dz-qty-hint:empty{display:none}',

            // Rows 2-5: one 4-column grid.
            R + '>.dz{grid-column:1/-1;display:grid !important;flex-direction:initial;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px;align-items:start;padding-top:14px;border-top:1px dashed var(--border,#dce6e6)}',
            '.dz .dz-f{display:flex;flex-direction:column;gap:6px;min-width:0}',
            '.dz .dz-f>label{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}',
            '.dz .dz-f>label small{font-size:12px;font-weight:500;text-transform:none;letter-spacing:0;color:var(--text-muted,#8a9a9a)}',
            '.dz .dz-wide{grid-column:span 2}.dz .dz-full{grid-column:1/-1}',
            '.dz select,.dz input[type=number],.dz input[type=text]{width:100%;min-width:0;box-sizing:border-box;height:40px;padding:0 10px;border:1px solid var(--border,#dce6e6);border-radius:8px;font:inherit;font-size:14px;background:#fff;color:var(--text-primary,#1f2d2d)}',
            '.dz select:disabled,.dz input:disabled{background:#f1f4f4;color:#9aa8a8;cursor:not-allowed}',
            '.dz .dz-dose{display:flex;gap:8px;align-items:center}.dz .dz-dose input{max-width:90px}',
            '.dz .dz-unit{font-size:14px;color:var(--text-secondary,#55666b);white-space:nowrap}',
            // One grey line under the dose; may run under the next columns
            // (empty there), cut with "..." at the row's width.
            '.dz .dz-peds{width:max-content;max-width:calc(400% + 42px);font-size:12px;line-height:16px;color:var(--text-muted,#8a9a9a);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}',
            '.dz .dz-peds[hidden]{display:none}',

            // When chips (keep the dimmed look for hourly frequencies).
            '.dz .dz-chips{display:flex;flex-wrap:wrap;gap:6px}',
            '.dz .dz-chips label{display:inline-flex;align-items:center;gap:6px;height:40px;margin:0;padding:0 12px;border:1px solid var(--border,#dce6e6);border-radius:999px;font-size:13px;font-weight:600;text-transform:none;letter-spacing:0;line-height:1;cursor:pointer;background:#fff;color:var(--text-primary,#1f2d2d)}',
            '.dz .dz-chips input{margin:0;padding:0;width:auto;height:auto;accent-color:var(--teal,#14b8a6)}',
            '.dz .dz-chips label:has(input:checked){background:#E8F6F3;border-color:var(--teal,#14b8a6)}',
            '.dz .dz-chips.is-off{opacity:.45;pointer-events:none}',
            '.dz .dz-days{display:flex;gap:6px}',
            '.dz .dz-days select.dz-week{max-width:150px}',

            // Instructions (Sig) preview + what goes under it.
            '.dz .dz-sig>label .dz-sub{text-transform:none;letter-spacing:0;font-weight:500;color:var(--text-muted,#8a9a9a)}',
            '.dz-preview{min-height:40px;box-sizing:border-box;padding:10px 12px;border:1px solid #cfe9e4;border-radius:8px;background:#F0FAF8;font-size:14px;line-height:1.4;color:var(--text-primary,#1f2d2d)}',
            '.dz-preview.is-empty{color:var(--text-muted,#8a9a9a);font-style:italic;background:#f7f9f9;border-color:var(--border,#dce6e6)}',
            '.dz .dz-rec-link{align-self:flex-start;padding:0;border:0;background:none;font:inherit;font-size:13px;font-weight:600;color:#0f8577;text-decoration:underline;text-underline-offset:2px;cursor:pointer}',
            '.dz .dz-rec-link:hover{color:#0b6b60}',
            '.dz .dz-rec-link[hidden]{display:none}',
            '.dz-warn{padding:8px 12px;border-radius:8px;background:#FFF8E6;border:1px solid #F5DFA0;color:#7a5600;font-size:13px;font-weight:600}',
            '.dz-warn[hidden]{display:none}',

            '@media (max-width:860px){' + R + '>.dz{grid-template-columns:repeat(2,minmax(0,1fr))}.dz .dz-wide{grid-column:1/-1}.dz .dz-peds{max-width:calc(200% + 14px)}}',
            '@media (max-width:480px){' +
                R + '{grid-template-columns:minmax(0,1fr) 40px;padding:14px}' +
                R + '>.dz-med{grid-column:1;grid-row:1}' +
                R + '>.medicine-remove-btn{grid-column:2;grid-row:1;width:40px}' +
                R + '>.dz-qty{grid-column:1/-1;grid-row:2}' +
                R + ' .dz-qty-hint{align-self:stretch;margin-right:0;min-width:0;width:auto;max-width:100%}' +
                R + '>.dz{grid-template-columns:minmax(0,1fr)}' +
                '.dz .dz-peds{width:auto;max-width:100%;white-space:normal}' +
                '.dz .dz-f>label{white-space:normal}' +
            '}'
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

        const id = 'dz' + Math.random().toString(36).slice(2, 8);
        const medCell = select.parentElement;
        const qtyCell = qty.parentElement;
        const instrCell = instr.parentElement;
        const removeBtn = row.querySelector('.medicine-remove-btn');
        medCell.classList.add('dz-med');
        qtyCell.classList.add('dz-qty');
        // Row 1 is Medicine | Quantity | x: the old Instructions cell moves
        // down under the choices (it is built from them).
        if (removeBtn) qtyCell.insertAdjacentElement('afterend', removeBtn);
        select.id = id + 'm0';
        qty.id = id + 'q';
        const medLabel = medCell.querySelector('label');
        if (medLabel) medLabel.htmlFor = select.id;
        const qtyLabel = qtyCell.querySelector('label');
        if (qtyLabel) qtyLabel.htmlFor = qty.id;

        // The typed instructions box becomes a hidden field + live preview.
        instr.type = 'hidden';
        const preview = el('<div class="dz-preview is-empty" id="' + id + 'p" aria-live="polite"></div>');
        preview.textContent = EMPTY_NO_MED;
        instr.insertAdjacentElement('afterend', preview);
        const instrLabel = instrCell.querySelector('label');
        if (instrLabel) {
            instrLabel.innerHTML = 'Instructions (Sig) <span class="dz-sub">· generated from the choices above</span>';
            instrLabel.id = id + 'pl';
            preview.setAttribute('aria-labelledby', instrLabel.id);
        }
        instrCell.className = 'dz-f dz-full dz-sig';

        qty.inputMode = 'numeric';
        qty.placeholder = 'auto';
        // Whole pieces / bottles only, up to 9999 (2026-10-17) - the server
        // checks the same (consultation-process.php, confinement-discharge-process.php).
        qty.maxLength = 4;
        qty.setAttribute('pattern', '[1-9][0-9]{0,3}'); // 1-9999, as consultation-process.php checks (0 was let through)
        qty.title = 'Whole number from 1 to 9999';
        const qtyHint = el('<span class="dz-qty-hint" id="' + id + 'qh"></span>');
        qty.insertAdjacentElement('afterend', qtyHint);
        qty.setAttribute('aria-describedby', qtyHint.id);

        const box = el(
            '<div class="dz">' +
            // Row 2
            '<div class="dz-f"><label for="' + id + 'd" class="dz-dose-lbl">Dose for intake</label>' +
                '<div class="dz-dose"><input type="number" id="' + id + 'd" class="dz-dose-n" min="0.25" max="1000" step="0.25" value="1" required><span class="dz-unit">unit</span></div>' +
                '<span class="dz-peds" hidden></span></div>' +
            '<div class="dz-f"><label for="' + id + 'f">How often</label><select id="' + id + 'f" class="dz-freq" required>' +
                '<option value="">Choose...</option>' + FREQ.map(function (f) { return '<option value="' + f.key + '">' + f.label + '</option>'; }).join('') +
                '</select></div>' +
            '<div class="dz-f"><label for="' + id + 'w">With food</label><select id="' + id + 'w" class="dz-food">' +
                FOOD.map(function (f) { return '<option value="' + f[0] + '">' + f[1] + '</option>'; }).join('') + '</select></div>' +
            '<div class="dz-f"><label for="' + id + 'n">For how many days</label><input type="number" id="' + id + 'n" class="dz-dur" min="1" max="365" step="1" placeholder="e.g. 7"></div>' +
            // Row 3
            '<div class="dz-f dz-wide"><label id="' + id + 'cl">When <small>(day and night use)</small></label>' +
                '<div class="dz-chips" role="group" aria-labelledby="' + id + 'cl">' +
                WHEN.map(function (w) { return '<label><input type="checkbox" value="' + w[0] + '">' + w[1] + '</label>'; }).join('') + '</div></div>' +
            '<div class="dz-f dz-wide"><label for="' + id + 's">Which days</label><div class="dz-days"><select id="' + id + 's" class="dz-sched">' +
                '<option value="daily">Daily</option><option value="eod">Every other day</option><option value="q3d">Every 3 days</option><option value="week">Some days a week</option></select>' +
                '<select class="dz-week" hidden aria-label="Days a week">' + [1, 2, 3, 4, 5, 6].map(function (n) { return '<option value="' + n + '">' + n + ' day' + (n > 1 ? 's' : '') + ' a week</option>'; }).join('') + '</select></div></div>' +
            // Row 4
            '<div class="dz-f dz-full"><label for="' + id + 'x">Notes <small>(optional)</small></label><input type="text" id="' + id + 'x" class="dz-notes" maxlength="100" placeholder="e.g. Shake well. Finish the whole course."></div>' +
            '</div>'
        );
        row.appendChild(box);
        // Row 5: Instructions (Sig), then the usual-dose link and the warning.
        box.appendChild(instrCell);
        const recLink = el('<button type="button" class="dz-rec-link" hidden></button>');
        const warn = el('<div class="dz-warn" role="alert" hidden></div>');
        instrCell.appendChild(recLink);
        instrCell.appendChild(warn);

        const dose = box.querySelector('.dz-dose-n');
        const doseLabel = box.querySelector('.dz-dose-lbl');
        const unitEl = box.querySelector('.dz-unit');
        const pedsLine = box.querySelector('.dz-peds');
        const freq = box.querySelector('.dz-freq');
        const food = box.querySelector('.dz-food');
        const dur = box.querySelector('.dz-dur');
        const chipsWrap = box.querySelector('.dz-chips');
        const chips = Array.prototype.slice.call(chipsWrap.querySelectorAll('input'));
        const sched = box.querySelector('.dz-sched');
        const week = box.querySelector('.dz-week');
        const notes = box.querySelector('.dz-notes');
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

        /** Disabled until a medicine is picked (disabled fields have no
            name, so nothing submitted changes). */
        function setDoseFieldsEnabled(on) {
            [dose, freq, food, dur, sched, week, notes].concat(chips).forEach(function (x) { x.disabled = !on; });
        }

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
        recLink.addEventListener('click', function () {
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
                    // it out from the hint shown under the dose.
                    dose.value = '';
                }
            }
            update();
        });

        function update() {
            const med = medicineFor(select.value);
            const picked = !!med;
            const k = kindOf(med);
            const f = FREQ.find(function (x) { return x.key === freq.value; });
            const d = parseFloat(dose.value);
            const days = parseInt(dur.value, 10);
            setDoseFieldsEnabled(picked);

            // Dose wording for this kind of medicine.
            if (k.kind === 'topical') {
                doseLabel.textContent = 'Dose';
                dose.hidden = true;
                dose.required = false;
                unitEl.textContent = 'Apply to the affected area';
            } else {
                doseLabel.textContent = 'Dose for intake';
                dose.hidden = false;
                dose.required = true;
                unitEl.textContent = !picked ? 'unit' : k.kind === 'liquid' ? 'mL' : ((d === 1 ? k.one : k.many) || 'units');
            }

            // Chips only mean something for "x times a day".
            chipsWrap.classList.toggle('is-off', !picked || !!(f && f.hourly));
            if (f && f.fixed && !chipsTouched) chips.forEach(function (c) { c.checked = f.when.indexOf(c.value) !== -1; });
            const whenList = f && !f.hourly ? chips.filter(function (c) { return c.checked; }).map(function (c) { return c.value; }) : [];

            // Recommendation + daily maximum (048_medicine_dosing.sql).
            const rec = med && med.dosing ? med.dosing : null;
            pedsLine.textContent = rec && rec.peds ? rec.peds : '';
            pedsLine.title = pedsLine.textContent;
            pedsLine.hidden = !(rec && rec.peds);
            if (rec && rec.dose !== null && rec.freq) {
                const atRec = parseFloat(dose.value) === rec.dose && freq.value === rec.freq && (food.value || '') === (rec.food || '');
                const usual = k.kind === 'topical' ? 'apply to the affected area' :
                    fmt(rec.dose) + ' ' + (k.kind === 'liquid' ? 'mL' : (rec.dose === 1 ? k.one : k.many));
                recLink.textContent = 'Use usual dose (' + usual + ')';
                recLink.hidden = atRec;
            } else {
                recLink.hidden = true;
            }
            let overMax = '';
            if (rec && rec.max && f && f.perDay > 0 && d > 0 && k.kind !== 'topical') {
                const perDay = f.single ? d : d * f.perDay;
                if (perDay > rec.max + 1e-9) {
                    const u = k.kind === 'liquid' ? 'mL' : (rec.max === 1 ? k.one : k.many);
                    overMax = '⚠ ' + fmt(perDay) + ' ' + (k.kind === 'liquid' ? 'mL' : (perDay === 1 ? k.one : k.many)) +
                        ' a day is above the usual maximum of ' + fmt(rec.max) + ' ' + u + ' a day for this medicine. Please double-check.';
                }
            }
            warn.textContent = overMax;
            warn.hidden = !overMax;

            // The instruction line.
            let sig = '';
            if (picked && f) {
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
            preview.textContent = sig || (picked ? EMPTY_NO_DOSE : EMPTY_NO_MED);
            preview.classList.toggle('is-empty', !sig);

            // Suggested quantity (until the doctor types their own).
            let suggest = null, hint = '';
            if (!picked) {
                // nothing to suggest yet
            } else if (f && k.kind === 'topical') {
                suggest = 1; hint = '1 tube / pack';
            } else if (f && d > 0 && f.single) {
                suggest = k.kind === 'liquid' ? null : Math.ceil(d);
            } else if (f && d > 0 && f.perDay > 0 && days > 0) {
                const doseDays = sched.value === 'daily' ? days : sched.value === 'eod' ? Math.ceil(days / 2) :
                    sched.value === 'q3d' ? Math.ceil(days / 3) : Math.ceil(days * parseInt(week.value, 10) / 7);
                const total = d * f.perDay * doseDays;
                if (k.kind === 'liquid') {
                    const takes = f.perDay * doseDays;
                    const size = bottleMl(med);
                    hint = takes + ' × ' + fmt(d) + ' mL = ' + fmt(total) + ' mL';
                    if (size) {
                        suggest = Math.ceil(total / size);
                        hint += ' → ' + suggest + ' bottle' + (suggest === 1 ? '' : 's');
                    }
                } else {
                    suggest = Math.ceil(total);
                    hint = (d !== 1 ? fmt(d) + ' × ' : '') + f.perDay + ' a day × ' + doseDays + ' day' + (doseDays === 1 ? '' : 's');
                }
            }
            if (!qtyTyped && document.activeElement !== qty) qty.value = suggest !== null ? String(suggest) : '';
            qtyHint.textContent = qtyTyped ? 'Entered by you' : (hint ? 'Suggested: ' + hint : '');
            qtyHint.title = qtyHint.textContent;
        }
        update();
    }

    window.GabayDosage = { enhance: enhance };
})();

// assets/js/symptom-picker.js
//
// Searchable symptom dropdown (2026-10-10, panel revision "dropdown
// symptoms", option B) - used on patient/book-appointment.php and, since
// 2026-10-12, staff/walk-in.php (markup: patient/includes/symptom_picker.php).
// The checkboxes inside the dropdown are the page's real symptoms[] inputs -
// this file only opens / filters the list, draws the chosen symptoms as
// chips and shows which department they point to.
//
// 2026-10-12 ("other symptoms"): picking an "Other ..." item or "None of
// these fit / I'm not sure" shows the required "Describe your concern"
// box. window.SymptomPicker.isComplete() says whether the picks + boxes
// are good to go; the booking page's Continue button asks it, and on the
// walk-in page the button named in data-submit-btn is toggled here.
(function () {
    'use strict';
    const picker = document.getElementById('symptom-picker');
    if (!picker) return;
    const field = document.getElementById('symptom-picker-field');
    const search = document.getElementById('symptom-search');
    const none = document.getElementById('symptom-picker-none');
    const hint = document.getElementById('symptom-match-hint');
    const detailsBox = document.getElementById('symptom-details-box');
    const details = document.getElementById('symptom_details');
    const boxes = Array.from(picker.querySelectorAll('input[name="symptoms[]"]'));
    const submitBtn = picker.dataset.submitBtn ? document.getElementById(picker.dataset.submitBtn) : null;
    let departments = {};
    try { departments = JSON.parse(hint.dataset.departments || '{}'); } catch (e) { departments = {}; }

    const MIN_DETAILS = 5;

    function open() {
        picker.classList.add('is-open');
        search.setAttribute('aria-expanded', 'true');
    }
    function close() {
        picker.classList.remove('is-open');
        search.setAttribute('aria-expanded', 'false');
    }

    function filter() {
        const q = search.value.trim().toLowerCase();
        let shown = 0;
        picker.querySelectorAll('.symptom-picker-group').forEach(function (g) {
            let inGroup = 0;
            g.querySelectorAll('.symptom-picker-option').forEach(function (o) {
                const hit = q === '' || o.dataset.search.indexOf(q) !== -1;
                o.hidden = !hit;
                if (hit) inGroup++;
            });
            g.hidden = inGroup === 0;
            shown += inGroup;
        });
        none.hidden = shown > 0;
    }

    function checkedBoxes() { return boxes.filter(function (b) { return b.checked; }); }
    function needsDetails() { return checkedBoxes().some(function (b) { return b.dataset.needsDetails === '1'; }); }
    function detailsOk() { return !needsDetails() || (details && details.value.trim().length >= MIN_DETAILS); }

    // Same rule as match_department_from_symptoms(): the department with the
    // most checked symptoms; a tie means more than one type of care.
    // "not_sure" never counts toward a department; alone, it goes to
    // data-not-sure-dept (Internal Medicine, or Pediatrics for a child).
    function tops(checked) {
        const count = {};
        checked.forEach(function (b) {
            if (b.value === 'not_sure') return;
            const d = departments[b.value];
            if (d) count[d] = (count[d] || 0) + 1;
        });
        const keys = Object.keys(count);
        if (!keys.length) return checked.length ? [picker.dataset.notSureDept || 'Internal Medicine'] : [];
        const top = Math.max.apply(null, Object.values(count));
        return keys.filter(function (d) { return count[d] === top; });
    }

    function matchHint(checked) {
        if (!checked.length) { hint.textContent = ''; hint.className = 'symptom-match-hint'; return; }
        const t = tops(checked);
        const n = checked.length + ' selected';
        if (t.length > 1) {
            hint.className = 'symptom-match-hint is-warn';
            hint.textContent = n + ' — these point to more than one type of care. Pick symptoms for the main concern only; mention the others in "Anything else the doctor should know?".';
            return;
        }
        hint.className = 'symptom-match-hint';
        hint.innerHTML = '';
        const onlyNotSure = checked.length === 1 && checked[0].value === 'not_sure';
        const b = document.createElement('strong');
        if (onlyNotSure) {
            // Internal Medicine = the general doctor; Pediatrics for a child.
            hint.append(n + ' → ');
            b.textContent = t[0] === 'Internal Medicine' ? 'a general doctor (Internal Medicine)' : 'a ' + t[0] + ' doctor';
            hint.append(b);
            hint.append(' will check and refer to another department if needed.');
        } else {
            hint.append(n + ' → matched to ');
            b.textContent = t[0]; hint.append(b);
            hint.append(', and a doctor is assigned.');
        }
        if (needsDetails() && !detailsOk()) {
            const w = document.createElement('span');
            w.className = 'symptom-match-need';
            w.textContent = ' Please describe the concern below to continue.';
            hint.append(w);
        }
    }

    function isComplete() {
        const checked = checkedBoxes();
        return checked.length > 0 && tops(checked).length === 1 && detailsOk();
    }

    function draw() {
        field.querySelectorAll('.symptom-chip').forEach(function (c) { c.remove(); });
        const checked = checkedBoxes();
        checked.forEach(function (b) {
            const chip = document.createElement('span');
            chip.className = 'symptom-chip';
            chip.textContent = b.dataset.label;
            const x = document.createElement('button');
            x.type = 'button';
            x.setAttribute('aria-label', 'Remove ' + b.dataset.label);
            x.textContent = '×';
            x.addEventListener('click', function (e) {
                e.stopPropagation();
                b.checked = false;
                b.dispatchEvent(new Event('change', { bubbles: true }));
            });
            chip.appendChild(x);
            field.insertBefore(chip, search);
        });
        boxes.forEach(function (b) { b.closest('.symptom-picker-option').classList.toggle('is-checked', b.checked); });
        search.placeholder = checked.length ? 'Add more...' : 'Select or search symptoms...';
        if (detailsBox) {
            detailsBox.hidden = !needsDetails();
            detailsBox.classList.toggle('is-missing', needsDetails() && !detailsOk());
        }
        matchHint(checked);
        if (submitBtn) submitBtn.disabled = !isComplete();
        document.dispatchEvent(new CustomEvent('symptoms:updated'));
    }

    field.addEventListener('click', function () { open(); search.focus(); });
    search.addEventListener('focus', open);
    search.addEventListener('input', function () { open(); filter(); });
    search.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { search.value = ''; filter(); close(); search.blur(); }
        if (e.key === 'Backspace' && search.value === '') {
            const last = checkedBoxes().pop();
            if (last) { last.checked = false; last.dispatchEvent(new Event('change', { bubbles: true })); }
        }
        if (e.key === 'Enter') e.preventDefault(); // never submit the form from here
    });
    document.addEventListener('click', function (e) { if (!picker.contains(e.target)) close(); });
    boxes.forEach(function (b) { b.addEventListener('change', draw); });
    if (details) details.addEventListener('input', draw);

    window.SymptomPicker = {
        isComplete: isComplete,
        needsDetails: needsDetails,
        detailsOk: detailsOk,
    };

    filter();
    draw();
})();
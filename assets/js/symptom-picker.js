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
//
// 2026-12-13 (docs/shake-dissolve-draft.html, picker part):
//   - ticking or unticking a symptom closes the list at once, empties the
//     typed text and shows the chip; the polite hint under the box says
//     'Added "X". Click the box above to add another.' (or 'Removed "X".')
//   - mousedown anywhere on the box opens the list, even when the text
//     input already has focus; typing opens and filters it (English and
//     Tagalog, from data-search); ArrowDown opens it (and, when open, moves
//     into the list); Escape or a click / tab outside closes it
//   - chips are kept per symptom: a new chip fades in, a removed one
//     (its x, Backspace, or unticked in the list) dissolves. The checkbox
//     is unticked straight away, so the form is never out of date.
//   - prefers-reduced-motion: no fade, no dissolve - the chip just goes.
(function () {
    'use strict';
    const picker = document.getElementById('symptom-picker');
    if (!picker) return;
    const field = document.getElementById('symptom-picker-field');
    const search = document.getElementById('symptom-search');
    const pop = document.getElementById('symptom-picker-pop');
    const none = document.getElementById('symptom-picker-none');
    const hint = document.getElementById('symptom-match-hint');
    const pickHint = document.getElementById('symptom-pick-hint');
    const detailsBox = document.getElementById('symptom-details-box');
    const details = document.getElementById('symptom_details');
    const boxes = Array.from(picker.querySelectorAll('input[name="symptoms[]"]'));
    const submitBtn = picker.dataset.submitBtn ? document.getElementById(picker.dataset.submitBtn) : null;
    let departments = {};
    try { departments = JSON.parse(hint.dataset.departments || '{}'); } catch (e) { departments = {}; }

    const MIN_DETAILS = 5;
    const DISSOLVE_MS = 300;
    const chips = new Map(); // checkbox value -> chip element
    let quiet = false;       // focus without opening the list

    function reduced() {
        return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    }

    function isOpen() { return picker.classList.contains('is-open'); }
    function open() {
        picker.classList.add('is-open');
        search.setAttribute('aria-expanded', 'true');
    }
    function close() {
        picker.classList.remove('is-open');
        search.setAttribute('aria-expanded', 'false');
    }
    // Put the cursor back in the box without opening the list.
    function focusQuiet() {
        if (document.activeElement === search) return;
        quiet = true;
        try { search.focus({ preventScroll: true }); } finally { quiet = false; }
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

    function visibleBoxes() {
        return boxes.filter(function (b) { return !b.closest('.symptom-picker-option').hidden && !b.closest('.symptom-picker-group').hidden; });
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

    function untick(b) {
        b.checked = false;
        b.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function makeChip(b, animate) {
        const chip = document.createElement('span');
        chip.className = 'symptom-chip' + (animate ? ' is-new' : '');
        chip.dataset.value = b.value;
        chip.textContent = b.dataset.label;
        const x = document.createElement('button');
        x.type = 'button';
        x.className = 'symptom-chip-x';
        x.setAttribute('aria-label', 'Remove ' + b.dataset.label);
        x.textContent = '×';
        // Keep the cursor where it is; the click does the removing.
        x.addEventListener('mousedown', function (e) { e.preventDefault(); e.stopPropagation(); });
        x.addEventListener('click', function (e) {
            e.stopPropagation();
            const hadFocus = document.activeElement === x;
            untick(b);
            if (hadFocus || document.activeElement === document.body) focusQuiet();
        });
        chip.appendChild(x);
        if (animate) chip.addEventListener('animationend', function () { chip.classList.remove('is-new'); }, { once: true });
        return chip;
    }

    function dissolve(chip) {
        chip.classList.remove('is-new');
        chip.classList.add('is-out');
        chip.setAttribute('aria-hidden', 'true');
        const x = chip.querySelector('button');
        if (x) { x.disabled = true; x.tabIndex = -1; }
        if (reduced()) { chip.remove(); return; }
        let done = false;
        const gone = function () { if (!done) { done = true; chip.remove(); } };
        chip.addEventListener('animationend', gone, { once: true });
        setTimeout(gone, DISSOLVE_MS + 80);
    }

    let firstDraw = true;
    function draw() {
        const checked = checkedBoxes();
        const want = new Set(checked.map(function (b) { return b.value; }));
        chips.forEach(function (chip, value) {
            if (!want.has(value)) { chips.delete(value); dissolve(chip); }
        });
        checked.forEach(function (b) {
            let chip = chips.get(b.value);
            if (!chip) { chip = makeChip(b, !firstDraw && !reduced()); chips.set(b.value, chip); }
            field.insertBefore(chip, search); // keeps list order
        });
        firstDraw = false;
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

    function say(text) {
        if (!pickHint) return;
        // Same text twice in a row still gets read out.
        pickHint.textContent = '';
        setTimeout(function () { pickHint.textContent = text; }, 30);
    }

    // A tick or untick (from the list, a chip's x, or Backspace).
    function picked(b) {
        draw();
        const inList = pop.contains(document.activeElement);
        search.value = '';
        filter();
        close();
        if (inList) focusQuiet();
        say(b.checked
            ? 'Added "' + b.dataset.label + '". Click the box above to add another.'
            : 'Removed "' + b.dataset.label + '".');
    }

    field.addEventListener('mousedown', function (e) {
        if (e.button !== 0 || e.target.closest('.symptom-chip-x')) return;
        // On the input itself let the caret land; anywhere else keep focus.
        if (e.target !== search) { e.preventDefault(); focusQuiet(); }
        open();
    });
    search.addEventListener('focus', function () { if (!quiet) open(); });
    search.addEventListener('input', function () { open(); filter(); });
    search.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && isOpen()) { e.preventDefault(); e.stopPropagation(); close(); }
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            if (!isOpen()) { open(); return; }
            const first = visibleBoxes()[0];
            if (first) first.focus();
        }
        if (e.key === 'Backspace' && search.value === '') {
            const last = checkedBoxes().pop();
            if (last) untick(last);
        }
        if (e.key === 'Enter') e.preventDefault(); // never submit the form from here
    });
    // Inside the list: arrows move between the shown symptoms, Escape goes
    // back to the box.
    pop.addEventListener('keydown', function (e) {
        if (!e.target.matches('input[name="symptoms[]"]')) return;
        if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(); focusQuiet(); return; }
        if (e.key === 'Enter') { e.preventDefault(); e.target.click(); return; }
        if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
        e.preventDefault();
        const list = visibleBoxes();
        const i = list.indexOf(e.target);
        if (e.key === 'ArrowUp' && i <= 0) { focusQuiet(); return; }
        const next = list[e.key === 'ArrowDown' ? Math.min(i + 1, list.length - 1) : i - 1];
        if (next) next.focus();
    });
    // Keep the cursor in the box when a symptom row is clicked with the mouse.
    pop.addEventListener('mousedown', function (e) {
        if (e.target.closest('.symptom-picker-option')) e.preventDefault();
    });
    document.addEventListener('mousedown', function (e) { if (!picker.contains(e.target)) close(); });
    picker.addEventListener('focusout', function (e) {
        if (e.relatedTarget && !picker.contains(e.relatedTarget)) close();
    });
    boxes.forEach(function (b) { b.addEventListener('change', function () { picked(b); }); });
    if (details) details.addEventListener('input', draw);

    window.SymptomPicker = {
        isComplete: isComplete,
        needsDetails: needsDetails,
        detailsOk: detailsOk,
    };

    filter();
    draw();
})();

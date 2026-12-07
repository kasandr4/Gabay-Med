// assets/js/book-appointment.js
//
// Drives the single-page booking form on patient/book-appointment.php.
//
// REWORKED 2026-09-16: department and doctor are no longer patient
// choices, so the old 5-section flow (symptoms -> department -> doctor
// -> slot -> review) is now 3: (1) check symptoms, (2) pick a date &
// time with the auto-assigned doctor, (3) review/confirm. One AJAX call
// (match_symptoms) now does everything sections 2-4 used to do
// separately: match checked symptoms to a department, auto-assign a
// doctor, and return that doctor's slot grid, all at once. If nobody in
// the matched department has real availability, the response comes back
// flagged no_doctors and the flow stops right there - no date/time
// section is ever unlocked.
//
// Hidden inputs left inside #booking-form: doctor_id, slot_start (both
// set by this file as the AJAX/UI responses come in). There is no
// department hidden input anymore - the server re-derives the
// department from the submitted symptoms[] checkboxes themselves on the
// real confirm_booking submit, exactly like the AJAX call already did.
//
// The final "Confirm Booking" button is a real form submit (page reload).
// Everything before that is fetch() calls to book-appointment-actions.php
// which never write to the database - the server re-validates everything
// again on that final submit regardless of what happened here.

// UPDATED 2026-10-30: (1) the "When would you like to be seen?" cards are
// gone - section 2 is now a calendar + time list (renderCalendarPicker)
// fed by the same grid data the old table used, covering the whole booking
// window; (2) section 1 also asks Past Medical History + Allergies
// (patient/includes/medical_history.php), which gate the Continue button
// and show up in the review step.

const GabayBooking = (function () {
    "use strict";

    let assignedDoctorName = null;
    let currentSlot = null; // { datetime, label } once a time is picked

    function csrfToken() {
        return document.querySelector('#booking-form input[name="csrf_token"]').value;
    }

    async function postAction(action, params) {
        const body = new URLSearchParams({ action: action, csrf_token: csrfToken() });
        // Who the booking is for (2026-10-12, family members).
        const forInput = document.getElementById('booking_for_input');
        if (forInput) body.append('booking_for', forInput.value);
        // symptoms[] needs repeated keys, which URLSearchParams(object)
        // can't express directly - append those separately. Everything
        // else in params (start_date, num_days, etc.) is a plain scalar.
        if (params) {
            Object.keys(params).forEach(function (key) {
                if (key === 'symptoms') {
                    (params.symptoms || []).forEach(function (val) { body.append('symptoms[]', val); });
                } else if (params[key] !== null && params[key] !== undefined && params[key] !== '') {
                    body.append(key, params[key]);
                }
            });
        }
        let response;
        try {
            response = await fetch('book-appointment-actions.php', { method: 'POST', body: body });
        } catch (err) {
            return { success: false, error: 'Network error - please check your connection and try again.' };
        }
        try {
            return await response.json();
        } catch (err) {
            return { success: false, error: 'Something went wrong reading the server response.' };
        }
    }

    function setLocked(sectionNum, locked) {
        const section = document.getElementById('section-' + sectionNum);
        if (!section) return;
        section.classList.toggle('booking-section-locked', locked);
    }

    // Keeps the sticky right-hand summary panel in sync with the form -
    // purely cosmetic, so it's safe to fail silently if a summary
    // element isn't on the page.
    function setSummaryStep(stepNum, complete, value) {
        const step = document.getElementById('summary-step-' + stepNum);
        const valueEl = document.getElementById('summary-value-' + stepNum);
        if (!step || !valueEl) return;
        step.classList.toggle('is-complete', complete);
        if (value !== undefined) valueEl.textContent = value;
    }

    const summaryDefaults = {
        1: 'Not selected yet',
        2: 'Not matched yet',
        3: 'Not selected yet',
    };

    function resetSummaryFrom(fromStep) {
        for (let n = fromStep; n <= 3; n++) {
            setSummaryStep(n, false, summaryDefaults[n]);
        }
    }

    // Resets sections at/after `fromSection` back to their locked, empty
    // placeholder state - used whenever the checked symptoms change
    // (any earlier choice changing invalidates whatever slot/review had
    // already been built further down the page).
    function resetFrom(fromSection) {
        const placeholders = {
            2: '<p class="empty-hint">Pick your symptoms above to continue.</p>',
            3: '<p class="empty-hint">Pick a date and time above to review your booking.</p>',
        };
        for (let n = fromSection; n <= 3; n++) {
            setLocked(n, true);
            const contentId = { 2: 'slot-content', 3: 'review-content' }[n];
            if (contentId && placeholders[n]) {
                document.getElementById(contentId).innerHTML = placeholders[n];
            }
        }
        if (fromSection <= 2) document.getElementById('doctor_id_input').value = '';
        if (fromSection <= 3) { document.getElementById('slot_start_input').value = ''; currentSlot = null; }
        resetSummaryFrom(fromSection);
    }

    function getCheckedSymptoms() {
        return Array.from(document.querySelectorAll('input[name="symptoms[]"]:checked')).map(function (el) {
            return el.value;
        });
    }

    // Called on every checkbox change - just gates the Continue button
    // and clears any stale error/downstream state. Nothing is fetched
    // until the patient actually clicks Continue.
    // 2026-10-12: Continue also waits for "Describe your concern" when an
    // "Other" item or "I'm not sure" is picked (window.SymptomPicker,
    // assets/js/symptom-picker.js).
    function symptomsComplete() {
        if (window.SymptomPicker) return window.SymptomPicker.isComplete();
        return getCheckedSymptoms().length > 0;
    }

    // ---- Past medical history + allergies (2026-10-30) ----
    function histBox(group, value) {
        return document.querySelector('input[data-group="' + group + '"][value="' + value + '"]');
    }
    function histChecked(group, value) {
        const el = histBox(group, value);
        return !!(el && el.checked);
    }
    function histText(id) {
        const el = document.getElementById(id);
        return el ? el.value.trim() : '';
    }

    // Returns '' when the history is fine, otherwise the hint to show.
    // Allergies must be answered ("None" counts); anything that says
    // "please specify" needs its text. Mirrors validate_medical_history().
    function historyProblem() {
        if (!document.getElementById('history-block')) return '';
        if (!histChecked('past_history', 'none') && !histChecked('past_history', 'hypertension') && !histChecked('past_history', 'diabetes') &&
            !histChecked('past_history', 'asthma') && !histChecked('past_history', 'ptb') && !histChecked('past_history', 'others')) {
            return 'Please answer the Past Medical History question (choose "None" if there is nothing to report).';
        }
        if (!histChecked('allergies', 'none') && !histChecked('allergies', 'food') && !histChecked('allergies', 'drug')) {
            return 'Please answer the Allergies question (choose "None" if there are no allergies).';
        }
        if (histChecked('past_history', 'others') && !histText('history_others_text')) return 'Please describe the other past illness.';
        if (histChecked('allergies', 'food') && !histText('allergy_food_text')) return 'Please write the food allergy.';
        if (histChecked('allergies', 'drug') && !histText('allergy_drug_text')) return 'Please write the drug allergy.';
        return '';
    }

    // Shows/hides the "Please specify" boxes; text is cleared when its box is unchecked.
    function syncHistoryDetails() {
        [['detail-history-others', 'history_others_text', histChecked('past_history', 'others')],
         ['detail-allergy-food', 'allergy_food_text', histChecked('allergies', 'food')],
         ['detail-allergy-drug', 'allergy_drug_text', histChecked('allergies', 'drug')]].forEach(function (row) {
            const wrap = document.getElementById(row[0]);
            const input = document.getElementById(row[1]);
            if (!wrap || !input) return;
            wrap.classList.toggle('is-open', row[2]);
            if (!row[2]) input.value = '';
        });
    }

    function canContinue() {
        return symptomsComplete() && historyProblem() === '';
    }

    function updateContinue() {
        const btn = document.getElementById('continue-btn');
        if (btn && btn.textContent !== 'Checking...') btn.disabled = !canContinue();
        // Only nag about history once the symptoms part is already fine.
        const errorEl = document.getElementById('symptom-error');
        if (errorEl && symptomsComplete()) errorEl.textContent = historyProblem();
    }

    function onHistoryChanged(ev) {
        const el = ev && ev.target;
        // "None" is exclusive in both questions: picking it clears the rest,
        // picking anything else clears None.
        if (el && el.dataset && (el.dataset.group === 'allergies' || el.dataset.group === 'past_history') && el.checked) {
            const group = el.dataset.group;
            document.querySelectorAll('input[data-group="' + group + '"]').forEach(function (other) {
                if (other === el) return;
                if (el.value === 'none' || other.value === 'none') other.checked = false;
            });
        }
        syncHistoryDetails();
        updateContinue();
        refreshReview(); // keeps an already-built review step in step with the answers
    }

    function historySummary() {
        const names = { hypertension: 'Hypertension', diabetes: 'Diabetes', asthma: 'Asthma', ptb: 'PTB' };
        if (histChecked('past_history', 'none')) {
            return { conditions: 'None', allergies: historyAllergies() };
        }
        const parts = Object.keys(names).filter(function (k) { return histChecked('past_history', k); }).map(function (k) { return names[k]; });
        if (histChecked('past_history', 'others')) parts.push('Others: ' + histText('history_others_text'));
        return { conditions: parts.join(', '), allergies: historyAllergies() };
    }

    function historyAllergies() {
        if (histChecked('allergies', 'none')) return 'None';
        const a = [];
        if (histChecked('allergies', 'food')) a.push('Food: ' + histText('allergy_food_text'));
        if (histChecked('allergies', 'drug')) a.push('Drug: ' + histText('allergy_drug_text'));
        return a.join('; ');
    }

    function onSymptomsChanged() {
        const checked = getCheckedSymptoms();
        document.getElementById('symptom-error').textContent = '';
        updateContinue();
        resetFrom(2);
        // Progress strip follows the dropdown right away (2026-10-10).
        setSummaryStep(1, checked.length > 0, checked.length ? checked.length + ' selected' : summaryDefaults[1]);
    }

    // ------------------------------------------------------------
    // Section 1 -> 2: checked symptoms -> department match -> auto-
    // assigned doctor -> that doctor's slot grid, all in one call.
    // ------------------------------------------------------------
    async function matchSymptoms() {
        const btn = document.getElementById('continue-btn');
        const errorEl = document.getElementById('symptom-error');
        const symptoms = getCheckedSymptoms();

        errorEl.textContent = '';

        if (symptoms.length === 0) {
            errorEl.textContent = 'Please check at least one symptom that applies to you.';
            return;
        }
        if (historyProblem() !== '') {
            errorEl.textContent = historyProblem();
            return;
        }

        btn.disabled = true;
        btn.textContent = 'Checking...';

        const detailsEl = document.getElementById('symptom_details');
        const notesEl = document.getElementById('patient_notes');
        const data = await postAction('match_symptoms', {
            symptoms: symptoms,
            symptom_details: detailsEl ? detailsEl.value : '',
            patient_notes: notesEl ? notesEl.value : '',
        });

        btn.disabled = false;
        btn.textContent = 'Continue';

        if (!data.success) {
            errorEl.textContent = data.error || 'Something went wrong. Please try again.';
            resetFrom(2);
            return;
        }

        const summaryLabel = (data.matched_labels || []).join(', ');
        setSummaryStep(1, true, summaryLabel.length > 60 ? summaryLabel.slice(0, 60) + '...' : summaryLabel);

        if (data.no_doctors) {
            renderNoDoctorsAvailable(data.message);
            return;
        }

        document.getElementById('doctor_id_input').value = data.doctor_id;
        assignedDoctorName = data.doctor_name;
        setSummaryStep(2, true, 'Dr. ' + assignedDoctorName);

        renderCalendarPicker(data.grid, data.doctor_name);
        setLocked(2, false);
    }

    // Terminal state - no doctors currently available for the matched
    // department (either none exist, or every one is fully booked over
    // the whole booking calendar window). Section 2 is replaced with this
    // message instead of ever unlocking the calendar; section 3 stays
    // locked. The patient can still uncheck/recheck symptoms and try
    // again (e.g. if they checked the wrong box), which is why this
    // doesn't disable the checkboxes themselves.
    function renderNoDoctorsAvailable(message) {
        resetFrom(2);
        document.getElementById('slot-content').innerHTML =
            '<div class="empty-state"><p class="empty-state-text">' + escapeHtml(message || 'No doctors are currently available for this. Please contact the front desk.') + '</p></div>';
        setLocked(2, false);
    }

    // ------------------------------------------------------------
    // Section 2: calendar + time list (2026-10-30). Replaces the old
    // day-columns x time-rows table (renderSlotGrid) and the "When would
    // you like to be seen?" cards. Takes the exact same `data` the table
    // got (days / clinic_hours / booked_slots / server_now) and applies the
    // same availability rules; clicking an available date lists that day's
    // times, clicking a time fills slot_start_input and unlocks section 3.
    // ------------------------------------------------------------
    function minutesToHHMM(total) {
        return String(Math.floor(total / 60)).padStart(2, '0') + ':' + String(total % 60).padStart(2, '0');
    }

    // The divider between Morning and Afternoon. 2026-12-07: "Lunch Break
    // (12:00 PM – 1:00 PM)" with the times from window.GM_LUNCH (written
    // once, includes/slot_grid.php); shown only where clinic_hours really
    // has the gap. Slot length is the smallest step between two times.
    function middayGapLabel(hours) {
        const mins = hours.map(function (h) { const p = h.split(':').map(Number); return p[0] * 60 + p[1]; });
        let step = Infinity;
        for (let i = 1; i < mins.length; i++) if (mins[i] - mins[i - 1] > 0) step = Math.min(step, mins[i] - mins[i - 1]);
        for (let i = 1; i < mins.length; i++) {
            if (mins[i] - mins[i - 1] >= step * 1.5) {
                return 'Lunch Break (' + (window.GM_LUNCH ? window.GM_LUNCH.label : formatHourLabel(minutesToHHMM(mins[i - 1] + step)) + ' – ' + formatHourLabel(minutesToHHMM(mins[i]))) + ')';
            }
        }
        return null;
    }

    function renderCalendarPicker(data, doctorName) {
        const container = document.getElementById('slot-content');
        const serverNow = new Date(data.server_now.replace(' ', 'T'));
        const todayIso = data.server_now.slice(0, 10);
        const dayMap = {};
        data.days.forEach(function (d) { dayMap[d.date] = d; });
        const bookedSet = new Set(data.booked_slots);
        const firstDate = data.days[0].date;
        const lastDate = data.days[data.days.length - 1].date;
        const gapLabel = middayGapLabel(data.clinic_hours);
        let viewYear, viewMonth, selectedDate = null;

        // Same rules the table used: on duty, inside duty hours, not past
        // (30-minute grace), not already booked.
        function slotsFor(day) {
            return data.clinic_hours.map(function (hourStr) {
                const dt = day.date + ' ' + hourStr + ':00';
                const slotTime = new Date(dt.replace(' ', 'T'));
                const within = !(day.start && day.end) || ((hourStr + ':00') >= day.start && (hourStr + ':00') < day.end);
                let state = 'open';
                if (!day.on_duty || day.full || !within) state = 'off';
                else if (serverNow.getTime() >= slotTime.getTime() + 30 * 60 * 1000) state = 'past';
                else if (bookedSet.has(dt)) state = 'booked';
                return { hourStr: hourStr, datetime: dt, state: state };
            });
        }
        function dayStatus(day) {
            if (!day) return { cls: 'is-outside', sub: '', open: 0 };
            if (!day.on_duty) return { cls: 'is-dayoff', sub: 'Day Off', open: 0 };
            if (day.date < todayIso) return { cls: 'is-past', sub: '', open: 0 };
            const open = slotsFor(day).filter(function (x) { return x.state === 'open'; }).length;
            if (open === 0) return { cls: 'is-full', sub: 'Booked', open: 0 };
            return { cls: 'is-open', sub: open + ' open', open: open };
        }
        function firstOpenDate() {
            for (let i = 0; i < data.days.length; i++) if (dayStatus(data.days[i]).open > 0) return data.days[i].date;
            return null;
        }

        const firstOpen = firstOpenDate();
        const startRef = new Date((firstOpen || firstDate) + 'T00:00:00');
        viewYear = startRef.getFullYear();
        viewMonth = startRef.getMonth();

        container.innerHTML =
            '<p class="booking-label">You\'ve been matched with Dr. ' + escapeHtml(doctorName) + '. Choose a date, then a time:</p>' +
            '<div class="cal-legend-top" role="list" aria-label="Legend">' +
                '<span class="legend-item" role="listitem"><span class="legend-dot legend-available"></span>Available</span>' +
                '<span class="legend-item" role="listitem"><span class="legend-dot legend-booked"></span>Booked</span>' +
                '<span class="legend-item" role="listitem"><span class="legend-dot legend-na"></span>Not available</span>' +
                '<span class="legend-item" role="listitem"><span class="legend-dot legend-dayoff"></span>Day Off</span>' +
                '<span class="legend-item" role="listitem"><span class="legend-dot legend-selected"></span>Selected</span>' +
            '</div>' +
            '<div class="cal-picker">' +
                '<div class="cal-box">' +
                    '<div class="cal-nav">' +
                        '<button type="button" class="cal-nav-btn" id="cal-prev" aria-label="Previous month"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M15 18l-6-6 6-6"/></svg></button>' +
                        '<div class="cal-month" id="cal-month" aria-live="polite"></div>' +
                        '<button type="button" class="cal-nav-btn" id="cal-next" aria-label="Next month"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M9 18l6-6-6-6"/></svg></button>' +
                    '</div>' +
                    '<div class="cal-weekdays"><span>Sun</span><span>Mon</span><span>Tue</span><span>Wed</span><span>Thu</span><span>Fri</span><span>Sat</span></div>' +
                    '<div class="cal-grid" id="cal-grid"></div>' +
                    (firstOpen ? '<button type="button" class="cal-next-link" id="cal-jump">Jump to the earliest open date &rarr;</button>' : '') +
                '</div>' +
                '<div class="cal-times" id="cal-times" aria-live="polite"></div>' +
            '</div>' +
            '<p class="slot-selected-label" id="slot-selected-label">No time selected yet.</p>';

        const gridEl = document.getElementById('cal-grid');
        const monthEl = document.getElementById('cal-month');
        const timesEl = document.getElementById('cal-times');

        function drawMonth() {
            monthEl.textContent = new Date(viewYear, viewMonth, 1).toLocaleDateString('en-US', { month: 'long', year: 'numeric' });
            const firstDow = new Date(viewYear, viewMonth, 1).getDay();
            const daysInMonth = new Date(viewYear, viewMonth + 1, 0).getDate();
            let html = '';
            for (let i = 0; i < firstDow; i++) html += '<div class="cal-day is-blank"></div>';
            for (let n = 1; n <= daysInMonth; n++) {
                const iso = viewYear + '-' + String(viewMonth + 1).padStart(2, '0') + '-' + String(n).padStart(2, '0');
                const st = dayStatus(dayMap[iso]);
                const cls = ['cal-day', st.cls];
                if (iso === todayIso) cls.push('is-today');
                if (iso === selectedDate) cls.push('is-selected');
                const clickable = st.cls === 'is-open';
                const label = new Date(iso + 'T00:00:00').toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric' }) +
                    (clickable ? ', ' + st.open + ' times available' : st.cls === 'is-dayoff' ? ', day off' : st.cls === 'is-full' ? ', booked' : ', not available');
                html += '<button type="button" class="' + cls.join(' ') + '" data-date="' + iso + '" aria-label="' + label + '"' +
                    (clickable ? '' : ' disabled') + (iso === selectedDate ? ' aria-pressed="true"' : '') + '>' +
                    '<span class="cal-day-num">' + n + '</span><span class="cal-day-sub">' + st.sub + '</span></button>';
            }
            gridEl.innerHTML = html;
            gridEl.querySelectorAll('.cal-day.is-open').forEach(function (b) {
                b.addEventListener('click', function () { pickDate(b.getAttribute('data-date')); });
            });
            const first = new Date(firstDate + 'T00:00:00'), last = new Date(lastDate + 'T00:00:00');
            document.getElementById('cal-prev').disabled = (viewYear === first.getFullYear() && viewMonth <= first.getMonth()) || viewYear < first.getFullYear();
            document.getElementById('cal-next').disabled = (viewYear === last.getFullYear() && viewMonth >= last.getMonth()) || viewYear > last.getFullYear();
        }

        function drawTimesEmpty() {
            timesEl.innerHTML = '<div class="cal-times-empty">' +
                '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>' +
                '<div><strong style="color:var(--text-dark)">Select a date</strong><br>Available times will show up here.</div></div>';
        }

        function pickDate(iso) {
            selectedDate = iso;
            resetFrom(3); // a new date drops any time picked before (and locks the review step)
            document.getElementById('slot-selected-label').textContent = 'No time selected yet.';
            setSummaryStep(3, false, summaryDefaults[3]);
            drawMonth();
            drawTimes();
        }

        function drawTimes() {
            const day = dayMap[selectedDate];
            const slots = slotsFor(day);
            const open = slots.filter(function (x) { return x.state === 'open'; }).length;
            const am = slots.filter(function (x) { return x.state !== 'off' && parseInt(x.hourStr, 10) < 12; });
            const pm = slots.filter(function (x) { return x.state !== 'off' && parseInt(x.hourStr, 10) >= 12; });
            const heading = new Date(selectedDate + 'T00:00:00').toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric' });
            const btn = function (x) {
                return '<button type="button" class="cal-slot' + (x.state === 'past' ? ' is-past' : '') + '" data-datetime="' + x.datetime + '"' +
                    (x.state === 'open' ? '' : ' disabled title="' + (x.state === 'booked' ? 'Booked' : 'Not available') + '"') + '>' + formatHourLabel(x.hourStr) + '</button>';
            };
            timesEl.innerHTML =
                '<div class="cal-times-head">' + heading + '</div>' +
                '<div class="cal-times-sub">' + open + ' time' + (open === 1 ? '' : 's') + ' open &middot; Dr. ' + escapeHtml(doctorName) + '</div>' +
                (am.length ? '<div class="cal-period">Morning</div><div class="cal-slots">' + am.map(btn).join('') + '</div>' : '') +
                (am.length && pm.length && gapLabel ? '<div class="cal-lunch">' + escapeHtml(gapLabel) + '</div>' : '') +
                (pm.length ? '<div class="cal-period">Afternoon</div><div class="cal-slots">' + pm.map(btn).join('') + '</div>' : '');
            timesEl.querySelectorAll('.cal-slot:not(:disabled)').forEach(function (b) {
                b.addEventListener('click', function () { pickSlot(b); });
            });
        }

        function pickSlot(b) {
            timesEl.querySelectorAll('.cal-slot').forEach(function (x) { x.classList.remove('is-selected'); });
            b.classList.add('is-selected');
            const datetime = b.getAttribute('data-datetime');
            document.getElementById('slot_start_input').value = datetime;
            const d = new Date(datetime.replace(' ', 'T'));
            const label = d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' }) +
                ' at ' + d.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
            document.getElementById('slot-selected-label').textContent = 'Selected: ' + label;
            selectSlot(datetime, label);
        }

        document.getElementById('cal-prev').addEventListener('click', function () {
            viewMonth--; if (viewMonth < 0) { viewMonth = 11; viewYear--; } drawMonth();
        });
        document.getElementById('cal-next').addEventListener('click', function () {
            viewMonth++; if (viewMonth > 11) { viewMonth = 0; viewYear++; } drawMonth();
        });
        const jump = document.getElementById('cal-jump');
        if (jump) jump.addEventListener('click', function () {
            const f = new Date(firstOpen + 'T00:00:00');
            viewYear = f.getFullYear(); viewMonth = f.getMonth();
            pickDate(firstOpen);
        });

        drawMonth();
        drawTimesEmpty();
    }

    // ------------------------------------------------------------
    // Section 2 -> 3: selected slot -> review & confirm
    // ------------------------------------------------------------
    function selectSlot(datetime, label) {
        currentSlot = { datetime: datetime, label: label };
        renderReview(true);
    }

    // Rebuilds the review step after a history edit, without scrolling.
    function refreshReview() {
        if (currentSlot && document.getElementById('slot_start_input').value) renderReview(false);
    }

    function renderReview(scroll) {
        const label = currentSlot.label;
        const container = document.getElementById('review-content');
        const patientName = document.body.getAttribute('data-patient-name') || '';
        const symptomLabels = Array.from(document.querySelectorAll('input[name="symptoms[]"]:checked')).map(function (el) {
            return el.dataset.label || el.parentElement.querySelector('span').textContent;
        });
        const detailsVal = (document.getElementById('symptom_details') || {}).value || '';
        const notesVal = (document.getElementById('patient_notes') || {}).value || '';
        const detailsShown = window.SymptomPicker && window.SymptomPicker.needsDetails();
        const hasHistory = !!document.getElementById('history-block');
        const hist = hasHistory ? historySummary() : null;
        setSummaryStep(3, true, label);

        container.innerHTML =
            '<p class="booking-label">Please review your appointment details:</p>' +
            '<div class="confirmation-summary">' +
            '<div class="confirmation-row"><span class="confirmation-key">Patient</span><span class="confirmation-value">' + escapeHtml(patientName) + '</span></div>' +
            '<div class="confirmation-row"><span class="confirmation-key">Reason for visit</span><span class="confirmation-value">' + escapeHtml(symptomLabels.join(', ')) + '</span></div>' +
            (detailsShown && detailsVal.trim() ? '<div class="confirmation-row"><span class="confirmation-key">Your description</span><span class="confirmation-value">' + escapeHtml(detailsVal.trim()) + '</span></div>' : '') +
            (notesVal.trim() ? '<div class="confirmation-row"><span class="confirmation-key">For the doctor</span><span class="confirmation-value">' + escapeHtml(notesVal.trim()) + '</span></div>' : '') +
            (hist ? '<div class="confirmation-row"><span class="confirmation-key">Past medical history</span><span class="confirmation-value">' + escapeHtml(hist.conditions) + '</span></div>' : '') +
            (hist ? '<div class="confirmation-row"><span class="confirmation-key">Allergies</span><span class="confirmation-value">' + escapeHtml(hist.allergies) + '</span></div>' : '') +
            '<div class="confirmation-row"><span class="confirmation-key">Doctor</span><span class="confirmation-value">Dr. ' + escapeHtml(assignedDoctorName || '') + '</span></div>' +
            '<div class="confirmation-row"><span class="confirmation-key">Date &amp; Time</span><span class="confirmation-value">' + escapeHtml(label) + '</span></div>' +
            '</div>' +
            '<div class="policy-notice">' +
            'Please arrive on time. If you\'re more than <strong>15 minutes late</strong>, your slot may be given to a walk-in patient and marked as a no-show. ' +
            'After <strong>3 no-shows</strong>, your account will be temporarily blocked.' +
            '</div>' +
            '<button type="submit" class="btn btn-primary">Confirm Booking</button>';

        setLocked(3, false);
        if (scroll) container.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }

    // FIXED 2026-08-09: clinic_hours are "HH:MM" strings (per-department
    // slot durations aren't always a clean 60 minutes), so this needs to
    // split on ':' rather than treat the value as a plain hour integer.
    function formatHourLabel(hourStr) {
        const [h, m] = hourStr.split(':').map(Number);
        const d = new Date();
        d.setHours(h, m, 0, 0);
        return d.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
    }

    function escapeHtml(str) {
        const div = document.createElement('div');
        div.textContent = String(str == null ? '' : str);
        return div.innerHTML;
    }

    document.addEventListener('DOMContentLoaded', function () {
        // Pre-filled history (saved last time / kept after a failed submit):
        // show the "Please specify" boxes that already have an answer.
        syncHistoryDetails();
        updateContinue();
        // Typing the description only re-checks Continue - the match
        // itself doesn't depend on the words.
        document.addEventListener('symptoms:updated', updateContinue);
    });

    return {
        onSymptomsChanged: onSymptomsChanged,
        onHistoryChanged: onHistoryChanged,
        matchSymptoms: matchSymptoms,
    };
})();
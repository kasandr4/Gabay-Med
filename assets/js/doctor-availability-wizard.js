// assets/js/doctor-availability-wizard.js
// GabayMed - Doctor Portal: My Schedule > Update Availability (2026-10-10).
//
// One guided window instead of the old availability modal + separate
// "Needs Follow-Up" table + reschedule / bulk reschedule modals:
//   1. When & why      - dates, status, hours, reason; live count of
//                         patients it would affect (preview_override_impact)
//   2. Affected patients - per patient: Move (system-suggested slot, the
//                         doctor may pick another open slot), Cancel (the
//                         patient sees the reason) or Later
//   3. Review & confirm - nothing is saved until Confirm
//                         (apply_availability_plan)
// "Resolve now" (the reminder at the top) opens straight at step 2 for
// patients from leave that was saved earlier.
// Patients never choose the new time themselves - they're only told it -
// so two patients can't end up in the same slot.
// Replaces doctor-my-schedule-overrides.js, doctor-schedule-reschedule.js
// and doctor-bulk-reschedule.js on this page.

(function () {
    'use strict';

    const backdrop = document.getElementById('awBackdrop');
    if (!backdrop) return;

    const csrfToken = window.msCsrfToken || '';
    const todayDate = window.msTodayDate || '';
    const $ = (id) => document.getElementById(id);

    const STATUS_LABELS = {
        emergency_leave: 'Emergency leave',
        half_day: 'Half day',
        training: 'Training',
        meeting: 'Meeting',
        unavailable: 'Unavailable',
        available: 'Changed hours',
    };
    const STATUSES_WITH_HOURS = ['available', 'half_day', 'training', 'meeting'];
    const DEFAULT_CANCEL_REASON = 'The doctor is not available on this day.';

    const els = {
        title: $('awTitle'), error: $('awError'), steps: $('awSteps'),
        from: $('awFrom'), to: $('awTo'), chips: $('awStatusChips'),
        hours: $('awHours'), start: $('awStart'), end: $('awEnd'),
        startLabel: $('awStartLabel'), endLabel: $('awEndLabel'),
        reason: $('awReason'), notes: $('awNotes'), impact: $('awImpact'),
        rows: $('awRows'), rowsHint: $('awRowsHint'), autoAll: $('awAutoAll'),
        summary: $('awSummary'), summaryList: $('awSummaryList'), whatHappens: $('awWhatHappens'),
        done: $('awDone'), back: $('awBack'), later: $('awLater'), next: $('awNext'), close: $('awClose'),
    };

    const state = {
        mode: 'plan',      // 'plan' = new leave, 'resolve' = leave saved earlier
        step: 1,
        status: 'emergency_leave',
        impactCount: 0,
        plan: null,        // plan_availability response
        decisions: {},     // appointment_id -> {action, slot, cancel_reason}
        busy: false,
        dirty: false,
    };
    let previewToken = 0;

    /* ------------------------------ helpers ------------------------------ */

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    }

    function fmtDate(iso) {
        const d = new Date(iso + 'T00:00:00');
        return d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' });
    }

    function rangeLabel() {
        const f = els.from.value, t = els.to.value;
        return (!t || t === f) ? fmtDate(f) : fmtDate(f) + ' – ' + fmtDate(t);
    }

    function slotLabel(value) {
        const d = new Date(value.replace(' ', 'T'));
        return d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' }) + ' · ' +
            d.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
    }

    function showError(msg) {
        els.error.textContent = msg || '';
        els.error.hidden = !msg;
    }

    function showToast(message) {
        let host = $('msToastHost');
        if (!host) {
            host = document.createElement('div');
            host.className = 'ds-toast-host';
            host.id = 'msToastHost';
            document.body.appendChild(host);
        }
        const toast = document.createElement('div');
        toast.className = 'ds-toast';
        toast.textContent = message;
        host.appendChild(toast);
        requestAnimationFrame(() => toast.classList.add('ds-toast-show'));
        setTimeout(() => { toast.classList.remove('ds-toast-show'); setTimeout(() => toast.remove(), 250); }, 3200);
    }

    async function postAction(action, fields) {
        const body = new URLSearchParams({ action, csrf_token: csrfToken, ...fields });
        const res = await fetch('my-schedule-actions.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body,
        });
        let data;
        try { data = await res.json(); } catch (e) { throw new Error('Unexpected response from the server. Please try again.'); }
        if (!res.ok || !data.success) throw new Error(data.error || 'Something went wrong. Please try again.');
        return data;
    }

    function overrideFields() {
        const withHours = STATUSES_WITH_HOURS.includes(state.status);
        return {
            date_from: els.from.value,
            date_to: els.to.value || els.from.value,
            status: state.status,
            start_time: withHours ? els.start.value : '',
            end_time: withHours ? els.end.value : '',
            reason: els.reason.value.trim(),
            notes: els.notes.value.trim(),
        };
    }

    /* ------------------------------ step 1 ------------------------------ */

    function setStatus(status) {
        state.status = status;
        els.chips.querySelectorAll('.aw-chip').forEach((c) => c.classList.toggle('is-on', c.dataset.status === status));
        const withHours = STATUSES_WITH_HOURS.includes(status);
        els.hours.hidden = !withHours;
        if (status === 'half_day') { els.startLabel.textContent = "I'll be in from"; els.endLabel.textContent = 'Until'; }
        else if (status === 'available') { els.startLabel.textContent = 'Start time'; els.endLabel.textContent = 'End time'; }
        else { els.startLabel.textContent = 'Starts'; els.endLabel.textContent = 'Ends'; }
        refreshImpact();
    }

    function validateStep1() {
        const f = els.from.value, t = els.to.value;
        if (!f) return 'Please choose a date.';
        if (todayDate && f < todayDate) return "You can't change availability for a past date.";
        if (t && t < f) return '"To" can\'t be before "From".';
        if (t && (new Date(t) - new Date(f)) / 86400000 + 1 > 31) return 'Please keep it to 31 days or less at a time.';
        if (STATUSES_WITH_HOURS.includes(state.status)) {
            if (!els.start.value || !els.end.value) return 'Please set the start and end time.';
            if (els.end.value <= els.start.value) return 'The end time must be later than the start time.';
        }
        return '';
    }

    async function refreshImpact() {
        if (state.mode !== 'plan' || !els.from.value) return;
        const f = overrideFields();
        const myToken = ++previewToken;
        try {
            const data = await postAction('preview_override_impact', {
                override_date: f.date_from, override_date_to: f.date_to,
                status: f.status, start_time: f.start_time, end_time: f.end_time,
            });
            if (myToken !== previewToken) return;
            state.impactCount = data.count || 0;
        } catch (e) {
            if (myToken !== previewToken) return;
            state.impactCount = 0;
        }
        renderImpact();
        renderFooter();
    }

    function renderImpact() {
        const n = state.impactCount;
        els.impact.hidden = false;
        if (n > 0) {
            els.impact.className = 'aw-impact aw-impact-warn';
            els.impact.innerHTML = `<b>${n} patient${n === 1 ? ' is' : 's are'}</b> booked during ${esc(rangeLabel())}. You'll choose what happens to ${n === 1 ? 'them' : 'each of them'} in the next step.`;
        } else {
            els.impact.className = 'aw-impact aw-impact-ok';
            els.impact.innerHTML = `No patients are booked at the affected times on ${esc(rangeLabel())}.`;
        }
    }

    async function loadExisting(dateStr) {
        els.title.textContent = 'Update Availability';
        try {
            const data = await postAction('get_override', { override_date: dateStr });
            if (data.status && data.status !== 'no_change') {
                els.title.textContent = 'Edit Availability';
                els.start.value = data.start ? data.start.slice(0, 5) : '';
                els.end.value = data.end ? data.end.slice(0, 5) : '';
                els.reason.value = data.reason || '';
                els.notes.value = data.notes || '';
                if (STATUS_LABELS[data.status]) { setStatus(data.status); return; }
            }
        } catch (e) { /* keep defaults */ }
        refreshImpact();
    }

    /* ------------------------------ step 2 ------------------------------ */

    function openDays() { return (state.plan && state.plan.open_days) || []; }

    function dayOf(slot) { return slot ? slot.slice(0, 10) : ''; }

    function renderRows() {
        if (!state.plan) return; // still loading
        const appts = state.plan.appointments;
        if (!appts.length) {
            els.rows.innerHTML = '<tr><td colspan="4" class="aw-empty">No patients to handle.</td></tr>';
            els.rowsHint.textContent = '';
            els.autoAll.hidden = true;
            return;
        }
        els.autoAll.hidden = false;

        // Slots + per-day counts already used by the OTHER moving rows -
        // so the dropdowns never offer the same slot twice or overfill a day.
        const used = {};
        const perDay = {};
        appts.forEach((a) => {
            const d = state.decisions[a.appointment_id];
            if (d.action === 'move' && d.slot) {
                used[d.slot] = a.appointment_id;
                perDay[dayOf(d.slot)] = (perDay[dayOf(d.slot)] || 0) + 1;
            }
        });

        const days = openDays();
        els.rows.innerHTML = appts.map((a) => {
            const d = state.decisions[a.appointment_id];
            const id = a.appointment_id;
            const seg = ['move', 'cancel', 'later'].map((v) =>
                `<button type="button" data-id="${id}" data-act="${v}" class="${d.action === v ? 'is-on' : ''}" ${v === 'move' && !days.length ? 'disabled' : ''}>${v === 'move' ? 'Move' : v === 'cancel' ? 'Cancel' : 'Later'}</button>`
            ).join('');

            let cell;
            if (d.action === 'move') {
                const mine = dayOf(d.slot);
                const groups = days.map((day) => {
                    const othersThatDay = (perDay[day.date] || 0) - (mine === day.date ? 1 : 0);
                    const dayFull = day.capacity !== null && othersThatDay >= day.capacity;
                    const opts = day.slots.map((s) => {
                        const takenByOther = used[s.value] && used[s.value] !== id;
                        const isSel = d.slot === s.value;
                        const off = !isSel && (takenByOther || dayFull);
                        return `<option value="${s.value}" ${isSel ? 'selected' : ''} ${off ? 'disabled' : ''}>${esc(day.label)} · ${esc(s.label)}${takenByOther ? ' (picked for another patient)' : ''}</option>`;
                    }).join('');
                    return `<optgroup label="${esc(day.label)}${dayFull ? ' - full' : ''}">${opts}</optgroup>`;
                }).join('');
                const isSuggested = d.slot && d.slot === a.suggested;
                cell = `<select class="aw-slot-select" data-id="${id}">${d.slot ? '' : '<option value="" selected>Pick a time…</option>'}${groups}</select>` +
                    (isSuggested ? '<small class="aw-tag">Suggested</small>' : '');
            } else if (d.action === 'cancel') {
                cell = `<input type="text" class="aw-cancel-reason" data-id="${id}" maxlength="500" value="${esc(d.cancel_reason)}" placeholder="Reason the patient will see">`;
            } else {
                cell = '<small class="aw-muted">Stays booked and in the reminder on My Schedule.</small>';
            }

            return `<tr>
                <td><b>${esc(a.patient_name)}</b><small>${esc(a.phone || '—')}</small></td>
                <td>${esc(a.slot_label)}</td>
                <td><div class="aw-seg">${seg}</div></td>
                <td>${cell}</td>
            </tr>`;
        }).join('');

        const look = state.plan.lookahead_days || 15;
        els.rowsHint.textContent = days.length
            ? `Times shown are your open slots in the next ${look} days (on duty, not taken, within each day's patient limit). Cancelling needs a reason - the patient sees it.`
            : `You have no open slots in the next ${look} days, so patients can't be moved yet. Cancel them, or choose Later and move them once your schedule opens up.`;
    }

    function autoPickAll() {
        state.plan.appointments.forEach((a) => {
            state.decisions[a.appointment_id] = {
                action: a.suggested ? 'move' : 'later',
                slot: a.suggested || '',
                cancel_reason: state.decisions[a.appointment_id]?.cancel_reason || DEFAULT_CANCEL_REASON,
            };
        });
        state.dirty = true;
        renderRows();
    }

    els.rows.addEventListener('click', (e) => {
        const btn = e.target.closest('.aw-seg button');
        if (!btn) return;
        const id = btn.dataset.id;
        const d = state.decisions[id];
        d.action = btn.dataset.act;
        if (d.action === 'move' && !d.slot) {
            // Give it its suggestion back if nobody else took it meanwhile.
            const a = state.plan.appointments.find((x) => String(x.appointment_id) === String(id));
            const taken = Object.entries(state.decisions).some(([k, v]) => k !== String(id) && v.action === 'move' && v.slot === a.suggested);
            if (a.suggested && !taken) d.slot = a.suggested;
        }
        state.dirty = true;
        renderRows();
    });
    els.rows.addEventListener('change', (e) => {
        if (e.target.classList.contains('aw-slot-select')) {
            state.decisions[e.target.dataset.id].slot = e.target.value;
            state.dirty = true;
            renderRows();
        }
    });
    els.rows.addEventListener('input', (e) => {
        if (e.target.classList.contains('aw-cancel-reason')) {
            state.decisions[e.target.dataset.id].cancel_reason = e.target.value;
        }
    });
    els.autoAll.addEventListener('click', autoPickAll);

    function validateStep2() {
        for (const a of state.plan.appointments) {
            const d = state.decisions[a.appointment_id];
            if (d.action === 'move' && !d.slot) return `Please pick a new time for ${a.patient_name}.`;
            if (d.action === 'cancel' && !d.cancel_reason.trim()) return `Please give a reason for cancelling ${a.patient_name}'s appointment - they will see it.`;
        }
        return '';
    }

    async function loadPlan() {
        const fields = state.mode === 'plan' ? { mode: 'plan', ...overrideFields() } : { mode: 'resolve' };
        const data = await postAction('plan_availability', fields);
        state.plan = data;
        state.decisions = {};
        data.appointments.forEach((a) => {
            state.decisions[a.appointment_id] = {
                action: a.suggested ? 'move' : 'later',
                slot: a.suggested || '',
                cancel_reason: DEFAULT_CANCEL_REASON,
            };
        });
    }

    /* ------------------------------ step 3 ------------------------------ */

    function counts() {
        const c = { move: 0, cancel: 0, later: 0 };
        (state.plan ? state.plan.appointments : []).forEach((a) => { c[state.decisions[a.appointment_id].action]++; });
        return c;
    }

    function renderReview() {
        const c = counts();
        const cards = [];
        if (state.mode === 'plan') {
            cards.push(`<div><b>${esc(rangeLabel())}</b><span>${esc(STATUS_LABELS[state.status])}${STATUSES_WITH_HOURS.includes(state.status) ? ' · ' + esc(els.start.value) + '–' + esc(els.end.value) : ''}</span></div>`);
        }
        cards.push(`<div><b>${c.move}</b><span>Patient${c.move === 1 ? '' : 's'} moved</span></div>`);
        cards.push(`<div><b>${c.cancel}</b><span>Cancelled</span></div>`);
        cards.push(`<div><b>${c.later}</b><span>Left for later</span></div>`);
        els.summary.innerHTML = cards.join('');
        els.summary.style.setProperty('--aw-cols', cards.length);

        const appts = state.plan ? state.plan.appointments : [];
        els.summaryList.innerHTML = appts.length ? appts.map((a) => {
            const d = state.decisions[a.appointment_id];
            if (d.action === 'move') return `<li><b>${esc(a.patient_name)}</b>: ${esc(a.slot_label)} → <b class="aw-new">${esc(slotLabel(d.slot))}</b></li>`;
            if (d.action === 'cancel') return `<li><b>${esc(a.patient_name)}</b>: ${esc(a.slot_label)} cancelled - "${esc(d.cancel_reason.trim())}"</li>`;
            return `<li><b>${esc(a.patient_name)}</b>: ${esc(a.slot_label)} left for later</li>`;
        }).join('') : '<li>No patients are affected.</li>';

        const notes = [];
        if (state.mode === 'plan') {
            notes.push(state.status === 'available'
                ? `Patients can book you only within the new hours on ${esc(rangeLabel())}.`
                : `Patients can no longer book you at the affected times on ${esc(rangeLabel())}.`);
        }
        if (c.move) notes.push('Moved patients get a notification with their new time. They don\'t need to pick a time themselves.');
        if (c.cancel) notes.push('Cancelled patients get a notification with your reason and are asked to book again.');
        if (c.later) notes.push(state.mode === 'plan'
            ? 'Patients left for later are told not to come at the old time and that their new schedule will follow. They stay in the reminder at the top of My Schedule until you move them.'
            : 'Patients left for later stay in the reminder at the top of My Schedule.');
        if (c.move) notes.push('Every move is saved in the Reschedule History.');
        notes.push('Nothing is saved until you confirm. Close this window and nothing changes.');
        els.whatHappens.innerHTML = notes.map((n) => `<li>${n}</li>`).join('');
    }

    async function applyPlan(laterOnly) {
        if (state.busy) return;
        state.busy = true;
        els.next.disabled = true;
        els.later.disabled = true;
        showError('');
        try {
            const decisions = laterOnly ? [] : (state.plan ? state.plan.appointments : []).map((a) => {
                const d = state.decisions[a.appointment_id];
                return { appointment_id: a.appointment_id, action: d.action, slot_start: d.slot, cancel_reason: d.cancel_reason.trim() };
            });
            const fields = { mode: state.mode, decisions: JSON.stringify(decisions) };
            if (state.mode === 'plan') Object.assign(fields, overrideFields());
            const res = await postAction('apply_availability_plan', fields);
            state.dirty = false;
            renderDone(res);
        } catch (err) {
            showError(err.message);
        } finally {
            state.busy = false;
            els.next.disabled = false;
            els.later.disabled = false;
        }
    }

    function renderDone(res) {
        const parts = [];
        if (state.mode === 'plan') parts.push(`<p class="aw-done-title">Your availability for ${esc(rangeLabel())} is saved.</p>`);
        else parts.push('<p class="aw-done-title">Done.</p>');
        const line = (arr, fn) => arr.map(fn).join('');
        if (res.moved.length) parts.push(`<p><b>${res.moved.length} moved</b> - each patient was sent their new time.</p><ul class="aw-list">${line(res.moved, (m) => `<li>${esc(m.patient_name)}: ${esc(m.from)} → <b class="aw-new">${esc(m.to)}</b></li>`)}</ul>`);
        if (res.cancelled.length) parts.push(`<p><b>${res.cancelled.length} cancelled</b> - the patients were told why.</p>`);
        if (res.later.length) parts.push(`<p><b>${res.later.length} left for later</b> - they're in the reminder at the top of My Schedule.</p>`);
        if (res.failed.length) parts.push(`<div class="aw-impact aw-impact-warn"><b>${res.failed.length} couldn't be done</b> and still need your action:<ul class="aw-list">${line(res.failed, (f) => `<li>${esc(f.patient_name)} (${esc(f.from)}): ${esc(f.error)}</li>`)}</ul></div>`);
        els.done.innerHTML = parts.join('');
        state.step = 'done';
        render();
    }

    /* ------------------------------ navigation ------------------------------ */

    function renderFooter() {
        const s = state.step;
        els.back.style.visibility = (s === 2 && state.mode === 'plan') || s === 3 ? 'visible' : 'hidden';
        els.later.hidden = !(s === 1 && state.impactCount > 0);
        if (s === 'done') els.next.textContent = 'Done';
        else if (s === 3) els.next.textContent = 'Confirm';
        else if (s === 1 && state.impactCount === 0) els.next.textContent = 'Next: Review';
        else els.next.textContent = 'Next';
    }

    function render() {
        backdrop.querySelectorAll('[data-panel]').forEach((p) => { p.hidden = String(p.dataset.panel) !== String(state.step); });
        const cur = state.step === 'done' ? 4 : state.step;
        els.steps.querySelectorAll('li').forEach((li) => {
            const n = Number(li.dataset.step);
            li.className = n === cur ? 'is-current' : (n < cur ? 'is-done' : '');
            if (n === 1) li.querySelector('span').textContent = state.mode === 'resolve' ? 'Leave already saved' : 'When & why';
        });
        if (state.step === 2) renderRows();
        if (state.step === 3) renderReview();
        renderFooter();
    }

    async function goNext() {
        showError('');
        if (state.step === 'done') { window.location.reload(); return; }
        if (state.step === 1) {
            const err = validateStep1();
            if (err) { showError(err); return; }
            els.next.disabled = true;
            try {
                await loadPlan();
            } catch (e) {
                showError(e.message);
                return;
            } finally {
                els.next.disabled = false;
            }
            state.step = state.plan.appointments.length ? 2 : 3;
            render();
            return;
        }
        if (state.step === 2) {
            const err = validateStep2();
            if (err) { showError(err); return; }
            state.step = 3;
            render();
            return;
        }
        if (state.step === 3) applyPlan(false);
    }

    function goBack() {
        showError('');
        if (state.step === 3) state.step = (state.plan && state.plan.appointments.length) ? 2 : (state.mode === 'plan' ? 1 : 2);
        else if (state.step === 2 && state.mode === 'plan') state.step = 1;
        render();
    }

    function openWizard(opts) {
        state.mode = opts.mode;
        state.plan = null;
        state.decisions = {};
        state.impactCount = 0;
        state.dirty = false;
        showError('');
        document.body.classList.add('modal-open');
        backdrop.hidden = false;

        if (opts.mode === 'resolve') {
            els.title.textContent = 'Move or cancel booked patients';
            state.step = 2;
            els.rows.innerHTML = '<tr><td colspan="4" class="aw-empty">Finding open slots…</td></tr>';
            render();
            loadPlan().then(render).catch((e) => showError(e.message));
            return;
        }

        const d = opts.date || todayDate;
        els.from.value = d;
        els.from.min = todayDate;
        els.to.value = '';
        els.to.min = d;
        els.start.value = '';
        els.end.value = '';
        els.reason.value = '';
        els.notes.value = '';
        els.impact.hidden = true;
        state.step = 1;
        setStatus('emergency_leave');
        render();
        loadExisting(d);
    }

    function closeWizard() {
        if (state.step === 'done') { window.location.reload(); return; }
        if (state.dirty && !window.confirm('Close without saving? None of your changes will be applied.')) return;
        backdrop.hidden = true;
        document.body.classList.remove('modal-open');
    }

    /* ------------------------------ wiring ------------------------------ */

    els.chips.addEventListener('click', (e) => {
        const chip = e.target.closest('.aw-chip');
        if (chip) { setStatus(chip.dataset.status); state.dirty = true; }
    });
    els.from.addEventListener('change', () => {
        if (els.from.value) {
            els.to.min = els.from.value;
            if (els.to.value && els.to.value < els.from.value) els.to.value = '';
            loadExisting(els.from.value);
        }
        state.dirty = true;
    });
    [els.to, els.start, els.end].forEach((el) => el.addEventListener('change', () => { state.dirty = true; refreshImpact(); }));
    [els.reason, els.notes].forEach((el) => el.addEventListener('input', () => { state.dirty = true; }));

    els.next.addEventListener('click', goNext);
    els.back.addEventListener('click', goBack);
    els.later.addEventListener('click', () => {
        const err = validateStep1();
        if (err) { showError(err); return; }
        state.plan = null;
        applyPlan(true);
    });
    els.close.addEventListener('click', closeWizard);
    backdrop.addEventListener('click', (e) => { if (e.target === backdrop) closeWizard(); });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !backdrop.hidden) closeWizard(); });

    const headerBtn = $('msOpenModalBtn');
    if (headerBtn) headerBtn.addEventListener('click', () => openWizard({ mode: 'plan', date: null }));
    document.querySelectorAll('.my-schedule-avail-btn').forEach((btn) => {
        btn.addEventListener('click', () => openWizard({ mode: 'plan', date: btn.dataset.date }));
    });
    const resolveBtn = $('awResolveBtn');
    if (resolveBtn) resolveBtn.addEventListener('click', () => openWizard({ mode: 'resolve' }));

    // Per-day "Reset" (kept from the old page): back to the weekly schedule.
    document.querySelectorAll('.my-schedule-reset-btn').forEach((btn) => {
        btn.addEventListener('click', async () => {
            if (btn.disabled) return;
            if (!window.confirm('Remove this change? The date goes back to your usual weekly schedule.')) return;
            btn.disabled = true;
            try {
                await postAction('delete_override', { override_date: btn.dataset.date });
                window.location.reload();
            } catch (err) {
                showToast(err.message);
                btn.disabled = false;
            }
        });
    });

    window.addEventListener('beforeunload', (e) => {
        if (!backdrop.hidden && state.dirty) { e.preventDefault(); e.returnValue = ''; }
    });
})();
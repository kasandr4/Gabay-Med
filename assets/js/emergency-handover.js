/* assets/js/emergency-handover.js
   "I can't attend today" / "Report emergency for this doctor" (2026-12-12,
   includes/doctor_emergency.php, draft docs/doctor-substitution-draft.html).
   A 3-step window: 1 When (+ reason), 2 Patients (hand over / reschedule /
   cancel per row, worked out by the server every time something changes),
   3 Confirm. Any button with [data-emergency] opens it:
     data-endpoint   doctor/staff/admin emergency-actions.php
     data-doctor-id  the doctor (ignored by the doctor's own endpoint)
     data-csrf       the CSRF token
   After Confirm the page reloads. Every value is put in with textContent. */
(function () {
    'use strict';

    function el(tag, attrs, kids) {
        var e = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) {
            var v = attrs[k];
            if (v === null || v === undefined || v === false) return;
            if (k === 'text') e.textContent = v;
            else if (k === 'class') e.className = v;
            else if (k.slice(0, 2) === 'on') e.addEventListener(k.slice(2), v);
            else e.setAttribute(k, v === true ? '' : v);
        });
        (kids || []).forEach(function (c) {
            if (c === null || c === undefined || c === false) return;
            e.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
        });
        return e;
    }

    var S = null; // state of the open window

    function post(data) {
        var fd = new FormData();
        fd.append('csrf_token', S.csrf);
        fd.append('doctor_id', S.doctorId);
        // The date comes from 'start' (the server's today); after that every
        // call carries it, so a window left open past midnight is refused.
        if (S.date) fd.append('date', S.date);
        Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
        return fetch(S.endpoint, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The server did not answer properly.' }; }); })
            .catch(function () { return { ok: false, error: 'Could not reach the server. Check the connection and try again.' }; });
    }

    function initials(name) {
        var p = name.replace(/^Dr\.\s*/, '').trim().split(/\s+/);
        return ((p[0] || '')[0] || '') + ((p[p.length - 1] || '')[0] || '');
    }

    function open(btn) {
        S = {
            endpoint: btn.getAttribute('data-endpoint'),
            doctorId: btn.getAttribute('data-doctor-id') || '',
            csrf: btn.getAttribute('data-csrf') || '',
            opener: btn, step: 1, scope: 'from_now', reason: 'personal', reasonText: '',
            choices: {}, plan: null, busy: false
        };
        var ov = el('div', { class: 'eh-ov', role: 'presentation' });
        var box = el('div', { class: 'eh-box', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'ehTitle' });
        ov.appendChild(box);
        ov.addEventListener('mousedown', function (e) { if (e.target === ov) close(); });
        ov.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { e.preventDefault(); close(); }
            if (e.key === 'Tab') {
                var f = Array.prototype.filter.call(box.querySelectorAll('button, select, input, textarea, [href]'), function (x) { return !x.disabled && x.offsetParent !== null; });
                if (!f.length) return;
                var i = f.indexOf(document.activeElement);
                if (e.shiftKey && i <= 0) { e.preventDefault(); f[f.length - 1].focus(); }
                else if (!e.shiftKey && i === f.length - 1) { e.preventDefault(); f[0].focus(); }
            }
        });
        document.body.appendChild(ov);
        document.documentElement.classList.add('eh-open');
        S.ov = ov;
        S.box = box;
        box.appendChild(el('p', { class: 'eh-load', text: 'Loading…' }));
        post({ action: 'start' }).then(function (r) {
            if (!S) return;
            if (!r.ok) { return fatal(r.error || 'Something went wrong.'); }
            S.start = r;
            S.date = r.date;
            render();
        });
    }

    function close() {
        if (!S) return;
        S.ov.remove();
        document.documentElement.classList.remove('eh-open');
        if (S.opener && document.contains(S.opener)) S.opener.focus();
        S = null;
    }

    function fatal(msg) {
        S.box.textContent = '';
        S.box.appendChild(el('div', { class: 'eh-head' }, [el('h2', { id: 'ehTitle', text: 'Report an emergency' }), el('button', { type: 'button', class: 'eh-x', 'aria-label': 'Close', onclick: close, text: '✕' })]));
        S.box.appendChild(el('div', { class: 'eh-note eh-red', role: 'alert', text: msg }));
        S.box.appendChild(el('div', { class: 'eh-acts' }, [el('span'), el('button', { type: 'button', class: 'eh-btn', onclick: close, text: 'Close' })]));
        S.box.querySelector('.eh-x').focus();
    }

    function head() {
        var st = S.start, d = st.doctor;
        var title = st.self ? "I can't attend today" : 'Report emergency for ' + d.name;
        var wrap = el('div', { class: 'eh-head' }, [
            el('div', null, [
                el('h2', { id: 'ehTitle', text: title }),
                el('div', { class: 'eh-sub', text: d.name + ' · ' + d.department + ' · ' + st.date_label + ' · now ' + st.now_label })
            ]),
            el('button', { type: 'button', class: 'eh-x', 'aria-label': 'Close', onclick: close, text: '✕' })
        ]);
        var steps = el('ol', { class: 'eh-steps', 'aria-label': 'Steps' });
        ['When', 'Patients', 'Confirm'].forEach(function (t, i) {
            var n = i + 1;
            steps.appendChild(el('li', { class: 'eh-st' + (n === S.step ? ' on' : '') + (n < S.step ? ' done' : ''), 'aria-current': n === S.step ? 'step' : null }, [el('i', { text: n < S.step ? '✓' : String(n) }), t]));
        });
        return [wrap, steps];
    }

    function render() {
        var box = S.box;
        box.textContent = '';
        head().forEach(function (x) { box.appendChild(x); });
        var body = el('div', { class: 'eh-body' });
        box.appendChild(body);
        if (!S.start.can_report) {
            body.appendChild(el('div', { class: 'eh-note eh-warn', role: 'alert', text: S.start.why_not }));
            box.appendChild(el('div', { class: 'eh-acts' }, [el('span'), el('button', { type: 'button', class: 'eh-btn', onclick: close, text: 'Close' })]));
            return;
        }
        if (S.step === 1) step1(body);
        else if (S.step === 2) step2(body);
        else step3(body);
        var first = box.querySelector('input:checked, select, button.eh-btn-p');
        (first || box.querySelector('.eh-x')).focus();
    }

    // ---- step 1: when + reason
    function step1(body) {
        var st = S.start;
        body.appendChild(el('div', { class: 'eh-l', id: 'ehWhenL', text: 'Which part of today' }));
        var opts = el('div', { class: 'eh-opt', role: 'radiogroup', 'aria-labelledby': 'ehWhenL' });
        Object.keys(st.scopes).forEach(function (k) {
            var s = st.scopes[k];
            var input = el('input', { type: 'radio', name: 'ehScope', value: k, onchange: function () { S.scope = k; S.choices = {}; } });
            if (S.scope === k) input.checked = true;
            opts.appendChild(el('label', null, [input, el('span', null, [el('b', { text: s.label }), el('small', { text: s.hint })])]));
        });
        body.appendChild(opts);

        body.appendChild(el('label', { class: 'eh-l', for: 'ehReason' }, ['Reason ', el('small', { text: '(only admin sees the details)' })]));
        var sel = el('select', { id: 'ehReason', onchange: function () { S.reason = sel.value; other.hidden = sel.value !== 'other'; } });
        Object.keys(st.reasons).forEach(function (k) {
            var o = el('option', { value: k, text: st.reasons[k] });
            if (k === S.reason) o.selected = true;
            sel.appendChild(o);
        });
        body.appendChild(sel);
        var txt = el('input', { type: 'text', id: 'ehReasonText', maxlength: '255', placeholder: 'Type the reason', 'aria-label': 'Other reason', value: S.reasonText, oninput: function () { S.reasonText = txt.value; if (txt.value.trim()) { txt.classList.remove('is-invalid'); txt.removeAttribute('aria-invalid'); err.hidden = true; } } });
        var other = el('div', { class: 'eh-other' }, [txt]);
        other.hidden = S.reason !== 'other';
        body.appendChild(other);
        body.appendChild(el('div', { class: 'eh-note eh-info', text: 'The rest of today is closed for new bookings and the duty calendar shows "Emergency leave". Patients already seen today are not changed.' }));
        var err = el('div', { class: 'eh-note eh-red', role: 'alert', hidden: true });
        body.appendChild(err);
        S.box.appendChild(el('div', { class: 'eh-acts' }, [
            el('button', { type: 'button', class: 'eh-btn', onclick: close, text: 'Cancel' }),
            el('button', { type: 'button', class: 'eh-btn eh-btn-p', text: 'Next: hand over patients →', onclick: function () {
                if (S.reason === 'other' && !S.reasonText.trim()) {
                    err.hidden = false; err.textContent = 'Please type the reason.';
                    // Same red box + shake as every form (form-feedback.js, 2026-12-12).
                    txt.classList.add('is-invalid'); txt.setAttribute('aria-invalid', 'true');
                    if (window.FormFeedback) FormFeedback.shake(txt);
                    txt.focus(); return;
                }
                loadPlan(function () { S.step = 2; render(); });
            } })
        ]));
    }

    function loadPlan(then) {
        if (S.busy) return;
        S.busy = true;
        post({ action: 'plan', scope: S.scope, choices: JSON.stringify(S.choices) }).then(function (r) {
            if (!S) return;
            S.busy = false;
            if (!r.ok) return fatal(r.error || 'Something went wrong.');
            S.plan = r.plan;
            // Keep what the server worked out as the current choices.
            S.choices = {};
            r.plan.rows.forEach(function (row) { S.choices[row.id] = row.choice; });
            then();
        });
    }

    // ---- step 2: patients
    function step2(body) {
        var p = S.plan;
        if (p.no_subs) {
            body.appendChild(el('div', { class: 'eh-note eh-warn eh-solo' }, [
                el('b', { text: 'No other ' + p.doctor.department + ' doctor is on duty today.' }),
                " Patients can't be handed over. Each one is rescheduled with " + p.doctor.short + ' (Needs Follow-Up) or cancelled with a notice.'
            ]));
        } else {
            body.appendChild(el('div', { class: 'eh-l', text: p.doctor.department + ' doctors on duty today' }));
            var subs = el('div', { class: 'eh-subs' });
            p.subs.forEach(function (s) {
                var total = s.booked + s.assigned;
                var pct = s.max ? Math.min(100, Math.round(total / s.max * 100)) : 0;
                subs.appendChild(el('div', { class: 'eh-sd' + (s.over ? ' over' : '') }, [
                    el('div', { class: 'eh-av', 'aria-hidden': 'true', text: initials(s.name) }),
                    el('div', null, [
                        el('b', { text: s.name }),
                        el('small', { text: 'On duty ' + s.hours + ' · ' + s.booked + ' / ' + s.max + ' booked' + (s.assigned ? ' · +' + s.assigned + ' from ' + p.doctor.short : '') }),
                        el('div', { class: 'eh-bar', role: 'img', 'aria-label': total + ' of ' + s.max }, [el('i', { style: 'width:' + pct + '%' })])
                    ])
                ]));
            });
            body.appendChild(subs);
            var bulkSel = el('select', { 'aria-label': 'Doctor for everyone' });
            p.subs.forEach(function (s) { bulkSel.appendChild(el('option', { value: s.id, text: s.short })); });
            body.appendChild(el('div', { class: 'eh-bulk' }, [
                el('b', { text: 'Quick:' }), ' Send all to ', bulkSel, ' ',
                el('button', { type: 'button', class: 'eh-btn eh-btn-sm eh-btn-p', text: 'Apply to all', onclick: function () {
                    p.rows.forEach(function (r) { S.choices[r.id] = r.follow_up && !r.arrived ? 'res' : 'h:' + bulkSel.value; });
                    loadPlan(render);
                } }),
                el('span', { class: 'eh-sub', text: 'Follow-ups stay Reschedule. Times are kept where the doctor is free; otherwise the nearest free time today.' })
            ]));
        }

        if (!p.rows.length) {
            body.appendChild(el('div', { class: 'eh-note eh-info', text: 'No patients are booked for this part of today. Confirming only closes the rest of today for new bookings.' }));
        } else {
            var tbl = el('table', { class: 'eh-tbl' });
            tbl.appendChild(el('thead', null, [el('tr', null, ['Time', 'Patient', 'Status', 'What happens', 'New time'].map(function (h) { return el('th', { scope: 'col', text: h }); }))]));
            var tb = el('tbody');
            p.rows.forEach(function (r) {
                var sel = el('select', { 'aria-label': 'What happens to ' + r.patient, onchange: function () { S.choices[r.id] = sel.value; loadPlan(render); } });
                if (!p.no_subs) p.subs.forEach(function (s) { sel.appendChild(el('option', { value: 'h:' + s.id, text: 'Hand over to ' + s.short })); });
                sel.appendChild(el('option', { value: 'res', text: 'Reschedule with ' + p.doctor.short }));
                sel.appendChild(el('option', { value: 'can', text: 'Cancel and notify' }));
                sel.value = r.choice;
                var hints = [];
                if (r.follow_up && r.action === 'res') hints.push(el('small', { text: 'Follow-ups stay with their own doctor by default' }));
                if (r.arrived && r.action !== 'hand') hints.push(el('small', { class: 'eh-redt', text: p.no_subs ? 'Patient is already here: front desk will tell them in person' : 'Patient is already here: hand over recommended' }));
                if (r.error) hints.push(el('small', { class: 'eh-redt', role: 'alert', text: r.error }));
                var nt = r.action === 'hand'
                    ? (r.new_label ? [el('b', { text: r.new_label }), el('small', { text: r.same_time ? 'same time' : 'moved: busy at ' + r.time })] : [el('small', { class: 'eh-redt', text: 'No free time' })])
                    : r.action === 'res' ? [el('small', { text: 'New date set later (Needs Follow-Up)' })] : ['—'];
                tb.appendChild(el('tr', { class: r.error ? 'err' : null }, [
                    el('td', null, [el('b', { text: r.time })]),
                    el('td', null, [r.patient, el('small', { text: [r.age_sex, r.ref].filter(Boolean).join(' · ') })]),
                    el('td', null, [el('span', { class: 'eh-pill ' + (r.arrived ? 'p-arr' : 'p-bk'), text: r.arrived ? 'Arrived' : 'Booked' }), r.follow_up ? ' ' : null, r.follow_up ? el('span', { class: 'eh-pill p-fu', text: 'Follow-up' }) : null]),
                    el('td', null, [sel].concat(hints)),
                    el('td', null, nt)
                ]));
            });
            tbl.appendChild(tb);
            body.appendChild(el('div', { class: 'eh-tblwrap' }, [tbl]));
        }
        p.subs.filter(function (s) { return s.over; }).forEach(function (s) {
            body.appendChild(el('div', { class: 'eh-note eh-warn', role: 'alert', text: s.short + ' would have ' + (s.booked + s.assigned) + ' of ' + s.max + ' patients today (over the limit). Reschedule some instead.' }));
        });
        var next = el('button', { type: 'button', class: 'eh-btn eh-btn-p', text: 'Next: review →', onclick: function () { S.step = 3; render(); } });
        next.disabled = !p.ok;
        S.box.appendChild(el('div', { class: 'eh-acts' }, [
            el('button', { type: 'button', class: 'eh-btn', text: '← Back', onclick: function () { S.step = 1; render(); } }),
            next
        ]));
    }

    // ---- step 3: confirm
    function step3(body) {
        var p = S.plan, c = p.counts;
        var subsUsed = p.subs.filter(function (s) { return s.assigned > 0; });
        body.appendChild(el('div', { class: 'eh-sum' }, [
            el('div', null, [el('b', { text: String(c.hand) }), 'Handed over' + (subsUsed.length === 1 ? ' to ' + subsUsed[0].short : '')]),
            el('div', null, [el('b', { text: String(c.res) }), 'Rescheduled (Needs Follow-Up)']),
            el('div', null, [el('b', { text: String(c.can) }), 'Cancelled'])
        ]));
        body.appendChild(el('div', { class: 'eh-kv' }, [el('span', { text: 'Leave' }), el('b', { text: 'Emergency leave · ' + p.scope_label + ' · ' + S.start.reasons[S.reason] + (S.reason === 'other' && S.reasonText ? ': ' + S.reasonText : '') })]));
        body.appendChild(el('div', { class: 'eh-l', text: 'Who gets told' }));
        var t = el('table', { class: 'eh-tbl eh-who' });
        var tb = el('tbody');
        subsUsed.forEach(function (s) {
            tb.appendChild(el('tr', null, [el('td', null, [el('b', { text: s.short })]), el('td', { text: 'Notification + the ' + s.assigned + ' patient' + (s.assigned === 1 ? '' : 's') + ' appear in Today\'s Patients tagged "Covering for ' + p.doctor.short + '"' })]));
        });
        tb.appendChild(el('tr', null, [el('td', null, [el('b', { text: 'Front desk' })]), el('td', { text: 'One notification listing the changes; arrived patients flagged' })]));
        tb.appendChild(el('tr', null, [el('td', null, [el('b', { text: 'Each patient' })]), el('td', { text: 'SMS (when SMS is on) or email, plus the patient portal' + (c.hand ? ', with "Reschedule with ' + p.doctor.short + ' instead" for those handed over' : '') })]));
        if (!S.start.self) tb.appendChild(el('tr', null, [el('td', null, [el('b', { text: p.doctor.short })]), el('td', { text: 'Notification that this was reported for them' })]));
        tb.appendChild(el('tr', null, [el('td', null, [el('b', { text: 'Admin' })]), el('td', { text: 'Audit log entry with the reason' })]));
        t.appendChild(tb);
        body.appendChild(t);
        var err = el('div', { class: 'eh-note eh-red', role: 'alert', hidden: true });
        body.appendChild(err);
        var ok = el('button', { type: 'button', class: 'eh-btn eh-btn-r', text: 'Confirm hand-over', onclick: function () {
            if (S.busy) return;
            S.busy = true;
            ok.disabled = true;
            ok.textContent = 'Saving…';
            post({ action: 'confirm', scope: S.scope, reason_key: S.reason, reason_text: S.reasonText, choices: JSON.stringify(S.choices) }).then(function (r) {
                if (!S) return;
                S.busy = false;
                if (!r.ok) {
                    ok.disabled = false;
                    ok.textContent = 'Confirm hand-over';
                    err.hidden = false;
                    err.textContent = r.error || 'Nothing was saved.';
                    if (r.plan) { S.plan = r.plan; }
                    return;
                }
                S.box.textContent = '';
                S.box.appendChild(el('div', { class: 'eh-head' }, [el('h2', { id: 'ehTitle', text: 'Done' }), el('span')]));
                S.box.appendChild(el('div', { class: 'eh-note eh-ok', role: 'status', text: r.message }));
                var again = el('button', { type: 'button', class: 'eh-btn eh-btn-p', text: 'OK', onclick: function () { close(); location.reload(); } });
                S.box.appendChild(el('div', { class: 'eh-acts' }, [el('span'), again]));
                again.focus();
            });
        } });
        S.box.appendChild(el('div', { class: 'eh-acts' }, [
            el('button', { type: 'button', class: 'eh-btn', text: '← Back', onclick: function () { S.step = 2; render(); } }),
            ok
        ]));
    }

    document.addEventListener('click', function (e) {
        var b = e.target.closest && e.target.closest('[data-emergency]');
        if (b) { e.preventDefault(); open(b); }
    });
    window.EmergencyHandover = { open: open, close: close };
})();

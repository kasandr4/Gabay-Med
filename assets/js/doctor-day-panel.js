// assets/js/doctor-day-panel.js
// Front Desk > Doctor Availability: the floating "View day" panel (2026-12-07).
// Same look and behaviour as the records' floating details panel
// (assets/css/admin-list.css .al-panel*): dimmed background, sticky header,
// the body scrolls inside; full screen with one scroll on phones.
//
//   * Opened by any [data-dv-open="<doctor id>"] button (data-dv-date = the
//     day shown on the page), or on load by ?doctor=<id> (old links).
//   * Data: GET staff/doctor-day-ajax.php?doctor_id=&date= (JSON; 404 for a
//     doctor the front desk doesn't see). ‹ › / Left-Right arrows and the
//     week buttons load another day without closing.
//   * Check in posts to the EXISTING staff/check-in-process.php with ajax=1
//     (same rules, CSRF), then reloads the panel's data - no page reload.
//   * Close: ✕, the dimmed background or Escape. Focus stays inside while
//     open and goes back to the View day button after; the page doesn't
//     scroll behind it.
// Every value from the server goes in with textContent (never innerHTML).
(function () {
    'use strict';

    var backdrop = document.getElementById('dvPanel');
    if (!backdrop) return;
    document.body.appendChild(backdrop); // no ancestor can clip it

    var panel = backdrop.querySelector('.dv-panel');
    var avatarEl = document.getElementById('dvAvatar');
    var titleEl = document.getElementById('dvTitle');
    var subEl = document.getElementById('dvSub');
    var factsEl = document.getElementById('dvFacts');
    var actionsEl = document.getElementById('dvActions');
    var bodyEl = document.getElementById('dvBody');
    var toastEl = document.getElementById('dvToast');
    var endpoint = backdrop.getAttribute('data-endpoint');
    var checkinUrl = backdrop.getAttribute('data-checkin');
    var emergencyEndpoint = backdrop.getAttribute('data-emergency-endpoint') || 'emergency-actions.php';

    var state = { doctor: 0, date: '', tab: 'patients', data: null, opener: null, seq: 0, fromUrl: false };

    var STATUS = {
        booked: ['Booked', 'dv-st-booked'],
        arrived: ['Arrived', 'dv-st-arrived'],
        consult: ['In consultation', 'dv-st-consult'],
        done: ['Done', 'dv-st-done'],
        noshow: ['No-show', 'dv-st-noshow']
    };

    // ---- tiny DOM helper: el('div', {class: 'x'}, [children or text]) ----
    function el(tag, attrs, kids) {
        var n = document.createElement(tag);
        if (attrs) {
            Object.keys(attrs).forEach(function (k) {
                var v = attrs[k];
                if (v === null || v === undefined || v === false) return;
                if (k === 'class') n.className = v;
                else if (k === 'text') n.textContent = v;
                else if (k.indexOf('on') === 0 && typeof v === 'function') n.addEventListener(k.slice(2), v);
                else n.setAttribute(k, v === true ? '' : String(v));
            });
        }
        (kids || []).forEach(function (c) {
            if (c === null || c === undefined || c === false) return;
            n.appendChild(typeof c === 'string' || typeof c === 'number' ? document.createTextNode(String(c)) : c);
        });
        return n;
    }

    function toast(msg) {
        if (!toastEl) return;
        toastEl.textContent = msg;
        toastEl.hidden = false;
        clearTimeout(toast.t);
        toast.t = setTimeout(function () { toastEl.hidden = true; }, 3200);
    }

    // ---- open / close --------------------------------------------------------
    function open(doctorId, date, opener) {
        state.doctor = doctorId;
        state.date = date || '';
        state.tab = 'patients';
        state.opener = opener || null;
        backdrop.hidden = false;
        document.body.classList.add('al-panel-open');
        requestAnimationFrame(function () { backdrop.classList.add('active'); });
        load(true);
    }

    function close() {
        if (backdrop.hidden) return;
        backdrop.classList.remove('active');
        backdrop.hidden = true;
        document.body.classList.remove('al-panel-open');
        state.seq++; // ignore any answer still on its way
        if (state.fromUrl) {
            // Opened from ?doctor=<id>: take it out of the address so a reload
            // doesn't reopen it.
            var u = new URL(location.href);
            u.searchParams.delete('doctor');
            history.replaceState(null, '', u.toString());
            state.fromUrl = false;
        }
        var back = state.opener && document.contains(state.opener) ? state.opener
            : document.querySelector('[data-dv-open="' + state.doctor + '"]');
        if (back) back.focus();
    }

    function setLoading() {
        bodyEl.textContent = '';
        bodyEl.appendChild(el('p', { class: 'al-panel-message', text: 'Loading…' }));
    }

    function showError(msg) {
        avatarEl.textContent = '';
        avatarEl.style.background = '';
        titleEl.textContent = 'Doctor not found';
        subEl.textContent = '';
        factsEl.hidden = true;
        actionsEl.textContent = '';
        bodyEl.textContent = '';
        bodyEl.appendChild(el('p', { class: 'al-panel-message al-error', text: msg }));
        panel.querySelector('[data-dv-close]').focus();
    }

    function load(focusClose) {
        var seq = ++state.seq;
        if (!state.data || state.data.doctor.id !== state.doctor) setLoading();
        var url = endpoint + '?doctor_id=' + encodeURIComponent(state.doctor) + (state.date ? '&date=' + encodeURIComponent(state.date) : '');
        fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Could not load this day. Please try again.' }; }); })
            .then(function (d) {
                if (seq !== state.seq) return;
                if (!d.ok) { state.data = null; showError(d.error || 'Could not load this day.'); return; }
                state.data = d;
                state.date = d.date;
                render(d);
                if (focusClose) panel.querySelector('[data-dv-close]').focus();
            })
            .catch(function () {
                if (seq !== state.seq) return;
                showError('Could not reach the server. Please try again.');
            });
    }

    function go(date) {
        if (!date || !state.data) return;
        state.date = date;
        load(false);
    }

    // ---- render ----------------------------------------------------------------
    function pill(label, tone, dot) {
        return el('span', { class: 'da-pill p-' + tone }, [dot ? el('span', { class: 'da-dot' }) : null, label]);
    }

    function fact(key, value) {
        return el('span', { class: 'al-fact' }, [el('span', { class: 'al-fact-key', text: key }), el('b', { text: value })]);
    }

    function kv(key, value) {
        return el('div', { class: 'dv-kv' }, [el('span', { text: key }), el('b', { text: value })]);
    }

    function render(d) {
        var doc = d.doctor;
        // header
        avatarEl.textContent = doc.initials;
        avatarEl.style.background = doc.color;
        avatarEl.style.color = 'var(--gm-white)';
        titleEl.textContent = doc.name;
        subEl.textContent = '';
        subEl.appendChild(el('span', { text: doc.department }));
        subEl.appendChild(el('span', { class: 'dv-sep', 'aria-hidden': 'true', text: '·' }));
        subEl.appendChild(el('span', { class: 'dv-daynav' }, [
            el('button', { type: 'button', class: 'dv-navbtn', 'aria-label': 'Previous day', onclick: function () { go(d.prev); } }, ['‹']),
            el('b', { class: 'dv-date', text: d.date_label }),
            d.is_today ? el('span', { class: 'da-today', text: 'Today' }) : null,
            el('button', { type: 'button', class: 'dv-navbtn', 'aria-label': 'Next day', onclick: function () { go(d.next); } }, ['›'])
        ]));

        factsEl.textContent = '';
        factsEl.appendChild(pill(d.status.label, d.status.tone, d.status.in_now));
        if (d.working) {
            factsEl.appendChild(fact('Hours', d.hours));
            factsEl.appendChild(fact('Booked', d.max ? d.booked + ' / ' + d.max : String(d.booked)));
            factsEl.appendChild(fact('Open slots', String(d.open_slots)));
        }
        factsEl.hidden = false;

        actionsEl.textContent = '';
        if (d.can_book) {
            actionsEl.appendChild(el('a', { class: 'btn btn-primary al-panel-btn', href: d.book_url }, ['+ Book walk-in']));
        }
        // Emergency hand-over (2026-12-12, assets/js/emergency-handover.js opens it).
        if (d.can_report_emergency && d.csrf) {
            actionsEl.appendChild(el('button', {
                type: 'button', class: 'btn btn-secondary al-panel-btn eh-open-btn', 'data-emergency': true,
                'data-endpoint': emergencyEndpoint, 'data-doctor-id': d.doctor.id, 'data-csrf': d.csrf
            }, ['Report emergency for this doctor']));
        }

        // body
        bodyEl.textContent = '';
        bodyEl.appendChild(el('div', { class: 'dv-row2' }, [summaryCard(d), weekCard(d)]));
        bodyEl.appendChild(listsCard(d));
    }

    function summaryCard(d) {
        var kids = [el('h3', { class: 'al-fcard-title', text: 'Day summary' })];
        if (d.working) {
            var pct = d.max ? Math.min(100, Math.round(d.booked / d.max * 100)) : 0;
            kids.push(kv('Hours', d.hours));
            kids.push(el('div', { class: 'dv-kv dv-kv-bar' }, [
                el('div', { class: 'dv-kv-line' }, [el('span', { text: 'Booked' }),
                    el('b', { text: d.max ? d.booked + ' / ' + d.max + ' · ' + d.left + ' left' : d.booked + ' (no limit set)' })]),
                d.max ? el('span', { class: 'da-load' }, [el('i', { class: d.full ? 'l-full' : (pct >= 75 ? 'l-high' : ''), style: 'width:' + pct + '%' })]) : null
            ]));
            kids.push(kv('Arrived / in consultation', String(d.arrived)));
            kids.push(kv('Done', String(d.done)));
            kids.push(kv('No-show', String(d.no_show)));
        } else {
            kids.push(kv('Status', d.status.label));
            kids.push(kv('Next in', d.next_in || 'Not in the next 60 days'));
            kids.push(kv('Reason', d.reason || ''));
        }
        if (d.working && d.full) {
            kids.push(el('p', { class: 'dv-note dv-note-warn', text: 'Fully booked. No walk-ins left for this day.' }));
        }
        return el('section', { class: 'dv-card' }, kids);
    }

    function weekCard(d) {
        var days = d.week.map(function (w) {
            var lines = [el('b', { text: w.dow + ' ' + w.day })];
            if (w.kind === 'work') {
                lines.push(el('span', { class: 'dv-wd-h', text: w.hours }));
                lines.push(el('span', { text: w.max ? w.booked + ' / ' + w.max : String(w.booked) }));
            } else if (w.kind === 'leave') {
                lines.push(el('span', { class: 'dv-wd-lv', text: 'Leave' }));
            } else {
                lines.push(el('span', { text: 'Off' }));
            }
            var label = w.dow + ' ' + w.day + (w.today ? ', today' : '') + (w.date === d.date ? ', shown' : '');
            return el('button', {
                type: 'button',
                class: 'dv-wd' + (w.date === d.date ? ' on' : '') + (w.today ? ' today' : '') + ' k-' + w.kind,
                'aria-pressed': w.date === d.date ? 'true' : 'false',
                'aria-label': label,
                onclick: function () { go(w.date); }
            }, lines);
        });
        return el('section', { class: 'dv-card' }, [
            el('h3', { class: 'al-fcard-title', text: 'This week' }),
            el('div', { class: 'dv-week' }, days),
            el('p', { class: 'dv-note' }, ['Next on duty after this: ', el('b', { text: d.next_in || 'not in the next 60 days' })])
        ]);
    }

    function listsCard(d) {
        var open = d.open_slots;
        var tabs = [
            ['patients', 'Patients', String(d.patients.length)],
            ['slots', 'Time slots', open + ' open']
        ];
        var tabBar = el('div', { class: 'al-tabs', role: 'tablist', 'aria-label': 'Day details' });
        var panes = el('div', { class: 'dv-panes' });
        tabs.forEach(function (t) {
            var sel = state.tab === t[0];
            tabBar.appendChild(el('button', {
                type: 'button', class: 'al-tab', role: 'tab', id: 'dvTab-' + t[0], 'aria-controls': 'dvPane-' + t[0],
                'aria-selected': sel ? 'true' : 'false', tabindex: sel ? '0' : '-1',
                onclick: function () { state.tab = t[0]; render(state.data); var b = document.getElementById('dvTab-' + t[0]); if (b) b.focus(); }
            }, [t[1], el('span', { class: 'al-tab-count', text: t[2] })]));
        });
        var pane = el('div', { class: 'al-list-pane', role: 'tabpanel', id: 'dvPane-' + state.tab, 'aria-labelledby': 'dvTab-' + state.tab },
            [state.tab === 'patients' ? patientsPane(d) : slotsPane(d)]);
        panes.appendChild(pane);
        // Left/Right inside the tab bar move between the two tabs.
        tabBar.addEventListener('keydown', function (e) {
            if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
            e.preventDefault();
            e.stopPropagation();
            state.tab = state.tab === 'patients' ? 'slots' : 'patients';
            render(state.data);
            var b = document.getElementById('dvTab-' + state.tab);
            if (b) b.focus();
        });
        return el('section', { class: 'al-lists dv-lists' }, [tabBar, panes]);
    }

    function patientsPane(d) {
        if (!d.patients.length) {
            return el('div', { class: 'dv-empty' }, [
                el('b', { text: 'No patients booked yet.' }),
                d.working ? el('span', { text: 'Open slots are in the Time slots tab.' }) : null
            ]);
        }
        var rows = d.patients.map(function (p) {
            var st = STATUS[p.status] || [p.status, ''];
            var action = null;
            if (p.can_check_in) {
                action = el('button', { type: 'button', class: 'btn btn-secondary btn-sm', onclick: function (e) { checkIn(p, e.currentTarget); } }, ['Check in']);
            } else if (p.admit_url) {
                action = el('a', { class: 'btn btn-secondary btn-sm', href: p.admit_url, title: 'Senior / PWD / IP: check the ID on Patient Admission' }, ['Admit (check ID)']);
            } else if (p.opens) {
                action = el('span', { class: 'dv-muted', text: p.opens });
            }
            return el('tr', null, [
                el('td', { 'data-l': 'Time' }, [el('b', { text: p.time })]),
                el('td', { 'data-l': 'Patient' }, [el('div', { class: 'dv-pt' }, [el('span', { text: p.name }), p.cover ? el('span', { class: 'de-cover', text: p.cover }) : null, el('small', { text: p.ref })])]),
                el('td', { 'data-l': 'Booked by', text: p.source }),
                el('td', { 'data-l': 'Status' }, [el('span', { class: 'dv-st ' + st[1], text: st[0] })]),
                el('td', { 'data-l': '', class: 'dv-act' }, [action])
            ]);
        });
        return el('div', { class: 'al-table-scroll' }, [el('table', { class: 'al-mini-table dv-table' }, [
            el('thead', null, [el('tr', null, ['Time', 'Patient', 'Booked by', 'Status', ''].map(function (h, i) {
                return el('th', { scope: 'col' }, [i === 4 ? el('span', { class: 'sr-only', text: 'Action' }) : h]);
            }))]),
            el('tbody', null, rows)
        ])]);
    }

    function slotsPane(d) {
        if (!d.slots.length) {
            return el('div', { class: 'dv-empty' }, [el('b', { text: 'No time slots' }), el('span', { text: "The doctor isn't on duty this day." })]);
        }
        return el('div', { class: 'dv-slotwrap' }, [
            el('div', { class: 'dv-legend' }, [
                el('span', null, [el('i', { class: 'dv-sl-open' }), 'Open']),
                el('span', null, [el('i', { class: 'dv-sl-taken' }), 'Taken']),
                el('span', null, [el('i', { class: 'dv-sl-past' }), 'Past'])
            ]),
            el('div', { class: 'dv-slots' }, d.slots.map(function (s) {
                return el('span', { class: 'dv-sl dv-sl-' + s.state, title: s.state === 'open' ? 'Open' : (s.state === 'taken' ? 'Taken' : 'Past'), text: s.time });
            }))
        ]);
    }

    // ---- Check in (existing action, same rules) -------------------------------
    function checkIn(p, btn) {
        btn.disabled = true;
        btn.textContent = 'Checking in…';
        var body = new URLSearchParams({ ajax: '1', appointment_id: String(p.id), reference_number: p.ref, csrf_token: state.data.csrf });
        fetch(checkinUrl, { method: 'POST', credentials: 'same-origin', body: body, headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json().catch(function () { return { ok: false, message: 'Could not check in. Please try again.' }; }); })
            .then(function (res) {
                toast(res.message || (res.ok ? 'Checked in.' : 'Could not check in.'));
                load(false); // row + counts from the server, no page reload
            })
            .catch(function () {
                toast('Could not reach the server. Please try again.');
                btn.disabled = false;
                btn.textContent = 'Check in';
            });
    }

    // ---- events ------------------------------------------------------------------
    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-dv-open]');
        if (!b) return;
        e.preventDefault();
        open(parseInt(b.getAttribute('data-dv-open'), 10), b.getAttribute('data-dv-date') || '', b);
    });
    backdrop.addEventListener('click', function (e) {
        if (e.target === backdrop || e.target.closest('[data-dv-close]')) close();
    });
    document.addEventListener('keydown', function (e) {
        if (backdrop.hidden) return;
        if (document.documentElement.classList.contains('eh-open')) return; // the emergency window is on top
        if (e.key === 'Escape') { e.preventDefault(); close(); return; }
        var typing = /^(INPUT|TEXTAREA|SELECT)$/.test((e.target && e.target.tagName) || '') || (e.target && e.target.isContentEditable);
        if ((e.key === 'ArrowLeft' || e.key === 'ArrowRight') && !typing && state.data && !e.altKey && !e.ctrlKey && !e.metaKey) {
            e.preventDefault();
            go(e.key === 'ArrowLeft' ? state.data.prev : state.data.next);
            return;
        }
        if (e.key === 'Tab') {
            // keep focus inside the panel
            var f = Array.prototype.filter.call(panel.querySelectorAll('a[href], button:not([disabled]), input, select, textarea, [tabindex]:not([tabindex="-1"])'),
                function (n) { return n.offsetParent !== null || n === document.activeElement; });
            if (!f.length) return;
            var first = f[0], last = f[f.length - 1];
            if (e.shiftKey && (document.activeElement === first || !panel.contains(document.activeElement))) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && (document.activeElement === last || !panel.contains(document.activeElement))) { e.preventDefault(); first.focus(); }
        }
    });

    // ?doctor=<id> (old links / bookmarks): open on load.
    var auto = parseInt(backdrop.getAttribute('data-open-doctor') || '0', 10);
    if (auto > 0) {
        state.fromUrl = true;
        open(auto, backdrop.getAttribute('data-open-date') || '', document.querySelector('[data-dv-open="' + auto + '"]'));
        state.fromUrl = true;
    }
})();

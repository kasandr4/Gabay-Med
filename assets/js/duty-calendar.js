// assets/js/duty-calendar.js
// Admin > Doctor Schedules: the duty calendar (2026-12-08).
//
//   * "Monthly Calendar" tab (#dcAll): every doctor in one calendar, like the
//     hospital's printed duty sheet. Each doctor shows as "<CODE>-<DEPT>" (JB-IM,
//     LA-ANES) on one line. Department chips filter, the doctor list (the
//     legend, grouped by department)
//     highlights one doctor, a doctor's name opens a small pop-up (View day /
//     All <name> days / Edit month), a date number opens that day's summary.
//   * "Set up by doctor" tab (#dcSetup): one doctor's month. Click a day to
//     put them on duty, click it again to select it (Apply to every
//     <weekday> / Remove day). "Repeat every week", "Copy last month's
//     days", "Clear month", then "Publish <Mon YYYY>".
//
// Data: GET admin/duty-calendar-ajax.php?month=YYYY-MM (one request per
// month). Publish: POST action=preview, then action=publish (CSRF); when
// booked patients would be left without a doctor the server lists them and
// we ask before sending confirm_move=1.
// "View day" buttons carry data-dv-open / data-dv-date: the shared
// assets/js/doctor-day-panel.js opens the doctor's day panel from them.
// Every value from the server goes in with textContent (never innerHTML).
(function () {
    'use strict';

    var root = document.getElementById('dcApp');
    if (!root) return;

    var endpoint = root.getAttribute('data-endpoint');
    var csrf = root.getAttribute('data-csrf');
    var printUrl = root.getAttribute('data-print');
    var tab = root.getAttribute('data-tab'); // calendar | setup
    var state = {
        month: root.getAttribute('data-month'),
        data: null,
        seq: 0,
        // Monthly Calendar
        dept: 'ALL',
        hl: 0,
        // Set up by doctor
        doctor: parseInt(root.getAttribute('data-doctor') || '0', 10),
        set: {},
        sel: null,
        dirty: false
    };

    var DOW = ['SUN', 'MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT'];
    var DOW_LONG = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    var DOW_1 = ['S', 'M', 'T', 'W', 'T', 'F', 'S'];
    var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    var WHOLE_DAY = '8:00 AM – 5:00 PM';

    // ---- helpers ----------------------------------------------------------------
    function el(tag, attrs, kids) {
        var n = document.createElement(tag);
        if (attrs) {
            Object.keys(attrs).forEach(function (k) {
                var v = attrs[k];
                if (v === null || v === undefined || v === false) return;
                if (k === 'text') n.textContent = v;
                else if (k === 'class') n.className = v;
                else if (k === 'style') n.setAttribute('style', v);
                else if (k.slice(0, 2) === 'on' && typeof v === 'function') n.addEventListener(k.slice(2), v);
                else n.setAttribute(k, v === true ? '' : v);
            });
        }
        (kids || []).forEach(function (c) {
            if (c === null || c === undefined || c === false) return;
            n.appendChild(typeof c === 'string' || typeof c === 'number' ? document.createTextNode(String(c)) : c);
        });
        return n;
    }
    function $(id) { return document.getElementById(id); }
    function pad(n) { return (n < 10 ? '0' : '') + n; }
    function dateOf(day) { return state.month + '-' + pad(day); }
    function dowOf(day) { return (state.data.first_dow + day - 1) % 7; }
    function longDate(day, withYear) {
        var p = state.month.split('-');
        return DOW_LONG[dowOf(day)] + ', ' + MONTHS[parseInt(p[1], 10) - 1] + ' ' + day + (withYear ? ', ' + p[0] : '');
    }
    function monthLabel(ym) {
        var p = ym.split('-');
        return MONTHS[parseInt(p[1], 10) - 1] + ' ' + p[0];
    }
    function shiftMonth(ym, by) {
        var p = ym.split('-'), y = parseInt(p[0], 10), m = parseInt(p[1], 10) - 1 + by;
        y += Math.floor(m / 12);
        m = ((m % 12) + 12) % 12;
        return y + '-' + pad(m + 1);
    }
    function title(s) { return s.charAt(0).toUpperCase() + s.slice(1).toLowerCase(); }
    function doctorById(id) {
        var list = state.data ? state.data.doctors : [];
        for (var i = 0; i < list.length; i++) if (list[i].id === id) return list[i];
        return null;
    }
    function dayInfo(doc, date) { return doc.days[date] || null; }
    function isOn(info) { return !!info && (info.k === 'on' || info.k === 'half'); }

    var toastEl = el('div', { class: 'dc-toast', role: 'status', hidden: true });
    document.body.appendChild(toastEl);
    function toast(msg) {
        toastEl.textContent = msg;
        toastEl.hidden = false;
        clearTimeout(toast.t);
        toast.t = setTimeout(function () { toastEl.hidden = true; }, 3600);
    }

    // ---- loading --------------------------------------------------------------------
    function load(month) {
        var seq = ++state.seq;
        state.month = month;
        closePop();
        var host = tab === 'setup' ? $('dcSetupCal') : $('dcAllCal');
        if (host && !state.data) {
            host.textContent = '';
            host.appendChild(el('div', { class: 'dc-loading', style: 'grid-column:1/-1', text: 'Loading…' }));
        }
        return fetch(endpoint + '?month=' + encodeURIComponent(month), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (seq !== state.seq) return;
                if (!d.ok) throw new Error(d.error || 'Could not load this month.');
                state.data = d;
                syncUrl();
                if (tab === 'setup') startEditor();
                render();
            })
            .catch(function (e) {
                if (seq !== state.seq) return;
                toast(e && e.message ? e.message : 'Could not load this month. Please try again.');
            });
    }

    function syncUrl() {
        var u = new URL(location.href);
        u.searchParams.set('tab', tab);
        u.searchParams.set('month', state.month);
        if (tab === 'setup' && state.doctor) u.searchParams.set('doctor_id', String(state.doctor));
        u.searchParams.delete('month_offset');
        history.replaceState(null, '', u.toString());
        // Keep the month when switching between the two calendar tabs.
        document.querySelectorAll('[data-dc-tablink]').forEach(function (a) {
            var t = new URL(a.href, location.href);
            t.searchParams.set('month', state.month);
            if (state.doctor) t.searchParams.set('doctor_id', String(state.doctor));
            a.href = t.toString();
        });
        updatePrintLink();
    }

    // Print button: the month, and the department chip when one is selected
    // (admin/duty-calendar-print.php then prints only that department).
    function updatePrintLink() {
        var pr = $('dcPrint');
        if (!pr) return;
        pr.href = printUrl + '?month=' + encodeURIComponent(state.month)
            + (state.dept !== 'ALL' ? '&dept=' + encodeURIComponent(String(state.dept)) : '');
    }

    function render() {
        renderMonthNav();
        if (tab === 'setup') renderSetup();
        else renderAll();
    }

    // ---- month ‹ › + dropdown (both tabs) ----------------------------------------
    function renderMonthNav() {
        var sel = $('dcMonth');
        if (!sel) return;
        var center = state.data.today.slice(0, 7);
        var opts = [];
        for (var i = -12; i <= 12; i++) opts.push(shiftMonth(center, i));
        if (opts.indexOf(state.month) === -1) { opts.push(state.month); opts.sort(); }
        sel.textContent = '';
        opts.forEach(function (ym) {
            sel.appendChild(el('option', { value: ym, selected: ym === state.month, text: monthLabel(ym) }));
        });
    }

    function goMonth(ym) {
        if (ym === state.month) return;
        if (tab === 'setup' && state.dirty && !confirm('You have changes that are not published yet. Leave them?')) {
            renderMonthNav();
            return;
        }
        state.dirty = false;
        state.sel = null;
        state.psel = 0;
        load(ym);
    }

    // =========================================================================
    // Monthly Calendar (all doctors)
    // =========================================================================
    function deptGaps(day) {
        // OPD departments with no doctor on duty this date (Mon-Sat; Sunday
        // the OPD is closed; Surgery isn't booked through the OPD).
        if (dowOf(day) === 0) return [];
        var date = dateOf(day);
        return state.data.departments.filter(function (dp) {
            if (!dp.opd) return false;
            return !state.data.doctors.some(function (doc) {
                return doc.dept_id === dp.id && isOn(dayInfo(doc, date));
            });
        });
    }

    function renderAll() {
        var d = state.data;
        $('dcAllTitle').textContent = d.label;

        // department chips (count = doctors in that department)
        var chips = $('dcChips');
        chips.textContent = '';
        chips.appendChild(el('button', { type: 'button', class: 'dc-chip' + (state.dept === 'ALL' ? ' on' : ''), 'aria-pressed': state.dept === 'ALL' ? 'true' : 'false', onclick: function () { setDept('ALL'); } },
            ['All departments ', el('em', { text: String(d.doctors.length) })]));
        d.departments.forEach(function (dp) {
            var n = d.doctors.filter(function (x) { return x.dept_id === dp.id; }).length;
            chips.appendChild(el('button', { type: 'button', class: 'dc-chip' + (state.dept === dp.id ? ' on' : ''), 'aria-pressed': state.dept === dp.id ? 'true' : 'false', title: dp.name, onclick: function () { setDept(dp.id); } },
                [el('i', { style: 'background:' + dp.color }), dp.abbr + ' ', el('em', { text: String(n) })]));
        });

        var shown = d.doctors.filter(function (x) { return state.dept === 'ALL' || x.dept_id === state.dept; });

        // Side list = the legend (2026-12-08): doctors grouped by department
        // (heading in the department colour); each row is the code badge, the
        // full name without "Dr." and the month's duty days ("9d"). Click =
        // highlight that doctor's days; click again = clear.
        var dl = $('dcDocList');
        dl.textContent = '';
        d.departments.forEach(function (dp) {
            if (state.dept !== 'ALL' && dp.id !== state.dept) return;
            var docs = shown.filter(function (x) { return x.dept_id === dp.id; });
            if (!docs.length) return;
            dl.appendChild(el('div', { class: 'dc-grp', style: 'color:' + dp.color, text: dp.name }));
            docs.forEach(function (doc) {
                var n = 0;
                Object.keys(doc.days).forEach(function (k) { if (isOn(doc.days[k])) n++; });
                dl.appendChild(el('button', { type: 'button', class: state.hl === doc.id ? 'on' : '', 'aria-pressed': state.hl === doc.id ? 'true' : 'false', title: doc.full + ' · ' + doc.dept + ' · ' + n + (n === 1 ? ' duty day' : ' duty days'), onclick: function () { setHl(doc.id); } },
                    [el('span', { class: 'dc-code', style: 'background:' + doc.color, text: doc.code }), el('span', { class: 'dc-nm', text: doc.full.replace(/^Dr\.\s*/, '') }), el('em', { text: n + 'd' })]));
            });
        });
        if (!shown.length) dl.appendChild(el('p', { class: 'dc-small', text: 'No doctors in this department.' }));

        // calendar
        var cal = $('dcAllCal');
        cal.textContent = '';
        DOW.forEach(function (x) { cal.appendChild(el('div', { class: 'dc-dow', text: x })); });
        for (var i = 0; i < d.first_dow; i++) cal.appendChild(el('div', { class: 'dc-day out' }));
        for (var day = 1; day <= d.days_in_month; day++) {
            var date = dateOf(day);
            var gaps = deptGaps(day).filter(function (dp) { return state.dept === 'ALL' || dp.id === state.dept; });
            var cell = el('div', { class: 'dc-day' + (date === d.today ? ' today' : '') + (gaps.length ? ' gap' : ''), title: gaps.length ? 'No ' + gaps.map(function (g) { return g.abbr; }).join(', ') + ' doctor' : null });
            cell.appendChild(el('button', { type: 'button', class: 'dc-dn', 'aria-label': 'Who is on duty on ' + longDate(day), onclick: (function (dd) { return function () { openDay(dd); }; })(day) }, [String(day)]));
            shown.forEach(function (doc) {
                var info = dayInfo(doc, date);
                if (!info) return;
                var leave = info.k === 'leave';
                var full = !leave && info.m > 0 && info.b >= info.m;
                var cls = 'dc-dr' + (leave ? ' leave' : '') + (full ? ' full' : '') + (state.hl && state.hl !== doc.id ? ' dim' : '') + (state.hl === doc.id ? ' hl' : '');
                cell.appendChild(el('button', {
                    type: 'button', class: cls, style: 'color:' + doc.color,
                    title: doc.full + ' · ' + doc.dept,
                    'aria-label': doc.full + ', ' + doc.dept + ', ' + longDate(day) + (leave ? ', on leave' : full ? ', fully booked' : ''),
                    onclick: (function (dc, dd) { return function (e) { openPop(e, dc, dd); }; })(doc, day)
                }, [leave ? null : el('span', { class: 'dot', 'aria-hidden': 'true' }), el('span', { class: 'dc-dr-name', text: doc.tag })]));
            });
            cal.appendChild(cell);
        }
        var rest = (7 - (d.first_dow + d.days_in_month) % 7) % 7;
        for (var j = 0; j < rest; j++) cal.appendChild(el('div', { class: 'dc-day out' }));
        renderPhone(shown);
    }

    // ---- Phones: small month grid + the tapped day's list (2026-12-19,
    // approved draft "Phone month calendars"). Shown instead of the big
    // calendar and the doctor list at 640px and narrower (duty-calendar.css):
    // date numbers with one dot per department on duty, an amber line under
    // a day when an OPD department has nobody (not Sundays), today ringed,
    // the tapped day filled. Under it: that day and the next days with
    // duties, every doctor's full name. A row opens that doctor's day; "Day
    // details" opens the same panel as the big calendar's date.
    function renderPhone(shown) {
        var d = state.data;
        var box = $('dcPhone');
        if (!box) {
            box = el('div', { class: 'dcp', id: 'dcPhone' });
            var cal = $('dcAllCal');
            cal.parentNode.insertBefore(box, cal);
        }
        box.textContent = '';
        var todayDay = d.today && d.today.slice(0, 7) === state.month ? parseInt(d.today.slice(8), 10) : 0;
        if (!state.psel || state.psel > d.days_in_month) state.psel = todayDay || 1;
        var onDocs = function (day) {
            var date = dateOf(day);
            return shown.filter(function (doc) { return isOn(dayInfo(doc, date)); });
        };
        var listed = function (day) {
            var date = dateOf(day);
            return shown.filter(function (doc) { return dayInfo(doc, date); });
        };

        var head = el('div', { class: 'dcp-dow', 'aria-hidden': 'true' });
        DOW_1.forEach(function (x) { head.appendChild(el('span', { text: x })); });
        box.appendChild(head);
        var grid = el('div', { class: 'dcp-grid' });
        for (var i = 0; i < d.first_dow; i++) grid.appendChild(el('span'));
        for (var day = 1; day <= d.days_in_month; day++) {
            var docs = onDocs(day);
            var colors = [];
            docs.forEach(function (doc) { if (colors.indexOf(doc.color) === -1) colors.push(doc.color); });
            var gaps = deptGaps(day).filter(function (dp) { return state.dept === 'ALL' || dp.id === state.dept; });
            var sel = day === state.psel;
            var dots = el('span', { class: 'dcp-dots', 'aria-hidden': 'true' });
            colors.slice(0, 4).forEach(function (c) { dots.appendChild(el('i', { style: 'background:' + c })); });
            grid.appendChild(el('button', {
                type: 'button',
                class: 'dcp-day' + (sel ? ' on' : '') + (day === todayDay ? ' today' : '') + (gaps.length ? ' gap' : ''),
                'aria-pressed': sel ? 'true' : 'false',
                'aria-label': longDate(day) + ', ' + docs.length + (docs.length === 1 ? ' doctor' : ' doctors') + ' on duty' + (gaps.length ? ', no ' + gaps.map(function (g) { return g.abbr; }).join(', ') + ' doctor' : ''),
                onclick: (function (dd) { return function () { state.psel = dd; renderPhone(shown); }; })(day)
            }, [el('span', { class: 'dcp-n', text: String(day) }), dots]));
        }
        box.appendChild(grid);
        box.appendChild(el('div', { class: 'dcp-key' }, [
            el('span', null, [el('i', { class: 'dcp-kdot' }), 'Dots: departments on duty']),
            el('span', null, [el('i', { class: 'dcp-kline' }), 'An OPD department has no doctor'])
        ]));

        var agenda = el('div', { class: 'dcp-agenda', 'aria-live': 'polite' });
        var n = 0;
        for (var dd = state.psel; dd <= d.days_in_month && n < 3; dd++) {
            var list = listed(dd);
            if (dd !== state.psel && !list.length) continue;
            n++;
            var date = dateOf(dd);
            var on = onDocs(dd).length;
            var sec = el('section', { class: 'dcp-sec' });
            sec.appendChild(el('div', { class: 'dcp-h' }, [
                el('b', { text: longDate(dd) + (dd === todayDay ? ' (today)' : '') }),
                el('span', { text: on ? on + ' on duty' : '' }),
                el('button', { type: 'button', class: 'dcp-more', onclick: (function (x) { return function () { openDay(x); }; })(dd) }, ['Day details'])
            ]));
            var g = deptGaps(dd).filter(function (dp) { return state.dept === 'ALL' || dp.id === state.dept; });
            if (g.length) sec.appendChild(el('div', { class: 'dcp-gap', text: 'No doctor on duty for ' + g.map(function (x) { return x.abbr; }).join(', ') }));
            list.forEach(function (doc) {
                var info = dayInfo(doc, date);
                var leave = info.k === 'leave';
                var full = !leave && info.m > 0 && info.b >= info.m;
                sec.appendChild(el('button', { type: 'button', class: 'dcp-row' + (leave ? ' leave' : ''), 'data-dv-open': String(doc.id), 'data-dv-date': date, 'aria-haspopup': 'dialog' }, [
                    el('i', { class: 'dcp-bar', style: 'background:' + doc.color }),
                    el('span', { class: 'dcp-who' }, [
                        el('b', { text: doc.full }),
                        el('small', { text: doc.dept + ' · ' + (leave ? 'On leave' : !doc.opd ? dutyKind(doc) : (info.h || WHOLE_DAY)) })
                    ]),
                    leave ? el('span', { class: 'dcp-tag lv', text: 'Leave' }) : full ? el('span', { class: 'dcp-tag full', text: 'Full' }) : el('span', { class: 'dcp-code', style: 'color:' + doc.color, text: doc.abbr })
                ]));
            });
            if (!list.length) sec.appendChild(el('p', { class: 'dcp-none', text: dowOf(dd) === 0 ? 'Sunday: the OPD is closed. No duty set.' : 'No duty set for this day.' }));
            agenda.appendChild(sec);
        }
        box.appendChild(agenda);
    }

    // Surgery / Anesthesiology aren't booked through the OPD: what their
    // pop-up and day-summary row say instead of a booked count.
    function dutyKind(doc) { return doc.abbr === 'ANES' ? 'Anesthesia / OR duty' : 'Surgery duty'; }
    var NOT_BOOKABLE = 'Not bookable (not OPD)';

    function setDept(id) { state.dept = id; state.hl = 0; closePop(); updatePrintLink(); renderAll(); }
    function setHl(id) { state.hl = state.hl === id ? 0 : id; closePop(); renderAll(); }

    // ---- doctor pop-up ----------------------------------------------------------------
    var pop = el('div', { class: 'dc-pop', role: 'dialog', 'aria-modal': 'false', hidden: true });
    document.body.appendChild(pop);
    var popOpener = null;

    function closePop() {
        if (pop.hidden) return;
        pop.hidden = true;
        if (popOpener && document.contains(popOpener)) popOpener.focus();
        popOpener = null;
    }

    // Surgeries that day (SURG / ANES doctors; includes/duty_calendar.php 'sx'):
    // time, procedure, patient and the workflow status (includes/surgery.php).
    var SX_TONE = { scheduled: 'p-ok', cleared: 'p-ok', on_hold: 'p-full', completed: 'p-ok', cancelled: 'p-lv' };
    function appendSurgeries(box, info) {
        var list = info.sx || [];
        box.appendChild(el('div', { class: 'dc-kv' }, [el('span', { text: 'Surgeries' }), el('b', { text: list.length ? String(list.length) : 'None' })]));
        list.forEach(function (x) {
            box.appendChild(el('div', { class: 'dc-sx' }, [
                el('div', null, [el('b', { text: x.t + ' · ' + x.p }), el('span', { text: x.pt })]),
                el('span', { class: 'dc-pill ' + (SX_TONE[x.st] || 'p-ok'), text: x.sl }),
                x.na ? el('em', { text: 'No anesthesiologist assigned' }) : null
            ]));
        });
    }

    function openPop(e, doc, day) {
        e.stopPropagation();
        var date = dateOf(day);
        var info = dayInfo(doc, date) || { k: 'off', b: 0 };
        var leave = info.k === 'leave';
        var full = !leave && info.m > 0 && info.b >= info.m;
        var past = date < state.data.today;
        var pill = leave ? ['On leave', 'p-lv'] : full ? ['Fully booked', 'p-full'] : info.k === 'half' ? ['Half day', 'p-ok'] : ['On duty', 'p-ok'];
        var limit = info.m || doc.limit;
        var pct = limit ? Math.min(100, Math.round(info.b / limit * 100)) : 0;

        if (!doc.opd && !leave) pill = ['On duty', 'p-ok'];

        pop.textContent = '';
        pop.setAttribute('aria-label', doc.full);
        pop.appendChild(el('button', { type: 'button', class: 'dc-pop-x', 'aria-label': 'Close', onclick: closePop }, ['✕']));
        pop.appendChild(el('h4', { style: 'color:' + doc.color, text: doc.full }));
        pop.appendChild(el('div', { class: 's', text: doc.dept + ' · ' + longDate(day) }));
        pop.appendChild(el('div', { style: 'margin-top:10px' }, [el('span', { class: 'dc-pill ' + pill[1], text: pill[0] })]));
        if (leave) {
            pop.appendChild(el('div', { class: 'dc-kv', style: 'margin-top:8px' }, [el('span', { text: 'Leave' }), el('b', { text: info.r || 'On leave' })]));
            if (info.b) pop.appendChild(el('div', { class: 'dc-kv' }, [el('span', { text: 'Still booked' }), el('b', { text: String(info.b) })]));
        } else if (!doc.opd) {
            // Surgery / Anesthesiology: no OPD booking, so no booked count.
            pop.appendChild(el('div', { class: 'dc-kv', style: 'margin-top:8px' }, [el('span', { text: 'Duty' }), el('b', { text: dutyKind(doc) })]));
            pop.appendChild(el('div', { class: 'dc-kv' }, [el('span', { text: 'Patient booking' }), el('b', { text: NOT_BOOKABLE })]));
            appendSurgeries(pop, info);
        } else {
            pop.appendChild(el('div', { class: 'dc-kv', style: 'margin-top:8px' }, [el('span', { text: 'Hours' }), el('b', { text: info.h || WHOLE_DAY })]));
            pop.appendChild(el('div', { class: 'dc-kv', style: 'display:block' }, [
                el('div', { style: 'display:flex;justify-content:space-between' }, [el('span', { text: past ? 'Booked (past day)' : 'Booked' }), el('b', { text: info.b + ' / ' + limit })]),
                el('div', { class: 'dc-bar-meter', role: 'img', 'aria-label': info.b + ' of ' + limit + ' booked' }, [el('i', { class: full ? 'full' : '', style: 'width:' + pct + '%' })])
            ]));
        }
        var surname = title(doc.last.split(' ').pop());
        pop.appendChild(el('div', { class: 'dc-pa' }, [
            el('button', { type: 'button', class: 'dc-btn', 'data-dv-open': String(doc.id), 'data-dv-date': date, 'aria-haspopup': 'dialog', onclick: function () { pop.hidden = true; popOpener = null; } }, ['View day']),
            el('button', { type: 'button', class: 'dc-btn', 'aria-pressed': state.hl === doc.id ? 'true' : 'false', onclick: function () { pop.hidden = true; popOpener = null; setHl(doc.id); } }, [state.hl === doc.id ? 'Clear highlight' : 'All ' + surname + ' days'])
        ]));
        pop.appendChild(el('div', { class: 'dc-pa', style: 'margin-top:6px' }, [
            el('a', { class: 'dc-btn', href: '?tab=setup&doctor_id=' + doc.id + '&month=' + encodeURIComponent(state.month) }, ['Edit month'])
        ]));

        popOpener = e.currentTarget;
        pop.hidden = false;
        var r = e.currentTarget.getBoundingClientRect();
        var w = pop.offsetWidth, h = pop.offsetHeight;
        var x = r.left, y = r.bottom + 6;
        if (x + w + 8 > innerWidth) x = innerWidth - w - 8;
        if (y + h + 8 > innerHeight) y = r.top - h - 6;
        pop.style.left = Math.max(8, x) + 'px';
        pop.style.top = Math.max(8, y) + 'px';
        var first = pop.querySelector('.dc-btn');
        if (first) first.focus();
    }

    document.addEventListener('click', function (e) {
        if (!pop.hidden && !e.target.closest('.dc-pop')) closePop();
    });
    window.addEventListener('resize', function () { if (!pop.hidden) closePop(); });
    window.addEventListener('scroll', function () { if (!pop.hidden) { pop.hidden = true; popOpener = null; } }, true);

    // ---- day summary (date number) / confirm dialog ---------------------------------
    var ov = el('div', { class: 'dc-ov', hidden: true });
    var panel = el('div', { class: 'dc-panel', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'dcPanelTitle' });
    ov.appendChild(panel);
    document.body.appendChild(ov);
    var ovOpener = null;
    var ovOnClose = null;
    ov.addEventListener('click', function (e) { if (e.target === ov) closeOv(); });

    function openOv(build, opener, onClose) {
        closePop();
        panel.textContent = '';
        build(panel);
        ovOpener = opener || document.activeElement;
        ovOnClose = onClose || null;
        ov.hidden = false;
        document.body.classList.add('al-panel-open');
        var f = panel.querySelector('.dc-x');
        if (f) f.focus();
    }
    function closeOv() {
        if (ov.hidden) return;
        ov.hidden = true;
        document.body.classList.remove('al-panel-open');
        var cb = ovOnClose;
        ovOnClose = null;
        if (ovOpener && document.contains(ovOpener)) ovOpener.focus();
        if (cb) cb();
    }

    function openDay(day) {
        var d = state.data, date = dateOf(day), dow = dowOf(day);
        var onDuty = d.doctors.filter(function (doc) { return isOn(dayInfo(doc, date)); });
        openOv(function (p) {
            p.appendChild(el('button', { type: 'button', class: 'dc-x', 'aria-label': 'Close', onclick: closeOv }, ['✕']));
            p.appendChild(el('h3', { id: 'dcPanelTitle', text: longDate(day, true) }));
            p.appendChild(el('div', { class: 's', text: onDuty.length + (onDuty.length === 1 ? ' doctor' : ' doctors') + ' on duty' }));
            d.departments.forEach(function (dp) {
                var list = d.doctors.filter(function (doc) { return doc.dept_id === dp.id && dayInfo(doc, date); });
                var sec = el('div', { class: 'dc-dsec' }, [el('h5', { style: 'color:' + dp.color }, [el('i', { style: 'background:' + dp.color }), dp.name.toUpperCase()])]);
                if (list.length) {
                    list.forEach(function (doc) {
                        var info = dayInfo(doc, date);
                        var leave = info.k === 'leave';
                        var full = !leave && info.m > 0 && info.b >= info.m;
                        sec.appendChild(el('div', { class: 'dc-row' + (leave ? ' leave' : '') }, [
                            el('b', { style: 'color:' + doc.color, text: doc.full }),
                            leave ? el('span', null, [el('span', { class: 'dc-pill p-lv', text: 'On leave' }), info.r ? ' ' + info.r : ''])
                                : !doc.opd ? el('span', null, [dutyKind(doc) + ' · Patient booking: ' + NOT_BOOKABLE])
                                : el('span', null, [(info.h || WHOLE_DAY) + ' · ' + info.b + ' / ' + (info.m || doc.limit) + ' booked ', full ? el('span', { class: 'dc-pill p-full', text: 'Full' }) : null]),
                            el('button', { type: 'button', class: 'dc-btn dc-btn-sm', 'data-dv-open': String(doc.id), 'data-dv-date': date, 'aria-haspopup': 'dialog', onclick: function () { closeOv(); } }, ['View day'])
                        ]));
                    });
                    if (dp.opd && dow !== 0 && !list.some(function (doc) { return isOn(dayInfo(doc, date)); })) {
                        sec.appendChild(el('div', { class: 'dc-none', text: "No doctor on duty. Patients can't book " + dp.name + ' this day.' }));
                    }
                } else if (!dp.opd) {
                    sec.appendChild(el('div', { class: 'dc-note', text: 'No doctor scheduled. ' + dp.name + " isn't booked through the OPD." }));
                } else if (dow === 0) {
                    sec.appendChild(el('div', { class: 'dc-note', text: 'No doctor scheduled (Sunday, the OPD is closed).' }));
                } else {
                    sec.appendChild(el('div', { class: 'dc-none', text: "No doctor scheduled. Patients can't book " + dp.name + ' this day.' }));
                }
                p.appendChild(sec);
            });
        }, null);
    }

    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        if (!ov.hidden) { e.preventDefault(); closeOv(); return; }
        if (!pop.hidden) { e.preventDefault(); closePop(); }
    });

    // =========================================================================
    // Set up by doctor
    // =========================================================================
    function editDoctor() { return doctorById(state.doctor); }

    function startEditor() {
        var d = state.data;
        if (!doctorById(state.doctor)) state.doctor = d.doctors.length ? d.doctors[0].id : 0;
        var doc = editDoctor();
        state.set = {};
        state.sel = null;
        state.dirty = false;
        if (doc) doc.editor.forEach(function (x) { state.set[x] = true; });

        var ds = $('dcDoctor');
        ds.textContent = '';
        var groups = {};
        d.doctors.forEach(function (x) {
            if (!groups[x.dept]) {
                groups[x.dept] = el('optgroup', { label: x.dept });
                ds.appendChild(groups[x.dept]);
            }
            groups[x.dept].appendChild(el('option', { value: String(x.id), selected: x.id === state.doctor, text: x.code + ' · ' + x.full }));
        });
    }

    function editable(day) {
        var date = dateOf(day), doc = editDoctor();
        // Past days: only until an admin publishes the month (server rule too).
        if (date < state.data.today && (!doc || doc.published)) return false;
        var info = doc && dayInfo(doc, date);
        return !(info && info.k === 'leave');
    }
    function isLeaveDay(doc, date) { var i = dayInfo(doc, date); return !!i && i.k === 'leave'; }

    function othersOnDuty(doc, date) {
        return state.data.doctors.filter(function (x) {
            return x.id !== doc.id && x.dept_id === doc.dept_id && isOn(dayInfo(x, date));
        }).length;
    }

    function setChanged() { state.dirty = true; renderSetup(); }

    function renderSetup() {
        var d = state.data, doc = editDoctor();
        var cal = $('dcSetupCal');
        cal.textContent = '';
        if (!doc) {
            cal.appendChild(el('div', { class: 'dc-loading', style: 'grid-column:1/-1', text: 'No doctors to schedule.' }));
            return;
        }
        $('dcPublishLbl').textContent = d.short;
        var over = dateOf(d.days_in_month) < d.today;

        // status line
        var st = $('dcSetupStatus');
        st.textContent = '';
        if (doc.published) {
            st.className = 'dc-status pub';
            st.appendChild(el('b', { text: d.label + ' is published' }));
            st.appendChild(document.createTextNode(' · ' + doc.published_info + '. Booking follows these dates.'));
        } else {
            var pastNote = dateOf(1) < d.today ? ' Days before today can be corrected until you publish.' : '';
            st.className = 'dc-status draft';
            if (doc.converted) {
                st.appendChild(el('b', { text: d.label + ' was converted from the old weekly schedule' }));
                st.appendChild(document.createTextNode(' · patients can book these dates now. Check them and publish.' + pastNote));
            } else if (doc.editor.length) {
                st.appendChild(el('b', { text: d.label + ' is not published by an admin yet' }));
                st.appendChild(document.createTextNode(' · patients can book these dates.' + pastNote));
            } else {
                st.appendChild(el('b', { text: 'No duty dates in ' + d.label + ' yet' }));
                st.appendChild(document.createTextNode(" · patients can't book " + doc.name + ' this month until you add days and publish.' + pastNote));
            }
        }
        if (state.dirty) {
            st.appendChild(el('span', { text: ' · ' }));
            st.appendChild(el('b', { text: 'Changes not published yet.' }));
        }

        DOW.forEach(function (x) { cal.appendChild(el('div', { class: 'dc-dow', text: x })); });
        for (var i = 0; i < d.first_dow; i++) cal.appendChild(el('div', { class: 'dc-day out' }));
        var nOn = 0, nLeave = 0, nGap = 0;
        for (var day = 1; day <= d.days_in_month; day++) {
            var date = dateOf(day), info = dayInfo(doc, date), leave = isLeaveDay(doc, date);
            var on = !!state.set[date] && !leave;
            var past = date < d.today && doc.published; // locked
            if (on) nOn++;
            if (leave) nLeave++;
            var kids = [el('span', { class: 'dc-num', text: String(day) })];
            if (leave) {
                kids.push(el('span', { class: 'dc-leave', title: info.r || '', text: 'On leave' }));
            } else if (on) {
                var half = info && info.k === 'half';
                kids.push(el('span', { class: 'dc-duty' + (half ? ' half' : ''), title: half ? info.h : WHOLE_DAY }, half
                    ? [el('span', { class: 'lg', text: info.h }), el('span', { class: 'sm', text: '½' })]
                    : [el('span', { class: 'lg', text: '8 AM – 5 PM' }), el('span', { class: 'sm', text: '8–5' })]));
            }
            if (info && info.b && (on || leave)) kids.push(el('span', { class: 'dc-bk', text: info.b + ' booked' }));
            if (doc.opd && dowOf(day) !== 0) {
                var others = othersOnDuty(doc, date);
                if (others > 0) {
                    kids.push(el('span', { class: 'dc-deptln', text: others + ' other ' + doc.abbr + (others === 1 ? ' dr' : ' drs') }));
                } else if (!on) {
                    nGap++;
                    kids.push(el('span', { class: 'dc-deptln gap', text: 'No ' + doc.abbr + ' doctor' }));
                }
            }
            var label = longDate(day) + (leave ? ', on leave' : on ? ', on duty' : ', off') + (past ? ', past (can’t change)' : '');
            cal.appendChild(el('div', {
                class: 'dc-day' + (on ? ' on' : '') + (state.sel === date ? ' sel' : '') + (date === d.today ? ' today' : '') + (past ? ' past' : '') + (leave ? ' lv' : ''),
                role: 'button', tabindex: past || leave ? '-1' : '0', 'aria-pressed': on ? 'true' : 'false', 'aria-disabled': past || leave ? 'true' : null,
                'aria-label': label, 'data-day': String(day)
            }, kids));
        }
        var rest = (7 - (d.first_dow + d.days_in_month) % 7) % 7;
        for (var j = 0; j < rest; j++) cal.appendChild(el('div', { class: 'dc-day out' }));

        // Repeat every week
        var wk = $('dcWeek');
        wk.textContent = '';
        for (var w = 0; w < 7; w++) {
            var days = weekdayDays(w), allOn = days.length > 0 && days.every(function (dd) { return state.set[dateOf(dd)]; });
            wk.appendChild(el('button', { type: 'button', class: allOn ? 'on' : '', 'aria-pressed': allOn ? 'true' : 'false', disabled: !days.length, title: 'Every ' + DOW_LONG[w], 'aria-label': 'Every ' + DOW_LONG[w], 'data-wd': String(w) }, [DOW_1[w]]));
        }

        // This month
        $('dcSumDays').textContent = String(nOn);
        $('dcSumLeave').textContent = String(nLeave);
        var gapRow = $('dcSumGapRow');
        gapRow.hidden = !doc.opd;
        $('dcSumDept').textContent = doc.abbr;
        $('dcSumGap').textContent = String(nGap);
        $('dcSumGap').className = nGap ? 'bad' : '';

        $('dcCopy').disabled = over;
        $('dcClear').disabled = over;
        $('dcPublish').disabled = over;
        renderSelected();
    }

    function weekdayDays(w) {
        var out = [];
        for (var day = 1; day <= state.data.days_in_month; day++) {
            if (dowOf(day) === w && editable(day)) out.push(day);
        }
        return out;
    }

    function renderSelected() {
        var box = $('dcSelBody'), t = $('dcSelTitle');
        box.textContent = '';
        if (!state.sel || !state.set[state.sel]) {
            t.textContent = 'Selected day';
            box.appendChild(el('p', { class: 'dc-small', text: 'Click a day on the calendar to put the doctor on duty. Click it again to select it, apply it to every same weekday this month, or remove it.' }));
            return;
        }
        var day = parseInt(state.sel.slice(8), 10), doc = editDoctor(), info = dayInfo(doc, state.sel);
        t.textContent = longDate(day);
        var half = info && info.k === 'half';
        box.appendChild(el('div', { class: 'dc-kv' }, [el('span', { text: 'On duty' }), el('b', { text: half ? 'Half day · ' + info.h : 'Whole day · 8:00 AM – 5:00 PM' })]));
        if (info && info.b) box.appendChild(el('div', { class: 'dc-kv' }, [el('span', { text: 'Booked' }), el('b', { text: info.b + ' / ' + (info.m || doc.limit) })]));
        if (half) box.appendChild(el('p', { class: 'dc-small', style: 'margin-top:6px', text: 'The doctor set a half day for this date in My Schedule; it stays a half day.' }));
        var wd = DOW_LONG[dowOf(day)];
        box.appendChild(el('div', { class: 'dc-selacts' }, [
            el('button', { type: 'button', class: 'dc-btn', onclick: function () { applyWeekday(dowOf(day)); } }, ['Apply to every ' + wd]),
            el('button', { type: 'button', class: 'dc-btn', style: 'color:var(--gm-red-700)', onclick: function () { delete state.set[state.sel]; state.sel = null; setChanged(); } }, ['Remove day'])
        ]));
    }

    function applyWeekday(w) {
        weekdayDays(w).forEach(function (dd) { state.set[dateOf(dd)] = true; });
        setChanged();
    }

    function clickDay(day) {
        var date = dateOf(day), doc = editDoctor();
        if (date < state.data.today && doc.published) { toast("Past days can't be changed once the month is published."); return; }
        if (isLeaveDay(doc, date)) { toast(doc.name + ' is on leave that day (from their own My Schedule).'); return; }
        if (!state.set[date]) {
            state.set[date] = true;
            state.sel = null;
            setChanged();
        } else {
            state.sel = state.sel === date ? null : date;
            renderSetup();
        }
        var c = $('dcSetupCal').querySelector('[data-day="' + day + '"]');
        if (c) c.focus();
    }

    function wireSetup() {
        var cal = $('dcSetupCal');
        cal.addEventListener('click', function (e) {
            var c = e.target.closest('[data-day]');
            if (c) clickDay(parseInt(c.getAttribute('data-day'), 10));
        });
        cal.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter' && e.key !== ' ') return;
            var c = e.target.closest('[data-day]');
            if (!c) return;
            e.preventDefault();
            clickDay(parseInt(c.getAttribute('data-day'), 10));
        });
        $('dcWeek').addEventListener('click', function (e) {
            var b = e.target.closest('[data-wd]');
            if (!b || b.disabled) return;
            var w = parseInt(b.getAttribute('data-wd'), 10), days = weekdayDays(w);
            var allOn = days.every(function (dd) { return state.set[dateOf(dd)]; });
            days.forEach(function (dd) {
                if (allOn) delete state.set[dateOf(dd)];
                else state.set[dateOf(dd)] = true;
            });
            if (state.sel && !state.set[state.sel]) state.sel = null;
            setChanged();
        });
        $('dcDoctor').addEventListener('change', function () {
            var id = parseInt(this.value, 10);
            if (state.dirty && !confirm('You have changes that are not published yet. Leave them?')) {
                this.value = String(state.doctor);
                return;
            }
            state.doctor = id;
            syncUrl();
            startEditor();
            render();
        });
        $('dcCopy').addEventListener('click', function () {
            var doc = editDoctor();
            if (!doc.prev_weekdays.length) { toast(doc.name + ' had no duty days last month.'); return; }
            for (var day = 1; day <= state.data.days_in_month; day++) {
                if (!editable(day)) continue;
                if (doc.prev_weekdays.indexOf(dowOf(day)) !== -1) state.set[dateOf(day)] = true;
                else delete state.set[dateOf(day)];
            }
            state.sel = null;
            toast('Copied last month: every ' + doc.prev_weekdays.map(function (w) { return DOW_LONG[w]; }).join(', ') + ' (leave days skipped).');
            setChanged();
        });
        $('dcClear').addEventListener('click', function () {
            for (var day = 1; day <= state.data.days_in_month; day++) {
                if (editable(day)) delete state.set[dateOf(day)];
            }
            state.sel = null;
            setChanged();
        });
        $('dcPublish').addEventListener('click', function () { publish(false); });
        window.addEventListener('beforeunload', function (e) {
            if (state.dirty) { e.preventDefault(); e.returnValue = ''; }
        });
    }

    function post(action, extra) {
        var body = new URLSearchParams({
            action: action,
            csrf_token: csrf,
            doctor_id: String(state.doctor),
            month: state.month,
            dates: JSON.stringify(Object.keys(state.set).sort())
        });
        Object.keys(extra || {}).forEach(function (k) { body.set(k, extra[k]); });
        return fetch(endpoint, { method: 'POST', credentials: 'same-origin', body: body, headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Something went wrong. Please try again.' }; }); });
    }

    function publish(confirmed) {
        var btn = $('dcPublish');
        btn.disabled = true;
        var run = confirmed ? post('publish', { confirm_move: '1' }) : post('preview').then(function (r) {
            if (!r.ok) return r;
            if (r.affected && r.affected.length) { askMove(r.affected); return null; }
            return post('publish', { confirm_move: '0' });
        });
        run.then(function (r) {
            btn.disabled = false;
            if (!r) return;
            if (!r.ok) {
                if (r.needs_confirm && r.affected) { askMove(r.affected); return; }
                toast(r.error || 'Could not publish. Please try again.');
                return;
            }
            closeOv();
            state.dirty = false;
            toast(r.message);
            state.data = null;
            load(state.month);
        }).catch(function () {
            btn.disabled = false;
            toast('Could not reach the server. Please try again.');
        });
    }

    function askMove(list) {
        var doc = editDoctor();
        openOv(function (p) {
            p.appendChild(el('button', { type: 'button', class: 'dc-x', 'aria-label': 'Close', onclick: closeOv }, ['✕']));
            p.appendChild(el('h3', { id: 'dcPanelTitle', text: list.length === 1 ? '1 booked patient is on a day you removed' : list.length + ' booked patients are on days you removed' }));
            p.appendChild(el('div', { class: 's', text: doc.name + ' · ' + state.data.label }));
            var ul = el('ul', { class: 'dc-alist' });
            list.forEach(function (a) { ul.appendChild(el('li', null, [el('b', { text: a.patient }), el('span', { text: a.when })])); });
            p.appendChild(ul);
            p.appendChild(el('p', { class: 'dc-small', text: "Their appointments stay as they are. They're told the doctor is no longer available that day, and they appear in the doctor's Needs Follow-Up list (My Schedule) and the front desk's Doctor Availability page to be moved." }));
            p.appendChild(el('div', { class: 'dc-macts' }, [
                el('button', { type: 'button', class: 'dc-btn', onclick: closeOv }, ['Cancel']),
                el('button', { type: 'button', class: 'dc-btn dc-btn-d', onclick: function (e) { e.currentTarget.disabled = true; publish(true); } }, ['Remove anyway and move these patients to Needs Follow-Up'])
            ]));
        }, $('dcPublish'));
    }

    // ---- start ---------------------------------------------------------------------------
    var mSel = $('dcMonth');
    if (mSel) mSel.addEventListener('change', function () { goMonth(mSel.value); });
    var prevB = $('dcPrev'), nextB = $('dcNext');
    if (prevB) prevB.addEventListener('click', function () { goMonth(shiftMonth(state.month, -1)); });
    if (nextB) nextB.addEventListener('click', function () { goMonth(shiftMonth(state.month, 1)); });
    if (tab === 'setup') wireSetup();
    load(state.month);
})();

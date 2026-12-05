// assets/js/follow-up.js
// Follow-Up Scheduling picker (doctor/follow-up.php, 2026-10-15):
// patient search, calendar of the doctor's duty days, free times, reason
// quick picks. The page answers ?find= / ?month= / ?day= with JSON; the
// booking itself is checked again on the server (follow-up-process.php).
(function () {
    'use strict';
    var D = window.fuData || {};
    var $ = function (id) { return document.getElementById(id); };
    var form = $('fuForm');
    if (!form) return;

    var state = { patient: D.patient || null, date: D.date || null, slot: D.slot || null, month: null, days: {} };
    var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    var DOW = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

    function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
    function get(url) { return fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.json(); }); }
    function ymd(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
    function parse(s) { var p = s.split('-'); return new Date(+p[0], +p[1] - 1, +p[2]); }
    function time12(dt) { var h = +dt.substr(11, 2), m = dt.substr(14, 2); return (h % 12 || 12) + ':' + m + ' ' + (h < 12 ? 'AM' : 'PM'); }
    function niceDate(s) { var d = parse(s); return ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'][d.getDay()] + ', ' + MONTHS[d.getMonth()].slice(0, 3) + ' ' + d.getDate(); }
    var ignoreQ = D.ignore ? '&ignore=' + D.ignore : '';

    // ---- open / close ------------------------------------------------------
    var openBtn = $('fuOpen');
    if (openBtn) openBtn.addEventListener('click', function () { $('fuClosed').hidden = true; $('fuSched').hidden = false; if ($('fuList')) $('fuList').hidden = true; $('fuFind') && $('fuFind').focus(); if (!state.month) start(); });

    // ---- patient ------------------------------------------------------------
    var find = $('fuFind'), drop = $('fuDrop'), timer = null;
    function showPatient(p) {
        state.patient = p;
        $('fuPatientId').value = p ? p.id : '';
        $('fuPatientBox').hidden = !p;
        $('fuFindBox').hidden = !!p;
        if (p) { $('fuPtAv').textContent = p.initials; $('fuPtName').textContent = p.name; $('fuPtInfo').textContent = p.info + (p.last_seen ? ' · last seen ' + p.last_seen : ''); }
        var act = $('fuActive');
        act.hidden = !(p && p.active);
        if (p && p.active) act.textContent = '⚠ ' + p.name + ' already has an upcoming appointment (' + p.active + '). A patient can only have one at a time — finish or cancel that one first.';
        summary();
    }
    if (find) {
        find.addEventListener('input', function () {
            clearTimeout(timer);
            var q = find.value.trim();
            if (q.length < 2) { drop.hidden = true; return; }
            timer = setTimeout(function () {
                get('follow-up.php?find=' + encodeURIComponent(q)).then(function (d) {
                    var list = d.patients || [];
                    if (!list.length) { drop.innerHTML = '<p class="fu-none">No patient found.</p>'; drop.hidden = false; return; }
                    var html = '', mineShown = false, otherShown = false;
                    list.forEach(function (p, i) {
                        if (p.mine && !mineShown) { html += '<div class="fu-g">Your patients</div>'; mineShown = true; }
                        if (!p.mine && !otherShown) { html += '<div class="fu-g">Other patients</div>'; otherShown = true; }
                        html += '<button type="button" class="fu-o" data-i="' + i + '"><span class="fu-av sm">' + esc(p.initials) + '</span><span><b>' + esc(p.name) + '</b><small>' + esc(p.info) + (p.last_seen ? ' · last seen ' + esc(p.last_seen) : (p.mine ? '' : ' · not seen by you yet')) + '</small>' + (p.active ? '<small class="fu-o-warn">Has an upcoming appointment</small>' : '') + '</span></button>';
                    });
                    drop.innerHTML = html;
                    drop.hidden = false;
                    drop.querySelectorAll('.fu-o').forEach(function (b) {
                        b.addEventListener('click', function () { showPatient(list[+b.dataset.i]); drop.hidden = true; find.value = ''; if (!state.date) document.querySelector('#fuQuick button').click(); });
                    });
                }).catch(function () { drop.hidden = true; });
            }, 250);
        });
        document.addEventListener('click', function (e) { if (!drop.contains(e.target) && e.target !== find) drop.hidden = true; });
    }
    var change = $('fuPtChange');
    if (change) change.addEventListener('click', function () { showPatient(null); find.focus(); });

    // ---- calendar -------------------------------------------------------------
    var grid = $('fuGrid'), monthEl = $('fuMonth');
    function loadMonth(ym) {
        state.month = ym;
        var y = +ym.substr(0, 4), m = +ym.substr(5, 2);
        monthEl.textContent = MONTHS[m - 1] + ' ' + y;
        $('fuPrev').disabled = ym <= D.today.substr(0, 7);
        $('fuNext').disabled = ym >= D.max.substr(0, 7);
        grid.innerHTML = '<p class="fu-hint" style="grid-column:1/-1;padding:20px 0;text-align:center">Loading your schedule…</p>';
        return get('follow-up.php?month=' + ym + ignoreQ).then(function (d) {
            (d.days || []).forEach(function (x) { state.days[x.date] = x; });
            drawMonth();
        });
    }
    function drawMonth() {
        var ym = state.month, y = +ym.substr(0, 4), m = +ym.substr(5, 2);
        var html = DOW.map(function (x) { return '<div class="fu-dn">' + x + '</div>'; }).join('');
        var first = (new Date(y, m - 1, 1).getDay() + 6) % 7;
        for (var i = 0; i < first; i++) html += '<div></div>';
        var n = new Date(y, m, 0).getDate();
        for (var d = 1; d <= n; d++) {
            var key = ym + '-' + String(d).padStart(2, '0'), x = state.days[key] || { state: 'off' };
            var cls = { available: 'av', half: 'half', full: 'full', leave: 'leave', off: 'off', past: 'past' }[x.state] || 'off';
            var label = x.state === 'available' ? x.free + ' free' : x.state === 'half' ? 'Half · ' + x.free : x.state === 'full' ? 'Full' : x.state === 'leave' ? 'Leave' : '';
            var pick = x.state === 'available' || x.state === 'half';
            if (key === state.date) { cls += ' on'; label = 'Picked'; }
            html += '<button type="button" class="fu-d ' + cls + '" data-date="' + key + '"' + (pick ? '' : ' disabled') + ' title="' + esc(x.state === 'leave' ? 'On leave' + (x.reason ? ': ' + x.reason : '') : x.state === 'off' ? 'Not on duty' : x.state === 'full' ? 'No free time' : '') + '">' + d + '<small>' + esc(label) + '</small></button>';
        }
        grid.innerHTML = html;
        grid.querySelectorAll('.fu-d:not([disabled])').forEach(function (b) { b.addEventListener('click', function () { pickDate(b.dataset.date); }); });
    }
    $('fuPrev').addEventListener('click', function () { var y = +state.month.substr(0, 4), m = +state.month.substr(5, 2) - 1; if (m < 1) { m = 12; y--; } loadMonth(y + '-' + String(m).padStart(2, '0')); });
    $('fuNext').addEventListener('click', function () { var y = +state.month.substr(0, 4), m = +state.month.substr(5, 2) + 1; if (m > 12) { m = 1; y++; } loadMonth(y + '-' + String(m).padStart(2, '0')); });

    function pickDate(date, keepSlot) {
        state.date = date;
        if (!keepSlot) state.slot = null;
        if (state.month !== date.substr(0, 7)) { loadMonth(date.substr(0, 7)); } else { drawMonth(); }
        $('fuDayTitle').textContent = 'Free times · ' + niceDate(date);
        var box = $('fuSlots');
        box.innerHTML = '<p class="fu-hint">Loading…</p>';
        get('follow-up.php?day=' + date + ignoreQ).then(function (d) {
            if (!d.slots || !d.slots.length || !d.free) { box.innerHTML = '<p class="fu-hint">No free time left that day.</p>'; summary(); return; }
            var firstFree = null;
            box.innerHTML = '<p class="fu-hint fu-hours">Your hours ' + time12('2000-01-01 ' + d.start) + ' – ' + time12('2000-01-01 ' + d.end) + ' · lunch 11:00 AM – 1:00 PM skipped</p>' + d.slots.map(function (s) {
                if (s.free && !firstFree) firstFree = s.t;
                return '<button type="button" class="' + (s.free ? '' : 'taken') + '" data-t="' + s.t + '"' + (s.free ? '' : ' disabled') + '>' + time12(s.t) + '</button>';
            }).join('');
            if (!state.slot || !d.slots.some(function (s) { return s.t === state.slot && s.free; })) state.slot = firstFree;
            box.querySelectorAll('button:not([disabled])').forEach(function (b) {
                b.classList.toggle('on', b.dataset.t === state.slot);
                b.addEventListener('click', function () { state.slot = b.dataset.t; box.querySelectorAll('button').forEach(function (x) { x.classList.toggle('on', x === b); }); summary(); });
            });
            summary();
        });
    }

    // quick buttons: the first day you can be booked on or after N days from today
    document.querySelectorAll('#fuQuick button').forEach(function (b) {
        b.addEventListener('click', function () {
            document.querySelectorAll('#fuQuick button').forEach(function (x) { x.classList.toggle('on', x === b); });
            var target = new Date(parse(D.today).getTime() + (+b.dataset.days) * 86400000);
            findOpenDay(target, 0);
        });
    });
    function findOpenDay(from, tries) {
        var ym = ymd(from).substr(0, 7);
        var go = function () {
            var d = new Date(from);
            while (ymd(d).substr(0, 7) === ym) {
                var x = state.days[ymd(d)];
                if (x && (x.state === 'available' || x.state === 'half')) { pickDate(ymd(d)); return; }
                d.setDate(d.getDate() + 1);
            }
            if (tries < 2 && ymd(d) <= D.max) findOpenDay(d, tries + 1); else { loadMonth(ym); $('fuSlots').innerHTML = '<p class="fu-hint">No duty day with free time found around then — pick a day on the calendar.</p>'; }
        };
        if (state.days[ymd(from)]) go(); else get('follow-up.php?month=' + ym + ignoreQ).then(function (d) { (d.days || []).forEach(function (x) { state.days[x.date] = x; }); go(); });
    }

    // ---- reason -----------------------------------------------------------------
    var reason = $('fuReason');
    document.querySelectorAll('.fu-chips button').forEach(function (b) {
        b.addEventListener('click', function () { reason.value = b.dataset.reason + (/\.$/.test(b.dataset.reason) ? '' : '.'); summary(); reason.focus(); });
    });
    reason.addEventListener('input', summary);

    // ---- summary + submit ---------------------------------------------------
    function summary() {
        $('fuSlot').value = state.slot || '';
        var ok = state.patient && !state.patient.active && state.slot && reason.value.trim() !== '';
        $('fuSubmit').disabled = !ok;
        $('fuSumMain').textContent = state.patient && state.slot
            ? state.patient.name + ' · ' + niceDate(state.slot.substr(0, 10)) + ' · ' + time12(state.slot)
            : !state.patient ? 'Pick the patient' : !state.slot ? 'Pick a day and a free time' : 'Add the reason';
    }
    form.addEventListener('submit', function (e) {
        if ($('fuSubmit').disabled) { e.preventDefault(); return; }
        $('fuSubmit').disabled = true;
        $('fuSubmit').textContent = 'Saving…';
    });

    // ---- start ---------------------------------------------------------------
    function start() {
        if (state.date) {
            loadMonth(state.date.substr(0, 7)).then(function () { pickDate(state.date, true); });
        } else {
            loadMonth(D.today.substr(0, 7)).then(function () { if (state.patient) document.querySelector('#fuQuick button').click(); });
        }
    }
    showPatient(state.patient);
    if (!$('fuSched').hidden) start();
})();
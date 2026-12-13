// assets/js/admin-reports.js
// Combined Reports page (admin/reports-combined.php), 2026-12-06.
// Filtering is server-side (a plain GET form); this only adds:
//   1. the Period cell shows just the pickers its mode needs and disables
//      the rest, so they never reach the URL;
//   2. a range picked backwards is swapped before the form is sent (the
//      server swaps too);
//   3. dropdowns apply as soon as they change; search and age apply on
//      Enter / Apply;
//   4. the age-group hint under Age range follows what is typed
//      (same wording as includes/age_groups.php);
//   5. empty text boxes are left out of the URL.
(function () {
    'use strict';

    var form = document.querySelector('[data-cr-form]');
    if (!form) return;

    // ---- 1 + 2. Period ----
    var box = form.querySelector('[data-cr-period]');
    var mode = box ? box.querySelector('select[name="period"]') : null;
    var field = function (n) { return box.querySelector('select[name="' + n + '"]'); };
    // Which pickers each mode uses.
    var USES = {
        year: ['y1'],
        month: ['m1', 'y1'],
        mrange: ['m1', 'y1', 'm2', 'y2'],
        yrange: ['y1', 'y2'],
        all: []
    };

    function syncPeriod() {
        if (!mode) return;
        var use = USES[mode.value] || [];
        ['m1', 'y1', 'm2', 'y2'].forEach(function (n) {
            var el = field(n), on = use.indexOf(n) !== -1;
            el.hidden = !on;
            el.disabled = !on;
        });
        box.querySelector('[data-cr-line="1"]').hidden = use.length === 0;
        box.querySelector('[data-cr-line="2"]').hidden = use.indexOf('y2') === -1;
        box.setAttribute('data-mode', mode.value);
    }

    function swapIfBackwards() {
        if (!mode) return;
        var y1 = field('y1'), y2 = field('y2'), m1 = field('m1'), m2 = field('m2'), t;
        if (mode.value === 'yrange' && +y1.value > +y2.value) {
            t = y1.value; y1.value = y2.value; y2.value = t;
        }
        if (mode.value === 'mrange' && (+y1.value * 12 + +m1.value) > (+y2.value * 12 + +m2.value)) {
            t = y1.value; y1.value = y2.value; y2.value = t;
            t = m1.value; m1.value = m2.value; m2.value = t;
        }
    }

    if (mode) {
        syncPeriod();
        mode.addEventListener('change', syncPeriod);
    }

    // ---- 3. Dropdowns apply on change ----
    form.querySelectorAll('select[data-cr-auto]').forEach(function (sel) {
        sel.addEventListener('change', function () {
            if (form.requestSubmit) form.requestSubmit(); else { prepare(); form.submit(); }
        });
    });

    // ---- 4. Age-group hint ----
    var hint = form.querySelector('[data-cr-age-hint]');
    var ageFrom = form.querySelector('input[name="af"]');
    var ageTo = form.querySelector('input[name="at"]');
    if (hint && ageFrom && ageTo) {
        var bands = [];
        try { bands = JSON.parse(hint.getAttribute('data-bands')) || []; } catch (e) { bands = []; }
        var num = function (el) { return /^\d+$/.test(el.value.trim()) ? parseInt(el.value, 10) : null; };
        var label = function (f, t) {
            if (f === null && t === null) return '';
            if (f !== null && t !== null && f > t) { var x = f; f = t; t = x; }
            var lo = f === null ? 0 : f, hi = t === null ? Infinity : t;
            var hit = bands.filter(function (b) { return lo <= (b.max === null ? Infinity : b.max) && hi >= b.min; });
            if (!hit.length) return '';
            if (hit.length === bands.length) return 'All ages';
            var s = hit.length === 1 ? hit[0].label : hit[0].label + ' to ' + hit[hit.length - 1].label;
            if (hit.every(function (b) { return b.minor; })) s += hit.length === 1 ? ' (minor)' : ' (minors)';
            return s;
        };
        var update = function () {
            var t = label(num(ageFrom), num(ageTo));
            hint.textContent = t;
            hint.hidden = t === '';
        };
        ageFrom.addEventListener('input', update);
        ageTo.addEventListener('input', update);
    }

    // ---- 5. Clean URL ----
    function prepare() {
        swapIfBackwards();
        syncPeriod();
        form.querySelectorAll('input[type="search"], input[data-search-box], input[type="number"]').forEach(function (el) {
            if (el.value.trim() === '') el.disabled = true;
        });
    }
    form.addEventListener('submit', prepare);
    // Back/forward cache: re-enable anything disabled on the way out.
    window.addEventListener('pageshow', function () {
        form.querySelectorAll('input[disabled]').forEach(function (el) { if (el.type !== 'hidden') el.disabled = false; });
        syncPeriod();
    });
})();

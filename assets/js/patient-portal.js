/* assets/js/patient-portal.js
   Patient portal (2026-10-15): instant search + filters over a card list.
     <div class="pp-filters" data-pp-filters="#rxList">
       <input type="text" data-search-box data-pp-search="#rxList">     the search box
       <select data-pp-filter="doctor">                    filled from the cards
       <input type="date" data-pp-from> / data-pp-to       date range
       <button data-pp-reset>                              Clear (shown when anything is set)
     <span data-pp-count="#rxList"></span>                 "3 of 8 shown"
     <div id="rxList"> <article class="pp-item" data-f-doctor="Dr. X" data-date="2026-10-15" data-search="extra words">
   A card shows when it contains EVERY typed word (any order, not case-
   sensitive) AND matches every dropdown AND falls inside the dates. A
   dropdown lists only the values on the page; one with fewer than two
   values is hidden. Esc clears the search. A card with class is-click also
   opens with Enter/Space. Nothing is sent to the server - the panels above
   the list are what change the page. */
(function () {
    'use strict';

    function norm(s) { return (s || '').toLowerCase().replace(/\s+/g, ' '); }

    function bind(bar) {
        var sel = bar.getAttribute('data-pp-filters');
        var list = document.querySelector(sel);
        if (!list) return;
        var items = Array.prototype.slice.call(list.querySelectorAll('.pp-item'));
        var input = bar.querySelector('[data-pp-search]');
        var from = bar.querySelector('[data-pp-from]');
        var to = bar.querySelector('[data-pp-to]');
        var reset = bar.querySelector('[data-pp-reset]');
        var selects = Array.prototype.slice.call(bar.querySelectorAll('[data-pp-filter]'));
        var count = document.querySelector('[data-pp-count="' + sel + '"]');
        var none = document.createElement('div');
        none.className = 'pp-nomatch';
        none.hidden = true;
        none.textContent = 'Nothing matches your search or filters.';
        list.appendChild(none);
        var hay = items.map(function (el) { return norm(el.textContent + ' ' + (el.getAttribute('data-search') || '')); });

        selects.forEach(function (s) {
            var key = 'data-f-' + s.getAttribute('data-pp-filter');
            var seen = {};
            items.forEach(function (el) { var v = el.getAttribute(key); if (v) seen[v] = true; });
            var vals = Object.keys(seen).sort();
            vals.forEach(function (v) { var o = document.createElement('option'); o.value = v; o.textContent = v; s.appendChild(o); });
            if (vals.length < 2) s.hidden = true;
        });
        if (items.length < 2) {
            Array.prototype.forEach.call(bar.querySelectorAll('.pp-date-f'), function (l) { l.hidden = true; });
        }

        // Phones: the Filters button (pp_toolbar) opens / closes the dropdowns
        // and dates and shows how many are set. It hides itself when the page
        // has no filter to offer.
        var ftoggle = bar.querySelector('[data-pp-ftoggle]');
        var fn = bar.querySelector('[data-pp-fn]');
        if (ftoggle) {
            var offered = selects.some(function (s) { return !s.hidden; }) ||
                Array.prototype.some.call(bar.querySelectorAll('.pp-date-f'), function (l) { return !l.hidden; });
            if (!offered) ftoggle.remove(); else ftoggle.addEventListener('click', function () {
                var open = bar.classList.toggle('is-open');
                ftoggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            });
        }

        function run() {
            var words = input ? norm(input.value).trim().split(' ').filter(Boolean) : [];
            var f = from && from.value, t = to && to.value;
            var active = words.length > 0 || !!f || !!t;
            selects.forEach(function (s) { if (s.value) active = true; });
            var shown = 0;
            items.forEach(function (el, i) {
                var ok = words.every(function (w) { return hay[i].indexOf(w) !== -1; });
                if (ok) selects.forEach(function (s) {
                    if (s.value && el.getAttribute('data-f-' + s.getAttribute('data-pp-filter')) !== s.value) ok = false;
                });
                var d = el.getAttribute('data-date') || '';
                if (ok && f && (!d || d < f)) ok = false;
                if (ok && t && (!d || d > t)) ok = false;
                el.hidden = !ok;
                if (ok) shown++;
            });
            none.hidden = shown !== 0 || items.length === 0;
            if (reset) reset.hidden = !active;
            if (fn) {
                var set = selects.filter(function (s) { return s.value; }).length + (f ? 1 : 0) + (t ? 1 : 0);
                fn.textContent = set;
                fn.hidden = set === 0;
            }
            if (count) count.textContent = active ? shown + ' of ' + items.length + ' shown' : items.length + (items.length === 1 ? ' record' : ' records');
        }

        if (input) {
            input.addEventListener('input', run);
            input.addEventListener('keydown', function (e) { if (e.key === 'Escape') { input.value = ''; run(); } });
        }
        selects.forEach(function (s) { s.addEventListener('change', run); });
        [from, to].forEach(function (d) { if (d) d.addEventListener('change', run); });
        if (reset) reset.addEventListener('click', function () {
            if (input) input.value = '';
            selects.forEach(function (s) { s.value = ''; });
            if (from) from.value = '';
            if (to) to.value = '';
            run();
        });
        run();
    }

    document.addEventListener('keydown', function (e) {
        if ((e.key === 'Enter' || e.key === ' ') && e.target.classList && e.target.classList.contains('is-click')) {
            e.preventDefault();
            e.target.click();
        }
    });

    document.addEventListener('DOMContentLoaded', function () {
        Array.prototype.forEach.call(document.querySelectorAll('[data-pp-filters]'), bind);
    });
})();
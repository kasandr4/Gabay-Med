/* assets/js/list-search.js
   GabayMed — instant search + filters for history tables (2026-09-30,
   panel revision "recent should be on top, with searchable features",
   then "add filters too").

   Usage: put a search box right before a table and point it at the table:

     <div class="list-search">
       <input type="text" data-search-box data-list-search="#myTable" placeholder="Search...">
     </div>
     <table id="myTable">
       <thead><tr>
         <th data-filter-date>Date</th>   <- adds From / To date boxes
         <th data-filter="All Statuses">Status</th>  <- adds a dropdown
                                          (the value is its "all" label)
         ...

   - Search: rows must contain EVERY typed word (any order, not case-
     sensitive). Rows can add extra searchable text with data-search="...".
   - Dropdowns list the values actually in that column (so there are never
     empty or outdated choices); a column with only one value gets none.
   - Date range reads the dates shown in the marked column ("Sep 30, 2026"
     or "Sep 30, 2026 2:00 PM"); rows without a date are hidden while a
     range is set.
   - Everything combines; "Clear" resets all of it, Esc clears the search.
     A count ("4 of 16 shown") and a "No matches" line appear.
   Nothing is sent to the server - it filters the rows already on the page,
   so the page's newest-first order is kept. */
(function () {
    'use strict';

    var MONTHS = { jan: 1, feb: 2, mar: 3, apr: 4, may: 5, jun: 6, jul: 7, aug: 8, sep: 9, oct: 10, nov: 11, dec: 12 };

    function injectStyles() {
        if (document.getElementById('list-search-styles')) return;
        var css =
            '.list-search{display:flex;align-items:center;gap:10px;margin:0 0 14px;flex-wrap:wrap}' +
            '.list-search.list-search-inset{padding:14px 16px 0}' +
            '.list-search input[type=search],.list-search input[data-search-box]{flex:1 1 240px;max-width:380px;height:40px;padding:0 12px 0 36px;border:1px solid var(--border,var(--gm-n-200));border-radius:10px;font:inherit;font-size:14px;background:var(--gm-white) url("data:image/svg+xml,%3Csvg xmlns=\'http://www.w3.org/2000/svg\' width=\'16\' height=\'16\' viewBox=\'0 0 24 24\' fill=\'none\' stroke=\'%238a9a9a\' stroke-width=\'2\' stroke-linecap=\'round\' stroke-linejoin=\'round\'%3E%3Ccircle cx=\'11\' cy=\'11\' r=\'8\'/%3E%3Cline x1=\'21\' y1=\'21\' x2=\'16.65\' y2=\'16.65\'/%3E%3C/svg%3E") no-repeat 12px center}' +
            '.list-search select,.list-search input[type=date]{height:40px;padding:0 10px;border:1px solid var(--border,var(--gm-n-200));border-radius:10px;font:inherit;font-size:13.5px;background:var(--gm-white);color:inherit;max-width:220px}' +
            '.list-search input:focus,.list-search select:focus{outline:none;border-color:var(--teal,var(--gm-primary));box-shadow:0 0 0 3px rgb(var(--gm-primary-rgb) / .12)}' +
            '.list-search .ls-range{display:inline-flex;align-items:center;gap:6px;font-size:12.5px;color:var(--text-muted,var(--gm-n-600));font-weight:500}' +
            '.list-search .ls-clear{height:40px;padding:0 14px;border:1px solid var(--border,var(--gm-n-200));border-radius:10px;background:var(--gm-white);font:inherit;font-size:13.5px;font-weight:600;cursor:pointer;color:inherit}' +
            '.list-search .ls-clear:hover{background:var(--gm-n-50)}' +
            '.list-search-count{font-size:12.5px;color:var(--text-muted,var(--gm-n-600));font-weight:500}' +
            '.list-search-empty{padding:18px 4px;text-align:center;font-size:14px;color:var(--text-muted,var(--gm-n-600))}' +
            // Phone (2026-10-16): the From / To boxes used to run past the
            // right edge (cut off) - now they share one full-width row.
            '@media (max-width:640px){.list-search .ls-range{display:flex;width:100%}.list-search .ls-range{flex-wrap:wrap}.list-search .ls-range input[type=date]{flex:1 1 130px;min-width:0;max-width:none}.list-search select{flex:1 1 calc(50% - 5px);max-width:none}.list-search input[type=search],.list-search input[data-search-box]{max-width:none}}';
        var style = document.createElement('style');
        style.id = 'list-search-styles';
        style.textContent = css;
        document.head.appendChild(style);
    }

    function cellText(cell) {
        return cell ? (cell.textContent || '').replace(/\s+/g, ' ').trim() : '';
    }

    /** "Sep 30, 2026" / "September 30, 2026 2:00 PM" -> "2026-09-30", else "". */
    function parseDate(text) {
        var m = /([A-Za-z]{3})[a-z]*\.? (\d{1,2}), (\d{4})/.exec(text);
        if (!m || !MONTHS[m[1].toLowerCase()]) return '';
        var mm = MONTHS[m[1].toLowerCase()], dd = parseInt(m[2], 10);
        return m[3] + '-' + (mm < 10 ? '0' : '') + mm + '-' + (dd < 10 ? '0' : '') + dd;
    }

    function setup(input) {
        var table = document.querySelector(input.getAttribute('data-list-search'));
        if (!table || !table.tBodies.length) return;
        var rows = Array.prototype.slice.call(table.tBodies[0].rows);
        if (!rows.length) return;
        var bar = input.closest('.list-search') || input.parentElement;
        var headers = table.tHead ? Array.prototype.slice.call(table.tHead.rows[0].cells) : [];

        // Cards with no inner padding (the patient pages): keep off the edge.
        if (bar.parentElement && parseFloat(getComputedStyle(bar.parentElement).paddingTop) < 4) {
            bar.classList.add('list-search-inset');
        }

        rows.forEach(function (row) {
            row._searchText = ((row.textContent || '') + ' ' + (row.getAttribute('data-search') || ''))
                .toLowerCase().replace(/\s+/g, ' ');
        });

        // ---- Dropdown filters ------------------------------------------------
        var selects = [];
        headers.forEach(function (th, index) {
            if (!th.hasAttribute('data-filter')) return;
            var label = cellText(th);
            var values = {};
            rows.forEach(function (row) {
                var v = cellText(row.cells[index]);
                if (v && v !== '—' && v !== '-') values[v] = true;
            });
            var list = Object.keys(values).sort(function (a, b) { return a.localeCompare(b); });
            if (list.length < 2) return; // nothing to choose between
            var select = document.createElement('select');
            select.setAttribute('aria-label', 'Filter by ' + label);
            var allLabel = th.getAttribute('data-filter') || ('All ' + label);
            select.innerHTML = '<option value="">' + allLabel + '</option>' +
                list.map(function (v) {
                    var esc = v.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');
                    return '<option value="' + esc + '">' + esc + '</option>';
                }).join('');
            select._column = index;
            selects.push(select);
            bar.appendChild(select);
        });

        // ---- Date range --------------------------------------------------------
        var dateColumn = -1;
        headers.some(function (th, index) {
            if (th.hasAttribute('data-filter-date')) { dateColumn = index; return true; }
            return false;
        });
        var from = null, to = null;
        if (dateColumn >= 0) {
            rows.forEach(function (row) { row._date = parseDate(cellText(row.cells[dateColumn])); });
            var range = document.createElement('span');
            range.className = 'ls-range';
            var label = cellText(headers[dateColumn]);
            from = document.createElement('input');
            from.type = 'date';
            from.setAttribute('aria-label', label + ' from');
            to = document.createElement('input');
            to.type = 'date';
            to.setAttribute('aria-label', label + ' to');
            range.appendChild(document.createTextNode(label + ' from'));
            range.appendChild(from);
            range.appendChild(document.createTextNode('to'));
            range.appendChild(to);
            bar.appendChild(range);
        }

        var clear = document.createElement('button');
        clear.type = 'button';
        clear.className = 'ls-clear';
        clear.textContent = 'Clear';
        clear.hidden = true;
        bar.appendChild(clear);

        var count = document.createElement('span');
        count.className = 'list-search-count';
        count.setAttribute('aria-live', 'polite');
        bar.appendChild(count);

        var empty = document.createElement('p');
        empty.className = 'list-search-empty';
        empty.hidden = true;
        empty.textContent = 'No matches. Try a different word or filter, or press Clear.';
        table.insertAdjacentElement('afterend', empty);

        function apply() {
            var words = input.value.toLowerCase().trim().split(/\s+/).filter(Boolean);
            var picks = selects.filter(function (s) { return s.value !== ''; });
            var lo = from && from.value ? from.value : '';
            var hi = to && to.value ? to.value : '';
            var active = words.length || picks.length || lo || hi;
            var shown = 0;

            rows.forEach(function (row) {
                var ok = words.every(function (w) { return row._searchText.indexOf(w) !== -1; });
                ok = ok && picks.every(function (s) { return cellText(row.cells[s._column]) === s.value; });
                if (ok && (lo || hi)) {
                    ok = row._date !== '' && (!lo || row._date >= lo) && (!hi || row._date <= hi);
                }
                row.hidden = !ok;
                if (ok) shown++;
            });

            empty.hidden = shown > 0;
            table.hidden = shown === 0;
            clear.hidden = !active;
            count.textContent = active ? shown + ' of ' + rows.length + ' shown' : '';
        }

        input.addEventListener('input', apply);
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && input.value) {
                input.value = '';
                apply();
            }
        });
        selects.forEach(function (s) { s.addEventListener('change', apply); });
        if (from) { from.addEventListener('change', apply); to.addEventListener('change', apply); }
        clear.addEventListener('click', function () {
            input.value = '';
            selects.forEach(function (s) { s.value = ''; });
            if (from) { from.value = ''; to.value = ''; }
            apply();
            input.focus();
        });
        if (input.value) apply();
    }

    function init() {
        injectStyles();
        Array.prototype.forEach.call(document.querySelectorAll('input[data-list-search]'), setup);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
/* assets/js/responsive-fixes.js
   GabayMed - small layout fixes for phones and tablets, on every portal page
   (2026-10-18, panel revision: "check the flexibility of all the portals -
   other devices should see it smoothly"). Loaded by every portal's
   includes/sidebar.php.

   1. WIDE TABLES SCROLL INSIDE THEIR CARD. A table wider than the screen
      used to push the whole page sideways (e.g. Inspect Deliveries, the
      doctor's "Results to review"). Every table that isn't already inside
      a scrolling box is wrapped in one, so only the table scrolls. Tables
      added later by scripts (pop-ups, drawers) are wrapped too. A table can
      opt out with data-no-scroll-wrap.
   2. A FADE SHOWS THERE IS MORE TABLE (2026-12-14, Group B). Any box that
      scrolls a table sideways - our own wrapper or a page's .table-wrap -
      and any tab strip that scrolls (.tabs-nav, .rp-tabs) fades out at the edge that has more to swipe to, and only there: at
      the start there is no left fade, at the end no right fade. The fade
      is a mask with an eased, multi-stop ramp, so it shows over cell
      backgrounds too (the old shadow hid behind them).
   3. NO ZOOM-IN ON PHONES. iPhones zoom the page in when you tap a box whose
      text is smaller than 16px; on phone widths every box uses 16px text.
   4. BIGGER TAP TARGETS (2026-10-18, second check). On phones and tablets the
      menu button, the bell and the show-password eye are at least 40 x 40px
      (they were 32-34px), so they're easy to hit with a thumb. The icons
      themselves stay the same size.
   5. "VIEW" BUTTON INSTEAD OF A WIDE TABLE ON PHONES (2026-12-17). On a
      screen up to 640px wide, a table that doesn't fit its card keeps only
      its first columns (2, or 3 when they fit) and gets a View button on each
      row. View opens a panel from the bottom with the rest of that row -
      every hidden column with its heading, including the row's buttons. A
      button or link in the panel closes it and presses the real one in the
      row, so every page script keeps working. Tables that fit are left
      alone, and so are tables you type into (counts, prices, results).
      A table can opt out with data-no-row-view, or set how many columns
      stay with data-rv-keep="2". */
(function () {
    'use strict';

    // Eased ramp (t = share of the fade width, a = how visible the content is).
    // Starts steep and settles, so the edge looks soft instead of banded.
    var RAMP = [[0, 0], [.19, .262], [.34, .459], [.47, .618], [.565, .722], [.65, .806],
        [.73, .874], [.802, .925], [.861, .958], [.91, .979], [.952, .992], [1, 1]];
    function stop(a, pos) { return 'rgb(0 0 0 / ' + a + ') ' + pos; }
    var left = RAMP.map(function (p) { return stop(p[1], 'calc(var(--gm-fl) * ' + p[0] + ')'); });
    var right = RAMP.slice().reverse().map(function (p) { return stop(p[1], 'calc(100% - var(--gm-fr) * ' + p[0] + ')'); });
    var mask = 'linear-gradient(to right,' + left.concat(right).join(',') + ')';

    var css = document.createElement('style');
    css.textContent =
        '.gm-tscroll{width:100%;max-width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch}' +
        '.gm-tscroll>table{margin-bottom:0}' +
        '.gm-xfade{--gm-fl:0px;--gm-fr:0px}' +
        '.gm-xfade.gm-xf-l{--gm-fl:36px}' +
        '.gm-xfade.gm-xf-r{--gm-fr:36px}' +
        '.gm-xfade.gm-xf-l,.gm-xfade.gm-xf-r{-webkit-mask-image:' + mask + ';mask-image:' + mask + '}' +
        '@media (max-width:768px){' +
        'input:not([type=checkbox]):not([type=radio]):not([type=range]):not([type=file]),select,textarea{font-size:16px !important}' +
        '#sidebarToggle,.sidebar-toggle,.hamburger-btn,.bell-btn{min-width:40px;min-height:40px;justify-content:center;align-items:center}' +
        '.toggle-password{min-width:40px;min-height:40px;justify-content:center;right:2px}' +
        '}';
    document.head.appendChild(css);

    function scroller(el) {
        for (var p = el.parentElement; p && p !== document.body; p = p.parentElement) {
            var ox = getComputedStyle(p).overflowX;
            if (ox === 'auto' || ox === 'scroll') return p;
        }
        return null;
    }

    /* ---------- the edge fade ---------- */
    function edges(box) {
        var ox = getComputedStyle(box).overflowX;
        var max = (ox === 'auto' || ox === 'scroll') ? box.scrollWidth - box.clientWidth : 0;
        var x = box.scrollLeft;
        box.classList.toggle('gm-xf-l', max > 1 && x > 1);
        box.classList.toggle('gm-xf-r', max > 1 && x < max - 1);
    }

    var ro = 'ResizeObserver' in window ? new ResizeObserver(function (list) {
        list.forEach(function (e) { edges(e.target); });
    }) : null;

    function fade(box) {
        if (!box || box.dataset.gmXf) return;
        box.dataset.gmXf = '1';
        box.classList.add('gm-xfade');
        box.addEventListener('scroll', function () { edges(box); }, { passive: true });
        if (ro) ro.observe(box);
        edges(box);
    }

    /* ---------- the wrapper ---------- */
    function wrap(table) {
        if (!table || table.dataset.gmWrapped || table.hasAttribute('data-no-scroll-wrap')) return;
        if (!table.closest('.main-content, main')) return;   // only page content
        if (table.parentElement && table.parentElement.closest('table')) return; // nested table
        if (getComputedStyle(table).display === 'block') { table.dataset.gmWrapped = '1'; return; } // already a phone card list
        table.dataset.gmWrapped = '1';
        var box = scroller(table);
        if (!box) {
            box = document.createElement('div');
            box.className = 'gm-tscroll';
            table.parentNode.insertBefore(box, table);
            box.appendChild(table);
        }
        fade(box);
    }

    // .np-kinds: the kind chips on the Notifications page (2026-12-17).
    var STRIPS = '.tabs-nav, .rp-tabs, .np-kinds';

    function run(root) {
        if (!root || !root.querySelectorAll) return;
        if (root.tagName === 'TABLE') wrap(root);
        root.querySelectorAll('table').forEach(wrap);
        if (root.matches && root.matches(STRIPS)) fade(root);
        root.querySelectorAll(STRIPS).forEach(fade);
    }

    function start() {
        run(document);
        if (!ro) window.addEventListener('resize', function () {
            document.querySelectorAll('.gm-xfade').forEach(edges);
        });
        if ('MutationObserver' in window) {
            new MutationObserver(function (list) {
                list.forEach(function (m) {
                    m.addedNodes.forEach(function (n) { if (n.nodeType === 1) run(n); });
                });
            }).observe(document.body, { childList: true, subtree: true });
        }
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
})();


/* ---------- 5. "View" button instead of a wide table on phones ---------- */
(function () {
    'use strict';
    var PHONE = window.matchMedia('(max-width: 640px)');
    var VIEW_W = 70;   // room kept for the View column (px)

    // Colours come from assets/css/tokens.css (2026-12-18). Every page that
    // loads this script has it: the sidebar's portal-sidebar.css and the
    // public pages' stylesheets all import it.
    var css = document.createElement('style');
    css.textContent =
        '.gm-rv-hide{display:none !important}' +
        'table[data-gm-rv-on]{min-width:0 !important;width:100% !important;table-layout:auto}' +
        'table[data-gm-rv-on]>*>tr>*:not(.gm-rv-col){white-space:normal !important;overflow-wrap:break-word;min-width:0 !important;max-width:none !important}' +
        // long codes (reference numbers) may break anywhere, but not in the first column (times, request numbers)
        'table[data-gm-rv-on]>*>tr>td:not(:first-child):not(.gm-rv-col),table[data-gm-rv-on]>*>tr>td:not(:first-child):not(.gm-rv-col) *{white-space:normal !important;overflow-wrap:anywhere}' +
        'th.gm-rv-col,td.gm-rv-col{width:1%;white-space:nowrap;text-align:right;padding-left:4px !important;padding-right:4px !important}' +
        '.gm-rv-btn{font:inherit;font-size:13px;font-weight:600;min-height:36px;padding:6px 10px;border-radius:10px;' +
        'border:1px solid var(--gm-primary);background:var(--gm-surface);color:var(--gm-primary-700);cursor:pointer}' +
        '.gm-rv-btn:focus-visible{outline:3px solid var(--gm-primary);outline-offset:2px}' +
        '.gm-rv-back{position:fixed;inset:0;background:rgb(var(--gm-dark-900-rgb) / .45);z-index:2000;display:flex;align-items:flex-end;justify-content:center}' +
        '.gm-rv-sheet{background:var(--gm-surface);color:var(--gm-text);width:100%;max-width:560px;max-height:85vh;overflow:auto;border-radius:18px 18px 0 0;' +
        'padding:8px 18px calc(18px + env(safe-area-inset-bottom));box-shadow:0 -8px 30px rgb(var(--gm-deep-rgb) / .18)}' +
        '.gm-rv-grip{width:40px;height:4px;border-radius:4px;background:var(--gm-n-300);margin:4px auto 10px}' +
        '.gm-rv-head{display:flex;align-items:flex-start;gap:12px;margin-bottom:6px}' +
        '.gm-rv-title{flex:1;font-weight:700;font-size:17px;line-height:1.3}' +
        '.gm-rv-sub{font-weight:400;font-size:14px;color:var(--gm-text-muted);margin-top:2px}' +
        '.gm-rv-x{border:0;background:var(--gm-n-75);border-radius:10px;min-width:40px;min-height:40px;font-size:20px;line-height:1;cursor:pointer;color:var(--gm-text)}' +
        '.gm-rv-list{margin:0}' +
        '.gm-rv-list dt{font-size:12px;font-weight:600;color:var(--gm-text-muted);margin-top:12px}' +
        '.gm-rv-list dd{margin:3px 0 0;font-size:15px;overflow-wrap:anywhere}' +
        '.gm-rv-list dd:empty::before{content:"—";color:var(--gm-text-muted)}' +
        '@media (prefers-reduced-motion:no-preference){.gm-rv-sheet{animation:gmRvUp .18s ease-out}}' +
        '@keyframes gmRvUp{from{transform:translateY(24px);opacity:.6}to{transform:none;opacity:1}}';
    document.head.appendChild(css);

    function headCells(table) {
        var row = table.tHead && table.tHead.rows[0];
        if (!row) {
            var first = table.rows[0];
            if (first && first.querySelector('th')) row = first;
        }
        return row;
    }
    function text(el) { return (el && el.textContent || '').replace(/\s+/g, ' ').trim(); }
    // what a kept cell shows, as 'Name · details', minus avatar initials and one-letter badges
    function lines(el) {
        if (!el) return '';
        var parts = [], last = null, cur = '';
        var w = document.createTreeWalker(el, NodeFilter.SHOW_TEXT, null);
        for (var n = w.nextNode(); n; n = w.nextNode()) {
            var t = n.nodeValue.replace(/\s+/g, ' ').trim();
            if (t.length < 2 || (t.length <= 2 && (n.parentElement.textContent || '').trim().length <= 2)) continue;
            var blk = n.parentElement;
            while (blk !== el && /^inline/.test(getComputedStyle(blk).display)) blk = blk.parentElement;
            if (last !== null && blk !== last) { parts.push(cur); cur = ''; }
            cur = cur ? cur + ' ' + t : t;
            last = blk;
        }
        if (cur) parts.push(cur);
        return parts.join(' \u00b7 ');
    }
    function box(table) {
        for (var p = table.parentElement; p && p !== document.body; p = p.parentElement) {
            var ox = getComputedStyle(p).overflowX;
            if (ox === 'auto' || ox === 'scroll' || ox === 'hidden') return p;
        }
        return table.parentElement;
    }
    // index of each cell, counting colspans
    function cellAt(row, idx) {
        var i = 0;
        for (var c = 0; c < row.cells.length; c++) {
            if (i === idx) return row.cells[c];
            i += row.cells[c].colSpan || 1;
        }
        return null;
    }

    function dataRows(table, head) {
        var out = [];
        Array.prototype.forEach.call(table.tBodies.length ? table.tBodies : [table], function (b) {
            Array.prototype.forEach.call(b.rows, function (r) { if (r !== head) out.push(r); });
        });
        return out;
    }

    function prepRow(table, row) {
        if (row.dataset.gmRv) return;
        var n = +table.dataset.gmRvCols, keep = +table.dataset.gmRvKeep;
        // empty-state / group rows: one wide cell, leave as is
        if (row.cells.length === 1 && (row.cells[0].colSpan || 1) > 1) { row.dataset.gmRv = 'skip'; return; }
        row.dataset.gmRv = '1';
        for (var i = keep; i < n; i++) { var c = cellAt(row, i); if (c) c.classList.add('gm-rv-hide'); }
        var td = document.createElement('td');
        td.className = 'gm-rv-col';
        var b = document.createElement('button');
        b.type = 'button'; b.className = 'gm-rv-btn'; b.textContent = 'View';
        b.setAttribute('aria-haspopup', 'dialog');
        b.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); open(table, row, b); });
        td.appendChild(b);
        row.appendChild(td);
    }

    function apply(table) {
        if (table.dataset.gmRvOn || table.hasAttribute('data-no-row-view')) return;
        if (table.closest('.gm-rv-sheet, dialog, [role=dialog], .modal')) return;
        if (table.parentElement && table.parentElement.closest('table')) return;
        if (getComputedStyle(table).display === 'block') return;    // already cards
        // tables you type into (stock counts, prices, result entry) keep scrolling sideways
        if (table.querySelector('tbody input:not([type=hidden]):not([type=submit]):not([type=button]), tbody select, tbody textarea')) return;
        var head = headCells(table);
        if (!head || head.cells.length < 3) return;
        var b = box(table), avail = (b ? b.clientWidth : table.clientWidth);
        if (table.scrollWidth <= avail + 4) return;                 // fits: nothing to do
        var cols = 0, widths = [];
        Array.prototype.forEach.call(head.cells, function (c) { cols += c.colSpan || 1; widths.push(c.getBoundingClientRect().width); });
        var keep = +table.getAttribute('data-rv-keep') || 0;
        if (!keep) {
            var sum = 0; keep = 0;
            for (var i = 0; i < widths.length && keep < 3; i++) {
                if (keep >= 1 && sum + widths[i] > avail - VIEW_W) break;
                sum += widths[i]; keep++;
            }
            keep = Math.max(2, Math.min(keep, 3));   // the first two columns name the row (time + patient, request + patient)
        }
        if (keep >= cols) return;
        table.dataset.gmRvOn = '1';
        table.dataset.gmRvCols = cols;
        table.dataset.gmRvKeep = keep;
        for (var h = keep; h < cols; h++) { var hc = cellAt(head, h); if (hc) hc.classList.add('gm-rv-hide'); }
        var th = document.createElement(head.cells[0] && head.cells[0].tagName === 'TH' ? 'th' : 'td');
        th.className = 'gm-rv-col'; th.innerHTML = '<span class="gm-sr" style="position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)">Details</span>';
        head.appendChild(th);
        dataRows(table, head).forEach(function (r) { prepRow(table, r); });
        // rows that scripts add later (filters, live refresh)
        table._gmRvMo = new MutationObserver(function () {
            dataRows(table, head).forEach(function (r) { prepRow(table, r); });
        });
        table._gmRvMo.observe(table, { childList: true, subtree: true });
    }

    function undo(table) {
        if (!table.dataset.gmRvOn) return;
        if (table._gmRvMo) table._gmRvMo.disconnect();
        table.querySelectorAll('.gm-rv-col').forEach(function (c) { c.remove(); });
        table.querySelectorAll('.gm-rv-hide').forEach(function (c) { c.classList.remove('gm-rv-hide'); });
        table.querySelectorAll('tr[data-gm-rv]').forEach(function (r) { delete r.dataset.gmRv; });
        delete table.dataset.gmRvOn;
    }

    var openState = null;
    function close() {
        if (!openState) return;
        var s = openState; openState = null;
        s.back.remove();
        document.removeEventListener('keydown', s.key, true);
        document.body.style.overflow = s.ovf;
        if (s.btn && document.contains(s.btn)) s.btn.focus();
    }

    function open(table, row, btn) {
        close();
        var head = headCells(table), n = +table.dataset.gmRvCols, keep = +table.dataset.gmRvKeep;
        var back = document.createElement('div');
        back.className = 'gm-rv-back';
        var sheet = document.createElement('div');
        sheet.className = 'gm-rv-sheet';
        sheet.setAttribute('role', 'dialog'); sheet.setAttribute('aria-modal', 'true');
        var title = lines(cellAt(row, 0)), sub = keep > 1 ? lines(cellAt(row, 1)) : '';
        if (!title || title === '\u2014' || title === '-') { title = sub; sub = ''; }
        if (sub === title) sub = '';
        sheet.innerHTML = '<div class="gm-rv-grip"></div><div class="gm-rv-head"><div class="gm-rv-title"></div>' +
            '<button type="button" class="gm-rv-x" aria-label="Close">&times;</button></div><dl class="gm-rv-list"></dl>';
        sheet.querySelector('.gm-rv-title').textContent = title || 'Details';
        if (sub) { var sd = document.createElement('div'); sd.className = 'gm-rv-sub'; sd.textContent = sub; sheet.querySelector('.gm-rv-title').appendChild(sd); }
        sheet.setAttribute('aria-label', title || 'Details');
        var dl = sheet.querySelector('.gm-rv-list');
        var SEL = 'a[href], button, [role=button], input[type=submit], input[type=button], summary';
        for (var i = keep; i < n; i++) {
            var cell = cellAt(row, i);
            if (!cell) continue;
            var label = text(cellAt(head, i));
            var dt = document.createElement('dt'); dt.textContent = label || ' ';
            var dd = document.createElement('dd');
            // a copy of the cell; its buttons and links press the real ones in the row,
            // so every page script (which looks for the row) keeps working
            var copy = cell.cloneNode(true);
            copy.querySelectorAll('[id]').forEach(function (e) { e.removeAttribute('id'); });
            var real = cell.querySelectorAll(SEL), fake = copy.querySelectorAll(SEL);
            Array.prototype.forEach.call(fake, function (f, k) {
                var r = real[k];
                if (!r) return;
                f.addEventListener('click', function (e) {
                    e.preventDefault(); e.stopPropagation();
                    close();
                    r.click();
                });
            });
            while (copy.firstChild) dd.appendChild(copy.firstChild);
            if (label) dl.appendChild(dt);
            dl.appendChild(dd);
        }
        back.appendChild(sheet);
        document.body.appendChild(back);
        var key = function (e) {
            if (e.key === 'Escape') { e.preventDefault(); close(); }
            if (e.key === 'Tab') {   // keep focus inside the panel
                var f = sheet.querySelectorAll('a[href],button:not([disabled]),input:not([disabled]),select,textarea,[tabindex]:not([tabindex="-1"])');
                if (!f.length) return;
                var first = f[0], last = f[f.length - 1];
                if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
                else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
            }
        };
        openState = { back: back, key: key, btn: btn, ovf: document.body.style.overflow };
        document.body.style.overflow = 'hidden';
        back.addEventListener('click', function (e) { if (e.target === back) close(); });
        sheet.querySelector('.gm-rv-x').addEventListener('click', close);
        document.addEventListener('keydown', key, true);
        sheet.querySelector('.gm-rv-x').focus();
    }

    function scan() {
        if (!PHONE.matches) { document.querySelectorAll('table[data-gm-rv-on]').forEach(undo); return; }
        document.querySelectorAll('.main-content table, main table').forEach(apply);
    }

    var t = null;
    function later() { clearTimeout(t); t = setTimeout(scan, 150); }
    function start() {
        scan();
        // tables added later (tabs, filters, pop-ups that render tables)
        new MutationObserver(function (list) {
            for (var i = 0; i < list.length; i++) {
                for (var j = 0; j < list[i].addedNodes.length; j++) {
                    var nd = list[i].addedNodes[j];
                    if (nd.nodeType === 1 && (nd.tagName === 'TABLE' || (nd.querySelector && nd.querySelector('table')))) { later(); return; }
                }
            }
        }).observe(document.body, { childList: true, subtree: true });
        if (PHONE.addEventListener) PHONE.addEventListener('change', function () { close(); scan(); });
        // a table hidden in a closed tab has no width yet: check again when tabs change
        document.addEventListener('click', function (e) { if (e.target.closest('[role=tab], .tab-btn, .tabs-nav button, .rp-tabs button')) later(); });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { setTimeout(start, 0); });
    else setTimeout(start, 0);
})();

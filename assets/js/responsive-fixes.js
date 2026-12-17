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
      themselves stay the same size. */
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

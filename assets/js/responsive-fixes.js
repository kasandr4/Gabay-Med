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
   2. NO ZOOM-IN ON PHONES. iPhones zoom the page in when you tap a box whose
      text is smaller than 16px; on phone widths every box uses 16px text.
   3. BIGGER TAP TARGETS (2026-10-18, second check). On phones and tablets the
      menu button, the bell and the show-password eye are at least 40 x 40px
      (they were 32-34px), so they're easy to hit with a thumb. The icons
      themselves stay the same size. */
(function () {
    'use strict';

    var css = document.createElement('style');
    css.textContent =
        // The soft shadow at an edge shows there is more of the table to swipe to.
        '.gm-tscroll{width:100%;max-width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch;' +
        'background:linear-gradient(to right,#fff 30%,rgba(255,255,255,0)),linear-gradient(to left,#fff 30%,rgba(255,255,255,0)) 100% 0,' +
        'radial-gradient(farthest-side at 0 50%,rgba(15,40,50,.14),rgba(15,40,50,0)),radial-gradient(farthest-side at 100% 50%,rgba(15,40,50,.14),rgba(15,40,50,0)) 100% 0;' +
        'background-repeat:no-repeat;background-size:40px 100%,40px 100%,14px 100%,14px 100%;background-attachment:local,local,scroll,scroll}' +
        '.gm-tscroll>table{margin-bottom:0}' +
        '@media (max-width:768px){' +
        'input:not([type=checkbox]):not([type=radio]):not([type=range]):not([type=file]),select,textarea{font-size:16px !important}' +
        '#sidebarToggle,.sidebar-toggle,.hamburger-btn,.bell-btn{min-width:40px;min-height:40px;justify-content:center;align-items:center}' +
        '.toggle-password{min-width:40px;min-height:40px;justify-content:center;right:2px}' +
        '}';
    document.head.appendChild(css);

    function scrolls(el) {
        for (var p = el.parentElement; p && p !== document.body; p = p.parentElement) {
            var ox = getComputedStyle(p).overflowX;
            if (ox === 'auto' || ox === 'scroll') return true;
        }
        return false;
    }

    function wrap(table) {
        if (!table || table.dataset.gmWrapped || table.hasAttribute('data-no-scroll-wrap')) return;
        if (!table.closest('.main-content, main')) return;   // only page content
        if (table.parentElement && table.parentElement.closest('table')) return; // nested table
        if (getComputedStyle(table).display === 'block') { table.dataset.gmWrapped = '1'; return; } // already a phone card list
        table.dataset.gmWrapped = '1';
        if (scrolls(table)) return;
        var box = document.createElement('div');
        box.className = 'gm-tscroll';
        table.parentNode.insertBefore(box, table);
        box.appendChild(table);
    }

    function run(root) {
        if (!root || !root.querySelectorAll) return;
        if (root.tagName === 'TABLE') wrap(root);
        root.querySelectorAll('table').forEach(wrap);
    }

    function start() {
        run(document);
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
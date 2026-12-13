/* assets/js/portal-sidebar.js
   Behaviour of the portal sidebar (2026-12-13, approved design
   docs/bento-dashboards-draft.html). Markup: includes/portal_sidebar.php.
   Loaded right after the sidebar markup on every portal page.

   - Groups fold (accordion): only one open at a time. If the window is too
     short for the menu, every group but the one holding the current page closes.
   - The menu scrolls with a thin scrollbar; fades at the top / bottom show
     there is more.
   - Edge button or Ctrl+B folds the sidebar to the icon rail (remembered in
     localStorage 'gm.sidebar'). In the rail a group icon opens a flyout with
     its modules (hover or click; Enter / Space / ArrowRight from the keyboard,
     arrows to move, Escape to close); single links show a tooltip.
   - Phones / tablets: the hamburger opens the off-canvas menu; a link, the
     overlay or Escape closes it; Tab stays inside while it is open. */
(function () {
    'use strict';
    var sb = document.getElementById('sidebar');
    if (!sb || !sb.classList.contains('gms') || sb.dataset.gmsReady) return;
    sb.dataset.gmsReady = '1';

    var root = document.documentElement;
    var family = sb.dataset.family === 'patient' ? 'patient' : 'portal';
    var nav = document.getElementById('gmsNav');
    var edge = document.getElementById('sbCollapseBtn');
    var fly = document.getElementById('gmsFly');
    var tip = document.getElementById('gmsTip');
    var toggleBtn = document.getElementById('sidebarToggle');
    var overlay = document.getElementById(family === 'patient' ? 'sidebar-overlay' : 'sidebarOverlay');
    var KEY = 'gm.sidebar';

    function isDesk() { return root.classList.contains('gms-desk'); }
    function isRail() { return root.classList.contains('gms-rail'); }
    function sync() { if (window.gmsSidebarSync) window.gmsSidebarSync(); }
    function groups() { return Array.prototype.slice.call(nav.querySelectorAll('.gms-grp')); }
    function activeGroup() {
        var a = nav.querySelector('.gms-sub a.active');
        return a ? a.closest('.gms-grp') : null;
    }

    /* ---------------- fades: the list has more above / below ---------------- */
    function fades() {
        if (!nav) return;
        var top = nav.scrollTop > 2;
        var more = nav.scrollTop + nav.clientHeight < nav.scrollHeight - 2;
        nav.style.setProperty('--ft', top ? '18px' : '0px');
        nav.style.setProperty('--fb', more ? '26px' : '0px');
    }

    /* ---------------- accordion ---------------- */
    function setOpen(g, open) {
        groups().forEach(function (x) {
            var o = x === g ? open : false;
            x.classList.toggle('open', o);
            var h = x.querySelector('.gms-gh');
            if (h && !isRail()) h.setAttribute('aria-expanded', o ? 'true' : 'false');
        });
        requestAnimationFrame(fades);
        setTimeout(fades, 320);
    }

    // Too short for the menu (zoomed in, small laptop): keep only the
    // current page's group open.
    function fitNav() {
        if (!nav || isRail()) { fades(); return; }
        if (nav.scrollHeight > nav.clientHeight + 1) {
            var act = activeGroup();
            groups().forEach(function (g) {
                if (g !== act && g.classList.contains('open')) {
                    g.classList.remove('open');
                    var h = g.querySelector('.gms-gh');
                    if (h) h.setAttribute('aria-expanded', 'false');
                }
            });
        }
        fades();
    }

    // Keep the current module in view (scroll the menu, never the page).
    function reveal() {
        var a = nav && (nav.querySelector('.gms-link.active, .gms-sub a.active') || nav.querySelector('.gms-gh.has-active'));
        if (!a) return;
        if (isRail() && a.closest('.gms-sub')) a = a.closest('.gms-grp').querySelector('.gms-gh');
        var n = nav.getBoundingClientRect(), r = a.getBoundingClientRect();
        if (!n.height || !r.height) return;
        if (r.top < n.top || r.bottom > n.bottom) {
            nav.scrollTop += (r.top - n.top) - (n.height - r.height) / 2;
        }
        fades();
    }

    /* ---------------- rail: flyout + tooltip ---------------- */
    var flyFor = null, flyTimer = null;

    function hideTip() { if (tip) tip.classList.remove('show'); }
    function showTip(el) {
        if (!tip || !isRail()) return;
        var t = el.getAttribute('data-tip');
        if (!t) return;
        tip.textContent = t;
        var r = el.getBoundingClientRect();
        tip.style.left = (r.right + 12) + 'px';
        tip.style.top = Math.max(8, r.top + r.height / 2 - 13) + 'px';
        tip.classList.add('show');
    }

    function flyItems() { return Array.prototype.slice.call(fly.querySelectorAll('a')); }

    function hideFly(returnFocus) {
        clearTimeout(flyTimer);
        if (!fly || !flyFor) return;
        var h = flyFor.querySelector('.gms-gh');
        fly.classList.remove('show');
        fly.setAttribute('aria-hidden', 'true');
        if (h) {
            h.classList.remove('is-flying');
            h.setAttribute('aria-expanded', 'false');
            if (returnFocus) h.focus();
        }
        flyFor = null;
    }

    function showFly(g, focusFirst) {
        clearTimeout(flyTimer);
        hideTip();
        if (!fly) return;
        var h = g.querySelector('.gms-gh');
        if (flyFor === g && fly.classList.contains('show')) {
            if (focusFirst && flyItems()[0]) flyItems()[0].focus();
            return;
        }
        if (flyFor) hideFly(false);
        flyFor = g;
        fly.innerHTML = '';
        var title = document.createElement('div');
        title.className = 'gms-ft';
        title.textContent = g.getAttribute('data-g') || '';
        fly.appendChild(title);
        fly.setAttribute('aria-label', title.textContent);
        g.querySelectorAll('.gms-sub a').forEach(function (src) {
            var a = src.cloneNode(true);
            a.setAttribute('role', 'menuitem');
            a.setAttribute('tabindex', '-1');
            fly.appendChild(a);
        });
        var r = h.getBoundingClientRect();
        fly.style.left = Math.max(r.right + 12, sb.getBoundingClientRect().right + 8) + 'px';
        fly.style.top = '0px';
        fly.classList.add('show');
        fly.setAttribute('aria-hidden', 'false');
        var top = Math.min(r.top - 8, window.innerHeight - fly.offsetHeight - 12);
        fly.style.top = Math.max(12, top) + 'px';
        h.classList.add('is-flying');
        h.setAttribute('aria-expanded', 'true');
        if (focusFirst) {
            var first = fly.querySelector('a.active') || flyItems()[0];
            if (first) first.focus();
        }
    }

    function laterHideFly() {
        clearTimeout(flyTimer);
        flyTimer = setTimeout(function () { hideFly(false); }, 250);
    }

    if (fly) {
        fly.addEventListener('mouseenter', function () { clearTimeout(flyTimer); });
        fly.addEventListener('mouseleave', laterHideFly);
        fly.addEventListener('keydown', function (e) {
            var items = flyItems(), i = items.indexOf(document.activeElement);
            if (e.key === 'ArrowDown') { e.preventDefault(); (items[i + 1] || items[0]).focus(); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); (items[i - 1] || items[items.length - 1]).focus(); }
            else if (e.key === 'Home') { e.preventDefault(); items[0].focus(); }
            else if (e.key === 'End') { e.preventDefault(); items[items.length - 1].focus(); }
            else if (e.key === 'Escape' || e.key === 'ArrowLeft') { e.preventDefault(); e.stopPropagation(); hideFly(true); }
            else if (e.key === 'Tab') { hideFly(true); }
        });
        fly.addEventListener('focusout', function (e) {
            if (flyFor && !fly.contains(e.relatedTarget) && !flyFor.contains(e.relatedTarget)) hideFly(false);
        });
    }

    /* ---------------- clicks / keys in the menu ---------------- */
    if (nav) {
        nav.addEventListener('click', function (e) {
            var h = e.target.closest('.gms-gh');
            if (!h) return;
            e.preventDefault();
            var g = h.closest('.gms-grp');
            if (isRail()) {
                if (flyFor === g && fly.classList.contains('show')) hideFly(false);
                else showFly(g, e.detail === 0); // keyboard "click" moves focus into it
                return;
            }
            setOpen(g, !g.classList.contains('open'));
        });

        nav.addEventListener('keydown', function (e) {
            var h = e.target.closest && e.target.closest('.gms-gh');
            if (h && isRail() && (e.key === 'ArrowRight' || e.key === 'ArrowDown' && flyFor === h.closest('.gms-grp'))) {
                e.preventDefault();
                showFly(h.closest('.gms-grp'), true);
            }
            // Up / down between the rail icons.
            if (isRail() && (e.key === 'ArrowDown' || e.key === 'ArrowUp') && e.target.matches('.gms-link, .gms-gh') && !(h && flyFor)) {
                var all = Array.prototype.slice.call(nav.querySelectorAll('.gms-link, .gms-gh'));
                var i = all.indexOf(e.target);
                var next = all[e.key === 'ArrowDown' ? i + 1 : i - 1];
                if (next) { e.preventDefault(); next.focus(); }
            }
        });

        nav.addEventListener('mouseover', function (e) {
            if (!isRail()) return;
            var h = e.target.closest('.gms-gh');
            if (h) { showFly(h.closest('.gms-grp'), false); return; }
            var l = e.target.closest('.gms-link');
            if (l) { if (flyFor) laterHideFly(); showTip(l); }
        });
        nav.addEventListener('mouseout', function (e) {
            if (e.target.closest('.gms-link')) hideTip();
        });
        nav.addEventListener('mouseleave', function () { if (flyFor) laterHideFly(); hideTip(); });
        nav.addEventListener('focusin', function (e) {
            if (!isRail()) return;
            var l = e.target.closest('.gms-link');
            if (l) showTip(l);
            if (flyFor && !e.target.closest('.gms-grp')) hideFly(false);
        });
        nav.addEventListener('focusout', hideTip);
        nav.addEventListener('scroll', function () { fades(); hideTip(); if (flyFor) hideFly(false); }, { passive: true });
    }

    // Tooltips on the user card and Log Out in the rail.
    sb.querySelectorAll('.gms-bottom [data-tip]').forEach(function (el) {
        el.addEventListener('mouseenter', function () { showTip(el); });
        el.addEventListener('mouseleave', hideTip);
        el.addEventListener('focus', function () { showTip(el); });
        el.addEventListener('blur', hideTip);
    });

    /* ---------------- collapse / expand ---------------- */
    function renderEdge() {
        if (!edge) return;
        var c = root.classList.contains('sb-collapsed');
        var label = c ? 'Expand sidebar' : 'Collapse sidebar';
        edge.setAttribute('aria-expanded', c ? 'false' : 'true');
        edge.setAttribute('aria-label', label);
        edge.title = label + ' (Ctrl+B)';
        // Group buttons describe the accordion when expanded, the flyout in the rail.
        groups().forEach(function (g) {
            var h = g.querySelector('.gms-gh');
            if (!h) return;
            if (isRail()) { h.setAttribute('aria-haspopup', 'menu'); h.setAttribute('aria-expanded', 'false'); }
            else { h.removeAttribute('aria-haspopup'); h.setAttribute('aria-expanded', g.classList.contains('open') ? 'true' : 'false'); }
        });
    }

    function setCollapsed(c) {
        try { localStorage.setItem(KEY, c ? 'collapsed' : 'expanded'); } catch (e) {}
        sync();
        hideFly(false);
        hideTip();
        renderEdge();
        setTimeout(function () { fitNav(); reveal(); }, 320);
    }

    if (edge) edge.addEventListener('click', function () { setCollapsed(!root.classList.contains('sb-collapsed')); });

    function editable(el) {
        return el && (el.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName));
    }

    document.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && !e.altKey && !e.shiftKey && (e.key === 'b' || e.key === 'B')) {
            if (!isDesk() || editable(document.activeElement)) return;
            e.preventDefault();
            setCollapsed(!root.classList.contains('sb-collapsed'));
        }
        if (e.key === 'Escape' && flyFor) hideFly(true);
    });

    document.addEventListener('mousedown', function (e) {
        if (flyFor && !fly.contains(e.target) && !flyFor.contains(e.target)) hideFly(false);
    });

    /* ---------------- phone / tablet off-canvas menu ---------------- */
    var lastFocus = null;
    function menuOpen() {
        return family === 'patient' ? sb.classList.contains('sidebar-open') : sb.classList.contains('active');
    }
    function focusables() {
        return Array.prototype.slice.call(sb.querySelectorAll('a[href], button:not([disabled])')).filter(function (el) {
            return el.offsetParent !== null && getComputedStyle(el).visibility !== 'hidden';
        });
    }
    function openMenu() {
        lastFocus = document.activeElement;
        if (family === 'patient') {
            sb.classList.add('sidebar-open');
            if (overlay) overlay.classList.add('overlay-visible');
        } else {
            sb.classList.add('active');
            if (overlay) overlay.classList.add('active');
            document.body.classList.add('sidebar-open');
        }
        if (toggleBtn) toggleBtn.setAttribute('aria-expanded', 'true');
        fitNav();
        setTimeout(function () {
            reveal();
            var a = sb.querySelector('.gms-link.active, .gms-sub a.active') || focusables()[0];
            if (a) a.focus({ preventScroll: true });
        }, 60);
    }
    function closeMenu(restore) {
        sb.classList.remove('sidebar-open', 'active');
        if (overlay) overlay.classList.remove('overlay-visible', 'active');
        document.body.classList.remove('sidebar-open');
        if (toggleBtn) toggleBtn.setAttribute('aria-expanded', 'false');
        if (restore !== false && lastFocus && lastFocus.focus) lastFocus.focus();
    }
    // Kept global: older patient pages call toggleSidebar().
    window.toggleSidebar = function () { menuOpen() ? closeMenu() : openMenu(); };

    if (toggleBtn && !toggleBtn.dataset.gmMenu) {
        toggleBtn.dataset.gmMenu = '1'; // stops doctor-dashboard.js binding a second handler
        toggleBtn.addEventListener('click', function () { menuOpen() ? closeMenu() : openMenu(); });
    }
    if (overlay) overlay.addEventListener('click', function () { closeMenu(); });

    sb.addEventListener('click', function (e) {
        if (isDesk() || !menuOpen()) return;
        var a = e.target.closest('a[href]');
        if (a && !a.closest('.sb-legal') && !e.defaultPrevented) closeMenu(false);
    });

    document.addEventListener('keydown', function (e) {
        if (!menuOpen() || isDesk()) return;
        if (e.key === 'Escape') { e.preventDefault(); closeMenu(); return; }
        if (e.key === 'Tab') {
            var f = focusables();
            if (!f.length) return;
            var first = f[0], last = f[f.length - 1];
            if (!sb.contains(document.activeElement)) { e.preventDefault(); first.focus(); }
            else if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
        }
    });

    /* ---------------- width changes ---------------- */
    var mq = window.gmsSidebarMq;
    function onMode() {
        sync();
        if (isDesk() && menuOpen()) closeMenu(false);
        hideFly(false);
        hideTip();
        renderEdge();
        fitNav();
    }
    if (mq) {
        if (mq.addEventListener) mq.addEventListener('change', onMode);
        else if (mq.addListener) mq.addListener(onMode);
    }
    var resizeTimer = null;
    window.addEventListener('resize', function () {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(function () { fitNav(); if (flyFor) hideFly(false); }, 120);
    });
    // Another tab changed the setting.
    window.addEventListener('storage', function (e) { if (e.key === KEY) onMode(); });

    /* ---------------- start ---------------- */
    renderEdge();
    fitNav();
    reveal();
    window.addEventListener('load', function () { fitNav(); reveal(); });
    requestAnimationFrame(function () {
        requestAnimationFrame(function () { root.classList.add('gms-ready'); });
    });
})();

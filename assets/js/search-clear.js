/* assets/js/search-clear.js
   GabayMed - clear button + "dissolve" for every search box (2026-12-13,
   docs/shake-dissolve-draft.html, part B; reduced motion = part C).

   Which boxes: <input data-search-box> (a plain type="text" box - the
   browser's own type="search" X is gone, so there is never a second X).
   Added once per box, also for boxes made later by a page's script.

   What it does:
     - a round X sits inside the box on the right, only while there is
       text; it pops in and out;
     - X or Escape: the text is copied into a "ghost" of one span per
       letter; the letters fade, blur and drift up one after another
       (18 ms apart, at most 220 ms, each 0.45 s). Then the box is emptied,
       the page's own search runs (an "input" event, the same one typing
       sends), and the cursor goes back into the box;
     - a search the server did (a GET form whose box came back filled in)
       is cleared and the form sent again, after the dissolve;
     - rows that come back fade in (rowIn);
     - prefers-reduced-motion: no pop, no dissolve, no fade - it just
       clears.
   The box keeps its size and place: it is wrapped in <span class="sc-wrap">
   which takes over the box's margins and flex / grid sizing.
   Nothing here decides what matches - each page's own filter does. */
(function () {
    'use strict';

    var SEL = 'input[data-search-box]';
    var STEP = 18, MAX_DELAY = 220, DURATION = 450;

    // The look lives in search-clear.css next to this file (same ?v=).
    (function loadCss() {
        var me = document.currentScript;
        if (!me || document.querySelector('link[data-search-clear]')) return;
        var link = document.createElement('link');
        link.rel = 'stylesheet';
        link.href = me.src.replace(/js\/search-clear\.js/, 'css/search-clear.css');
        link.setAttribute('data-search-clear', '');
        document.head.appendChild(link);
    })();

    function reduced() {
        return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    }
    function rendered(el) { return el.getClientRects().length > 0; }
    function px(v) { return parseFloat(v) || 0; }

    // ---- set up one box --------------------------------------------------
    var waiting = typeof ResizeObserver === 'function' ? new ResizeObserver(function (list) {
        list.forEach(function (entry) {
            if (rendered(entry.target)) { waiting.unobserve(entry.target); enhance(entry.target); }
        });
    }) : null;

    function enhance(el) {
        if (el.hasAttribute('data-sc-ready') || el.closest('.sc-wrap')) return;
        // A box in a hidden tab can't be measured yet: wait until it shows.
        if (!rendered(el)) { if (waiting) waiting.observe(el); return; }
        el.setAttribute('data-sc-ready', '');

        var cs = getComputedStyle(el);
        var parent = el.parentElement;
        var pcs = getComputedStyle(parent);
        var before = el.getBoundingClientRect();
        var inFlex = /flex|grid/.test(pcs.display);
        var parentInner = parent.clientWidth - px(pcs.paddingLeft) - px(pcs.paddingRight);
        var fills = Math.abs(before.width + px(cs.marginLeft) + px(cs.marginRight) - parentInner) < 2;

        var wrap = document.createElement('span');
        wrap.className = 'sc-wrap';
        var ws = wrap.style;
        ['marginTop', 'marginRight', 'marginBottom', 'marginLeft'].forEach(function (k) { ws[k] = cs[k]; });
        if (inFlex) {
            ws.flexGrow = cs.flexGrow; ws.flexShrink = cs.flexShrink; ws.flexBasis = cs.flexBasis;
            ws.alignSelf = cs.alignSelf; ws.order = cs.order;
            ws.gridColumn = cs.gridColumn; ws.gridRow = cs.gridRow;
            ws.minWidth = cs.minWidth; ws.maxWidth = cs.maxWidth;
        } else {
            ws.maxWidth = cs.maxWidth;
        }
        ws.display = (fills || cs.display === 'block' || inFlex) ? 'block' : 'inline-block';
        ws.verticalAlign = cs.verticalAlign;

        parent.insertBefore(wrap, el);
        wrap.appendChild(el);
        el.style.margin = '0';
        if (fills || px(cs.flexGrow) > 0 || (inFlex && cs.flexBasis !== 'auto')) {
            el.style.width = '100%';
            el.style.maxWidth = 'none';
        }
        // Still the same box? Otherwise pin the width it had.
        var after = el.getBoundingClientRect();
        if (Math.abs(after.width - before.width) > 1.5) {
            el.style.width = '100%';
            after = el.getBoundingClientRect();
            if (Math.abs(after.width - before.width) > 1.5) {
                el.style.width = before.width + 'px';
                ws.width = 'auto';
            }
        }
        // A flex row that stretched the box to its neighbours' height.
        if (Math.abs(after.height - before.height) > 1.5) {
            el.style.height = '100%';
            if (Math.abs(el.getBoundingClientRect().height - before.height) > 1.5) el.style.height = before.height + 'px';
        }

        // Room for the X (border-box everywhere in this app).
        // A borderless box inside a styled container (e.g. .search-field):
        // size the X to the box the user sees.
        var h = before.height || 36;
        if (px(cs.borderTopWidth) === 0 && px(cs.borderBottomWidth) === 0) h = Math.max(h, parent.getBoundingClientRect().height);
        var size = Math.max(18, Math.min(26, Math.round(h - 12)));
        if (px(cs.paddingRight) < size + 12) el.style.paddingRight = (size + 12) + 'px';
        el.style.caretColor = cs.color; // the cursor stays visible while the text dissolves

        var ghost = document.createElement('span');
        ghost.className = 'sc-ghost';
        ghost.setAttribute('aria-hidden', 'true');
        var gs = ghost.style;
        gs.left = (px(cs.borderLeftWidth) + px(cs.paddingLeft)) + 'px';
        gs.right = (px(cs.borderRightWidth) + size + 12) + 'px';
        gs.fontFamily = cs.fontFamily; gs.fontSize = cs.fontSize; gs.fontWeight = cs.fontWeight;
        gs.letterSpacing = cs.letterSpacing; gs.color = cs.color;
        gs.justifyContent = cs.textAlign === 'center' ? 'center' : (cs.textAlign === 'right' ? 'flex-end' : 'flex-start');

        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'sc-x';
        btn.setAttribute('aria-label', 'Clear search');
        btn.style.width = btn.style.height = size + 'px';
        btn.style.right = Math.max(6, px(cs.borderRightWidth) + 6) + 'px';
        btn.innerHTML = '<svg viewBox="0 0 24 24" width="' + Math.round(size * 0.5) + '" height="' + Math.round(size * 0.5) + '" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="2.6" stroke-linecap="round"/></svg>';
        btn.addEventListener('mousedown', function (e) { e.preventDefault(); }); // keep focus in the box
        btn.addEventListener('click', function () { clear(el); });

        wrap.appendChild(ghost);
        wrap.appendChild(btn);
        sync(el);
    }

    function wrapOf(el) { return el.closest('.sc-wrap'); }

    // The X shows only while there is text.
    function sync(el) {
        var wrap = wrapOf(el);
        if (!wrap || wrap.classList.contains('sc-dissolving')) return;
        var has = el.value !== '';
        wrap.classList.toggle('sc-has', has);
        var btn = wrap.querySelector('.sc-x');
        btn.tabIndex = has ? 0 : -1;
        btn.setAttribute('aria-hidden', has ? 'false' : 'true');
    }

    // ---- clearing --------------------------------------------------------
    // A server-side search: a GET form whose box came back with a value.
    function serverForm(el) {
        var f = el.form;
        if (!f || (f.getAttribute('method') || '').toLowerCase() !== 'get' || !el.name) return null;
        return el.defaultValue.trim() !== '' ? f : null;
    }

    function clear(el) {
        var wrap = wrapOf(el);
        if (!wrap || el.value === '' || wrap.classList.contains('sc-dissolving')) return;
        var text = el.value;
        var form = serverForm(el);
        var finish = function () {
            var rows = form ? null : snapshot(el);
            el.value = '';
            wrap.querySelector('.sc-ghost').textContent = '';
            wrap.classList.remove('sc-dissolving');
            sync(el);
            // The page's own search, the same as typing.
            el.dispatchEvent(new Event('input', { bubbles: true }));
            el.dispatchEvent(new Event('change', { bubbles: true }));
            if (form) {
                if (form.requestSubmit) form.requestSubmit(); else form.submit();
                return;
            }
            el.focus();
            if (rows) rowsBack(rows);
        };
        if (reduced()) { finish(); return; }

        var ghost = wrap.querySelector('.sc-ghost');
        var line = document.createElement('span');
        line.className = 'sc-ghost-line';
        line.style.transform = el.scrollLeft ? 'translateX(' + (-el.scrollLeft) + 'px)' : '';
        var chars = Array.from(text).slice(0, 200);
        chars.forEach(function (c, i) {
            var s = document.createElement('span');
            s.textContent = c === ' ' ? ' ' : c;
            s.style.animationDelay = Math.min(i * STEP, MAX_DELAY) + 'ms';
            line.appendChild(s);
        });
        ghost.textContent = '';
        ghost.appendChild(line);
        wrap.classList.remove('sc-has');
        wrap.classList.add('sc-dissolving');
        setTimeout(finish, Math.min(chars.length * STEP, MAX_DELAY) + DURATION);
    }

    // ---- rows that come back fade in ----------------------------------------
    var ROW = 'tr, li, [data-row], [class*="row"], [class*="card"], [class*="item"]';

    // Where the results are: the list the box names, or the nearest block
    // around the box that holds rows.
    function scopeOf(el) {
        var t = el.getAttribute('data-list-search') || el.getAttribute('data-pp-search') || el.getAttribute('data-adm-filter');
        if (t) { try { var n = document.querySelector(t); if (n) return n; } catch (e) { /* not a selector */ } }
        for (var p = wrapOf(el).parentElement; p && p !== document.body; p = p.parentElement) {
            if (p.querySelector('tbody tr, ul li, ol li, [data-row]')) return p;
        }
        return document.querySelector('main') || document.body;
    }

    function candidates(scope, el) {
        var w = wrapOf(el);
        return Array.prototype.filter.call(scope.querySelectorAll(ROW), function (n) {
            return !w.contains(n) && !n.contains(w);
        });
    }

    function snapshot(el) {
        if (reduced()) return null;
        var scope = scopeOf(el);
        var hidden = candidates(scope, el).filter(function (n) { return !rendered(n); });
        var added = [];
        var mo = new MutationObserver(function (list) {
            list.forEach(function (m) {
                m.addedNodes.forEach(function (n) { if (n.nodeType === 1) added.push(n); });
            });
        });
        mo.observe(scope, { childList: true, subtree: true });
        return { el: el, scope: scope, hidden: hidden, added: added, mo: mo };
    }

    function rowsBack(s) {
        var done = [];
        function play(n) {
            if (done.length >= 80 || done.indexOf(n) !== -1) return;
            // the outermost row only (a card's inner rows move with it)
            if (done.some(function (d) { return d.contains(n); })) return;
            done.push(n);
            n.classList.remove('sc-row-in');
            void n.offsetWidth;
            n.classList.add('sc-row-in');
            n.addEventListener('animationend', function end(e) {
                if (e.target !== n) return;
                n.classList.remove('sc-row-in');
                n.removeEventListener('animationend', end);
            });
        }
        function pass() {
            s.hidden.forEach(function (n) { if (rendered(n)) play(n); });
            s.added.forEach(function (n) {
                if (!rendered(n) || wrapOf(s.el).contains(n)) return;
                if (n.matches(ROW)) play(n);
                else Array.prototype.forEach.call(n.querySelectorAll(ROW), function (r) { if (rendered(r)) play(r); });
            });
            s.hidden = s.hidden.filter(function (n) { return done.indexOf(n) === -1; });
            s.added = [];
        }
        // Right away, and again for pages that wait a moment before filtering.
        setTimeout(pass, 30);
        setTimeout(function () { pass(); s.mo.disconnect(); }, 450);
    }

    // ---- events ------------------------------------------------------------
    document.addEventListener('input', function (e) {
        if (e.target.matches && e.target.matches(SEL)) sync(e.target);
    }, true);
    document.addEventListener('change', function (e) {
        if (e.target.matches && e.target.matches(SEL)) sync(e.target);
    }, true);
    // Escape clears with the dissolve - before any other Escape handler
    // (a page's instant clear, or one that closes a pop-up).
    document.addEventListener('keydown', function (e) {
        var el = e.target;
        if (e.key !== 'Escape' || !el.matches || !el.matches(SEL) || el.value === '' || !wrapOf(el)) return;
        e.preventDefault();
        e.stopImmediatePropagation();
        clear(el);
    }, true);
    // A value put in by a page's script (e.g. restored from the address bar).
    document.addEventListener('focusin', function (e) {
        if (e.target.matches && e.target.matches(SEL)) sync(e.target);
    });

    function scan(root) {
        if (!root || !root.querySelectorAll) return;
        if (root.matches && root.matches(SEL)) enhance(root);
        Array.prototype.forEach.call(root.querySelectorAll(SEL), enhance);
    }
    function init() {
        scan(document);
        window.addEventListener('load', function () {
            Array.prototype.forEach.call(document.querySelectorAll(SEL), function (el) { scan(el); sync(el); });
        });
        if ('MutationObserver' in window) {
            new MutationObserver(function (list) {
                list.forEach(function (m) {
                    m.addedNodes.forEach(function (n) { if (n.nodeType === 1 && !(n.classList && n.classList.contains('sc-wrap'))) scan(n); });
                });
            }).observe(document.body, { childList: true, subtree: true });
        }
    }
    // After the page's own start-up code (e.g. list-search.js adds its box
    // styles on DOMContentLoaded), so the box is measured as it will look.
    var started = false;
    function start() { if (!started) { started = true; init(); } }
    if (document.readyState === 'complete') start();
    else {
        document.addEventListener('DOMContentLoaded', function () { setTimeout(start, 0); });
        window.addEventListener('load', start);
    }

    window.SearchClear = { clear: clear, enhance: enhance, sync: sync };
})();

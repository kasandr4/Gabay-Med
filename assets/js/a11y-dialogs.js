// assets/js/a11y-dialogs.js
//
// Keyboard support for every pop-up in the app (WCAG 2.1 AA, 2026-12-06).
// Loaded on every portal page and every public page through
// includes/legal_links.php, so no page has to remember to add it.
//
// What it does for whichever pop-up is open on top:
//   * Escape closes it (by clicking the pop-up's own close / Cancel button,
//     so the page's normal close code runs);
//   * Tab and Shift+Tab stay inside it while it is open;
//   * focus moves into it when it opens, and goes back to the button that
//     opened it (e.g. the View button) when it closes.
//
// It stays out of the way of the pages that already do this themselves
// (the records panel in admin-list.js, User Management, the census drawer
// ...): a key the page already handled (preventDefault, or the page closed
// the pop-up itself during the same key press) is left alone, and focus is
// only moved back when it was left inside the closed pop-up or on <body>.
//
// "A pop-up" = an element that is fixed over the page and covers most of
// it (a modal backdrop / overlay), or one marked aria-modal="true", or an
// open modal <dialog>. Dropdowns and the notification panel
// (aria-modal="false") are not pop-ups here.

(function () {
    'use strict';

    if (window.__gmA11yDialogs) return;
    window.__gmA11yDialogs = true;

    var CANDIDATES = [
        '[aria-modal="true"]', 'dialog[open]',
        '[class*="backdrop"]', '[class*="overlay"]', '[class*="modal"]',
        '[id$="Modal"]', '[id$="Overlay"]', '[id$="Backdrop"]', '[id$="Popup"]'
    ].join(',');
    // Click-catchers behind menus / dropdowns - never a pop-up of their own.
    var NOT_DIALOG = '.sidebar-overlay, .notification-overlay, .gmn-overlay, [aria-modal="false"]';
    var FOCUSABLE = [
        'a[href]', 'area[href]', 'button:not([disabled])', 'input:not([disabled]):not([type="hidden"])',
        'select:not([disabled])', 'textarea:not([disabled])', 'iframe', 'summary',
        '[contenteditable="true"]', '[tabindex]:not([tabindex="-1"])'
    ].join(',');
    var CLOSERS = [
        '[data-close-modal]', '[data-al-close]', '[data-close]', '[data-dismiss]',
        '[aria-label="Close"]', '[aria-label^="Close "]', '[aria-label="Close dialog"]',
        '.modal-close', '[class*="modal-close"]', '[class*="-close"]', '.close', '[id$="CloseBtn"]',
        '[id$="Close"]', '[id$="CancelBtn"]', '[id$="Cancel"]'
    ].join(',');

    // The value a property is heading to: a pop-up that fades in / out
    // counts as open / closed from the moment its transition starts.
    function settled(el, prop, now) {
        if (!el.getAnimations) return now;
        var anims = el.getAnimations();
        for (var i = 0; i < anims.length; i++) {
            var a = anims[i];
            if (a.transitionProperty !== prop || a.playState === 'finished' || !a.effect || !a.effect.getKeyframes) continue;
            var frames = a.effect.getKeyframes();
            var key = prop === 'pointer-events' ? 'pointerEvents' : prop;
            if (frames.length && frames[frames.length - 1][key]) return frames[frames.length - 1][key];
        }
        return now;
    }

    function shown(el) {
        if (!el || !el.isConnected || el.hidden || el.closest('[hidden]')) return false;
        var cs = getComputedStyle(el);
        if (cs.display === 'none') return false;
        if (settled(el, 'visibility', cs.visibility) === 'hidden') return false;
        if (settled(el, 'pointer-events', cs.pointerEvents) === 'none') return false;
        var r = el.getBoundingClientRect();
        if (r.width < 2 || r.height < 2) return false;
        return r.right > 0 && r.bottom > 0 && r.left < innerWidth && r.top < innerHeight;
    }

    function isModal(el) {
        if (el.matches(NOT_DIALOG)) return false;
        if (el.getAttribute('aria-modal') === 'true') return true;
        if (el.tagName === 'DIALOG') {
            try { return el.matches(':modal'); } catch (e) { return true; }
        }
        if (getComputedStyle(el).position !== 'fixed') return false;
        var r = el.getBoundingClientRect();
        return r.width >= innerWidth * 0.6 && r.height >= innerHeight * 0.6;
    }

    function focusables(root) {
        // While the pop-up itself is still fading in, its children inherit
        // visibility:hidden for a moment - only a child hidden on its own counts.
        var rootHidden = getComputedStyle(root).visibility === 'hidden';
        return Array.prototype.filter.call(root.querySelectorAll(FOCUSABLE), function (el) {
            if (el.closest('[hidden], [inert]')) return false;
            if (el.getClientRects().length === 0) return false;
            return rootHidden || getComputedStyle(el).visibility !== 'hidden';
        });
    }

    function zOf(el) {
        for (var n = el; n && n !== document.documentElement; n = n.parentElement) {
            var z = parseInt(getComputedStyle(n).zIndex, 10);
            if (!isNaN(z)) return z;
        }
        return 0;
    }

    // The open pop-up on top (the outermost element of it), or null.
    function topDialog() {
        var open = Array.prototype.filter.call(document.querySelectorAll(CANDIDATES), function (el) {
            return !el.closest('.sidebar') && isModal(el) && shown(el) && focusables(el).length > 0;
        });
        open = open.filter(function (el) {
            return !open.some(function (o) { return o !== el && o.contains(el); });
        });
        if (!open.length) return null;
        var best = open[0];
        for (var i = 1; i < open.length; i++) {
            if (zOf(open[i]) >= zOf(best)) best = open[i];
        }
        return best;
    }

    function closeControl(dlg) {
        var list = Array.prototype.filter.call(dlg.querySelectorAll(CLOSERS), function (el) {
            return (el.tagName === 'BUTTON' || el.tagName === 'A' || el.getAttribute('role') === 'button')
                && !el.disabled && el.getClientRects().length > 0;
        });
        if (list.length) return list[0];
        // A plain "Cancel" / "Close" button.
        var btns = dlg.querySelectorAll('button, [role="button"]');
        for (var i = 0; i < btns.length; i++) {
            var t = (btns[i].textContent || '').trim().toLowerCase();
            if ((t === 'cancel' || t === 'close' || t === '×' || t === 'not now' || t === 'later')
                && !btns[i].disabled && btns[i].getClientRects().length > 0) return btns[i];
        }
        return null;
    }

    // ---- remember who opened it, move focus in, give focus back ----------
    var stack = [];         // open pop-ups, bottom first: {dlg, opener}
    var lastOutside = null; // last element focused outside any pop-up

    function inStack(el) {
        return stack.some(function (s) { return s.dlg.contains(el); });
    }

    document.addEventListener('focusin', function (e) {
        var t = e.target;
        if (t && t !== document.body && !inStack(t)) lastOutside = t;
    }, true);

    function labelIt(dlg) {
        // A pop-up with no dialog role of its own gets one, named by its heading.
        if (dlg.matches('[role="dialog"], [role="alertdialog"], dialog') ||
            dlg.querySelector('[role="dialog"], [role="alertdialog"]')) return;
        dlg.setAttribute('role', 'dialog');
        dlg.setAttribute('aria-modal', 'true');
        var h = dlg.querySelector('h1, h2, h3, h4');
        if (h) {
            if (!h.id) h.id = 'gmDlgTitle' + Math.random().toString(36).slice(2, 8);
            dlg.setAttribute('aria-labelledby', h.id);
        }
    }

    function focusInto(dlg) {
        if (dlg.contains(document.activeElement)) return;
        var auto = dlg.querySelector('[autofocus]');
        var items = focusables(dlg);
        var close = closeControl(dlg);
        var field = items.filter(function (el) { return /^(INPUT|SELECT|TEXTAREA)$/.test(el.tagName); })[0];
        var other = items.filter(function (el) { return el !== close; })[0];
        var target = (auto && items.indexOf(auto) > -1) ? auto : (field || other || close || items[0]);
        if (target) {
            try { target.focus({ preventScroll: true }); } catch (e) { target.focus(); }
        }
    }

    function scan() {
        var dlg = topDialog();
        var top = stack.length ? stack[stack.length - 1].dlg : null;
        if (dlg === top) return;

        // Pop-ups that have closed since the last look (from the top down).
        var giveBack = null, closedOne = null;
        while (stack.length && stack[stack.length - 1].dlg !== dlg && !shown(stack[stack.length - 1].dlg)) {
            var gone = stack.pop();
            giveBack = gone.opener;
            closedOne = gone.dlg;
        }

        if (dlg && !stack.some(function (s) { return s.dlg === dlg; })) {
            var ae = document.activeElement;
            var from = (ae && ae !== document.body && !dlg.contains(ae)) ? ae : lastOutside;
            stack.push({ dlg: dlg, opener: from });
            labelIt(dlg);
            // Let the page's own open code set focus first; only step in if it didn't.
            setTimeout(function () {
                if (stack.length && stack[stack.length - 1].dlg === dlg) focusInto(dlg);
            }, 60);
            return;
        }

        if (closedOne) {
            var cur = document.activeElement;
            var lost = !cur || cur === document.body || !cur.isConnected || closedOne.contains(cur);
            if (lost && giveBack && giveBack.isConnected && giveBack.getClientRects().length > 0) {
                try { giveBack.focus({ preventScroll: true }); } catch (e) { giveBack.focus(); }
            }
        }
    }

    var pending = 0;
    function schedule() {
        if (pending) return;
        pending = setTimeout(function () { pending = 0; scan(); }, 0);
        // Pop-ups that fade in only count as open once their transition starts.
        setTimeout(scan, 260);
    }

    var watch = new MutationObserver(schedule);
    function startWatching() {
        watch.observe(document.documentElement, {
            subtree: true, childList: true, attributes: true,
            attributeFilter: ['class', 'style', 'hidden', 'open', 'aria-hidden']
        });
        scan();
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', startWatching);
    else startWatching();

    // ---- Escape and Tab -------------------------------------------------------
    // Capture phase: note the pop-up on top and start a fresh list of changes,
    // so the bubble-phase handler can tell whether the page already reacted.
    var keyDlg = null;
    var keyLog = new MutationObserver(function () {});
    window.addEventListener('keydown', function (e) {
        keyDlg = null;
        if (e.key !== 'Escape' && e.key !== 'Tab') return;
        keyDlg = topDialog();
        if (keyDlg) {
            keyLog.observe(document.documentElement, {
                subtree: true, childList: true, attributes: true,
                attributeFilter: ['class', 'style', 'hidden', 'open']
            });
        }
    }, true);

    window.addEventListener('keydown', function (e) {
        var dlg = keyDlg;
        keyDlg = null;
        if (!dlg) return;
        var changes = keyLog.takeRecords();
        keyLog.disconnect();
        if (e.defaultPrevented || e.altKey || e.ctrlKey || e.metaKey) return;
        if (!shown(dlg)) return;

        if (e.key === 'Escape') {
            // The page already reacted to this Escape (closed this pop-up, or a
            // viewer / menu on top of it) - nothing changes the page's own
            // class / style / hidden between the two halves of one key press
            // except its key handlers, so leave it.
            var handled = !dlg.isConnected || changes.some(function (r) { return r.type === 'attributes'; });
            if (handled) return;
            var btn = closeControl(dlg);
            if (btn) {
                e.preventDefault();
                btn.click();
            }
            return;
        }

        // Tab: wrap at the ends, and pull focus back in if it got outside.
        var items = focusables(dlg);
        if (!items.length) return;
        var first = items[0];
        var last = items[items.length - 1];
        var ae = document.activeElement;
        if (!dlg.contains(ae)) {
            e.preventDefault();
            (e.shiftKey ? last : first).focus();
        } else if (e.shiftKey && ae === first) {
            e.preventDefault();
            last.focus();
        } else if (!e.shiftKey && ae === last) {
            e.preventDefault();
            first.focus();
        }
    });
})();

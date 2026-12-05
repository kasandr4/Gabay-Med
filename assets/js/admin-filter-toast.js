// assets/js/admin-filter-toast.js
// Admin Portal: a small confirmation toast (top-right, same look as the
// "User updated." toast in User Management) so the admin can SEE that a
// filter was applied, removed or cleared. 2026-09-24.
//
// Filtering is a plain server-side GET (the page reloads), so the toast is
// queued in sessionStorage at the moment of the action and shown by the
// freshly loaded page, where it can also read the new result count.
//
// Loaded by the admin records pages (Patients, Doctors, Appointments,
// Laboratory, Medicine Stock, Stock Batches, Stock Issued, Restock
// Requests) and admin/reports.php. It works with:
//   * the shared records engine markup: form[data-al-form], .al-chip,
//     .al-chip-clear, .al-result-count, .al-notice   (admin_list_ui.php)
//   * the Reports page time-frame form: form.reports-timeframe-form
// Nothing to configure. The doctor/pharmacist portals don't load this file.
(function () {
    'use strict';

    var KEY = 'alFilterToast';
    var MAX_AGE_MS = 15000; // a queued toast older than this is stale - drop it

    var listForm = document.querySelector('[data-al-form]');
    var reportForm = document.querySelector('.reports-timeframe-form');
    var form = listForm || reportForm;
    if (!form) return;

    /* ----------------------------- Toast UI ----------------------------- */

    function showToast(title, detail, tone) {
        var host = document.getElementById('alToastHost');
        if (!host) {
            host = document.createElement('div');
            host.className = 'al-toast-host';
            host.id = 'alToastHost';
            host.setAttribute('role', 'status');
            host.setAttribute('aria-live', 'polite');
            document.body.appendChild(host);
        }
        var toast = document.createElement('div');
        toast.className = 'al-toast' + (tone === 'warn' ? ' al-toast-warn' : '');
        var t = document.createElement('strong');
        t.className = 'al-toast-title';
        t.textContent = title;
        toast.appendChild(t);
        if (detail) {
            var d = document.createElement('span');
            d.className = 'al-toast-detail';
            d.textContent = detail;
            toast.appendChild(d);
        }
        host.appendChild(toast);

        function dismiss() {
            toast.classList.remove('al-toast-show');
            setTimeout(function () { toast.remove(); }, 250);
        }
        toast.addEventListener('click', dismiss);
        requestAnimationFrame(function () { toast.classList.add('al-toast-show'); });
        setTimeout(dismiss, 4000);
    }

    /* --------------------------- Queue on action ------------------------ */

    function queue(kind) {
        try {
            sessionStorage.setItem(KEY, JSON.stringify({
                kind: kind,
                path: location.pathname,
                at: Date.now()
            }));
        } catch (e) { /* storage blocked - the toast is a nicety, skip it */ }
    }

    // Apply button / Enter key.
    form.addEventListener('submit', function (e) {
        // Another handler refused the submit (e.g. "choose both dates").
        if (e.defaultPrevented) return;
        queue('applied');
    });

    // Programmatic submits (the auto-submitting selects, "All dates", the
    // Reports Years/Months switch) call form.submit(), which does NOT fire a
    // submit event - so queue there too.
    var nativeSubmit = form.submit;
    form.submit = function () {
        queue('applied');
        return nativeSubmit.apply(form, arguments);
    };

    // Removing one filter chip / clearing all / the Reset button are links.
    document.addEventListener('click', function (e) {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        var a = e.target.closest ? e.target.closest('a') : null;
        if (!a || a.target === '_blank') return;
        if (a.classList.contains('al-chip-clear') || a.matches('.al-toolbar-actions a')) {
            queue('cleared');
        } else if (a.classList.contains('al-chip')) {
            queue('removed');
        }
    });

    /* --------------------------- Show after load ------------------------ */

    function clean(s) { return (s || '').replace(/\s+/g, ' ').trim(); }

    (function showPending() {
        var raw = null;
        try {
            raw = sessionStorage.getItem(KEY);
            sessionStorage.removeItem(KEY);
        } catch (e) { return; }
        if (!raw) return;

        var p;
        try { p = JSON.parse(raw); } catch (e) { return; }
        if (!p || p.path !== location.pathname || (Date.now() - p.at) > MAX_AGE_MS) return;

        // Reports page: summarise the time frame / modules now in effect.
        if (reportForm && !listForm) {
            var facts = document.querySelector('.reports-print-header .facts');
            var err = document.querySelector('.reports-timeframe-form .reports-truncated-note');
            if (err && clean(err.textContent)) {
                showToast('Check your time frame', clean(err.textContent), 'warn');
            } else {
                showToast('Report updated.', facts ? clean(facts.textContent) : '');
            }
            return;
        }

        // Records pages.
        var notice = document.querySelector('.al-notice');
        if (notice && clean(notice.textContent)) {
            showToast('Check your filters', clean(notice.textContent), 'warn');
            return;
        }

        var countEl = document.querySelector('.al-result-count');
        var count = countEl ? clean(countEl.textContent) : '';
        var hasChips = !!document.querySelector('.al-chips .al-chip:not(.al-chip-clear)');
        var title;
        if (p.kind === 'cleared') title = 'Filters cleared.';
        else if (p.kind === 'removed') title = 'Filter removed.';
        else title = hasChips ? 'Filters applied.' : 'No filters applied.';

        // "No appointments found" -> amber, so an empty result is noticed.
        showToast(title, count, /^No\b/i.test(count) ? 'warn' : '');
    })();
})();
// assets/js/panel-filters.js
// Clickable stat cards / status chips that filter a list IN PLACE
// (2026-09-24). Each panel drives the page's EXISTING filter <select>, so
// the list is filtered by exactly the same code as before - the panels
// never filter anything themselves - and the panel and the dropdown can
// never disagree.
//
//   bindPanelFilter({
//       panels: '.status-chip-btn',   // buttons with data-filter="<value>"
//       select: '#statusFilter',      // the page's existing filter <select>
//       param:  'status',             // ?status=<value> deep link (optional)
//       scrollTo: '#queueTable'       // bring the list into view on click (optional)
//   });
//
// Clicking a panel selects its value; clicking the active panel again
// clears it back to "all". Changing the dropdown directly updates the
// panels' active state too. With `param`, the URL is kept in sync
// (history.replaceState - no reload, no new history entries), and a link
// like todays-queue.php?status=completed opens already filtered - which is
// how the Doctor Dashboard's cards land here pre-filtered.
//
// Load this AFTER the script that wires the <select> (doctor-dashboard.js)
// so that script's "change" listener exists when the deep link fires one.

function bindPanelFilter(opts) {
    var select = document.querySelector(opts.select);
    var panels = Array.prototype.slice.call(document.querySelectorAll(opts.panels));
    if (!select || panels.length === 0) return;

    var valid = Array.prototype.map.call(select.options, function (o) { return o.value; });

    function syncPanels() {
        panels.forEach(function (panel) {
            var on = panel.getAttribute('data-filter') === select.value;
            panel.classList.toggle('is-active', on);
            panel.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        if (opts.param && window.history && window.history.replaceState) {
            var url = new URL(window.location.href);
            if (select.value === 'all') url.searchParams.delete(opts.param);
            else url.searchParams.set(opts.param, select.value);
            window.history.replaceState(null, '', url.toString());
        }
    }

    function apply(value) {
        select.value = valid.indexOf(value) !== -1 ? value : 'all';
        select.dispatchEvent(new Event('change', { bubbles: true }));
    }

    panels.forEach(function (panel) {
        panel.addEventListener('click', function () {
            var value = panel.getAttribute('data-filter');
            apply(select.value === value ? 'all' : value);
            if (opts.scrollTo) {
                var target = document.querySelector(opts.scrollTo);
                if (target && target.getBoundingClientRect().top > window.innerHeight * 0.6) {
                    target.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }
            }
        });
    });

    select.addEventListener('change', syncPanels);

    var initial = opts.param ? new URL(window.location.href).searchParams.get(opts.param) : null;
    if (initial && valid.indexOf(initial) !== -1) {
        apply(initial);
    } else {
        syncPanels();
    }
}

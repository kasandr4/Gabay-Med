// assets/js/table-pager.js
//
// Pages a long table in the browser (2026-10-16, pharmacy portal fixes).
// Reorder Insights and the Medicine Catalog printed every row at once
// (400-800 rows, one very long page). The page's own search / filter code
// keeps working as before, but instead of hiding rows itself it marks the
// rows that DON'T match with data-off="1" and calls pager.refresh();
// the pager then shows 25 matching rows at a time, with
// "Showing 1-25 of N" and the same page buttons as the admin lists
// (.al-pagination in assets/css/admin-list.css).
//
//   const pager = tablePager('#myTableBody', { perPage: 25, info: '#myInfo', nav: '#myNav' });
//   row.dataset.off = matches ? '' : '1';  ...  pager.refresh();     // back to page 1
//
// pager.refresh(true) keeps the current page (e.g. after saving one row).
(function () {
    'use strict';

    window.tablePager = function (tbodySelector, opts) {
        const tbody = document.querySelector(tbodySelector);
        if (!tbody) return { refresh: function () {} };
        const perPage = (opts && opts.perPage) || 25;
        const info = opts && opts.info ? document.querySelector(opts.info) : null;
        const nav = opts && opts.nav ? document.querySelector(opts.nav) : null;
        const noun = (opts && opts.noun) || ['row', 'rows'];
        const scrollTarget = opts && opts.scrollTo ? document.querySelector(opts.scrollTo) : tbody.closest('table');
        let page = 1;

        function rows() { return Array.from(tbody.children).filter(function (r) { return r.tagName === 'TR'; }); }

        function button(label, target, current, disabled) {
            const el = document.createElement(disabled || current ? 'span' : 'a');
            el.className = 'al-page' + (current ? ' al-page-current' : '') + (disabled ? ' al-page-disabled' : '');
            el.textContent = label;
            if (current) el.setAttribute('aria-current', 'page');
            if (!disabled && !current) {
                el.href = '#';
                el.addEventListener('click', function (e) {
                    e.preventDefault();
                    page = target;
                    render();
                    if (scrollTarget) scrollTarget.scrollIntoView({ behavior: 'smooth', block: 'start' });
                });
            }
            return el;
        }

        function render() {
            const on = rows().filter(function (r) { return r.dataset.off !== '1'; });
            const pages = Math.max(1, Math.ceil(on.length / perPage));
            if (page > pages) page = pages;
            const start = (page - 1) * perPage;
            rows().forEach(function (r) { r.hidden = true; });
            on.slice(start, start + perPage).forEach(function (r) { r.hidden = false; });

            if (info) {
                info.textContent = on.length === 0 ? 'No ' + noun[1] + ' match'
                    : 'Showing ' + (start + 1) + '–' + Math.min(start + perPage, on.length) + ' of ' + on.length.toLocaleString() + ' ' + (on.length === 1 ? noun[0] : noun[1]);
            }
            if (nav) {
                nav.innerHTML = '';
                nav.hidden = pages <= 1;
                if (pages > 1) {
                    nav.appendChild(button('‹ Prev', page - 1, false, page === 1));
                    const from = Math.max(1, page - 2), to = Math.min(pages, page + 2);
                    const gap = function () { const g = document.createElement('span'); g.className = 'al-page-gap'; g.textContent = '…'; nav.appendChild(g); };
                    if (from > 1) { nav.appendChild(button('1', 1, false, false)); if (from > 2) gap(); }
                    for (let p = from; p <= to; p++) nav.appendChild(button(String(p), p, p === page, false));
                    if (to < pages) { if (to < pages - 1) gap(); nav.appendChild(button(String(pages), pages, false, false)); }
                    nav.appendChild(button('Next ›', page + 1, false, page === pages));
                }
            }
            if (opts && typeof opts.after === 'function') opts.after(on.length);
        }

        render();
        return { refresh: function (keepPage) { if (!keepPage) page = 1; render(); } };
    };
})();
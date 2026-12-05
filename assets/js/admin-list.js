// assets/js/admin-list.js
// Client side of the shared admin records engine (includes/admin_list*.php).
// CHECKPOINT 1, 2026-09-22.
//
// Filtering itself is server-side (plain GET form) so every filtered view is
// a real URL - metric cards, reports and the dashboard all link into it.
// This file only adds conveniences on top:
//   1. selects marked data-al-autosubmit submit the form on change;
//   2. the date-range selector shows only the inputs for the chosen mode and
//      disables the rest, so hidden inputs never reach the URL;
//   3. the detail drawer: click a row (or its View button) -> fetch
//      records-actions.php?action=detail -> render with textContent only.
(function () {
    'use strict';

    // ---------------- 1 + 2. Filter form ----------------
    var form = document.querySelector('[data-al-form]');
    if (form) {
        var rangeWrap = form.querySelector('[data-al-range]');
        var modeSelect = rangeWrap ? rangeWrap.querySelector('[data-al-range-mode]') : null;

        function syncRangeGroups() {
            if (!rangeWrap || !modeSelect) return;
            var mode = modeSelect.value;
            rangeWrap.querySelectorAll('[data-al-range-group]').forEach(function (g) {
                var on = g.getAttribute('data-al-range-group') === mode;
                g.hidden = !on;
                g.querySelectorAll('input, select').forEach(function (el) { el.disabled = !on; });
            });
        }
        if (modeSelect) {
            modeSelect.addEventListener('change', function () {
                syncRangeGroups();
                // "All dates" needs no further input - apply immediately.
                if (modeSelect.value === 'all') form.submit();
            });
            syncRangeGroups();
        }

        form.querySelectorAll('[data-al-autosubmit]').forEach(function (sel) {
            sel.addEventListener('change', function () { form.submit(); });
        });

        form.addEventListener('submit', function (e) {
            // Custom range needs both ends; say so instead of silently
            // falling back to "all dates" on the server.
            if (modeSelect && modeSelect.value === 'custom') {
                var from = form.querySelector('input[name="from"]');
                var to = form.querySelector('input[name="to"]');
                if (from && to && (!from.value || !to.value)) {
                    e.preventDefault();
                    (from.value ? to : from).focus();
                    alert('Please choose both a start and an end date for the custom range.');
                    return;
                }
            }
            // Empty text inputs add nothing but noise to the URL.
            form.querySelectorAll('input[type="search"], input.al-text-filter').forEach(function (el) {
                if (el.value.trim() === '') el.disabled = true;
            });
        });
    }

    // ---------------- 3. Detail drawer ----------------
    var backdrop = document.getElementById('alDrawer');
    if (!backdrop) return;
    var moduleKey = backdrop.getAttribute('data-module');
    var body = document.getElementById('alDrawerBody');
    var titleEl = document.getElementById('alDrawerTitle');
    var subEl = document.getElementById('alDrawerSub');
    var defaultTitle = titleEl.textContent;
    // 'modal' layout (centered pop-up with tabs) is chosen per module by the
    // server (al_render_drawer adds .al-modal); everything else stays a drawer.
    var isModal = backdrop.classList.contains('al-modal');
    var avatarEl = null;
    if (isModal) {
        avatarEl = el('div', 'al-avatar');
        avatarEl.setAttribute('aria-hidden', 'true');
        var headerEl = backdrop.querySelector('.al-drawer-header');
        headerEl.insertBefore(avatarEl, headerEl.firstChild);
    }
    var lastFocus = null;
    var requestSeq = 0;

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = String(text);
        return n;
    }

    function openDrawer() {
        lastFocus = document.activeElement;
        backdrop.hidden = false;
        // next frame so the slide-in transition runs
        requestAnimationFrame(function () { backdrop.classList.add('active'); });
        document.body.classList.add('drawer-open');
        backdrop.querySelector('[data-al-close]').focus();
    }

    function closeDrawer() {
        closeViewer();
        backdrop.classList.remove('active');
        document.body.classList.remove('drawer-open');
        setTimeout(function () { backdrop.hidden = true; }, 220);
        if (lastFocus && lastFocus.focus) lastFocus.focus();
    }

    function renderMessage(text, cls) {
        body.innerHTML = '';
        body.appendChild(el('p', 'al-drawer-message ' + (cls || ''), text));
    }

    // One section (title + rows / table / text). Returns the element.
    function renderSection(s) {
        var sec = el('div', 'al-drawer-section' + (s.tone === 'warn' ? ' al-sec-warn' : '') + (s.wide ? ' al-sec-wide' : ''));
        if (s.title) sec.appendChild(el('p', 'al-drawer-section-title', s.title));
        if (s.rows) {
            s.rows.forEach(function (r) {
                var row = el('div', 'al-info-row');
                row.appendChild(el('span', 'al-info-key', r[0]));
                row.appendChild(el('span', 'al-info-value', (r[1] === null || r[1] === '') ? '—' : r[1]));
                sec.appendChild(row);
            });
        }
        // Image thumbnails (e.g. a patient's sign-up ID). Pictures open in
        // the full-size viewer (pop-up with front/back + zoom); a PDF can't be
        // zoomed here, so it links to a new tab instead.
        if (s.images && s.images.length) {
            var imgs = el('div', 'al-id-images');
            s.images.forEach(function (im) {
                var item;
                if (im.type === 'pdf') {
                    item = el('a', 'al-id-item');
                    item.href = im.src;
                    item.target = '_blank';
                    item.rel = 'noopener';
                    item.appendChild(el('span', 'al-id-pdf', 'Open PDF'));
                    item.appendChild(el('span', 'al-id-cap', (im.label || '') + ' · opens in a new tab'));
                } else {
                    item = el('button', 'al-id-item');
                    item.type = 'button';
                    item.setAttribute('aria-label', 'View ' + (im.label || '').toLowerCase() + ' of ' + (s.title || 'picture') + ' full size');
                    var img = el('img');
                    img.src = im.src;
                    img.alt = '';
                    img.loading = 'lazy';
                    item.appendChild(img);
                    item.appendChild(el('span', 'al-id-cap', (im.label || '') + ' · click to enlarge'));
                    item.addEventListener('click', function () { openViewer(s, im, item); });
                }
                imgs.appendChild(item);
            });
            sec.appendChild(imgs);
        }
        if (s.table) {
            if (!s.table.rows || !s.table.rows.length) {
                sec.appendChild(el('p', 'al-drawer-empty', s.empty || 'Nothing recorded.'));
            } else {
                var wrap = el('div', 'table-wrap');
                var t = el('table', 'al-mini-table');
                var thr = el('tr');
                s.table.headers.forEach(function (hd) { thr.appendChild(el('th', '', hd)); });
                var thead = el('thead'); thead.appendChild(thr); t.appendChild(thead);
                var tb = el('tbody');
                s.table.rows.forEach(function (r) {
                    var tr = el('tr');
                    r.forEach(function (c) { tr.appendChild(el('td', 'al-cell', (c === null || c === '') ? '—' : c)); });
                    tb.appendChild(tr);
                });
                t.appendChild(tb); wrap.appendChild(t); sec.appendChild(wrap);
            }
        }
        if (s.text !== undefined) {
            sec.appendChild(el('p', 'al-drawer-text', s.text || s.empty || '—'));
        }
        return sec;
    }

    // Appends sections to `target`. In the modal layout, consecutive
    // key/value sections sit side by side in a grid; tables stay full width.
    function appendSections(target, sections) {
        var grid = null;
        (sections || []).forEach(function (s) {
            var node = renderSection(s);
            if (isModal && s.rows) {
                if (!grid) { grid = el('div', 'al-sec-grid'); target.appendChild(grid); }
                grid.appendChild(node);
            } else {
                grid = null;
                target.appendChild(node);
            }
        });
    }

    // Tabs (modal layout): d.tabs = [{label, count, sections}, ...].
    function renderTabs(tabs) {
        var bar = el('div', 'al-tabs');
        bar.setAttribute('role', 'tablist');
        var panes = [];
        tabs.forEach(function (tab, i) {
            var btn = el('button', 'al-tab');
            btn.type = 'button';
            btn.setAttribute('role', 'tab');
            btn.appendChild(document.createTextNode(tab.label));
            if (tab.count !== undefined && tab.count !== null) btn.appendChild(el('span', 'al-tab-count', tab.count));
            var pane = el('div', 'al-tab-pane');
            pane.setAttribute('role', 'tabpanel');
            appendSections(pane, tab.sections);
            panes.push({ btn: btn, pane: pane });
            btn.addEventListener('click', function () { select(i); });
            bar.appendChild(btn);
        });
        function select(n) {
            panes.forEach(function (p, i) {
                p.btn.setAttribute('aria-selected', i === n ? 'true' : 'false');
                p.pane.hidden = i !== n;
            });
        }
        select(0);
        body.appendChild(bar);
        panes.forEach(function (p) { body.appendChild(p.pane); });
    }

    function initialsOf(name) {
        var parts = String(name || '').trim().split(/\s+/).filter(Boolean);
        return (parts.slice(0, 2).map(function (p) { return p.charAt(0).toUpperCase(); }).join('')) || '?';
    }

    // ---- Full-size picture viewer (nested pop-up over the record pop-up) ----
    // Front/Back toggle, zoom, Esc / backdrop / Close to leave. Built once on
    // first use and appended to <body>, above the record pop-up.
    var viewer = null;
    var viewerState = { list: [], i: 0, z: 1, opener: null };

    function buildViewer() {
        viewer = el('div', 'al-viewer');
        viewer.hidden = true;
        viewer.setAttribute('role', 'dialog');
        viewer.setAttribute('aria-modal', 'true');
        viewer.setAttribute('aria-labelledby', 'alViewerTitle');
        viewer.innerHTML =
            '<div class="al-viewer-card">' +
              '<div class="al-viewer-head"><div><p class="al-viewer-title" id="alViewerTitle"></p><p class="al-viewer-sub"></p></div>' +
              '<button type="button" class="al-viewer-x" data-v="close" aria-label="Close">&times;</button></div>' +
              '<div class="al-viewer-bar">' +
                '<div class="al-seg" data-role="sides"></div>' +
                '<div class="al-seg"><button type="button" data-v="out" aria-label="Zoom out">&minus;</button>' +
                '<button type="button" data-v="reset" class="al-zoom" aria-label="Reset zoom">100%</button>' +
                '<button type="button" data-v="in" aria-label="Zoom in">+</button></div>' +
              '</div>' +
              '<div class="al-viewer-stage"></div>' +
              '<p class="al-viewer-note"></p>' +
              '<div class="al-viewer-foot"><button type="button" class="btn btn-primary" data-v="close">Close</button></div>' +
            '</div>';
        document.body.appendChild(viewer);

        viewer.addEventListener('click', function (e) {
            if (e.target === viewer) { closeViewer(); return; }
            var b = e.target.closest('[data-v]');
            if (!b) return;
            var v = b.getAttribute('data-v');
            if (v === 'close') closeViewer();
            else if (v === 'in') setZoom(viewerState.z + 0.25);
            else if (v === 'out') setZoom(viewerState.z - 0.25);
            else if (v === 'reset') setZoom(1);
            else if (v === 'side') { viewerState.i = parseInt(b.getAttribute('data-i'), 10); viewerState.z = 1; renderViewer(); }
        });
    }

    function openViewer(section, image, opener) {
        if (!viewer) buildViewer();
        var list = section.images.filter(function (x) { return x.type === 'image'; });
        var info = section.viewer || {};
        viewerState = { list: list, i: Math.max(0, list.indexOf(image)), z: 1, opener: opener };
        viewer.querySelector('.al-viewer-title').textContent = section.title || 'Picture';
        viewer.querySelector('.al-viewer-sub').textContent =
            [titleEl.textContent, info.subtitle].filter(Boolean).join(' · ');
        var note = viewer.querySelector('.al-viewer-note');
        note.textContent = info.note || '';
        note.hidden = !info.note;

        var sides = viewer.querySelector('[data-role="sides"]');
        sides.innerHTML = '';
        sides.hidden = list.length < 2;
        list.forEach(function (im, idx) {
            var b = el('button', '', im.label || ('Picture ' + (idx + 1)));
            b.type = 'button';
            b.setAttribute('data-v', 'side');
            b.setAttribute('data-i', idx);
            sides.appendChild(b);
        });
        viewer.hidden = false;
        renderViewer();
        viewer.querySelector('.al-viewer-x').focus();
    }

    function viewerBase() {
        var stage = viewer.querySelector('.al-viewer-stage');
        return Math.max(160, Math.min(520, stage.clientWidth - 40));
    }

    function renderViewer() {
        var st = viewerState, stage = viewer.querySelector('.al-viewer-stage');
        stage.innerHTML = '';
        var img = el('img');
        img.alt = (st.list[st.i] && st.list[st.i].label ? st.list[st.i].label + ' of ' : '') + (viewer.querySelector('.al-viewer-title').textContent || 'picture');
        img.style.width = Math.round(viewerBase() * st.z) + 'px';
        img.addEventListener('error', function () {
            stage.innerHTML = '';
            stage.appendChild(el('p', 'al-viewer-err', 'This picture could not be loaded. It may have been deleted.'));
        });
        img.src = st.list[st.i].src;
        stage.appendChild(img);
        viewer.querySelectorAll('[data-v="side"]').forEach(function (b) {
            b.classList.toggle('on', parseInt(b.getAttribute('data-i'), 10) === st.i);
        });
        viewer.querySelector('.al-zoom').textContent = Math.round(st.z * 100) + '%';
    }

    function setZoom(z) {
        viewerState.z = Math.min(3, Math.max(0.5, Math.round(z * 100) / 100));
        renderViewer();
    }

    function closeViewer() {
        if (!viewer || viewer.hidden) return;
        viewer.hidden = true;
        viewer.querySelector('.al-viewer-stage').innerHTML = '';
        if (viewerState.opener && viewerState.opener.focus) viewerState.opener.focus();
    }

    function renderDetail(d) {
        titleEl.textContent = d.title || defaultTitle;
        subEl.textContent = '';
        if (d.subtitle) subEl.appendChild(el('span', '', d.subtitle));
        if (d.badge && d.badge.label) {
            subEl.appendChild(el('span', 'status-pill al-pill al-pill-' + (d.badge.tone || 'gray'), d.badge.label));
        }
        if (isModal) avatarEl.textContent = initialsOf(d.title);
        body.innerHTML = '';
        appendSections(body, d.sections);
        if (d.tabs && d.tabs.length) renderTabs(d.tabs);
        if (d.link && d.link.href) {
            var a = el('a', 'btn btn-secondary al-drawer-link', d.link.label || 'Open');
            a.href = d.link.href;
            body.appendChild(a);
        }
    }

    function loadDetail(id) {
        var seq = ++requestSeq;
        titleEl.textContent = defaultTitle;
        subEl.textContent = '';
        if (avatarEl) avatarEl.textContent = '';
        renderMessage('Loading…', 'al-loading');
        openDrawer();
        fetch('records-actions.php?action=detail&module=' + encodeURIComponent(moduleKey) + '&id=' + encodeURIComponent(id),
              { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) {
                return r.json().catch(function () { throw new Error('The server returned an unexpected response.'); });
            })
            .then(function (res) {
                if (seq !== requestSeq) return; // a newer click won
                if (!res.success) throw new Error(res.error || 'Could not load the record.');
                renderDetail(res.data);
            })
            .catch(function (err) {
                if (seq !== requestSeq) return;
                renderMessage(err.message || 'Network error - please try again.', 'al-error');
            });
    }

    document.addEventListener('click', function (e) {
        var trigger = e.target.closest('[data-al-detail]');
        if (trigger && !e.target.closest('a')) {
            e.preventDefault();
            loadDetail(trigger.getAttribute('data-al-detail'));
        }
    });
    document.addEventListener('keydown', function (e) {
        // The viewer sits on top of the record pop-up: Esc closes it first.
        if (viewer && !viewer.hidden) {
            if (e.key === 'Escape') { closeViewer(); }
            else if (e.key === '+' || e.key === '=') { setZoom(viewerState.z + 0.25); }
            else if (e.key === '-') { setZoom(viewerState.z - 0.25); }
            else if (e.key === '0') { setZoom(1); }
            else if (e.key === 'Tab') {
                var f = viewer.querySelectorAll('button:not([hidden])');
                var vis = Array.prototype.filter.call(f, function (n) { return n.offsetParent !== null || n === document.activeElement; });
                if (vis.length) {
                    var first = vis[0], last = vis[vis.length - 1];
                    if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
                    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
                }
            }
            return;
        }
        if (e.key === 'Escape' && !backdrop.hidden) { closeDrawer(); return; }
        if ((e.key === 'Enter' || e.key === ' ') && e.target.matches && e.target.matches('tr[data-al-detail]')) {
            e.preventDefault();
            loadDetail(e.target.getAttribute('data-al-detail'));
        }
    });
    backdrop.addEventListener('click', function (e) {
        if (e.target === backdrop || e.target.closest('[data-al-close]')) closeDrawer();
    });
    // ---- Age range: name the age group(s) as the admin types ---------------
    // Same bands and wording as includes/age_groups.php (sent in data-bands).
    document.querySelectorAll('[data-age-hint]').forEach(function (hint) {
        var bands = [];
        try { bands = JSON.parse(hint.getAttribute('data-bands') || '[]'); } catch (e) { return; }
        var cell = hint.closest('.alg-field');
        var inputs = cell ? cell.querySelectorAll('input[type="number"]') : [];
        if (inputs.length < 2) return;
        function num(input) {
            var v = input.value.trim();
            return /^\d+$/.test(v) ? parseInt(v, 10) : null;
        }
        function label(from, to) {
            if (from === null && to === null) return '';
            if (from !== null && to !== null && from > to) { var t = from; from = to; to = t; }
            var lo = from === null ? 0 : from, hi = to === null ? Infinity : to;
            var hit = bands.filter(function (b) {
                var max = b.max === null ? Infinity : b.max;
                return lo <= max && hi >= b.min;
            });
            if (!hit.length) return '';
            if (hit.length === bands.length) return 'All ages';
            var text = hit.length === 1 ? hit[0].label : hit[0].label + ' to ' + hit[hit.length - 1].label;
            var allMinor = hit.every(function (b) { return b.minor; });
            if (allMinor) text += hit.length === 1 ? ' (minor)' : ' (minors)';
            return text;
        }
        function update() {
            var t = label(num(inputs[0]), num(inputs[1]));
            hint.textContent = t;
            hint.hidden = t === '';
        }
        inputs[0].addEventListener('input', update);
        inputs[1].addEventListener('input', update);
        update();
    });
})();
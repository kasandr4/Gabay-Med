// assets/js/notifications-page.js
// The Notifications page (2026-12-17, includes/notifications_page.php).
//
// PHP draws the first 20 rows from the URL; this script takes over:
//   * filters (All / Unread, kind chips, search, time range) reload the list
//     through the portal's includes/notifications_api.php and keep the
//     address in step (?show=&kind=&q=&days=) so refresh / Back keep them;
//   * "Show older" adds 20 more;
//   * a row (click, Enter or Space) is marked read, then its page opens -
//     the same as the bell; the toggle marks one read / unread;
//   * ticking rows shows the bulk bar (only rows on screen; any filter
//     change clears the selection);
//   * Mark all as read.
// Writes are POSTs with the CSRF token. row() must match np_row_html().
(function () {
    'use strict';
    var page = document.getElementById('npPage');
    if (!page) return;
    page.classList.add('np-js');

    var API = page.dataset.api;
    var CSRF = page.dataset.csrf || '';
    var ICONS = window.GM_NOTIF_ICONS || {};
    var KIND_LABELS = JSON.parse(page.dataset.kinds || '{}'); // NOTIFICATION_CATEGORY_LABELS, in order
    var state = JSON.parse(page.dataset.state || '{}');
    var offset = 0, lastGroup = null, groupCounts = {}, total = 0, loading = false, seq = 0;
    var selected = new Set();

    var $ = function (id) { return document.getElementById(id); };
    var list = $('npList'), more = $('npMore'), kinds = $('npKinds'), bars = $('npBars');
    var sub = $('npSub'), tabCount = $('npTabCount'), markAll = $('npMarkAll');
    var bulk = $('npBulk'), bulkN = $('npBulkN'), qBox = $('npQ'), range = $('npRange');
    var live = $('npLive'), toast = $('npToast');

    function esc(s) {
        var d = document.createElement('div');
        d.textContent = s == null ? '' : String(s);
        return d.innerHTML.replace(/"/g, '&quot;');
    }
    function svg(paths, size) {
        size = size || 18;
        return '<svg width="' + size + '" height="' + size + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + paths + '</svg>';
    }
    var I_READ = '<path d="M20 6 9 17l-5-5"/>';
    var I_UNREAD = '<rect x="4" y="4" width="16" height="16" rx="2"/><circle cx="17" cy="7" r="3" fill="currentColor"/>';
    var I_SEARCH = '<circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/>';
    var KIND_ORDER = Object.keys(KIND_LABELS);

    function safeLink(link) {
        return !!link && !/^\s*(javascript|data|vbscript):/i.test(link) && !/^\s*([a-z][a-z0-9+.-]*:)?\/\//i.test(link);
    }

    function url(change) {
        var s = Object.assign({}, state, change || {});
        var p = new URLSearchParams();
        if (s.show === 'unread') p.set('show', 'unread');
        if (s.kind) p.set('kind', s.kind);
        if (s.q) p.set('q', s.q);
        if (+s.days > 0) p.set('days', s.days);
        var q = p.toString();
        return 'notifications.php' + (q ? '?' + q : '');
    }

    function announce(msg) {
        live.textContent = '';
        setTimeout(function () { live.textContent = msg; }, 30);
        toast.textContent = msg;
        toast.classList.add('is-on');
        clearTimeout(announce.t);
        announce.t = setTimeout(function () { toast.classList.remove('is-on'); }, 2400);
    }

    function post(params) {
        var body = new URLSearchParams();
        Object.keys(params).forEach(function (k) {
            [].concat(params[k]).forEach(function (v) { body.append(k, v); });
        });
        body.append('csrf_token', CSRF);
        return fetch(API, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (r) { return r.json().then(function (d) { if (!r.ok || d.success === false) throw new Error(d.error || 'Something went wrong'); return d; }); });
    }

    // ---- rendering (same markup as includes/notifications_page.php) ----
    function dayHtml(group) {
        var n = groupCounts[group] || 0;
        return '<div class="np-day" role="heading" aria-level="2"><span>' + esc(group) + '</span>' +
            '<span class="np-day-n num" aria-label="' + n + ' notification' + (n === 1 ? '' : 's') + '">' + n + '</span></div>';
    }

    function row(n) {
        var unread = !n.is_read;
        var tone = ['info', 'success', 'warning', 'critical'].indexOf(n.type) >= 0 ? n.type : 'info';
        var link = safeLink(n.link) ? n.link : '';
        var label = unread ? 'Mark as read' : 'Mark as unread';
        var short = n.message.length > 80 ? n.message.slice(0, 79) + '…' : n.message;
        return '<div class="np-row' + (unread ? ' is-unread' : '') + (selected.has(n.notification_id) ? ' is-sel' : '') + '" data-id="' + n.notification_id + '" data-link="' + esc(link) + '">' +
            '<input type="checkbox" class="np-check np-js-only" aria-label="Select: ' + esc(short) + '"' + (selected.has(n.notification_id) ? ' checked' : '') + '>' +
            '<span class="gmn-icon gmn-tone-' + tone + ' np-ic">' + svg(ICONS[n.category] || ICONS.general || '') + '</span>' +
            '<div class="np-body"><p class="np-msg">' + esc(n.message) + '</p>' +
            '<p class="np-meta"><span class="np-k">' + esc(n.category_label) + '</span>' +
            '<time class="num" title="' + esc(n.full_time) + '">' + esc(n.time_ago) + '</time>' +
            (link ? '<a class="np-open" href="' + esc(link) + '">Open ' + esc(n.link_label) + '</a>' : '') +
            '</p></div>' +
            '<button type="button" class="np-toggle np-js-only" data-toggle aria-label="' + label + '" title="' + label + '">' + svg(unread ? I_READ : I_UNREAD, 17) + '</button>' +
            '</div>';
    }

    // Rows become keyboard-usable here (PHP leaves them plain for no-JS).
    function enhance(scope) {
        scope.querySelectorAll('.np-row').forEach(function (r) {
            var body = r.querySelector('.np-body');
            if (!body || body.hasAttribute('tabindex')) return;
            var msg = r.querySelector('.np-msg').textContent;
            body.setAttribute('tabindex', '0');
            body.setAttribute('role', r.dataset.link ? 'link' : 'button');
            body.setAttribute('aria-label', msg + (r.classList.contains('is-unread') ? ' (unread)' : ''));
            var open = r.querySelector('.np-open');
            if (open) open.setAttribute('tabindex', '-1');
        });
    }

    function emptyHtml() {
        var filtered = state.kind || state.q || +state.days > 0;
        if (state.show === 'unread' && !filtered) {
            return '<div class="np-empty"><span class="np-empty-ic is-done">' + svg(I_READ, 26) + '</span><h2>You’re all caught up</h2><p>New notifications will show here.</p>' +
                '<a class="np-btn" href="' + esc(url({ show: 'all' })) + '" data-np-show="all">Show all notifications</a></div>';
        }
        if (!filtered && state.show === 'all') {
            return '<div class="np-empty"><span class="np-empty-ic">' + svg(ICONS.general || '', 26) + '</span><h2>No notifications yet</h2><p>Updates about your work will show here.</p></div>';
        }
        return '<div class="np-empty"><span class="np-empty-ic">' + svg(I_SEARCH, 26) + '</span><h2>No notifications match</h2><p>Try another word, kind or time range.</p>' +
            '<a class="np-btn" href="' + esc(url({ kind: '', q: '', days: 0 })) + '" data-np-clear>Clear filters</a></div>';
    }

    function renderKinds(counts) {
        var sum = 0;
        Object.keys(counts).forEach(function (k) { sum += counts[k]; });
        var h = '<a class="np-kind' + (state.kind ? '' : ' is-on') + '" href="' + esc(url({ kind: '' })) + '" data-kind=""' + (state.kind ? '' : ' aria-current="true"') + '>All kinds <span class="num">' + sum + '</span></a>';
        KIND_ORDER.forEach(function (k) {
            var c = counts[k] || 0;
            if (!c && state.kind !== k) return;
            var on = state.kind === k;
            h += '<a class="np-kind' + (on ? ' is-on' : '') + '" href="' + esc(url({ kind: k })) + '" data-kind="' + k + '"' + (on ? ' aria-current="true"' : '') + '>' + esc(KIND_LABELS[k] || k) + ' <span class="num">' + c + '</span></a>';
        });
        kinds.innerHTML = h;
        kinds.hidden = !sum && !state.kind;
        kinds.dispatchEvent(new Event('scroll')); // responsive-fixes.js re-checks its edge fade
    }

    function renderBars(by) {
        var keys = Object.keys(by);
        if (!keys.length) {
            bars.innerHTML = '<p class="np-rail-sub np-rail-none">Nothing unread.</p>';
            return;
        }
        var max = Math.max.apply(null, keys.map(function (k) { return by[k]; }).concat(1));
        bars.innerHTML = keys.map(function (k) {
            return '<a class="np-bar" href="' + esc(url({ show: 'unread', kind: k, q: '', days: 0 })) + '" data-kind="' + k + '"><span>' + esc(KIND_LABELS[k] || k) + '</span><span class="num">' + by[k] + '</span>' +
                '<span class="np-bar-track" aria-hidden="true"><i style="transform:scaleX(' + (by[k] / max).toFixed(4) + ')"></i></span></a>';
        }).join('');
    }

    function renderCounts(d) {
        var u = d.unread_count || 0, all = d.total_all || 0;
        sub.textContent = all === 0 ? 'No notifications yet' : (u > 0 ? u + ' unread of ' + all : 'All ' + all + ' read') + ' · newest first';
        tabCount.textContent = u;
        tabCount.hidden = !u;
        markAll.disabled = !u;
        renderKinds(d.kind_counts || {});
        renderBars(d.unread_by_kind || {});
        if (window.updateBellBadge) window.updateBellBadge();
    }

    function renderMore() {
        var shown = list.querySelectorAll('.np-row').length;
        more.hidden = total === 0;
        if (total === 0) { more.innerHTML = ''; return; }
        var left = total - shown;
        more.innerHTML = '<span class="num">Showing ' + shown + ' of ' + total + '</span>' +
            (left > 0 ? '<button type="button" class="np-btn np-older" id="npOlder">Show older (' + Math.min(20, left) + ')</button>' : '<span>That’s everything.</span>');
    }

    function syncControls() {
        page.querySelectorAll('.np-tab').forEach(function (t) {
            var on = t.dataset.show === state.show;
            t.classList.toggle('is-on', on);
            if (on) t.setAttribute('aria-current', 'true'); else t.removeAttribute('aria-current');
            t.href = url({ show: t.dataset.show });
        });
        if (qBox.value !== state.q) qBox.value = state.q;
        range.value = +state.days > 0 ? String(state.days) : '';
        history.replaceState(null, '', url());
    }

    // ---- loading ----
    function load(append) {
        var my = ++seq;
        if (!append) {
            offset = 0;
            lastGroup = null;
            selected.clear();
            updateBulk();
            list.setAttribute('aria-busy', 'true');
            list.classList.add('is-loading');
        } else {
            var btn = $('npOlder');
            if (btn) { btn.disabled = true; btn.textContent = 'Loading…'; }
        }
        loading = true;
        var p = new URLSearchParams({ action: 'list', limit: '20', offset: String(offset), show: state.show });
        if (state.kind) p.set('kind', state.kind);
        if (state.q) p.set('q', state.q);
        if (+state.days > 0) p.set('days', String(state.days));
        return fetch(API + '?' + p.toString(), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (my !== seq) return; // a newer filter change won
                if (!d || !Array.isArray(d.notifications)) throw new Error(d && d.error);
                total = d.total || 0;
                groupCounts = d.group_counts || {};
                var h = '';
                d.notifications.forEach(function (n) {
                    if (n.group !== lastGroup) { lastGroup = n.group; h += dayHtml(n.group); }
                    h += row(n);
                });
                if (!append) list.innerHTML = d.notifications.length ? h : emptyHtml();
                else list.insertAdjacentHTML('beforeend', h);
                offset += d.notifications.length;
                enhance(list);
                renderMore();
                renderCounts(d);
            })
            .catch(function (e) {
                if (my !== seq) return;
                if (!append) list.innerHTML = '<div class="np-empty"><h2>Couldn’t load notifications</h2><p>' + esc((e && e.message) || 'Check your connection and try again.') + '</p></div>';
                renderMore();
            })
            .then(function () {
                if (my !== seq) return;
                loading = false;
                list.setAttribute('aria-busy', 'false');
                list.classList.remove('is-loading');
            });
    }

    // Counts only (after marking): the rows on screen stay where they are.
    function refreshCounts() {
        var p = new URLSearchParams({ action: 'list', limit: '20', offset: '0', show: state.show });
        if (state.kind) p.set('kind', state.kind);
        if (state.q) p.set('q', state.q);
        if (+state.days > 0) p.set('days', String(state.days));
        return fetch(API + '?' + p.toString(), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d || !Array.isArray(d.notifications)) return;
                total = Math.max(d.total || 0, list.querySelectorAll('.np-row').length);
                renderMore();
                renderCounts(d);
            }).catch(function () {});
    }

    function setFilter(change) {
        Object.assign(state, change);
        syncControls();
        return load(false);
    }

    // ---- row state ----
    function setRowRead(r, read) {
        r.classList.toggle('is-unread', !read);
        var t = r.querySelector('[data-toggle]');
        var label = read ? 'Mark as unread' : 'Mark as read';
        t.setAttribute('aria-label', label);
        t.title = label;
        t.innerHTML = svg(read ? I_UNREAD : I_READ, 17);
        var body = r.querySelector('.np-body');
        body.setAttribute('aria-label', r.querySelector('.np-msg').textContent + (read ? '' : ' (unread)'));
    }

    function openRow(r) {
        var link = r.dataset.link;
        var done = function () {
            if (safeLink(link)) { window.location.href = link; return; }
            refreshCounts();
        };
        if (!r.classList.contains('is-unread')) { done(); return; }
        post({ action: 'mark_read', id: r.dataset.id })
            .then(function () { setRowRead(r, true); })
            .catch(function () {})
            .then(done);
    }

    function updateBulk() {
        bulk.hidden = !selected.size;
        bulkN.textContent = selected.size + ' selected';
    }

    function bulkMark(read) {
        var ids = Array.from(selected);
        if (!ids.length) return;
        post({ action: 'mark_many', 'ids[]': ids, read: read ? '1' : '0' })
            .then(function (d) {
                ids.forEach(function (id) {
                    var r = list.querySelector('.np-row[data-id="' + id + '"]');
                    if (r) {
                        setRowRead(r, read);
                        r.classList.remove('is-sel');
                        r.querySelector('.np-check').checked = false;
                    }
                });
                selected.clear();
                updateBulk();
                announce(ids.length + ' marked as ' + (read ? 'read' : 'unread'));
                refreshCounts();
            })
            .catch(function (e) { announce(e.message || 'Couldn’t update. Try again.'); });
    }

    // ---- events ----
    page.addEventListener('click', function (e) {
        var a = e.target.closest('a');
        if (a && a.dataset.show !== undefined && a.classList.contains('np-tab')) { e.preventDefault(); setFilter({ show: a.dataset.show }); return; }
        if (a && a.classList.contains('np-kind')) { e.preventDefault(); setFilter({ kind: a.dataset.kind }); return; }
        if (a && a.classList.contains('np-bar')) { e.preventDefault(); setFilter({ show: 'unread', kind: a.dataset.kind, q: '', days: 0 }); return; }
        if (a && a.hasAttribute('data-np-clear')) { e.preventDefault(); setFilter({ kind: '', q: '', days: 0 }); return; }
        if (a && a.dataset.npShow) { e.preventDefault(); setFilter({ show: a.dataset.npShow }); return; }
        if (e.target.closest('#npOlder')) { if (!loading) load(true); return; }

        var r = e.target.closest('.np-row');
        if (!r) return;
        if (e.target.matches('.np-check')) return; // handled by "change"
        var tg = e.target.closest('[data-toggle]');
        if (tg) {
            var read = r.classList.contains('is-unread');
            post({ action: read ? 'mark_read' : 'mark_unread', id: r.dataset.id })
                .then(function () { setRowRead(r, read); announce(read ? 'Marked as read' : 'Marked as unread'); refreshCounts(); })
                .catch(function (err) { announce(err.message || 'Couldn’t update. Try again.'); });
            return;
        }
        if (e.target.closest('.np-open') || e.target.closest('.np-body')) {
            e.preventDefault();
            openRow(r);
        }
    });

    list.addEventListener('change', function (e) {
        if (!e.target.matches('.np-check')) return;
        var r = e.target.closest('.np-row');
        var id = +r.dataset.id;
        if (e.target.checked) selected.add(id); else selected.delete(id);
        r.classList.toggle('is-sel', e.target.checked);
        updateBulk();
    });

    list.addEventListener('keydown', function (e) {
        if ((e.key === 'Enter' || e.key === ' ') && e.target.classList.contains('np-body')) {
            e.preventDefault();
            openRow(e.target.closest('.np-row'));
        }
    });

    $('npBulkRead').addEventListener('click', function () { bulkMark(true); });
    $('npBulkUnread').addEventListener('click', function () { bulkMark(false); });
    $('npBulkClear').addEventListener('click', function () {
        selected.clear();
        list.querySelectorAll('.np-check:checked').forEach(function (c) { c.checked = false; c.closest('.np-row').classList.remove('is-sel'); });
        updateBulk();
    });

    markAll.addEventListener('click', function () {
        markAll.disabled = true;
        post({ action: 'mark_all_read' })
            .then(function (d) {
                announce(d.changed + ' notification' + (d.changed === 1 ? '' : 's') + ' marked as read');
                load(false);
            })
            .catch(function (e) { markAll.disabled = false; announce(e.message || 'Couldn’t update. Try again.'); });
    });

    $('npTools').addEventListener('submit', function (e) {
        e.preventDefault();
        setFilter({ q: qBox.value.trim().slice(0, 100) });
    });
    var typing;
    qBox.addEventListener('input', function () {
        clearTimeout(typing);
        typing = setTimeout(function () {
            var q = qBox.value.trim().slice(0, 100);
            if (q !== state.q) setFilter({ q: q });
        }, 300);
    });
    range.addEventListener('change', function () { setFilter({ days: +range.value || 0 }); });

    // Sticky day headers sit under the phone top bar when it is pinned.
    function stickyTop() {
        var bar = document.querySelector('.mobile-topbar');
        var h = 0;
        if (bar) {
            var cs = getComputedStyle(bar);
            if (cs.display !== 'none' && (cs.position === 'fixed' || cs.position === 'sticky')) h = bar.getBoundingClientRect().height;
        }
        page.style.setProperty('--np-top', Math.round(h) + 'px');
    }
    window.addEventListener('resize', stickyTop);

    stickyTop();
    enhance(list);
    syncControls();
})();

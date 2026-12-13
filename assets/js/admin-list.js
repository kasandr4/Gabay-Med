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
//   3. the floating details panel: click a row (or its View button) -> fetch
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
            form.querySelectorAll('input[type="search"], input[data-search-box], input.al-text-filter').forEach(function (el) {
                if (el.value.trim() === '') el.disabled = true;
            });
        });
    }

    // ---------------- 3. Floating details panel (2026-12-05) ----------------
    // One panel for every module and portal (design: docs/view-details-prototype.html).
    // Sorting rule, the same for every record:
    //   * sections with rows / images (no table)  -> fact cards, side by side;
    //     a card with more than 6 rows is a wide card (2 columns of rows);
    //   * sections with a table or text, a rows section titled "...timeline",
    //     and every item in d.tabs              -> lists;
    //     2+ lists -> tab bar with counts; 1 list -> heading, no tab bar.
    // Every server value goes in with textContent.
    function initPanel() {
        var backdrop = document.getElementById('alPanel');
        if (!backdrop) return;
        // Direct child of <body>: no ancestor can clip it or trap its z-index,
        // and Print can hide everything else with one rule.
        document.body.appendChild(backdrop);

        var moduleKey = backdrop.getAttribute('data-module');
        var panel = backdrop.querySelector('.al-panel');
        var body = document.getElementById('alPanelBody');
        var titleEl = document.getElementById('alPanelTitle');
        var subEl = document.getElementById('alPanelSub');
        var factsEl = document.getElementById('alPanelFacts');
        var linkSlot = document.getElementById('alPanelLink');
        var avatarEl = document.getElementById('alPanelAvatar');
        var defaultTitle = titleEl.textContent;
        var lastFocus = null;
        var requestSeq = 0;
        var hideTimer = null;

        function el(tag, cls, text) {
            var n = document.createElement(tag);
            if (cls) n.className = cls;
            if (text !== undefined && text !== null) n.textContent = String(text);
            return n;
        }
        function blank(v) { return v === null || v === undefined || v === ''; }
        function show(v) { return blank(v) ? '—' : v; }

        // A value is plain text, or (2026-12-07, vital signs) a rich value
        // { lines: [[{ t, tone, title }, ...], ...] }: each line's parts are
        // joined with " · "; tone 'warn' / 'bad' colours a flagged reading
        // amber / red, 'muted' greys it; title is the flag (e.g. "Fever").
        function isRich(v) { return v !== null && typeof v === 'object' && Array.isArray(v.lines); }
        function valueNode(tag, cls, v) {
            if (!isRich(v)) return el(tag, cls, show(v));
            var n = el(tag, cls + ' al-rich');
            v.lines.forEach(function (line) {
                var ln = el('span', 'al-rich-line');
                (line || []).forEach(function (p, i) {
                    if (i > 0) ln.appendChild(el('span', 'al-rich-sep', ' · '));
                    var s = el('span', p.tone ? 'al-tone-' + p.tone : '', p.t);
                    if (p.title) {
                        s.title = p.title;
                        if (p.tone === 'warn' || p.tone === 'bad') s.appendChild(el('span', 'al-rich-flag', ' (' + p.title + ')'));
                    }
                    ln.appendChild(s);
                });
                n.appendChild(ln);
            });
            return n;
        }

        function openPanel() {
            if (hideTimer) { clearTimeout(hideTimer); hideTimer = null; }
            if (backdrop.hidden) lastFocus = document.activeElement;
            backdrop.hidden = false;
            requestAnimationFrame(function () { backdrop.classList.add('active'); });
            document.body.classList.add('al-panel-open');
            backdrop.querySelector('[data-al-close]').focus();
        }

        function closePanel() {
            closeViewer();
            closePhoto();
            requestSeq++; // a fetch still in flight must not refill a closed panel
            backdrop.classList.remove('active');
            document.body.classList.remove('al-panel-open');
            hideTimer = setTimeout(function () { backdrop.hidden = true; hideTimer = null; }, 180);
            if (lastFocus && lastFocus.focus && document.contains(lastFocus)) lastFocus.focus();
        }

        function renderMessage(text, cls) {
            body.innerHTML = '';
            body.appendChild(el('p', 'al-panel-message ' + (cls || ''), text));
        }

        function rowsBlock(rows) {
            var wrap = el('div', 'al-rows');
            rows.forEach(function (r) {
                var row = el('div', 'al-info-row');
                row.appendChild(el('span', 'al-info-key', r[0]));
                row.appendChild(valueNode('span', 'al-info-value', r[1]));
                wrap.appendChild(row);
            });
            return wrap;
        }

        function tableBlock(headers, rows, emptyText) {
            if (!rows || !rows.length) return el('p', 'al-panel-empty', emptyText || 'Nothing recorded.');
            var wrap = el('div', 'al-table-scroll');
            var t = el('table', 'al-mini-table');
            var thead = el('thead'), thr = el('tr');
            (headers || []).forEach(function (hd) { thr.appendChild(el('th', '', hd)); });
            thead.appendChild(thr); t.appendChild(thead);
            var tb = el('tbody');
            rows.forEach(function (r) {
                var tr = el('tr');
                r.forEach(function (c) { tr.appendChild(valueNode('td', 'al-cell', c)); });
                tb.appendChild(tr);
            });
            t.appendChild(tb); wrap.appendChild(t);
            return wrap;
        }

        // Image thumbnails (e.g. a patient's sign-up ID). Pictures open the
        // full-size viewer; a PDF can't be zoomed here, so it opens a new tab.
        function imagesBlock(s) {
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
            return imgs;
        }

        // Contents of one section (no title) - used inside cards and list panes.
        function sectionContent(s, target) {
            if (s.rows && s.rows.length) target.appendChild(rowsBlock(s.rows));
            if (s.images && s.images.length) target.appendChild(imagesBlock(s));
            if (s.table) target.appendChild(tableBlock(s.table.headers, s.table.rows, s.empty));
            if (s.text !== undefined) target.appendChild(el('p', 'al-panel-text', s.text || s.empty || '—'));
        }

        function isTimeline(s) { return !!s.rows && /timeline/i.test(s.title || ''); }
        function isCard(s) { return !s.table && !isTimeline(s) && ((s.rows && s.rows.length) || (s.images && s.images.length)); }

        function cardNode(s) {
            var wide = !!(s.rows && s.rows.length > 6);
            var card = el('section', 'al-fcard' + (wide ? ' al-fcard-wide' : '') + (s.tone === 'warn' ? ' al-fcard-warn' : '') + (s.tone === 'amber' ? ' al-fcard-amber' : ''));
            if (s.title) card.appendChild(el('h3', 'al-fcard-title', s.title));
            sectionContent(s, card);
            return { node: card, units: wide ? 2 : 1 };
        }

        // A list: { label, count, fill(pane) }.
        function listFromSection(s) {
            if (isTimeline(s)) {
                var steps = s.rows.filter(function (r) { return !blank(r[1]); });
                return {
                    label: s.title, count: steps.length,
                    fill: function (pane) { pane.appendChild(tableBlock(['Step', 'Details'], steps, s.empty || 'Nothing recorded yet.')); }
                };
            }
            return {
                label: s.title || 'Details',
                count: s.table ? (s.table.rows || []).length : null,
                fill: function (pane) { sectionContent(s, pane); }
            };
        }
        function listFromTab(tab) {
            return {
                label: tab.label,
                count: blank(tab.count) ? null : tab.count,
                fill: function (pane) {
                    (tab.sections || []).forEach(function (s, i) {
                        // A tab with several sections keeps their titles.
                        if (s.title && (tab.sections.length > 1 || i > 0)) pane.appendChild(el('h4', 'al-pane-sub', s.title));
                        sectionContent(s, pane);
                    });
                }
            };
        }

        function printHeading(list) {
            return el('h4', 'al-print-only al-pane-sub', list.label + (list.count !== null ? ' (' + list.count + ')' : ''));
        }

        function renderLists(lists) {
            var box = el('div', 'al-lists');
            if (lists.length === 1) {
                var l = lists[0];
                box.classList.add('al-lists-single');
                if (l.count === 0) box.classList.add('al-lists-compact'); // empty: no reserved height
                var head = el('div', 'al-lists-head', l.label);
                if (l.count !== null) head.appendChild(el('span', 'al-tab-count', l.count));
                box.appendChild(head);
                var only = el('div', 'al-list-pane');
                l.fill(only);
                box.appendChild(only);
                return box;
            }
            var bar = el('div', 'al-tabs');
            bar.setAttribute('role', 'tablist');
            bar.setAttribute('aria-label', 'Record lists');
            var items = [];
            var uid = 'alTab' + (++tabSeq);
            lists.forEach(function (l, i) {
                var btn = el('button', 'al-tab');
                btn.type = 'button';
                btn.id = uid + '-' + i;
                btn.setAttribute('role', 'tab');
                btn.setAttribute('aria-controls', uid + '-p' + i);
                btn.appendChild(document.createTextNode(l.label));
                if (l.count !== null) btn.appendChild(el('span', 'al-tab-count', l.count));
                var pane = el('div', 'al-list-pane');
                pane.id = uid + '-p' + i;
                pane.setAttribute('role', 'tabpanel');
                pane.setAttribute('aria-labelledby', btn.id);
                pane.appendChild(printHeading(l));
                l.fill(pane);
                btn.addEventListener('click', function () { select(i, false, true); });
                btn.addEventListener('keydown', function (e) {
                    var n = null;
                    if (e.key === 'ArrowRight') n = (i + 1) % items.length;
                    else if (e.key === 'ArrowLeft') n = (i - 1 + items.length) % items.length;
                    else if (e.key === 'Home') n = 0;
                    else if (e.key === 'End') n = items.length - 1;
                    if (n !== null) { e.preventDefault(); select(n, true, true); }
                });
                bar.appendChild(btn);
                items.push({ btn: btn, pane: pane });
            });
            function select(n, focus, byUser) {
                items.forEach(function (it, i) {
                    var on = i === n;
                    it.btn.setAttribute('aria-selected', on ? 'true' : 'false');
                    it.btn.tabIndex = on ? 0 : -1;
                    it.pane.hidden = !on;
                });
                items[n].pane.scrollTop = 0;
                if (focus) items[n].btn.focus({ preventScroll: true });
                if (byUser) revealTab(bar, items[n].btn);
            }
            box.appendChild(bar);
            items.forEach(function (it) { box.appendChild(it.pane); });
            select(0, false, false);
            return box;
        }
        var tabSeq = 0;

        // Bring the chosen tab into view: sideways inside the tab bar only,
        // and - if the user had scrolled past the tab bar (phone: the whole
        // panel scrolls; short window: the body does) - back to just under
        // the pinned header, so the new list starts at its top.
        function revealTab(bar, btn) {
            var br = bar.getBoundingClientRect(), tr = btn.getBoundingClientRect();
            if (tr.left < br.left) bar.scrollLeft -= br.left - tr.left + 8;
            else if (tr.right > br.right) bar.scrollLeft += tr.right - br.right + 8;

            var scroller = /auto|scroll/.test(getComputedStyle(panel).overflowY) ? panel : body;
            var headBottom = panel.querySelector('.al-panel-head').getBoundingClientRect().bottom;
            var barTop = bar.getBoundingClientRect().top;
            if (barTop < headBottom) scroller.scrollTop -= headBottom - barTop + 4;
        }

        function initialsOf(name) {
            // Words that start with a letter ("Paracetamol 500mg" -> "P", not "P5").
            var words = String(name || '').replace(/^Dr\.?\s+/i, '').trim().split(/\s+/).filter(function (w) { return /^[("'\[]?[A-Za-z]/.test(w); });
            return words.slice(0, 2).map(function (w) { return w.replace(/[^A-Za-z]/g, '').charAt(0).toUpperCase(); }).join('')
                || String(name || '?').trim().charAt(0).toUpperCase() || '?';
        }

        // ---- Patient profile photo (2026-12-05) ----------------------------
        // When the record has d.photo (patients), the header avatar becomes a
        // button: the photo, or the initials with a "+" when there is none.
        // It opens the "Patient photo & ID" pop-up (below). Every value from
        // the server goes in with textContent / src, never innerHTML.
        var current = null; // the record shown, for the photo pop-up

        function renderAvatar(d) {
            avatarEl.textContent = '';
            avatarEl.classList.remove('al-avatar-ph');
            avatarEl.setAttribute('aria-hidden', 'true');
            if (!d || !d.photo) {
                avatarEl.textContent = d ? initialsOf(d.title) : '';
                return;
            }
            avatarEl.classList.add('al-avatar-ph');
            avatarEl.removeAttribute('aria-hidden');
            var has = !!d.photo.src;
            var btn = el('button', 'al-photo-btn' + (has ? '' : ' al-photo-none'));
            btn.type = 'button';
            btn.setAttribute('data-al-photo', '');
            btn.setAttribute('aria-label', has ? 'Photo of ' + (d.title || 'the patient') + '. Open patient photo and ID' : 'No photo yet. Open patient photo and ID');
            if (has) {
                var img = el('img');
                img.alt = '';
                img.src = d.photo.src;
                img.addEventListener('error', function () {
                    btn.classList.add('al-photo-none');
                    img.remove();
                    btn.insertBefore(el('span', 'al-photo-ini', initialsOf(d.title)), btn.firstChild);
                });
                btn.appendChild(img);
            } else {
                btn.appendChild(el('span', 'al-photo-ini', initialsOf(d.title)));
            }
            var cam = el('span', 'al-photo-cam', '↗'); // opens the view-only pop-up
            cam.setAttribute('aria-hidden', 'true');
            btn.appendChild(cam);
            btn.addEventListener('click', function () { openPhoto(btn); });
            avatarEl.appendChild(btn);
        }

        var photoBox = null;
        var photoOpener = null;

        function factOf(d, key) {
            var hit = (d.facts || []).filter(function (f) { return f && f[0] === key; })[0];
            if (hit) return hit[1];
            // Not a header chip (e.g. User Management): look in the card rows.
            var found = null;
            (d.sections || []).forEach(function (s) {
                (s && s.rows || []).forEach(function (r) { if (found === null && r && r[0] === key) found = r[1]; });
            });
            return found;
        }

        function buildPhoto() {
            photoBox = el('div', 'al-photo-dim');
            photoBox.hidden = true;
            var card = el('div', 'al-photo-card');
            card.setAttribute('role', 'dialog');
            card.setAttribute('aria-modal', 'true');
            card.setAttribute('aria-labelledby', 'alPhotoTitle');
            var head = el('div', 'al-photo-head');
            var h = el('h2', 'al-photo-title', 'Patient photo & ID');
            h.id = 'alPhotoTitle';
            var x = el('button', 'al-panel-close');
            x.type = 'button';
            x.setAttribute('data-p', 'close');
            x.setAttribute('aria-label', 'Close photo');
            x.textContent = '×';
            head.appendChild(h);
            head.appendChild(x);
            card.appendChild(head);
            card.appendChild(el('div', 'al-photo-body'));
            photoBox.appendChild(card);
            document.body.appendChild(photoBox);
            photoBox.addEventListener('click', function (e) {
                if (e.target === photoBox || e.target.closest('[data-p="close"]')) closePhoto();
            });
        }

        function rowsCard(title, rows) {
            var c = el('section', 'al-fcard');
            c.appendChild(el('h3', 'al-fcard-title', title));
            c.appendChild(rowsBlock(rows));
            return c;
        }

        // "ID scan" row of the Sign-up ID card: "Deleted Jan 4, 2027" or
        // "On file until Jan 4, 2027", read from the date in the server's
        // note (id_info.note); the note itself is not shown.
        function idScanText(idi) {
            var m = /(?:deleted|until) ([A-Z][a-z]{2} \d{1,2}, \d{4})/.exec(idi.note || '');
            if (idi.status === 'deleted') return m ? 'Deleted ' + m[1] : 'Deleted';
            if (idi.status === 'kept') return m ? 'On file until ' + m[1] : 'On file';
            return null;
        }

        // Patient photo & ID pop-up (cleaned up 2026-12-05): the photo on the
        // left; on the right the patient card and the Sign-up ID card. No
        // notes - the pop-up is as tall as its content. View only.
        function renderPhoto() {
            var d = current, ph = d.photo, idi = d.id_info || { status: 'none' };
            var b = photoBox.querySelector('.al-photo-body');
            b.textContent = '';
            var left = el('div', 'al-photo-left');
            var big = el('div', 'al-photo-big' + (ph.src ? '' : ' al-photo-big-none'));
            if (ph.src) {
                var img = el('img');
                img.alt = 'Photo of ' + (d.title || 'the patient');
                img.src = ph.src;
                big.appendChild(img);
            } else {
                big.appendChild(el('b', '', initialsOf(d.title)));
                big.appendChild(el('span', '', 'No photo on file yet.'));
            }
            left.appendChild(big);

            var right = el('div', 'al-photo-right');
            var age = factOf(d, 'Age'), sex = factOf(d, 'Sex');
            right.appendChild(rowsCard(d.title || 'Patient', [
                ['Patient', d.subtitle || null],
                ['Age · Sex', [age, sex].filter(function (v) { return !blank(v); }).join(' · ') || null]
            ]));
            var idCard = el('section', 'al-fcard');
            idCard.appendChild(el('h3', 'al-fcard-title', 'Sign-up ID'));
            if (idi.status === 'none') {
                idCard.appendChild(rowsBlock([['Sign-up ID', 'None on file']]));
            } else {
                idCard.appendChild(rowsBlock([['ID type', idi.type], ['ID number', idi.number], ['Verified', idi.verified], ['ID scan', idScanText(idi)]]));
                if (idi.images && idi.images.length) {
                    idCard.appendChild(imagesBlock({ title: 'Sign-up ID', images: idi.images, viewer: idi.viewer }));
                }
            }
            right.appendChild(idCard);

            b.appendChild(left);
            b.appendChild(right);
        }

        function openPhoto(opener) {
            if (!current || !current.photo) return;
            if (!photoBox) buildPhoto();
            photoOpener = opener;
            renderPhoto();
            photoBox.hidden = false;
            photoBox.querySelector('[data-p="close"]').focus();
        }

        function closePhoto() {
            if (!photoBox || photoBox.hidden) return;
            photoBox.hidden = true;
            photoBox.querySelector('.al-photo-body').textContent = '';
            var back = (photoOpener && document.contains(photoOpener)) ? photoOpener : avatarEl.querySelector('[data-al-photo]');
            if (back && back.focus) back.focus();
        }

        function renderDetail(d) {
            current = d;
            titleEl.textContent = d.title || defaultTitle;
            renderAvatar(d);
            subEl.textContent = '';
            if (d.subtitle) subEl.appendChild(el('span', '', d.subtitle));
            if (d.badge && d.badge.label) {
                subEl.appendChild(el('span', 'status-pill al-pill al-pill-' + (d.badge.tone || 'gray'), d.badge.label));
            }
            // Extra pills after the status, e.g. "Incomplete profile" (2026-12-08).
            (d.badges || []).forEach(function (b) {
                if (!b || !b.label) return;
                var pill = el('span', 'status-pill al-pill al-pill-' + (b.tone || 'gray'), b.label);
                if (b.title) pill.title = b.title;
                subEl.appendChild(pill);
            });

            factsEl.textContent = '';
            (d.facts || []).forEach(function (f) {
                if (!f || blank(f[1])) return;
                var chip = el('span', 'al-fact');
                chip.appendChild(el('span', 'al-fact-key', f[0]));
                chip.appendChild(el('b', '', f[1]));
                chip.title = f[0] + ': ' + f[1];
                factsEl.appendChild(chip);
            });
            factsEl.hidden = !factsEl.childNodes.length;

            linkSlot.textContent = '';
            if (d.link && d.link.href) {
                var a = el('a', 'btn btn-secondary al-panel-btn', d.link.label || 'Open');
                a.href = d.link.href;
                linkSlot.appendChild(a);
            }
            // Optional page actions (User Management, 2026-12-05): buttons
            // in the header that the PAGE handles - this file only sends an
            // "al:action" event on document with { action, id, data }.
            // Modules that send no `actions` are unchanged.
            (d.actions || []).forEach(function (act) {
                if (!act || !act.key) return;
                var tone = act.tone === 'primary' ? 'btn-primary' : 'btn-secondary';
                var b = el('button', 'btn ' + tone + ' al-panel-btn' + (act.tone === 'danger' ? ' al-panel-btn-danger' : ''), act.label || act.key);
                b.type = 'button';
                b.setAttribute('data-al-action', act.key);
                b.addEventListener('click', function () {
                    document.dispatchEvent(new CustomEvent('al:action', { detail: { action: act.key, id: d.id, data: d } }));
                });
                linkSlot.appendChild(b);
            });

            var cards = [], lists = [];
            (d.sections || []).forEach(function (s) {
                if (!s) return;
                if (isCard(s)) cards.push(cardNode(s));
                else if (s.table || s.text !== undefined || isTimeline(s)) lists.push(listFromSection(s));
            });
            (d.tabs || []).forEach(function (t) { lists.push(listFromTab(t)); });

            body.innerHTML = '';
            // Full height only with a tab bar, so switching tabs never resizes the panel.
            panel.classList.toggle('al-panel-has-lists', lists.length > 1);
            if (cards.length) {
                var grid = el('div', 'al-fcards');
                var units = cards.reduce(function (n, c) { return n + c.units; }, 0);
                // Up to 4 cards across; a wide card counts as 2 units, so the
                // grid can need 5 columns (e.g. wide + 3 normal cards).
                grid.style.setProperty('--al-cols', String(Math.max(1, Math.min(cards.length > 4 ? 4 : 5, units))));
                cards.forEach(function (c) { grid.appendChild(c.node); });
                body.appendChild(grid);
            }
            if (lists.length) body.appendChild(renderLists(lists));
            if (!cards.length && !lists.length) renderMessage('Nothing recorded for this record.');
            body.scrollTop = 0;
            panel.scrollTop = 0;
        }

        function resetHeader() {
            closePhoto();
            current = null;
            titleEl.textContent = defaultTitle;
            subEl.textContent = '';
            renderAvatar(null);
            factsEl.textContent = '';
            factsEl.hidden = true;
            linkSlot.textContent = '';
            panel.classList.remove('al-panel-has-lists');
        }

        function loadDetail(id) {
            var seq = ++requestSeq;
            resetHeader();
            renderMessage('Loading…', 'al-loading');
            openPanel();
            fetch('records-actions.php?action=detail&module=' + encodeURIComponent(moduleKey) + '&id=' + encodeURIComponent(id),
                  { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (r) {
                    return r.json().catch(function () { throw new Error('The server returned an unexpected response.'); });
                })
                .then(function (res) {
                    if (seq !== requestSeq) return; // a newer click won, or the panel closed
                    if (!res.success) throw new Error(res.error || 'Could not load the record.');
                    if (res.data && res.data.id === undefined) res.data.id = String(id);
                    renderDetail(res.data);
                })
                .catch(function (err) {
                    if (seq !== requestSeq) return;
                    renderMessage(err.message || 'Network error - please try again.', 'al-error');
                });
        }

        // ---- Full-size picture viewer (nested pop-up over the panel) ----
        // Front/Back toggle, zoom, Esc / backdrop / Close to leave. Built once
        // on first use and appended to <body>, above the panel.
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

        // Keep Tab inside the top-most dialog.
        function trapTab(e, root) {
            var f = root.querySelectorAll('a[href], button:not([disabled]), label[tabindex], [tabindex]:not([tabindex="-1"])');
            var vis = Array.prototype.filter.call(f, function (n) { return n.offsetParent !== null || n === document.activeElement; });
            if (!vis.length) return;
            var first = vis[0], last = vis[vis.length - 1];
            if (e.shiftKey && (document.activeElement === first || !root.contains(document.activeElement))) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && (document.activeElement === last || !root.contains(document.activeElement))) { e.preventDefault(); first.focus(); }
        }

        document.addEventListener('click', function (e) {
            var trigger = e.target.closest('[data-al-detail]');
            if (trigger && !e.target.closest('a') && !backdrop.contains(trigger)) {
                e.preventDefault();
                loadDetail(trigger.getAttribute('data-al-detail'));
            }
        });
        document.addEventListener('keydown', function (e) {
            // The viewer sits on top of the panel: Esc closes it first.
            if (viewer && !viewer.hidden) {
                if (e.key === 'Escape') { closeViewer(); }
                else if (e.key === '+' || e.key === '=') { setZoom(viewerState.z + 0.25); }
                else if (e.key === '-') { setZoom(viewerState.z - 0.25); }
                else if (e.key === '0') { setZoom(1); }
                else if (e.key === 'Tab') { trapTab(e, viewer); }
                return;
            }
            // The photo pop-up sits on the panel, under the viewer.
            if (photoBox && !photoBox.hidden) {
                if (e.key === 'Escape') { closePhoto(); }
                else if (e.key === 'Tab') { trapTab(e, photoBox); }
                return;
            }
            if (!backdrop.hidden && backdrop.classList.contains('active')) {
                if (e.key === 'Escape') { closePanel(); return; }
                if (e.key === 'Tab') { trapTab(e, panel); return; }
            }
            if ((e.key === 'Enter' || e.key === ' ') && e.target.matches && e.target.matches('tr[data-al-detail]')) {
                e.preventDefault();
                loadDetail(e.target.getAttribute('data-al-detail'));
            }
        });
        backdrop.addEventListener('click', function (e) {
            if (e.target === backdrop || e.target.closest('[data-al-close]')) { closePanel(); return; }
            if (e.target.closest('[data-al-print]')) window.print();
        });
    }
    initPanel();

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
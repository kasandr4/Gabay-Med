<?php
// includes/notification_panel.php
//
// The notification bell panel (2026-10-18 redesign), shared by all six
// portals (admin, doctor, pharmacist, laboratory, staff, patient). Each
// portal's includes/sidebar.php calls render_notification_panel() once,
// after the sidebar. The bell buttons keep calling toggleNotifications().
//
// What it shows:
//   * header: "Notifications", how many are unread, Mark all as read, close;
//   * All / Unread tabs;
//   * the list grouped by Today / Yesterday / This week / Earlier - each
//     row has an icon for its kind (Laboratory, Appointment, Inventory
//     count...), coloured by importance (info / success / warning /
//     critical), the message, "Laboratory · 2h ago", and a dot while unread;
//   * "Show older" loads 15 more at a time;
//   * footer: "View all notifications (total)" -> notifications.php in the
//     same portal folder, the full page (2026-12-17,
//     includes/notifications_page.php);
//   * on desktop it opens under the bell that was clicked; on phones it is
//     a sheet that slides up from the bottom.
// Data comes from the portal's includes/notifications_api.php, which calls
// notifications_api_respond() in includes/notifications.php.
//
// Clicking a row marks it read, then opens its page (if it has one).
//
// 2026-12-17 (notifications page): the kind icons come from ONE map in
// includes/notifications.php (NOTIFICATION_ICONS, printed for JS as
// window.GM_NOTIF_ICONS), shared with the notifications page. Marking read
// is a POST with the session's CSRF token (data-csrf on the panel).

require_once __DIR__ . '/notifications.php';

function render_notification_panel(): void
{
    $css = '../assets/css/notifications.css?v=' . @filemtime(__DIR__ . '/../assets/css/notifications.css');
?>
    <link rel="stylesheet" href="<?php echo $css; ?>">
    <?php echo notification_icons_script(); ?>
    <div class="gmn-overlay" id="gmnOverlay" hidden></div>
    <section class="gmn-panel" id="gmnPanel" role="dialog" aria-modal="false" aria-labelledby="gmnTitle" data-csrf="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>" hidden>
        <div class="gmn-grab" aria-hidden="true"></div>
        <header class="gmn-head">
            <div>
                <h2 class="gmn-title" id="gmnTitle">Notifications</h2>
                <p class="gmn-sub" id="gmnSub">&nbsp;</p>
            </div>
            <div class="gmn-head-actions">
                <button type="button" class="gmn-markall" id="gmnMarkAll" disabled>Mark all as read</button>
                <button type="button" class="gmn-close" id="gmnClose" aria-label="Close notifications">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                        <line x1="18" y1="6" x2="6" y2="18"></line>
                        <line x1="6" y1="6" x2="18" y2="18"></line>
                    </svg>
                </button>
            </div>
        </header>
        <div class="gmn-tabs" role="tablist">
            <button type="button" class="gmn-tab is-active" role="tab" aria-selected="true" data-filter="all">All</button>
            <button type="button" class="gmn-tab" role="tab" aria-selected="false" data-filter="unread">Unread <span class="gmn-tab-count" id="gmnTabCount" hidden></span></button>
        </div>
        <div class="gmn-list" id="gmnList" aria-live="polite"></div>
        <div class="gmn-foot">
            <a class="gmn-all" id="gmnAll" href="notifications.php">View all notifications <span class="gmn-all-n num" id="gmnAllN"></span></a>
        </div>
    </section>
    <script>
        (function() {
            var API = 'includes/notifications_api.php';
            var panel = document.getElementById('gmnPanel');
            var overlay = document.getElementById('gmnOverlay');
            var list = document.getElementById('gmnList');
            var sub = document.getElementById('gmnSub');
            var markAll = document.getElementById('gmnMarkAll');
            var tabCount = document.getElementById('gmnTabCount');
            var allN = document.getElementById('gmnAllN');
            var filter = 'all',
                offset = 0,
                lastBell = null,
                lastGroup = null;

            // Pages that build their own tables call escapeHtml() - keep it global.
            if (typeof window.escapeHtml !== 'function') {
                window.escapeHtml = function(str) {
                    var d = document.createElement('div');
                    d.textContent = str == null ? '' : String(str);
                    return d.innerHTML;
                };
            }
            var esc = window.escapeHtml;

            var ICONS = window.GM_NOTIF_ICONS || {};

            // Marking read is a POST with the CSRF token (2026-12-17).
            function post(params) {
                var body = new URLSearchParams(params);
                body.append('csrf_token', panel.dataset.csrf || '');
                return fetch(API, {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: body
                }).then(function(r) {
                    return r.json();
                });
            }

            function icon(cat) {
                return '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + (ICONS[cat] || ICONS.general || '') + '</svg>';
            }

            function isPhone() {
                return window.matchMedia('(max-width: 600px)').matches;
            }

            // Desktop: open just under the bell that was clicked, kept on screen.
            function place() {
                if (isPhone() || !lastBell) {
                    panel.style.top = panel.style.left = '';
                    return;
                }
                var r = lastBell.getBoundingClientRect();
                var w = panel.offsetWidth || 400;
                var left = Math.min(Math.max(12, r.left - 12), window.innerWidth - w - 12);
                panel.style.left = left + 'px';
                panel.style.top = Math.min(r.bottom + 10, window.innerHeight - 200) + 'px';
            }

            function setCount(n) {
                n = Number(n) || 0;
                sub.textContent = n === 0 ? "You're all caught up" : (n === 1 ? '1 unread' : n + ' unread');
                markAll.disabled = n === 0;
                tabCount.hidden = n === 0;
                tabCount.textContent = n > 99 ? '99+' : n;
                document.querySelectorAll('.bell-badge').forEach(function(b) {
                    b.remove();
                });
                if (n > 0) {
                    document.querySelectorAll('.bell-btn').forEach(function(btn) {
                        var badge = document.createElement('span');
                        badge.className = 'bell-badge';
                        badge.textContent = n > 9 ? '9+' : n;
                        btn.appendChild(badge);
                    });
                }
            }

            function emptyState() {
                var unread = filter === 'unread';
                return '<div class="gmn-empty">' +
                    '<span class="gmn-empty-icon">' + icon('general') + '</span>' +
                    '<strong>' + (unread ? 'No unread notifications' : 'No notifications yet') + '</strong>' +
                    '<span>' + (unread ? "You're all caught up." : "Updates about your work will show up here.") + '</span></div>';
            }

            function row(n) {
                var html = '';
                if (n.group !== lastGroup) {
                    lastGroup = n.group;
                    html += '<div class="gmn-group">' + esc(n.group) + '</div>';
                }
                var tone = ['info', 'success', 'warning', 'critical'].indexOf(n.type) >= 0 ? n.type : 'info';
                html += '<button type="button" class="gmn-item' + (n.is_read ? '' : ' is-unread') + '" data-id="' + n.notification_id + '" data-link="' + esc(n.link || '') + '">' +
                    '<span class="gmn-icon gmn-tone-' + tone + '">' + icon(n.category) + '</span>' +
                    '<span class="gmn-body">' +
                    '<span class="gmn-msg">' + esc(n.message) + '</span>' +
                    '<span class="gmn-meta"><span class="gmn-cat">' + esc(n.category_label) + '</span><span aria-hidden="true">·</span>' +
                    '<time title="' + esc(n.full_time) + '">' + esc(n.time_ago) + '</time>' +
                    (n.link ? '<span class="gmn-open">Open <span aria-hidden="true">→</span></span>' : '') + '</span>' +
                    '</span>' +
                    (n.is_read ? '' : '<span class="gmn-dot" aria-label="Unread"></span>') +
                    '</button>';
                return html;
            }

            // 2026-12-18: the first page of each tab is kept after it loads
            // (and fetched once in the background after the page has loaded),
            // so opening the bell shows the list at once; a fresh copy then
            // replaces it quietly. On a slow server the panel no longer sits
            // on the loading dots.
            var cache = {};

            function getList(f, off) {
                return fetch(API + '?action=list&filter=' + f + '&offset=' + off, {
                    credentials: 'same-origin'
                }).then(function(r) {
                    return r.json();
                });
            }

            function show(d, more, btn) {
                if (!more) {
                    offset = 0;
                    lastGroup = null;
                    list.innerHTML = '';
                }
                if (btn) btn.remove();
                var items = d.notifications || [];
                if (!items.length && !more) {
                    list.innerHTML = emptyState();
                }
                list.insertAdjacentHTML('beforeend', items.map(row).join(''));
                offset += items.length;
                if (d.has_more) list.insertAdjacentHTML('beforeend', '<button type="button" class="gmn-more">Show older</button>');
                setCount(d.unread_count);
                if (d.total_all != null) allN.textContent = '(' + d.total_all + ')';
            }

            function load(more) {
                var f = filter;
                if (!more) {
                    if (cache[f]) {
                        show(cache[f], false, null);   // instant; refreshed below
                    } else {
                        offset = 0;
                        lastGroup = null;
                        list.innerHTML = '<div class="gmn-loading"><span></span><span></span><span></span></div>';
                    }
                }
                var btn = more ? list.querySelector('.gmn-more') : null;
                if (btn) {
                    btn.disabled = true;
                    btn.textContent = 'Loading...';
                }
                getList(f, more ? offset : 0)
                    .then(function(d) {
                        if (!more) cache[f] = d;
                        if (f !== filter) return; // the tab changed meanwhile
                        show(d, more, btn);
                    })
                    .catch(function() {
                        if (!more && cache[f]) return; // keep what is shown
                        list.innerHTML = '<div class="gmn-empty"><strong>Could not load notifications</strong><span>Check your connection and try again.</span></div>';
                    });
            }

            // Fetch the first page once the page itself has finished loading.
            window.addEventListener('load', function() {
                setTimeout(function() {
                    ['all', 'unread'].forEach(function(f) {
                        if (!cache[f]) getList(f, 0).then(function(d) {
                            if (!cache[f]) cache[f] = d;
                        }).catch(function() {});
                    });
                }, 800);
            });

            function open() {
                panel.hidden = false;
                overlay.hidden = false;
                place();
                requestAnimationFrame(function() {
                    panel.classList.add('is-open');
                    overlay.classList.add('is-open');
                });
                document.body.classList.toggle('gmn-lock', isPhone());
                load(false);
            }

            function close() {
                panel.classList.remove('is-open');
                overlay.classList.remove('is-open');
                document.body.classList.remove('gmn-lock');
                setTimeout(function() {
                    if (!panel.classList.contains('is-open')) {
                        panel.hidden = true;
                        overlay.hidden = true;
                    }
                }, 180);
                if (lastBell) lastBell.focus({
                    preventScroll: true
                });
            }

            // Kept global: every portal's bell buttons call toggleNotifications().
            window.toggleNotifications = function() {
                panel.hidden || !panel.classList.contains('is-open') ? open() : close();
            };
            window.updateBellBadge = function() {
                fetch(API + '?action=count', {
                    credentials: 'same-origin'
                }).then(function(r) {
                    return r.json();
                }).then(function(d) {
                    setCount(d.count);
                }).catch(function() {});
            };

            // Remember which bell opened the panel (the phone bar and the sidebar each have one).
            document.addEventListener('click', function(e) {
                var b = e.target.closest && e.target.closest('.bell-btn');
                if (b) lastBell = b;
            }, true);

            overlay.addEventListener('click', close);
            document.getElementById('gmnClose').addEventListener('click', close);
            document.addEventListener('keydown', function(e) {
                if (e.key === 'Escape' && panel.classList.contains('is-open')) close();
            });
            window.addEventListener('resize', function() {
                if (panel.classList.contains('is-open')) place();
            });

            panel.querySelectorAll('.gmn-tab').forEach(function(t) {
                t.addEventListener('click', function() {
                    filter = t.dataset.filter;
                    panel.querySelectorAll('.gmn-tab').forEach(function(x) {
                        x.classList.toggle('is-active', x === t);
                        x.setAttribute('aria-selected', x === t ? 'true' : 'false');
                    });
                    load(false);
                });
            });

            markAll.addEventListener('click', function() {
                markAll.disabled = true;
                post({
                    action: 'mark_all_read'
                }).catch(function() {}).then(function() {
                    load(false);
                });
            });

            list.addEventListener('click', function(e) {
                if (e.target.closest('.gmn-more')) {
                    load(true);
                    return;
                }
                var item = e.target.closest('.gmn-item');
                if (!item) return;
                var link = item.dataset.link;
                post({
                        action: 'mark_read',
                        id: item.dataset.id
                    })
                    .catch(function() {
                        return {};
                    })
                    .then(function(d) {
                        // Only follow links inside GabayMed (no "javascript:" or other sites).
                        if (link && !/^\s*(javascript|data):/i.test(link) && !/^\s*(https?:)?\/\//i.test(link)) {
                            window.location.href = link;
                            return;
                        }
                        item.classList.remove('is-unread');
                        var dot = item.querySelector('.gmn-dot');
                        if (dot) dot.remove();
                        if (d && d.unread_count != null) setCount(d.unread_count);
                        if (filter === 'unread') {
                            item.remove();
                            if (!list.querySelector('.gmn-item')) list.innerHTML = emptyState();
                        }
                    });
            });

            // Keep the bell badge fresh without reloading the page.
            setInterval(window.updateBellBadge, 30000);
        })();
    </script>
<?php
}

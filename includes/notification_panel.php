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
//   * on desktop it opens under the bell that was clicked; on phones it is
//     a sheet that slides up from the bottom.
// Data comes from the portal's includes/notifications_api.php, which calls
// notifications_api_respond() in includes/notifications.php.
//
// Clicking a row marks it read, then opens its page (if it has one).

function render_notification_panel(): void
{
    $css = '../assets/css/notifications.css?v=' . @filemtime(__DIR__ . '/../assets/css/notifications.css');
?>
    <link rel="stylesheet" href="<?php echo $css; ?>">
    <div class="gmn-overlay" id="gmnOverlay" hidden></div>
    <section class="gmn-panel" id="gmnPanel" role="dialog" aria-modal="false" aria-labelledby="gmnTitle" hidden>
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

            var ICONS = {
                lab: '<path d="M9 3h6"/><path d="M10 3v6L4.5 18.5A2 2 0 0 0 6.2 21h11.6a2 2 0 0 0 1.7-2.5L14 9V3"/><path d="M7 15h10"/>',
                appointment: '<rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>',
                prescription: '<path d="M10.5 20.5 3.5 13.5a4.95 4.95 0 1 1 7-7l7 7a4.95 4.95 0 1 1-7 7z"/><line x1="8.5" y1="8.5" x2="15.5" y2="15.5"/>',
                count: '<rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="m9 14 2 2 4-4"/>',
                purchase: '<circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.7 13.4a2 2 0 0 0 2 1.6h9.7a2 2 0 0 0 2-1.6L23 6H6"/>',
                delivery: '<rect x="1" y="3" width="15" height="13"/><polygon points="16 8 20 8 23 11 23 16 16 16 16 8"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/>',
                stock: '<path d="M21 8a2 2 0 0 0-1-1.7l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.7l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.3 7 12 12 20.7 7"/><line x1="12" y1="22" x2="12" y2="12"/>',
                confinement: '<path d="M2 4v16"/><path d="M2 8h18a2 2 0 0 1 2 2v10"/><path d="M2 17h20"/><path d="M6 8v9"/>',
                surgery: '<path d="M12 2v20"/><path d="M2 12h20"/>',
                schedule: '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
                account: '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
                general: '<path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/>'
            };

            function icon(cat) {
                return '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + (ICONS[cat] || ICONS.general) + '</svg>';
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

            function load(more) {
                if (!more) {
                    offset = 0;
                    lastGroup = null;
                    list.innerHTML = '<div class="gmn-loading"><span></span><span></span><span></span></div>';
                }
                var btn = list.querySelector('.gmn-more');
                if (btn) {
                    btn.disabled = true;
                    btn.textContent = 'Loading...';
                }
                fetch(API + '?action=list&filter=' + filter + '&offset=' + offset, {
                        credentials: 'same-origin'
                    })
                    .then(function(r) {
                        return r.json();
                    })
                    .then(function(d) {
                        if (!more) list.innerHTML = '';
                        if (btn) btn.remove();
                        var items = d.notifications || [];
                        if (!items.length && !more) {
                            list.innerHTML = emptyState();
                        }
                        list.insertAdjacentHTML('beforeend', items.map(row).join(''));
                        offset += items.length;
                        if (d.has_more) list.insertAdjacentHTML('beforeend', '<button type="button" class="gmn-more">Show older</button>');
                        setCount(d.unread_count);
                    })
                    .catch(function() {
                        list.innerHTML = '<div class="gmn-empty"><strong>Could not load notifications</strong><span>Check your connection and try again.</span></div>';
                    });
            }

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
                fetch(API + '?action=mark_all_read', {
                    credentials: 'same-origin'
                }).then(function() {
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
                fetch(API + '?action=mark_read&id=' + encodeURIComponent(item.dataset.id), {
                        credentials: 'same-origin'
                    })
                    .then(function(r) {
                        return r.json();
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
                        setCount(d.unread_count);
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

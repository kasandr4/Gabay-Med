<?php
// pharmacist/includes/notifications_api.php
// Small JSON API backing the notification bell panel. Called via
// fetch() from sidebar.php's JavaScript. Pharmacist-only, session-scoped
// — every query is filtered by the logged-in pharmacist's own ID.
// Mirrors admin/includes/notifications_api.php and
// doctor/includes/notifications_api.php exactly, just re-scoped.
//
// Added 2026-07-27 — this portal's bell was pure UI-only (static sample
// data) until now, same gap admin's had before its own fix.

require_once '../../includes/auth_guard.php';
require_role('pharmacist');
require_once '../../config/db.php';
require_once '../../includes/notifications.php';

// 2026-10-18 (notification panel redesign): the actions now live in ONE
// place, notifications_api_respond() in includes/notifications.php, so all
// six portals behave the same - list (with All / Unread and "Load older"),
// count, mark_read, mark_all_read. Only the role check above is per portal.
notifications_api_respond($conn, (int) $_SESSION['user_id']);

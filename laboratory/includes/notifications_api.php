<?php
// laboratory/includes/notifications_api.php
// JSON API behind the Laboratory portal's notification bell. Same as
// staff/includes/notifications_api.php (which lab techs used while they
// were role='staff'), re-scoped to role='laboratory'. Every query is
// filtered by the signed-in user's own ID.

require_once '../../includes/auth_guard.php';
require_role('laboratory');
require_once '../../config/db.php';
require_once '../../includes/notifications.php';

// 2026-10-18 (notification panel redesign): the actions now live in ONE
// place, notifications_api_respond() in includes/notifications.php, so all
// six portals behave the same - list (with All / Unread and "Load older"),
// count, mark_read, mark_all_read. Only the role check above is per portal.
notifications_api_respond($conn, (int) $_SESSION['user_id']);

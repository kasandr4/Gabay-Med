<?php
// includes/notifications.php
// Shared helper for creating and reading notifications.
// Include this from any page/script that needs to fire a notification,
// or that needs to display the bell icon / notification list.

require_once __DIR__ . '/lab_sections.php';
require_once __DIR__ . '/csrf.php'; // csrf_token() for the bell and the notifications page

/**
 * Creates a notification for a given user.
 *
 * @param mysqli $conn Active database connection
 * @param int $recipient_id The user_id to notify
 * @param string $message The notification text
 * @param string|null $link Relative path to navigate to when clicked (e.g. 'dashboard.php')
 * @param string $type One of 'info' (default), 'success', 'warning', 'critical' —
 *                      drives which icon the bell UI shows. See
 *                      006_add_notification_type.sql for what each means.
 */
function create_notification($conn, $recipient_id, $message, $link = null, $type = 'info')
{
    // Family members (2026-10-12, 055_family_members.sql): a child has no
    // login, so anything about a child goes to their parent instead,
    // starting with the child's name ("[Juan] Your appointment ..."). One
    // place for every notification type - bookings, reminders,
    // reschedules, prescriptions, lab results.
    $stmt = $conn->prepare("SELECT u.first_name, u.guardian_id FROM users u WHERE u.user_id = ? AND u.guardian_id IS NOT NULL AND u.password IS NULL");
    $rid = (int) $recipient_id;
    $stmt->bind_param("i", $rid);
    $stmt->execute();
    $child = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($child) {
        $recipient_id = (int) $child['guardian_id'];
        $message = '[' . $child['first_name'] . '] ' . $message;
        if (mb_strlen($message) > 255) {
            $message = mb_substr($message, 0, 252) . '...';
        }
    }

    $stmt = $conn->prepare("INSERT INTO notifications (recipient_id, message, link, type) VALUES (?, ?, ?, ?)");
    $stmt->bind_param("isss", $recipient_id, $message, $link, $type);
    $stmt->execute();
    $stmt->close();
}

/**
 * Returns the unread notification count for a user. Used to drive the
 * sidebar bell badge.
 */
function get_unread_notification_count($conn, $user_id)
{
    $stmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM notifications WHERE recipient_id = ? AND is_read = 0");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $count = $stmt->get_result()->fetch_assoc()['cnt'];
    $stmt->close();
    return (int)$count;
}

/**
 * All current admin user_ids — every "notify the whole admin team"
 * trigger (critical stock, batch shortfall, new purchase request) shares
 * this instead of each querying it separately.
 */
function all_admin_ids($conn): array
{
    $ids = [];
    $result = $conn->query("SELECT user_id FROM users WHERE role = 'admin'");
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $ids[] = (int) $row['user_id'];
        }
    }
    return $ids;
}

/**
 * All active laboratory accounts with the section each one works in -
 * the recipients for "a doctor just ordered lab tests". section_id is
 * null for an unassigned tech, and also when their assigned section has
 * been deactivated: same rule as get_lab_user_section() in
 * includes/lab_sections.php, so a tech is notified about exactly the
 * tests their queue will show.
 *
 * CHANGED 2026-09-23: Laboratory is its own role now (migrations/035 +
 * 036) instead of role 'staff' + staff_type 'laboratory', and orders
 * carry a section (Phase 4), so this returns sections too.
 *
 * @return array<int, ?int> user_id => section_id|null
 */
function all_lab_staff_sections($conn): array
{
    $techs = [];
    $result = $conn->query(
        "SELECT u.user_id, ls.section_id
         FROM users u
         LEFT JOIN lab_sections ls ON ls.section_id = u.lab_section_id AND ls.is_active = 1
         WHERE u.role = 'laboratory' AND u.is_active = 1"
    );
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $techs[(int) $row['user_id']] = $row['section_id'] !== null ? (int) $row['section_id'] : null;
        }
    }
    return $techs;
}

/**
 * Notifies the patient and the lab techs who will handle these tests.
 * One notification per recipient per submission (not per test) so a
 * multi-test order doesn't spam anyone. $doctorId is only used to
 * resolve the "Dr. Name" shown in the message.
 *
 * SECTION-TARGETED (2026-09-23, lab rework Phase 4): pass $sectionIds
 * (parallel to $testNames; null entries = no section) and each tech is
 * told only about the tests their queue will show them - their own
 * section's plus any unassigned ones; an unassigned tech hears about
 * all. A tech with nothing in the order isn't notified at all. Called
 * without $sectionIds, every tech hears about every test (the old
 * behaviour).
 *
 * @param string[]        $testNames
 * @param (int|null)[]|null $sectionIds
 */
function notify_lab_order_created($conn, int $patientId, int $doctorId, array $testNames, ?string $requestNo = null, ?array $sectionIds = null): void
{
    if (empty($testNames)) {
        return;
    }
    $testNames = array_values($testNames);
    $sectionIds = $sectionIds !== null ? array_values($sectionIds) : null;

    $stmt = $conn->prepare("SELECT role, first_name, last_name FROM users WHERE user_id IN (?, ?)");
    $stmt->bind_param("ii", $patientId, $doctorId);
    $stmt->execute();
    $names = [];
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $names[$row['role']] = trim($row['first_name'] . ' ' . $row['last_name']);
    }
    $stmt->close();

    $summarize = static fn(array $tests): string => count($tests) === 1 ? $tests[0] : count($tests) . ' tests';
    $doctorLabel = isset($names['doctor']) ? 'Dr. ' . $names['doctor'] : 'Your doctor';
    $patientLabel = $names['patient'] ?? 'a patient';
    $requestLabel = $requestNo !== null ? " ({$requestNo})" : '';

    create_notification(
        $conn,
        $patientId,
        "{$doctorLabel} ordered {$summarize($testNames)} for you{$requestLabel}. You can track the status under Laboratory.",
        'lab-orders.php'
    );

    foreach (all_lab_staff_sections($conn) as $labStaffId => $techSectionId) {
        $visible = [];
        foreach ($testNames as $i => $testName) {
            $testSectionId = $sectionIds !== null && $sectionIds[$i] !== null ? (int) $sectionIds[$i] : null;
            // Same rule the queue and queue-actions.php use.
            if ($sectionIds === null || lab_section_can_handle($techSectionId, $testSectionId)) {
                $visible[] = $testName;
            }
        }
        if (empty($visible)) {
            continue;
        }
        create_notification(
            $conn,
            $labStaffId,
            "New lab request{$requestLabel}: {$summarize($visible)} for {$patientLabel} from {$doctorLabel}.",
            // Relative to the portal the bell lives in: laboratory/queue.php.
            'queue.php'
        );
    }
}

/**
 * All current pharmacist user_ids — mirrors all_admin_ids() above.
 * Used by staff/dispense-actions.php's void-line actions (2026-09-07) to
 * let the pharmacist team know when a line was voided specifically
 * because a medicine isn't in the catalog, since that may be a real
 * catalog gap worth adding rather than legacy data.
 */
function all_pharmacist_ids($conn): array
{
    $ids = [];
    $result = $conn->query("SELECT user_id FROM users WHERE role = 'pharmacist'");
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $ids[] = (int) $row['user_id'];
        }
    }
    return $ids;
}

/**
 * Every active inventory-staff account (2026-10-15): they raise the
 * purchase requests, so they get the "Critical stock" bell notice too -
 * the critical-stock pop-up itself only shows once per sign-in
 * (includes/critical_stock.php).
 */
function all_inventory_staff_ids($conn): array
{
    $ids = [];
    $result = $conn->query("SELECT user_id FROM users WHERE role = 'staff' AND staff_type = 'inventory' AND is_active = 1");
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $ids[] = (int) $row['user_id'];
        }
    }
    return $ids;
}

// ---------------------------------------------------------------------------
// Bell panel (2026-10-18 redesign, includes/notification_panel.php).
// Shared by every portal's includes/notifications_api.php so all six
// portals list, count and mark notifications the same way.
// ---------------------------------------------------------------------------

/**
 * Which kind of notification this is - picks the icon and the small label
 * under the message ("Laboratory · 2h ago"). Worked out from the message and
 * the link, since notifications only store free text.
 * Returns [key, label].
 */
function notification_category(string $message, ?string $link): array
{
    // Department names in brackets ("Dr. Reyes (Internal Medicine)",
    // "(Surgery)") would be mistaken for a kind, so they're ignored.
    // Brackets with numbers, like "(LR-0001)", are kept.
    $m = strtolower(preg_replace('/\([^()\d]*\)/', '', $message));
    $page = strtolower(basename(strtok((string) $link, '?') ?: ''));

    // 1. By the message - first match wins, so the order matters.
    $byMessage = [
        ['schedule',     '/marked .* unavailable|conflict/'],
        ['surgery',      '/\bsurgery\b/'],
        ['lab',          '/\blab\b|laboratory|\blr-\d|result|specimen/'],
        ['count',        '/\bic-\d|inventory count/'],
        ['delivery',     '/\biar-\d|deliver|donation|inspect/'],
        ['purchase',     '/\bpr-\d|purchase request|restock|\bpo-\d/'],
        ['prescription', '/prescri|pick up|pharmacy|dispens/'],
        ['stock',        '/expir|out of stock|low stock|\bstock\b|reorder|critical/'],
        ['appointment',  '/appointment|visit|queue|check-in|checked in|resched|cancel|no-show|missed|follow-up|consultation|admitted for (your|the)|\bslot\b/'],
        ['confinement',  '/confine|inpatient|discharg|\broom\b|progress note/'],
        ['account',      '/account|verif|registration|signed up|password|priority|classification|valid id/'],
        ['schedule',     '/schedule|unavailable|not available/'],
    ];
    foreach ($byMessage as [$key, $re]) {
        if (preg_match($re, $m)) {
            return [$key, NOTIFICATION_CATEGORY_LABELS[$key]];
        }
    }
    // 2. Otherwise by the page it links to.
    $byPage = [
        ['surgery', '/surgery/'],
        ['lab', '/^lab|result|verify|released/'],
        ['count', '/inventory-count/'],
        ['delivery', '/inspect|receipts|donation/'],
        ['purchase', '/purchase|restock/'],
        ['prescription', '/prescription/'],
        ['stock', '/expired|inventory|catalog|stock/'],
        ['confinement', '/confinement/'],
        ['schedule', '/schedule/'],
        ['appointment', '/appointment|queue|cancellation|follow-up/'],
        ['account', '/verification|user|profile|registration/'],
    ];
    foreach ($byPage as [$key, $re]) {
        if ($page !== '' && preg_match($re, $page)) {
            return [$key, NOTIFICATION_CATEGORY_LABELS[$key]];
        }
    }
    return ['general', NOTIFICATION_CATEGORY_LABELS['general']];
}

const NOTIFICATION_CATEGORY_LABELS = [
    'surgery' => 'Surgery',
    'lab' => 'Laboratory',
    'count' => 'Inventory count',
    'delivery' => 'Deliveries',
    'purchase' => 'Purchase request',
    'prescription' => 'Prescription',
    'stock' => 'Stock',
    'confinement' => 'Confinement',
    'schedule' => 'Schedule',
    'appointment' => 'Appointment',
    'account' => 'Account',
    'general' => 'General',
];

/** "just now" / "5m ago" / "3h ago" / "2d ago" / "Oct 4". */
function notification_time_ago(string $datetime): string
{
    $diff = time() - strtotime($datetime);
    if ($diff < 60) return 'just now';
    if ($diff < 3600) return floor($diff / 60) . 'm ago';
    if ($diff < 86400) return floor($diff / 3600) . 'h ago';
    if ($diff < 604800) return floor($diff / 86400) . 'd ago';
    return date('M j', strtotime($datetime));
}

/**
 * Section heading for a notification's day.
 *   Bell:                Today / Yesterday / This week / Earlier
 *   Page ($detailed):    Today / Yesterday / This week / Earlier this month /
 *                        "November 2026" (2026-12-17, notifications page).
 * "Earlier this month" is the calendar month, so a notice from Nov 20 reads
 * "November 2026" on Dec 3, not "this month".
 */
function notification_group(string $datetime, bool $detailed = false): string
{
    $ts = strtotime($datetime);
    $day = date('Y-m-d', $ts);
    if ($day === date('Y-m-d')) return 'Today';
    if ($day === date('Y-m-d', strtotime('-1 day'))) return 'Yesterday';
    if (strtotime($day) >= strtotime('-6 days', strtotime(date('Y-m-d')))) return 'This week';
    if (!$detailed) return 'Earlier';
    if (date('Y-m', $ts) === date('Y-m')) return 'Earlier this month';
    return date('F Y', $ts);
}

// ---------------------------------------------------------------------------
// Kind icons (2026-12-17): ONE copy for the bell panel and the notifications
// page. PHP draws them with notification_icon_svg(); the bell and page
// scripts read the same map from window.GM_NOTIF_ICONS, printed once by
// notification_icons_script(). Keys = NOTIFICATION_CATEGORY_LABELS.
// ---------------------------------------------------------------------------
const NOTIFICATION_ICONS = [
    'lab' => '<path d="M9 3h6"/><path d="M10 3v6L4.5 18.5A2 2 0 0 0 6.2 21h11.6a2 2 0 0 0 1.7-2.5L14 9V3"/><path d="M7 15h10"/>',
    'appointment' => '<rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>',
    'prescription' => '<path d="M10.5 20.5 3.5 13.5a4.95 4.95 0 1 1 7-7l7 7a4.95 4.95 0 1 1-7 7z"/><line x1="8.5" y1="8.5" x2="15.5" y2="15.5"/>',
    'count' => '<rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="m9 14 2 2 4-4"/>',
    'purchase' => '<circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.7 13.4a2 2 0 0 0 2 1.6h9.7a2 2 0 0 0 2-1.6L23 6H6"/>',
    'delivery' => '<rect x="1" y="3" width="15" height="13"/><polygon points="16 8 20 8 23 11 23 16 16 16 16 8"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/>',
    'stock' => '<path d="M21 8a2 2 0 0 0-1-1.7l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.7l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/><polyline points="3.3 7 12 12 20.7 7"/><line x1="12" y1="22" x2="12" y2="12"/>',
    'confinement' => '<path d="M2 4v16"/><path d="M2 8h18a2 2 0 0 1 2 2v10"/><path d="M2 17h20"/><path d="M6 8v9"/>',
    'surgery' => '<path d="M12 2v20"/><path d="M2 12h20"/>',
    'schedule' => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
    'account' => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
    'general' => '<path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/>',
];

/** The stroke icon for a kind (unknown kinds get the bell). */
function notification_icon_svg(string $kind, int $size = 18): string
{
    $paths = NOTIFICATION_ICONS[$kind] ?? NOTIFICATION_ICONS['general'];
    return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths . '</svg>';
}

/** <script> that hands the icon map to JS as window.GM_NOTIF_ICONS (printed once per page). */
function notification_icons_script(): string
{
    static $printed = false;
    if ($printed) {
        return '';
    }
    $printed = true;
    return '<script>window.GM_NOTIF_ICONS = ' . json_encode(NOTIFICATION_ICONS, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>';
}

/** True for a link that stays inside GabayMed (no "javascript:", no other site). Same rule as the bell's JS. */
function notification_link_is_safe(?string $link): bool
{
    $link = trim((string) $link);
    return $link !== ''
        && !preg_match('/^(javascript|data|vbscript):/i', $link)
        && !preg_match('#^([a-z][a-z0-9+.-]*:)?//#i', $link);
}

/** Page name for the "Open ..." link: "lab-results.php?id=4" -> "Lab results". */
function notification_link_label(?string $link): string
{
    $page = basename((string) strtok((string) $link, '?#'));
    $page = preg_replace('/\.php$/i', '', $page);
    $words = trim(str_replace(['-', '_'], ' ', (string) $page));
    return $words === '' ? 'page' : ucfirst($words);
}

// ---------------------------------------------------------------------------
// Listing with filters (2026-12-17, notifications page).
// ---------------------------------------------------------------------------

/** Newest rows read when the page counts kinds (far above any real inbox; today's largest is ~55). */
const NOTIFICATIONS_SCAN_CAP = 5000;

/**
 * Validated list filters from a request array ($_GET, or the page's URL).
 *   show   = all | unread         ("filter" is the bell's old name for it)
 *   kind   = a NOTIFICATION_CATEGORY_LABELS key, else ''
 *   q      = search text, trimmed, max 100 characters
 *   days   = 1 (today, from midnight) | 7 | 30, else 0 (any time)
 *   limit  = 20 (page) or 15 (bell, the default)
 *   offset = 0..100000
 */
function notifications_parse_filters(array $src): array
{
    $show = (string) ($src['show'] ?? $src['filter'] ?? 'all');
    $kind = (string) ($src['kind'] ?? '');
    $days = (string) ($src['days'] ?? '');
    $q = is_string($src['q'] ?? null) ? trim($src['q']) : '';
    return [
        'show' => $show === 'unread' ? 'unread' : 'all',
        'kind' => array_key_exists($kind, NOTIFICATION_CATEGORY_LABELS) ? $kind : '',
        'q' => mb_substr($q, 0, 100),
        'days' => in_array($days, ['1', '7', '30'], true) ? (int) $days : 0,
        'limit' => (int) ($src['limit'] ?? 15) === 20 ? 20 : 15,
        'offset' => max(0, min(100000, (int) ($src['offset'] ?? 0))),
    ];
}

/** WHERE for show / q / days (never kind - that is worked out in PHP). Returns [sql, types, params]. */
function notifications_where(int $userId, array $f): array
{
    $sql = 'recipient_id = ?';
    $types = 'i';
    $params = [$userId];
    if ($f['show'] === 'unread') {
        $sql .= ' AND is_read = 0';
    }
    if ($f['q'] !== '') {
        $sql .= ' AND message LIKE ?';
        $types .= 's';
        $params[] = '%' . addcslashes($f['q'], '\\%_') . '%';
    }
    if ($f['days'] === 1) {
        $sql .= ' AND created_at >= CURDATE()';
    } elseif ($f['days'] > 0) {
        $sql .= ' AND created_at >= NOW() - INTERVAL ? DAY';
        $types .= 'i';
        $params[] = $f['days'];
    }
    return [$sql, $types, $params];
}

/** One row as the bell and the page receive it. */
function notification_api_row(array $r, bool $detailed = false): array
{
    [$r['category'], $r['category_label']] = notification_category($r['message'], $r['link']);
    $r['time_ago'] = notification_time_ago($r['created_at']);
    $r['full_time'] = date('M j, Y g:i A', strtotime($r['created_at']));
    $r['group'] = notification_group($r['created_at'], $detailed);
    $r['is_read'] = (int) $r['is_read'];
    $r['notification_id'] = (int) $r['notification_id'];
    if ($detailed) {
        $safe = notification_link_is_safe($r['link']);
        $r['link'] = $safe ? $r['link'] : null;
        $r['link_label'] = $safe ? notification_link_label($r['link']) : '';
    }
    return $r;
}

/** Every notification the user has, any state. */
function notifications_total(mysqli $conn, int $userId): int
{
    $stmt = $conn->prepare('SELECT COUNT(*) FROM notifications WHERE recipient_id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $n = (int) $stmt->get_result()->fetch_row()[0];
    $stmt->close();
    return $n;
}

/** Unread count per kind, most first ("Unread by kind" on the page). */
function notifications_unread_by_kind(mysqli $conn, int $userId): array
{
    $cap = NOTIFICATIONS_SCAN_CAP;
    $stmt = $conn->prepare('SELECT message, link FROM notifications WHERE recipient_id = ? AND is_read = 0 ORDER BY created_at DESC LIMIT ?');
    $stmt->bind_param('ii', $userId, $cap);
    $stmt->execute();
    $res = $stmt->get_result();
    $out = [];
    while ($r = $res->fetch_assoc()) {
        $k = notification_category($r['message'], $r['link'])[0];
        $out[$k] = ($out[$k] ?? 0) + 1;
    }
    $stmt->close();
    arsort($out);
    return $out;
}

/**
 * The page's list: one page of rows plus the numbers the page shows.
 *
 * Kind is worked out in PHP (notification_category() reads the message and
 * link), so SQL filters show / q / days and returns only the light columns
 * of the matching rows (newest NOTIFICATIONS_SCAN_CAP); PHP sorts each into
 * its kind and day group, which gives total, kind_counts and group_counts
 * over ALL matching rows, then keeps the kind's ids and takes offset/limit.
 * Only those (up to 20) rows are then read in full. Reading in batches
 * until the page is full wouldn't save anything: the counts need every
 * matching row anyway.
 */
function notifications_page_data(mysqli $conn, int $userId, array $f): array
{
    [$where, $types, $params] = notifications_where($userId, $f);
    $cap = NOTIFICATIONS_SCAN_CAP;
    $types .= 'i';
    $params[] = $cap;
    $stmt = $conn->prepare(
        "SELECT notification_id, message, link, created_at FROM notifications
          WHERE $where ORDER BY created_at DESC, notification_id DESC LIMIT ?"
    );
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $res = $stmt->get_result();
    $kindCounts = [];
    $groupCounts = [];
    $ids = [];
    $scanned = 0;
    while ($r = $res->fetch_assoc()) {
        $scanned++;
        $k = notification_category($r['message'], $r['link'])[0];
        $kindCounts[$k] = ($kindCounts[$k] ?? 0) + 1;
        if ($f['kind'] === '' || $k === $f['kind']) {
            $ids[] = (int) $r['notification_id'];
            $g = notification_group($r['created_at'], true);
            $groupCounts[$g] = ($groupCounts[$g] ?? 0) + 1;
        }
    }
    $stmt->close();

    // Kinds in the fixed label order, only the ones that have rows.
    $orderedKinds = [];
    foreach (NOTIFICATION_CATEGORY_LABELS as $k => $label) {
        if (!empty($kindCounts[$k])) {
            $orderedKinds[$k] = $kindCounts[$k];
        }
    }

    $total = count($ids);
    $pageIds = array_slice($ids, $f['offset'], $f['limit']);
    $rows = [];
    if ($pageIds) {
        $ph = implode(',', array_fill(0, count($pageIds), '?'));
        $stmt = $conn->prepare(
            "SELECT notification_id, message, type, link, is_read, created_at FROM notifications
              WHERE recipient_id = ? AND notification_id IN ($ph)
              ORDER BY created_at DESC, notification_id DESC"
        );
        $stmt->bind_param('i' . str_repeat('i', count($pageIds)), $userId, ...$pageIds);
        $stmt->execute();
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $rows[] = notification_api_row($r, true);
        }
        $stmt->close();
    }

    return [
        'notifications' => $rows,
        'has_more' => $f['offset'] + count($rows) < $total,
        'total' => $total,
        'kind_counts' => (object) $orderedKinds,
        'group_counts' => (object) $groupCounts,
        'unread_by_kind' => (object) notifications_unread_by_kind($conn, $userId),
        'unread_count' => get_unread_notification_count($conn, $userId),
        'total_all' => notifications_total($conn, $userId),
        'capped' => $scanned >= $cap,
    ];
}

/** JSON reply with a status code. */
function notifications_api_send(array $body, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($body);
}

/**
 * The JSON API behind the bell and the notifications page. Call AFTER the
 * portal's require_role(). Every query is limited to the signed-in user's
 * own notifications ("AND recipient_id = ?").
 *
 * GET  list    ?show|filter=all|unread &offset=N &limit=15|20 &kind= &q= &days=
 *              limit 15 with no kind/q/days = the bell, unchanged (plus
 *              total_all for its "View all" button); otherwise the page's
 *              list (notifications_page_data()).
 * GET  count
 * POST mark_read     id
 * POST mark_unread   id
 * POST mark_all_read
 * POST mark_many     ids[] (1-100), read=1|0
 * Every POST needs csrf_token (hash_equals); a POST action sent as GET is
 * answered 405, a bad token 403. There is no delete.
 */
function notifications_api_respond(mysqli $conn, int $userId): void
{
    // 2026-12-18: let go of the session file at once. The bell's requests
    // only READ the session ($_SESSION stays readable), and PHP lets one
    // request at a time hold it - so a page loading in the same browser no
    // longer waits for the bell, nor the bell for the page.
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    header('Content-Type: application/json');
    $isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    $action = (string) ($isPost ? ($_POST['action'] ?? '') : ($_GET['action'] ?? ''));
    $postActions = ['mark_read', 'mark_unread', 'mark_all_read', 'mark_many'];

    if (in_array($action, $postActions, true)) {
        if (!$isPost) {
            header('Allow: POST');
            notifications_api_send(['success' => false, 'error' => 'Use POST for this action.'], 405);
            return;
        }
        $token = (string) ($_POST['csrf_token'] ?? '');
        $expected = (string) ($_SESSION['csrf_token'] ?? '');
        if ($expected === '' || !hash_equals($expected, $token)) {
            notifications_api_send(['success' => false, 'error' => 'Your session expired. Please refresh the page and try again.'], 403);
            return;
        }
    } elseif ($isPost) {
        notifications_api_send(['success' => false, 'error' => 'Unknown action'], 400);
        return;
    }

    switch ($action) {
        case 'list':
            $f = notifications_parse_filters($_GET);
            if ($f['limit'] === 20 || $f['kind'] !== '' || $f['q'] !== '' || $f['days'] > 0) {
                notifications_api_send(notifications_page_data($conn, $userId, $f));
                break;
            }
            // The bell: 15 at a time, newest first.
            $where = 'recipient_id = ?' . ($f['show'] === 'unread' ? ' AND is_read = 0' : '');
            $stmt = $conn->prepare(
                "SELECT notification_id, message, type, link, is_read, created_at
                   FROM notifications WHERE $where
                  ORDER BY created_at DESC, notification_id DESC
                  LIMIT ? OFFSET ?"
            );
            $fetch = $f['limit'] + 1;
            $stmt->bind_param('iii', $userId, $fetch, $f['offset']);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            $hasMore = count($rows) > $f['limit'];
            $rows = array_map('notification_api_row', array_slice($rows, 0, $f['limit']));
            notifications_api_send([
                'notifications' => $rows,
                'has_more' => $hasMore,
                'unread_count' => get_unread_notification_count($conn, $userId),
                'total_all' => notifications_total($conn, $userId),
            ]);
            break;

        case 'mark_read':
        case 'mark_unread':
            $id = (int) ($_POST['id'] ?? 0);
            $read = $action === 'mark_read' ? 1 : 0;
            $stmt = $conn->prepare('UPDATE notifications SET is_read = ? WHERE notification_id = ? AND recipient_id = ?');
            $stmt->bind_param('iii', $read, $id, $userId);
            $stmt->execute();
            $changed = $stmt->affected_rows;
            $stmt->close();
            notifications_api_send(['success' => true, 'changed' => max(0, $changed), 'unread_count' => get_unread_notification_count($conn, $userId)]);
            break;

        case 'mark_many':
            $raw = $_POST['ids'] ?? [];
            $ids = is_array($raw) ? array_values(array_unique(array_filter(array_map('intval', $raw), fn($v) => $v > 0))) : [];
            $readRaw = (string) ($_POST['read'] ?? '');
            if (!$ids || count($ids) > 100 || !in_array($readRaw, ['0', '1'], true)) {
                notifications_api_send(['success' => false, 'error' => 'Choose between 1 and 100 notifications.'], 400);
                break;
            }
            $read = (int) $readRaw;
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $conn->prepare("UPDATE notifications SET is_read = ? WHERE recipient_id = ? AND notification_id IN ($ph)");
            $stmt->bind_param('ii' . str_repeat('i', count($ids)), $read, $userId, ...$ids);
            $stmt->execute();
            $changed = $stmt->affected_rows;
            $stmt->close();
            notifications_api_send(['success' => true, 'changed' => max(0, $changed), 'unread_count' => get_unread_notification_count($conn, $userId)]);
            break;

        case 'mark_all_read':
            $stmt = $conn->prepare('UPDATE notifications SET is_read = 1 WHERE recipient_id = ? AND is_read = 0');
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $changed = $stmt->affected_rows;
            $stmt->close();
            notifications_api_send(['success' => true, 'changed' => max(0, $changed), 'unread_count' => 0]);
            break;

        case 'count':
            notifications_api_send(['count' => get_unread_notification_count($conn, $userId)]);
            break;

        default:
            notifications_api_send(['error' => 'Unknown action'], 400);
    }
}

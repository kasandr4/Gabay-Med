<?php
// includes/notifications.php
// Shared helper for creating and reading notifications.
// Include this from any page/script that needs to fire a notification,
// or that needs to display the bell icon / notification list.

require_once __DIR__ . '/lab_sections.php';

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

/** Section heading the panel groups by: Today / Yesterday / This week / Earlier. */
function notification_group(string $datetime): string
{
    $day = date('Y-m-d', strtotime($datetime));
    if ($day === date('Y-m-d')) return 'Today';
    if ($day === date('Y-m-d', strtotime('-1 day'))) return 'Yesterday';
    if (strtotime($day) >= strtotime('-6 days', strtotime(date('Y-m-d')))) return 'This week';
    return 'Earlier';
}

/**
 * The JSON API behind the bell (list / count / mark_read / mark_all_read).
 * Call AFTER the portal's require_role(). Every query is limited to the
 * signed-in user's own notifications.
 *   list: ?filter=all|unread &offset=N  (15 at a time, newest first)
 */
function notifications_api_respond(mysqli $conn, int $userId): void
{
    header('Content-Type: application/json');
    $action = $_GET['action'] ?? '';

    switch ($action) {
        case 'list':
            $unreadOnly = ($_GET['filter'] ?? 'all') === 'unread';
            $offset = max(0, min(100000, (int) ($_GET['offset'] ?? 0)));
            $limit = 15;
            $where = 'recipient_id = ?' . ($unreadOnly ? ' AND is_read = 0' : '');
            $stmt = $conn->prepare(
                "SELECT notification_id, message, type, link, is_read, created_at
                   FROM notifications WHERE $where
                  ORDER BY created_at DESC, notification_id DESC
                  LIMIT ? OFFSET ?"
            );
            $fetch = $limit + 1;
            $stmt->bind_param('iii', $userId, $fetch, $offset);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            $hasMore = count($rows) > $limit;
            $rows = array_slice($rows, 0, $limit);
            foreach ($rows as &$r) {
                [$r['category'], $r['category_label']] = notification_category($r['message'], $r['link']);
                $r['time_ago'] = notification_time_ago($r['created_at']);
                $r['full_time'] = date('M j, Y g:i A', strtotime($r['created_at']));
                $r['group'] = notification_group($r['created_at']);
                $r['is_read'] = (int) $r['is_read'];
                $r['notification_id'] = (int) $r['notification_id'];
            }
            unset($r);
            echo json_encode([
                'notifications' => $rows,
                'has_more' => $hasMore,
                'unread_count' => get_unread_notification_count($conn, $userId),
            ]);
            break;

        case 'mark_read':
            $id = (int) ($_GET['id'] ?? 0);
            $stmt = $conn->prepare('UPDATE notifications SET is_read = 1 WHERE notification_id = ? AND recipient_id = ?');
            $stmt->bind_param('ii', $id, $userId);
            $stmt->execute();
            $stmt->close();
            echo json_encode(['success' => true, 'unread_count' => get_unread_notification_count($conn, $userId)]);
            break;

        case 'mark_all_read':
            $stmt = $conn->prepare('UPDATE notifications SET is_read = 1 WHERE recipient_id = ? AND is_read = 0');
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $stmt->close();
            echo json_encode(['success' => true, 'unread_count' => 0]);
            break;

        case 'count':
            echo json_encode(['count' => get_unread_notification_count($conn, $userId)]);
            break;

        default:
            http_response_code(400);
            echo json_encode(['error' => 'Unknown action']);
    }
}

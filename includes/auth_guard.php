<?php
// includes/auth_guard.php
//
// Drop this at the TOP of any page that should only be visible to
// logged-in users of a specific role. It checks the session and
// kicks out anyone who shouldn't be there.
//
// USAGE (put this at the very top of the page, before any HTML):
//   require_once '../includes/auth_guard.php';
//   require_role('patient');   // only patients can view this page
//
// session_start() must run before any HTML output, which is why
// this file should be the very first thing included.

// Crash page + error references (2026-12-17, includes/error_handler.php).
require_once __DIR__ . '/error_handler.php';

// HttpOnly + SameSite session cookie (security audit 2026-12-15).
require_once __DIR__ . '/session.php';
gm_session_start();

// Staff sessions end after this long without a page load or action
// (security audit 2026-12-15, finding 3): a portal left open on a shared
// hospital PC no longer stays signed in all day. The notification bell's
// background polling doesn't count as activity. Patients are not timed out.
const GM_IDLE_SECONDS = 3600;

// Server-side safety net for every form (2026-10-17, panel revision: "check
// all the input restrictions"): no single field may send more than 20,000
// characters - far more than any real field needs (the longest typed fields
// are 5,000), so anything bigger is a tampered request. The few fields that
// carry a whole form as JSON ('payload', 'items' - e.g. a delivery with many
// lines) may be up to 1,000,000. Each page still checks its own fields'
// exact limits.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $gmTooLong = false;
    foreach ($_POST as $gmKey => $gmVal) {
        $gmLimit = in_array($gmKey, ['payload', 'items'], true) ? 1000000 : 20000;
        if (is_array($gmVal)) {
            array_walk_recursive($gmVal, function ($v) use (&$gmTooLong, $gmLimit) {
                if (is_string($v) && strlen($v) > $gmLimit) {
                    $gmTooLong = true;
                }
            });
        } elseif (is_string($gmVal) && strlen($gmVal) > $gmLimit) {
            $gmTooLong = true;
        }
    }
    unset($gmKey, $gmVal, $gmLimit);
    if ($gmTooLong) {
        http_response_code(413);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'ok' => false, 'error' => 'One of the fields is far too long. Please shorten it and try again.']);
        exit;
    }
    unset($gmTooLong);
}

/**
 * Builds a working relative path back to the project root's login.php,
 * regardless of how deep the calling script lives (e.g. 'patient/dashboard.php'
 * is 1 level deep, but 'patient/includes/notifications_api.php' is 2 levels
 * deep). A hardcoded '../login.php' only works for the 1-level case — for
 * anything deeper, the browser resolves it to a non-existent path (e.g.
 * 'patient/login.php'), which 404s instead of redirecting to the real
 * login page. This walks up from the calling script's real folder to this
 * file's parent folder (the project root) and counts how many '../' are
 * actually needed.
 */
function login_redirect_path()
{
    $projectRoot = realpath(__DIR__ . '/..');
    $callerDir = realpath(dirname($_SERVER['SCRIPT_FILENAME']));

    if ($callerDir === false || strpos($callerDir, $projectRoot) !== 0) {
        // Fallback: same behavior as before if depth can't be determined
        return '../login.php';
    }

    $relative = ltrim(substr($callerDir, strlen($projectRoot)), DIRECTORY_SEPARATOR);
    $depth = ($relative === '') ? 0 : substr_count($relative, DIRECTORY_SEPARATOR) + 1;

    return str_repeat('../', $depth) . 'login.php';
}

/**
 * True for the *-actions.php JSON endpoints (user-management-actions.php,
 * inventory-actions.php, delivery-actions.php, etc.) - anything hit via
 * fetch() rather than a normal page load. A redirect Location header is
 * useless to those callers: fetch() follows it, lands on login.php's
 * HTML, and res.json() throws - which every one of those endpoints'
 * postAction()-style JS wrappers catches and reports as a generic
 * "Network error", hiding the real "please log in again" reason. Session
 * expiry from those endpoints needs to come back as JSON instead.
 */
function is_json_action_endpoint()
{
    // Each portal's includes/notifications_api.php (bell + notifications
    // page) answers JSON too (2026-12-17): signed out = JSON 401, not a
    // redirect to login.php that fetch() can't read.
    return substr($_SERVER['SCRIPT_NAME'], -12) === '-actions.php'
        || basename((string) $_SERVER['SCRIPT_NAME']) === 'notifications_api.php';
}

function require_role($allowed_role)
{
    // Not logged in at all? Send them to login - or, for a JSON action
    // endpoint, respond with a JSON 401 so the calling page's fetch()
    // can surface the real reason instead of a generic network error.
    if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
        if (is_json_action_endpoint()) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'Your session has expired. Please refresh the page and log in again.']);
            exit;
        }
        header("Location: " . login_redirect_path());
        exit;
    }

    // Accepts either a single role string (existing behavior, unchanged
    // for every other call site) or an array of allowed roles, for the
    // rare page/endpoint more than one role is allowed to reach.
    $allowed = is_array($allowed_role) ? $allowed_role : [$allowed_role];
    if (!in_array($_SESSION['role'], $allowed, true)) {
        deny_other_role();
    }

    require_account_still_valid();

    require_password_changed();

    // Anesthesiologists only use some doctor pages (2026-12-08,
    // includes/doctor_portal.php).
    if ($_SESSION['role'] === 'doctor') {
        require_once __DIR__ . '/doctor_portal.php';
        doctor_portal_guard();
    }
}

/**
 * A signed-in person opened a page for another role or staff type
 * (2026-12-17). Before, they were sent to the login page with no reason;
 * now they get the "No access" page (403, includes/error_pages.php) with
 * "Go to my Home" and "Log in as someone else". JSON endpoints still answer
 * a 403 JSON. The account checks run first, so an idle-timed-out or
 * deactivated session still goes to the login page with its message.
 */
function deny_other_role()
{
    if (is_json_action_endpoint() || gm_error_wants_json()) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => "You don't have permission to do that."]);
        exit;
    }
    require_account_still_valid();
    require_once __DIR__ . '/error_pages.php';
    gm_error_page(403);
}

/**
 * Ends the session and sends the person to the login page with a message
 * (JSON 401 for the *-actions.php endpoints).
 */
function end_session_to_login(string $message)
{
    $_SESSION = [];
    session_regenerate_id(true);
    $_SESSION['login_flash'] = ['type' => 'info', 'message' => $message];
    if (is_json_action_endpoint()) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'ok' => false, 'error' => $message]);
        exit;
    }
    header('Location: ' . login_redirect_path());
    exit;
}

/**
 * Checks on every signed-in request (security audit 2026-12-15, findings 3
 * and 4):
 *   - Idle timeout for staff roles (GM_IDLE_SECONDS).
 *   - The account is still active, not archived, and still has the role
 *     (and staff type) it signed in with. Before this, deactivating,
 *     archiving or changing the role of someone who was already signed in
 *     did nothing until they logged out themselves.
 * config/db.php is loaded into the global scope here when the page hasn't
 * loaded it yet, so the page's own require_once still finds $conn.
 */
function require_account_still_valid()
{
    $isPatient = ($_SESSION['role'] ?? '') === 'patient';
    // The bell's background reads (GET) aren't activity; marking
    // notifications read/unread (POST, 2026-12-17) is.
    $isPolling = basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) === 'notifications_api.php'
        && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST';
    if (!$isPatient) {
        $last = (int) ($_SESSION['last_activity'] ?? 0);
        if ($last > 0 && time() - $last > GM_IDLE_SECONDS) {
            end_session_to_login('You were signed out after ' . (int) (GM_IDLE_SECONDS / 60) . ' minutes without activity. Please log in again.');
        }
        if (!$isPolling || $last === 0) {
            $_SESSION['last_activity'] = time();
        }
    }

    if (!isset($GLOBALS['conn']) || !($GLOBALS['conn'] instanceof mysqli)) {
        require_once __DIR__ . '/../config/db.php';
        if (isset($conn) && $conn instanceof mysqli) {
            $GLOBALS['conn'] = $conn;
        }
    }
    $db = $GLOBALS['conn'] ?? null;
    if (!($db instanceof mysqli)) {
        return; // no database: the page itself will report it
    }

    $stmt = $db->prepare('SELECT role, staff_type, is_active, archived_at FROM users WHERE user_id = ?');
    $uid = (int) $_SESSION['user_id'];
    $stmt->bind_param('i', $uid);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$row || !empty($row['archived_at']) || !(int) $row['is_active']) {
        end_session_to_login('This account is no longer active. Please contact the hospital administrator.');
    }
    $sameRole = $row['role'] === $_SESSION['role'];
    $sameType = $row['role'] !== 'staff' || (string) $row['staff_type'] === (string) ($_SESSION['staff_type'] ?? '');
    if (!$sameRole || !$sameType) {
        end_session_to_login('Your account was changed by an administrator. Please log in again.');
    }
}

/**
 * Forced password change (2026-12-05, sql/must_change_password_2026-12-05.sql).
 * An account given a temporary password by an admin (Add User / Reset
 * Password) signs in with $_SESSION['must_change_password'] set by
 * login.php. Until change-password.php saves a new password and clears it,
 * every page that calls require_role() sends the user there, and JSON
 * endpoints answer 403 - so the temporary password can't be used for
 * anything else. change-password.php itself doesn't call require_role().
 */
function require_password_changed()
{
    if (empty($_SESSION['must_change_password'])) {
        return;
    }
    if (is_json_action_endpoint()) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Please set a new password first.']);
        exit;
    }
    header('Location: ' . substr(login_redirect_path(), 0, -strlen('login.php')) . 'change-password.php');
    exit;
}

/**
 * Staff is one role but two unrelated jobs (see 013_staff_subtype.sql):
 * Front Desk (check-in, walk-in booking, schedule conflicts) and
 * Inventory Counting. Call this AFTER require_role('staff') on every
 * staff page/endpoint so a front-desk account can't land on an
 * inventory-count page (or vice versa) just because both share the same
 * 'staff' role — same "enforced server-side, not just hidden in the
 * sidebar" principle used everywhere else in this app.
 *
 * USAGE:
 *   require_role('staff');
 *   require_staff_type('inventory');   // or 'front_desk'
 */
function require_staff_type($allowed_type)
{
    $allowed = is_array($allowed_type) ? $allowed_type : [$allowed_type];
    if (!isset($_SESSION['staff_type']) || !in_array($_SESSION['staff_type'], $allowed, true)) {
        if (empty($_SESSION['user_id']) && !is_json_action_endpoint()) {
            header("Location: " . login_redirect_path());
            exit;
        }
        deny_other_role(); // the other staff job's page: "No access" (2026-12-17)
    }
}

/**
 * Blocks a patient whose account was suspended after 3 no-shows (see
 * includes/no_show_policy.php - users.status = 'blocked') from every
 * patient page except blocked.php itself, which explains why and how to
 * get unblocked.
 *
 * FIXED 2026-08-08: patient/dashboard.php, book-appointment.php,
 * book-appointment-actions.php, and confinement-dashboard.php each had
 * their OWN copy of this exact check - but appointment-history.php,
 * prescriptions.php, profile.php, and lookup-visit.php had none at all.
 * Since login.php always lands a patient on dashboard.php first, a
 * blocked patient WOULD get redirected to blocked.php in the normal
 * flow - but navigating directly to one of the un-checked pages (a
 * bookmark, browser history, or a typed URL) bypassed the block
 * entirely. Centralized here instead of a 5th/6th/7th copy.
 *
 * Can't live inside require_role() above: this file loads (and
 * require_role() runs) BEFORE config/db.php on every page, so no $conn
 * exists yet at that point. Call this explicitly, AFTER config/db.php,
 * on every patient page except blocked.php - see that call site's own
 * comment for why it's excluded.
 */
function require_active_patient(mysqli $conn)
{
    $stmt = $conn->prepare("SELECT status, archived_at FROM users WHERE user_id = ?");
    $stmt->bind_param("i", $_SESSION['user_id']);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // Archived / closed account (2026-12-06, includes/account_closure.php):
    // end a session that was open when the account was archived.
    if ($row && !empty($row['archived_at'])) {
        $_SESSION = [];
        session_destroy();
        header("Location: " . login_redirect_path());
        exit;
    }

    if ($row && $row['status'] === 'blocked') {
        header("Location: blocked.php");
        exit;
    }
}

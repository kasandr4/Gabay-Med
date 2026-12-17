<?php
// includes/doctor_portal.php
// Doctor-portal rules that depend on the doctor's department (2026-12-08).
//
// ANESTHESIOLOGISTS: an active doctor in the department whose short code is
// ANES (sql/doctors_and_anesthesiology_2026-12-08.sql). They sign in to the
// doctor portal like every doctor, but only use a few pages
// (ANES_ALLOWED_PAGES): Home, My Surgeries, Duty Calendar (read-only),
// Patient Records (only patients of surgeries assigned to them), My Info, and
// the Pre-anesthesia Evaluation page + anesthesia-actions.php (hand-over).
// The department decides this - not a new role - the same way surgeons are
// handled (includes/surgery.php, is_surgeon()): no role enum change, and a
// doctor moved between departments in User Management gets the right portal
// at once.
//
// doctor_portal_guard() is called by require_role() (includes/auth_guard.php)
// for every page directly in doctor/, so an anesthesiologist who opens any
// other doctor page (old link, typed URL, a form post) lands on their Home
// instead - the hidden menu items aren't the only guard.
//
// PRC REMINDER: doctor_prc_missing_notice() - the line shown on a doctor's
// Home when their PRC license number isn't on file yet.

const ANESTHESIOLOGY_SHORT_CODE = 'ANES';
const ANES_HOME = 'anes-home.php';
const ANES_ALLOWED_PAGES = [
    'anes-home.php', 'my-surgeries.php', 'duty-calendar.php', 'patient-records.php', 'my-profile.php',
    // Surgery workflow (2026-12-08): the evaluation page and its JSON endpoint.
    'anesthesia-evaluation.php', 'anesthesia-actions.php',
    // The bell's "View all notifications" page (2026-12-17).
    'notifications.php',
];

function is_anesthesiologist(mysqli $conn, int $userId): bool
{
    static $cache = [];
    if (!array_key_exists($userId, $cache)) {
        $stmt = $conn->prepare(
            "SELECT 1 FROM users u JOIN departments d ON d.department_id = u.department_id
             WHERE u.user_id = ? AND u.role = 'doctor' AND d.short_code = ?"
        );
        $code = ANESTHESIOLOGY_SHORT_CODE;
        $stmt->bind_param('is', $userId, $code);
        $stmt->execute();
        $cache[$userId] = (bool) $stmt->get_result()->fetch_row();
        $stmt->close();
    }
    return $cache[$userId];
}

/** The signed-in doctor's database connection, or null if none yet. */
function doctor_portal_conn(): ?mysqli
{
    if (isset($GLOBALS['conn']) && $GLOBALS['conn'] instanceof mysqli) {
        return $GLOBALS['conn'];
    }
    // Pages normally load config/db.php before require_role(); when one
    // doesn't, load it here into the global scope so the page's own
    // require_once still finds $conn.
    require_once __DIR__ . '/../config/db.php';
    if (isset($conn) && $conn instanceof mysqli) {
        $GLOBALS['conn'] = $conn;
        return $conn;
    }
    return null;
}

/**
 * Called by require_role() once a doctor is signed in. Anesthesiologists
 * may only open ANES_ALLOWED_PAGES directly in doctor/; anything else
 * sends them to their Home (JSON *-actions.php endpoints answer 403).
 */
function doctor_portal_guard(): void
{
    if (($_SESSION['role'] ?? '') !== 'doctor' || empty($_SESSION['user_id'])) {
        return;
    }
    $doctorDir = realpath(__DIR__ . '/../doctor');
    $callerDir = realpath(dirname($_SERVER['SCRIPT_FILENAME'] ?? ''));
    if ($doctorDir === false || $callerDir !== $doctorDir) {
        return; // doctor/includes/* (notifications) and other folders aren't pages
    }
    $conn = doctor_portal_conn();
    if (!$conn) {
        return;
    }
    // Remembered so the error pages (includes/error_pages.php), which never
    // use the database, can link an anesthesiologist to anes-home.php.
    $_SESSION['gm_is_anes'] = is_anesthesiologist($conn, (int) $_SESSION['user_id']);
    if (!$_SESSION['gm_is_anes']) {
        return;
    }
    $page = basename($_SERVER['SCRIPT_FILENAME']);
    if (in_array($page, ANES_ALLOWED_PAGES, true)) {
        return;
    }
    if (substr($page, -12) === '-actions.php') {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => "You don't have permission to do that."]);
        exit;
    }
    header('Location: ' . ANES_HOME);
    exit;
}

/**
 * The amber reminder on a doctor's Home when their PRC license number is
 * missing (it's printed on prescriptions; printouts show a blank line for
 * it until then). Returns '' when the number is on file.
 */
function doctor_prc_missing_notice(mysqli $conn, int $userId): string
{
    $stmt = $conn->prepare("SELECT prc_license_no FROM users WHERE user_id = ?");
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $prc = trim((string) ($stmt->get_result()->fetch_row()[0] ?? ''));
    $stmt->close();
    if ($prc !== '') {
        return '';
    }
    return '<div class="prc-missing-notice" role="status">'
        . '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>'
        . '<span>Your PRC license number is missing. Ask the admin to add it.</span></div>';
}

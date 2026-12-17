<?php
// contact-message.php
// Saves a "Send a message" from the landing page (index.php#contact,
// assets/js/landing.js). POST only, answers JSON:
//   200 { ok: true,  ref: "MSG-2026-0001" }
//   4xx { ok: false, message: "...", errors?: { field: "..." } }
//
// Checks (2026-12-14): CSRF token, a honeypot field ("website", left empty
// by people), at most 3 messages an hour per IP (kept only as an HMAC) and
// 10 a day per email, and the field rules in includes/contact_messages.php.
// Every admin gets a notification. Nothing is emailed to the sender here.

require_once __DIR__ . '/includes/error_handler.php'; // crash page + error reference (2026-12-17)
require_once __DIR__ . '/includes/session.php'; // HttpOnly + SameSite cookie (2026-12-15)
gm_session_start();
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function cm_respond(int $status, array $data): void
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

set_exception_handler(function (Throwable $e) {
    // Logged under a reference (includes/error_handler.php, 2026-12-17).
    $ref = gm_error_report($e);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=UTF-8');
    }
    echo json_encode(['ok' => false, 'message' => 'Your message could not be sent right now. Please try again later. Reference ' . $ref . '.']);
    exit;
});

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    cm_respond(405, ['ok' => false, 'message' => 'Send the form on the home page.']);
}

// CSRF: the token index.php put in the form.
$token = (string) ($_POST['csrf_token'] ?? '');
$expected = (string) ($_SESSION['csrf_token'] ?? '');
if ($expected === '' || !hash_equals($expected, $token)) {
    cm_respond(403, ['ok' => false, 'message' => 'This page was open too long. Reload the page and send your message again.']);
}

// Honeypot: a robot filled in the hidden field. Answer like a normal
// success so it learns nothing, but save nothing (no reference number).
if (trim((string) ($_POST['website'] ?? '')) !== '') {
    cm_respond(200, ['ok' => true, 'ref' => '']);
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/contact_messages.php';
require_once __DIR__ . '/includes/doc_numbers.php';
require_once __DIR__ . '/includes/notifications.php';

[$m, $errors] = cm_validate($_POST);
if ($errors) {
    cm_respond(422, ['ok' => false, 'message' => 'Please fix the fields marked in red.', 'errors' => $errors]);
}

$ipHash = cm_ip_hash((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
$emailKey = mb_strtolower($m['email']);
if ($limit = cm_rate_limit_error($conn, $ipHash, $emailKey)) {
    cm_respond(429, ['ok' => false, 'message' => $limit]);
}

$userAgent = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
$userAgent = $userAgent !== '' ? $userAgent : null;
$messageId = 0;

$conn->begin_transaction();
try {
    $ref = insert_with_doc_number($conn, 'contact_messages', 'MSG-' . date('Y') . '-', function (string $number) use ($conn, $m, $emailKey, $ipHash, $userAgent, &$messageId) {
        $stmt = $conn->prepare(
            "INSERT INTO contact_messages (ref_no, first_name, last_name, email, phone, topic, message, ip_hash, user_agent)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->bind_param('sssssssss', $number, $m['first_name'], $m['last_name'], $emailKey, $m['phone'], $m['topic'], $m['message'], $ipHash, $userAgent);
        $stmt->execute();
        $messageId = (int) $stmt->insert_id;
        $stmt->close();
    });

    // Tell every admin. The link opens the list filtered to new messages.
    $who = $m['first_name'] . ' ' . $m['last_name'];
    $note = mb_substr("New message {$ref} from {$who}: {$m['topic']}", 0, 255);
    foreach (all_admin_ids($conn) as $adminId) {
        create_notification($conn, (int) $adminId, $note, 'messages.php?status=new', 'info');
    }
    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    throw $e;
}

cm_respond(200, ['ok' => true, 'ref' => $ref]);

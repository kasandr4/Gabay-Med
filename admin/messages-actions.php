<?php
// admin/messages-actions.php
// What the admin does with a landing-page message (2026-12-14,
// admin/messages.php, includes/contact_messages.php). POST + CSRF, JSON.
//
//   action=reply  message_id, subject, body
//                 emails the sender (includes/mailer.php). Only when the
//                 email really went out: status -> replied, replied_at,
//                 replied_by, and an audit log entry. A closed message
//                 can't be replied to.
//   action=note   message_id, note    the internal note (empty clears it)
//   action=close  message_id          status -> closed
//
// Every change is written to the audit log (module 'messages').

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/contact_messages.php';
require_once '../includes/mailer.php';
require_once '../includes/audit_log.php';
require_once '../includes/hospital_info.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

function msg_respond(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

set_exception_handler(function (Throwable $e) {
    // Logged under a reference (includes/error_handler.php, 2026-12-17).
    $ref = gm_error_report($e);
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=UTF-8');
    }
    echo json_encode(['success' => false, 'error' => 'Something went wrong. Reference ' . $ref . '.']);
    exit;
});

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    msg_respond(['success' => false, 'error' => 'Invalid request method.'], 405);
}
$token = (string) ($_POST['csrf_token'] ?? '');
$expected = (string) ($_SESSION['csrf_token'] ?? '');
if ($expected === '' || !hash_equals($expected, $token)) {
    msg_respond(['success' => false, 'error' => 'Your session expired. Please refresh the page and try again.'], 403);
}

$action = (string) ($_POST['action'] ?? '');
$adminId = (int) $_SESSION['user_id'];
$adminRole = (string) ($_SESSION['role'] ?? 'admin');
$id = (int) ($_POST['message_id'] ?? 0);
$m = $id > 0 ? cm_load($conn, $id) : null;
if (!$m) {
    msg_respond(['success' => false, 'error' => 'Message not found. Refresh the page.'], 404);
}
$ref = $m['ref_no'];

switch ($action) {
    case 'reply': {
            if ($m['status'] === 'closed') {
                msg_respond(['success' => false, 'error' => 'This message is closed. It can no longer be replied to.'], 409);
            }
            $subject = trim(preg_replace('/[\r\n]+/', ' ', (string) ($_POST['subject'] ?? '')));
            $body = trim(str_replace("\r\n", "\n", (string) ($_POST['body'] ?? '')));
            $errors = [];
            if ($subject === '') {
                $errors['subject'] = 'Enter a subject.';
            } elseif (mb_strlen($subject) > CM_SUBJECT_MAX) {
                $errors['subject'] = 'Keep the subject to ' . CM_SUBJECT_MAX . ' characters.';
            }
            if ($body === '') {
                $errors['body'] = 'Write your reply.';
            } elseif (mb_strlen($body) > CM_REPLY_MAX) {
                $errors['body'] = 'Keep the reply to ' . CM_REPLY_MAX . ' characters.';
            }
            if ($errors) {
                msg_respond(['success' => false, 'error' => reset($errors), 'errors' => $errors], 422);
            }

            $e = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
            $hospital = hospital_detail('name');
            $phone = hospital_detail('phone');
            $html = '<p>Hi ' . $e($m['first_name']) . ',</p>'
                . '<div style="white-space:pre-wrap;font-size:15px;line-height:1.55;">' . $e($body) . '</div>'
                . '<hr style="border:0;border-top:1px solid #dde7e6;margin:20px 0;">'
                . '<p style="color:#4d6873;font-size:13px;">This is a reply to your message ' . $e($ref) . ' (' . $e($m['topic']) . ') sent on '
                . $e(date('F j, Y', strtotime($m['created_at']))) . ':</p>'
                . '<blockquote style="margin:0;padding:8px 12px;border-left:3px solid #7bc1b7;color:#4d6873;font-size:13px;white-space:pre-wrap;">' . $e($m['message']) . '</blockquote>'
                . '<p style="color:#4d6873;font-size:13px;margin-top:20px;">- ' . $e($hospital) . ($phone !== HOSPITAL_TBC ? ' · ' . $e($phone) : '') . '</p>';

            $name = trim($m['first_name'] . ' ' . $m['last_name']);
            if (!send_email($m['email'], $name, $subject, $html)) {
                error_log('messages-actions reply ' . $ref . ': ' . mailer_last_error());
                msg_respond(['success' => false, 'error' => "The email couldn't be sent, so nothing was changed. Check the email settings, or call the sender instead."], 502);
            }

            $stmt = $conn->prepare(
                "UPDATE contact_messages
                    SET status = 'replied', replied_at = NOW(), replied_by = ?, read_at = COALESCE(read_at, NOW())
                  WHERE id = ?"
            );
            $stmt->bind_param('ii', $adminId, $id);
            $stmt->execute();
            $stmt->close();
            write_audit_log($conn, $adminId, $adminRole, 'contact_reply', 'messages', "Replied by email to message {$ref} (subject: " . mb_substr($subject, 0, 100) . ').');
            msg_respond(['success' => true, 'message' => "Reply sent to {$m['email']}. {$ref} is marked replied."]);
        }

    case 'note': {
            $note = trim(str_replace("\r\n", "\n", (string) ($_POST['note'] ?? '')));
            if (mb_strlen($note) > CM_NOTE_MAX) {
                msg_respond(['success' => false, 'error' => 'Keep the note to ' . CM_NOTE_MAX . ' characters.', 'errors' => ['note' => 'Too long.']], 422);
            }
            $val = $note !== '' ? $note : null;
            $stmt = $conn->prepare("UPDATE contact_messages SET admin_note = ? WHERE id = ?");
            $stmt->bind_param('si', $val, $id);
            $stmt->execute();
            $stmt->close();
            write_audit_log($conn, $adminId, $adminRole, $val === null ? 'contact_note_cleared' : 'contact_note', 'messages', ($val === null ? 'Cleared the internal note on message ' : 'Saved an internal note on message ') . $ref . '.');
            msg_respond(['success' => true, 'message' => $val === null ? "Note removed from {$ref}." : "Note saved on {$ref}."]);
        }

    case 'close': {
            if ($m['status'] === 'closed') {
                msg_respond(['success' => true, 'message' => "{$ref} was already closed."]);
            }
            $stmt = $conn->prepare("UPDATE contact_messages SET status = 'closed', read_at = COALESCE(read_at, NOW()) WHERE id = ?");
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $stmt->close();
            write_audit_log($conn, $adminId, $adminRole, 'contact_close', 'messages', "Marked message {$ref} closed.");
            msg_respond(['success' => true, 'message' => "{$ref} is marked closed."]);
        }

    default:
        msg_respond(['success' => false, 'error' => 'Unknown action.'], 400);
}

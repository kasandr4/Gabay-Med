<?php
// includes/contact_messages.php
// "Send a message" from the landing page (2026-12-14). Table:
// sql/contact_messages_2026-12-14.sql.
//
//   index.php#contact          the form (assets/js/landing.js posts it)
//   contact-message.php        saves it, answers JSON
//   admin/messages.php         the admin's list (records module 'messages'),
//   admin/messages-actions.php reply by email / internal note / close
//
// The rules here are the ONLY copy: the endpoint and the form's topic list
// both read them.

require_once __DIR__ . '/../config/env.php';
require_once __DIR__ . '/input_rules.php';

const CM_TOPICS = [
    'Appointments & doctor schedules',
    'Laboratory tests & results',
    'Pharmacy & medicines',
    'PhilHealth',
    'Account / sign-up help',
    'Something else',
];

const CM_STATUS_LABELS = [
    'new'     => 'New',
    'read'    => 'Read',
    'replied' => 'Replied',
    'closed'  => 'Closed',
];

const CM_MESSAGE_MIN = 10;
const CM_MESSAGE_MAX = 1000;
const CM_NAME_MAX = 60;
const CM_EMAIL_MAX = 255;
const CM_PER_IP_HOUR = 3;      // messages an hour from one IP
const CM_PER_EMAIL_DAY = 10;   // messages a day from one email address
const CM_NOTE_MAX = 1000;      // the admin's internal note
const CM_REPLY_MAX = 5000;     // the admin's emailed reply
const CM_SUBJECT_MAX = 150;

/** HMAC of the visitor's IP: enough to count messages, without keeping the IP. */
function cm_ip_hash(string $ip): string
{
    $key = (string) getenv('APP_KEY');
    return hash_hmac('sha256', $ip, $key !== '' ? $key : 'gabaymed-contact');
}

/**
 * Checks the posted form. Returns [$clean, $errors]; $errors is keyed by
 * the form's field names (the page marks those fields red).
 */
function cm_validate(array $in): array
{
    $first = trim(preg_replace('/\s+/', ' ', (string) ($in['first_name'] ?? '')));
    $last = trim(preg_replace('/\s+/', ' ', (string) ($in['last_name'] ?? '')));
    $email = trim((string) ($in['email'] ?? ''));
    $phoneRaw = trim((string) ($in['phone'] ?? ''));
    $topic = (string) ($in['topic'] ?? '');
    $message = trim(str_replace("\r\n", "\n", (string) ($in['message'] ?? '')));
    $consent = !empty($in['consent']);

    $errors = [];
    if ($e = name_error($first, 'First name', true, CM_NAME_MAX)) {
        $errors['first_name'] = $e;
    }
    if ($e = name_error($last, 'Last name', true, CM_NAME_MAX)) {
        $errors['last_name'] = $e;
    }
    if ($email === '') {
        $errors['email'] = 'Enter your email so we can reply.';
    } elseif (strlen($email) > CM_EMAIL_MAX || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Enter a valid email so we can reply.';
    }
    $phone = null;
    if ($phoneRaw !== '') {
        $phone = phone_normalize($phoneRaw);
        if ($phone === null) {
            $errors['phone'] = 'Use 09XXXXXXXXX or +639XXXXXXXXX.';
        }
    }
    if (!in_array($topic, CM_TOPICS, true)) {
        $errors['topic'] = 'Choose what your message is about.';
    }
    $len = mb_strlen($message);
    if ($len < CM_MESSAGE_MIN) {
        $errors['message'] = 'Please write at least ' . CM_MESSAGE_MIN . ' characters.';
    } elseif ($len > CM_MESSAGE_MAX) {
        $errors['message'] = 'Please keep your message to ' . CM_MESSAGE_MAX . ' characters.';
    }
    if (!$consent) {
        $errors['consent'] = 'Please agree so the hospital can reply to you.';
    }

    return [[
        'first_name' => $first,
        'last_name'  => $last,
        'email'      => $email,
        'phone'      => $phone,
        'topic'      => $topic,
        'message'    => $message,
    ], $errors];
}

/**
 * Why this message can't be accepted right now (rate limits), or null.
 */
function cm_rate_limit_error(mysqli $conn, string $ipHash, string $email): ?string
{
    $stmt = $conn->prepare("SELECT COUNT(*) FROM contact_messages WHERE ip_hash = ? AND created_at >= NOW() - INTERVAL 1 HOUR");
    $stmt->bind_param('s', $ipHash);
    $stmt->execute();
    $perIp = (int) $stmt->get_result()->fetch_row()[0];
    $stmt->close();
    if ($perIp >= CM_PER_IP_HOUR) {
        return 'You have sent ' . CM_PER_IP_HOUR . ' messages in the last hour. Please wait a while before sending another.';
    }

    $stmt = $conn->prepare("SELECT COUNT(*) FROM contact_messages WHERE email = ? AND created_at >= NOW() - INTERVAL 1 DAY");
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $perEmail = (int) $stmt->get_result()->fetch_row()[0];
    $stmt->close();
    if ($perEmail >= CM_PER_EMAIL_DAY) {
        return 'This email address has sent ' . CM_PER_EMAIL_DAY . ' messages today. Please wait until tomorrow, or call the hospital.';
    }
    return null;
}

/** Unread (status "new") messages, for the admin sidebar badge. 0 if the table is missing. */
function cm_unread_count(mysqli $conn): int
{
    try {
        $res = $conn->query("SELECT COUNT(*) FROM contact_messages WHERE status = 'new'");
        return $res ? (int) $res->fetch_row()[0] : 0;
    } catch (Throwable $e) {
        return 0;
    }
}

/** One message with the name of the admin who replied. */
function cm_load(mysqli $conn, int $id): ?array
{
    $stmt = $conn->prepare(
        "SELECT m.*, NULLIF(TRIM(CONCAT_WS(' ', u.first_name, u.last_name)), '') AS replied_by_name
           FROM contact_messages m
           LEFT JOIN users u ON u.user_id = m.replied_by
          WHERE m.id = ?"
    );
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

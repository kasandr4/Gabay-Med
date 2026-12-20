<?php
// includes/registration.php
//
// Sign-up verification (2026-10-14, 058_signup_verification.sql) - shared by
// register.php (the form), register-verify.php (SMS / email code + waiting
// screen), login.php (why a pending sign-up can't sign in yet) and the front
// desk's staff/id-verification*.php + staff/id-file.php.
//
// Create Account saves a SIGN-UP REQUEST, not an account:
//   email_pending -> the 6-digit code was sent, not entered yet (by SMS when
//                    the admin's SMS switch is on, by email when it's off -
//                    2026-12-08, otp_channel() in includes/sms.php)
//   id_pending    -> code verified; waiting for the front desk to check the ID
//   approved      -> the account was created (user_id) or a walk-in record linked
//   rejected      -> the front desk said why (reject_reason, emailed)
// A request that never verifies its email is deleted after 24 hours; the ID
// files of approved / rejected ones are deleted after 30 days.
//
// Profile photo (2026-12-05, sql/profile_photos_2026-12-05.sql): the sign-up
// also has a selfie (selfie_path, in uploads/profile_photos/). On approval it
// is COPIED to the account's profile photo (includes/profile_photos.php).
// The 30-day cleanup does NOT delete the selfie of an approved sign-up - only
// its ID scans. A rejected sign-up's selfie is deleted with its ID scans (the
// face of someone who never became a patient isn't kept), and an unverified
// one's with its row.
//
// Privacy Notice + Terms of Use (2026-12-06, sql/terms_consent_2026-12-06.sql):
// register.php saves when the box was ticked (terms_accepted_at); on approval
// it is copied to users.terms_accepted_at - for a linked walk-in record too,
// since the person agreed when they signed up online.

require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/profile_photos.php';
require_once __DIR__ . '/sms.php';
// PhilHealth (2026-12-08, sql/philhealth_verification_2026-12-08.sql,
// includes/philhealth.php): its own required item, NOT a Valid ID type
// ("PhilHealth ID" left REG_ID_TYPES; old sign-ups that used it still show
// its label). The sign-up keeps the PIN (12 digits), the document type
// (card = front + back, mdr = one page) and the files, in uploads/valid_ids/
// with the ID scans and deleted with them 30 days after the decision.
// Approving copies the PIN to the account as "verified" (by, at).
require_once __DIR__ . '/philhealth.php';

const REG_CODE_MINUTES = 10;
const REG_CODE_MAX_WRONG = 5;
const REG_CODE_MAX_SENDS = 5;           // codes per request
const REG_CODE_RESEND_SECONDS = 60;     // wait between codes
const REG_UNVERIFIED_HOURS = 24;
const REG_KEEP_ID_DAYS = 30;
const REG_ID_MAX_BYTES = 5 * 1024 * 1024;
const REG_ID_DIR = __DIR__ . '/../uploads/valid_ids';

// Accepted government IDs with a photo (PhilSys first - the national ID).
// key => [label, can verify a priority lane]
const REG_ID_TYPES = [
    'philsys'    => ['PhilSys National ID / ePhilID', null],
    'passport'   => ['Passport', null],
    'drivers'    => ["Driver's License", null],
    'umid'       => ['UMID', null],
    'sss'        => ['SSS ID', null],
    'gsis'       => ['GSIS e-Card', null],
    'prc'        => ['PRC ID', null],
    'postal'     => ['Postal ID', null],
    'voters'     => ["Voter's ID / Voter's Certification", null],
    'senior'     => ['Senior Citizen ID', 'senior'],
    'pwd'        => ['PWD ID', 'pwd'],
    'tin'        => ['TIN ID', null],
    'barangay'   => ['Barangay ID / Certification', null],
];

const REG_REJECT_REASONS = [
    'blurry'   => 'Photo is blurry / unreadable',
    'mismatch' => "Name, date of birth or sex doesn't match the ID",
    'expired'  => 'ID is expired',
    'notid'    => 'Not an accepted government ID',
    'partial'  => "The whole ID isn't shown (cut off or covered)",
    'photo'    => 'Photo does not match the ID',
    'philhealth' => "PhilHealth document unclear / number doesn't match",
    'other'    => 'Other reason',
];

// Valid ID number (2026-12-08): 4-30 letters, digits or dashes.
const REG_ID_NUMBER_PATTERN = '/^[A-Za-z0-9-]{4,30}$/';
// Types no longer offered, still shown for old sign-ups.
const REG_ID_LEGACY_LABELS = ['philhealth' => 'PhilHealth ID'];

const REG_STATUS = [
    'email_pending' => ['Email not verified', 'gray'],
    'id_pending'    => ['Waiting', 'warn'],
    'approved'      => ['Approved', 'ok'],
    'rejected'      => ['Rejected', 'bad'],
];

function reg_id_label(?string $type): string
{
    return REG_ID_TYPES[$type ?? ''][0] ?? REG_ID_LEGACY_LABELS[$type ?? ''] ?? (string) $type;
}

/** "juan@gmail.com" -> "ju•••@gmail.com" for screens shown before sign-in. */
function reg_mask_email(string $email): string
{
    return otp_mask_email($email);
}

/** The site's own address, for links in emails (http://localhost/GabayMed/). */
function reg_base_url(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    // Called from staff/... too: the site root is one level up.
    if (preg_match('#/(staff|admin|patient|doctor|pharmacist|laboratory)$#', $dir)) {
        $dir = substr($dir, 0, strrpos($dir, '/'));
    }
    return ($https ? 'https' : 'http') . '://' . $host . $dir . '/';
}

/**
 * Deletes what should no longer be kept: unverified requests older than 24
 * hours (row + files), and the ID files of decided requests older than 30
 * days (the row stays as the record of the decision). Cheap; run on each
 * visit of the sign-up and front desk pages.
 */
function reg_cleanup(mysqli $conn): void
{
    $res = $conn->query(
        "SELECT request_id, id_front_path, id_back_path, philhealth_front_path, philhealth_back_path, selfie_path FROM registration_requests
         WHERE status = 'email_pending' AND created_at < NOW() - INTERVAL " . REG_UNVERIFIED_HOURS . " HOUR"
    );
    while ($res && ($r = $res->fetch_assoc())) {
        reg_delete_files($r);
        pp_delete_file($r['selfie_path']);
        $conn->query("DELETE FROM registration_requests WHERE request_id = " . (int) $r['request_id']);
    }
    $res = $conn->query(
        "SELECT request_id, status, id_front_path, id_back_path, philhealth_front_path, philhealth_back_path, selfie_path FROM registration_requests
         WHERE status IN ('approved','rejected') AND id_files_deleted_at IS NULL AND reviewed_at < NOW() - INTERVAL " . REG_KEEP_ID_DAYS . " DAY"
    );
    while ($res && ($r = $res->fetch_assoc())) {
        reg_delete_files($r);
        // The selfie stays for an approved sign-up (it is the profile photo's
        // source); a rejected one's is deleted with the ID scans.
        $selfieSql = '';
        if ($r['status'] === 'rejected') {
            pp_delete_file($r['selfie_path']);
            $selfieSql = ', selfie_path = NULL';
        }
        $conn->query("UPDATE registration_requests SET id_front_path = NULL, id_back_path = NULL, philhealth_front_path = NULL, philhealth_back_path = NULL{$selfieSql}, id_files_deleted_at = NOW() WHERE request_id = " . (int) $r['request_id']);
    }
    // PhilHealth documents sent from My Profile: same 30 days after the decision.
    ph_cleanup_user_files($conn, REG_ID_DIR, REG_KEEP_ID_DAYS);
}

/** Deletes the ID scans and PhilHealth documents named in $r (missing keys are skipped). */
function reg_delete_files(array $r): void
{
    foreach (['id_front_path', 'id_back_path', 'philhealth_front_path', 'philhealth_back_path'] as $k) {
        if (!empty($r[$k])) {
            $path = REG_ID_DIR . '/' . basename($r[$k]);
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }
}

/**
 * Checks and stores one uploaded ID file. Returns [stored name, mime] or a
 * string error. The type is read from the file's content (not its name):
 * only JPG, PNG and PDF are kept.
 * $doc (2026-12-08): what the file is of, for the messages - "your ID",
 * "your PhilHealth ID card", "your MDR". PhilHealth documents use the same
 * checks and folder.
 */
function reg_store_id_file(?array $file, bool $required, string $which, string $doc = 'your ID')
{
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return $required ? "Upload a photo or scan of the {$which} of {$doc}." : null;
    }
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || $file['size'] > REG_ID_MAX_BYTES) {
        return "The {$which} of {$doc} is too large - up to 5 MB.";
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        return "The {$which} of {$doc} couldn't be uploaded. Please try again.";
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'][$mime] ?? null;
    if ($ext === null) {
        return "The {$which} of {$doc} must be a JPG, PNG or PDF file.";
    }
    if ($ext !== 'pdf' && @getimagesize($file['tmp_name']) === false) {
        return "The {$which} of {$doc} isn't a readable picture.";
    }
    if (!is_dir(REG_ID_DIR)) {
        @mkdir(REG_ID_DIR, 0775, true);
    }
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], REG_ID_DIR . '/' . $name)) {
        return "The {$which} of {$doc} couldn't be saved. Please try again.";
    }
    return [$name, $mime];
}

/** Is this username / email / mobile number held by a sign-up still in progress? */
function reg_pending_holds(mysqli $conn, string $column, string $value, int $exceptRequestId = 0): bool
{
    if (!in_array($column, ['username', 'email', 'phone_number'], true) || $value === '') {
        return false;
    }
    $stmt = $conn->prepare(
        "SELECT 1 FROM registration_requests
         WHERE {$column} = ? AND request_id <> ? AND status IN ('email_pending','id_pending')
           AND (status = 'id_pending' OR created_at >= NOW() - INTERVAL " . REG_UNVERIFIED_HOURS . " HOUR) LIMIT 1"
    );
    $stmt->bind_param('si', $value, $exceptRequestId);
    $stmt->execute();
    $held = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    return $held;
}

function reg_load(mysqli $conn, int $requestId): ?array
{
    $stmt = $conn->prepare("SELECT * FROM registration_requests WHERE request_id = ?");
    $stmt->bind_param('i', $requestId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/**
 * Makes a new code, saves its hash and sends it by ONE channel (2026-12-08):
 * $channel ?? otp_channel() - SMS when the admin's SMS switch is on, email
 * when it's off. Returns:
 *   ['status' => 'sent' | 'failed' | 'refused', 'channel' => 'sms' | 'email',
 *    'to' => masked destination, 'error' => message, 'dev_code' => string]
 * 'refused' = nothing was sent (too many codes / wait for the cooldown).
 * $skipCooldown: "Send the code by email instead" right after a failed SMS
 * (the failed text didn't reach anyone, so no need to wait a minute).
 * The email_code_* columns hold the code whichever channel carried it.
 */
function reg_send_code(mysqli $conn, array $req, ?string $channel = null, bool $skipCooldown = false): array
{
    $channel = $channel ?? otp_channel($conn);
    $to = ['phone' => (string) $req['phone_number'], 'email' => (string) $req['email'], 'name' => (string) $req['first_name']];
    $refused = fn(string $msg) => ['status' => 'refused', 'channel' => $channel, 'to' => otp_mask($channel, $to), 'error' => $msg, 'dev_code' => ''];
    if ((int) $req['email_codes_sent'] >= REG_CODE_MAX_SENDS) {
        return $refused('Too many codes were sent for this sign-up. Please sign up again.');
    }
    if (!$skipCooldown && $req['email_code_sent_at'] && strtotime($req['email_code_sent_at']) > time() - REG_CODE_RESEND_SECONDS) {
        $wait = REG_CODE_RESEND_SECONDS - (time() - strtotime($req['email_code_sent_at']));
        return $refused("Please wait {$wait} seconds before asking for another code.");
    }
    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $hash = password_hash($code, PASSWORD_BCRYPT);
    $minutes = REG_CODE_MINUTES;
    $stmt = $conn->prepare(
        "UPDATE registration_requests SET email_code_hash = ?, email_code_expires_at = NOW() + INTERVAL {$minutes} MINUTE,
                email_code_wrong = 0, email_codes_sent = email_codes_sent + 1, email_code_sent_at = NOW()
         WHERE request_id = ? AND status = 'email_pending'"
    );
    $id = (int) $req['request_id'];
    $stmt->bind_param('si', $hash, $id);
    $stmt->execute();
    $stmt->close();

    $name = htmlspecialchars($req['first_name']);
    $body = "<p>Hi {$name},</p>"
        . "<p>Your code to verify your GabayMed sign-up is:</p>"
        . "<p style=\"font-size:30px;font-weight:bold;letter-spacing:6px;font-family:monospace;\">{$code}</p>"
        . "<p>It expires in {$minutes} minutes. After this, the OMCDH front desk will check the ID you uploaded, and we'll email you when your account is ready.</p>"
        . "<p>If you didn't sign up for GabayMed, you can ignore this email.</p>"
        . "<p>- GabayMed, Oriental Mindoro Central District Hospital</p>";

    return otp_deliver($conn, $channel, $to, $code, [
        'purpose' => 'signup',
        'what'    => 'sign-up',
        'minutes' => $minutes,
        'subject' => 'Your GabayMed sign-up code',
        'html'    => $body,
    ]);
}

/**
 * Checks a typed code. Returns '' when verified (the request moves to
 * id_pending and gets its REG-YYYY-#### number), or the message to show.
 */
function reg_check_code(mysqli $conn, array $req, string $code): string
{
    $id = (int) $req['request_id'];
    if ($req['status'] !== 'email_pending') {
        return '';
    }
    if (!$req['email_code_hash'] || !$req['email_code_expires_at'] || strtotime($req['email_code_expires_at']) < time()) {
        return 'That code has expired. Ask for a new one below.';
    }
    if ((int) $req['email_code_wrong'] >= REG_CODE_MAX_WRONG) {
        return 'Too many wrong codes. Ask for a new one below.';
    }
    if (!preg_match('/^\d{6}$/', $code) || !password_verify($code, $req['email_code_hash'])) {
        $conn->query("UPDATE registration_requests SET email_code_wrong = email_code_wrong + 1 WHERE request_id = {$id}");
        $left = REG_CODE_MAX_WRONG - (int) $req['email_code_wrong'] - 1;
        return $left > 0 ? "Wrong code - {$left} " . ($left === 1 ? 'try' : 'tries') . ' left.' : 'Too many wrong codes. Ask for a new one below.';
    }
    $conn->begin_transaction();
    $year = date('Y');
    $n = 1 + (int) $conn->query("SELECT COUNT(*) FROM registration_requests WHERE request_no LIKE 'REG-{$year}-%' FOR UPDATE")->fetch_row()[0];
    $no = sprintf('REG-%s-%04d', $year, $n);
    while ($conn->query("SELECT 1 FROM registration_requests WHERE request_no = '{$no}'")->fetch_row()) {
        $no = sprintf('REG-%s-%04d', $year, ++$n);
    }
    $stmt = $conn->prepare(
        "UPDATE registration_requests SET status = 'id_pending', email_verified_at = NOW(), email_code_hash = NULL, request_no = ?
         WHERE request_id = ? AND status = 'email_pending'"
    );
    $stmt->bind_param('si', $no, $id);
    $stmt->execute();
    $stmt->close();
    $conn->commit();

    // Tell the front desk there's an ID to check.
    require_once __DIR__ . '/notifications.php';
    $who = trim($req['first_name'] . ' ' . $req['last_name']);
    $fd = $conn->query("SELECT user_id FROM users WHERE role = 'staff' AND staff_type = 'front_desk' AND is_active = 1");
    while ($fd && ($r = $fd->fetch_row())) {
        create_notification($conn, (int) $r[0], "{$no}: {$who} signed up online - please check their valid ID.", 'id-verification.php?id=' . $id, 'info');
    }
    return '';
}

/**
 * The front desk approves: create the account, or link the walk-in record
 * with the same mobile number (as register.php did before 2026-10-14).
 * Returns ['ok' => bool, 'error' => string, 'linked' => bool, 'user_id' => int].
 */
function reg_approve(mysqli $conn, int $requestId, int $staffId, bool $verifyPriority): array
{
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("SELECT * FROM registration_requests WHERE request_id = ? FOR UPDATE");
        $stmt->bind_param('i', $requestId);
        $stmt->execute();
        $r = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$r || $r['status'] !== 'id_pending') {
            throw new RuntimeException('This sign-up is no longer waiting for an ID check.');
        }
        // Checked again: something may have been taken since they signed up.
        $stmt = $conn->prepare("SELECT user_id, account_status FROM users WHERE phone_number = ? LIMIT 1");
        $stmt->bind_param('s', $r['phone_number']);
        $stmt->execute();
        $byPhone = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $guestId = null;
        if ($byPhone) {
            if ($byPhone['account_status'] !== 'guest') {
                throw new RuntimeException('An account with this mobile number was created in the meantime - reject this sign-up ("Other reason") and tell them to sign in instead.');
            }
            $guestId = (int) $byPhone['user_id'];
        }
        $except = $guestId ?? 0;
        foreach (['username' => 'username', 'email' => 'email'] as $col => $label) {
            $stmt = $conn->prepare("SELECT 1 FROM users WHERE {$col} = ? AND user_id <> ? LIMIT 1");
            $stmt->bind_param('si', $r[$col], $except);
            $stmt->execute();
            $taken = (bool) $stmt->get_result()->fetch_row();
            $stmt->close();
            if ($taken) {
                throw new RuntimeException("The {$label} \"{$r[$col]}\" was taken by another account in the meantime - reject this sign-up (\"Other reason\") so they can sign up with another one.");
            }
        }
        $lane = $verifyPriority ? (REG_ID_TYPES[$r['id_type']][1] ?? null) : null;

        // PhilHealth (2026-12-08): saved as 12 digits; "verified" when the
        // sign-up had its card / MDR (the front desk ticked "PhilHealth number
        // matches" to get here). Checked again: another record may have the
        // number by now (never says whose).
        if (ph_valid($r['philhealth_id'])) {
            $r['philhealth_id'] = ph_digits($r['philhealth_id']);
            if (ph_taken($conn, $r['philhealth_id'], $except, $requestId)) {
                throw new RuntimeException('This PhilHealth number is now on another patient record. Check the card / MDR; use "Correct number" if it was mistyped, or reject ("PhilHealth document unclear / number doesn\'t match").');
            }
        }
        $phVerified = ph_valid($r['philhealth_id']) && !empty($r['philhealth_doc_type']);

        if ($guestId !== null) {
            // Linked: the walk-in record keeps its name as the front desk
            // entered it; only empty fields are filled from the sign-up.
            $stmt = $conn->prepare(
                "UPDATE users SET password = ?, username = ?,
                        middle_name = COALESCE(middle_name, ?), email = COALESCE(email, ?), birthdate = COALESCE(birthdate, ?),
                        philhealth_id = COALESCE(philhealth_id, ?), sex = COALESCE(sex, ?), address = COALESCE(address, ?),
                        address_street = COALESCE(address_street, ?), address_barangay = COALESCE(address_barangay, ?),
                        address_city = COALESCE(address_city, ?), address_province = COALESCE(address_province, ?),
                        address_region = COALESCE(address_region, ?), address_postal_code = COALESCE(address_postal_code, ?),
                        address_psgc_code = COALESCE(address_psgc_code, ?), terms_accepted_at = ?, account_status = 'active'
                 WHERE user_id = ? AND account_status = 'guest'"
            );
            $stmt->bind_param(
                'ssssssssssssssssi',
                $r['password_hash'],
                $r['username'],
                $r['middle_name'],
                $r['email'],
                $r['birthdate'],
                $r['philhealth_id'],
                $r['sex'],
                $r['address'],
                $r['address_street'],
                $r['address_barangay'],
                $r['address_city'],
                $r['address_province'],
                $r['address_region'],
                $r['address_postal_code'],
                $r['address_psgc_code'],
                $r['terms_accepted_at'],
                $guestId
            );
            $stmt->execute();
            if ($stmt->affected_rows !== 1) {
                throw new RuntimeException('That walk-in record was just changed elsewhere. Please try again.');
            }
            $stmt->close();
            $userId = $guestId;
        } else {
            $stmt = $conn->prepare(
                "INSERT INTO users (role, username, phone_number, password, email, first_name, middle_name, last_name, birthdate, philhealth_id, sex, address,
                                    address_street, address_barangay, address_city, address_province, address_region, address_postal_code, address_psgc_code, terms_accepted_at, priority_type)
                 VALUES ('patient', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'regular')"
            );
            $stmt->bind_param(
                'sssssssssssssssssss',
                $r['username'],
                $r['phone_number'],
                $r['password_hash'],
                $r['email'],
                $r['first_name'],
                $r['middle_name'],
                $r['last_name'],
                $r['birthdate'],
                $r['philhealth_id'],
                $r['sex'],
                $r['address'],
                $r['address_street'],
                $r['address_barangay'],
                $r['address_city'],
                $r['address_province'],
                $r['address_region'],
                $r['address_postal_code'],
                $r['address_psgc_code'],
                $r['terms_accepted_at']
            );
            $stmt->execute();
            $userId = (int) $stmt->insert_id;
            $stmt->close();
        }
        // PhilHealth answer (2026-12-20): a number on the new record means
        // has_pin; otherwise the sign-up's answer (an older sign-up without
        // one keeps what a walk-in record already had).
        $phAnswer = ph_membership_posted($r['philhealth_membership'] ?? '');
        $stmt = $conn->prepare(
            "UPDATE users SET philhealth_membership = IF(philhealth_id IS NOT NULL AND TRIM(philhealth_id) <> '', 'has_pin', COALESCE(NULLIF(?, ''), philhealth_membership))
             WHERE user_id = ?"
        );
        $stmt->bind_param('si', $phAnswer, $userId);
        $stmt->execute();
        $stmt->close();
        if ($phVerified) {
            // Also over a walk-in record's older number: this one was just
            // checked against the document.
            $stmt = $conn->prepare(
                "UPDATE users SET philhealth_id = ?, philhealth_status = 'verified', philhealth_verified_by = ?, philhealth_verified_at = NOW() WHERE user_id = ?"
            );
            $stmt->bind_param('sii', $r['philhealth_id'], $staffId, $userId);
            $stmt->execute();
            $stmt->close();
            $stmt = $conn->prepare("UPDATE registration_requests SET philhealth_id = ?, philhealth_status = 'verified', philhealth_verified_by = ?, philhealth_verified_at = NOW() WHERE request_id = ?");
            $stmt->bind_param('sii', $r['philhealth_id'], $staffId, $requestId);
            $stmt->execute();
            $stmt->close();
        }
        if ($lane !== null) {
            $stmt = $conn->prepare(
                "UPDATE users SET priority_type = ?, priority_status = 'verified', priority_id_number = ?, priority_verified_by = ?, priority_verified_at = NOW() WHERE user_id = ?"
            );
            $stmt->bind_param('ssii', $lane, $r['id_number'], $staffId, $userId);
            $stmt->execute();
            $stmt->close();
        }
        $pv = $lane !== null ? 1 : 0;
        $stmt = $conn->prepare(
            "UPDATE registration_requests SET status = 'approved', reviewed_by = ?, reviewed_at = NOW(), user_id = ?, guest_user_id = ?, priority_verified = ?, password_hash = '' WHERE request_id = ?"
        );
        $stmt->bind_param('iiiii', $staffId, $userId, $guestId, $pv, $requestId);
        $stmt->execute();
        $stmt->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        $msg = ($e instanceof RuntimeException && !($e instanceof mysqli_sql_exception)) ? $e->getMessage() : 'Could not create the account. Please try again.';
        if ($e instanceof mysqli_sql_exception && $e->getCode() === 1062) {
            $msg = 'The username, email or mobile number was taken by another account in the meantime - reject this sign-up ("Other reason") so they can sign up again.';
        }
        return ['ok' => false, 'error' => $msg, 'linked' => false, 'user_id' => 0];
    }

    // Profile photo (2026-12-05): the selfie the front desk just compared
    // with the ID becomes the account's photo. A copy, so the account keeps
    // its own file whatever happens to the sign-up request.
    if (!empty($r['selfie_path'])) {
        $copy = pp_copy_file($r['selfie_path']);
        if ($copy !== null) {
            pp_set_photo($conn, $userId, $copy, $staffId, 'signup');
        }
    }

    $name = htmlspecialchars($r['first_name']);
    $login = htmlspecialchars(reg_base_url() . 'login.php');
    $body = "<p>Hi {$name},</p>"
        . "<p>The OMCDH front desk has checked your ID - your GabayMed patient account is ready.</p>"
        . "<p>Sign in with your username <b>" . htmlspecialchars($r['username']) . "</b> or this email address.</p>"
        . ($guestId !== null ? "<p>We found your existing hospital record (same mobile number) and connected it to your online account.</p>" : '')
        . ($lane !== null ? "<p>Your " . ($lane === 'senior' ? 'Senior Citizen' : 'PWD') . " classification was verified from your ID too.</p>" : '')
        . "<p><a href=\"{$login}\" style=\"display:inline-block;background:#0B8FAC;color:#fff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:bold;\">Sign in to GabayMed</a></p>"
        . "<p>- GabayMed, Oriental Mindoro Central District Hospital</p>";
    send_email($r['email'], $r['first_name'], 'Your GabayMed account is ready', $body);
    return ['ok' => true, 'error' => '', 'linked' => $guestId !== null, 'user_id' => $userId, 'request' => $r, 'philhealth_verified' => $phVerified];
}

/** The front desk rejects with a reason (emailed). */
function reg_reject(mysqli $conn, int $requestId, int $staffId, string $reasonKey, string $note): array
{
    if (!isset(REG_REJECT_REASONS[$reasonKey])) {
        return ['ok' => false, 'error' => 'Choose a reason.'];
    }
    $note = trim(mb_substr($note, 0, 180));
    if ($reasonKey === 'other' && $note === '') {
        return ['ok' => false, 'error' => 'Type the reason for "Other reason".'];
    }
    $reason = $reasonKey === 'other' ? $note : REG_REJECT_REASONS[$reasonKey] . ($note !== '' ? ' - ' . $note : '');
    $r = reg_load($conn, $requestId);
    if (!$r || $r['status'] !== 'id_pending') {
        return ['ok' => false, 'error' => 'This sign-up is no longer waiting for an ID check.'];
    }
    $stmt = $conn->prepare(
        "UPDATE registration_requests SET status = 'rejected', reviewed_by = ?, reviewed_at = NOW(), reject_reason = ?, password_hash = '' WHERE request_id = ? AND status = 'id_pending'"
    );
    $stmt->bind_param('isi', $staffId, $reason, $requestId);
    $stmt->execute();
    $done = $stmt->affected_rows === 1;
    $stmt->close();
    if (!$done) {
        return ['ok' => false, 'error' => 'This sign-up is no longer waiting for an ID check.'];
    }
    $name = htmlspecialchars($r['first_name']);
    $again = htmlspecialchars(reg_base_url() . 'register.php');
    $body = "<p>Hi {$name},</p>"
        . "<p>We couldn't approve your GabayMed sign-up request <b>" . htmlspecialchars((string) $r['request_no']) . "</b>:</p>"
        . "<p style=\"background:#fff7ed;border:1px solid #fed7aa;border-radius:8px;padding:10px 12px;color:#7c2d12;\">" . htmlspecialchars($reason) . "</p>"
        . "<p>Please <a href=\"{$again}\">sign up again</a> with a clear photo of a valid government ID. Your username and email can be used again.</p>"
        . "<p>- GabayMed, Oriental Mindoro Central District Hospital</p>";
    send_email($r['email'], $r['first_name'], "We couldn't confirm your ID", $body);
    return ['ok' => true, 'error' => '', 'request' => $r, 'reason' => $reason];
}

/**
 * For login.php: a sign-up still in progress for this username / email whose
 * password matches. Returns the message to show, or null.
 */
function reg_login_message(mysqli $conn, string $identifier, string $password): ?string
{
    $isEmail = strpos($identifier, '@') !== false;
    $col = $isEmail ? 'email' : 'username';
    $value = $isEmail ? trim($identifier) : strtolower(trim($identifier));
    $stmt = $conn->prepare(
        "SELECT request_id, request_no, status, password_hash FROM registration_requests
         WHERE {$col} = ? AND status IN ('email_pending','id_pending') ORDER BY request_id DESC LIMIT 1"
    );
    $stmt->bind_param('s', $value);
    $stmt->execute();
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$r || $r['password_hash'] === '' || !password_verify($password, $r['password_hash'])) {
        return null;
    }
    if ($r['status'] === 'email_pending') {
        $_SESSION['reg_request_id'] = (int) $r['request_id'];
        return 'email_pending';
    }
    return "Your sign-up is still waiting for the front desk to check your ID (request {$r['request_no']}). We'll email you as soon as your account is ready.";
}

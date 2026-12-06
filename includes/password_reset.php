<?php
// includes/password_reset.php
// Small helpers shared by forgot-password.php (step 1: send the code) and
// reset-password.php (step 2: enter the code + new password).

const RESET_CODE_MINUTES = 10;
const RESET_MAX_REQUESTS_PER_HOUR = 5;
const RESET_MAX_WRONG_GUESSES = 5;

/**
 * Finds the active, password-holding account the person typed: an email if it
 * contains "@", otherwise the username (the login ID since 2026-09-27, same
 * lowercase rule as sign-in) - and, failing that, a mobile number in any
 * PH format (0917..., +63917...). Returns user_id, role, first_name, email,
 * phone_number - or null.
 *
 * (2026-12-06: it used to treat everything without "@" as a mobile number,
 * so typing a username - what the page asks for - never matched.)
 */
function find_resettable_user(mysqli $conn, string $identifier): ?array
{
    $identifier = trim($identifier);
    if ($identifier === '') {
        return null;
    }
    $lookups = strpos($identifier, '@') !== false
        ? [['email', $identifier]]
        : [['username', strtolower($identifier)]];
    if (strpos($identifier, '@') === false) {
        $digits = preg_replace('/\D/', '', $identifier);
        if (preg_match('/^(?:63|0)?(9\d{9})$/', $digits, $m)) {
            $lookups[] = ['phone_number', '+63' . $m[1]];
        }
    }
    foreach ($lookups as [$column, $value]) {
        $stmt = $conn->prepare(
            "SELECT user_id, role, first_name, email, phone_number FROM users
             WHERE {$column} = ? AND is_active = 1 AND account_status = 'active' AND password IS NOT NULL
             LIMIT 1"
        );
        $stmt->bind_param("s", $value);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($user) {
            return $user;
        }
    }
    return null;
}

/**
 * Same password rules as register.php. Returns the list of unmet requirements
 * (empty array = password is fine).
 */
function password_rule_issues(string $password): array
{
    $issues = [];
    if (strlen($password) < 8) {
        $issues[] = "at least 8 characters";
    }
    if (strlen($password) > 72) { // password hashing only uses the first 72 (2026-10-17)
        $issues[] = "no more than 72 characters";
    }
    if (!preg_match('/[A-Z]/', $password)) {
        $issues[] = "one uppercase letter";
    }
    if (!preg_match('/[0-9]/', $password)) {
        $issues[] = "one number";
    }
    if (!preg_match('/[^a-zA-Z0-9]/', $password)) {
        $issues[] = "one special character (e.g. @, #, !)";
    }
    return $issues;
}

// ---- Temporary passwords (User Management, 2026-12-05) ------------------
// Add User and Reset Password give the account a temporary password the
// admin hands over once; the user must replace it at first sign-in
// (users.must_change_password, change-password.php).
const TEMP_PASSWORD_LENGTH = 12;
// No look-alike characters: no 0/O/o, no 1/l/I. Symbols avoid quotes,
// backslashes and spaces so the password is easy to read out and type.
const TEMP_PASSWORD_UPPER  = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
const TEMP_PASSWORD_LOWER  = 'abcdefghijkmnpqrstuvwxyz';
const TEMP_PASSWORD_DIGITS = '23456789';
const TEMP_PASSWORD_SYMBOLS = '!@#$%&*?+=';

/** A random whole number 0..$n-1 from random_bytes (rejection sampling, no modulo bias; $n <= 256). */
function temp_password_index(int $n): int
{
    $limit = 256 - (256 % $n);
    do {
        $byte = ord(random_bytes(1));
    } while ($byte >= $limit);
    return $byte % $n;
}

/** One random character of $set. */
function temp_password_pick(string $set): string
{
    return $set[temp_password_index(strlen($set))];
}

/**
 * A strong temporary password: TEMP_PASSWORD_LENGTH characters with at least
 * one upper-case letter, one lower-case letter, one number and one symbol,
 * from the look-alike-free sets above, shuffled with random_bytes. Always
 * passes password_rule_issues().
 */
function generate_temp_password(int $length = TEMP_PASSWORD_LENGTH): string
{
    $length = max(8, $length);
    $all = TEMP_PASSWORD_UPPER . TEMP_PASSWORD_LOWER . TEMP_PASSWORD_DIGITS . TEMP_PASSWORD_SYMBOLS;
    $chars = [
        temp_password_pick(TEMP_PASSWORD_UPPER),
        temp_password_pick(TEMP_PASSWORD_LOWER),
        temp_password_pick(TEMP_PASSWORD_DIGITS),
        temp_password_pick(TEMP_PASSWORD_SYMBOLS),
    ];
    while (count($chars) < $length) {
        $chars[] = temp_password_pick($all);
    }
    // Fisher-Yates shuffle with random_bytes, so the four required
    // characters aren't always at the front.
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = temp_password_index($i + 1);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }
    return implode('', $chars);
}

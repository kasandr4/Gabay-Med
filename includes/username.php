<?php
// includes/username.php
//
// Usernames (2026-09-27, panel revision "username or email, not mobile
// no."). Login is by USERNAME or EMAIL in one box; the mobile number stays
// on the account (walk-in guests are still linked to their online account
// by it in register.php) but is no longer a way to sign in.
//
// Column: users.username - varchar(30), UNIQUE, NULL for walk-in guests
// until they register (see 040_usernames.sql). The table collation is
// case-insensitive, and every username is stored lowercase anyway, so
// "SaylaM" and "saylam" can never both exist.
//
// Rules (username_rule_error): 4-30 characters, starts with a letter,
// then letters, numbers, dots or underscores. No "@", so a username can
// never be mistaken for an email in the login box.
//
// Formats used by the system (the user or admin can pick their own):
//   patients - firstname.lastname  (matheresa.deleon, juan.delacruz2)
//   staff    - account type + number, in creation order:
//              admin_01, doctor_01, pharmacist_01, laboratory_01,
//              frontdesk_01, inventory_01

const USERNAME_MIN = 4;
const USERNAME_MAX = 30;

/** Lowercased and trimmed - how every username is stored and compared. */
function username_normalize(string $username): string
{
    return strtolower(trim($username));
}

/** null when valid, otherwise a message for the form. Expects a normalized username. */
function username_rule_error(string $username): ?string
{
    if ($username === '') {
        return 'Username is required.';
    }
    if (strlen($username) < USERNAME_MIN || strlen($username) > USERNAME_MAX) {
        return 'Username must be ' . USERNAME_MIN . ' to ' . USERNAME_MAX . ' characters long.';
    }
    if (!preg_match('/^[a-z][a-z0-9._]*$/', $username)) {
        return 'Username must start with a letter and use only letters, numbers, dots (.) or underscores (_).';
    }
    return null;
}

/** Is this username used by any account other than $excludeUserId? */
function username_taken(mysqli $conn, string $username, int $excludeUserId = 0): bool
{
    $stmt = $conn->prepare("SELECT 1 FROM users WHERE username = ? AND user_id <> ? LIMIT 1");
    $stmt->bind_param('si', $username, $excludeUserId);
    $stmt->execute();
    $taken = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    return $taken;
}

/** Letters and digits only, lowercase ("Ma. Theresa" -> "matheresa", "Peña" -> "pena"). */
function username_slug(string $text): string
{
    $map = ['ñ' => 'n', 'Ñ' => 'n', 'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u'];
    $text = strtr($text, $map);
    return preg_replace('/[^a-z0-9]/', '', strtolower($text));
}

/**
 * firstname.lastname that no other account has yet. A taken name gets a
 * number (juan.delacruz2, juan.delacruz3 ...). Always passes the rules.
 */
function username_for_patient(mysqli $conn, string $firstName, string $lastName, int $excludeUserId = 0): string
{
    $first = username_slug($firstName);
    $last = username_slug($lastName);
    if (!preg_match('/^[a-z]/', $first)) {
        $first = 'patient' . $first;
    }
    $base = $last !== '' ? "{$first}.{$last}" : $first;
    $base = substr($base, 0, USERNAME_MAX - 3);
    if (strlen($base) < USERNAME_MIN) {
        $base = str_pad($base, USERNAME_MIN, '0');
    }

    $candidate = $base;
    for ($n = 2; username_taken($conn, $candidate, $excludeUserId); $n++) {
        $candidate = $base . $n;
    }
    return $candidate;
}

/** The prefix for a staff account's username, e.g. doctor, frontdesk. */
function username_role_prefix(string $role, ?string $staffType): string
{
    if ($role === 'staff') {
        // storage_inspector -> inspector_NN (2026-10-07, 052_storage_inspector.sql)
        return $staffType === 'inventory' ? 'inventory' : ($staffType === 'storage_inspector' ? 'inspector' : 'frontdesk');
    }
    return $role;
}

/**
 * Next free <prefix>_NN for a staff account (doctor_06 when doctor_01 to
 * doctor_05 exist). Two digits, more once past 99.
 */
function username_for_staff(mysqli $conn, string $role, ?string $staffType, int $excludeUserId = 0): string
{
    $prefix = username_role_prefix($role, $staffType);
    $highest = 0;
    $like = $prefix . '\_%';
    $stmt = $conn->prepare("SELECT username FROM users WHERE username LIKE ? AND user_id <> ?");
    $stmt->bind_param('si', $like, $excludeUserId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        if (preg_match('/^' . preg_quote($prefix, '/') . '_(\d+)$/', $row['username'], $m)) {
            $highest = max($highest, (int) $m[1]);
        }
    }
    $stmt->close();

    $n = $highest + 1;
    do {
        $candidate = $prefix . '_' . str_pad((string) $n, 2, '0', STR_PAD_LEFT);
        $n++;
    } while (username_taken($conn, $candidate, $excludeUserId));
    return $candidate;
}

/**
 * The account a login attempt refers to: by email when the text has an
 * "@" (usernames can't), otherwise by username. null when nothing matches.
 */
function find_login_user(mysqli $conn, string $identifier): ?array
{
    $identifier = trim($identifier);
    if ($identifier === '') {
        return null;
    }
    $isEmail = strpos($identifier, '@') !== false;
    $column = $isEmail ? 'email' : 'username';
    $value = $isEmail ? $identifier : username_normalize($identifier);

    $stmt = $conn->prepare(
        "SELECT user_id, role, staff_type, password, first_name, last_name, is_active, account_status,
                failed_attempts, lockout_until
         FROM users WHERE {$column} = ? LIMIT 1"
    );
    $stmt->bind_param('s', $value);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $user ?: null;
}

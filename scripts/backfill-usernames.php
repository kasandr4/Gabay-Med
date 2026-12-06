<?php
// scripts/backfill-usernames.php
//
// One-time: gives every existing account that can sign in a username,
// after 040_usernames.sql added the column (2026-09-27).
//
//   patients - firstname.lastname      (matheresa.deleon, juan.delacruz2)
//   staff    - account type + number   (admin_01, doctor_01 ... doctor_05,
//              pharmacist_01, laboratory_01, frontdesk_01, inventory_01),
//              numbered in the order the accounts were created
//
// Skipped: walk-in guests (no password - they choose a username when they
// register online), the retired Provincial Capitol account (it can't sign
// in), and anyone who already has a username. Safe to run again: it only
// fills in blanks.
//
// Prints the list and saves it as scripts/usernames-<date>.csv so you can
// tell everyone their new login. Passwords are NOT changed.
//
// Usage (from the project root):
//   C:\xampp\php\php.exe scripts\backfill-usernames.php            (saves)
//   C:\xampp\php\php.exe scripts\backfill-usernames.php --dry-run  (shows only)

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require_once $root . '/config/db.php';
require_once $root . '/includes/username.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$dryRun = in_array('--dry-run', $argv, true);

$hasColumn = $conn->query("SHOW COLUMNS FROM users LIKE 'username'");
if (!$hasColumn || $hasColumn->num_rows === 0) {
    fwrite(STDERR, "The users.username column doesn't exist yet. Run 040_usernames.sql first.\n");
    exit(1);
}

$rows = $conn->query(
    "SELECT user_id, role, staff_type, first_name, last_name, email, phone_number
     FROM users
     WHERE username IS NULL
       AND account_status <> 'guest'
       AND password IS NOT NULL
       AND role <> 'capitol'
     ORDER BY (role = 'patient') ASC, role ASC, staff_type ASC, user_id ASC"
)->fetch_all(MYSQLI_ASSOC);

if (!$rows) {
    echo "Nothing to do - every account that can sign in already has a username.\n";
    exit(0);
}

$roleLabels = [
    'admin' => 'Admin',
    'doctor' => 'Doctor',
    'pharmacist' => 'Pharmacist',
    'laboratory' => 'Laboratory',
    'patient' => 'Patient',
];

$conn->begin_transaction();
$assigned = [];
try {
    $update = $conn->prepare("UPDATE users SET username = ? WHERE user_id = ? AND username IS NULL");
    foreach ($rows as $r) {
        $id = (int) $r['user_id'];
        $username = $r['role'] === 'patient'
            ? username_for_patient($conn, $r['first_name'], $r['last_name'], $id)
            : username_for_staff($conn, $r['role'], $r['staff_type'], $id);
        // Written as we go (inside the transaction) so the next generated
        // name already sees this one as taken.
        $update->bind_param('si', $username, $id);
        $update->execute();

        $type = $r['role'] === 'staff'
            ? ($r['staff_type'] === 'inventory' ? 'Staff - Inventory' : 'Staff - Front Desk')
            : ($roleLabels[$r['role']] ?? ucfirst($r['role']));
        $assigned[] = [$type, trim($r['first_name'] . ' ' . $r['last_name']), $username, $r['email'] ?: '', $r['phone_number']];
    }
    $update->close();

    if ($dryRun) {
        $conn->rollback();
    } else {
        $conn->commit();
    }
} catch (Throwable $e) {
    $conn->rollback();
    fwrite(STDERR, "FAILED - nothing was saved.\n" . $e->getMessage() . "\n");
    exit(1);
}

$fmt = "%-20s %-28s %-24s %s\n";
echo ($dryRun ? "DRY RUN - nothing saved. These usernames WOULD be assigned:\n\n" : "Usernames assigned:\n\n");
printf($fmt, 'Account type', 'Name', 'Username', 'Email (also works for sign-in)');
echo str_repeat('-', 100) . "\n";
foreach ($assigned as [$type, $name, $username, $email]) {
    printf($fmt, $type, $name, $username, $email !== '' ? $email : '-');
}
echo "\n" . count($assigned) . " account(s). Passwords were not changed.\n";

if (!$dryRun) {
    $csv = __DIR__ . '/usernames-' . date('Y-m-d') . '.csv';
    $fh = fopen($csv, 'w');
    fwrite($fh, "\xEF\xBB\xBF");
    fputcsv($fh, ['Account type', 'Name', 'Username', 'Email', 'Mobile number']);
    foreach ($assigned as $line) {
        fputcsv($fh, $line);
    }
    fclose($fh);
    echo "Saved: {$csv}\n";
    echo "This file lists everyone's login - keep it private and delete it once people have their usernames.\n";
}

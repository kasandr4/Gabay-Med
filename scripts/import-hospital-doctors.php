<?php
// scripts/import-hospital-doctors.php
//
// One-time (2026-12-08): the hospital's current 17 doctors.
// Run sql/doctors_and_anesthesiology_2026-12-08.sql FIRST (short_code
// columns + the Anesthesiology department).
//
//   * Each doctor is matched to an existing doctor account by first + last
//     name (case-insensitive). A match is UPDATED (middle name, department,
//     code) - never duplicated.
//   * Anyone not found gets a new account made the way User Management
//     makes one: the next doctor_NN username (includes/username.php), a
//     system-generated temporary password (generate_temp_password()),
//     bcrypt, must_change_password = 1. Email, mobile, sex, address and
//     PRC No. are left blank (admin fills them in later; User Management
//     shows these accounts as "Incomplete profile").
//   * New usernames + temporary passwords are written to ONE file outside
//     the project (default C:\xampp\gabaymed-new-doctors.txt), appended,
//     never to the database in plain text and never printed here.
//   * Dr. Jose Reyes (not on the hospital's list) is ARCHIVED like User
//     Management's Archive button (archived_at; past records stay), and his
//     duty days from today on are removed so he can't be booked.
//   * Every change is written to the audit log.
// Safe to run again: a second run finds everyone and changes nothing.
//
// Usage (from the project root):
//   C:\xampp\php\php.exe scripts\import-hospital-doctors.php --dry-run   (shows only)
//   C:\xampp\php\php.exe scripts\import-hospital-doctors.php             (applies)
//   --db=<name>      another database (e.g. a test copy)
//   --out=<path>     where to write the new logins (must be outside the project)

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require_once $root . '/config/db.php';
require_once $root . '/includes/username.php';
require_once $root . '/includes/password_reset.php'; // generate_temp_password()
require_once $root . '/includes/audit_log.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$dryRun = in_array('--dry-run', $argv, true);
$outFile = 'C:\\xampp\\gabaymed-new-doctors.txt';
foreach ($argv as $a) {
    if (strpos($a, '--db=') === 0) {
        $conn->select_db(substr($a, 5));
    } elseif (strpos($a, '--out=') === 0) {
        $outFile = substr($a, 6);
    }
}
$dbName = $conn->query('SELECT DATABASE()')->fetch_row()[0];

// The logins file must not be inside the project folder.
$outDir = realpath(dirname($outFile));
$projectReal = realpath($root);
if ($outDir === false) {
    fwrite(STDERR, "The folder for --out doesn't exist: " . dirname($outFile) . "\n");
    exit(1);
}
if (stripos($outDir . DIRECTORY_SEPARATOR, $projectReal . DIRECTORY_SEPARATOR) === 0) {
    fwrite(STDERR, "Refusing to write logins inside the project folder. Use --out= with a path outside it.\n");
    exit(1);
}

// [first, middle, last, department short code, doctor code]
const HOSPITAL_DOCTORS = [
    ['Jefferson', null, 'Birung', 'IM', 'JB'],
    ['Carla Emille', 'D.', 'Barbon', 'PULMO', 'CB'],
    ['Giezebel', 'H.', 'Arago', 'PEDIA', 'GA'],
    ['Benjamin Jose', 'Guillermo', 'Ligot', 'PEDIA', 'BL'],
    ['John Lloyd', null, 'Fonte', 'SURG', 'JF'],
    ['Marianne', null, 'Wandag', 'SURG', 'MW'],
    ['Jonmarc', 'F.', 'Jopson', 'SURG', 'JJ'],
    ['Ashley', 'D.', 'Dionisio', 'SURG', 'AD'],
    ['Raquel', 'P.', 'Adolfo', 'OB', 'RA'],
    ['Precila', 'M.', 'Urriquia', 'OB', 'PU'],
    ['Darrel', null, 'Fuentes', 'OB', 'DF'],
    ['Jennifer Dianne', 'B.', 'Vallejo', 'OB', 'JV'],
    ['Melvin', 'M.', 'Destacamento', 'ANES', 'MD'],
    ['Joselito', 'A.', 'Gardoce', 'ANES', 'JG'],
    ['Paul Jason', 'R.', 'Cleofas', 'ANES', 'PC'],
    ['Lotus', null, 'Argabioso', 'ANES', 'LA'],
    ['Paul', null, 'Bauson', 'ANES', 'PB'],
];
const ARCHIVE_DOCTORS = [['Jose', 'Reyes']];

// ---- Checks before anything changes ----
foreach (['departments', 'users'] as $t) {
    $has = $conn->query("SHOW COLUMNS FROM {$t} LIKE 'short_code'")->fetch_row();
    if (!$has) {
        fwrite(STDERR, "{$t}.short_code is missing. Run sql/doctors_and_anesthesiology_2026-12-08.sql first.\n");
        exit(1);
    }
}
$deptByCode = [];
foreach ($conn->query("SELECT department_id, department_name, short_code FROM departments WHERE short_code IS NOT NULL") as $d) {
    $deptByCode[$d['short_code']] = ['id' => (int) $d['department_id'], 'name' => $d['department_name']];
}
foreach (HOSPITAL_DOCTORS as $doc) {
    if (!isset($deptByCode[$doc[3]])) {
        fwrite(STDERR, "No department with short code {$doc[3]}. Run the SQL migration first.\n");
        exit(1);
    }
}
$adminRow = $conn->query("SELECT user_id FROM users WHERE role = 'admin' AND archived_at IS NULL AND is_active = 1 ORDER BY user_id LIMIT 1")->fetch_row();
if (!$adminRow) {
    fwrite(STDERR, "No active admin account to record in the audit log.\n");
    exit(1);
}
$auditUser = (int) $adminRow[0];

function find_doctor(mysqli $conn, string $first, string $last): array
{
    $stmt = $conn->prepare(
        "SELECT user_id, username, first_name, middle_name, last_name, department_id, short_code, archived_at
         FROM users WHERE role = 'doctor' AND LOWER(first_name) = LOWER(?) AND LOWER(last_name) = LOWER(?)
         ORDER BY user_id"
    );
    $stmt->bind_param('ss', $first, $last);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

echo "Database: {$dbName}" . ($dryRun ? "   (DRY RUN - nothing is changed)" : '') . "\n\n";

$plan = [];
foreach (HOSPITAL_DOCTORS as [$first, $middle, $last, $deptCode, $code]) {
    $found = find_doctor($conn, $first, $last);
    if (count($found) > 1) {
        fwrite(STDERR, "More than one doctor account is named {$first} {$last} (ids " . implode(', ', array_column($found, 'user_id')) . "). Fix that first.\n");
        exit(1);
    }
    // The code must not belong to someone else.
    $stmt = $conn->prepare("SELECT user_id FROM users WHERE short_code = ?");
    $stmt->bind_param('s', $code);
    $stmt->execute();
    $owner = $stmt->get_result()->fetch_row();
    $stmt->close();
    $ownerId = $owner ? (int) $owner[0] : null;
    if ($ownerId !== null && (!$found || $ownerId !== (int) $found[0]['user_id'])) {
        fwrite(STDERR, "Code {$code} already belongs to user #{$ownerId}. Fix that first.\n");
        exit(1);
    }
    $plan[] = ['first' => $first, 'middle' => $middle, 'last' => $last, 'dept' => $deptByCode[$deptCode], 'dept_code' => $deptCode, 'code' => $code, 'row' => $found[0] ?? null];
}

$created = [];
$changes = 0;
// Dry run: the usernames the new accounts would get, in order.
$previewNum = (int) preg_replace('/\D/', '', username_for_staff($conn, 'doctor', null));
if (!$dryRun) {
    $conn->begin_transaction();
}
try {
    foreach ($plan as $p) {
        $name = implode(' ', array_filter([$p['first'], $p['middle'], $p['last']]));
        $label = str_pad("Dr. {$name}", 38) . str_pad($p['dept_code'], 6) . $p['code'];
        $r = $p['row'];
        if ($r) {
            $diff = [];
            if ((string) $r['middle_name'] !== (string) $p['middle']) {
                $diff[] = 'middle name ' . ($r['middle_name'] ?? '(blank)') . ' -> ' . ($p['middle'] ?? '(blank)');
            }
            if ((int) $r['department_id'] !== $p['dept']['id']) {
                $diff[] = 'department -> ' . $p['dept']['name'];
            }
            if ((string) $r['short_code'] !== $p['code']) {
                $diff[] = 'code -> ' . $p['code'];
            }
            if (!$diff) {
                echo "  same     {$label}  ({$r['username']})\n";
                continue;
            }
            echo "  update   {$label}  ({$r['username']}): " . implode('; ', $diff) . "\n";
            $changes++;
            if (!$dryRun) {
                $uid = (int) $r['user_id'];
                $stmt = $conn->prepare("UPDATE users SET middle_name = ?, department_id = ?, short_code = ? WHERE user_id = ?");
                $stmt->bind_param('sisi', $p['middle'], $p['dept']['id'], $p['code'], $uid);
                $stmt->execute();
                $stmt->close();
                write_audit_log($conn, $auditUser, 'admin', 'user_updated', 'accounts', "Hospital doctor list import: {$r['username']} (Dr. {$name}) - " . implode('; ', $diff) . '.');
            }
            continue;
        }

        $changes++;
        if ($dryRun) {
            echo "  create   {$label}  (doctor_" . str_pad((string) $previewNum++, 2, '0', STR_PAD_LEFT) . ")\n";
            continue;
        }
        $temp = generate_temp_password();
        $hash = password_hash($temp, PASSWORD_BCRYPT);
        $username = username_for_staff($conn, 'doctor', null);
        $stmt = $conn->prepare(
            "INSERT INTO users
                (role, username, department_id, short_code, password, must_change_password, first_name, middle_name, last_name, status, is_active, account_status)
             VALUES ('doctor', ?, ?, ?, ?, 1, ?, ?, ?, 'active', 1, 'active')"
        );
        $stmt->bind_param('sisssss', $username, $p['dept']['id'], $p['code'], $hash, $p['first'], $p['middle'], $p['last']);
        $stmt->execute();
        $stmt->close();
        echo "  create   {$label}  ({$username})\n";
        write_audit_log($conn, $auditUser, 'admin', 'user_created', 'accounts', "Hospital doctor list import: created the Doctor account {$username} for Dr. {$name} ({$p['dept']['name']}) with a temporary password.");
        $created[] = [$username, $temp, "Dr. {$name}", $p['dept']['name'], $p['code']];
    }

    // ---- Archive doctors not on the hospital's list ----
    $today = date('Y-m-d');
    foreach (ARCHIVE_DOCTORS as [$first, $last]) {
        foreach (find_doctor($conn, $first, $last) as $r) {
            $uid = (int) $r['user_id'];
            $stmt = $conn->prepare("SELECT COUNT(*) FROM doctor_duty_days WHERE doctor_id = ? AND duty_date >= ?");
            $stmt->bind_param('is', $uid, $today);
            $stmt->execute();
            $future = (int) $stmt->get_result()->fetch_row()[0];
            $stmt->close();
            $toArchive = empty($r['archived_at']);
            if (!$toArchive && $future === 0) {
                echo "  same     Dr. {$first} {$last} ({$r['username']}) - already archived\n";
                continue;
            }
            $what = array_filter([$toArchive ? 'archive' : null, $future ? "remove {$future} duty day(s) from {$today} on" : null]);
            echo "  archive  Dr. {$first} {$last} ({$r['username']}): " . implode('; ', $what) . "\n";
            $changes++;
            if ($dryRun) {
                continue;
            }
            if ($toArchive) {
                $stmt = $conn->prepare("UPDATE users SET archived_at = NOW() WHERE user_id = ? AND archived_at IS NULL");
                $stmt->bind_param('i', $uid);
                $stmt->execute();
                $stmt->close();
                write_audit_log($conn, $auditUser, 'admin', 'user_archived', 'accounts', "Archived {$r['username']} (Dr. {$first} {$last}) - not on the hospital's doctor list (one-time import).");
            }
            if ($future) {
                $stmt = $conn->prepare("DELETE FROM doctor_duty_days WHERE doctor_id = ? AND duty_date >= ?");
                $stmt->bind_param('is', $uid, $today);
                $stmt->execute();
                $stmt->close();
                write_audit_log($conn, $auditUser, 'admin', 'duty_days_removed', 'schedule', "Removed {$future} duty day(s) of Dr. {$first} {$last} from {$today} on (account archived).");
            }
        }
    }

    // Logins are written BEFORE the commit: if the file can't be written,
    // nothing is saved (otherwise the temporary passwords would be lost).
    if (!$dryRun && $created) {
        $lines = ["GabayMed - new doctor accounts (" . date('Y-m-d H:i') . ", database {$dbName})",
            "Each must choose a new password at first sign-in. Delete this file once the logins are handed over.", ''];
        foreach ($created as [$u, $pw, $n, $dept, $code]) {
            $lines[] = str_pad($u, 12) . str_pad($pw, 18) . str_pad($code, 4) . "{$n} ({$dept})";
        }
        $lines[] = '';
        if (file_put_contents($outFile, implode(PHP_EOL, $lines) . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException("Couldn't write {$outFile}.");
        }
    }
    if (!$dryRun) {
        $conn->commit();
    }
} catch (Throwable $e) {
    if (!$dryRun) {
        $conn->rollback();
    }
    fwrite(STDERR, "\nStopped, nothing was saved: " . $e->getMessage() . "\n");
    exit(1);
}

echo "\n" . ($changes === 0 ? 'Nothing to change - already up to date.' : ($dryRun ? "{$changes} change(s) would be made." : "{$changes} change(s) saved.")) . "\n";
if ($created) {
    echo count($created) . " new login(s) written to {$outFile} (not shown here).\n";
}

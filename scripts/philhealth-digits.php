<?php
// scripts/philhealth-digits.php
// PhilHealth numbers -> 12 digits only (2026-12-08, includes/philhealth.php).
//
// users.philhealth_id and registration_requests.philhealth_id were saved as
// typed or as 12-345678901-2. From now on they hold the 12 digits only (shown
// formatted). This script strips everything that isn't a digit - but ONLY
// where the result is exactly 12 digits. Anything else is NOT changed and is
// listed (masked) so it can be fixed by hand.
// Safe to run again: rows already 12 digits are left alone.
// The status of existing numbers is not touched: they stay "not verified"
// (the migration's default) until the front desk checks the card at
// check-in ("Mark PhilHealth verified").
//
// Run sql/philhealth_verification_2026-12-08.sql first is NOT required for
// this script, but do it in that order anyway.
//
// Usage (from the project folder):
//   C:\xampp\php\php.exe scripts\philhealth-digits.php --dry-run   (shows only)
//   C:\xampp\php\php.exe scripts\philhealth-digits.php             (converts)
//   --db=<name>      another database (e.g. a test copy)

if (PHP_SAPI !== 'cli') {
    exit("Run this from the command line.\n");
}
$root = dirname(__DIR__);
require_once $root . '/config/db.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$dryRun = in_array('--dry-run', $argv, true);
foreach ($argv as $a) {
    if (strpos($a, '--db=') === 0) {
        $conn->select_db(substr($a, 5));
    }
}
$db = (string) $conn->query('SELECT DATABASE()')->fetch_row()[0];
echo "Database: {$db}" . ($dryRun ? "  (DRY RUN - nothing is changed)" : '') . "\n\n";

/** "12-3456•••-2" style mask that also works for odd values (first 2 + last 1 shown). */
function phd_mask(string $v): string
{
    $len = mb_strlen($v);
    if ($len <= 3) {
        return str_repeat('•', $len);
    }
    return mb_substr($v, 0, 2) . str_repeat('•', $len - 3) . mb_substr($v, -1);
}

function phd_counts(mysqli $conn, string $table): array
{
    $r = $conn->query(
        "SELECT COUNT(*) AS total,
                SUM(philhealth_id REGEXP '^[0-9]{12}$') AS digits12,
                SUM(philhealth_id NOT REGEXP '^[0-9]{12}$' AND LENGTH(REGEXP_REPLACE(philhealth_id, '[^0-9]', '')) = 12) AS convertible,
                SUM(LENGTH(REGEXP_REPLACE(philhealth_id, '[^0-9]', '')) <> 12) AS invalid
         FROM {$table} WHERE philhealth_id IS NOT NULL AND TRIM(philhealth_id) <> ''"
    )->fetch_assoc();
    return array_map('intval', $r);
}

$tables = ['users' => 'user_id', 'registration_requests' => 'request_id'];
$before = [];
foreach ($tables as $t => $_) {
    $before[$t] = phd_counts($conn, $t);
}
$printCounts = function (string $title, array $counts): void {
    echo "{$title}\n";
    printf("  %-22s %8s %12s %13s %9s\n", 'table', 'numbers', '12 digits', 'convertible', 'invalid');
    foreach ($counts as $t => $c) {
        printf("  %-22s %8d %12d %13d %9d\n", $t, $c['total'], $c['digits12'], $c['convertible'], $c['invalid']);
    }
    echo "\n";
};
$printCounts('BEFORE', $before);

$changed = [];
if (!$dryRun) {
    $conn->begin_transaction();
    foreach ($tables as $t => $_) {
        $conn->query(
            "UPDATE {$t} SET philhealth_id = REGEXP_REPLACE(philhealth_id, '[^0-9]', '')
             WHERE philhealth_id IS NOT NULL AND philhealth_id NOT REGEXP '^[0-9]{12}$'
               AND LENGTH(REGEXP_REPLACE(philhealth_id, '[^0-9]', '')) = 12"
        );
        $changed[$t] = $conn->affected_rows;
    }
    $conn->commit();
    foreach ($changed as $t => $n) {
        echo "Converted {$n} row(s) in {$t}.\n";
    }
    echo "\n";
    $after = [];
    foreach ($tables as $t => $_) {
        $after[$t] = phd_counts($conn, $t);
    }
    $printCounts('AFTER', $after);
}

// Not changed: what doesn't become exactly 12 digits (masked).
$any = false;
foreach ($tables as $t => $idCol) {
    $extra = $t === 'users' ? ", role, CONCAT(first_name, ' ', last_name) AS who" : ", request_no AS role, CONCAT(first_name, ' ', last_name) AS who";
    $res = $conn->query(
        "SELECT {$idCol} AS id, philhealth_id{$extra} FROM {$t}
         WHERE philhealth_id IS NOT NULL AND TRIM(philhealth_id) <> '' AND LENGTH(REGEXP_REPLACE(philhealth_id, '[^0-9]', '')) <> 12
         ORDER BY {$idCol}"
    );
    while ($r = $res->fetch_assoc()) {
        if (!$any) {
            echo "NOT CHANGED (not exactly 12 digits - fix by hand):\n";
            $any = true;
        }
        $digits = strlen(preg_replace('/\D/', '', $r['philhealth_id']));
        printf("  %-22s #%-6d %-14s %-28s %s (%d digits)\n", $t, $r['id'], (string) $r['role'], mb_strimwidth((string) $r['who'], 0, 28, '…'), phd_mask($r['philhealth_id']), $digits);
    }
}
if (!$any) {
    echo "Every PhilHealth number is 12 digits" . ($dryRun ? ' or can be converted' : '') . ".\n";
}

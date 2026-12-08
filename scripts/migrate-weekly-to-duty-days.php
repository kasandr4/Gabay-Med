<?php
// scripts/migrate-weekly-to-duty-days.php
//
// One-time (2026-12-08): the duty calendar becomes the ONLY doctor schedule.
// Converts each doctor's ACTIVE weekly schedule (doctor_weekly_schedules)
// into duty dates (doctor_duty_days), from the month of the earliest active
// weekly row (so past weeks still show who was on duty) through the current
// month + 2. Same rules as sql/doctor_duty_days_from_weekly_2026-12-08.sql:
//
//   * only active, not archived rows, inside effective_from / effective_to;
//   * dates with a leave override (emergency_leave, training, meeting,
//     unavailable) are skipped;
//   * dates already in doctor_duty_days are kept; no duplicates (unique key);
//   * every converted month gets a doctor_duty_months row (published_by NULL
//     = "converted from the weekly schedule");
//   * doctor_weekly_schedules is not changed or dropped (kept for history);
//     duty_schedule (legacy demo rows) is not read or changed.
// Prints duty dates per doctor and month before and after. Safe to run again.
//
// Usage (from the project root):
//   C:\xampp\php\php.exe scripts\migrate-weekly-to-duty-days.php --dry-run  (shows only)
//   C:\xampp\php\php.exe scripts\migrate-weekly-to-duty-days.php            (converts)
//   add --db=<name> to run against another database (e.g. a test copy)

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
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

const LEAVE_STATUSES = ['emergency_leave', 'training', 'meeting', 'unavailable'];

function counts(mysqli $conn): array
{
    $out = [];
    $res = $conn->query(
        "SELECT dd.doctor_id, CONCAT(u.first_name, ' ', u.last_name) AS doctor,
                DATE_FORMAT(dd.duty_date, '%Y-%m') AS month, COUNT(*) AS n
         FROM doctor_duty_days dd JOIN users u ON u.user_id = dd.doctor_id
         GROUP BY dd.doctor_id, month ORDER BY dd.doctor_id, month"
    );
    foreach ($res->fetch_all(MYSQLI_ASSOC) as $r) {
        $out[$r['doctor_id'] . ' ' . $r['doctor']][$r['month']] = (int) $r['n'];
    }
    return $out;
}

function show(string $title, array $counts): void
{
    echo "\n== {$title} ==\n";
    if (!$counts) {
        echo "  (no duty dates)\n";
        return;
    }
    foreach ($counts as $doc => $months) {
        $parts = [];
        foreach ($months as $m => $n) {
            $parts[] = "{$m}: {$n}";
        }
        echo '  ' . str_pad($doc, 26) . implode('  ', $parts) . '  (total ' . array_sum($months) . ")\n";
    }
}

// ---- Active weekly rows ----
$rows = $conn->query(
    "SELECT doctor_id, day_of_week, effective_from, effective_to
     FROM doctor_weekly_schedules
     WHERE status = 'active' AND archived_at IS NULL"
)->fetch_all(MYSQLI_ASSOC);
if (!$rows) {
    echo "No active weekly schedules - nothing to convert.\n";
    exit(0);
}

$from = date('Y-m-01', strtotime(min(array_column($rows, 'effective_from'))));
$to = date('Y-m-t', strtotime(date('Y-m-01') . ' +2 months'));

// Leave dates in the range.
$leave = [];
$stmt = $conn->prepare(
    "SELECT doctor_id, override_date FROM doctor_schedule_overrides
     WHERE override_date BETWEEN ? AND ? AND status IN ('" . implode("','", LEAVE_STATUSES) . "')"
);
$stmt->bind_param('ss', $from, $to);
$stmt->execute();
foreach ($stmt->get_result()->fetch_all(MYSQLI_NUM) as [$doc, $d]) {
    $leave[$doc . '|' . $d] = true;
}
$stmt->close();

// Dates to create.
$want = [];
for ($t = strtotime($from); $t <= strtotime($to); $t += 86400) {
    $d = date('Y-m-d', $t);
    $dow = (int) date('N', $t);
    foreach ($rows as $r) {
        if ((int) $r['day_of_week'] !== $dow || $r['effective_from'] > $d || ($r['effective_to'] !== null && $r['effective_to'] < $d)) {
            continue;
        }
        if (!isset($leave[$r['doctor_id'] . '|' . $d])) {
            $want[$r['doctor_id'] . '|' . $d] = [(int) $r['doctor_id'], $d];
        }
    }
}

$before = counts($conn);
show('Before (doctor_duty_days)', $before);
echo "\nRange: {$from} to {$to}. Weekly-schedule dates found: " . count($want) . ".\n";

if ($dryRun) {
    $byDoc = [];
    foreach ($want as [$doc, $d]) {
        $byDoc[$doc][substr($d, 0, 7)] = ($byDoc[$doc][substr($d, 0, 7)] ?? 0) + 1;
    }
    ksort($byDoc);
    echo "\nWould convert (before skipping dates already there):\n";
    foreach ($byDoc as $doc => $months) {
        $parts = [];
        foreach ($months as $m => $n) {
            $parts[] = "{$m}: {$n}";
        }
        echo "  doctor {$doc}: " . implode('  ', $parts) . "\n";
    }
    echo "\nDry run - nothing saved.\n";
    exit(0);
}

$conn->begin_transaction();
try {
    $created = 0;
    $ins = $conn->prepare('INSERT IGNORE INTO doctor_duty_days (doctor_id, duty_date, created_by) VALUES (?, ?, NULL)');
    foreach ($want as [$doc, $d]) {
        $ins->bind_param('is', $doc, $d);
        $ins->execute();
        $created += $ins->affected_rows;
    }
    $ins->close();

    $mon = $conn->prepare(
        'INSERT IGNORE INTO doctor_duty_months (doctor_id, month_start, published_by, published_at)
         SELECT DISTINCT doctor_id, DATE_FORMAT(duty_date, \'%Y-%m-01\'), NULL, NOW()
         FROM doctor_duty_days WHERE duty_date BETWEEN ? AND ?'
    );
    $mon->bind_param('ss', $from, $to);
    $mon->execute();
    $months = $mon->affected_rows;
    $mon->close();

    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    fwrite(STDERR, 'Failed, nothing saved: ' . $e->getMessage() . "\n");
    exit(1);
}

echo "\nCreated {$created} duty dates and {$months} month records.\n";
show('After (doctor_duty_days)', counts($conn));

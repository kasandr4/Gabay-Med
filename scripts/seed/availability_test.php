<?php
// scripts/seed/availability_test.php
//
// TEST DATA for the doctor's "Update Availability" guided flow
// (doctor/my-schedule.php, 2026-10-10). Creates ONE test doctor and 13
// test patients with bookings set up so every part of the flow can be
// tried in a few minutes. Separate from seed.php: it doesn't need it,
// and removing it (--undo) never touches anything else.
//
// Usage (from the project root, e.g. C:\xampp\htdocs\GabayMed):
//   C:\xampp\php\php.exe scripts\seed\availability_test.php            add the test data
//   C:\xampp\php\php.exe scripts\seed\availability_test.php --check    show where every test patient is now
//   C:\xampp\php\php.exe scripts\seed\availability_test.php --fresh    remove + add again (start over)
//   C:\xampp\php\php.exe scripts\seed\availability_test.php --undo     remove all of it
//
// Options:
//   --date=YYYY-MM-DD  The Monday the test week starts on. Default: the
//                      next Monday at least 2 days from today.
//
// Logins (password for all: Test@1234):
//   doctor    availtest.doctor
//   patients  availtest.p01 ... availtest.p13
//
// Everything it creates is found again by the e-mail domain
// @availtest.local - that is how --undo and --check know what's theirs.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
require_once $root . '/config/db.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

const AT_DOMAIN = '@availtest.local';
const AT_PASSWORD = 'Test@1234';
const AT_MAX_PATIENTS = 6; // small on purpose - see Tuesday below

$opts = getopt('', ['date:', 'undo', 'fresh', 'check', 'help']);
if (isset($opts['help'])) {
    echo "See the header of scripts/seed/availability_test.php for usage.\n";
    exit(0);
}

/* ------------------------------------------------------------------ */

function at_user_ids(mysqli $conn): array
{
    $ids = [];
    foreach ($conn->query("SELECT user_id FROM users WHERE email LIKE '%" . AT_DOMAIN . "'") as $r) {
        $ids[] = (int) $r['user_id'];
    }
    return $ids;
}

function at_doctor_id(mysqli $conn): ?int
{
    $r = $conn->query("SELECT user_id FROM users WHERE email = 'doctor" . AT_DOMAIN . "' LIMIT 1")->fetch_assoc();
    return $r ? (int) $r['user_id'] : null;
}

function at_undo(mysqli $conn): void
{
    $ids = at_user_ids($conn);
    if (!$ids) {
        echo "Nothing to remove - no availability test data found.\n";
        return;
    }
    $in = implode(',', $ids);
    $appts = [];
    foreach ($conn->query("SELECT appointment_id FROM appointments WHERE patient_id IN ($in) OR doctor_id IN ($in)") as $r) {
        $appts[] = (int) $r['appointment_id'];
    }
    $ain = $appts ? implode(',', $appts) : '0';

    // If you consulted a test patient while testing, those records hang
    // off the test appointments too - stop rather than delete clinical
    // records half-way.
    $consults = (int) $conn->query("SELECT COUNT(*) c FROM consultations WHERE appointment_id IN ($ain) OR patient_id IN ($in) OR doctor_id IN ($in)")->fetch_assoc()['c'];
    if ($consults > 0) {
        fwrite(STDERR, "Can't remove automatically: {$consults} consultation(s) were recorded for the test doctor/patients.\n"
            . "This seeder only cleans up schedule test data. Remove those consultations first, or restore your backup.\n");
        exit(1);
    }

    $conn->begin_transaction();
    try {
        $steps = [
            'notifications'                  => "recipient_id IN ($in)",
            'appointment_reschedule_history' => "appointment_id IN ($ain) OR doctor_id IN ($in)",
            'follow_ups'                     => "original_appointment_id IN ($ain) OR doctor_id IN ($in) OR patient_id IN ($in)",
            'appointments'                   => "appointment_id IN ($ain)",
            'doctor_schedule_overrides'      => "doctor_id IN ($in)",
            'doctor_weekly_schedules'        => "doctor_id IN ($in)",
            'duty_schedule'                  => "doctor_id IN ($in)",
            'audit_log'                      => "user_id IN ($in) OR patient_id IN ($in)",
            'password_resets'                => "user_id IN ($in)",
            'patient_profiles'               => "patient_id IN ($in)",
            'users'                          => "user_id IN ($in)",
        ];
        foreach ($steps as $table => $where) {
            $conn->query("DELETE FROM `{$table}` WHERE {$where}");
            if ($conn->affected_rows > 0) {
                printf("  %-32s %4d removed\n", $table, $conn->affected_rows);
            }
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        fwrite(STDERR, "REMOVING FAILED - nothing was deleted.\n" . $e->getMessage() . "\n");
        exit(1);
    }
    echo "Availability test data removed.\n";
}

function at_check(mysqli $conn): void
{
    $doctorId = at_doctor_id($conn);
    if (!$doctorId) {
        echo "No availability test data found. Run without --check to add it.\n";
        return;
    }

    echo "Saved availability changes (test doctor):\n";
    $rows = $conn->query("SELECT override_date, status, start_time, end_time, reason FROM doctor_schedule_overrides WHERE doctor_id = {$doctorId} ORDER BY override_date");
    if ($rows->num_rows === 0) echo "  (none)\n";
    foreach ($rows as $o) {
        $hours = $o['start_time'] ? ' ' . substr($o['start_time'], 0, 5) . '-' . substr($o['end_time'], 0, 5) : '';
        printf("  %s  %-16s%s  %s\n", date('D M j', strtotime($o['override_date'])), $o['status'], $hours, $o['reason'] ?? '');
    }

    echo "\nTest patients now:\n";
    $sql = "SELECT u.username, u.first_name, u.last_name, a.appointment_id, a.slot_start, a.status, a.cancellation_reason,
                   (SELECT h.old_slot_start FROM appointment_reschedule_history h WHERE h.appointment_id = a.appointment_id ORDER BY h.history_id ASC LIMIT 1) AS first_slot
            FROM users u
            LEFT JOIN appointments a ON a.patient_id = u.user_id AND a.doctor_id = {$doctorId}
            WHERE u.email LIKE '%" . AT_DOMAIN . "' AND u.role = 'patient'
            ORDER BY u.username";
    foreach ($conn->query($sql) as $r) {
        $line = sprintf("  %-14s %-22s", $r['username'], $r['first_name'] . ' ' . $r['last_name']);
        if (!$r['appointment_id']) {
            echo $line . "no appointment\n";
            continue;
        }
        $when = date('D M j g:i A', strtotime($r['slot_start']));
        if ($r['status'] === 'cancelled') {
            $line .= "CANCELLED  (was {$when}) - \"{$r['cancellation_reason']}\"";
        } elseif ($r['first_slot']) {
            $line .= "MOVED      " . date('D M j g:i A', strtotime($r['first_slot'])) . "  ->  {$when}";
        } else {
            $line .= str_pad(strtoupper($r['status']), 11) . $when;
        }
        echo $line . "\n";
    }

    echo "\nStill booked on a day/time the doctor is unavailable (the reminder on My Schedule):\n";
    require_once dirname(__DIR__, 2) . '/includes/schedule_conflicts.php';
    $left = find_schedule_conflicts_for_doctor($conn, $doctorId);
    if (!$left) echo "  none\n";
    foreach ($left as $c) {
        echo "  " . $c['patient_first'] . ' ' . $c['patient_last'] . ' - ' . date('D M j g:i A', strtotime($c['slot_start'])) . " ({$c['override_status']})\n";
    }

    echo "\nLatest notifications sent to test patients:\n";
    $n = $conn->query("SELECT u.username, n.message FROM notifications n JOIN users u ON u.user_id = n.recipient_id
                       WHERE u.email LIKE '%" . AT_DOMAIN . "' ORDER BY n.notification_id DESC LIMIT 15");
    if ($n->num_rows === 0) echo "  (none yet)\n";
    foreach ($n as $r) {
        echo "  {$r['username']}: {$r['message']}\n";
    }

    $staff = (int) $conn->query("SELECT COUNT(*) c FROM notifications n JOIN users u ON u.user_id = n.recipient_id
        WHERE u.role = 'staff' AND n.message LIKE '%Availtest%'")->fetch_assoc()['c'];
    echo "\nFront-desk notifications about the test doctor: {$staff} (should be 0 - rescheduling is the doctor's job).\n";
}

/* ------------------------------------------------------------------ */

if (isset($opts['undo'])) {
    at_undo($conn);
    exit(0);
}
if (isset($opts['check'])) {
    at_check($conn);
    exit(0);
}

if (at_user_ids($conn)) {
    if (!isset($opts['fresh'])) {
        fwrite(STDERR, "Availability test data is already there.\n"
            . "Use --check to see it, --fresh to start over, or --undo to remove it.\n");
        exit(1);
    }
    echo "Removing the previous test data first...\n";
    at_undo($conn);
    echo "\n";
}

// --- The test week ----------------------------------------------------
if (isset($opts['date'])) {
    $monday = $opts['date'];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $monday) || !strtotime($monday)) {
        fwrite(STDERR, "--date must be YYYY-MM-DD.\n");
        exit(1);
    }
    if ($monday <= date('Y-m-d')) {
        fwrite(STDERR, "--date must be after today (you can't change availability for today or a past date in the test).\n");
        exit(1);
    }
} else {
    $monday = date('Y-m-d', strtotime('next monday', strtotime('+1 day')));
}
$day = fn(int $offset) => date('Y-m-d', strtotime($monday . " +{$offset} days"));
$MON = $day(0);
$TUE = $day(1);
$WED = $day(2);
$THU = $day(3);
$FRI = $day(4);

// --- Department (Internal Medicine if it's active) --------------------
$dept = $conn->query("SELECT department_id, department_name FROM departments WHERE is_active = 1 ORDER BY department_name = 'Internal Medicine' DESC, department_id LIMIT 1")->fetch_assoc();
if (!$dept) {
    fwrite(STDERR, "No active department found.\n");
    exit(1);
}
$deptId = (int) $dept['department_id'];

$hash = password_hash(AT_PASSWORD, PASSWORD_BCRYPT);
$usedPhones = [];
foreach ($conn->query("SELECT phone_number FROM users") as $r) {
    $usedPhones[$r['phone_number']] = true;
}
$nextPhone = function () use (&$usedPhones): string {
    for ($n = 9960000100;; $n++) {
        $p = '0' . $n;
        if (!isset($usedPhones[$p])) {
            $usedPhones[$p] = true;
            return $p;
        }
    }
};

$insertUser = function (array $u) use ($conn): int {
    $cols = implode(', ', array_map(fn($c) => "`$c`", array_keys($u)));
    $marks = implode(', ', array_fill(0, count($u), '?'));
    $stmt = $conn->prepare("INSERT INTO users ($cols) VALUES ($marks)");
    $stmt->bind_param(str_repeat('s', count($u)), ...array_values(array_map(fn($v) => $v === null ? null : (string) $v, $u)));
    $stmt->execute();
    $id = $conn->insert_id;
    $stmt->close();
    return $id;
};

// Patients - one per booking (the app allows one active appointment
// per patient).
$people = [
    ['Maria', 'Santos', 'female'],
    ['Jose', 'Ramos', 'male'],
    ['Ana', 'Cruz', 'female'],
    ['Pedro', 'Reyes', 'male'],
    ['Liza', 'Garcia', 'female'],
    ['Mark', 'Bautista', 'male'],
    ['Joy', 'Mendoza', 'female'],
    ['Carlo', 'Villanueva', 'male'],
    ['Rhea', 'Aquino', 'female'],
    ['Noel', 'Dela Cruz', 'male'],
    ['Grace', 'Torres', 'female'],
    ['Ramon', 'Castillo', 'male'],
    ['Ella', 'Navarro', 'female'],
];

// What each day is for (time => patient #)
$bookings = [
    // MON: set Emergency leave -> 4 patients to move
    $MON => ['09:00' => 1, '10:30' => 2, '14:00' => 3, '15:30' => 4],
    // TUE: 5 of 6 places taken (incl. 9:00) -> only ONE Monday patient
    // fits here; the rest must go to Thursday (Wednesday is off)
    $TUE => ['08:00' => 5, '09:00' => 6, '09:30' => 7, '10:00' => 8, '13:00' => 9],
    // WED: already saved as Unavailable with 2 patients not handled yet
    // -> the "Resolve now" reminder shows as soon as you open the page
    $WED => ['08:00' => 10, '13:00' => 11],
    // THU: free - where most moved patients should land
    // FRI: for Half day 8:00-12:00 -> only the 3:00 PM patient is affected
    $FRI => ['09:00' => 12, '15:00' => 13],
];

$conn->begin_transaction();
try {
    $doctorId = $insertUser([
        'role' => 'doctor',
        'username' => 'availtest.doctor',
        'department_id' => $deptId,
        'status' => 'active',
        'account_status' => 'active',
        'phone_number' => $nextPhone(),
        'password' => $hash,
        'email' => 'doctor' . AT_DOMAIN,
        'first_name' => 'Availtest',
        'last_name' => 'Doctor',
        'sex' => 'female',
        'birthdate' => '1985-05-20',
        'address' => 'Test Address, Olongapo City',
        'is_active' => 1,
    ]);

    // Mon-Sat 8:00-5:00, max 6 patients a day.
    $stmt = $conn->prepare(
        "INSERT INTO doctor_weekly_schedules (doctor_id, day_of_week, start_time, end_time, max_patients, effective_from, status)
         VALUES (?, ?, '08:00:00', '17:00:00', ?, ?, 'active')"
    );
    $today = date('Y-m-d');
    $max = AT_MAX_PATIENTS;
    for ($d = 1; $d <= 6; $d++) {
        $stmt->bind_param('iiis', $doctorId, $d, $max, $today);
        $stmt->execute();
    }
    $stmt->close();

    $patientIds = [];
    foreach ($people as $i => [$first, $last, $sex]) {
        $n = str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT);
        $patientIds[$i + 1] = $insertUser([
            'role' => 'patient',
            'username' => "availtest.p{$n}",
            'status' => 'active',
            'account_status' => 'active',
            'phone_number' => $nextPhone(),
            'password' => $hash,
            'email' => "p{$n}" . AT_DOMAIN,
            'first_name' => $first,
            'last_name' => $last,
            'sex' => $sex,
            'birthdate' => date('Y-m-d', strtotime('1970-01-01 +' . (($i * 997) % 15000) . ' days')),
            'address' => 'Test Address, Olongapo City',
            'is_active' => 1,
        ]);
    }

    $stmt = $conn->prepare(
        "INSERT INTO appointments (patient_id, doctor_id, department_id, symptom_description, slot_start, slot_end, status, booking_source)
         VALUES (?, ?, ?, 'Availability test booking', ?, ?, ?, 'patient')"
    );
    foreach ($bookings as $date => $slots) {
        foreach ($slots as $time => $p) {
            $start = "{$date} {$time}:00";
            $end = date('Y-m-d H:i:s', strtotime($start) + 30 * 60);
            $status = $p % 3 === 0 ? 'pending' : 'confirmed';
            $stmt->bind_param('iiisss', $patientIds[$p], $doctorId, $deptId, $start, $end, $status);
            $stmt->execute();
        }
    }
    $stmt->close();

    // Wednesday: saved earlier with "handle patients later".
    $stmt = $conn->prepare(
        "INSERT INTO doctor_schedule_overrides (doctor_id, override_date, status, start_time, end_time, reason, notes, created_by)
         VALUES (?, ?, 'unavailable', NULL, NULL, 'Hospital meeting (test)', 'Seeded by availability_test.php', ?)"
    );
    $stmt->bind_param('isi', $doctorId, $WED, $doctorId);
    $stmt->execute();
    $stmt->close();

    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    fwrite(STDERR, "SEEDING FAILED - nothing was saved.\n" . $e->getMessage() . "\n");
    exit(1);
}

$fmt = fn(string $d) => date('D, M j', strtotime($d));
$weeksAhead = (int) floor((strtotime($monday) - strtotime('monday this week', strtotime(date('Y-m-d')))) / (7 * 86400));

echo "Availability test data added ({$dept['department_name']}).\n\n";
echo "Log in as  availtest.doctor  /  " . AT_PASSWORD . "\n";
echo "Open My Schedule and click Next" . ($weeksAhead > 1 ? " {$weeksAhead} times" : '') . " to reach the week of " . $fmt($MON) . ".\n\n";
echo "The week (doctor on duty Mon-Sat 8:00-5:00, max " . AT_MAX_PATIENTS . " patients a day):\n";
echo "  " . $fmt($MON) . "  4 booked: 9:00, 10:30, 2:00, 3:30\n";
echo "  " . $fmt($TUE) . "  5 booked: 8:00, 9:00, 9:30, 10:00, 1:00  (only 1 place left)\n";
echo "  " . $fmt($WED) . "  ALREADY UNAVAILABLE, 2 booked: 8:00, 1:00  (not handled yet)\n";
echo "  " . $fmt($THU) . "  free\n";
echo "  " . $fmt($FRI) . "  2 booked: 9:00, 3:00\n\n";

echo "TRY THIS, in this order - and what you should see:\n";
echo " 1. Open the page   -> amber reminder: \"2 patients are still booked on days you're unavailable\" ({$fmt($WED)}).\n";
echo "                       The Wednesday card says \"2 to move\".\n";
echo " 2. {$fmt($MON)} > Update Availability > Emergency leave > Next\n";
echo "                    -> step 1 says 4 patients. Step 2 suggests ONE patient on Tuesday (its last place) and\n";
echo "                       the other 3 on " . $fmt($THU) . " near their old times - never Wednesday, never the same slot twice.\n";
echo "                       Open a dropdown: Tuesday shows \"- full\", slots given to others say \"picked for another patient\".\n";
echo "                       Set one patient to Cancel (a reason is required). Next, check the review, Confirm, Done.\n";
echo " 3. Resolve now     -> step 2 lists the 2 Wednesday patients. Monday is now off and Tuesday is full,\n";
echo "                       so both are suggested on " . $fmt($THU) . ". Next, Confirm, Done -> the reminder is gone.\n";
echo " 4. {$fmt($FRI)} > Update Availability > Half day, in from 8:00 until 12:00\n";
echo "                    -> step 1 says 1 patient (the 3:00 PM one); the 9:00 patient is still covered.\n";
echo "                       Click \"Save leave, handle patients later\" -> the reminder comes back with 1 patient.\n";
echo " 5. Check the result here:\n";
echo "      C:\\xampp\\php\\php.exe scripts\\seed\\availability_test.php --check\n";
echo "    or log in as a patient (availtest.p01 ... p13) and open the bell - moved patients see their new time.\n\n";
echo "Start over: --fresh     Remove everything: --undo\n";

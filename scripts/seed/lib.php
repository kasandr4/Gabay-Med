<?php
// scripts/seed/lib.php
//
// Shared helpers for the GabayMed test-data seeder (scripts/seed/seed.php).
//
// Every row the seeder inserts is recorded in `_seed_registry`
// (table_name, row_id) so scripts/seed/unseed.php can remove exactly the
// seeded data later without touching anything that was already in the
// database. The registry table is created by the seeder and dropped
// again by unseed.php - it is not part of the app schema.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const SEED_REGISTRY_TABLE = '_seed_registry';
const SEED_PASSWORD = 'Test@1234';
const SEED_EMAIL_DOMAIN = 'example.com'; // reserved domain - mail can never reach a real inbox

// ---------------------------------------------------------------------------
// Registry
// ---------------------------------------------------------------------------

function seed_ensure_registry(mysqli $conn): void
{
    $conn->query(
        "CREATE TABLE IF NOT EXISTS `" . SEED_REGISTRY_TABLE . "` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `table_name` varchar(64) NOT NULL,
            `row_id` int(11) NOT NULL,
            `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`id`),
            KEY `idx_seed_table` (`table_name`, `row_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
    );
}

function seed_registry_count(mysqli $conn): int
{
    $exists = $conn->query("SHOW TABLES LIKE '" . SEED_REGISTRY_TABLE . "'");
    if (!$exists || $exists->num_rows === 0) {
        return 0;
    }
    return (int) $conn->query("SELECT COUNT(*) AS c FROM `" . SEED_REGISTRY_TABLE . "`")->fetch_assoc()['c'];
}

function seed_track(array &$ctx, string $table, int $id): void
{
    $ctx['registry'][] = [$table, $id];
    if (count($ctx['registry']) >= 500) {
        seed_flush_registry($ctx);
    }
}

function seed_flush_registry(array &$ctx): void
{
    if (empty($ctx['registry'])) {
        return;
    }
    $conn = $ctx['conn'];
    $values = [];
    foreach ($ctx['registry'] as [$table, $id]) {
        $values[] = "('" . $conn->real_escape_string($table) . "', " . (int) $id . ")";
    }
    $conn->query("INSERT INTO `" . SEED_REGISTRY_TABLE . "` (table_name, row_id) VALUES " . implode(',', $values));
    $ctx['registry'] = [];
}

// ---------------------------------------------------------------------------
// Inserts
// ---------------------------------------------------------------------------

/**
 * INSERT one row and record it in the registry. Values are bound as
 * strings (MySQL converts them); PHP null binds as SQL NULL.
 */
function seed_insert(array &$ctx, string $table, array $row, bool $track = true): int
{
    $conn = $ctx['conn'];
    $columns = array_keys($row);
    $signature = $table . '|' . implode(',', $columns);

    if (!isset($ctx['stmt_cache'][$signature])) {
        $sql = "INSERT INTO `{$table}` (`" . implode('`, `', $columns) . "`) VALUES ("
            . implode(', ', array_fill(0, count($columns), '?')) . ")";
        $ctx['stmt_cache'][$signature] = $conn->prepare($sql);
    }
    $stmt = $ctx['stmt_cache'][$signature];

    $values = [];
    foreach ($row as $value) {
        $values[] = $value === null ? null : (string) $value;
    }
    $stmt->bind_param(str_repeat('s', count($values)), ...$values);
    $stmt->execute();
    $id = (int) $conn->insert_id;

    if ($track && $id > 0) {
        seed_track($ctx, $table, $id);
    }
    $ctx['counts'][$table] = ($ctx['counts'][$table] ?? 0) + 1;
    return $id;
}

function seed_exec(array &$ctx, string $sql, string $types = '', array $params = []): int
{
    $stmt = $ctx['conn']->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $affected = $stmt->affected_rows;
    $stmt->close();
    return $affected;
}

function seed_all(mysqli $conn, string $sql, string $types = '', array $params = []): array
{
    $stmt = $conn->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function seed_one(mysqli $conn, string $sql, string $types = '', array $params = []): ?array
{
    $rows = seed_all($conn, $sql, $types, $params);
    return $rows[0] ?? null;
}

// ---------------------------------------------------------------------------
// Randomness (seeded, so --seed=N reproduces the same data set)
// ---------------------------------------------------------------------------

function rnd(int $min, int $max): int
{
    return mt_rand($min, $max);
}

function chance(float $probability): bool
{
    return mt_rand() / mt_getrandmax() < $probability;
}

function pick(array $items)
{
    return $items[array_rand($items)];
}

/** Pick a key from ['a' => weight, 'b' => weight, ...]. */
function pick_weighted(array $weights)
{
    $total = array_sum($weights);
    $roll = mt_rand() / mt_getrandmax() * $total;
    foreach ($weights as $key => $weight) {
        $roll -= $weight;
        if ($roll <= 0) {
            return $key;
        }
    }
    return array_key_last($weights);
}

function pick_many(array $items, int $count): array
{
    $count = min($count, count($items));
    if ($count <= 0) {
        return [];
    }
    $keys = (array) array_rand($items, $count);
    return array_map(fn($k) => $items[$k], $keys);
}

// ---------------------------------------------------------------------------
// Dates (all Asia/Manila - config/db.php sets both PHP and the MySQL session)
// ---------------------------------------------------------------------------

function dt(string $value): DateTimeImmutable
{
    return new DateTimeImmutable($value);
}

function fmt(DateTimeInterface $d): string
{
    return $d->format('Y-m-d H:i:s');
}

function fmt_date(DateTimeInterface $d): string
{
    return $d->format('Y-m-d');
}

function add_minutes(DateTimeImmutable $d, int $minutes): DateTimeImmutable
{
    return $d->modify(($minutes >= 0 ? '+' : '') . $minutes . ' minutes');
}

function add_days(DateTimeImmutable $d, int $days): DateTimeImmutable
{
    return $d->modify(($days >= 0 ? '+' : '') . $days . ' days');
}

function at_time(DateTimeImmutable $day, string $time): DateTimeImmutable
{
    return dt($day->format('Y-m-d') . ' ' . $time);
}

/** Next Mon-Sat on/after $d (clinics don't run Sundays). */
function next_clinic_day(DateTimeImmutable $d): DateTimeImmutable
{
    while ((int) $d->format('N') === 7) {
        $d = add_days($d, 1);
    }
    return $d;
}

function age_on(string $birthdate, DateTimeImmutable $on): int
{
    return (int) dt($birthdate)->diff($on)->y;
}

// ---------------------------------------------------------------------------
// People
// ---------------------------------------------------------------------------

const SEED_MALE_FIRST = [
    'Juan',
    'Jose',
    'Mark',
    'John Paul',
    'Christian',
    'Rommel',
    'Jerome',
    'Ramon',
    'Carlo',
    'Paolo',
    'Miguel',
    'Angelo',
    'Rafael',
    'Joshua',
    'Kenneth',
    'Ronaldo',
    'Eduardo',
    'Ferdinand',
    'Danilo',
    'Rogelio',
    'Arnel',
    'Noel',
    'Joel',
    'Randy',
    'Ariel',
    'Jericho',
    'Renato',
    'Vicente',
    'Antonio',
    'Emmanuel',
    'Gabriel',
    'Nathaniel',
    'Francis',
    'Dominic',
    'Rey',
    'Alvin',
    'Marvin',
    'Edgar',
    'Leonardo',
    'Benjamin',
];

const SEED_FEMALE_FIRST = [
    'Maria',
    'Ana',
    'Kristine',
    'Jessa',
    'Maricel',
    'Rowena',
    'Lorna',
    'Angelica',
    'Camille',
    'Jasmine',
    'Mary Grace',
    'Rosalie',
    'Cristina',
    'Liezel',
    'Shiela',
    'Janine',
    'Princess',
    'Lovely',
    'Divina',
    'Teresita',
    'Erlinda',
    'Corazon',
    'Leonora',
    'Rhea',
    'Aileen',
    'Katherine',
    'Joy',
    'Nicole',
    'Patricia',
    'Andrea',
    'Bea',
    'Czarina',
    'Hannah',
    'Micah',
    'Faith',
    'Charmaine',
    'Ma. Theresa',
    'Gemma',
    'Evangeline',
    'Luzviminda',
];

const SEED_CHILD_MALE_FIRST = ['Liam', 'Ethan', 'Nathan', 'Zion', 'Caleb', 'Elijah', 'Gian', 'Matthew', 'Aiden', 'Lucas', 'Jacob', 'Yuan'];
const SEED_CHILD_FEMALE_FIRST = ['Althea', 'Sofia', 'Chloe', 'Ella', 'Mika', 'Sophia', 'Sam', 'Isabella', 'Zia', 'Amara', 'Yna', 'Julia'];

const SEED_LAST_NAMES = [
    'Dela Cruz',
    'Santos',
    'Reyes',
    'Garcia',
    'Mendoza',
    'Bautista',
    'Villanueva',
    'Ramos',
    'Castillo',
    'Aquino',
    'Navarro',
    'Torres',
    'Flores',
    'Gonzales',
    'Rivera',
    'Manalo',
    'De Leon',
    'Pascual',
    'Soriano',
    'Salazar',
    'Mercado',
    'Aguilar',
    'Valdez',
    'Magbanua',
    'Macaraig',
    'Dimaano',
    'Umali',
    'Panganiban',
    'Atienza',
    'Ilagan',
    'Buenaventura',
    'Evangelista',
    'Fajardo',
    'Marasigan',
    'Dimaculangan',
    'Saguid',
    'Leynes',
    'Malabanan',
    'Hernandez',
    'Perez',
];

const SEED_TOWNS = ['Pinamalayan', 'Gloria', 'Bansud', 'Socorro', 'Pola', 'Victoria', 'Naujan', 'Bongabong', 'Calapan City'];
const SEED_BARANGAYS = [
    'Poblacion',
    'Zone I',
    'Zone II',
    'Zone III',
    'Zone IV',
    'Sta. Rita',
    'Sta. Isabel',
    'Marfrancisco',
    'Nabuslot',
    'Papandayan',
    'Quinabigan',
    'Wawa',
    'Del Razon',
    'Buli',
    'Lumambayan',
    'Bacungan',
    'Anoling',
    'Maningcol',
];

function seed_address(): string
{
    return 'Brgy. ' . pick(SEED_BARANGAYS) . ', ' . pick(SEED_TOWNS) . ', Oriental Mindoro';
}

/** A mobile number no existing user has. Uses the 0995 prefix to stay recognisable. */
function seed_phone(array &$ctx): string
{
    do {
        $phone = '+63995' . str_pad((string) rnd(0, 9999999), 7, '0', STR_PAD_LEFT); // +63 format (2026-10-15)
    } while (isset($ctx['used_phones'][$phone]));
    $ctx['used_phones'][$phone] = true;
    return $phone;
}

function seed_email(array &$ctx, string $first, string $last): string
{
    $base = strtolower(preg_replace('/[^a-z]/i', '', $first) . '.' . preg_replace('/[^a-z]/i', '', $last));
    $email = $base . '@' . SEED_EMAIL_DOMAIN;
    $n = 2;
    while (isset($ctx['used_emails'][$email])) {
        $email = $base . $n++ . '@' . SEED_EMAIL_DOMAIN;
    }
    $ctx['used_emails'][$email] = true;
    return $email;
}

function seed_log(string $message): void
{
    echo $message . PHP_EOL;
}

// ---------------------------------------------------------------------------
// Names, notifications, audit
// ---------------------------------------------------------------------------

function seed_name(array $ctx, int $userId): string
{
    if (isset($ctx['patients'][$userId])) {
        return $ctx['patients'][$userId]['name'];
    }
    if (isset($ctx['staff_names'][$userId])) {
        [$name, $role] = $ctx['staff_names'][$userId];
        return $role === 'doctor' ? 'Dr. ' . $name : $name;
    }
    return 'a user';
}

/**
 * Only the last two weeks get notifications - a bell with 2,000 items
 * helps nobody. Older ones come out read; recent ones mostly unread.
 */
function seed_notify(array &$ctx, int $recipientId, string $message, ?string $link, string $type, DateTimeImmutable $when): void
{
    if ($when > $ctx['now'] || $when < add_days($ctx['now'], -14)) {
        return;
    }
    $isRead = $when < add_days($ctx['now'], -2) ? (chance(0.85) ? 1 : 0) : (chance(0.25) ? 1 : 0);
    seed_insert($ctx, 'notifications', [
        'recipient_id' => $recipientId,
        'message' => function_exists('mb_substr') ? mb_substr($message, 0, 255) : substr($message, 0, 255),
        'type' => $type,
        'link' => $link,
        'is_read' => $isRead,
        'created_at' => fmt($when),
    ]);
}

function seed_audit(array &$ctx, int $userId, string $role, string $action, string $module, string $details, ?int $patientId, DateTimeImmutable $when): void
{
    if ($when > $ctx['now']) {
        return;
    }
    seed_insert($ctx, 'audit_log', [
        'logged_at' => fmt($when),
        'user_id' => $userId,
        'user_role' => $role,
        'patient_id' => $patientId,
        'action' => $action,
        'module' => $module,
        'details' => $details,
    ]);
}

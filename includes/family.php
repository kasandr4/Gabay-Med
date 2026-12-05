<?php
// includes/family.php
//
// Children as family members under a parent's account (2026-10-12,
// 055_family_members.sql). A child is a normal patient row (own history,
// prescriptions, lab results) with guardian_id = the parent's user_id, no
// login, and no phone / email of their own.
//
// Used by: patient/family.php (My Family), patient/book-appointment*.php
// ("Who is this appointment for?"), the patient record pages (person
// filter), staff/walk-in.php ("Patient is a minor"), register.php /
// patient/profile.php / admin user forms (birthdate rules) and
// includes/notifications.php (messages about a child go to the parent).

const FAMILY_RELATIONSHIPS = ['Son', 'Daughter', 'Grandchild', 'Niece / Nephew', 'Ward'];
const FAMILY_ADULT_AGE = 18;

/** Whole years between $birthdate and today, or null if unknown. */
function family_age(?string $birthdate): ?int
{
    if (!$birthdate || !strtotime($birthdate)) {
        return null;
    }
    return (new DateTime($birthdate))->diff(new DateTime('today'))->y;
}

/** "6 years", "11 months", "3 weeks" - for small children too. */
function family_age_label(?string $birthdate): string
{
    if (!$birthdate || !strtotime($birthdate)) {
        return '';
    }
    $d = (new DateTime($birthdate))->diff(new DateTime('today'));
    if ($d->y >= 1) {
        return $d->y . ' year' . ($d->y === 1 ? '' : 's');
    }
    if ($d->m >= 1) {
        return $d->m . ' month' . ($d->m === 1 ? '' : 's');
    }
    $weeks = intdiv($d->days, 7);
    return $weeks >= 1 ? $weeks . ' week' . ($weeks === 1 ? '' : 's') : $d->days . ' day' . ($d->days === 1 ? '' : 's');
}

/** True for a known birthdate under 18. Unknown counts as an adult. */
function family_is_minor(?string $birthdate): bool
{
    $age = family_age($birthdate);
    return $age !== null && $age < FAMILY_ADULT_AGE;
}

/** Latest birthdate that makes someone 18 today (Y-m-d) - the max for own accounts. */
function family_adult_max_birthdate(): string
{
    return (new DateTime('today'))->modify('-' . FAMILY_ADULT_AGE . ' years')->format('Y-m-d');
}

/** The earliest birthdate a form accepts: 120 years ago (2026-10-17), the same limit validate_adult_birthdate() checks. */
function family_oldest_birthdate(): string
{
    return (new DateTime('today'))->modify('-120 years')->format('Y-m-d');
}

/** Earliest birthdate that still makes someone under 18 today (Y-m-d) - the min for a child. */
function family_child_min_birthdate(): string
{
    return (new DateTime('today'))->modify('-' . FAMILY_ADULT_AGE . ' years')->modify('+1 day')->format('Y-m-d');
}

/** Yesterday (Y-m-d) - the max birthdate for a child. */
function family_child_max_birthdate(): string
{
    return (new DateTime('yesterday'))->format('Y-m-d');
}

/**
 * Birthdate check for someone's OWN account (Create Account, My Profile,
 * walk-in adult, admin patient accounts): required, a real date, 18 or
 * older, not over 120. $who: 'self' (Create Account / My Profile),
 * 'walkin' or 'admin' - only changes the wording. Returns an error or null.
 */
function validate_adult_birthdate(string $birthdate, string $who = 'self'): ?string
{
    $d = DateTime::createFromFormat('Y-m-d', $birthdate);
    if ($birthdate === '') {
        return 'Date of birth is required.';
    }
    if (!$d || $d->format('Y-m-d') !== $birthdate) {
        return 'Enter a valid date of birth.';
    }
    if ($birthdate >= date('Y-m-d')) {
        return "The date of birth can't be today or a future date.";
    }
    if ($birthdate > family_adult_max_birthdate()) {
        if ($who === 'walkin') {
            return 'This patient is under 18 - tick "Patient is a minor" and link a parent or guardian.';
        }
        if ($who === 'admin') {
            return 'Accounts are for people 18 or older. A child is added by a parent (My Family) or at walk-in.';
        }
        return 'You must be 18 or older to have your own account. A parent or guardian can add you under their account (My Family).';
    }
    if ($d < new DateTime('-120 years')) {
        return 'Please check the date of birth.';
    }
    return null;
}

/**
 * Birthdate check for a child (My Family, walk-in minor): required, a
 * real date, not today or later, and under 18.
 */
function validate_child_birthdate(string $birthdate): ?string
{
    $d = DateTime::createFromFormat('Y-m-d', $birthdate);
    if ($birthdate === '') {
        return 'Date of birth is required.';
    }
    if (!$d || $d->format('Y-m-d') !== $birthdate) {
        return 'Enter a valid date of birth.';
    }
    if ($birthdate >= date('Y-m-d')) {
        return "The date of birth can't be today or a future date.";
    }
    if ($birthdate < family_child_min_birthdate()) {
        return "18 or older - they should have their own account instead of being added as a child.";
    }
    return null;
}

/**
 * The children linked to a parent, youngest last.
 * @return array<int, array> rows keyed by user_id
 */
function family_children(mysqli $conn, int $guardianId): array
{
    $stmt = $conn->prepare(
        "SELECT user_id, first_name, middle_name, last_name, sex, birthdate, guardian_relationship
         FROM users
         WHERE guardian_id = ? AND role = 'patient' AND archived_at IS NULL
         ORDER BY birthdate ASC, user_id ASC"
    );
    $stmt->bind_param('i', $guardianId);
    $stmt->execute();
    $rows = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $rows[(int) $r['user_id']] = $r;
    }
    $stmt->close();
    return $rows;
}

/**
 * Everyone this logged-in patient may book for / see records of:
 * themselves first, then their children.
 * @return array<int, array{user_id:int, name:string, first_name:string, is_self:bool, relationship:?string, sex:?string, birthdate:?string, age_label:string}>
 */
function family_people(mysqli $conn, int $selfId): array
{
    $stmt = $conn->prepare("SELECT user_id, first_name, last_name, sex, birthdate FROM users WHERE user_id = ?");
    $stmt->bind_param('i', $selfId);
    $stmt->execute();
    $me = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $people = [];
    if ($me) {
        $people[$selfId] = [
            'user_id' => $selfId,
            'first_name' => $me['first_name'],
            'name' => trim($me['first_name'] . ' ' . $me['last_name']),
            'is_self' => true,
            'relationship' => null,
            'sex' => $me['sex'],
            'birthdate' => $me['birthdate'],
            'age_label' => family_age_label($me['birthdate']),
        ];
    }
    foreach (family_children($conn, $selfId) as $id => $c) {
        $people[$id] = [
            'user_id' => $id,
            'first_name' => $c['first_name'],
            'name' => trim($c['first_name'] . ' ' . $c['last_name']),
            'is_self' => false,
            'relationship' => $c['guardian_relationship'],
            'sex' => $c['sex'],
            'birthdate' => $c['birthdate'],
            'age_label' => family_age_label($c['birthdate']),
        ];
    }
    return $people;
}

/** May $actorId act for $patientId? (themselves, or a child linked to them) */
function family_can_act_for(mysqli $conn, int $actorId, int $patientId): bool
{
    if ($actorId === $patientId) {
        return true;
    }
    $stmt = $conn->prepare("SELECT 1 FROM users WHERE user_id = ? AND guardian_id = ? AND role = 'patient'");
    $stmt->bind_param('ii', $patientId, $actorId);
    $stmt->execute();
    $ok = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    return $ok;
}

/**
 * Which person a patient page should show, from ?person= (or POST
 * person): 0 = everyone, otherwise a user_id this account may see.
 * Anything not allowed falls back to everyone.
 */
function family_selected_person(array $people): int
{
    $raw = $_GET['person'] ?? $_POST['person'] ?? '';
    $id = (int) $raw;
    return ($id > 0 && isset($people[$id])) ? $id : 0;
}

/** Comma list of user_ids for SQL IN (...) - only ints, never empty. */
function family_ids_sql(array $people, int $selected = 0): string
{
    $ids = $selected > 0 ? [$selected] : array_keys($people);
    return $ids ? implode(',', array_map('intval', $ids)) : '0';
}

/** The parent of a child record, or null. */
function family_guardian_of(mysqli $conn, int $patientId): ?array
{
    $stmt = $conn->prepare(
        "SELECT g.user_id, g.first_name, g.last_name, g.phone_number, g.email, p.guardian_relationship
         FROM users p JOIN users g ON g.user_id = p.guardian_id
         WHERE p.user_id = ?"
    );
    $stmt->bind_param('i', $patientId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** "Son" -> "mother"/"father"-style label for the parent, from the parent's sex. */
function family_guardian_label(?string $relationship, ?string $guardianSex): string
{
    if (in_array($relationship, ['Son', 'Daughter'], true)) {
        return $guardianSex === 'female' ? 'mother' : ($guardianSex === 'male' ? 'father' : 'parent');
    }
    if ($relationship === 'Grandchild') {
        return $guardianSex === 'female' ? 'grandmother' : ($guardianSex === 'male' ? 'grandfather' : 'grandparent');
    }
    if ($relationship === 'Niece / Nephew') {
        return $guardianSex === 'female' ? 'aunt' : ($guardianSex === 'male' ? 'uncle' : 'relative');
    }
    return 'guardian';
}

/**
 * Renders the person filter chips (Everyone / Me / each child) used on
 * the patient record pages. Hidden when the account has no children.
 * $extraQuery keeps the page's other GET filters.
 */
function family_render_person_filter(array $people, int $selected, array $extraQuery = [], bool $withEveryone = true): void
{
    if (count($people) < 2) {
        return;
    }
    echo '<div class="family-filter" role="tablist" aria-label="Whose records">';
    $chips = $withEveryone ? [0 => ['label' => 'Everyone', 'initials' => '⋯']] : [];
    foreach ($people as $id => $p) {
        $chips[$id] = [
            'label' => $p['is_self'] ? 'Me' : $p['first_name'],
            'initials' => strtoupper(mb_substr($p['first_name'], 0, 1) . mb_substr(preg_replace('/^.*\s/', '', $p['name']), 0, 1)),
        ];
    }
    foreach ($chips as $id => $c) {
        $q = array_filter(array_merge($extraQuery, ['person' => $id ?: null]), fn($v) => $v !== null && $v !== '');
        $href = '?' . http_build_query($q);
        $on = $id === $selected;
        echo '<a class="family-chip' . ($on ? ' is-on' : '') . ($id === 0 ? ' is-all' : '') . '" href="' . htmlspecialchars($href) . '"' . ($on ? ' aria-current="true"' : '') . '>'
            . '<i>' . htmlspecialchars($c['initials']) . '</i>' . htmlspecialchars($c['label']) . '</a>';
    }
    echo '</div>';
}

/** Small "Juan" tag with initials for a Patient column. */
function family_person_tag(array $people, int $patientId): string
{
    $p = $people[$patientId] ?? null;
    if (!$p) {
        return '';
    }
    $initials = strtoupper(mb_substr($p['first_name'], 0, 1) . mb_substr(preg_replace('/^.*\s/', '', $p['name']), 0, 1));
    return '<span class="family-who' . ($p['is_self'] ? ' is-self' : '') . '"><i>' . htmlspecialchars($initials) . '</i>'
        . htmlspecialchars($p['is_self'] ? 'Me' : $p['first_name']) . '</span>';
}

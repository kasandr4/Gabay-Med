<?php
// admin/includes/user-management-data.php
// Real data layer for the User Management module. Replaces the earlier
// static $placeholderUsers array - the shape of each returned row is kept
// deliberately close to that placeholder (full_name, initials, role_label,
// status_label, etc. all still exist) so user-management.php and
// print-user-profile.php needed field-level, not structural, changes.
//
// ---- Status model -------------------------------------------------------
// Real `users` rows carry four separate signals that this file collapses
// into one display status (reusing the same status-pill classes the old
// mock UI already had, plus new ones for confined/deceased/archived):
//   - archived_at (NULL / datetime)  set -> always "Archived", checked
//                                     first. Archived users are excluded
//                                     from the normal list entirely (see
//                                     um_fetch_users()) - this only
//                                     matters when viewing the Archived
//                                     list itself.
//   - is_active (0/1)                is_active=0 -> "Deactivated"
//   - account_status (guest/active)  'guest' -> "Pending" (not yet
//                                     activated - e.g. a walk-in guest
//                                     patient account created before their
//                                     Google activation flow completes)
//   - status (active/blocked/confined/deceased) -> shown directly
//                                     otherwise
// Priority: Archived > Deactivated > Pending > Blocked/Confined/Deceased > Active.
//
// "Delete User" does NOT run a real DELETE - it sets archived_at instead
// (see admin/user-management-actions.php's archive_user/restore_user and
// user_archive_migration.sql). Hospital records shouldn't disappear.
//
// Username (2026-09-27, 040_usernames.sql): login is by username or email
// now, not phone_number. There is still no login-history table, so that
// field from the old mock data stays gone rather than faked.

// Constants (2026-12-05): this file is also loaded from inside a function
// (the records engine loads admin/includes/user-management-module.php with
// require), where plain top-level variables would not be global. The
// $roleLabels / $statusLabels variables below stay for the pages that use them.
const UM_ROLE_LABELS = [
    'patient'    => 'Patient',
    'doctor'     => 'Doctor',
    'pharmacist' => 'Head Pharmacist',
    'admin'      => 'Administrator',
    'staff'      => 'Hospital Staff',
    'laboratory' => 'Laboratory',
];

const UM_STATUS_LABELS = [
    'active'      => 'Active',
    'pending'     => 'Pending',
    'blocked'     => 'Blocked',
    'confined'    => 'Confined',
    'deceased'    => 'Deceased',
    'deactivated' => 'Deactivated',
    'archived'    => 'Archived',
];
$roleLabels = UM_ROLE_LABELS;
$statusLabels = UM_STATUS_LABELS;

/**
 * Collapses archived_at + is_active + account_status + status into the
 * one display status key described above.
 */
function um_resolve_status(array $row): string
{
    if (!empty($row['archived_at'])) {
        return 'archived';
    }
    if (!(int) $row['is_active']) {
        return 'deactivated';
    }
    if ($row['account_status'] === 'guest') {
        return 'pending';
    }
    if (in_array($row['status'], ['blocked', 'confined', 'deceased'], true)) {
        return $row['status'];
    }
    return 'active';
}

/**
 * Adds the same presentation fields (full_name, initials, role_label,
 * status_key, status_label, department_name fallback) to a raw users row.
 */
function um_decorate_user(array $row): array
{
    // Full name includes the optional middle name (043_middle_name.sql).
    $row['full_name'] = trim(preg_replace('/\s+/', ' ', $row['first_name'] . ' ' . ($row['middle_name'] ?? '') . ' ' . $row['last_name']));
    $row['initials'] = strtoupper(substr($row['first_name'], 0, 1) . substr($row['last_name'], 0, 1));
    $row['role_label'] = UM_ROLE_LABELS[$row['role']] ?? ucfirst($row['role']);
    // Staff is one role but two unrelated jobs (013_staff_subtype.sql) -
    // fold the distinction into role_label itself so every existing
    // display call site (table, drawer, print profile) picks it up for
    // free instead of needing its own staff_type-aware branch.
    if ($row['role'] === 'staff' && !empty($row['staff_type'])) {
        $staffTypeLabels = ['front_desk' => 'Front Desk', 'inventory' => 'Pharmacy Staff', 'storage_inspector' => 'Storage Inspector'];
        $row['role_label'] .= ' · ' . ($staffTypeLabels[$row['staff_type']] ?? ucfirst($row['staff_type']));
    }
    // Same idea for Laboratory (its own role since 035/036): the section
    // a tech is assigned to is folded into role_label so the table,
    // drawer and print profile all show it without their own branch.
    // NULL section = unassigned = sees every section's tests.
    if ($row['role'] === 'laboratory') {
        // Position first (2026-10-14): only a Pathologist verifies results.
        $row['role_label'] .= ($row['lab_position'] ?? '') === 'pathologist' ? ' · Pathologist' : ' · Med Tech';
        $row['role_label'] .= ' · ' . ($row['lab_section_name'] ?: 'All Sections');
    }
    $row['department_name'] = $row['department_name'] ?: 'No Department';
    $row['missing_fields'] = um_missing_profile_fields($row);

    $statusKey = um_resolve_status($row);
    $row['status_key'] = $statusKey;
    $row['status_label'] = UM_STATUS_LABELS[$statusKey] ?? ucfirst($statusKey);

    return $row;
}

/**
 * "Incomplete profile" (2026-12-08): what a DOCTOR account is still
 * missing of the details the Add User form requires (accounts made by
 * scripts/import-hospital-doctors.php start without them). Labels in form
 * order; [] when complete or not a doctor.
 *
 * @return string[]
 */
function um_missing_profile_fields(array $u): array
{
    if (($u['role'] ?? '') !== 'doctor') {
        return [];
    }
    $checks = [
        'Email'           => $u['email'] ?? '',
        'Mobile number'   => $u['phone'] ?? ($u['phone_number'] ?? ''),
        'Sex'             => $u['sex'] ?? '',
        'Address'         => $u['address'] ?? '',
        'PRC License No.' => $u['prc_license_no'] ?? '',
    ];
    return array_keys(array_filter($checks, fn($v) => trim((string) $v) === ''));
}

const UM_USER_SELECT_FIELDS = "u.user_id AS id, u.username, u.first_name, u.middle_name, u.last_name, u.email,
        u.phone_number AS phone, u.role, u.staff_type, u.lab_section_id, u.lab_position, ls.name AS lab_section_name,
        u.prc_license_no, u.ptr_no,
        u.department_id, d.department_name, u.short_code, d.is_active AS department_bookable,
        u.status, u.account_status, u.is_active, u.archived_at, u.sex, u.birthdate, u.address,
        u.created_at AS date_registered, u.must_change_password,
        (SELECT COUNT(*) FROM users ch WHERE ch.guardian_id = u.user_id AND ch.password IS NULL AND ch.archived_at IS NULL) AS children_count";

/**
 * Users, newest first, decorated for display. Keyed by user_id so both
 * the table and the umUsers JS lookup object can share one shape.
 * By default excludes archived users (archived_at IS NOT NULL) - pass
 * $archivedOnly=true to fetch just the archived list instead (used by
 * the "Archived" view).
 */
function um_fetch_users(mysqli $conn, bool $archivedOnly = false): array
{
    $condition = $archivedOnly ? "u.archived_at IS NOT NULL" : "u.archived_at IS NULL";
    // Family members (2026-10-12): a child added under a parent (My
    // Family / walk-in minor) is a patient RECORD, not a login - it's
    // left out of User Management and its counts. Admin sees children in
    // Patient Records; the parent's row here shows "N children".
    $condition .= " AND NOT (u.guardian_id IS NOT NULL AND u.password IS NULL)";
    $result = $conn->query(
        "SELECT " . UM_USER_SELECT_FIELDS . "
         FROM users u
         LEFT JOIN departments d ON d.department_id = u.department_id
         LEFT JOIN lab_sections ls ON ls.section_id = u.lab_section_id
         WHERE {$condition}
         ORDER BY u.created_at DESC"
    );
    $users = [];
    while ($row = $result->fetch_assoc()) {
        $users[(int) $row['id']] = um_decorate_user($row);
    }
    return $users;
}

/**
 * One user by id, decorated for display, or null if not found. Includes
 * archived users (the print-profile page and restore action both need
 * to be able to look one up regardless of archived state).
 */
function um_fetch_user(mysqli $conn, int $userId): ?array
{
    $stmt = $conn->prepare(
        "SELECT " . UM_USER_SELECT_FIELDS . "
         FROM users u
         LEFT JOIN departments d ON d.department_id = u.department_id
         LEFT JOIN lab_sections ls ON ls.section_id = u.lab_section_id
         WHERE u.user_id = ?"
    );
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ? um_decorate_user($row) : null;
}

/**
 * Several users by id, decorated, in the order of $ids (2026-12-05: the
 * list page gets one page of ids from the records engine, then the full rows
 * from here so the table, the Edit form and the confirm pop-ups share one shape).
 */
function um_fetch_users_by_ids(mysqli $conn, array $ids): array
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids) {
        return [];
    }
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $conn->prepare(
        "SELECT " . UM_USER_SELECT_FIELDS . "
         FROM users u
         LEFT JOIN departments d ON d.department_id = u.department_id
         LEFT JOIN lab_sections ls ON ls.section_id = u.lab_section_id
         WHERE u.user_id IN ($marks)"
    );
    $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
    $stmt->execute();
    $byId = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $byId[(int) $row['id']] = um_decorate_user($row);
    }
    $stmt->close();
    $out = [];
    foreach ($ids as $id) {
        if (isset($byId[$id])) {
            $out[$id] = $byId[$id];
        }
    }
    return $out;
}

/**
 * Archives one account - THE archive step (2026-12-06: moved here from
 * user-management-actions.php's archive_user so an approved account-closure
 * request (includes/account_closure.php) archives exactly the same way).
 * NOT a DELETE: sets users.archived_at, so the account leaves the active
 * roster and can't sign in, while every record that points at it
 * (appointments, prescriptions, lab results, confinements ...) stays.
 * Writes the audit log. Returns null on success or the error to show.
 */
function um_archive_user(mysqli $conn, int $userId, int $adminId, string $why = ''): ?string
{
    require_once __DIR__ . '/../../includes/audit_log.php';
    $existing = um_fetch_user($conn, $userId);
    if (!$existing) {
        return 'User not found.';
    }
    if ($userId === $adminId) {
        return "You can't archive your own account.";
    }
    if (!empty($existing['archived_at'])) {
        return 'This user is already archived.';
    }
    $stmt = $conn->prepare("UPDATE users SET archived_at = NOW() WHERE user_id = ? AND archived_at IS NULL");
    $stmt->bind_param("i", $userId);
    $stmt->execute();
    $stmt->close();

    write_audit_log($conn, $adminId, 'admin', 'user_archived', 'accounts', "Archived {$existing['username']} (" . $existing['full_name'] . ')' . ($why !== '' ? ' - ' . $why : '') . '.', $existing['role'] === 'patient' ? $userId : null);
    return null;
}

<?php
// includes/my_account.php
//
// ONE profile page for every account that isn't a patient (2026-10-15,
// panel revision): doctor/my-profile.php, staff/my-info.php (Front Desk,
// Pharmacy Staff, Storage Inspector), admin/profile.php,
// pharmacist/profile.php and laboratory/my-info.php are thin pages that call
// my_account_handle_post() and my_account_render() from here, so they all
// look and work the same.
//
// What a person can change THEMSELVES: mobile number (+63) - and their
// password (current password first, same rules as sign-up). EMAIL LOCKED
// (2026-10-16, panel revision): it signs in and receives password-reset
// links, so only the admin changes it (User Management); it's shown here,
// but not editable, and anything posted for it is ignored. Instead there is
// an optional BACKUP EMAIL (062_backup_email.sql) people add or change
// themselves - contact only: no sign-in, no password-reset links. Name,
// role, account type, department, lab section and PRC / PTR stay with the
// admin (User Management). Every change goes to the audit trail, which is
// also where "Recent account activity" comes from.
// Patients keep their own, fuller page (patient/profile.php) and use the
// password + activity parts of this file.

require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/audit_log.php';
require_once __DIR__ . '/input_rules.php';
require_once __DIR__ . '/password_reset.php';

const MA_ROLE_LABEL = ['doctor' => 'Doctor', 'staff' => 'Hospital Staff', 'admin' => 'Administrator', 'pharmacist' => 'Pharmacist', 'laboratory' => 'Laboratory', 'patient' => 'Patient'];
const MA_STAFF_TYPE = ['front_desk' => 'Front Desk', 'inventory' => 'Pharmacy Staff', 'storage_inspector' => 'Storage Inspector'];
const MA_ACTIVITY = [
    'login' => ['Signed in', 'in'],
    'password_changed' => ['Password changed', 'key'],
    'password_reset' => ['Password reset by email link', 'key'],
    'contact_updated' => ['Contact details changed', 'edit'],
];

/** The signed-in account with everything the page shows. */
function my_account_load(mysqli $conn, int $userId): ?array
{
    $st = $conn->prepare(
        "SELECT u.*, d.department_name, ls.name AS section_name,
                (SELECT MAX(logged_at) FROM audit_log WHERE user_id = u.user_id AND action = 'login') AS last_login
         FROM users u
         LEFT JOIN departments d ON d.department_id = u.department_id
         LEFT JOIN lab_sections ls ON ls.section_id = u.lab_section_id
         WHERE u.user_id = ?"
    );
    $st->bind_param('i', $userId);
    $st->execute();
    $u = $st->get_result()->fetch_assoc();
    $st->close();
    return $u ?: null;
}

/** Last few sign-ins / password / contact changes from the audit trail. */
function my_account_activity(mysqli $conn, int $userId, int $limit = 6): array
{
    $actions = "'" . implode("','", array_keys(MA_ACTIVITY)) . "'";
    $st = $conn->prepare("SELECT action, details, logged_at FROM audit_log WHERE user_id = ? AND action IN ($actions) ORDER BY logged_at DESC, audit_id DESC LIMIT ?");
    $st->bind_param('ii', $userId, $limit);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    return $rows;
}

/** "Today, 7:58 AM" / "Oct 12, 3:14 PM" / "Oct 12, 2025" */
function my_account_when(?string $ts): string
{
    if (!$ts) {
        return '—';
    }
    $t = strtotime($ts);
    if (date('Y-m-d', $t) === date('Y-m-d')) {
        return 'Today, ' . date('g:i A', $t);
    }
    return date(date('Y', $t) === date('Y') ? 'M j, g:i A' : 'M j, Y', $t);
}

/**
 * Handles this page's POST (update_contact / change_password) and redirects
 * back with a message. Call right after the role guard. $self: the page's
 * own file name.
 */
function my_account_handle_post(mysqli $conn, int $userId, string $self, bool $allowContact = true): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }
    require_csrf($self, 'my_account_flash');
    $action = $_POST['ma_action'] ?? '';
    $u = my_account_load($conn, $userId);
    $back = function (string $type, string $msg, array $fieldErrors = [], array $old = []) use ($self) {
        $_SESSION['my_account_flash'] = ['type' => $type, 'message' => $msg, 'fields' => $fieldErrors, 'old' => $old];
        $pw = array_intersect_key($fieldErrors, ['current_password' => 1, 'new_password' => 1, 'confirm_password' => 1]);
        header('Location: ' . $self . ($type === 'error' ? ($pw ? '#ma-password' : '#ma-contact') : ''));
        exit;
    };
    if (!$u) {
        $back('error', 'Your account could not be found.');
    }

    if ($action === 'update_contact' && $allowContact) {
        $phoneRaw = trim((string) ($_POST['phone_number'] ?? ''));
        $backupEmail = mb_substr(trim((string) ($_POST['backup_email'] ?? '')), 0, 150);
        $errs = [];
        $phone = phone_normalize($phoneRaw);
        if ($backupEmail !== '' && !filter_var($backupEmail, FILTER_VALIDATE_EMAIL)) {
            $errs['backup_email'] = 'Enter a valid email address, or leave it blank.';
        } elseif ($backupEmail !== '' && strcasecmp($backupEmail, (string) $u['email']) === 0) {
            $errs['backup_email'] = 'This is already your main email. Use a different one, or leave it blank.';
        }
        if ($pe = phone_error($phoneRaw)) {
            $errs['phone_number'] = $pe;
            $phone = null;
        }
        if (!$errs && $phone !== null) {
            $st = $conn->prepare("SELECT 1 FROM users WHERE phone_number = ? AND user_id <> ? LIMIT 1");
            $st->bind_param('si', $phone, $userId);
            $st->execute();
            if ($st->get_result()->fetch_row()) {
                $errs['phone_number'] = 'This mobile number is already used by another account.';
            }
            $st->close();
        }
        if ($errs) {
            $back('error', reset($errs), $errs, ['phone_number' => $phoneRaw, 'backup_email' => $backupEmail, 'edit' => 1]);
        }
        $changed = [];
        if ((string) $u['phone_number'] !== (string) $phone) {
            $changed[] = 'mobile number';
        }
        if (strcasecmp((string) ($u['backup_email'] ?? ''), $backupEmail) !== 0) {
            $changed[] = 'backup email';
        }
        $backupValue = $backupEmail !== '' ? $backupEmail : null;
        if (!$changed) {
            $back('ok', 'Nothing changed.');
        }
        $st = $conn->prepare("UPDATE users SET phone_number = ?, backup_email = ? WHERE user_id = ?");
        $st->bind_param('ssi', $phone, $backupValue, $userId);
        $st->execute();
        $st->close();
        write_audit_log($conn, $userId, (string) $u['role'], 'contact_updated', 'account', 'Changed own ' . implode(' and ', $changed) . '.');
        $back('ok', ucfirst(implode(' and ', $changed)) . ' saved.');
    }

    if ($action === 'change_password') {
        $current = (string) ($_POST['current_password'] ?? '');
        $new = (string) ($_POST['new_password'] ?? '');
        $confirm = (string) ($_POST['confirm_password'] ?? '');
        if ($current === '' || !$u['password'] || !password_verify($current, $u['password'])) {
            $back('error', 'Your current password is not correct.', ['current_password' => 'Not correct.']);
        }
        if ($issues = password_rule_issues($new)) {
            $back('error', 'The new password needs ' . implode(', ', $issues) . '.', ['new_password' => 'Doesn\'t meet the rules.']);
        }
        if ($new !== $confirm) {
            $back('error', "The new passwords don't match.", ['confirm_password' => "Doesn't match."]);
        }
        if (password_verify($new, $u['password'])) {
            $back('error', 'The new password is the same as your current one.', ['new_password' => 'Same as current.']);
        }
        $hash = password_hash($new, PASSWORD_DEFAULT);
        $st = $conn->prepare("UPDATE users SET password = ?, failed_attempts = 0, lockout_until = NULL WHERE user_id = ?");
        $st->bind_param('si', $hash, $userId);
        $st->execute();
        $st->close();
        write_audit_log($conn, $userId, (string) $u['role'], 'password_changed', 'account', 'Changed own password.');
        $back('ok', 'Password changed. Use the new one the next time you sign in.');
    }

    $back('error', 'That action could not be done.');
}

/** The "Change password" card (also used on the patient's My Profile). */
function my_account_password_card(): void
{
    $flash = $GLOBALS['ma_flash'] ?? null;
    $fe = $flash['fields'] ?? [];
    $err = fn($k) => isset($fe[$k]) ? ' is-invalid' : '';
?>
    <section class="card ma-card" id="ma-password">
        <div class="ma-ch">
            <h2>Change password</h2>
        </div>
        <form method="POST" class="ma-pw" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="ma_action" value="change_password">
            <label class="ma-f">Current password<input type="password" name="current_password" class="<?= $err('current_password') ?>" autocomplete="new-password" readonly data-ma-noautofill required></label>
            <label class="ma-f">New password<input type="password" name="new_password" id="maNewPw" data-ma-noautofill class="<?= $err('new_password') ?>" autocomplete="new-password" required></label>
            <ul class="ma-rules" id="maRules">
                <li data-rule="len">8 or more characters</li>
                <li data-rule="upper">An uppercase letter</li>
                <li data-rule="num">A number</li>
                <li data-rule="sym">A special character (@, #, !)</li>
            </ul>
            <label class="ma-f">Re-enter new password<input type="password" name="confirm_password" class="<?= $err('confirm_password') ?>" autocomplete="new-password" required></label>
            <button type="submit" class="btn btn-primary ma-pw-btn">Update password</button>
        </form>
    </section>
    <?php /* Show-password eye on these boxes (2026-10-16). */ ?>
    <script src="../assets/js/password-eye.js?v=<?= @filemtime(__DIR__ . '/../assets/js/password-eye.js') ?>" defer></script>
<?php
}

/** The "Recent account activity" card. */
function my_account_activity_card(mysqli $conn, int $userId): void
{
    $rows = my_account_activity($conn, $userId);
?>
    <section class="card ma-card">
        <div class="ma-ch">
            <div>
                <h2>Recent account activity</h2><small>From the audit trail</small>
            </div>
        </div>
        <?php if (!$rows): ?>
            <p class="ma-muted">Nothing recorded yet.</p>
        <?php else: ?>
            <ul class="ma-act">
                <?php foreach ($rows as $r): [$label, $kind] = MA_ACTIVITY[$r['action']] ?? [ucfirst(str_replace('_', ' ', $r['action'])), 'in'];
                    if ($r['action'] === 'contact_updated' && preg_match('/Changed own (.+)\.$/', (string) $r['details'], $m)) {
                        $label = ucfirst($m[1]) . ' changed';
                    } ?>
                    <li><i class="ma-i-<?= $kind ?>" aria-hidden="true"><?= ['in' => '↪', 'key' => '🔑', 'edit' => '✎'][$kind] ?></i>
                        <div><?= htmlspecialchars($label) ?><small><?= htmlspecialchars(my_account_when($r['logged_at'])) ?></small></div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
<?php
}

/** Reads and clears this page's message (call before any output). */
function my_account_take_flash(): ?array
{
    $f = $_SESSION['my_account_flash'] ?? null;
    unset($_SESSION['my_account_flash']);
    $GLOBALS['ma_flash'] = $f;
    return $f;
}

/**
 * The page content (inside <main>). $opts: title ('My Profile' / 'My Info').
 */
function my_account_render(mysqli $conn, int $userId, array $opts = []): void
{
    $u = my_account_load($conn, $userId);
    if (!$u) {
        echo '<p>Your account could not be found.</p>';
        return;
    }
    $flash = $GLOBALS['ma_flash'] ?? null;
    $fe = $flash['fields'] ?? [];
    $old = $flash['old'] ?? [];
    $editing = !empty($old['edit']);
    $h = fn($v) => htmlspecialchars((string) $v);
    $role = (string) $u['role'];
    $isDoctor = $role === 'doctor';
    $isLab = $role === 'laboratory';

    $name = trim(($isDoctor ? 'Dr. ' : '') . $u['first_name'] . ' ' . ($u['middle_name'] ? mb_substr($u['middle_name'], 0, 1) . '. ' : '') . $u['last_name']);
    $initials = strtoupper(mb_substr($u['first_name'], 0, 1) . mb_substr($u['last_name'], 0, 1));
    $kind = MA_ROLE_LABEL[$role] ?? ucfirst($role);
    if ($role === 'staff') {
        $kind .= ' · ' . (MA_STAFF_TYPE[$u['staff_type']] ?? 'Staff');
    } elseif ($isDoctor && $u['department_name']) {
        $kind .= ' · ' . $u['department_name'];
    } elseif ($isLab) {
        $kind = ($u['lab_position'] === 'pathologist' ? 'Pathologist' : 'Medical Technologist') . ' · ' . ($u['lab_position'] === 'pathologist' ? 'All sections' : ($u['section_name'] ?: 'All sections'));
    }
    $status = !(int) $u['is_active'] ? ['Deactivated', 'bad'] : (in_array($u['status'], ['blocked'], true) ? ['Blocked', 'bad'] : ['Active', 'ok']);
    $chips = array_filter([
        $u['prc_license_no'] ? 'PRC ' . $u['prc_license_no'] : null,
        $isDoctor && $u['ptr_no'] ? 'PTR ' . $u['ptr_no'] : null,
        $u['username'] ? '@' . $u['username'] : null,
    ]);
    $locked = $isDoctor ? 'Your name, role, department, PRC and PTR' : ($isLab ? 'Your name, position, laboratory section and PRC' : ($role === 'staff' ? 'Your name, role and account type' : 'Your name and role'));
?>
    <header class="page-header">
        <div>
            <h1><?= $h($opts['title'] ?? 'My Info') ?></h1>
            <p class="page-subtitle">Your account details. You can change your contact details and password here.</p>
        </div>
        <div class="header-actions"><span class="header-date"><?= $h(date('F j, Y')) ?></span></div>
    </header>

    <?php if ($flash): ?>
        <div class="ma-flash <?= $flash['type'] === 'error' ? 'is-error' : '' ?>" role="<?= $flash['type'] === 'error' ? 'alert' : 'status' ?>"><?= $h($flash['message']) ?></div>
    <?php endif; ?>

    <section class="ma-hero">
        <div class="ma-av"><?= $h($initials) ?></div>
        <div class="ma-who">
            <h2><?= $h($name) ?></h2>
            <p><?= $h($kind) ?></p>
            <?php if ($chips): ?><div class="ma-chips"><?php foreach ($chips as $c): ?><span><?= $h($c) ?></span><?php endforeach; ?></div><?php endif; ?>
        </div>
        <div class="ma-meta">
            <span class="ma-status ma-<?= $status[1] ?>">● <?= $status[0] ?></span>
            <span>Member since <b><?= $h($u['created_at'] ? date('F Y', strtotime($u['created_at'])) : '—') ?></b></span>
            <span>Last sign-in <b><?= $h(my_account_when($u['last_login'])) ?></b></span>
        </div>
    </section>

    <div class="ma-cols">
        <div>
            <section class="card ma-card" id="ma-contact">
                <div class="ma-ch">
                    <div>
                        <h2>Contact details</h2><small>Your email also works for signing in</small>
                    </div>
                    <button type="button" class="btn btn-secondary btn-sm" id="maEdit" <?= $editing ? ' hidden' : '' ?>>✎ Edit</button>
                </div>
                <dl class="ma-dl" id="maContactView" <?= $editing ? ' hidden' : '' ?>>
                    <div>
                        <dt>Mobile number</dt>
                        <dd><?= $u['phone_number'] ? $h(phone_display($u['phone_number'])) : '<span class="ma-muted">Not set</span>' ?></dd>
                    </div>
                    <div>
                        <dt>Email</dt>
                        <dd><?= $u['email'] ? $h($u['email']) : '<span class="ma-muted">Not set</span>' ?></dd>
                    </div>
                    <div>
                        <dt>Backup email</dt>
                        <dd><?= !empty($u['backup_email']) ? $h($u['backup_email']) : '<span class="ma-muted">Not set</span>' ?><small>Optional &middot; for contact only, not for signing in</small></dd>
                    </div>
                    <div>
                        <dt>Username</dt>
                        <dd><?= $h($u['username'] ?: '—') ?><small>Sign in with this or your email</small></dd>
                    </div>
                    <div>
                        <dt>Sex · Birthdate</dt>
                        <dd><?= $h(implode(' · ', array_filter([$u['sex'] ? ucfirst($u['sex']) : null, $u['birthdate'] ? date('M j, Y', strtotime($u['birthdate'])) : null])) ?: '—') ?></dd>
                    </div>
                </dl>
                <form method="POST" class="ma-edit" id="maContactForm" <?= $editing ? '' : ' hidden' ?>>
                    <?= csrf_field() ?>
                    <input type="hidden" name="ma_action" value="update_contact">
                    <div class="ma-g2">
                        <label class="ma-f">Mobile number
                            <input type="tel" name="phone_number" required class="<?= isset($fe['phone_number']) ? 'is-invalid' : '' ?>" value="<?= $h(phone_local($old['phone_number'] ?? $u['phone_number'])) ?: $h($old['phone_number'] ?? '') ?>">
                            <?php if (isset($fe['phone_number'])): ?><span class="ma-ferr"><?= $h($fe['phone_number']) ?></span><?php endif; ?>
                        </label>
                        <label class="ma-f">Email
                            <input type="email" value="<?= $h($u['email']) ?>" readonly disabled title="Signs you in and receives password-reset links. Ask the administrator to change it.">
                            <span class="ma-lock">Locked &middot; ask the administrator to change it</span>
                        </label>
                        <label class="ma-f">Backup email <em>(optional)</em>
                            <input type="email" name="backup_email" maxlength="150" placeholder="e.g. juan.backup@example.com" class="<?= isset($fe['backup_email']) ? 'is-invalid' : '' ?>" value="<?= $h($old['backup_email'] ?? ($u['backup_email'] ?? '')) ?>">
                            <?php if (isset($fe['backup_email'])): ?><span class="ma-ferr"><?= $h($fe['backup_email']) ?></span><?php else: ?><span class="ma-hint">For contact only &mdash; not for signing in</span><?php endif; ?>
                        </label>
                    </div>
                    <div class="ma-acts">
                        <a class="btn btn-secondary" href="<?= $h(basename($_SERVER['SCRIPT_NAME'])) ?>">Cancel</a>
                        <button type="submit" class="btn btn-primary">Save changes</button>
                    </div>
                </form>
            </section>

            <section class="card ma-card">
                <div class="ma-ch">
                    <h2>Work details</h2>
                </div>
                <dl class="ma-dl">
                    <div>
                        <dt>Role</dt>
                        <dd><?= $h(MA_ROLE_LABEL[$role] ?? ucfirst($role)) ?></dd>
                    </div>
                    <?php if ($role === 'staff'): ?>
                        <div>
                            <dt>Account type</dt>
                            <dd><?= $h(MA_STAFF_TYPE[$u['staff_type']] ?? '—') ?></dd>
                        </div>
                    <?php endif; ?>
                    <?php if ($isDoctor): ?>
                        <div>
                            <dt>Department</dt>
                            <dd><?= $h($u['department_name'] ?: '— (ask the admin)') ?></dd>
                        </div>
                    <?php endif; ?>
                    <?php if ($isLab): ?>
                        <div>
                            <dt>Position</dt>
                            <dd><?= $h($u['lab_position'] === 'pathologist' ? 'Pathologist' : 'Medical Technologist') ?></dd>
                        </div>
                        <div>
                            <dt>Laboratory section</dt>
                            <dd><?= $h($u['lab_position'] === 'pathologist' ? 'All sections (verifies results)' : ($u['section_name'] ?: 'All sections (unassigned)')) ?></dd>
                        </div>
                    <?php endif; ?>
                    <?php if ($isDoctor || $isLab): ?>
                        <div>
                            <dt>PRC License No.</dt>
                            <dd><?= $u['prc_license_no'] ? $h($u['prc_license_no']) : '<span class="ma-muted">Not on file — ask the admin</span>' ?><?= $isDoctor ? '<small>Printed on your reseta</small>' : '' ?></dd>
                        </div>
                    <?php endif; ?>
                    <?php if ($isDoctor): ?>
                        <div>
                            <dt>PTR No.</dt>
                            <dd><?= $u['ptr_no'] ? $h($u['ptr_no']) : '<span class="ma-muted">Not on file — ask the admin</span>' ?><small>Printed on your reseta</small></dd>
                        </div>
                    <?php endif; ?>
                    <div>
                        <dt>Account created</dt>
                        <dd><?= $h($u['created_at'] ? date('M j, Y', strtotime($u['created_at'])) : '—') ?></dd>
                    </div>
                    <div>
                        <dt>Account</dt>
                        <dd><?= $h($status[0]) ?></dd>
                    </div>
                </dl>
                <p class="ma-lock">🔒 <?= $h($locked) ?> are set by the admin in User Management. Ask the admin if something is wrong.</p>
            </section>

            <?php if ($isDoctor) {
                my_account_duty_card($conn, $userId);
            } ?>
        </div>
        <div>
            <?php my_account_password_card(); ?>
            <?php my_account_activity_card($conn, $userId); ?>
        </div>
    </div>
<?php
}

/** Doctor: the next 7 days from the real schedule (weekly + overrides). */
function my_account_duty_card(mysqli $conn, int $doctorId): void
{
    require_once __DIR__ . '/schedule_resolver.php';
    $labels = ['emergency_leave' => 'Emergency leave', 'training' => 'Training', 'meeting' => 'Meeting', 'unavailable' => 'Unavailable'];
?>
    <section class="card ma-card">
        <div class="ma-ch">
            <div>
                <h2>My duty this week</h2><small>From your schedule — set by the admin</small>
            </div><a href="my-schedule.php" class="ma-link">My Schedule →</a>
        </div>
        <table class="ma-duty">
            <?php for ($i = 0; $i < 7; $i++):
                $d = date('Y-m-d', strtotime("+$i days"));
                $s = resolve_effective_schedule($conn, $doctorId, $d);
                $hours = $s['start'] && $s['end'] ? date('g:i A', strtotime($s['start'])) . ' – ' . date('g:i A', strtotime($s['end'])) : ''; ?>
                <tr>
                    <td><?= $i === 0 ? 'Today, ' : '' ?><?= htmlspecialchars(date('D, M j', strtotime($d))) ?></td>
                    <td>
                        <?php if ($s['on_duty']): ?>
                            <?= htmlspecialchars($hours) ?>
                            <?php if ($s['calendar_status'] === 'half_day'): ?><span class="insp-pill warn">Half day</span><?php elseif ($i === 0): ?><span class="insp-pill ok">On duty</span><?php endif; ?>
                        <?php elseif ($s['calendar_status'] === 'leave'): ?>
                            <span class="insp-pill bad"><?= htmlspecialchars($labels[$s['override_status']] ?? 'On leave') ?></span> <?= htmlspecialchars((string) $s['reason']) ?>
                        <?php else: ?>
                            <span class="insp-pill gray">Off</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endfor; ?>
        </table>
    </section>
<?php
}

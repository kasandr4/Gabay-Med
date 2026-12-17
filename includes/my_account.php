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
// but not editable, and anything posted for it is ignored. The optional
// backup email (062_backup_email.sql) was removed on 2026-12-09: one email
// per account. users.backup_email is left in the database, unused. Name,
// role, account type, department, lab section and PRC / PTR stay with the
// admin (User Management). Every change goes to the audit trail, which is
// also where "Recent account activity" comes from.
// Patients keep their own, fuller page (patient/profile.php) and use the
// password + activity parts of this file.

require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/audit_log.php';
require_once __DIR__ . '/input_rules.php';
require_once __DIR__ . '/password_reset.php';

const MA_ROLE_LABEL = ['doctor' => 'Doctor', 'staff' => 'Hospital Staff', 'admin' => 'Administrator', 'pharmacist' => 'Head Pharmacist', 'laboratory' => 'Laboratory', 'patient' => 'Patient'];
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
        $errs = [];
        $phone = phone_normalize($phoneRaw);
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
            $back('error', reset($errs), $errs, ['phone_number' => $phoneRaw, 'edit' => 1]);
        }
        $changed = [];
        if ((string) $u['phone_number'] !== (string) $phone) {
            $changed[] = 'mobile number';
        }
        if (!$changed) {
            $back('ok', 'Nothing changed.');
        }
        $st = $conn->prepare("UPDATE users SET phone_number = ? WHERE user_id = ?");
        $st->bind_param('si', $phone, $userId);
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
            $m = 'Your current password is not correct.';
            $back('error', $m, ['current_password' => $m]);
        }
        if ($issues = password_rule_issues($new)) {
            $m = 'The new password needs ' . implode(', ', $issues) . '.';
            $back('error', $m, ['new_password' => $m]);
        }
        if ($new !== $confirm) {
            $m = "The new passwords don't match.";
            $back('error', $m, ['confirm_password' => $m]);
        }
        if (password_verify($new, $u['password'])) {
            $m = 'The new password is the same as your current one.';
            $back('error', $m, ['new_password' => $m]);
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

/**
 * Hands this page's field errors to assets/js/form-validate.js (red field,
 * message under it, one shake). Printed once per page. "Re-enter new
 * password" is left out: input-guard.js already checks that box live and
 * would leave it stuck red. (2026-12-12)
 */
function my_account_field_errors_script(): void
{
    static $done = false;
    $fe = $GLOBALS['ma_flash']['fields'] ?? [];
    unset($fe['confirm_password']);
    if ($done || !$fe) {
        return;
    }
    $done = true;
    echo '<script>window.formFieldErrors = Object.assign(window.formFieldErrors || {}, ' . json_encode($fe, JSON_HEX_TAG | JSON_HEX_AMP) . ');</script>';
}

/** The "Change password" card (also used on the patient's My Profile). */
function my_account_password_card(): void
{
    $flash = $GLOBALS['ma_flash'] ?? null;
    $fe = $flash['fields'] ?? [];
    $err = fn($k) => isset($fe[$k]) ? ' is-invalid' : '';
    my_account_field_errors_script();
?>
    <section class="card ma-card" id="ma-password">
        <div class="ma-ch">
            <h2>Change password</h2>
        </div>
        <form method="POST" class="ma-pw" autocomplete="off">
            <?= csrf_field() ?>
            <input type="hidden" name="ma_action" value="change_password">
            <label class="ma-f">Current password<input type="password" name="current_password" class="<?= $err('current_password') ?>" autocomplete="new-password" readonly data-ma-noautofill required></label>
            <label class="ma-f">New password<input type="password" name="new_password" id="maNewPw" data-ma-noautofill data-ff-rule="password" class="<?= $err('new_password') ?>" autocomplete="new-password" required></label>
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
    my_account_field_errors_script();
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
                            <input type="tel" name="phone_number" required data-ff-rule="mobile" class="<?= isset($fe['phone_number']) ? 'is-invalid' : '' ?>" value="<?= $h(phone_local($old['phone_number'] ?? $u['phone_number'])) ?: $h($old['phone_number'] ?? '') ?>">
                        </label>
                        <label class="ma-f">Email
                            <input type="email" value="<?= $h($u['email']) ?>" readonly disabled title="Signs you in and receives password-reset links. Ask the administrator to change it.">
                            <span class="ma-lock">Locked &middot; ask the administrator to change it</span>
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

/**
 * Doctor: the whole month from the real schedule (2026-12-17, was the next
 * 7 days as a list). Same source as before - resolve_effective_schedule()
 * for each date: the admin's published duty calendar, with leave and
 * half-day overrides on top. ?duty=YYYY-MM moves between months (six back,
 * six ahead); the links land on #duty so the page doesn't jump to the top.
 */
function my_account_duty_card(mysqli $conn, int $doctorId): void
{
    require_once __DIR__ . '/duty_calendar.php'; // dc_month_start(), dc_is_published(), DC_LEAVE_LABELS (loads schedule_resolver.php)

    $thisMonth = date('Y-m-01');
    $monthStart = dc_month_start((string) ($_GET['duty'] ?? '')) ?? $thisMonth;
    $minMonth = date('Y-m-01', strtotime($thisMonth . ' -6 months'));
    $maxMonth = date('Y-m-01', strtotime($thisMonth . ' +6 months'));
    if ($monthStart < $minMonth || $monthStart > $maxMonth) {
        $monthStart = $thisMonth;
    }
    $prev = date('Y-m', strtotime($monthStart . ' -1 month'));
    $next = date('Y-m', strtotime($monthStart . ' +1 month'));
    $hasPrev = $prev . '-01' >= $minMonth;
    $hasNext = $next . '-01' <= $maxMonth;
    $today = date('Y-m-d');
    $published = dc_is_published($conn, $doctorId, $monthStart);

    // Short hours for a cell: "8 AM–5 PM", minutes only when not :00.
    $t = function (?string $hms): string {
        if (!$hms) return '';
        $ts = strtotime($hms);
        return date((int) date('i', $ts) === 0 ? 'g' : 'g:i', $ts) . "\u{00A0}" . date('A', $ts); // "8 AM" never splits
    };

    $daysInMonth = (int) date('t', strtotime($monthStart));
    $lead = (int) date('w', strtotime($monthStart)); // 0 = Sunday: blank cells before day 1
    $cells = [];
    $count = ['duty' => 0, 'half' => 0, 'leave' => 0];
    for ($day = 1; $day <= $daysInMonth; $day++) {
        $d = sprintf('%s-%02d', substr($monthStart, 0, 7), $day);
        $s = resolve_effective_schedule($conn, $doctorId, $d);
        $hours = ($s['start'] && $s['end']) ? $t($s['start']) . '–' . $t($s['end']) : '';
        if ($s['on_duty'] && $s['calendar_status'] === 'half_day') {
            $kind = 'half';
            $label = 'Half day';
        } elseif ($s['on_duty']) {
            $kind = 'duty';
            $label = 'On duty';
        } elseif ($s['calendar_status'] === 'leave') {
            $kind = 'leave';
            $label = DC_LEAVE_LABELS[$s['override_status']] ?? 'On leave';
            $hours = '';
        } else {
            $kind = 'off';
            $label = 'Off';
            $hours = '';
        }
        if (isset($count[$kind])) $count[$kind]++;
        $cells[] = [
            'date' => $d, 'day' => $day, 'kind' => $kind, 'label' => $label, 'hours' => $hours,
            'reason' => trim((string) ($s['reason'] ?? '')),
            'today' => $d === $today, 'past' => $d < $today,
        ];
    }
    $plural = fn(int $n, string $word) => $n . ' ' . $word . ($n === 1 ? '' : 's');
?>
    <section class="card ma-card ma-cal-card" id="duty">
        <div class="ma-ch">
            <div>
                <h2>My duty this month</h2><small>From your schedule — set by the admin</small>
            </div><a href="my-schedule.php" class="ma-link">My Schedule →</a>
        </div>

        <div class="ma-cal-bar">
            <?php if ($hasPrev): ?>
                <a class="ma-cal-nav" href="?duty=<?= $prev ?>#duty" aria-label="Previous month">&lsaquo;</a>
            <?php else: ?>
                <span class="ma-cal-nav" aria-hidden="true">&lsaquo;</span>
            <?php endif; ?>
            <strong class="ma-cal-month"><?= htmlspecialchars(date('F Y', strtotime($monthStart))) ?></strong>
            <?php if ($hasNext): ?>
                <a class="ma-cal-nav" href="?duty=<?= $next ?>#duty" aria-label="Next month">&rsaquo;</a>
            <?php else: ?>
                <span class="ma-cal-nav" aria-hidden="true">&rsaquo;</span>
            <?php endif; ?>
            <?php if ($monthStart !== $thisMonth): ?>
                <a class="ma-cal-today" href="?duty=<?= date('Y-m') ?>#duty">This month</a>
            <?php endif; ?>
        </div>

        <?php if (!$published): ?>
            <p class="ma-cal-note">The admin hasn't published your duty calendar for <?= htmlspecialchars(date('F', strtotime($monthStart))) ?> yet.</p>
        <?php else: ?>
            <p class="ma-cal-sum"><span class="num"><?= $plural($count['duty'] + $count['half'], 'duty day') ?></span><?php if ($count['half']): ?> · <span class="num"><?= $plural($count['half'], 'half day') ?></span><?php endif; ?><?php if ($count['leave']): ?> · <span class="num"><?= $plural($count['leave'], 'leave day') ?></span><?php endif; ?></p>
        <?php endif; ?>

        <div class="ma-cal" role="table" aria-label="Duty calendar, <?= htmlspecialchars(date('F Y', strtotime($monthStart))) ?>">
            <div class="ma-cal-row ma-cal-head" role="row">
                <?php foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $wd): ?>
                    <span role="columnheader"><?= $wd ?></span>
                <?php endforeach; ?>
            </div>
            <div class="ma-cal-grid" role="rowgroup">
                <?php for ($i = 0; $i < $lead; $i++): ?><span class="ma-cal-day is-blank" aria-hidden="true"></span><?php endfor; ?>
                <?php foreach ($cells as $c):
                    $title = date('l, F j', strtotime($c['date'])) . ': ' . $c['label'] . ($c['hours'] ? ', ' . $c['hours'] : '') . ($c['reason'] !== '' ? ' (' . $c['reason'] . ')' : ''); ?>
                    <div class="ma-cal-day is-<?= $c['kind'] ?><?= $c['today'] ? ' is-today' : '' ?><?= $c['past'] ? ' is-past' : '' ?>" role="cell" title="<?= htmlspecialchars($title) ?>" aria-label="<?= htmlspecialchars($title) ?>">
                        <span class="ma-cal-n num"><?= $c['day'] ?></span>
                        <?php // No hours in the cells (2026-12-17): the status only; the hours stay in the tooltip / screen-reader label. ?>
                        <?php if ($c['kind'] === 'leave'): ?>
                            <span class="ma-cal-t" aria-hidden="true"><span class="ma-cal-long"><?= htmlspecialchars($c['label']) ?></span><span class="ma-cal-short">Leave</span></span>
                        <?php else: ?>
                            <span class="ma-cal-t" aria-hidden="true"><?= htmlspecialchars($c['label']) ?></span>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <ul class="ma-cal-key" aria-label="Legend">
            <li><i class="k-duty"></i>On duty</li>
            <li><i class="k-half"></i>Half day</li>
            <li><i class="k-leave"></i>Leave</li>
            <li><i class="k-off"></i>Off</li>
        </ul>
    </section>
<?php
}

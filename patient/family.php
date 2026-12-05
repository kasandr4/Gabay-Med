<?php
// patient/family.php
// My Family (2026-10-12, panel revision: "how does a child schedule an
// appointment?"). The parent adds each child under 18 here. Each child
// gets their OWN patient record (own history, prescriptions, lab
// results) with guardian_id = this account - but no login, and no phone
// or email of their own; the parent's contact details are used and
// notifications about the child come to the parent
// (includes/notifications.php). See 055_family_members.sql.

require_once '../includes/auth_guard.php';
require_role('patient');
require_once '../config/db.php';
require_active_patient($conn);
require_once '../includes/csrf.php';
require_once '../includes/family.php';
require_once '../includes/input_rules.php';

$active_page = 'family';
$parent_id = (int) $_SESSION['user_id'];

$errors = [];
$field_errors = [];
$flash = $_SESSION['family_flash'] ?? null;
if (is_array($flash)) {
    $flash = $flash['message'] ?? null; // require_csrf()'s shape
}
unset($_SESSION['family_flash']);

// Which child is being edited (?edit=ID), or the add form (?add=1).
$edit_id = (int) ($_GET['edit'] ?? $_POST['child_id'] ?? 0);
$show_form = isset($_GET['add']) || $edit_id > 0 || $_SERVER['REQUEST_METHOD'] === 'POST';

$form = ['first_name' => '', 'middle_name' => '', 'last_name' => '', 'sex' => '', 'birthdate' => '', 'relationship' => ''];

// The parent's own record - their address is copied to a new child.
$stmt = $conn->prepare("SELECT first_name, last_name, sex, phone_number, email, address, address_street, address_barangay, address_city, address_province, address_region, address_postal_code, address_psgc_code FROM users WHERE user_id = ?");
$stmt->bind_param('i', $parent_id);
$stmt->execute();
$parent = $stmt->get_result()->fetch_assoc();
$stmt->close();

if ($edit_id > 0 && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $children = family_children($conn, $parent_id);
    if (!isset($children[$edit_id])) {
        header('Location: family.php');
        exit;
    }
    $c = $children[$edit_id];
    $form = [
        'first_name' => $c['first_name'],
        'middle_name' => $c['middle_name'] ?? '',
        'last_name' => $c['last_name'],
        'sex' => $c['sex'],
        'birthdate' => $c['birthdate'],
        'relationship' => $c['guardian_relationship'],
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf('family.php', 'family_flash');
    foreach (array_keys($form) as $k) {
        $form[$k] = trim((string) ($_POST[$k] ?? ''));
    }

    // Letters only (2026-10-15, includes/input_rules.php).
    foreach (['first_name' => ['First name', true], 'middle_name' => ['Middle name', false], 'last_name' => ['Last name', true]] as $nk => [$nl, $nr]) {
        if ($np = name_error($form[$nk], $nl, $nr)) $field_errors[$nk] = $np;
    }
    if (mb_strlen($form['first_name']) > 50 || mb_strlen($form['middle_name']) > 50 || mb_strlen($form['last_name']) > 50) {
        $errors[] = 'Names can be at most 50 characters.';
    }
    if (!in_array($form['sex'], ['male', 'female'], true)) $field_errors['sex'] = 'Please select the sex.';
    if ($e = validate_child_birthdate($form['birthdate'])) $field_errors['birthdate'] = $e;
    if (!in_array($form['relationship'], FAMILY_RELATIONSHIPS, true)) $field_errors['relationship'] = 'Please select the relationship.';

    if ($edit_id > 0 && !isset(family_children($conn, $parent_id)[$edit_id])) {
        $errors[] = 'That family member is not linked to your account.';
    }

    if (!$errors && !$field_errors) {
        $middle = $form['middle_name'] !== '' ? $form['middle_name'] : null;
        if ($edit_id > 0) {
            $stmt = $conn->prepare(
                "UPDATE users SET first_name = ?, middle_name = ?, last_name = ?, sex = ?, birthdate = ?, guardian_relationship = ?
                 WHERE user_id = ? AND guardian_id = ? AND role = 'patient'"
            );
            $stmt->bind_param('ssssssii', $form['first_name'], $middle, $form['last_name'], $form['sex'], $form['birthdate'], $form['relationship'], $edit_id, $parent_id);
            $stmt->execute();
            $stmt->close();
            $_SESSION['family_flash'] = $form['first_name'] . "'s details were updated.";
        } else {
            // No login, no phone / email: role patient, account_status
            // guest, password NULL. Address copied from the parent.
            $stmt = $conn->prepare(
                "INSERT INTO users
                    (role, status, account_status, guardian_id, guardian_relationship, phone_number, email, password,
                     first_name, middle_name, last_name, sex, birthdate,
                     address, address_street, address_barangay, address_city, address_province, address_region, address_postal_code, address_psgc_code,
                     is_active)
                 VALUES ('patient', 'active', 'guest', ?, ?, NULL, NULL, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)"
            );
            $stmt->bind_param(
                'issssssssssssss',
                $parent_id,
                $form['relationship'],
                $form['first_name'],
                $middle,
                $form['last_name'],
                $form['sex'],
                $form['birthdate'],
                $parent['address'],
                $parent['address_street'],
                $parent['address_barangay'],
                $parent['address_city'],
                $parent['address_province'],
                $parent['address_region'],
                $parent['address_postal_code'],
                $parent['address_psgc_code']
            );
            $stmt->execute();
            $stmt->close();
            $_SESSION['family_flash'] = $form['first_name'] . ' was added. You can now book appointments for them.';
        }
        header('Location: family.php');
        exit;
    }
}

$people = family_people($conn, $parent_id);
$children = array_filter($people, fn($p) => !$p['is_self']);

// Each child's next upcoming appointment, for the cards.
$upcoming = [];
if ($children) {
    $ids = implode(',', array_map('intval', array_keys($children)));
    $res = $conn->query(
        "SELECT a.patient_id, a.slot_start, dep.department_name
         FROM appointments a JOIN departments dep ON dep.department_id = a.department_id
         WHERE a.patient_id IN ($ids) AND a.status IN ('pending', 'confirmed')
         ORDER BY a.slot_start ASC"
    );
    foreach ($res as $r) {
        $upcoming[(int) $r['patient_id']] ??= $r;
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Family - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/booking.css">
    <link rel="stylesheet" href="../assets/css/family.css?v=<?= @filemtime(__DIR__ . '/../assets/css/family.css') ?>">
</head>

<body>
    <div class="app-layout">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">

            <div class="page-header">
                <h1 class="page-title">My Family</h1>
                <p class="page-subtitle">Children under 18 you book appointments for. Each child has their own medical record.</p>
            </div>

            <?php if ($flash): ?>
                <div class="family-flash"><?= htmlspecialchars($flash) ?></div>
            <?php endif; ?>

            <?php if (!$show_form):
                $me = null;
                foreach ($people as $pp) {
                    if ($pp['is_self']) {
                        $me = $pp;
                        break;
                    }
                }
                $initialsOf = fn(array $p) => strtoupper(mb_substr($p['first_name'], 0, 1) . mb_substr(preg_replace('/^.*\s/', '', $p['name']), 0, 1));
            ?>
                <!-- Account holder (2026-10-12 redesign) -->
                <?php if ($me): ?>
                    <section class="fam-holder">
                        <span class="fam-avatar fam-avatar-lg"><?= htmlspecialchars($initialsOf($me)) ?></span>
                        <div class="fam-holder-info">
                            <div class="fam-holder-name"><?= htmlspecialchars($me['name']) ?> <span class="fam-tag">You</span></div>
                            <div class="fam-meta">Account holder<?= $me['sex'] ? ' · ' . htmlspecialchars(ucfirst($me['sex'])) : '' ?><?= $me['age_label'] !== '' ? ' · ' . htmlspecialchars($me['age_label']) : '' ?></div>
                        </div>
                        <div class="fam-holder-contact">
                            <span class="fam-contact-label">Contact used for your children</span>
                            <span><?= htmlspecialchars($parent['phone_number'] ?? '—') ?></span>
                            <span><?= htmlspecialchars($parent['email'] ?? '—') ?></span>
                        </div>
                    </section>
                <?php endif; ?>

                <div class="fam-section-head">
                    <div>
                        <h2>Children <?php if ($children): ?><span class="fam-count"><?= count($children) ?></span><?php endif; ?></h2>
                        <p>Each child has their own record &mdash; appointments, prescriptions and lab results.</p>
                    </div>
                </div>

                <?php if (!$children): ?>
                    <!-- Empty state -->
                    <section class="fam-empty">
                        <div class="fam-empty-icon" aria-hidden="true">
                            <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path>
                                <circle cx="9" cy="7" r="4"></circle>
                                <path d="M23 21v-2a4 4 0 0 0-3-3.87"></path>
                                <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
                            </svg>
                        </div>
                        <h3>No children added yet</h3>
                        <p>Add a child under 18 to book their check-ups and keep their records in one place.</p>
                        <ul class="fam-benefits">
                            <li><span>📅</span>
                                <div><b>Book for them</b>Pick them under &ldquo;Who is this appointment for?&rdquo; &mdash; a Pediatrics doctor is assigned.</div>
                            </li>
                            <li><span>📁</span>
                                <div><b>Their own record</b>History, prescriptions and lab results in their name, not yours.</div>
                            </li>
                            <li><span>🔔</span>
                                <div><b>Updates come to you</b>Notifications and results for them arrive on your account.</div>
                            </li>
                        </ul>
                        <a class="btn btn-primary fam-empty-cta" href="family.php?add=1">+ Add a child</a>
                    </section>
                <?php else: ?>
                    <div class="fam-grid">
                        <?php foreach ($children as $id => $c):
                            $sexClass = $c['sex'] === 'female' ? 'is-f' : ($c['sex'] === 'male' ? 'is-m' : '');
                        ?>
                            <article class="fam-card">
                                <div class="fam-card-top">
                                    <span class="fam-avatar <?= $sexClass ?>"><?= htmlspecialchars($initialsOf($c)) ?></span>
                                    <div>
                                        <div class="fam-card-name"><?= htmlspecialchars($c['name']) ?></div>
                                        <div class="fam-meta"><?= htmlspecialchars($c['relationship'] ?? 'Child') ?><?= $c['sex'] ? ' · ' . htmlspecialchars(ucfirst($c['sex'])) : '' ?> · <?= htmlspecialchars($c['age_label']) ?></div>
                                    </div>
                                    <a class="fam-edit" href="family.php?edit=<?= (int) $id ?>" title="Edit <?= htmlspecialchars($c['first_name']) ?>" aria-label="Edit <?= htmlspecialchars($c['first_name']) ?>">
                                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M12 20h9"></path>
                                            <path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z"></path>
                                        </svg>
                                    </a>
                                </div>
                                <dl class="fam-facts">
                                    <div>
                                        <dt>Born</dt>
                                        <dd><?= $c['birthdate'] ? htmlspecialchars(date('M j, Y', strtotime($c['birthdate']))) : '—' ?></dd>
                                    </div>
                                    <div>
                                        <dt>Next visit</dt>
                                        <dd>
                                            <?php if (isset($upcoming[$id])): ?>
                                                <span class="fam-next"><?= htmlspecialchars(date('M j, g:i A', strtotime($upcoming[$id]['slot_start']))) ?></span>
                                                <small><?= htmlspecialchars($upcoming[$id]['department_name']) ?></small>
                                            <?php else: ?>
                                                <span class="fam-none">None booked</span>
                                            <?php endif; ?>
                                        </dd>
                                    </div>
                                </dl>
                                <div class="fam-card-actions">
                                    <?php if (isset($upcoming[$id])): ?>
                                        <span class="btn btn-secondary fam-btn is-disabled" title="One upcoming appointment at a time">Booked</span>
                                    <?php else: ?>
                                        <a class="btn btn-primary fam-btn" href="book-appointment.php?for=<?= (int) $id ?>">Book appointment</a>
                                    <?php endif; ?>
                                    <a class="btn btn-secondary fam-btn" href="appointment-history.php?person=<?= (int) $id ?>">Records</a>
                                </div>
                            </article>
                        <?php endforeach; ?>
                        <a class="fam-card fam-card-add" href="family.php?add=1">
                            <span class="fam-plus">+</span>
                            <b>Add a child</b>
                            <small>Under 18</small>
                        </a>
                    </div>
                <?php endif; ?>

                <p class="fam-note">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="12" cy="12" r="10"></circle>
                        <line x1="12" y1="16" x2="12" y2="12"></line>
                        <line x1="12" y1="8" x2="12.01" y2="8"></line>
                    </svg>
                    Children can't log in. When a child turns 18, they create their own account.
                </p>
            <?php else: ?>
                <section class="card family-form-card">
                    <h2 class="card-title"><?= $edit_id > 0 ? 'Edit ' . htmlspecialchars($form['first_name']) : 'Add a child' ?></h2>
                    <p class="family-hint">For children under 18. Contact details are yours — the child doesn't need a phone or email.</p>

                    <?php if ($errors): ?>
                        <div class="family-error"><?= htmlspecialchars(implode(' ', $errors)) ?></div>
                    <?php endif; ?>

                    <form method="POST" action="family.php" novalidate>
                        <?= csrf_field() ?>
                        <?php if ($edit_id > 0): ?><input type="hidden" name="child_id" value="<?= (int) $edit_id ?>"><?php endif; ?>
                        <div class="family-form">
                            <?php
                            $field = function (string $name, string $label, bool $required, string $html) use ($field_errors) {
                                echo '<label class="family-field' . (isset($field_errors[$name]) ? ' has-error' : '') . '"><span>' . htmlspecialchars($label) . ($required ? ' <em>*</em>' : '') . '</span>' . $html;
                                if (isset($field_errors[$name])) echo '<small class="family-field-error">' . htmlspecialchars($field_errors[$name]) . '</small>';
                                echo '</label>';
                            };
                            $field('first_name', 'First name', true, '<input type="text" name="first_name" class="form-input" maxlength="50" value="' . htmlspecialchars($form['first_name']) . '" required>');
                            $field('middle_name', 'Middle name', false, '<input type="text" name="middle_name" class="form-input" maxlength="50" placeholder="Optional" value="' . htmlspecialchars($form['middle_name']) . '">');
                            $field('last_name', 'Last name', true, '<input type="text" name="last_name" class="form-input" maxlength="50" value="' . htmlspecialchars($form['last_name']) . '" required>');
                            $sexOpts = '<option value="">Select...</option>';
                            foreach (['female' => 'Female', 'male' => 'Male'] as $v => $l) $sexOpts .= '<option value="' . $v . '"' . ($form['sex'] === $v ? ' selected' : '') . '>' . $l . '</option>';
                            $field('sex', 'Sex', true, '<select name="sex" class="form-input" required>' . $sexOpts . '</select>');
                            $field('birthdate', 'Date of birth', true, '<input type="date" name="birthdate" class="form-input" min="' . family_child_min_birthdate() . '" max="' . family_child_max_birthdate() . '" value="' . htmlspecialchars($form['birthdate']) . '" required>');
                            $relOpts = '<option value="">Select...</option>';
                            foreach (FAMILY_RELATIONSHIPS as $r) $relOpts .= '<option value="' . htmlspecialchars($r) . '"' . ($form['relationship'] === $r ? ' selected' : '') . '>' . htmlspecialchars($r) . '</option>';
                            $field('relationship', 'Relationship to you', true, '<select name="relationship" class="form-input" required>' . $relOpts . '</select>');
                            ?>
                        </div>

                        <div class="family-info">
                            Contact: <b><?= htmlspecialchars($parent['phone_number'] ?? '') ?></b> · <b><?= htmlspecialchars($parent['email'] ?? '') ?></b> (yours).
                            Notifications, prescriptions and results for this child come to you.
                        </div>

                        <div class="family-form-actions">
                            <a class="btn btn-secondary" href="family.php">Cancel</a>
                            <button type="submit" class="btn btn-primary"><?= $edit_id > 0 ? 'Save changes' : 'Save child' ?></button>
                        </div>
                    </form>
                </section>
            <?php endif; ?>

        </main>
    </div>
    <!-- Letters-only names (2026-10-15). -->
    <script src="../assets/js/input-guard.js"></script>
</body>

</html>
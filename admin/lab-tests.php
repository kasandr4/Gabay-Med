<?php
// admin/lab-tests.php
// Admin > Laboratory > Lab Tests (2026-10-14, 056_lab_results.sql): the
// laboratory test catalog. Edit a test (lab-test-edit.php) for its settings,
// its parameters and their normal ranges, or to switch it off ("Active"
// unticked) - a test is never deleted (old orders and results point at it).
//
// 2026-12-10 redesign (docs/lab-request-picker-draft.html):
//   * a SECTION dropdown - "All sections (N)", each lab section with tests,
//     then "Referred out (N)" (performed_where = 'referred', done outside
//     OMCDH; listed there instead of under their section);
//   * a SEARCH box right after it - code or name, case-insensitive, within
//     the chosen section, matches highlighted, one ✕ to clear;
//   * "Show inactive" (off by default) brings back switched-off tests.
//   Filtering is instant (assets/js/admin-lab-tests.js) and kept in the URL
//   (?section=<section_id>|referred&q=...&inactive=1), so it survives reload
//   and Back. The list is grouped by section with sticky headings, the
//   "Referred out" group last.
// In-house = on OMCDH's Laboratory Request Form (LF-001); every other lab
// test is referred out (sql/lab_in_house_referred_lf001_2026-12-10.sql).

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once '../includes/lab_results.php';
require_once '../includes/lab_catalog.php';

$current_page = 'lab-tests';
$today = date('F j, Y');

$tests = $conn->query(
    "SELECT t.lab_test_id, t.code, t.test_name, t.price, t.run_days, t.requires_fasting, t.performed_where,
            t.referred_to, t.is_active, t.section_id, ls.name AS section_name
     FROM lab_tests t
     LEFT JOIN lab_sections ls ON ls.section_id = t.section_id
     ORDER BY ls.sort_order IS NULL, ls.sort_order, t.sort_order, t.test_name"
)->fetch_all(MYSQLI_ASSOC);

// Groups in order: each lab section (as in lab_sections), tests with no
// section, then "Referred out".
$groups = [];
foreach ($tests as $t) {
    if ($t['performed_where'] === 'referred') {
        $key = 'referred';
    } elseif ($t['section_id'] !== null) {
        $key = (string) (int) $t['section_id'];
    } else {
        $key = 'none';
    }
    if (!isset($groups[$key])) {
        $groups[$key] = ['label' => $t['section_name'] ?? 'No section', 'tests' => []];
    }
    $groups[$key]['tests'][] = $t;
}
if (isset($groups['none'])) {
    $none = $groups['none'];
    unset($groups['none']);
    $groups['none'] = $none;
}
if (isset($groups['referred'])) {
    $ref = $groups['referred'];
    unset($groups['referred']);
    $groups['referred'] = ['label' => 'Referred out', 'tests' => $ref['tests']];
}

$activeCount = fn(array $list): int => count(array_filter($list, fn($t) => (int) $t['is_active'] === 1));
$totalActive = $activeCount($tests);

// What the URL asks for (the script applies the same on load).
$selSection = (string) ($_GET['section'] ?? '');
if ($selSection !== '' && !isset($groups[$selSection])) {
    $selSection = '';
}
$q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 80);
$showInactive = !empty($_GET['inactive']);

$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$flash = $_SESSION['lab_admin_flash'] ?? null;
unset($_SESSION['lab_admin_flash']);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Lab Tests - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
    <link rel="stylesheet" href="../assets/css/lab-results.css?v=<?= @filemtime(__DIR__ . '/../assets/css/lab-results.css') ?>">
    <link rel="stylesheet" href="../assets/css/admin-lab-tests.css?v=<?= @filemtime(__DIR__ . '/../assets/css/admin-lab-tests.css') ?>">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content lab-wrap">
            <header class="page-header">
                <div>
                    <h1>Lab Tests</h1>
                    <p class="page-subtitle">The tests OMCDH offers. Doctors pick from this list when they request a lab.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo $h($today); ?></span>
                    <a class="lab-btn primary" href="lab-test-edit.php">+ Add lab test</a>
                </div>
            </header>

            <?php if ($flash): ?>
                <div class="lab-flash <?php echo $flash['type'] === 'success' ? 'ok' : 'err'; ?>" role="<?php echo $flash['type'] === 'success' ? 'status' : 'alert'; ?>"><?php echo $h($flash['message']); ?></div>
            <?php endif; ?>

            <section class="lab-card lt-card">
                <form class="lt-bar" id="ltBar" method="GET" action="lab-tests.php" role="search">
                    <div class="lt-sec">
                        <select id="ltSection" name="section" aria-label="Lab section">
                            <option value="" data-label="All sections" <?php echo $selSection === '' ? 'selected' : ''; ?>>All sections (<?php echo $showInactive ? count($tests) : $totalActive; ?>)</option>
                            <?php foreach ($groups as $key => $g): ?>
                                <option value="<?php echo $h($key); ?>" data-label="<?php echo $h($g['label']); ?>" <?php echo $selSection === (string) $key ? 'selected' : ''; ?>><?php echo $h($g['label']); ?> (<?php echo $showInactive ? count($g['tests']) : $activeCount($g['tests']); ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="lt-search">
                        <svg class="lt-ic" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                            <circle cx="11" cy="11" r="7"></circle>
                            <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                        </svg>
                        <input id="ltQ" name="q" type="text" value="<?php echo $h($q); ?>" maxlength="80" autocomplete="off" placeholder="Search a lab test, e.g. CBC, FBS, dengue, HbA1c…" aria-label="Search lab tests by name or code">
                        <button type="button" class="lt-clear" id="ltClear" aria-label="Clear search" <?php echo $q === '' ? 'hidden' : ''; ?>>✕</button>
                    </div>
                    <label class="lt-inactive"><input type="checkbox" id="ltInactive" name="inactive" value="1" <?php echo $showInactive ? 'checked' : ''; ?>> Show inactive</label>
                    <noscript><button type="submit" class="lab-btn">Apply</button></noscript>
                </form>

                <div class="lt-list" id="ltList">
                    <?php foreach ($groups as $key => $g): ?>
                        <div class="lt-group<?php echo $key === 'referred' ? ' lt-group-ref' : ''; ?>" data-group="<?php echo $h($key); ?>">
                            <div class="lt-grp-h">
                                <span><?php echo $h($g['label']); ?><?php echo $key === 'referred' ? ' · done outside OMCDH' : ''; ?></span>
                                <span class="lt-grp-n" data-group-count></span>
                            </div>
                            <?php foreach ($g['tests'] as $t):
                                $active = (int) $t['is_active'] === 1;
                                $referred = $t['performed_where'] === 'referred';
                                $code = trim((string) $t['code']);
                                $showCode = $code !== '' && mb_stripos($t['test_name'], $code) === false;
                                $days = lab_run_days_label($t['run_days']);
                                $place = $referred ? (trim((string) $t['referred_to']) ?: LAB_REFERRED_DEFAULT_PLACE) : '';
                            ?>
                                <div class="lt-row<?php echo $active ? '' : ' lt-off'; ?>" data-active="<?php echo $active ? '1' : '0'; ?>" data-search="<?php echo $h(mb_strtolower($t['test_name'] . ' ' . $code)); ?>">
                                    <div class="lt-name">
                                        <a class="lt-nm" href="lab-test-edit.php?id=<?php echo (int) $t['lab_test_id']; ?>" data-hl><?php echo $h($t['test_name']); ?></a>
                                        <?php if ($showCode): ?><span class="lt-code" data-hl><?php echo $h($code); ?></span><?php endif; ?>
                                        <?php if ((int) $t['requires_fasting'] || $days !== '' || $referred): ?>
                                            <span class="lt-tags">
                                                <?php if ((int) $t['requires_fasting']): ?><span class="lt-tag lt-tag-fast">Fasting</span><?php endif; ?>
                                                <?php if ($days !== ''): ?><span class="lt-tag lt-tag-day"><?php echo $h($days); ?></span><?php endif; ?>
                                                <?php if ($referred): ?><span class="lt-tag lt-tag-ref">Referred out · <?php echo $h($place); ?></span><?php endif; ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="lt-meta">
                                        <span class="lt-where"><?php echo $referred ? 'Referred out' : 'In-house'; ?></span>
                                        <span class="lt-price"><?php echo $t['price'] !== null ? $h(lab_peso($t['price'])) : '—'; ?></span>
                                        <span class="lt-st <?php echo $active ? 'on' : 'off'; ?>"><?php echo $active ? 'Active' : 'Inactive'; ?></span>
                                        <a class="lab-btn sm" href="lab-test-edit.php?id=<?php echo (int) $t['lab_test_id']; ?>" aria-label="Edit <?php echo $h($t['test_name']); ?>">Edit</a>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                    <div class="lt-empty" id="ltEmpty" hidden></div>
                </div>
                <p class="lt-count" id="ltCount" aria-live="polite"></p>
            </section>

            <p class="lab-legend">In-house tests are the ones on OMCDH's Laboratory Request Form (LF-001); every other lab test is referred out. Edit a test to change its section, price, fasting, test days, where it's done, or to switch it off. Normal ranges are SAMPLE values until replaced with the hospital laboratory's own.</p>

            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>
    <script src="../assets/js/admin-lab-tests.js?v=<?= @filemtime(__DIR__ . '/../assets/js/admin-lab-tests.js') ?>"></script>
</body>

</html>

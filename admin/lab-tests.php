<?php
// admin/lab-tests.php
// Admin > Lab Tests (2026-10-14, 056_lab_results.sql): the laboratory test
// catalog, grouped by section. Each test uses one of six result-form
// templates (A-F) and is done in-house or referred out. Edit a test for
// its settings, its parameters (the rows on its result form) and each
// parameter's normal ranges - all data, no code changes.
//
// A test is never deleted (old orders and results point at it); it is
// switched off ("Active" unticked) and disappears from the doctors' order
// forms.

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once '../includes/lab_results.php';
require_once '../includes/lab_catalog.php';

$current_page = 'lab-tests';
$today = date('F j, Y');

$tests = $conn->query(
    "SELECT t.*, ls.name AS section_name, ls.sort_order AS section_sort,
            (SELECT COUNT(*) FROM lab_test_parameters p WHERE p.lab_test_id = t.lab_test_id AND p.is_active = 1) AS param_count,
            (SELECT COUNT(*) FROM lab_orders o WHERE o.lab_test_id = t.lab_test_id) AS order_count,
            (SELECT COUNT(*) FROM lab_test_components c WHERE c.panel_test_id = t.lab_test_id) AS component_count
     FROM lab_tests t
     LEFT JOIN lab_sections ls ON ls.section_id = t.section_id
     ORDER BY ls.sort_order IS NULL, ls.sort_order, t.sort_order, t.test_name"
)->fetch_all(MYSQLI_ASSOC);

$bySection = [];
foreach ($tests as $t) {
    $bySection[$t['section_name'] ?? 'No section'][] = $t;
}
$counts = ['active' => 0, 'referred' => 0, 'inactive' => 0];
foreach ($tests as $t) {
    if ((int) $t['is_active'] !== 1) {
        $counts['inactive']++;
    } elseif ($t['performed_where'] === 'referred') {
        $counts['referred']++;
    } else {
        $counts['active']++;
    }
}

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
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content lab-wrap">
            <header class="page-header">
                <div>
                    <h1>Lab Tests</h1>
                    <p class="page-subtitle">The laboratory test catalog: what doctors can order, each test's result form and its normal ranges.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo htmlspecialchars($today); ?></span>
                    <a class="lab-btn primary" href="lab-test-edit.php">+ Add test</a>
                </div>
            </header>

            <?php if ($flash): ?>
                <div class="lab-flash <?php echo $flash['type'] === 'success' ? 'ok' : 'err'; ?>"><?php echo htmlspecialchars($flash['message']); ?></div>
            <?php endif; ?>

            <div class="lab-tplkey">
                <?php foreach (LAB_TEMPLATES as $tpl): ?>
                    <div><span class="lab-tpl"><?php echo $tpl[0]; ?></span><span><b><?php echo htmlspecialchars($tpl[1]); ?></b><?php echo htmlspecialchars($tpl[2]); ?></span></div>
                <?php endforeach; ?>
            </div>
            <div class="lab-filters" style="align-items:center;">
                <span class="lab-st lab-st-in">In-house · <?php echo $counts['active']; ?></span>
                <span class="lab-st lab-st-ref">Referred out · <?php echo $counts['referred']; ?></span>
                <span class="lab-st lab-st-off">Inactive · <?php echo $counts['inactive']; ?></span>
                <span class="lab-muted" style="font-size:12.5px;">Normal ranges are SAMPLE values until replaced with the hospital laboratory's own.</span>
            </div>

            <div class="lab-sec-grid">
                <?php foreach ($bySection as $sectionName => $list): ?>
                    <div class="lab-card">
                        <h2><?php echo htmlspecialchars($sectionName); ?> <small>· <?php echo count($list); ?> test<?php echo count($list) === 1 ? '' : 's'; ?></small></h2>
                        <table>
                            <?php foreach ($list as $t): $tpl = LAB_TEMPLATES[$t['result_template']] ?? null; ?>
                                <tr>
                                    <td>
                                        <a href="lab-test-edit.php?id=<?php echo (int) $t['lab_test_id']; ?>" style="color:inherit;text-decoration:none;font-weight:600;"><?php echo htmlspecialchars($t['test_name']); ?></a>
                                        <span class="lab-test-sub"><?php if ((int) $t['is_composite']): ?><?php echo (int) $t['component_count']; ?> test<?php echo (int) $t['component_count'] === 1 ? '' : 's'; ?> in this panel<?php else: ?><?php echo (int) $t['param_count']; ?> field<?php echo (int) $t['param_count'] === 1 ? '' : 's'; ?><?php endif; ?><?php echo $t['price'] !== null ? ' · ' . lab_peso($t['price']) : ''; ?><?php echo $t['run_days'] ? ' · ' . htmlspecialchars(lab_run_days_label($t['run_days'])) : ''; ?><?php echo (int) $t['requires_fasting'] ? ' · fasting' : ''; ?><?php echo (int) $t['is_confidential'] ? ' · 🔒 confidential' : ''; ?><?php echo (int) $t['order_count'] ? ' · ordered ' . (int) $t['order_count'] . '×' : ''; ?></span>
                                        <?php if ((int) $t['is_composite'] && !(int) $t['component_count']): ?><span class="lab-note-tbc">Contents to be confirmed by OMCDH lab</span><?php endif; ?>
                                    </td>
                                    <td style="width:34px;"><?php if ($tpl): ?><span class="lab-tpl" title="<?php echo htmlspecialchars($tpl[1]); ?>"><?php echo $tpl[0]; ?></span><?php endif; ?></td>
                                    <td style="width:110px;text-align:right;">
                                        <?php if ((int) $t['is_active'] !== 1): ?><span class="lab-st lab-st-off">Inactive</span>
                                        <?php elseif ($t['performed_where'] === 'referred'): ?><span class="lab-st lab-st-ref">Referred out</span>
                                        <?php else: ?><span class="lab-st lab-st-in">In-house</span><?php endif; ?>
                                    </td>
                                    <td style="width:60px;text-align:right;"><a class="lab-btn sm" href="lab-test-edit.php?id=<?php echo (int) $t['lab_test_id']; ?>">Edit</a></td>
                                </tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                <?php endforeach; ?>
            </div>
            <p class="lab-legend">Based on the DOH secondary-laboratory test list (AO 2021-0037) and PhilHealth Konsulta. Check against the hospital's own price list — any test can be switched off or marked "Referred out" without code changes.</p>

            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>
</body>

</html>
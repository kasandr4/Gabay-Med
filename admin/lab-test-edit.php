<?php
// admin/lab-test-edit.php[?id=LAB_TEST_ID]
// Add / edit one laboratory test (2026-10-14, 056_lab_results.sql):
//   - settings: name, code, section, form template, specimen, in-house or
//     referred out, confidential, needs the pathologist's verification,
//     needs an attached file
//   - parameters: the rows its result form shows, in order, with unit and
//     input type. Parameters are switched off rather than deleted, because
//     saved results point at them. New row at the bottom adds one.
//   - each numeric parameter's normal ranges: lab-test-ranges.php
//   - OMCDH LF-001 (2026-12-08, includes/lab_catalog.php): price (pesos,
//     information only), test days (e.g. Tue & Fri), requires fasting, and
//     "made of other tests" - a panel such as Chem 5 whose result form is
//     its component tests' fields. A panel shows a Components card instead
//     of its own form fields; while it has none, "Contents to be confirmed
//     by OMCDH lab".
// Saved by lab-tests-actions.php.

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/lab_results.php';
require_once '../includes/lab_catalog.php';

$current_page = 'lab-tests';
$testId = (int) ($_GET['id'] ?? 0);
$test = $testId ? lab_test_definition($conn, $testId, true) : null;
if ($testId && !$test) {
    $_SESSION['lab_admin_flash'] = ['type' => 'error', 'message' => 'That lab test was not found.'];
    header('Location: lab-tests.php');
    exit;
}
$params = [];
$rangeCounts = [];
if ($test) {
    $stmt = $conn->prepare("SELECT * FROM lab_test_parameters WHERE lab_test_id = ? ORDER BY is_active DESC, sort_order, parameter_id");
    $stmt->bind_param('i', $testId);
    $stmt->execute();
    $params = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $res = $conn->query("SELECT r.parameter_id, COUNT(*) AS n FROM lab_reference_ranges r JOIN lab_test_parameters p ON p.parameter_id = r.parameter_id WHERE p.lab_test_id = {$testId} GROUP BY r.parameter_id");
    while ($r = $res->fetch_assoc()) {
        $rangeCounts[(int) $r['parameter_id']] = (int) $r['n'];
    }
}
$sections = get_lab_sections($conn);
$t = $test ?: [
    'test_name' => '',
    'code' => '',
    'section_id' => null,
    'result_template' => 'single',
    'specimen' => '',
    'performed_where' => 'in_house',
    'referred_to' => '',
    'is_confidential' => 0,
    'needs_verification' => 1,
    'requires_attachment' => 0,
    'is_active' => 1,
    'sort_order' => 0,
    'price' => null,
    'run_days' => null,
    'requires_fasting' => 0,
    'is_composite' => 0,
    'print_layout' => 'standard',
    'result_title' => '',
    'method' => '',
    'print_code' => ''
];
$isComposite = (int) ($t['is_composite'] ?? 0) === 1;
$runDays = lab_run_days_list($t['run_days'] ?? null);

// A panel's components, and the tests that can be added: active, not a
// panel themselves, not this test, not already in it.
$components = [];
$addable = [];
if ($test && $isComposite) {
    $stmt = $conn->prepare(
        "SELECT c.component_test_id, c.sort_order, t.test_name, t.is_active,
                (SELECT COUNT(*) FROM lab_test_parameters p WHERE p.lab_test_id = t.lab_test_id AND p.is_active = 1) AS field_count
         FROM lab_test_components c JOIN lab_tests t ON t.lab_test_id = c.component_test_id
         WHERE c.panel_test_id = ?
         ORDER BY c.sort_order, t.test_name"
    );
    $stmt->bind_param('i', $testId);
    $stmt->execute();
    $components = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $inPanel = array_map(fn($c) => (int) $c['component_test_id'], $components);
    $res = $conn->query(
        "SELECT t.lab_test_id, t.test_name, s.name AS section_name
         FROM lab_tests t LEFT JOIN lab_sections s ON s.section_id = t.section_id
         WHERE t.is_active = 1 AND t.is_composite = 0
         ORDER BY s.sort_order IS NULL, s.sort_order, t.sort_order, t.test_name"
    );
    while ($r = $res->fetch_assoc()) {
        if ((int) $r['lab_test_id'] !== $testId && !in_array((int) $r['lab_test_id'], $inPanel, true)) {
            $addable[$r['section_name'] ?? 'No section'][] = $r;
        }
    }
}

$flash = $_SESSION['lab_admin_flash'] ?? null;
unset($_SESSION['lab_admin_flash']);
$formulas = ['' => '—', 'ldl_friedewald' => 'LDL (Friedewald: TC − HDL − TG/2.2)', 'vldl' => 'VLDL (TG / 2.2)'];

function lab_param_row(array $p, int $i, array $formulas, ?int $rangeCount): string
{
    $id = (int) ($p['parameter_id'] ?? 0);
    $n = 'params[' . $i . ']';
    $types = '';
    foreach (LAB_INPUT_TYPES as $k => $l) {
        $types .= '<option value="' . $k . '"' . (($p['input_type'] ?? 'number') === $k ? ' selected' : '') . '>' . htmlspecialchars($l) . '</option>';
    }
    $f = '';
    foreach ($formulas as $k => $l) {
        $f .= '<option value="' . $k . '"' . ((string) ($p['formula'] ?? '') === $k ? ' selected' : '') . '>' . htmlspecialchars($l) . '</option>';
    }
    $h = '<tr' . ($id && !(int) $p['is_active'] ? ' style="opacity:.55"' : '') . '>';
    $h .= '<td><input type="hidden" name="' . $n . '[id]" value="' . $id . '"><input type="number" min="0" max="9999" step="1" name="' . $n . '[sort]" value="' . (int) ($p['sort_order'] ?? ($i + 1) * 10) . '" style="width:56px"></td>';
    $h .= '<td><input type="text" name="' . $n . '[group]" value="' . htmlspecialchars((string) ($p['group_label'] ?? '')) . '" maxlength="60" style="width:92px" placeholder="(none)"></td>';
    $h .= '<td><input type="text" name="' . $n . '[name]" value="' . htmlspecialchars((string) ($p['name'] ?? '')) . '" maxlength="80" style="width:124px"' . ($id ? ' required' : ' placeholder="New field…"') . '></td>';
    $h .= '<td><input type="text" name="' . $n . '[unit]" value="' . htmlspecialchars((string) ($p['unit'] ?? '')) . '" maxlength="30" style="width:70px"></td>';
    $h .= '<td><select name="' . $n . '[type]" class="lab-ptype" style="width:118px">' . $types . '</select><div class="lab-only-computed" style="margin-top:4px"><select name="' . $n . '[formula]" title="Computed from" style="width:118px">' . $f . '</select></div></td>';
    $h .= '<td><div class="lab-only-choice"><input type="text" name="' . $n . '[choices]" value="' . htmlspecialchars((string) ($p['choices'] ?? '')) . '" maxlength="255" style="width:132px" placeholder="Positive|Negative"><div style="margin-top:4px"><input type="text" name="' . $n . '[normal]" value="' . htmlspecialchars((string) ($p['normal_choices'] ?? '')) . '" maxlength="255" style="width:132px" placeholder="normal: Negative"></div></div><span class="lab-not-choice lab-muted" style="font-size:12px;font-weight:500">—</span></td>';
    $h .= '<td><input type="text" name="' . $n . '[normal_text]" value="' . htmlspecialchars((string) ($p['normal_text'] ?? '')) . '" maxlength="60" style="width:84px"></td>';
    $h .= '<td><input type="number" name="' . $n . '[decimals]" value="' . htmlspecialchars((string) ($p['decimals'] ?? '')) . '" min="0" max="4" style="width:52px"></td>';
    $h .= '<td style="text-align:center"><input type="checkbox" name="' . $n . '[required]" value="1"' . ((int) ($p['is_required'] ?? 1) ? ' checked' : '') . '></td>';
    $h .= '<td style="text-align:center"><input type="checkbox" name="' . $n . '[active]" value="1"' . ((int) ($p['is_active'] ?? 1) ? ' checked' : '') . '></td>';
    $h .= '<td>' . ($id && in_array($p['input_type'], ['number', 'count', 'computed'], true)
        ? '<a class="lab-btn sm" href="lab-test-ranges.php?parameter_id=' . $id . '">Ranges' . ($rangeCount ? ' (' . $rangeCount . ')' : '') . '</a>' : '') . '</td>';
    return $h . '</tr>';
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?php echo $test ? 'Edit ' . htmlspecialchars($test['test_name']) : 'Add lab test'; ?> - GabayMed</title>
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
                    <h1><?php echo $test ? 'Lab Tests — ' . htmlspecialchars($test['test_name']) : 'Add lab test'; ?></h1>
                    <p class="page-subtitle">Admin › Lab Tests<?php echo $test ? ' › ' . htmlspecialchars($test['code'] ?: $test['test_name']) : ''; ?> · settings, form fields and normal ranges</p>
                </div>
                <div class="header-actions"><a class="lab-btn" href="lab-tests.php">Back to Lab Tests</a></div>
            </header>

            <?php if ($flash): ?>
                <div class="lab-flash <?php echo $flash['type'] === 'success' ? 'ok' : 'err'; ?>"><?php echo nl2br(htmlspecialchars($flash['message'])); ?></div>
            <?php endif; ?>

            <form method="POST" action="lab-tests-actions.php" class="lab-card">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="save_test">
                <input type="hidden" name="lab_test_id" value="<?php echo $testId; ?>">
                <h2>Test settings</h2>
                <div class="lab-two" style="margin-top:12px;">
                    <table>
                        <tr>
                            <td>Name</td>
                            <td><input aria-label="Name" type="text" name="test_name" required data-ff-msg="Please give the test a name." maxlength="150" value="<?php echo htmlspecialchars($t['test_name']); ?>" style="width:100%"></td>
                        </tr>
                        <tr>
                            <td>Code</td>
                            <td><input aria-label="Code" type="text" name="code" maxlength="20" value="<?php echo htmlspecialchars((string) $t['code']); ?>" style="width:120px;text-transform:uppercase" placeholder="e.g. CBC"></td>
                        </tr>
                        <tr>
                            <td>Section</td>
                            <td><select aria-label="Section" name="section_id">
                                    <option value="">— none —</option><?php foreach ($sections as $s): ?><option value="<?php echo (int) $s['section_id']; ?>" <?php echo (int) $t['section_id'] === (int) $s['section_id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($s['name']); ?></option><?php endforeach; ?>
                                </select></td>
                        </tr>
                        <tr>
                            <td>Form template</td>
                            <td><select aria-label="Form template" name="result_template"><?php foreach (LAB_TEMPLATES as $k => $tpl): ?><option value="<?php echo $k; ?>" <?php echo $t['result_template'] === $k ? 'selected' : ''; ?>><?php echo $tpl[0] . ' · ' . htmlspecialchars($tpl[1]); ?></option><?php endforeach; ?></select></td>
                        </tr>
                        <tr>
                            <td>Specimen</td>
                            <td><input aria-label="Specimen" type="text" name="specimen" maxlength="60" value="<?php echo htmlspecialchars((string) $t['specimen']); ?>" style="width:100%" placeholder="e.g. Whole blood (EDTA)"></td>
                        </tr>
                        <tr>
                            <td>Printed result</td>
                            <td><select aria-label="Printed result layout" name="print_layout"><?php foreach (LAB_PRINT_LAYOUTS as $k => $label): ?><option value="<?php echo $k; ?>" <?php echo ($t['print_layout'] ?? 'standard') === $k ? 'selected' : ''; ?>><?php echo htmlspecialchars($label); ?></option><?php endforeach; ?></select></td>
                        </tr>
                        <tr>
                            <td>Result title</td>
                            <td><input aria-label="Result title" type="text" name="result_title" maxlength="120" value="<?php echo htmlspecialchars((string) ($t['result_title'] ?? '')); ?>" style="width:100%" placeholder="e.g. URINALYSIS RESULT">
                                <span class="lab-muted" style="font-size:12px;font-weight:500">The grey bar on the printed result. Blank = “<?php echo htmlspecialchars(mb_strtoupper($t['test_name'] ?: 'Test name')); ?> RESULT”</span></td>
                        </tr>
                        <tr>
                            <td>Method</td>
                            <td><input aria-label="Method" type="text" name="method" maxlength="80" value="<?php echo htmlspecialchars((string) ($t['method'] ?? '')); ?>" style="width:100%" placeholder="e.g. HPLC, ECLIA, Qualitative Immunochromatography">
                                <span class="lab-muted" style="font-size:12px;font-weight:500">Filled in on the result form; the medical technologist can change it for a sample</span></td>
                        </tr>
                        <tr>
                            <td>Print code</td>
                            <td><input aria-label="Print code" type="text" name="print_code" maxlength="40" value="<?php echo htmlspecialchars((string) ($t['print_code'] ?? '')); ?>" style="width:220px" placeholder="e.g. HBA1C (HPLC)">
                                <span class="lab-muted" style="font-size:12px;font-weight:500">TEST column of a chemistry result. Blank = the test code</span></td>
                        </tr>
                        <tr>
                            <td>Display order</td>
                            <td><input aria-label="Display order" type="number" min="0" max="9999" step="1" name="sort_order" value="<?php echo (int) $t['sort_order']; ?>" style="width:100px"></td>
                        </tr>
                        <tr>
                            <td>Price (₱)</td>
                            <td><input aria-label="Price in pesos" type="number" min="0" max="999999" step="0.01" data-ff-msg="The price must be an amount in pesos, e.g. 350 or 1250.50." name="price" value="<?php echo $t['price'] !== null ? htmlspecialchars(rtrim(rtrim((string) $t['price'], '0'), '.')) : ''; ?>" style="width:120px" placeholder="e.g. 350">
                                <span class="lab-muted" style="font-size:12px;font-weight:500">From the request form · information only, not a bill</span></td>
                        </tr>
                        <tr>
                            <td>Test days</td>
                            <td>
                                <fieldset class="lab-days" aria-label="Test days">
                                    <?php foreach (LAB_RUN_DAYS as $code => $label): ?>
                                        <label><input type="checkbox" name="run_days[]" value="<?php echo $code; ?>" <?php echo in_array($code, $runDays, true) ? 'checked' : ''; ?>> <?php echo $label; ?></label>
                                    <?php endforeach; ?>
                                </fieldset>
                                <span class="lab-muted" style="font-size:12px;font-weight:500">None ticked = every day. Doctors see “Every Tue &amp; Fri”; the lab queue shows the next run date.</span>
                            </td>
                        </tr>
                        <tr>
                            <td>Requires fasting</td>
                            <td><label class="lab-toggle"><input type="checkbox" name="requires_fasting" value="1" <?php echo (int) $t['requires_fasting'] ? 'checked' : ''; ?>> The request must say Fasting or Non-fasting</label></td>
                        </tr>
                        <tr>
                            <td>Made of other tests</td>
                            <td><label class="lab-toggle"><input type="checkbox" name="is_composite" value="1" <?php echo $isComposite ? 'checked' : ''; ?>> A panel (e.g. Chem 5): its result form is its component tests' fields</label></td>
                        </tr>
                    </table>
                    <table>
                        <tr>
                            <td>Where it's done</td>
                            <td><select aria-label="Where it's done" name="performed_where">
                                    <option value="in_house" <?php echo $t['performed_where'] === 'in_house' ? 'selected' : ''; ?>>In-house</option>
                                    <option value="referred" <?php echo $t['performed_where'] === 'referred' ? 'selected' : ''; ?>>Referred out</option>
                                </select></td>
                        </tr>
                        <tr>
                            <td>Usually referred to</td>
                            <td><input aria-label="Usually referred to" type="text" name="referred_to" maxlength="120" value="<?php echo htmlspecialchars((string) $t['referred_to']); ?>" style="width:100%" placeholder="e.g. Pinamalayan RHU"></td>
                        </tr>
                        <tr>
                            <td>Confidential result</td>
                            <td><label class="lab-toggle"><input type="checkbox" name="is_confidential" value="1" <?php echo (int) $t['is_confidential'] ? 'checked' : ''; ?>> Only the ordering doctor, the pathologist and the patient see it (e.g. HIV)</label></td>
                        </tr>
                        <tr>
                            <td>Pathologist verifies</td>
                            <td><label class="lab-toggle"><input type="checkbox" name="needs_verification" value="1" <?php echo (int) $t['needs_verification'] ? 'checked' : ''; ?>> Untick for Imaging &amp; ECG (released with the signed reading)</label></td>
                        </tr>
                        <tr>
                            <td>File required</td>
                            <td><label class="lab-toggle"><input type="checkbox" name="requires_attachment" value="1" <?php echo (int) $t['requires_attachment'] ? 'checked' : ''; ?>> A signed reading / tracing must be attached</label></td>
                        </tr>
                        <tr>
                            <td>Active (can be ordered)</td>
                            <td><label class="lab-toggle"><input type="checkbox" name="is_active" value="1" <?php echo (int) $t['is_active'] ? 'checked' : ''; ?>> Shown on the doctors' order forms</label></td>
                        </tr>
                    </table>
                </div>
                <div class="lab-row end" style="margin-top:12px;"><button type="submit" class="lab-btn primary"><?php echo $test ? 'Save settings' : 'Create test'; ?></button></div>
            </form>

            <?php if ($test && $isComposite): ?>
                <form method="POST" action="lab-tests-actions.php" class="lab-card">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="save_components">
                    <input type="hidden" name="lab_test_id" value="<?php echo $testId; ?>">
                    <h2>Components</h2>
                    <?php if (!$components): ?>
                        <p class="lab-note-tbc">Contents to be confirmed by OMCDH lab. Until components are added, the lab attaches the result file for this test.</p>
                    <?php else: ?>
                        <p class="lab-hint">The tests this panel is made of, in order. The result form shows each one's fields under its name; their normal ranges are set on each test.</p>
                        <table class="lab-compact">
                            <thead>
                                <tr>
                                    <th>Order</th>
                                    <th>Test</th>
                                    <th>Fields</th>
                                    <th>Remove</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($components as $i => $c): ?>
                                    <tr<?php echo (int) $c['is_active'] ? '' : ' style="opacity:.55"'; ?>>
                                        <td><input type="hidden" name="components[<?php echo $i; ?>][id]" value="<?php echo (int) $c['component_test_id']; ?>"><input aria-label="Order of <?php echo htmlspecialchars($c['test_name']); ?>" type="number" min="0" max="9999" step="1" name="components[<?php echo $i; ?>][sort]" value="<?php echo (int) $c['sort_order']; ?>" style="width:64px"></td>
                                        <td><a href="lab-test-edit.php?id=<?php echo (int) $c['component_test_id']; ?>"><?php echo htmlspecialchars($c['test_name']); ?></a><?php echo (int) $c['is_active'] ? '' : ' <span class="lab-st lab-st-off">Inactive</span>'; ?></td>
                                        <td><?php echo (int) $c['field_count']; ?></td>
                                        <td style="text-align:center"><input aria-label="Remove <?php echo htmlspecialchars($c['test_name']); ?>" type="checkbox" name="components[<?php echo $i; ?>][remove]" value="1"></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                    <div class="lab-row" style="margin-top:12px;gap:8px;align-items:center;">
                        <label for="addComponent">Add a test</label>
                        <select id="addComponent" name="add_component">
                            <option value="">— choose —</option>
                            <?php foreach ($addable as $secName => $list): ?>
                                <optgroup label="<?php echo htmlspecialchars($secName); ?>">
                                    <?php foreach ($list as $a): ?><option value="<?php echo (int) $a['lab_test_id']; ?>"><?php echo htmlspecialchars($a['test_name']); ?></option><?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="lab-btn primary" style="margin-left:auto;">Save components</button>
                    </div>
                </form>
            <?php elseif ($test): ?>
                <form method="POST" action="lab-tests-actions.php" class="lab-card">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="save_parameters">
                    <input type="hidden" name="lab_test_id" value="<?php echo $testId; ?>">
                    <h2>Form fields (parameters)</h2>
                    <p class="lab-hint">The rows the result form shows, in order. <b>Choices</b> and <b>normal</b> are separated by <code>|</code> (e.g. <code>Positive|Negative|Invalid</code>, normal <code>Negative</code>) — any other choice is flagged ABN. <b>Reference</b> is what prints in the Normal range column for a choice or text field. Untick <b>Active</b> to remove a field (old results keep it).</p>
                    <div class="lab-table-scroll">
                        <table class="lab-compact">
                            <thead>
                                <tr>
                                    <th>Order</th>
                                    <th>Group</th>
                                    <th>Field</th>
                                    <th>Unit</th>
                                    <th>Input / computed</th>
                                    <th>Choices / normal</th>
                                    <th>Reference</th>
                                    <th>Dec.</th>
                                    <th>Req.</th>
                                    <th>Active</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($params as $i => $p) echo lab_param_row($p, $i, $formulas, $rangeCounts[(int) $p['parameter_id']] ?? null); ?>
                                <?php echo lab_param_row(['sort_order' => (count($params) + 1) * 10, 'is_required' => 1, 'is_active' => 1], count($params), $formulas, null); ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="lab-row end" style="margin-top:12px;"><button type="submit" class="lab-btn primary">Save fields</button></div>
                </form>
            <?php endif; ?>
        </main>
    </div>
    <script>
        // Show "choices / normal" only for pick-one fields and the formula
        // only for computed ones (the server ignores them otherwise).
        document.querySelectorAll('select.lab-ptype').forEach(function(sel) {
            function sync() {
                const row = sel.closest('tr');
                row.querySelector('.lab-only-computed').hidden = sel.value !== 'computed';
                row.querySelector('.lab-only-choice').hidden = sel.value !== 'choice';
                row.querySelector('.lab-not-choice').hidden = sel.value === 'choice';
            }
            sel.addEventListener('change', sync);
            sync();
        });
    </script>
</body>

</html>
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
// Saved by lab-tests-actions.php.

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/lab_results.php';

$current_page = 'lab-tests';
$testId = (int) ($_GET['id'] ?? 0);
$test = $testId ? lab_test_definition($conn, $testId) : null;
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
    'sort_order' => 0
];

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
    $h .= '<td><div class="lab-only-choice"><input type="text" name="' . $n . '[choices]" value="' . htmlspecialchars((string) ($p['choices'] ?? '')) . '" maxlength="255" style="width:132px" placeholder="Positive|Negative"><div style="margin-top:4px"><input type="text" name="' . $n . '[normal]" value="' . htmlspecialchars((string) ($p['normal_choices'] ?? '')) . '" maxlength="255" style="width:132px" placeholder="normal: Negative"></div></div><span class="lab-not-choice lab-muted" style="font-size:12px">—</span></td>';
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
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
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
                            <td><input type="text" name="test_name" required maxlength="150" value="<?php echo htmlspecialchars($t['test_name']); ?>" style="width:100%"></td>
                        </tr>
                        <tr>
                            <td>Code</td>
                            <td><input type="text" name="code" maxlength="20" value="<?php echo htmlspecialchars((string) $t['code']); ?>" style="width:120px;text-transform:uppercase" placeholder="e.g. CBC"></td>
                        </tr>
                        <tr>
                            <td>Section</td>
                            <td><select name="section_id">
                                    <option value="">— none —</option><?php foreach ($sections as $s): ?><option value="<?php echo (int) $s['section_id']; ?>" <?php echo (int) $t['section_id'] === (int) $s['section_id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($s['name']); ?></option><?php endforeach; ?>
                                </select></td>
                        </tr>
                        <tr>
                            <td>Form template</td>
                            <td><select name="result_template"><?php foreach (LAB_TEMPLATES as $k => $tpl): ?><option value="<?php echo $k; ?>" <?php echo $t['result_template'] === $k ? 'selected' : ''; ?>><?php echo $tpl[0] . ' · ' . htmlspecialchars($tpl[1]); ?></option><?php endforeach; ?></select></td>
                        </tr>
                        <tr>
                            <td>Specimen</td>
                            <td><input type="text" name="specimen" maxlength="60" value="<?php echo htmlspecialchars((string) $t['specimen']); ?>" style="width:100%" placeholder="e.g. Whole blood (EDTA)"></td>
                        </tr>
                        <tr>
                            <td>Display order</td>
                            <td><input type="number" min="0" max="9999" step="1" name="sort_order" value="<?php echo (int) $t['sort_order']; ?>" style="width:100px"></td>
                        </tr>
                    </table>
                    <table>
                        <tr>
                            <td>Where it's done</td>
                            <td><select name="performed_where">
                                    <option value="in_house" <?php echo $t['performed_where'] === 'in_house' ? 'selected' : ''; ?>>In-house</option>
                                    <option value="referred" <?php echo $t['performed_where'] === 'referred' ? 'selected' : ''; ?>>Referred out</option>
                                </select></td>
                        </tr>
                        <tr>
                            <td>Usually referred to</td>
                            <td><input type="text" name="referred_to" maxlength="120" value="<?php echo htmlspecialchars((string) $t['referred_to']); ?>" style="width:100%" placeholder="e.g. Pinamalayan RHU"></td>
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

            <?php if ($test): ?>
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
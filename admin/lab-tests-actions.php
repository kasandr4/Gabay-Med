<?php
// admin/lab-tests-actions.php
// Saves Admin > Lab Tests (2026-10-14, 056_lab_results.sql):
//   save_test        a test's settings (new test when lab_test_id = 0)
//   save_parameters  its form fields - update, add (the blank last row),
//                    switch off. Never deletes: saved results point at them.
//   save_ranges      one field's normal / critical ranges
// Form posts; each redirects back with a flash message. Every value is
// re-checked here.

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/audit_log.php';
require_once '../includes/lab_results.php';
require_once '../includes/lab_catalog.php';

$adminId = (int) $_SESSION['user_id'];
$action = $_POST['action'] ?? '';

function done(string $type, string $message, string $to): void
{
    $_SESSION['lab_admin_flash'] = ['type' => $type, 'message' => $message];
    header('Location: ' . $to);
    exit;
}

/** '' -> null, a number -> float, anything else -> false. */
function num_or_null($v)
{
    $v = trim((string) $v);
    if ($v === '') {
        return null;
    }
    return lab_is_number($v) ? (float) $v : false;
}

/** A test's printed result sheet: layout, title bar, method, print code (2026-12-08). */
function save_print_fields(mysqli $conn, int $id, string $layout, ?string $title, ?string $method, ?string $printCode): void
{
    $stmt = $conn->prepare("UPDATE lab_tests SET print_layout = ?, result_title = ?, method = ?, print_code = ? WHERE lab_test_id = ?");
    $stmt->bind_param('ssssi', $layout, $title, $method, $printCode, $id);
    $stmt->execute();
    $stmt->close();
}

require_csrf('lab-tests.php', 'lab_admin_flash');

switch ($action) {

    case 'save_test': {
            $id = (int) ($_POST['lab_test_id'] ?? 0);
            $back = $id ? 'lab-test-edit.php?id=' . $id : 'lab-test-edit.php';
            $name = mb_substr(trim((string) ($_POST['test_name'] ?? '')), 0, 150);
            $code = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($_POST['code'] ?? '')));
            $code = $code === '' ? null : mb_substr($code, 0, 20);
            $sectionId = (int) ($_POST['section_id'] ?? 0) ?: null;
            $template = (string) ($_POST['result_template'] ?? 'single');
            $specimen = mb_substr(trim((string) ($_POST['specimen'] ?? '')), 0, 60) ?: null;
            $where = ($_POST['performed_where'] ?? '') === 'referred' ? 'referred' : 'in_house';
            $referredTo = mb_substr(trim((string) ($_POST['referred_to'] ?? '')), 0, 120) ?: null;
            $conf = isset($_POST['is_confidential']) ? 1 : 0;
            $verify = isset($_POST['needs_verification']) ? 1 : 0;
            $attach = isset($_POST['requires_attachment']) ? 1 : 0;
            $active = isset($_POST['is_active']) ? 1 : 0;
            $sort = max(0, min(9999, (int) ($_POST['sort_order'] ?? 0))); // 0 - 9999 (2026-10-17)
            // OMCDH LF-001 (2026-12-08, includes/lab_catalog.php).
            $priceRaw = trim((string) ($_POST['price'] ?? ''));
            $price = $priceRaw === '' ? null : $priceRaw;
            $runDays = lab_run_days_normalize((array) ($_POST['run_days'] ?? []));
            $fasting = isset($_POST['requires_fasting']) ? 1 : 0;
            $composite = isset($_POST['is_composite']) ? 1 : 0;
            // Printed result sheet (2026-12-08, OMCDH result sheets).
            $printLayout = (string) ($_POST['print_layout'] ?? 'standard');
            $resultTitle = mb_substr(trim((string) ($_POST['result_title'] ?? '')), 0, 120) ?: null;
            $method = mb_substr(trim((string) ($_POST['method'] ?? '')), 0, 80) ?: null;
            $printCode = mb_substr(trim((string) ($_POST['print_code'] ?? '')), 0, 40) ?: null;

            $errors = [];
            if (!isset(LAB_PRINT_LAYOUTS[$printLayout])) {
                $errors[] = 'Please choose a printed result layout.';
            }
            if ($name === '') {
                $errors[] = 'Please give the test a name.';
            }
            if ($price !== null && (!preg_match('/^\d{1,6}(\.\d{1,2})?$/', $price))) {
                $errors[] = 'The price must be an amount in pesos, e.g. 350 or 1250.50.';
            }
            if (!isset(LAB_TEMPLATES[$template])) {
                $errors[] = 'Please choose a form template.';
            }
            $sections = get_lab_sections($conn);
            if ($sectionId !== null && !isset($sections[$sectionId])) {
                $errors[] = 'Please choose an active lab section.';
            }
            $stmt = $conn->prepare("SELECT lab_test_id FROM lab_tests WHERE (test_name = ? OR (code IS NOT NULL AND code = ?)) AND lab_test_id <> ? LIMIT 1");
            $codeCheck = $code ?? '';
            $stmt->bind_param('ssi', $name, $codeCheck, $id);
            $stmt->execute();
            if ($stmt->get_result()->fetch_row()) {
                $errors[] = 'Another test already has that name or code.';
            }
            $stmt->close();
            if ($errors) {
                done('error', implode("\n", $errors), $back);
            }
            $category = $sectionId !== null ? $sections[$sectionId]['name'] : 'General';

            if ($id) {
                $old = $conn->query("SELECT price, run_days, requires_fasting, is_composite, print_layout, result_title, method, print_code FROM lab_tests WHERE lab_test_id = " . $id)->fetch_assoc();
                $stmt = $conn->prepare("UPDATE lab_tests SET test_name = ?, code = ?, category = ?, section_id = ?, result_template = ?, specimen = ?, performed_where = ?, referred_to = ?,
                                            is_confidential = ?, needs_verification = ?, requires_attachment = ?, is_active = ?, sort_order = ?,
                                            price = ?, run_days = ?, requires_fasting = ?, is_composite = ? WHERE lab_test_id = ?");
                $stmt->bind_param('sssissssiiiiissiii', $name, $code, $category, $sectionId, $template, $specimen, $where, $referredTo, $conf, $verify, $attach, $active, $sort, $price, $runDays, $fasting, $composite, $id);
                $stmt->execute();
                $stmt->close();
                save_print_fields($conn, $id, $printLayout, $resultTitle, $method, $printCode);
                // Price / days / fasting changes are spelled out in the audit log.
                $changes = [];
                foreach (['print_layout' => ['printed layout', $printLayout], 'result_title' => ['result title', $resultTitle], 'method' => ['method', $method], 'print_code' => ['print code', $printCode]] as $col => [$label, $new]) {
                    if ($old && (string) $old[$col] !== (string) $new) {
                        $changes[] = $label . ' ' . ((string) $old[$col] !== '' ? $old[$col] : 'none') . ' → ' . ((string) $new !== '' ? $new : 'none');
                    }
                }
                if ($old && (string) $old['price'] !== (string) ($price === null ? '' : number_format((float) $price, 2, '.', ''))) {
                    $changes[] = 'price ' . (lab_peso($old['price']) ?: 'none') . ' → ' . (lab_peso($price) ?: 'none');
                }
                if ($old && (string) $old['run_days'] !== (string) $runDays) {
                    $changes[] = 'test days ' . (lab_run_days_label($old['run_days']) ?: 'every day') . ' → ' . (lab_run_days_label($runDays) ?: 'every day');
                }
                if ($old && (int) $old['requires_fasting'] !== $fasting) {
                    $changes[] = $fasting ? 'now requires fasting' : 'no longer requires fasting';
                }
                if ($old && (int) $old['is_composite'] !== $composite) {
                    $changes[] = $composite ? 'now made of other tests' : 'no longer made of other tests';
                }
                write_audit_log($conn, $adminId, 'admin', 'lab_test_updated', 'laboratory', "Updated lab test {$name}." . ($changes ? ' ' . ucfirst(implode('; ', $changes)) . '.' : ''));
                done('success', "{$name} saved.", $back);
            }
            $stmt = $conn->prepare("INSERT INTO lab_tests (test_name, code, category, section_id, result_template, specimen, performed_where, referred_to, is_confidential, needs_verification, requires_attachment, is_active, sort_order, price, run_days, requires_fasting, is_composite)
                                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->bind_param('sssissssiiiiissii', $name, $code, $category, $sectionId, $template, $specimen, $where, $referredTo, $conf, $verify, $attach, $active, $sort, $price, $runDays, $fasting, $composite);
            $stmt->execute();
            $newId = (int) $conn->insert_id;
            $stmt->close();
            save_print_fields($conn, $newId, $printLayout, $resultTitle, $method, $printCode);
            write_audit_log($conn, $adminId, 'admin', 'lab_test_created', 'laboratory', "Added lab test {$name}.");
            done('success', $composite ? "{$name} added. Now add its component tests below." : "{$name} added. Now add its form fields below.", 'lab-test-edit.php?id=' . $newId);
        }

    case 'save_components': {
            // A panel's component tests (2026-12-08): reorder, remove, add one.
            // Only active, non-panel tests; never the panel itself.
            $testId = (int) ($_POST['lab_test_id'] ?? 0);
            $back = 'lab-test-edit.php?id=' . $testId;
            $panel = $conn->query("SELECT test_name, is_composite FROM lab_tests WHERE lab_test_id = " . $testId)->fetch_assoc();
            if (!$panel) {
                done('error', 'That lab test was not found.', 'lab-tests.php');
            }
            if ((int) $panel['is_composite'] !== 1) {
                done('error', 'Tick "Made of other tests" and save the settings first.', $back);
            }
            $current = [];
            $res = $conn->query("SELECT component_test_id FROM lab_test_components WHERE panel_test_id = " . $testId);
            while ($r = $res->fetch_assoc()) {
                $current[(int) $r['component_test_id']] = true;
            }
            $addId = (int) ($_POST['add_component'] ?? 0);
            if ($addId) {
                $stmt = $conn->prepare("SELECT test_name FROM lab_tests WHERE lab_test_id = ? AND is_active = 1 AND is_composite = 0");
                $stmt->bind_param('i', $addId);
                $stmt->execute();
                $addRow = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if (!$addRow || $addId === $testId) {
                    done('error', 'Please choose an active test that is not a panel itself.', $back);
                }
            }

            $conn->begin_transaction();
            $removed = [];
            $maxSort = 0;
            $upd = $conn->prepare("UPDATE lab_test_components SET sort_order = ? WHERE panel_test_id = ? AND component_test_id = ?");
            $del = $conn->prepare("DELETE FROM lab_test_components WHERE panel_test_id = ? AND component_test_id = ?");
            foreach ((array) ($_POST['components'] ?? []) as $c) {
                $cid = (int) ($c['id'] ?? 0);
                if (!isset($current[$cid])) {
                    continue;
                }
                if (!empty($c['remove'])) {
                    $del->bind_param('ii', $testId, $cid);
                    $del->execute();
                    $removed[] = $cid;
                    continue;
                }
                $s = max(0, min(9999, (int) ($c['sort'] ?? 0)));
                $maxSort = max($maxSort, $s);
                $upd->bind_param('iii', $s, $testId, $cid);
                $upd->execute();
            }
            $upd->close();
            $del->close();
            if ($addId && !isset($current[$addId])) {
                $s = $maxSort + 10;
                $ins = $conn->prepare("INSERT INTO lab_test_components (panel_test_id, component_test_id, sort_order) VALUES (?, ?, ?)");
                $ins->bind_param('iii', $testId, $addId, $s);
                $ins->execute();
                $ins->close();
            }
            $conn->commit();
            $parts = [];
            if ($addId && !isset($current[$addId])) {
                $parts[] = 'added ' . $addRow['test_name'];
            }
            if ($removed) {
                $parts[] = 'removed ' . count($removed);
            }
            write_audit_log($conn, $adminId, 'admin', 'lab_test_components_updated', 'laboratory', "Updated the components of {$panel['test_name']}" . ($parts ? ': ' . implode(', ', $parts) : '') . '.');
            done('success', "Components of {$panel['test_name']} saved.", $back);
        }

    case 'save_parameters': {
            $testId = (int) ($_POST['lab_test_id'] ?? 0);
            $back = 'lab-test-edit.php?id=' . $testId;
            $exists = $conn->query("SELECT test_name FROM lab_tests WHERE lab_test_id = " . $testId)->fetch_assoc();
            if (!$exists) {
                done('error', 'That lab test was not found.', 'lab-tests.php');
            }
            $own = [];
            $res = $conn->query("SELECT parameter_id FROM lab_test_parameters WHERE lab_test_id = " . $testId);
            while ($r = $res->fetch_assoc()) {
                $own[(int) $r['parameter_id']] = true;
            }
            $rows = is_array($_POST['params'] ?? null) ? $_POST['params'] : [];
            $clean = [];
            $errors = [];
            foreach ($rows as $r) {
                $pid = (int) ($r['id'] ?? 0);
                $name = mb_substr(trim((string) ($r['name'] ?? '')), 0, 80);
                if ($pid === 0 && $name === '') {
                    continue; // the blank "add" row
                }
                if ($pid !== 0 && !isset($own[$pid])) {
                    continue;
                }
                $type = (string) ($r['type'] ?? 'number');
                $choices = trim((string) ($r['choices'] ?? ''));
                $normal = trim((string) ($r['normal'] ?? ''));
                $formula = (string) ($r['formula'] ?? '');
                $dec = trim((string) ($r['decimals'] ?? ''));
                if ($name === '') {
                    $errors[] = 'Every field needs a name.';
                    continue;
                }
                if (!isset(LAB_INPUT_TYPES[$type])) {
                    $errors[] = "{$name}: please choose an input type.";
                    continue;
                }
                $list = array_values(array_filter(array_map('trim', explode('|', $choices)), 'strlen'));
                if ($type === 'choice' && count($list) < 2) {
                    $errors[] = "{$name}: a pick-one field needs at least two choices, separated by |.";
                    continue;
                }
                $normals = array_values(array_filter(array_map('trim', explode('|', $normal)), 'strlen'));
                foreach ($normals as $nv) {
                    if (!in_array($nv, $list, true)) {
                        $errors[] = "{$name}: the normal value \"{$nv}\" is not one of its choices.";
                        continue 2;
                    }
                }
                if ($type === 'computed' && !in_array($formula, ['ldl_friedewald', 'vldl'], true)) {
                    $errors[] = "{$name}: a computed field needs a formula.";
                    continue;
                }
                $clean[] = [
                    'id' => $pid,
                    'sort' => max(0, min(9999, (int) ($r['sort'] ?? 0))),
                    'group' => mb_substr(trim((string) ($r['group'] ?? '')), 0, 60) ?: null,
                    'name' => $name,
                    'unit' => mb_substr(trim((string) ($r['unit'] ?? '')), 0, 30) ?: null,
                    'type' => $type,
                    'choices' => $type === 'choice' ? implode('|', $list) : null,
                    'normal' => $type === 'choice' && $normals ? implode('|', $normals) : null,
                    'normal_text' => mb_substr(trim((string) ($r['normal_text'] ?? '')), 0, 60) ?: null,
                    'decimals' => $dec === '' ? null : max(0, min(4, (int) $dec)),
                    'formula' => $type === 'computed' ? $formula : null,
                    'required' => isset($r['required']) ? 1 : 0,
                    'active' => isset($r['active']) ? 1 : 0,
                ];
            }
            if ($errors) {
                done('error', implode("\n", array_unique($errors)), $back);
            }
            $upd = $conn->prepare("UPDATE lab_test_parameters SET group_label = ?, name = ?, unit = ?, input_type = ?, choices = ?, normal_choices = ?, normal_text = ?, decimals = ?, formula = ?, is_required = ?, sort_order = ?, is_active = ?
                                   WHERE parameter_id = ? AND lab_test_id = ?");
            $ins = $conn->prepare("INSERT INTO lab_test_parameters (lab_test_id, group_label, name, unit, input_type, choices, normal_choices, normal_text, decimals, formula, is_required, sort_order, is_active)
                                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $added = 0;
            foreach ($clean as $c) {
                if ($c['id']) {
                    $upd->bind_param('sssssssisiiiii', $c['group'], $c['name'], $c['unit'], $c['type'], $c['choices'], $c['normal'], $c['normal_text'], $c['decimals'], $c['formula'], $c['required'], $c['sort'], $c['active'], $c['id'], $testId);
                    $upd->execute();
                } else {
                    $ins->bind_param('isssssssisiii', $testId, $c['group'], $c['name'], $c['unit'], $c['type'], $c['choices'], $c['normal'], $c['normal_text'], $c['decimals'], $c['formula'], $c['required'], $c['sort'], $c['active']);
                    $ins->execute();
                    $added++;
                }
            }
            $upd->close();
            $ins->close();
            write_audit_log($conn, $adminId, 'admin', 'lab_test_fields_updated', 'laboratory', "Updated the form fields of {$exists['test_name']}.");
            done('success', 'Form fields saved' . ($added ? " ({$added} added)" : '') . '.', $back);
        }

    case 'save_ranges': {
            $paramId = (int) ($_POST['parameter_id'] ?? 0);
            $back = 'lab-test-ranges.php?parameter_id=' . $paramId;
            $param = $conn->query("SELECT p.name, t.test_name FROM lab_test_parameters p JOIN lab_tests t ON t.lab_test_id = p.lab_test_id WHERE p.parameter_id = " . $paramId)->fetch_assoc();
            if (!$param) {
                done('error', 'That field was not found.', 'lab-tests.php');
            }
            $own = [];
            $res = $conn->query("SELECT range_id FROM lab_reference_ranges WHERE parameter_id = " . $paramId);
            while ($r = $res->fetch_assoc()) {
                $own[(int) $r['range_id']] = true;
            }
            $units = ['day', 'month', 'year'];
            $errors = [];
            $keep = [];
            $remove = [];
            foreach ((is_array($_POST['ranges'] ?? null) ? $_POST['ranges'] : []) as $i => $r) {
                $rid = (int) ($r['id'] ?? 0);
                if ($rid && !isset($own[$rid])) {
                    continue;
                }
                if ($rid && !empty($r['remove'])) {
                    $remove[] = $rid;
                    continue;
                }
                $vals = [];
                foreach (['low', 'high', 'clow', 'chigh'] as $k) {
                    $vals[$k] = num_or_null($r[$k] ?? '');
                }
                $from = trim((string) ($r['age_from'] ?? ''));
                $to = trim((string) ($r['age_to'] ?? ''));
                if (!$rid && $from === '' && $to === '' && !array_filter($vals, fn($v) => $v !== null)) {
                    continue; // blank "add" row
                }
                $row = 'Row ' . ($i + 1);
                if (in_array(false, $vals, true)) {
                    $errors[] = "{$row}: limits must be numbers.";
                    continue;
                }
                if ($vals['low'] === null && $vals['high'] === null) {
                    $errors[] = "{$row}: give a low limit, a high limit or both.";
                    continue;
                }
                if ($vals['low'] !== null && $vals['high'] !== null && $vals['low'] > $vals['high']) {
                    $errors[] = "{$row}: the low limit is above the high limit.";
                    continue;
                }
                $fromUnit = in_array($r['age_from_unit'] ?? '', $units, true) ? $r['age_from_unit'] : 'year';
                $toUnit = in_array($r['age_to_unit'] ?? '', $units, true) ? $r['age_to_unit'] : 'year';
                if (($from !== '' && !ctype_digit($from)) || ($to !== '' && !ctype_digit($to))
                    || ($from !== '' && strlen($from) > 4) || ($to !== '' && strlen($to) > 4)
                ) {
                    $errors[] = "{$row}: ages must be whole numbers (up to 9999 days / months / years).";
                    continue;
                }
                $keep[] = [
                    'id' => $rid,
                    'sex' => in_array($r['sex'] ?? '', ['any', 'male', 'female'], true) ? $r['sex'] : 'any',
                    'from' => $from === '' ? 0 : (int) $from,
                    'from_unit' => $fromUnit,
                    'to' => $to === '' ? null : (int) $to,
                    'to_unit' => $to === '' ? null : $toUnit,
                ] + $vals;
            }
            if ($errors) {
                done('error', implode("\n", $errors), $back);
            }
            $conn->begin_transaction();
            $del = $conn->prepare("DELETE FROM lab_reference_ranges WHERE range_id = ? AND parameter_id = ?");
            foreach ($remove as $rid) {
                $del->bind_param('ii', $rid, $paramId);
                $del->execute();
            }
            $del->close();
            $upd = $conn->prepare("UPDATE lab_reference_ranges SET sex = ?, age_from = ?, age_from_unit = ?, age_to = ?, age_to_unit = ?, low = ?, high = ?, critical_low = ?, critical_high = ? WHERE range_id = ? AND parameter_id = ?");
            $ins = $conn->prepare("INSERT INTO lab_reference_ranges (parameter_id, sex, age_from, age_from_unit, age_to, age_to_unit, low, high, critical_low, critical_high) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            foreach ($keep as $k) {
                if ($k['id']) {
                    $upd->bind_param('sisisddddii', $k['sex'], $k['from'], $k['from_unit'], $k['to'], $k['to_unit'], $k['low'], $k['high'], $k['clow'], $k['chigh'], $k['id'], $paramId);
                    $upd->execute();
                } else {
                    $ins->bind_param('isisisdddd', $paramId, $k['sex'], $k['from'], $k['from_unit'], $k['to'], $k['to_unit'], $k['low'], $k['high'], $k['clow'], $k['chigh']);
                    $ins->execute();
                }
            }
            $upd->close();
            $ins->close();
            $conn->commit();
            write_audit_log($conn, $adminId, 'admin', 'lab_ranges_updated', 'laboratory', "Updated the normal ranges of {$param['test_name']} — {$param['name']}.");
            done('success', "Normal ranges for {$param['name']} saved.", $back);
        }

    default:
        done('error', 'Unknown action.', 'lab-tests.php');
}

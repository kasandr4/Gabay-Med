<?php
// laboratory/result-entry.php?id=LAB_ORDER_ID
// The result form for one lab test (2026-10-14, 056_lab_results.sql).
//
// One generic form for all six templates: each parameter row is drawn from
// its input type (number / count / choice / text / paragraph / computed),
// with the normal range picked for THIS patient's age and sex. While the
// medical technologist types, the page asks result-actions.php
// (action=preview) for the flags, the computed values (LDL, VLDL) and the
// possible findings - the same PHP code that saves them, so the screen and
// the saved result can't disagree.
//
// Save draft keeps the test on the queue as "Results in progress".
// Submit sends it to the pathologist (or, for Imaging & ECG, releases it
// with the attached signed reading). A critical value alerts the ordering
// doctor straight away on submit, before verification.
//
// 2026-12-08 (OMCDH result sheets): fields come in the printout's groups and
// order (lab_test_parameters), each unit beside its box; Sample ID shown;
// "Time analyzed" for the CBC; "Method" for chemistry / screening tests
// (filled from Admin > Lab Tests, can be changed for this sample); the CBC
// remark starts as "Please correlate clinically."

require_once '../includes/auth_guard.php';
require_role('laboratory');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/family.php';
require_once '../includes/lab_results.php';

$current_page = 'queue';
$staffId = (int) $_SESSION['user_id'];
$orderId = (int) ($_GET['id'] ?? 0);

$order = $orderId > 0 ? lab_load_order($conn, $orderId) : null;
if (!$order) {
    $_SESSION['lab_flash'] = ['type' => 'error', 'message' => 'That lab test was not found.'];
    header('Location: queue.php');
    exit;
}
if (!lab_user_can_handle($conn, $staffId, $order['section_id'] !== null ? (int) $order['section_id'] : null)) {
    $_SESSION['lab_flash'] = ['type' => 'error', 'message' => 'This test belongs to another lab section.'];
    header('Location: queue.php');
    exit;
}
if ($order['status'] === 'pending') {
    $_SESSION['lab_flash'] = ['type' => 'error', 'message' => "Mark the sample for {$order['test_name']} as collected first."];
    header('Location: queue.php');
    exit;
}
if ($order['status'] !== 'accepted') {
    header('Location: result.php?id=' . $orderId);
    exit;
}

$test = $order['lab_test_id'] ? lab_test_definition($conn, (int) $order['lab_test_id']) : null;
$params = $test['parameters'] ?? [];
$ranges = $test ? lab_ranges_for_test($conn, $test, $order['sex'], $order['birthdate']) : [];

// Values to show: what was posted back after an error, else what's saved.
$saved = [];
foreach (lab_order_results($conn, $orderId) as $r) {
    if ($r['parameter_id'] !== null) {
        $saved[(int) $r['parameter_id']] = (string) $r['value'];
    }
}
$old = $_SESSION['lab_form_old'][$orderId] ?? null;
unset($_SESSION['lab_form_old'][$orderId]);
$values = $old['values'] ?? $saved;
$rows = $test ? lab_build_result_rows($test, $values, $ranges) : [];
$flagByParam = [];
foreach ($rows as $r) {
    $flagByParam[$r['parameter_id']] = $r;
}
$findings = $rows ? lab_findings($order['test_code'], $rows, $order['test_name']) : [];
$hasCritical = (bool) array_filter($rows, fn($r) => in_array($r['flag'], ['HH', 'LL'], true));

$guardianLine = lab_guardian_line($conn, $order);
$templateKey = $test['result_template'] ?? 'single';
$needsVerification = $test ? (int) $test['needs_verification'] === 1 : true;
$requiresAttachment = ($test && (int) $test['requires_attachment'] === 1) || !$params;

$flash = $_SESSION['lab_flash'] ?? null;
unset($_SESSION['lab_flash']);

$specimen = $old['specimen'] ?? ($order['specimen'] ?? $order['default_specimen'] ?? '');
$collectedAt = $old['collected_at'] ?? ($order['collected_at'] ? date('Y-m-d\TH:i', strtotime($order['collected_at'])) : date('Y-m-d\TH:i'));
$remarks = $old['remarks'] ?? ($order['result_remarks'] ?? '');
// 2026-12-08 OMCDH sheets: the CBC's default remark, the method line
// (chemistry / screening) and the CBC's "Time analyzed".
$layout = (string) ($order['print_layout'] ?? 'standard');
if ($remarks === '' && $layout === 'cbc' && !$order['has_results']) {
    $remarks = 'Please correlate clinically.';
}
$method = $old['result_method'] ?? ($order['result_method'] ?? $order['default_method'] ?? '');
$showMethod = trim((string) $method) !== '' || in_array($layout, ['chemistry', 'screening'], true);
$analyzedAt = $old['analyzed_at'] ?? ($order['analyzed_at'] ? date('Y-m-d\TH:i', strtotime($order['analyzed_at'])) : date('Y-m-d\TH:i'));

/** Input for one parameter row. */
function lab_input_html(array $p, string $value, string $templateKey, string $flag): string
{
    $pid = (int) $p['parameter_id'];
    $name = 'values[' . $pid . ']';
    $req = (int) $p['is_required'] === 1 ? ' data-required="1"' : '';
    $v = htmlspecialchars($value);
    $flagClass = $flag !== '' ? ' is-' . $flag : '';
    switch ($p['input_type']) {
        case 'number':
            return '<input type="text" inputmode="decimal" class="num lab-val' . $flagClass . '" name="' . $name . '" value="' . $v . '" data-pid="' . $pid . '" autocomplete="off"' . $req . '>';
        case 'count':
            return '<input type="text" class="lab-val' . $flagClass . '" name="' . $name . '" value="' . $v . '" data-pid="' . $pid . '" placeholder="e.g. 0-2" autocomplete="off"' . $req . '>';
        case 'computed':
            return '<input type="text" class="num lab-val' . $flagClass . '" value="' . $v . '" data-pid="' . $pid . '" data-computed="1" readonly tabindex="-1" title="Worked out from the other values">';
        case 'choice':
            $choices = lab_param_choices($p);
            $normals = array_map('mb_strtolower', array_map('trim', explode('|', (string) $p['normal_choices'])));
            $hasNormals = trim((string) $p['normal_choices']) !== '';
            if (in_array($templateKey, ['posneg', 'choice'], true) || count($choices) <= 3) {
                $h = '<div class="lab-chips" role="radiogroup" aria-label="' . htmlspecialchars($p['name']) . '">';
                foreach ($choices as $c) {
                    $abn = $hasNormals && !in_array(mb_strtolower($c), $normals, true) ? ' is-abn' : '';
                    $h .= '<label class="lab-chip"><input type="radio" name="' . $name . '" value="' . htmlspecialchars($c) . '" data-pid="' . $pid . '"' . ($value === $c ? ' checked' : '') . $req . '><span class="' . trim($abn) . '">' . htmlspecialchars($c) . '</span></label>';
                }
                return $h . '</div>';
            }
            $h = '<select name="' . $name . '" data-pid="' . $pid . '" class="' . trim($flagClass) . '"' . $req . '><option value="">— choose —</option>';
            foreach ($choices as $c) {
                $h .= '<option' . ($value === $c ? ' selected' : '') . '>' . htmlspecialchars($c) . '</option>';
            }
            return $h . '</select>';
        case 'longtext':
            return '<textarea name="' . $name . '" rows="3" data-pid="' . $pid . '"' . $req . '>' . $v . '</textarea>';
        default:
            return '<input type="text" name="' . $name . '" value="' . $v . '" data-pid="' . $pid . '" style="width:100%;max-width:320px;"' . $req . '>';
    }
}

$anyRanges = (bool) array_filter($params, fn($p) => in_array($p['input_type'], ['number', 'count', 'computed', 'choice'], true));
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Enter results - <?php echo htmlspecialchars($order['test_name']); ?> - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/pharmacist-dashboard.css">
    <link rel="stylesheet" href="../assets/css/lab-results.css?v=<?= @filemtime(__DIR__ . '/../assets/css/lab-results.css') ?>">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content lab-wrap">
            <div class="page-header">
                <div>
                    <h1>Enter results — <?php echo htmlspecialchars($order['test_name']); ?></h1>
                    <p class="lab-sub"><?php echo htmlspecialchars($order['request_no'] ?? 'No LR number'); ?> · <?php echo htmlspecialchars($order['section_name'] ?? 'Unassigned'); ?>
                        <?php if (isset(LAB_TEMPLATES[$templateKey])): ?> · <span class="lab-tpl" style="width:19px;height:19px;font-size:12px;font-weight:500"><?php echo LAB_TEMPLATES[$templateKey][0]; ?></span> <?php echo htmlspecialchars(LAB_TEMPLATES[$templateKey][1]); ?><?php endif; ?>
                            <?php if (($order['priority'] ?? '') === 'urgent'): ?> · <span class="lab-pill lab-pill-stat">STAT</span><?php endif; ?></p>
                </div>
            </div>

            <?php if ($flash): ?>
                <div class="lab-flash <?php echo $flash['type'] === 'success' ? 'ok' : 'err'; ?>"><?php echo nl2br(htmlspecialchars($flash['message'])); ?></div>
            <?php endif; ?>
            <?php if (!empty($order['return_reason'])): ?>
                <div class="lab-warn"><b>Returned for correction</b> by <?php echo htmlspecialchars(trim(($order['returned_first'] ?? '') . ' ' . ($order['returned_last'] ?? '')) ?: 'the pathologist'); ?>: “<?php echo htmlspecialchars($order['return_reason']); ?>”</div>
            <?php endif; ?>
            <?php if ((int) $order['is_confidential'] === 1): ?>
                <div class="lab-lock">🔒 <b>Confidential test.</b> Only the ordering doctor, the pathologist and the patient can see this result. The test isn't named in any notification.</div>
            <?php endif; ?>

            <form method="POST" action="result-actions.php" enctype="multipart/form-data" id="labResultForm" novalidate>
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="save_results">
                <input type="hidden" name="lab_order_id" value="<?php echo $orderId; ?>">

                <div class="lab-card">
                    <div class="lab-grid4">
                        <div><span>Patient</span><?php echo htmlspecialchars($order['patient_name']); ?> <span class="lab-muted">(Patient #<?php echo (int) $order['patient_id']; ?>)</span></div>
                        <div><span>Age / Sex</span><?php echo htmlspecialchars(lab_age_sex_label($order['birthdate'], $order['sex']) ?: '—'); ?></div>
                        <div><span><?php echo $guardianLine ? 'Parent / guardian' : 'Ordered'; ?></span><?php echo htmlspecialchars($guardianLine ?: date('M j, Y g:i A', strtotime($order['created_at']))); ?></div>
                        <div><span>Ordered by</span><?php echo htmlspecialchars($order['doctor_name']); ?><?php echo $order['doctor_department'] ? ' · ' . htmlspecialchars($order['doctor_department']) : ''; ?></div>
                        <div><span>Specimen</span><input aria-label="Specimen" type="text" name="specimen" value="<?php echo htmlspecialchars((string) $specimen); ?>" maxlength="60" style="width:100%;"></div>
                        <div><span>Collected</span><input aria-label="Collected" type="datetime-local" name="collected_at" value="<?php echo htmlspecialchars($collectedAt); ?>" max="<?php echo date('Y-m-d\TH:i'); ?>" style="width:100%;"></div>
                        <div><span>Sample ID</span><?php echo htmlspecialchars((string) ($order['sample_id'] ?? '')) ?: '<span class="lab-muted">—</span>'; ?></div>
                        <?php if ($layout === 'cbc'): ?>
                            <div><span>Time analyzed</span><input aria-label="Time analyzed" type="datetime-local" name="analyzed_at" value="<?php echo htmlspecialchars($analyzedAt); ?>" max="<?php echo date('Y-m-d\TH:i'); ?>" style="width:100%;"></div>
                        <?php endif; ?>
                        <?php if ($showMethod): ?>
                            <div><span>Method</span><input aria-label="Method" type="text" name="result_method" value="<?php echo htmlspecialchars((string) $method); ?>" maxlength="80" placeholder="e.g. HPLC" style="width:100%;"></div>
                        <?php endif; ?>
                        <div style="grid-column: span 2;"><span>Doctor's note</span><?php echo $order['notes'] ? '<i>' . htmlspecialchars($order['notes']) . '</i>' : '<span class="lab-muted">—</span>'; ?></div>
                    </div>
                </div>

                <div class="lab-card">
                    <h2>Results</h2>
                    <?php if (!$params): ?>
                        <p class="lab-hint">This test has no result form yet (no parameters in Admin › Lab Tests). Attach the result file below and add any remarks.</p>
                    <?php else: ?>
                        <p class="lab-hint">Normal ranges are for <b>this patient's age and sex</b>. Out-of-range values are flagged as you type. Rows marked * are required to submit.</p>
                        <div class="lab-crit" id="labCritBox" <?php echo $hasCritical ? '' : 'hidden'; ?>><b>Critical value.</b> When you submit, the ordering doctor (<?php echo htmlspecialchars($order['doctor_name']); ?>) is notified immediately — before the pathologist verifies.</div>
                        <div class="lab-table-scroll">
                            <table id="labResultTable">
                                <thead>
                                    <tr>
                                        <th>Test</th>
                                        <th>Result</th>
                                        <?php if ($anyRanges): ?><th>Normal range</th>
                                            <th>Flag</th><?php endif; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php $group = null;
                                    $cols = $anyRanges ? 4 : 2;
                                    foreach ($params as $p):
                                        $pid = (int) $p['parameter_id'];
                                        $row = $flagByParam[$pid] ?? ['value' => '', 'flag' => '', 'ref_text' => ''];
                                        if ($p['group_label'] !== $group):
                                            $group = $p['group_label'];
                                            if ($group): ?>
                                                <tr>
                                                    <td class="lab-grp" colspan="<?php echo $cols; ?>"><?php echo htmlspecialchars($group); ?></td>
                                                </tr>
                                        <?php endif;
                                        endif; ?>
                                        <?php if ($p['input_type'] === 'longtext'): ?>
                                            <tr>
                                                <td style="vertical-align:top;padding-top:14px;"><?php echo htmlspecialchars($p['name']); ?><?php echo (int) $p['is_required'] ? ' *' : ''; ?></td>
                                                <td colspan="<?php echo $cols - 1; ?>"><?php echo lab_input_html($p, (string) $row['value'], $templateKey, ''); ?></td>
                                            </tr>
                                        <?php else: ?>
                                            <tr data-row-pid="<?php echo $pid; ?>">
                                                <td><?php echo htmlspecialchars($p['name']); ?><?php echo (int) $p['is_required'] && $p['input_type'] !== 'computed' ? ' *' : ''; ?><?php echo $p['input_type'] === 'computed' ? ' <small class="lab-muted">(computed)</small>' : ''; ?></td>
                                                <td><span class="lab-inline-cell"><?php echo lab_input_html($p, (string) $row['value'], $templateKey, (string) $row['flag']); ?><?php if (!empty($p['unit'])): ?><span class="lab-unit-inline"><?php echo lab_unit_html($p['unit']); ?></span><?php endif; ?></span></td>
                                                <?php if ($anyRanges): ?>
                                                    <td class="lab-ref"><?php echo htmlspecialchars((string) $row['ref_text']); ?></td>
                                                    <td class="lab-flag-cell"><?php echo lab_flag_badge((string) $row['flag']); ?></td>
                                                <?php endif; ?>
                                            </tr>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php if ($anyRanges) echo lab_flag_legend_html(); ?>
                        <div id="labFindings"><?php echo lab_findings_html($findings); ?></div>
                    <?php endif; ?>

                    <div class="lab-two" style="margin-top:16px;">
                        <label class="lab-field">Medical technologist's remarks
                            <textarea name="remarks" rows="3" maxlength="2000" placeholder="e.g. Platelet count confirmed by smear review."><?php echo htmlspecialchars((string) $remarks); ?></textarea>
                        </label>
                        <div>
                            <div style="font-size:13px;font-weight:600;margin-bottom:6px;">
                                <?php echo $requiresAttachment ? 'Attach the signed reading / result file <span style="color:var(--gm-red-700);">(required)</span>' : 'Attach machine printout <span class="lab-muted" style="font-weight:400;">(optional)</span>'; ?>
                            </div>
                            <div class="lab-upload">
                                <?php if (!empty($order['attachment_path'])): ?>
                                    <div style="margin-bottom:6px;">Attached: <a class="lab-file-link" href="lab-file.php?id=<?php echo $orderId; ?>" target="_blank"><?php echo htmlspecialchars($order['attachment_name'] ?: 'file'); ?></a> <span class="lab-muted">— choose a new file to replace it</span></div>
                                <?php endif; ?>
                                PDF, JPG or PNG · up to 5 MB
                                <input aria-label="Attach the result file (PDF, JPG or PNG)" type="file" name="attachment" accept="application/pdf,image/jpeg,image/png" <?php echo $requiresAttachment && empty($order['attachment_path']) ? 'data-required-file="1"' : ''; ?>>
                            </div>
                        </div>
                    </div>

                    <div class="lab-row end" style="margin-top:16px;">
                        <a class="lab-btn" href="queue.php">Back to queue</a>
                        <button type="submit" class="lab-btn" name="mode" value="draft">Save draft</button>
                        <button type="submit" class="lab-btn primary" name="mode" value="submit"><?php echo $needsVerification ? 'Submit to pathologist' : 'Submit &amp; release'; ?></button>
                    </div>
                    <p class="lab-legend">Performed by: <b><?php echo htmlspecialchars(trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''))); ?></b> (you). <?php echo $needsVerification
                                                                                                                                                                                        ? 'After submitting, the result is locked until the pathologist verifies or returns it.'
                                                                                                                                                                                        : 'Imaging &amp; ECG readings are released to the doctor as soon as you submit, with the signed reading attached.'; ?></p>
                </div>
            </form>
        </main>
    </div>

    <script>
        (function() {
            const form = document.getElementById('labResultForm');
            const table = document.getElementById('labResultTable');
            if (!form) return;

            // Submit: required rows + required file, checked here for a quick
            // message (the server checks again).
            form.addEventListener('submit', function(e) {
                const mode = e.submitter ? e.submitter.value : 'draft';
                if (mode !== 'submit') return;
                const missing = [];
                form.querySelectorAll('[data-required="1"]').forEach(function(el) {
                    if (el.type === 'radio') {
                        if (!form.querySelector('input[name="' + el.name + '"]:checked')) {
                            const row = el.closest('tr');
                            const label = row ? row.cells[0].textContent.replace('*', '').trim() : el.name;
                            if (!missing.includes(label)) missing.push(label);
                        }
                    } else if (!el.value.trim()) {
                        const row = el.closest('tr');
                        missing.push(row ? row.cells[0].textContent.replace('*', '').replace('(computed)', '').trim() : el.name);
                    }
                });
                const file = form.querySelector('[data-required-file="1"]');
                if (file && !file.files.length) missing.push('the result file');
                if (missing.length) {
                    e.preventDefault();
                    alert('Please fill in: ' + missing.join(', ') + '.');
                }
            });

            if (!table) return;
            let timer = null;

            function preview() {
                const fd = new FormData(form);
                fd.set('action', 'preview');
                fd.delete('attachment');
                fetch('result-actions.php', {
                        method: 'POST',
                        body: fd
                    })
                    .then(r => r.json())
                    .then(function(data) {
                        if (!data.success) return;
                        Object.keys(data.rows).forEach(function(pid) {
                            const info = data.rows[pid];
                            const tr = table.querySelector('tr[data-row-pid="' + pid + '"]');
                            if (!tr) return;
                            const input = tr.querySelector('input.lab-val, select');
                            if (input) {
                                input.classList.remove('is-H', 'is-L', 'is-HH', 'is-LL', 'is-A');
                                if (info.flag) input.classList.add('is-' + info.flag);
                                if (input.dataset.computed) input.value = info.value;
                            }
                            const cell = tr.querySelector('.lab-flag-cell');
                            if (cell) cell.innerHTML = info.badge;
                        });
                        document.getElementById('labFindings').innerHTML = data.findings_html;
                        const crit = document.getElementById('labCritBox');
                        if (crit) crit.hidden = !data.critical;
                    })
                    .catch(function() {});
            }
            form.addEventListener('input', function(e) {
                if (!e.target.dataset.pid) return;
                clearTimeout(timer);
                timer = setTimeout(preview, 250);
            });
            form.addEventListener('change', function(e) {
                if (e.target.dataset.pid) preview();
            });
        })();
    </script>
</body>

</html>
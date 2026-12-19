<?php
// doctor/lab-results.php?lab_request_id=ID
// A lab request's results for the doctor (2026-10-14, 056_lab_results.sql).
//
//   - every test of the request: its values with flags (once released by
//     the laboratory), remarks, attached file, who performed / verified it
//   - the automated "possible findings" - a starting point only. The
//     ordering doctor marks each Agree / Agree with changes / Not
//     applicable and writes the interpretation the PATIENT will see.
//   - Confirm interpretation = the old "Mark reviewed" (results_reviewed_*),
//     so the request leaves Results to review on the doctor's Home.
//
// Any doctor can open a request (the patient may be seen by another
// doctor), but only the ORDERING doctor confirms the interpretation, and a
// confidential test's values (HIV) are shown to the ordering doctor only.

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/not_found.php'; // friendly not-found page (2026-10-16)
require_once '../includes/csrf.php';
require_once '../includes/family.php';
require_once '../includes/lab_results.php';
require_once '../includes/lab_request_slip.php';

$active_page = 'dashboard';
$current_page = 'dashboard';
$doctorId = (int) $_SESSION['user_id'];
$requestId = (int) ($_GET['lab_request_id'] ?? 0);

$stmt = $conn->prepare(
    "SELECT lr.*, p.first_name, p.last_name, p.birthdate, p.sex, p.guardian_id,
            d.first_name AS d_first, d.last_name AS d_last,
            rv.first_name AS rv_first, rv.last_name AS rv_last
     FROM lab_requests lr
     JOIN users p ON p.user_id = lr.patient_id
     JOIN users d ON d.user_id = lr.doctor_id
     LEFT JOIN users rv ON rv.user_id = lr.results_reviewed_by
     WHERE lr.lab_request_id = ?"
);
$stmt->bind_param('i', $requestId);
$stmt->execute();
$req = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$req) {
    gm_not_found('Lab request not found', $requestId > 0 ? 'This lab request doesn\'t exist any more, or the link is wrong. Open it again from Results to review on your Home, or from the patient\'s record.' : 'No lab request was picked. Open one from Results to review on your Home.', [['Back to Home', 'dashboard.php#labReview'], ['Patient Records', 'patient-records.php']], 404, $requestId > 0 ? [['You asked for', format_lab_request_number($requestId)]] : []);
}
$isOrdering = (int) $req['doctor_id'] === $doctorId;

$orderIds = array_map('intval', array_column(
    $conn->query("SELECT lab_order_id FROM lab_orders WHERE lab_request_id = " . $requestId . " ORDER BY lab_order_id")->fetch_all(MYSQLI_ASSOC),
    'lab_order_id'
));
$orders = [];
$findings = [];
$allDone = (bool) $orderIds;
foreach ($orderIds as $oid) {
    $o = lab_load_order($conn, $oid);
    $o['hidden'] = (int) $o['is_confidential'] === 1 && !$isOrdering;
    $o['rows'] = $o['status'] === 'completed' && !$o['hidden'] ? lab_order_results($conn, $oid) : [];
    $o['status_info'] = lab_queue_status($o);
    if ($o['status'] !== 'completed') {
        $allDone = false;
    }
    if ($o['rows']) {
        foreach (lab_findings($o['test_code'], $o['rows'], $o['test_name']) as $i => $f) {
            $findings[$oid . ':' . $i] = $f + ['test' => $o['test_name']];
        }
    }
    $orders[] = $o;
}
$reviewed = $req['results_reviewed_at'] !== null;
$decisions = json_decode((string) $req['findings_review'], true) ?: [];
$guardian = $orders ? lab_guardian_line($conn, $orders[0]) : null;
$canConfirm = $isOrdering && $allDone && !$reviewed;

$flash = $_SESSION['lab_review_flash'] ?? null;
unset($_SESSION['lab_review_flash']);
$decisionLabels = ['agree' => 'Agree', 'changes' => 'Agree, with changes', 'na' => 'Not applicable'];
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Lab results <?php echo htmlspecialchars($req['request_no'] ?? ''); ?> - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/lab-results.css?v=<?= @filemtime(__DIR__ . '/../assets/css/lab-results.css') ?>">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content lab-wrap">
            <div class="page-header">
                <div>
                    <h1>Lab results — <?php echo htmlspecialchars($req['request_no'] ?? 'Request'); ?></h1>
                    <p class="lab-sub"><?php echo htmlspecialchars(trim($req['first_name'] . ' ' . $req['last_name'])); ?> (<?php echo htmlspecialchars(lab_age_sex_label($req['birthdate'], $req['sex'])); ?>)<?php echo $guardian ? ' · Parent / guardian: ' . htmlspecialchars($guardian) : ''; ?>
                        · Ordered <?php echo date('M j, Y g:i A', strtotime($req['created_at'])); ?> by Dr. <?php echo htmlspecialchars(trim($req['d_first'] . ' ' . $req['d_last'])); ?></p>
                    <?php // LF-001 (2026-12-08): station, diagnosis, Sample ID and request tracking.
                    $trk = lab_request_tracking($conn, [$requestId])[$requestId] ?? null; ?>
                    <p class="lab-tracking">
                        <span><?php echo lab_request_station($req); ?></span>
                        <?php if (!empty($req['clinical_info'])): ?><span>Diagnosis / complaints: <?php echo htmlspecialchars($req['clinical_info']); ?></span><?php endif; ?>
                        <?php if (!empty($req['sample_id'])): ?><span>Sample ID <b><?php echo htmlspecialchars($req['sample_id']); ?></b></span><?php endif; ?>
                        <?php if ($trk && $trk['received_at']): ?><span>Received <?php echo htmlspecialchars(lab_slip_datetime($trk['received_at'])); ?></span><?php endif; ?>
                        <?php if ($trk && $trk['collected_at']): ?><span>Collected <?php echo htmlspecialchars(lab_slip_datetime($trk['collected_at'])); ?><?php echo $trk['collected_by'] ? ' by ' . htmlspecialchars($trk['collected_by']) : ''; ?></span><?php endif; ?>
                        <?php if ($trk && $trk['encoded_at']): ?><span>Encoded <?php echo htmlspecialchars(lab_slip_datetime($trk['encoded_at'])); ?><?php echo $trk['encoded_by'] ? ' by ' . htmlspecialchars($trk['encoded_by']) : ''; ?></span><?php endif; ?>
                        <span><a href="print-lab-order.php?lab_request_id=<?php echo $requestId; ?>" target="_blank" rel="noopener">Print request slip</a></span>
                    </p>
                </div>
            </div>

            <?php if ($flash): ?>
                <div class="lab-flash <?php echo $flash['type'] === 'success' ? 'ok' : 'err'; ?>"><?php echo htmlspecialchars($flash['message']); ?></div>
            <?php endif; ?>

            <?php foreach ($orders as $o): [$sl, $sc] = $o['status_info']; ?>
                <div class="lab-card">
                    <div class="lab-row between" style="margin-bottom:8px;">
                        <h2><?php echo htmlspecialchars($o['test_name']); ?> <small>· <?php echo htmlspecialchars($o['section_name'] ?? 'Unassigned'); ?></small></h2>
                        <div class="lab-row">
                            <span class="lab-pill <?php echo $sc; ?>"><?php echo htmlspecialchars($sl); ?></span>
                            <?php if ($o['status'] === 'completed' && !$o['hidden']): ?>
                                <a class="lab-btn sm" href="print-lab-result.php?lab_request_id=<?php echo $requestId; ?>&amp;lab_order_id=<?php echo (int) $o['lab_order_id']; ?>" target="_blank">Print</a>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php if ($o['hidden']): ?>
                        <div class="lab-lock" style="margin:0;">🔒 Confidential test — only the ordering doctor can see this result.</div>
                    <?php elseif ($o['status'] !== 'completed'): ?>
                        <p class="lab-hint" style="margin:0;">Not released yet. The laboratory will release it after the pathologist verifies it.</p>
                    <?php else: ?>
                        <?php if ((int) $o['is_confidential'] === 1): ?><div class="lab-lock">🔒 Confidential test.</div><?php endif; ?>
                        <?php if ($o['rows']): ?>
                            <div class="lab-table-scroll"><?php echo lab_results_table_html($o['rows']); ?></div>
                        <?php elseif (empty($o['attachment_path'])): ?>
                            <p class="lab-hint" style="margin:0;">Completed before results were entered in GabayMed — the result is on paper.</p>
                        <?php endif; ?>
                        <?php if (!empty($o['result_remarks'])): ?>
                            <div class="lab-note"><b>Remarks:</b> <?php echo nl2br(htmlspecialchars($o['result_remarks'])); ?></div>
                        <?php endif; ?>
                        <?php if (!empty($o['attachment_path'])): ?>
                            <p style="margin:12px 0 0;"><a class="lab-file-link" href="lab-file.php?id=<?php echo (int) $o['lab_order_id']; ?>" target="_blank">📎 <?php echo htmlspecialchars($o['attachment_name'] ?: 'Attached file'); ?></a></p>
                        <?php endif; ?>
                        <p class="lab-legend">
                            <?php if (!empty($o['referred_at'])): ?>Performed at <?php echo htmlspecialchars($o['referred_to']); ?> · uploaded by <?php echo htmlspecialchars($o['entered_name'] ?? '—'); ?>
                            <?php elseif ($o['entered_name']): ?>Performed by <?php echo htmlspecialchars($o['entered_name']); ?><?php echo $o['released_name'] && (int) $o['needs_verification'] === 1 ? ' · Verified by ' . htmlspecialchars($o['released_name']) . ' (Pathologist)' : ''; ?>
                        <?php endif; ?>
                        <?php echo $o['completed_at'] ? ' · released ' . date('M j, Y g:i A', strtotime($o['completed_at'])) : ''; ?></p>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>

            <div class="lab-card">
                <h2>Interpretation</h2>
                <?php if ($reviewed): ?>
                    <?php if (trim((string) $req['interpretation']) !== ''): ?>
                        <div class="lab-interp" style="margin-top:8px;"><?php echo nl2br(htmlspecialchars($req['interpretation'])); ?><br><small>— Confirmed by <?php echo $req['rv_first'] ? 'Dr. ' . htmlspecialchars(trim($req['rv_first'] . ' ' . $req['rv_last'])) : 'the doctor'; ?>, <?php echo date('M j, Y g:i A', strtotime($req['results_reviewed_at'])); ?> · shown to the patient</small></div>
                    <?php else: ?>
                        <p class="lab-hint">Reviewed <?php echo date('M j, Y g:i A', strtotime($req['results_reviewed_at'])); ?><?php echo $req['rv_first'] ? ' by Dr. ' . htmlspecialchars(trim($req['rv_first'] . ' ' . $req['rv_last'])) : ''; ?> (before written interpretations).</p>
                    <?php endif; ?>
                    <?php if ($decisions): ?>
                        <table style="margin-top:12px;">
                            <thead>
                                <tr>
                                    <th>Possible finding (system)</th>
                                    <th>Test</th>
                                    <th>Doctor's decision</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($decisions as $d): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($d['text'] ?? ''); ?></td>
                                        <td class="lab-ref"><?php echo htmlspecialchars($d['test'] ?? ''); ?></td>
                                        <td><?php echo htmlspecialchars($decisionLabels[$d['decision'] ?? ''] ?? '—'); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                <?php else: ?>
                    <p class="lab-hint">The system's possible findings are a starting point only. Confirm, change or reject each one — your interpretation is what the patient sees, and nothing reaches the patient until you confirm it.</p>
                    <?php if ($findings): ?>
                        <table>
                            <thead>
                                <tr>
                                    <th>Possible finding (system)</th>
                                    <th>Based on</th>
                                    <th>Your decision</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($findings as $key => $f): ?>
                                    <tr>
                                        <td><?php echo $f['critical'] ? '<b>' : ''; ?><?php echo htmlspecialchars($f['text']); ?><?php echo $f['critical'] ? '</b>' : ''; ?><span class="lab-test-sub"><?php echo htmlspecialchars($f['test']); ?></span></td>
                                        <td class="lab-ref" style="white-space:normal;"><?php echo htmlspecialchars($f['basis']); ?></td>
                                        <td>
                                            <select aria-label="Your decision on this finding" form="labInterpForm" name="decisions[<?php echo htmlspecialchars($key); ?>]" data-finding="<?php echo htmlspecialchars($f['text']); ?>" <?php echo $canConfirm ? '' : 'disabled'; ?>>
                                                <?php foreach ($decisionLabels as $v => $l): ?><option value="<?php echo $v; ?>"><?php echo $l; ?></option><?php endforeach; ?>
                                            </select>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php else: ?>
                        <p class="lab-hint"><?php echo $orders && array_filter($orders, fn($o) => $o['rows']) ? 'No possible findings — all released values are within the normal range.' : 'No results with values to interpret yet.'; ?></p>
                    <?php endif; ?>

                    <?php if ($canConfirm): ?>
                        <form method="POST" action="lab-review-actions.php" id="labInterpForm" style="margin-top:14px;">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="lab_request_id" value="<?php echo $requestId; ?>">
                            <label class="lab-field">Doctor's interpretation <span class="lab-muted" style="font-weight:400;">(shown to the patient)</span>
                                <textarea name="interpretation" id="labInterp" rows="4" maxlength="4000" required placeholder="e.g. Low platelet count with low white blood cells, consistent with dengue fever. Repeat CBC tomorrow; drink plenty of fluids; return immediately if bleeding or severe abdominal pain."></textarea>
                            </label>
                            <div class="lab-row between" style="margin-top:12px;">
                                <button type="button" class="lab-btn" id="labUseAgreed" <?php echo $findings ? '' : 'hidden'; ?>>Start from agreed findings</button>
                                <button type="submit" class="lab-btn primary">Confirm interpretation</button>
                            </div>
                            <p class="lab-legend">Saved with your name, date and time (audit trail). This also removes the request from Results to review on your Home.</p>
                        </form>
                    <?php elseif (!$isOrdering): ?>
                        <p class="lab-hint">Only the ordering doctor (Dr. <?php echo htmlspecialchars(trim($req['d_first'] . ' ' . $req['d_last'])); ?>) confirms the interpretation.</p>
                    <?php elseif (!$allDone): ?>
                        <p class="lab-hint">You can confirm the interpretation once every test in this request is released.</p>
                    <?php endif; ?>
                <?php endif; ?>
            </div>

            <div class="lab-row">
                <a class="lab-btn" href="dashboard.php#labReview">Back to Home</a>
                <?php if (array_filter($orders, fn($o) => $o['status'] === 'completed' && !$o['hidden'])): ?>
                    <a class="lab-btn" href="print-lab-result.php?lab_request_id=<?php echo $requestId; ?>" target="_blank">Print all released results</a>
                <?php endif; ?>
            </div>
        </main>
    </div>
    <script>
        (function() {
            const btn = document.getElementById('labUseAgreed');
            const box = document.getElementById('labInterp');
            if (!btn || !box) return;
            btn.addEventListener('click', function() {
                const lines = [];
                document.querySelectorAll('select[data-finding]').forEach(function(s) {
                    if (s.value !== 'na') lines.push(s.dataset.finding.replace(/ — critical, call the doctor now$/, '').replace(/ — critical$/, ''));
                });
                if (!lines.length) return;
                box.value = (box.value.trim() ? box.value.trim() + '\n' : '') + lines.join('. ') + '.';
                box.focus();
            });
        })();
    </script>
</body>

</html>
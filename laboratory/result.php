<?php
// laboratory/result.php?id=LAB_ORDER_ID
// One lab test, read-only, with whatever can be done next (2026-10-14,
// 056_lab_results.sql):
//   - Waiting for pathologist: the Pathologist verifies & releases or
//     returns it with a reason (not their own entry).
//   - Waiting for sample / Sample collected: refer it out (#refer).
//   - Referred out: print the referral slip; upload the outside lab's
//     signed result (#outside), which releases it.
//   - Released: print.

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
$current_page = $order['status'] === 'for_verification' ? 'verify' : ($order['status'] === 'completed' ? 'released' : 'queue');

$position = lab_user_position($conn, $staffId);
$isPathologist = $position === 'pathologist';
$rows = lab_order_results($conn, $orderId);
$findings = $rows ? lab_findings($order['test_code'], $rows, $order['test_name']) : [];
$guardianLine = lab_guardian_line($conn, $order);
[$statusLabel, $statusClass] = lab_queue_status($order);
$ownEntry = (int) $order['entered_by'] === $staffId;

$flash = $_SESSION['lab_flash'] ?? null;
unset($_SESSION['lab_flash']);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?php echo htmlspecialchars($order['test_name']); ?> - GabayMed</title>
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
                    <h1><?php echo $order['status'] === 'for_verification' ? 'Verify result — ' : ''; ?><?php echo htmlspecialchars($order['test_name']); ?></h1>
                    <p class="lab-sub"><?php echo htmlspecialchars($order['request_no'] ?? 'No LR number'); ?> · <?php echo htmlspecialchars($order['patient_name']); ?> · <?php echo htmlspecialchars($order['section_name'] ?? 'Unassigned'); ?>
                        <?php if ($order['entered_name']): ?> · <?php echo $order['status'] === 'completed' && !empty($order['referred_at']) ? 'uploaded' : 'performed'; ?> by <?php echo htmlspecialchars($order['entered_name']); ?><?php echo $order['entered_at'] ? ' at ' . date('M j, g:i A', strtotime($order['entered_at'])) : ''; ?><?php endif; ?></p>
                </div>
            </div>

            <?php if ($flash): ?>
                <div class="lab-flash <?php echo $flash['type'] === 'success' ? 'ok' : 'err'; ?>"><?php echo nl2br(htmlspecialchars($flash['message'])); ?></div>
            <?php endif; ?>
            <?php if ((int) $order['is_confidential'] === 1): ?>
                <div class="lab-lock">🔒 <b>Confidential test.</b> Only the ordering doctor, the pathologist and the patient can see this result.</div>
            <?php endif; ?>

            <div class="lab-card">
                <div class="lab-grid4">
                    <div><span>Status</span><span class="lab-pill <?php echo $statusClass; ?>"><?php echo htmlspecialchars($statusLabel); ?></span></div>
                    <div><span>Patient</span><?php echo htmlspecialchars($order['patient_name']); ?> · <?php echo htmlspecialchars(lab_age_sex_label($order['birthdate'], $order['sex']) ?: '—'); ?></div>
                    <div><span><?php echo $guardianLine ? 'Parent / guardian' : 'Patient No.'; ?></span><?php echo htmlspecialchars($guardianLine ?: '#' . $order['patient_id']); ?></div>
                    <div><span>Ordered by</span><?php echo htmlspecialchars($order['doctor_name']); ?></div>
                    <div><span>Specimen</span><?php echo htmlspecialchars($order['specimen'] ?: ($order['default_specimen'] ?? '—')); ?></div>
                    <div><span>Collected</span><?php echo $order['collected_at'] ? date('M j, Y g:i A', strtotime($order['collected_at'])) : '—'; ?></div>
                    <div><span>Doctor's note</span><?php echo $order['notes'] ? '<i>' . htmlspecialchars($order['notes']) . '</i>' : '—'; ?></div>
                    <div><span>Released</span><?php echo $order['completed_at'] ? date('M j, Y g:i A', strtotime($order['completed_at'])) . ($order['released_name'] ? ' · ' . htmlspecialchars($order['released_name']) : '') : '—'; ?></div>
                </div>
            </div>

            <?php if ($rows || !empty($order['attachment_path']) || !empty($order['result_remarks'])): ?>
                <div class="lab-card">
                    <h2>Results</h2>
                    <?php if ($rows): ?>
                        <div class="lab-table-scroll"><?php echo lab_results_table_html($rows); ?></div>
                        <?php echo lab_findings_html($findings); ?>
                    <?php endif; ?>
                    <?php if (!empty($order['result_remarks'])): ?>
                        <div class="lab-note"><b>Remarks:</b> <?php echo nl2br(htmlspecialchars($order['result_remarks'])); ?></div>
                    <?php endif; ?>
                    <?php if (!empty($order['attachment_path'])): ?>
                        <p style="margin:12px 0 0;"><a class="lab-file-link" href="lab-file.php?id=<?php echo $orderId; ?>" target="_blank">📎 <?php echo htmlspecialchars($order['attachment_name'] ?: 'Attached file'); ?></a></p>
                    <?php endif; ?>
                </div>
            <?php elseif ($order['status'] === 'completed'): ?>
                <div class="lab-card">
                    <p class="lab-hint" style="margin:0;">This test was completed before results were entered in GabayMed — the result is on paper.</p>
                </div>
            <?php endif; ?>

            <?php if ($order['status'] === 'for_verification'): ?>
                <div class="lab-card">
                    <?php if (!$isPathologist): ?>
                        <p class="lab-hint" style="margin:0;">Waiting for the pathologist to verify. Only a Pathologist can verify and release results.</p>
                    <?php elseif ($ownEntry): ?>
                        <p class="lab-hint" style="margin:0;">You entered this result yourself, so another pathologist has to verify it.</p>
                    <?php else: ?>
                        <p class="lab-hint">Check the values against the machine printout / smear. Nothing is released without this step.</p>
                        <div class="lab-row between">
                            <form method="POST" action="result-actions.php" class="lab-row" style="margin:0;">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="action" value="return">
                                <input type="hidden" name="lab_order_id" value="<?php echo $orderId; ?>">
                                <input aria-label="Reason for returning" type="text" name="reason" maxlength="255" placeholder="Reason (required to return)" required style="width:320px;">
                                <button type="submit" class="lab-btn warn">Return to <?php echo htmlspecialchars($order['entered_name'] ? explode(' ', $order['entered_name'])[0] : 'RMT'); ?></button>
                            </form>
                            <form method="POST" action="result-actions.php" style="margin:0;">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="action" value="verify">
                                <input type="hidden" name="lab_order_id" value="<?php echo $orderId; ?>">
                                <button type="submit" class="lab-btn primary">Verify &amp; release</button>
                            </form>
                        </div>
                        <p class="lab-legend">Verified by: <b><?php echo htmlspecialchars(trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''))); ?></b> (Pathologist) — your name, PRC no. and the time are saved and printed on the result. After release the result is locked.</p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if (in_array($order['status'], ['pending', 'accepted'], true)): ?>
                <div class="lab-card" id="refer">
                    <h2>Refer out</h2>
                    <?php if ($order['status'] === 'pending' && ($order['performed_where'] ?? '') === 'referred'): ?>
                        <p class="lab-hint"><span class="lab-ref-tag">Referred out</span> This test is done outside OMCDH (it is not on the request form LF-001), so no sample or results are entered here. Mark it as referred out, print the referral slip, and upload the outside lab's signed result when it comes back.</p>
                    <?php else: ?>
                        <p class="lab-hint">Send this test to another laboratory when it isn't done here. A referral slip prints with the same request number, and the outside lab's signed result is uploaded when it comes back.</p>
                    <?php endif; ?>
                    <form method="POST" action="result-actions.php" class="lab-row" style="margin:0;">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action" value="refer_out">
                        <input type="hidden" name="lab_order_id" value="<?php echo $orderId; ?>">
                        <label class="lab-muted" style="font-size:13px;">Referred to
                            <input type="text" name="referred_to" maxlength="120" required value="<?php echo htmlspecialchars($order['default_referred_to'] ?? ''); ?>" placeholder="e.g. Provincial Hospital laboratory (Calapan)" style="width:340px;margin-left:6px;">
                        </label>
                        <button type="submit" class="lab-btn">Mark as referred out</button>
                    </form>
                    <?php if ($order['status'] === 'accepted'): ?>
                        <p style="margin:14px 0 0;"><a class="lab-btn primary sm" href="result-entry.php?id=<?php echo $orderId; ?>">Enter results here instead</a></p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($order['status'] === 'referred'): ?>
                <div class="lab-card" id="outside">
                    <h2>Outside result</h2>
                    <p class="lab-hint">Referred to <b><?php echo htmlspecialchars($order['referred_to'] ?? ''); ?></b><?php echo $order['referred_at'] ? ' on ' . date('M j, Y', strtotime($order['referred_at'])) : ''; ?>.
                        <a href="print-result.php?id=<?php echo $orderId; ?>&amp;slip=1" target="_blank">Print referral slip</a>
                    </p>
                    <form method="POST" action="result-actions.php" enctype="multipart/form-data" style="margin:0;">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action" value="upload_outside">
                        <input type="hidden" name="lab_order_id" value="<?php echo $orderId; ?>">
                        <div class="lab-two">
                            <div class="lab-upload">The outside laboratory's <b>signed result</b> (PDF, JPG or PNG · up to 5 MB)<br><input aria-label="Outside laboratory's signed result (PDF, JPG or PNG)" type="file" name="attachment" accept="application/pdf,image/jpeg,image/png" required></div>
                            <label class="lab-field">Remarks (optional)<textarea name="remarks" rows="3" maxlength="2000" placeholder="e.g. Received Oct 15 from the RHU."></textarea></label>
                        </div>
                        <div class="lab-row end" style="margin-top:12px;"><button type="submit" class="lab-btn primary">Upload &amp; release</button></div>
                    </form>
                </div>
            <?php endif; ?>

            <div class="lab-row">
                <a class="lab-btn" href="<?php echo $order['status'] === 'for_verification' ? 'verify.php' : ($order['status'] === 'completed' ? 'released.php' : 'queue.php'); ?>">Back</a>
                <?php if ($order['status'] === 'completed'): ?>
                    <a class="lab-btn primary" href="print-result.php?id=<?php echo $orderId; ?>" target="_blank">Print result</a>
                <?php endif; ?>
            </div>
        </main>
    </div>
</body>

</html>
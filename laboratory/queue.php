<?php
// laboratory/queue.php
// The Laboratory portal's main screen: every lab test a doctor has ordered
// that hasn't been released yet, STAT first, then oldest first.
//
// RESULT FORMS (2026-10-14, 056_lab_results.sql) - the old two-step
// Accept -> Complete (no result saved anywhere) is now:
//   Waiting for sample --[Sample collected]--> Sample collected
//     --[Enter results / Submit]--> Waiting for pathologist
//     --[Verify & release, by the Pathologist]--> Released (off this queue)
//   ... or Returned for correction (back to the medical technologist), or
//   Referred out (sent to another lab; the outside result is uploaded).
//   Imaging & ECG readings are released straight from Submit (the signed
//   reading is attached; no pathologist step).
//
// SECTION-BASED (2026-09-23, Phase 3): a medical technologist assigned to
// a section sees ONLY that section's tests; an unassigned ("All Sections")
// one sees every section plus tests with no section. A Pathologist sees
// every section (they verify for the whole lab). queue-actions.php and
// result-actions.php enforce the same rule server-side.
//
// Grouped by lab request (LR-####) - one card per doctor order. Tests
// ordered before LR numbers existed are grouped per consultation /
// confinement under "No LR number yet".

require_once '../includes/auth_guard.php';
require_role('laboratory');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/lab_sections.php';
require_once '../includes/lab_results.php';
require_once '../includes/lab_catalog.php';
require_once '../includes/lab_request_slip.php';

$current_page = 'queue';
$staff_id = (int) $_SESSION['user_id'];

$position = lab_user_position($conn, $staff_id);
$isPathologist = $position === 'pathologist';
$techSection = $isPathologist ? null : get_lab_user_section($conn, $staff_id);
$techSectionId = $techSection['section_id'] ?? null;
$seesAll = $techSectionId === null;

// Section chips - only for someone who sees every section.
$sections = get_lab_sections($conn);
$filterSection = $seesAll && isset($_GET['section']) ? (int) $_GET['section'] : 0;
if ($filterSection && !isset($sections[$filterSection])) {
    $filterSection = 0;
}

$sql =
    "SELECT lo.lab_order_id, lo.lab_request_id, lo.consultation_id, lo.confinement_id,
            lo.test_name, lo.notes, lo.status, lo.created_at, lo.accepted_at, lo.return_reason,
            lo.referred_to, lo.section_id, ls.name AS section_name, lo.collected_at,
            t.result_template, t.performed_where, t.referred_to AS catalog_referred_to, lo.referred_at, lo.entered_at,
            t.is_confidential, t.run_days, t.requires_fasting,
            EXISTS(SELECT 1 FROM lab_results r WHERE r.lab_order_id = lo.lab_order_id) AS has_results,
            lr.request_no, lr.created_at AS request_created_at, lr.priority, lr.fasting, lr.sample_id,
            c.created_at AS consultation_date,
            acc.first_name AS accepted_by_first, acc.last_name AS accepted_by_last,
            en.first_name AS entered_first, en.last_name AS entered_last,
            pat.first_name AS patient_first, pat.last_name AS patient_last, pat.birthdate, pat.sex, pat.guardian_id,
            doc.first_name AS doctor_first, doc.last_name AS doctor_last
     FROM lab_orders lo
     LEFT JOIN lab_requests lr ON lr.lab_request_id = lo.lab_request_id
     LEFT JOIN lab_sections ls ON ls.section_id = lo.section_id
     LEFT JOIN lab_tests t ON t.lab_test_id = lo.lab_test_id
     LEFT JOIN consultations c ON c.consultation_id = lo.consultation_id
     JOIN users pat ON pat.user_id = lo.patient_id
     JOIN users doc ON doc.user_id = lo.doctor_id
     LEFT JOIN users acc ON acc.user_id = lo.accepted_by
     LEFT JOIN users en ON en.user_id = lo.entered_by
     WHERE lo.status IN ('pending', 'accepted', 'for_verification', 'referred')";
$types = '';
$params = [];
if ($techSectionId !== null) {
    $sql .= " AND lo.section_id = ?";
    $types .= 'i';
    $params[] = $techSectionId;
} elseif ($filterSection) {
    $sql .= " AND lo.section_id = ?";
    $types .= 'i';
    $params[] = $filterSection;
}
$sql .= " ORDER BY lo.created_at ASC, lo.lab_order_id ASC";

$stmt = $conn->prepare($sql);
if ($params) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$labOrderGroups = [];
foreach ($rows as $row) {
    if ($row['lab_request_id'] !== null) {
        $key = 'request-' . $row['lab_request_id'];
        $groupDate = $row['request_created_at'];
    } elseif ($row['consultation_id'] !== null) {
        $key = 'consultation-' . $row['consultation_id'];
        $groupDate = $row['consultation_date'] ?? $row['created_at'];
    } else {
        $key = 'confinement-' . $row['confinement_id'];
        $groupDate = $row['created_at'];
    }

    if (!isset($labOrderGroups[$key])) {
        $labOrderGroups[$key] = [
            'lab_request_id' => $row['lab_request_id'] !== null ? (int) $row['lab_request_id'] : null,
            'request_no' => $row['request_no'],
            'urgent' => ($row['priority'] ?? 'routine') === 'urgent',
            'fasting' => $row['fasting'] ?? null, // OMCDH LF-001
            'sample_id' => $row['sample_id'] ?? null,
            'sort_at' => $groupDate,
            'type' => $row['confinement_id'] !== null ? 'Inpatient stay' : 'Outpatient visit',
            'patient_name' => trim($row['patient_first'] . ' ' . $row['patient_last']),
            'patient_meta' => lab_age_sex_label($row['birthdate'], $row['sex']),
            'minor' => $row['guardian_id'] !== null,
            'doctor_name' => 'Dr. ' . trim($row['doctor_first'] . ' ' . $row['doctor_last']),
            'date' => $groupDate,
            'lines' => [],
            'hidden_elsewhere' => 0,
        ];
    }
    [$statusLabel, $statusClass] = lab_queue_status($row);
    $labOrderGroups[$key]['lines'][] = $row + [
        'status_label' => $statusLabel,
        'status_class' => $statusClass,
        'template_letter' => LAB_TEMPLATES[$row['result_template'] ?? '']['0'] ?? null,
        'accepted_by_name' => $row['accepted_by_first'] ? trim($row['accepted_by_first'] . ' ' . $row['accepted_by_last']) : null,
        'entered_name' => $row['entered_first'] ? trim($row['entered_first'] . ' ' . $row['entered_last']) : null,
        // 2026-12-10: a test done outside OMCDH skips sample / results and
        // goes straight to Refer out -> Upload outside result.
        'refer_first' => $row['status'] === 'pending' && lab_order_is_referred($row),
        'refer_place' => lab_order_referred_place($row),
        'schedule' => lab_queue_schedule($row['run_days'] ?? null),
        'fasting_warning' => lab_queue_fasting_warning($row),
    ];
}

// For a section-assigned tech: how many OPEN tests on each of their
// requests sit in other sections (count only, no names).
$requestIds = array_values(array_filter(array_column($labOrderGroups, 'lab_request_id')));
if ($techSectionId !== null && !empty($requestIds)) {
    $placeholders = implode(',', array_fill(0, count($requestIds), '?'));
    $stmt = $conn->prepare(
        "SELECT lab_request_id, COUNT(*) AS cnt
         FROM lab_orders
         WHERE lab_request_id IN ({$placeholders})
           AND status IN ('pending', 'accepted', 'for_verification', 'referred')
           AND (section_id IS NULL OR section_id <> ?)
         GROUP BY lab_request_id"
    );
    $bindTypes = str_repeat('i', count($requestIds)) . 'i';
    $bindParams = array_merge($requestIds, [$techSectionId]);
    $stmt->bind_param($bindTypes, ...$bindParams);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) {
        $labOrderGroups['request-' . $r['lab_request_id']]['hidden_elsewhere'] = (int) $r['cnt'];
    }
    $stmt->close();
}

// STAT (urgent) requests first; otherwise first come, first served.
// LF-001 request tracking (received / collected / encoded) per request.
$queueTracking = lab_request_tracking($conn, array_column($labOrderGroups, 'lab_request_id'));

usort($labOrderGroups, fn($a, $b) => [empty($a['urgent']), strtotime($a['sort_at'])] <=> [empty($b['urgent']), strtotime($b['sort_at'])]);
$labOrderGroups = array_values($labOrderGroups);

if ($isPathologist) {
    $scopeText = 'Pathologist · showing tests from every section.';
} elseif ($techSection !== null) {
    $scopeText = 'Showing ' . $techSection['name'] . ' tests only.';
} else {
    $scopeText = 'Showing tests from every section.';
}

$flash = $_SESSION['lab_flash'] ?? null;
unset($_SESSION['lab_flash']);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Lab Queue - GabayMed</title>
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
                    <h1>Lab Queue</h1>
                    <p>STAT first, then oldest first. Collect the sample, enter the results, and the pathologist verifies them before they're released to the doctor and the patient.</p>
                    <p style="font-size:13px; color:var(--text-secondary, var(--gm-n-700)); margin-top:4px;"><?php echo htmlspecialchars($scopeText); ?></p>
                </div>
            </div>

            <?php if ($flash): ?>
                <div class="lab-flash <?php echo $flash['type'] === 'success' ? 'ok' : 'err'; ?>"><?php echo htmlspecialchars($flash['message']); ?></div>
            <?php endif; ?>

            <?php if ($seesAll): ?>
                <nav class="lab-filters" aria-label="Filter by section">
                    <a href="queue.php" class="<?php echo $filterSection ? '' : 'on'; ?>">All sections</a>
                    <?php foreach ($sections as $s): ?>
                        <a href="queue.php?section=<?php echo (int) $s['section_id']; ?>" class="<?php echo $filterSection === (int) $s['section_id'] ? 'on' : ''; ?>"><?php echo htmlspecialchars($s['name']); ?></a>
                    <?php endforeach; ?>
                </nav>
            <?php endif; ?>

            <?php if (empty($labOrderGroups)): ?>
                <div class="lab-card">
                    <div class="lab-empty">Nothing waiting right now.</div>
                </div>
            <?php else: ?>
                <?php foreach ($labOrderGroups as $group): ?>
                    <div class="lab-card">
                        <div class="lab-req-head">
                            <div>
                                <?php if ($group['request_no'] !== null): ?>
                                    <span class="lab-req-no"><span class="num"><?php echo htmlspecialchars($group['request_no']); ?></span></span>
                                <?php else: ?>
                                    <span class="lab-req-no" style="background:var(--gm-n-75);color:var(--gm-n-600);font-weight:400;" title="Ordered before lab request numbers were introduced">No LR number yet</span>
                                <?php endif; ?>
                                <?php if (!empty($group['urgent'])): ?>
                                    <span class="lab-pill lab-pill-stat" title="Urgent - do these first">STAT</span>
                                <?php endif; ?>
                                <?php if (lab_fasting_label($group['fasting'])): ?>
                                    <span class="lab-pill" title="<?php echo htmlspecialchars(LAB_FASTING_NOTE); ?>"><?php echo lab_fasting_label($group['fasting']); ?></span>
                                <?php endif; ?>
                                <strong><?php echo htmlspecialchars($group['patient_name']); ?></strong>
                                <span class="lab-muted" style="font-size:13px;"> &middot; <?php echo htmlspecialchars($group['patient_meta']); ?><?php if ($group['minor']): ?> <span class="lab-pill lab-pill-minor">Minor</span><?php endif; ?>
                                &middot; <?php echo htmlspecialchars($group['doctor_name']); ?> &middot; <?php echo htmlspecialchars($group['type']); ?></span>
                            </div>
                            <span class="lab-muted" style="font-size:12.5px;font-weight:500"><?php echo date('M j, Y g:i A', strtotime($group['date'])); ?>
                                <?php if ($group['lab_request_id'] !== null): ?> &middot; <a href="print-lab-request.php?lab_request_id=<?php echo (int) $group['lab_request_id']; ?>" target="_blank" rel="noopener">Print request slip</a><?php endif; ?></span>
                        </div>
                        <?php // LF-001: Sample ID + request tracking (includes/lab_request_slip.php).
                        $trk = $group['lab_request_id'] !== null ? ($queueTracking[$group['lab_request_id']] ?? null) : null;
                        if ($trk && ($group['sample_id'] || $trk['received_at'])): ?>
                            <p class="lab-tracking">
                                <?php if ($group['sample_id']): ?><span>Sample ID <b><?php echo htmlspecialchars($group['sample_id']); ?></b></span><?php endif; ?>
                                <?php if ($trk['received_at']): ?><span>Received <?php echo htmlspecialchars(lab_slip_datetime($trk['received_at'])); ?><?php echo $trk['received_by'] ? ' by ' . htmlspecialchars($trk['received_by']) : ''; ?></span><?php endif; ?>
                                <?php if ($trk['collected_at']): ?><span>Collected <?php echo htmlspecialchars(lab_slip_datetime($trk['collected_at'])); ?><?php echo $trk['collected_by'] ? ' by ' . htmlspecialchars($trk['collected_by']) : ''; ?></span><?php endif; ?>
                                <?php if ($trk['encoded_at']): ?><span>Encoded <?php echo htmlspecialchars(lab_slip_datetime($trk['encoded_at'])); ?><?php echo $trk['encoded_by'] ? ' by ' . htmlspecialchars($trk['encoded_by']) : ''; ?></span><?php endif; ?>
                            </p>
                        <?php endif; ?>
                        <div class="lab-table-scroll">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Test</th>
                                        <th>Section</th>
                                        <th>Doctor's note</th>
                                        <th>Status</th>
                                        <th style="text-align:right;"></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($group['lines'] as $line): $oid = (int) $line['lab_order_id']; ?>
                                        <tr data-lab-order-row="<?php echo $oid; ?>">
                                            <td>
                                                <?php echo htmlspecialchars($line['test_name']); ?>
                                                <?php if ($line['template_letter']): ?><span class="lab-tpl" style="width:18px;height:18px;font-size:12px;margin-left:4px;font-weight:500" title="Form template"><?php echo $line['template_letter']; ?></span><?php endif; ?>
                                                <?php if ($line['schedule']): ?><span class="lab-sched"><?php echo htmlspecialchars($line['schedule']); ?></span><?php endif; ?>
                                                <?php if ($line['fasting_warning']): ?><span class="lab-fast-warn" role="note">⚠ <?php echo htmlspecialchars($line['fasting_warning']); ?></span><?php endif; ?>
                                                <?php if ((int) $line['is_confidential'] === 1): ?><span class="lab-test-sub">🔒 Confidential</span><?php endif; ?>
                                                <?php if ($line['refer_first']): ?><span class="lab-test-sub"><span class="lab-ref-tag">Referred out</span> done at <?php echo htmlspecialchars($line['refer_place']); ?></span><?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($line['section_name'] !== null): ?>
                                                    <?php echo htmlspecialchars($line['section_name']); ?>
                                                <?php else: ?>
                                                    <span style="font-size:12.5px; color:var(--gm-amber-700);font-weight:500" title="Not matched to a lab section">Unassigned</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><?php echo htmlspecialchars($line['notes'] ?? '—'); ?></td>
                                            <td>
                                                <span class="lab-pill <?php echo $line['status_class']; ?>"><?php echo htmlspecialchars($line['status_label']); ?></span>
                                                <?php if ($line['status'] === 'accepted' && !empty($line['return_reason'])): ?>
                                                    <span class="lab-test-sub" style="color:var(--gm-red-700);">“<?php echo htmlspecialchars($line['return_reason']); ?>”</span>
                                                <?php elseif ($line['status'] === 'accepted' && $line['accepted_by_name']): ?>
                                                    <span class="lab-test-sub">by <?php echo htmlspecialchars($line['accepted_by_name']); ?>, <?php echo date('g:i A', strtotime($line['accepted_at'])); ?></span>
                                                <?php elseif ($line['status'] === 'for_verification' && $line['entered_name']): ?>
                                                    <span class="lab-test-sub">entered by <?php echo htmlspecialchars($line['entered_name']); ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <div class="lab-actions">
                                                    <?php if ($line['status'] === 'pending'): ?>
                                                        <?php if ($line['refer_first']): ?>
                                                            <form method="POST" action="result-actions.php" style="margin:0;">
                                                                <?php echo csrf_field(); ?>
                                                                <input type="hidden" name="action" value="refer_out">
                                                                <input type="hidden" name="lab_order_id" value="<?php echo $oid; ?>">
                                                                <input type="hidden" name="referred_to" value="<?php echo htmlspecialchars($line['refer_place']); ?>">
                                                                <button type="submit" class="lab-btn sm primary" title="Mark as referred to <?php echo htmlspecialchars($line['refer_place']); ?>, then print the referral slip">Refer out</button>
                                                            </form>
                                                            <a class="lab-btn sm" href="result.php?id=<?php echo $oid; ?>#refer">Other place…</a>
                                                        <?php else: ?>
                                                            <button type="button" class="lab-btn sm primary lab-accept-btn" data-lab-order-id="<?php echo $oid; ?>">Sample collected</button>
                                                            <a class="lab-btn sm" href="result.php?id=<?php echo $oid; ?>#refer">Refer out</a>
                                                        <?php endif; ?>
                                                    <?php elseif ($line['status'] === 'accepted'): ?>
                                                        <a class="lab-btn sm <?php echo !empty($line['return_reason']) ? 'warn' : 'primary'; ?>" href="result-entry.php?id=<?php echo $oid; ?>"><?php echo !empty($line['return_reason']) ? 'Fix result' : ($line['has_results'] ? 'Continue results' : 'Enter results'); ?></a>
                                                        <a class="lab-btn sm" href="result.php?id=<?php echo $oid; ?>#refer">Refer out</a>
                                                    <?php elseif ($line['status'] === 'for_verification'): ?>
                                                        <a class="lab-btn sm <?php echo $isPathologist ? 'primary' : ''; ?>" href="result.php?id=<?php echo $oid; ?>"><?php echo $isPathologist ? 'Verify' : 'View'; ?></a>
                                                    <?php elseif ($line['status'] === 'referred'): ?>
                                                        <a class="lab-btn sm primary" href="result.php?id=<?php echo $oid; ?>#outside">Upload outside result</a>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php if ($group['hidden_elsewhere'] > 0): ?>
                            <p class="lab-muted" style="font-size:12.5px; margin:10px 0 0;font-weight:500">
                                <?php echo (int) $group['hidden_elsewhere']; ?> more open test<?php echo $group['hidden_elsewhere'] === 1 ? '' : 's'; ?> on this request <?php echo $group['hidden_elsewhere'] === 1 ? 'is' : 'are'; ?> handled by another section.
                            </p>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <p class="lab-legend">Statuses: Waiting for sample → Sample collected → (results entered) Waiting for pathologist → Released · or Returned for correction · or Referred out (the outside lab's result is uploaded when it comes back). Tests not on OMCDH's request form (LF-001) are <b>done outside OMCDH</b>: Waiting to be referred out → Refer out (print the referral slip) → Upload outside result. <b>STAT</b> = urgent, always at the top.</p>
        </main>
    </div>

    <script>
        const csrfToken = <?php echo json_encode(csrf_token()); ?>;

        document.querySelectorAll('.lab-accept-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                btn.disabled = true;
                const originalText = btn.textContent;
                btn.textContent = 'Saving…';
                fetch('queue-actions.php', {
                        method: 'POST',
                        body: new URLSearchParams({
                            action: 'accept_lab_order',
                            lab_order_id: btn.dataset.labOrderId,
                            csrf_token: csrfToken
                        }),
                    })
                    .then(res => res.json())
                    .then(data => {
                        if (!data.success) {
                            btn.disabled = false;
                            btn.textContent = originalText;
                            alert(data.error || 'Something went wrong. Please try again.');
                            return;
                        }
                        window.location.reload();
                    })
                    .catch(() => {
                        btn.disabled = false;
                        btn.textContent = originalText;
                        alert('Could not reach the server. Please check your connection and try again.');
                    });
            });
        });
    </script>
</body>

</html>
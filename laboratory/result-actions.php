<?php
// laboratory/result-actions.php
// Everything that saves, verifies or releases a lab result (2026-10-14,
// 056_lab_results.sql). Form posts redirect back with a flash message;
// action=preview answers JSON for the live flags on result-entry.php.
//
//   preview         flags / computed values / possible findings for the
//                   values typed so far (nothing saved)
//   save_results    mode=draft  -> values saved, test stays "in progress"
//                   mode=submit -> required rows checked, then
//                     needs verification: Waiting for pathologist
//                     Imaging & ECG:      released straight away
//                   a critical value alerts the ordering doctor at once
//   verify          Pathologist only, not their own entry -> Released
//   return          Pathologist only, reason required -> back to the
//                   medical technologist ("Returned for correction")
//   refer_out       the test goes to another lab (Referred out)
//   upload_outside  the outside lab's signed result (file) -> Released
//
// Every action re-reads the order's CURRENT status and section before
// writing, and the UPDATEs only match the expected status, so a stale page
// or a double click can't release twice.

require_once '../includes/auth_guard.php';
require_role('laboratory');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/audit_log.php';
require_once '../includes/lab_review.php';
require_once '../includes/lab_results.php';
require_once '../includes/lab_request_slip.php';

$staffId = (int) $_SESSION['user_id'];
$action = $_POST['action'] ?? '';
$orderId = (int) ($_POST['lab_order_id'] ?? 0);
$isJson = $action === 'preview';

function back(string $type, string $message, string $to): void
{
    $_SESSION['lab_flash'] = ['type' => $type, 'message' => $message];
    header('Location: ' . $to);
    exit;
}

function json_out(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $isJson ? json_out(['success' => false, 'error' => 'Invalid request method.'], 405) : back('error', 'Invalid request.', 'queue.php');
}
$token = $_POST['csrf_token'] ?? '';
if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
    $isJson ? json_out(['success' => false, 'error' => 'Your session expired. Please refresh the page.'], 403)
        : back('error', 'Your session expired. Please try again.', $orderId ? 'result.php?id=' . $orderId : 'queue.php');
}

$order = $orderId > 0 ? lab_load_order($conn, $orderId) : null;
if (!$order) {
    $isJson ? json_out(['success' => false, 'error' => 'Not found.'], 404) : back('error', 'That lab test no longer exists.', 'queue.php');
}
$sectionId = $order['section_id'] !== null ? (int) $order['section_id'] : null;
if (!lab_user_can_handle($conn, $staffId, $sectionId)) {
    $isJson ? json_out(['success' => false, 'error' => 'Another section.'], 403) : back('error', 'This test belongs to another lab section.', 'queue.php');
}

$position = lab_user_position($conn, $staffId);
$test = $order['lab_test_id'] ? lab_test_definition($conn, (int) $order['lab_test_id']) : null;
$entryUrl = 'result-entry.php?id=' . $orderId;
$viewUrl = 'result.php?id=' . $orderId;
$label = $order['test_name'] . ($order['request_no'] ? ' (' . $order['request_no'] . ')' : '');

/** Posted values limited to this test's parameters. */
function posted_values(?array $test): array
{
    $raw = is_array($_POST['values'] ?? null) ? $_POST['values'] : [];
    $out = [];
    foreach ($test['parameters'] ?? [] as $p) {
        $pid = (int) $p['parameter_id'];
        $out[$pid] = trim((string) ($raw[$pid] ?? ''));
    }
    return $out;
}

switch ($action) {

    case 'preview': {
            if (!$test) {
                json_out(['success' => false]);
            }
            $ranges = lab_ranges_for_test($conn, $test, $order['sex'], $order['birthdate']);
            $rows = lab_build_result_rows($test, posted_values($test), $ranges);
            $out = [];
            foreach ($rows as $r) {
                $out[$r['parameter_id']] = ['flag' => $r['flag'], 'badge' => lab_flag_badge($r['flag']), 'value' => $r['value']];
            }
            json_out([
                'success' => true,
                'rows' => $out,
                'findings_html' => lab_findings_html(lab_findings($order['test_code'], $rows, $order['test_name'])),
                'critical' => (bool) array_filter($rows, fn($r) => in_array($r['flag'], ['HH', 'LL'], true)),
            ]);
        }

    case 'save_results': {
            if ($order['status'] !== 'accepted') {
                back('error', 'This result can no longer be edited (it was submitted or released). Please refresh.', $viewUrl);
            }
            $submit = ($_POST['mode'] ?? 'draft') === 'submit';
            $values = posted_values($test);
            $specimen = mb_substr(trim((string) ($_POST['specimen'] ?? '')), 0, 60);
            $remarks = mb_substr(trim((string) ($_POST['remarks'] ?? '')), 0, 2000);
            $collectedRaw = trim((string) ($_POST['collected_at'] ?? ''));
            // 2026-12-08 OMCDH sheets: method line and the CBC's "Time analyzed" (only when the form sends them).
            $hasMethod = array_key_exists('result_method', $_POST);
            $method = mb_substr(trim((string) ($_POST['result_method'] ?? '')), 0, 80);
            $analyzedRaw = trim((string) ($_POST['analyzed_at'] ?? ''));
            $keepOld = function () use ($orderId, $values, $specimen, $remarks, $collectedRaw, $method, $hasMethod, $analyzedRaw) {
                $_SESSION['lab_form_old'][$orderId] = ['values' => $values, 'specimen' => $specimen, 'remarks' => $remarks, 'collected_at' => $collectedRaw]
                    + ($hasMethod ? ['result_method' => $method] : []) + ($analyzedRaw !== '' ? ['analyzed_at' => $analyzedRaw] : []);
            };

            $errors = $test ? lab_validate_values($test, $values, $submit) : [];
            $collectedAt = null;
            if ($collectedRaw !== '') {
                $ts = strtotime($collectedRaw);
                if (!$ts) {
                    $errors[] = 'Please enter a valid collection date and time.';
                } elseif ($ts > time() + 300) {
                    $errors[] = 'The collection time cannot be in the future.';
                } else {
                    $collectedAt = date('Y-m-d H:i:s', $ts);
                }
            }
            $analyzedAt = null;
            if ($analyzedRaw !== '') {
                $ts = strtotime($analyzedRaw);
                if (!$ts) {
                    $errors[] = 'Please enter a valid time analyzed.';
                } elseif ($ts > time() + 300) {
                    $errors[] = 'The time analyzed cannot be in the future.';
                } else {
                    $analyzedAt = date('Y-m-d H:i:s', $ts);
                }
            }
            [$filePath, $fileName, $fileError] = lab_store_attachment($_FILES['attachment'] ?? ['error' => UPLOAD_ERR_NO_FILE]);
            if ($fileError) {
                $errors[] = $fileError;
            }
            $needsFile = !$test || !$test['parameters'] || (int) $test['requires_attachment'] === 1;
            if ($submit && $needsFile && !$filePath && empty($order['attachment_path'])) {
                $errors[] = 'Please attach the signed reading / result file before submitting.';
            }
            if ($errors) {
                $keepOld();
                back('error', implode("\n", $errors), $entryUrl);
            }

            $rows = [];
            if ($test) {
                $ranges = lab_ranges_for_test($conn, $test, $order['sex'], $order['birthdate']);
                $rows = lab_build_result_rows($test, $values, $ranges);
            }
            $needsVerification = !$test || (int) $test['needs_verification'] === 1;

            $conn->begin_transaction();
            try {
                lab_save_result_rows($conn, $orderId, $rows);
                $stmt = $conn->prepare(
                    "UPDATE lab_orders
                     SET specimen = ?, collected_at = COALESCE(?, collected_at), result_remarks = ?,
                         attachment_path = COALESCE(?, attachment_path), attachment_name = COALESCE(?, attachment_name),
                         entered_by = ?, entered_at = NOW()
                     WHERE lab_order_id = ? AND status = 'accepted'"
                );
                $specimenValue = $specimen === '' ? null : $specimen;
                $remarksValue = $remarks === '' ? null : $remarks;
                $stmt->bind_param('sssssii', $specimenValue, $collectedAt, $remarksValue, $filePath, $fileName, $staffId, $orderId);
                $stmt->execute();
                $stmt->close();
                if ($hasMethod || $analyzedAt !== null) {
                    $methodValue = $method === '' ? null : $method;
                    $setMethod = $hasMethod ? 1 : 0;
                    $stmt = $conn->prepare("UPDATE lab_orders SET result_method = IF(? = 1, ?, result_method), analyzed_at = COALESCE(?, analyzed_at) WHERE lab_order_id = ? AND status = 'accepted'");
                    $stmt->bind_param('issi', $setMethod, $methodValue, $analyzedAt, $orderId);
                    $stmt->execute();
                    $stmt->close();
                }

                $released = false;
                if ($submit && $needsVerification) {
                    $stmt = $conn->prepare("UPDATE lab_orders SET status = 'for_verification', return_reason = NULL WHERE lab_order_id = ? AND status = 'accepted'");
                    $stmt->bind_param('i', $orderId);
                    $stmt->execute();
                    $stmt->close();
                } elseif ($submit) {
                    $order = lab_load_order($conn, $orderId);
                    $released = lab_release_order($conn, $order, $staffId, 'accepted');
                }
                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                $keepOld();
                back('error', 'The result could not be saved. Please try again.', $entryUrl);
            }

            if (!$submit) {
                back('success', "Draft saved for {$label}.", $entryUrl);
            }
            $order = lab_load_order($conn, $orderId);
            $alerted = lab_alert_critical($conn, $order, lab_order_results($conn, $orderId));
            write_audit_log(
                $conn,
                $staffId,
                'laboratory',
                $needsVerification ? 'lab_result_submitted' : 'lab_result_released',
                'laboratory',
                ($needsVerification ? 'Entered and submitted the result of ' : 'Entered and released the result of ') . $label . '.',
                (int) $order['patient_id']
            );
            $msg = $needsVerification ? "{$label} sent to the pathologist for verification." : "{$label} released to the doctor and the patient.";
            if ($alerted) {
                $msg .= ' The ordering doctor was alerted about the critical value.';
            }
            back('success', $msg, 'queue.php');
        }

    case 'verify':
    case 'return': {
            if ($position !== 'pathologist') {
                back('error', 'Only a Pathologist can verify or return results.', $viewUrl);
            }
            if ($order['status'] !== 'for_verification') {
                back('error', 'This result is not waiting for verification any more. Please refresh.', $viewUrl);
            }
            if ((int) $order['entered_by'] === $staffId) {
                back('error', "You entered this result yourself, so another pathologist has to verify it.", $viewUrl);
            }
            if ($action === 'return') {
                $reason = mb_substr(trim((string) ($_POST['reason'] ?? '')), 0, 255);
                if ($reason === '') {
                    back('error', 'Please write the reason for returning the result.', $viewUrl);
                }
                $stmt = $conn->prepare("UPDATE lab_orders SET status = 'accepted', returned_by = ?, returned_at = NOW(), return_reason = ? WHERE lab_order_id = ? AND status = 'for_verification'");
                $stmt->bind_param('isi', $staffId, $reason, $orderId);
                $stmt->execute();
                $stmt->close();
                if ($order['entered_by']) {
                    create_notification($conn, (int) $order['entered_by'], "Result returned for correction: {$label} — {$reason}", 'result-entry.php?id=' . $orderId, 'warning');
                }
                write_audit_log($conn, $staffId, 'laboratory', 'lab_result_returned', 'laboratory', "Returned the result of {$label}: {$reason}", (int) $order['patient_id']);
                back('success', "{$label} returned to " . ($order['entered_name'] ?: 'the medical technologist') . ' for correction.', 'verify.php');
            }
            if (!lab_release_order($conn, $order, $staffId, 'for_verification')) {
                back('error', 'This result could not be released — it may have changed. Please refresh.', $viewUrl);
            }
            write_audit_log($conn, $staffId, 'laboratory', 'lab_result_verified', 'laboratory', "Verified and released the result of {$label}.", (int) $order['patient_id']);
            back('success', "{$label} verified and released to the doctor and the patient.", 'verify.php');
        }

    case 'refer_out': {
            if (!in_array($order['status'], ['pending', 'accepted'], true)) {
                back('error', 'This test can no longer be referred out.', $viewUrl);
            }
            $to = mb_substr(trim((string) ($_POST['referred_to'] ?? '')), 0, 120);
            if ($to === '') {
                back('error', 'Please write where the test is being sent.', $viewUrl . '#refer');
            }
            $stmt = $conn->prepare("UPDATE lab_orders SET status = 'referred', referred_to = ?, referred_by = ?, referred_at = NOW() WHERE lab_order_id = ? AND status IN ('pending','accepted')");
            $stmt->bind_param('sii', $to, $staffId, $orderId);
            $stmt->execute();
            $stmt->close();
            // LF-001: referring a test out also counts as receiving the request.
            lab_mark_request_received($conn, $order['lab_request_id'] !== null ? (int) $order['lab_request_id'] : null, $staffId);
            write_audit_log($conn, $staffId, 'laboratory', 'lab_referred_out', 'laboratory', "Referred {$label} to {$to}.", (int) $order['patient_id']);
            back('success', "{$label} marked as referred to {$to}. Print the referral slip from the test's page.", $viewUrl);
        }

    case 'upload_outside': {
            if ($order['status'] !== 'referred') {
                back('error', 'This test is not waiting for an outside result.', $viewUrl);
            }
            [$filePath, $fileName, $fileError] = lab_store_attachment($_FILES['attachment'] ?? ['error' => UPLOAD_ERR_NO_FILE]);
            if ($fileError || !$filePath) {
                back('error', $fileError ?: "Please attach the outside laboratory's signed result.", $viewUrl . '#outside');
            }
            $remarks = mb_substr(trim((string) ($_POST['remarks'] ?? '')), 0, 2000);
            $remarksValue = $remarks === '' ? null : $remarks;
            $conn->begin_transaction();
            try {
                $stmt = $conn->prepare("UPDATE lab_orders SET attachment_path = ?, attachment_name = ?, result_remarks = ?, entered_by = ?, entered_at = NOW() WHERE lab_order_id = ? AND status = 'referred'");
                $stmt->bind_param('sssii', $filePath, $fileName, $remarksValue, $staffId, $orderId);
                $stmt->execute();
                $stmt->close();
                $order = lab_load_order($conn, $orderId);
                $ok = lab_release_order($conn, $order, $staffId, 'referred');
                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                back('error', 'The result could not be saved. Please try again.', $viewUrl);
            }
            if (!$ok) {
                back('error', 'This result could not be released — it may have changed. Please refresh.', $viewUrl);
            }
            write_audit_log($conn, $staffId, 'laboratory', 'lab_outside_result', 'laboratory', "Uploaded the outside result of {$label} ({$order['referred_to']}).", (int) $order['patient_id']);
            back('success', "Outside result for {$label} uploaded and released.", 'queue.php');
        }

    default:
        $isJson ? json_out(['success' => false, 'error' => 'Unknown action.'], 400) : back('error', 'Unknown action.', 'queue.php');
}

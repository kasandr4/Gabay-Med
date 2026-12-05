<?php
// includes/lab_review.php
//
// "Results to review" - closing the loop on lab results (2026-10-05, panel
// revision + Joint Commission / AHRQ guidance that every result be received,
// acknowledged and acted on). A lab request appears on its ordering
// doctor's Home once EVERY test in it is completed, and stays until the
// doctor marks it reviewed (lab_requests.results_reviewed_by / _at,
// 050_lab_with_every_outcome.sql). Waiting more than LAB_REVIEW_OVERDUE_DAYS
// after the last result = highlighted.

//
// RESULT FORMS (2026-10-14, 056_lab_results.sql): "Mark reviewed" became
// "Review": the doctor opens doctor/lab-results.php, sees the values and
// the automated possible findings, and confirms an interpretation - that
// confirmation is what sets results_reviewed_* (and what the patient sees).

const LAB_REVIEW_OVERDUE_DAYS = 3;

/** Completed, not-yet-reviewed lab requests of one doctor, oldest first. */
function lab_results_to_review(mysqli $conn, int $doctorId): array
{
    $stmt = $conn->prepare(
        "SELECT lr.lab_request_id, lr.request_no, lr.priority, lr.consultation_id, lr.confinement_id, lr.created_at,
                u.first_name, u.last_name,
                GROUP_CONCAT(lo.test_name ORDER BY lo.lab_order_id SEPARATOR ', ') AS tests,
                MAX(lo.completed_at) AS results_at
         FROM lab_requests lr
         JOIN lab_orders lo ON lo.lab_request_id = lr.lab_request_id
         JOIN users u ON u.user_id = lr.patient_id
         WHERE lr.doctor_id = ? AND lr.results_reviewed_at IS NULL
         GROUP BY lr.lab_request_id
         HAVING SUM(lo.status <> 'completed') = 0
         ORDER BY results_at ASC"
    );
    $stmt->bind_param('i', $doctorId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    foreach ($rows as &$r) {
        $r['days_waiting'] = $r['results_at'] ? (int) floor((time() - strtotime($r['results_at'])) / 86400) : 0;
        $r['overdue'] = $r['days_waiting'] >= LAB_REVIEW_OVERDUE_DAYS;
        $r['patient_name'] = trim($r['first_name'] . ' ' . $r['last_name']);
    }
    unset($r);
    return $rows;
}

/**
 * After a test is completed: if it was the LAST open test of its request,
 * tell the ordering doctor all results are in (once).
 */
function lab_notify_if_request_complete(mysqli $conn, int $labOrderId): void
{
    $stmt = $conn->prepare(
        "SELECT lr.lab_request_id, lr.request_no, lr.doctor_id, lr.confinement_id, u.first_name, u.last_name,
                SUM(lo.status <> 'completed') AS open_tests
         FROM lab_orders me
         JOIN lab_requests lr ON lr.lab_request_id = me.lab_request_id
         JOIN lab_orders lo ON lo.lab_request_id = lr.lab_request_id
         JOIN users u ON u.user_id = lr.patient_id
         WHERE me.lab_order_id = ?
         GROUP BY lr.lab_request_id"
    );
    $stmt->bind_param('i', $labOrderId);
    $stmt->execute();
    $req = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$req || (int) $req['open_tests'] !== 0 || empty($req['request_no'])) {
        return;
    }
    create_notification(
        $conn,
        (int) $req['doctor_id'],
        "All results are in for {$req['request_no']} (" . trim($req['first_name'] . ' ' . $req['last_name']) . "). Please review them and confirm your interpretation.",
        'lab-results.php?lab_request_id=' . (int) $req['lab_request_id'],
        'warning'
    );
}

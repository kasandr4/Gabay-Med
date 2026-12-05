<?php
// scripts/backfill-lab-requests.php
//
// Run after migrations/035_laboratory_role_and_sections.sql. Two jobs:
//
//  1. REQUESTS - gives every lab_orders row with lab_request_id = NULL a
//     parent lab_requests row (LR-####), rebuilt from the same grouping
//     the lab queue and patient page do on the fly today:
//       - Outpatient: one request per consultation. A consultation's
//         tests are all saved in the single consultation-process.php
//         submit, so the consultation IS the order.
//       - Inpatient: one request per ORDER SUBMISSION, not per whole
//         confinement. A stay can collect tests over several days from
//         separate "Order Lab Test" submits (see the comment at the
//         bottom of doctor/confinement-lab-order-process.php), and each
//         of those is its own order. A submission is recognised as rows
//         with the same confinement + doctor whose created_at falls
//         within SUBMISSION_WINDOW_SECONDS of the first row - they're
//         inserted in one loop, so in practice they share a timestamp;
//         the window only covers a loop that straddles a second boundary.
//     Each request is backdated to its earliest test's created_at, and
//     its LR number comes from format_lab_request_number().
//
//  2. SECTIONS - routes every lab_orders row with section_id = NULL via
//     includes/lab_sections.php's keyword map. Anything with no match, or
//     matching more than one section, is left NULL and written to a
//     review CSV - never guessed. Rows that already have a section are
//     never touched, so a manual assignment is never overwritten.
//
// Idempotent: only NULL rows are processed, so it's safe to re-run - and
// it SHOULD be re-run right before Phase 4 goes live, to pick up any
// orders doctors placed in between (the order forms don't write
// lab_request_id/section_id until Phase 4).
//
// Usage (from the project root):
//   C:\xampp\php\php.exe scripts\backfill-lab-requests.php --dry-run
//   C:\xampp\php\php.exe scripts\backfill-lab-requests.php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/reference_number.php';
require_once __DIR__ . '/../includes/lab_sections.php';

const SUBMISSION_WINDOW_SECONDS = 5;

$dryRun = in_array('--dry-run', $argv, true);
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

echo $dryRun ? "DRY RUN - nothing will be written.\n\n" : '';

// ---------------------------------------------------------------------------
// 1. Requests
// ---------------------------------------------------------------------------

$rows = $conn->query(
    "SELECT lab_order_id, consultation_id, confinement_id, patient_id, doctor_id, test_name, created_at
     FROM lab_orders
     WHERE lab_request_id IS NULL
     ORDER BY lab_order_id ASC"
)->fetch_all(MYSQLI_ASSOC);

$groups = [];          // ordered list of ['source'=>..., 'rows'=>[...]]
$openConfinement = []; // "confinementId:doctorId" => index into $groups of the submission being built
$consultationGroup = []; // "consultationId:doctorId" => index into $groups
$skipped = [];

foreach ($rows as $row) {
    $patientId = (int) $row['patient_id'];
    $doctorId = (int) $row['doctor_id'];

    if ($row['consultation_id'] !== null && $row['confinement_id'] === null) {
        // Doctor is part of the key only as a safety net - a consultation
        // has one doctor, but if the data ever disagrees, splitting is
        // honest and merging would put a test under the wrong doctor.
        $key = (int) $row['consultation_id'] . ':' . $doctorId;
        if (!isset($consultationGroup[$key])) {
            $groups[] = ['source' => 'consultation', 'source_id' => (int) $row['consultation_id'], 'rows' => []];
            $consultationGroup[$key] = count($groups) - 1;
        }
        $groups[$consultationGroup[$key]]['rows'][] = $row;
        continue;
    }

    if ($row['confinement_id'] !== null && $row['consultation_id'] === null) {
        $key = (int) $row['confinement_id'] . ':' . $doctorId;
        $ts = strtotime($row['created_at']);
        $idx = $openConfinement[$key] ?? null;
        if ($idx === null || $ts - strtotime($groups[$idx]['rows'][0]['created_at']) > SUBMISSION_WINDOW_SECONDS) {
            $groups[] = ['source' => 'confinement', 'source_id' => (int) $row['confinement_id'], 'rows' => []];
            $idx = count($groups) - 1;
            $openConfinement[$key] = $idx;
        }
        $groups[$idx]['rows'][] = $row;
        continue;
    }

    // Both set or both NULL - neither shape is valid for a request, and
    // lab_requests' CHECK constraint would reject it anyway.
    $skipped[] = $row;
}

// A consultation re-run could find a request already made for it on a
// previous run (e.g. a test row inserted late). Reuse that one instead of
// creating a second LR number for the same visit.
$findExisting = $conn->prepare(
    "SELECT lab_request_id, request_no FROM lab_requests
     WHERE consultation_id = ? AND doctor_id = ? ORDER BY lab_request_id ASC LIMIT 1"
);
$insertRequest = $conn->prepare(
    "INSERT INTO lab_requests (patient_id, doctor_id, consultation_id, confinement_id, created_at)
     VALUES (?, ?, ?, ?, ?)"
);
$setNumber = $conn->prepare("UPDATE lab_requests SET request_no = ? WHERE lab_request_id = ?");
$linkRow = $conn->prepare("UPDATE lab_orders SET lab_request_id = ? WHERE lab_order_id = ? AND lab_request_id IS NULL");

$created = 0;
$linkedRows = 0;
$failed = 0;
$previewId = (int) $conn->query("SELECT COALESCE(MAX(lab_request_id), 0) FROM lab_requests")->fetch_row()[0];

foreach ($groups as $group) {
    $first = $group['rows'][0];
    $patientId = (int) $first['patient_id'];
    $doctorId = (int) $first['doctor_id'];
    $consultationId = $group['source'] === 'consultation' ? $group['source_id'] : null;
    $confinementId = $group['source'] === 'confinement' ? $group['source_id'] : null;
    $createdAt = min(array_column($group['rows'], 'created_at'));
    $orderIds = array_map('intval', array_column($group['rows'], 'lab_order_id'));
    $label = $group['source'] === 'consultation' ? "consultation #{$consultationId}" : "confinement #{$confinementId}";

    // Patient must agree across the group - a mismatch means bad data,
    // not something to paper over by picking one.
    if (count(array_unique(array_column($group['rows'], 'patient_id'))) > 1) {
        fwrite(STDERR, "SKIP {$label}: rows " . implode(',', $orderIds) . " belong to different patients.\n");
        $failed++;
        continue;
    }

    $existing = null;
    if ($consultationId !== null) {
        $findExisting->bind_param('ii', $consultationId, $doctorId);
        $findExisting->execute();
        $existing = $findExisting->get_result()->fetch_assoc();
    }

    if ($dryRun) {
        $number = $existing ? $existing['request_no'] : format_lab_request_number(++$previewId);
        echo sprintf("  %-8s <- %s, lab_order %s%s\n", $number, $label, implode(', ', $orderIds), $existing ? ' (existing request)' : '');
        $created += $existing ? 0 : 1;
        $linkedRows += count($orderIds);
        continue;
    }

    $conn->begin_transaction();
    try {
        if ($existing) {
            $requestId = (int) $existing['lab_request_id'];
            $number = $existing['request_no'];
        } else {
            $insertRequest->bind_param('iiiis', $patientId, $doctorId, $consultationId, $confinementId, $createdAt);
            $insertRequest->execute();
            $requestId = (int) $conn->insert_id;
            $number = format_lab_request_number($requestId);
            $setNumber->bind_param('si', $number, $requestId);
            $setNumber->execute();
        }

        foreach ($orderIds as $orderId) {
            $linkRow->bind_param('ii', $requestId, $orderId);
            $linkRow->execute();
            $linkedRows += $linkRow->affected_rows;
        }

        $conn->commit();
        $created += $existing ? 0 : 1;
        echo sprintf("  %-8s <- %s, lab_order %s\n", $number, $label, implode(', ', $orderIds));
    } catch (Throwable $e) {
        $conn->rollback();
        $failed++;
        fwrite(STDERR, "FAILED {$label} (lab_order " . implode(',', $orderIds) . "): {$e->getMessage()}\n");
    }
}

foreach ($skipped as $row) {
    fwrite(STDERR, "SKIP lab_order #{$row['lab_order_id']}: needs exactly one of consultation_id / confinement_id.\n");
}

echo "\nRequests: {$created} created, {$linkedRows} test row(s) linked"
    . ($failed ? ", {$failed} group(s) failed" : '')
    . (count($skipped) ? ', ' . count($skipped) . ' row(s) skipped' : '')
    . ".\n\n";

// ---------------------------------------------------------------------------
// 2. Sections
// ---------------------------------------------------------------------------

$sections = get_lab_sections($conn);
$sectionRows = $conn->query(
    "SELECT lo.lab_order_id, lo.test_name, lo.status, lr.request_no
     FROM lab_orders lo
     LEFT JOIN lab_requests lr ON lr.lab_request_id = lo.lab_request_id
     WHERE lo.section_id IS NULL
     ORDER BY lo.lab_order_id ASC"
)->fetch_all(MYSQLI_ASSOC);

$setSection = $conn->prepare("UPDATE lab_orders SET section_id = ? WHERE lab_order_id = ? AND section_id IS NULL");
$assigned = 0;
$review = [];

foreach ($sectionRows as $row) {
    $match = match_lab_section($conn, $row['test_name']);
    if ($match['section_id'] === null) {
        $review[] = [
            'lab_order_id' => $row['lab_order_id'],
            'request_no' => $row['request_no'] ?? ($dryRun ? '(pending)' : ''),
            'test_name' => $row['test_name'],
            'status' => $row['status'],
            'reason' => $match['reason'] === 'ambiguous'
                ? 'ambiguous: matches ' . implode(', ', $match['matched'])
                : 'no keyword match',
        ];
        continue;
    }

    $sectionName = $sections[$match['section_id']]['name'];
    echo sprintf("  lab_order %-5d %-45s -> %s\n", $row['lab_order_id'], $row['test_name'], $sectionName);
    if (!$dryRun) {
        $setSection->bind_param('ii', $match['section_id'], $row['lab_order_id']);
        $setSection->execute();
    }
    $assigned++;
}

echo "\nSections: {$assigned} assigned, " . count($review) . " left unassigned for review.\n";

if (!empty($review)) {
    echo "\nNeeds manual review (section_id left NULL):\n";
    foreach ($review as $r) {
        echo sprintf("  lab_order %-5s %-9s %-45s %s\n", $r['lab_order_id'], $r['request_no'], $r['test_name'], $r['reason']);
    }

    if (!$dryRun) {
        $dir = __DIR__ . '/output';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $path = $dir . '/lab-section-review-' . date('Ymd-His') . '.csv';
        $fh = fopen($path, 'w');
        fputcsv($fh, array_keys($review[0]));
        foreach ($review as $r) {
            fputcsv($fh, $r);
        }
        fclose($fh);
        echo "\nWritten to " . realpath($path) . "\n";
    }
}

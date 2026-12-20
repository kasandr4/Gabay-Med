<?php
// staff/id-verification.php
// Front desk - ID Verification (2026-10-14, 058_signup_verification.sql).
//
// People who signed up online and verified their email. Their account is
// only created when the front desk APPROVES the valid ID they uploaded:
//   list   - icon panels (Waiting / Approved / Rejected this month / Linked
//            to a walk-in record), search, then the sign-up requests, waiting
//            ones first (oldest first).
//   ?id=   - review one: the ID (front / back, zoom, rotate) beside what was
//            typed, two checks to tick, Approve or Reject with a reason.
// Saves through staff/id-verification-actions.php; the ID image itself comes
// from staff/id-file.php (uploads/valid_ids/ is blocked from the web).
// Helpers: includes/registration.php. Sign-ups whose email was never
// verified aren't listed - they can't be approved and are deleted after 24h.
//
// 2026-10-15: while reviewing one (?id=) only the review is shown - the
// panels and the list come back with "Back to list". The list has a
// Search & filter card (search, status, ID type, signed up from / to,
// hospital record), applied as you type / pick, kept in the address bar.
//
// PROFILE PHOTOS (2026-12-05, sql/profile_photos_2026-12-05.sql,
// includes/profile_photos.php):
//   * the review shows the sign-up SELFIE beside the ID (id-file.php?side=
//     selfie). Approve needs "The selfie shows the same person as the ID
//     photo" and "Name and birthdate match the form" ticked (plus the ID
//     check); "Photo does not match the ID" is a reject reason. Approving
//     copies the selfie to the account's profile photo (reg_approve).
//     Sign-ups from before photos have no selfie - the page says so and
//     that check isn't asked.
//   * second tab "Photo changes" (?tab=photos): patients' requests for a new
//     photo (patient/profile.php), current vs new, Approve / Reject with a
//     reason. Photos come from staff/patient-photo.php.
//
// PHILHEALTH (2026-12-08, sql/philhealth_verification_2026-12-08.sql,
// includes/philhealth.php): the review has two parts -
//   * Identity: the Valid ID (front / back) with the ID NUMBER the person
//     typed shown large above it, the selfie, the typed details.
//   * PhilHealth: the PIN they typed (12-345678901-2, large) above the
//     PhilHealth card (front / back) or MDR page. "Correct number" saves the
//     number from the document (logged with old / new last 4 digits) and
//     ticks that check.
//   Approve needs every check: real ID, selfie (when there is one), name and
//   birthdate, ID number, PhilHealth number (when a document was uploaded) -
//   in the browser AND in id-verification-actions.php. Clicking a picture
//   zooms it; Zoom / Rotate buttons as before, per document.
//   Third tab "PhilHealth changes" (?tab=philhealth): patients who changed
//   their number on My Profile with a new card / MDR - Verify (optionally
//   with "Correct number") or Not verified with a reason they see.
//
// CARD VIEWER (2026-12-12, display only - assets/js/id-card-viewer.js,
// assets/css/id-card-viewer.css, draft docs/id-card-flip-draft.html):
//   * the ID, the PhilHealth card (and the PhilHealth changes tab) are shown
//     as one card with front and back: click / Enter / "Flip", tilt toward
//     the mouse (always on; none on touch screens), Zoom 1-4x with drag / pinch,
//     Rotate. Front only -> the back says "No back uploaded", no Flip button.
//     An MDR is one page: zoom / rotate, no flip.
//   * right panel: Selfie taken at sign-up (+ "Compare with ID photo"
//     pop-up) -> Typed at sign-up (ID number large) -> Checks -> Reject... /
//     Approve. Photo changes: "Compare photos" (new vs current).
//   The checks and the approve / reject rules are unchanged.

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('front_desk');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/registration.php';
require_once '../includes/stat_icons.php';

reg_cleanup($conn);

$flash = $_SESSION['idv_flash'] ?? null;
unset($_SESSION['idv_flash']);

$g = fn(string $k): string => trim((string) ($_GET[$k] ?? ''));
$ymd = fn(string $v): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : '';
$q = mb_substr($g('q'), 0, 80);
$f = [
    'status' => in_array($g('status'), ['id_pending', 'approved', 'rejected'], true) ? $g('status') : '',
    'id_type' => isset(REG_ID_TYPES[$g('id_type')]) ? $g('id_type') : '',
    'from' => $ymd($g('from')),
    'to' => $ymd($g('to')),
    'record' => in_array($g('record'), ['linked', 'new'], true) ? $g('record') : '',
];
$anyFilter = $q !== '' || array_filter($f, fn($v) => $v !== '');
// Panels: a quick filter. With nothing chosen the page opens on "Waiting".
$show = in_array($g('show'), ['waiting', 'approved', 'rejected', 'linked', 'all'], true) ? $g('show') : ($anyFilter ? 'all' : 'waiting');
$monthStart = date('Y-m-01');

$panel = array_map('intval', $conn->query(
    "SELECT SUM(status = 'id_pending') AS waiting,
            SUM(status = 'approved' AND reviewed_at >= '{$monthStart}') AS approved,
            SUM(status = 'rejected' AND reviewed_at >= '{$monthStart}') AS rejected,
            SUM(status = 'approved' AND guest_user_id IS NOT NULL AND reviewed_at >= '{$monthStart}') AS linked
     FROM registration_requests"
)->fetch_assoc());

$where = ["r.status IN ('id_pending','approved','rejected')"];
$types = '';
$args = [];
$showWhere = [
    'waiting'  => "r.status = 'id_pending'",
    'approved' => "r.status = 'approved' AND r.reviewed_at >= '{$monthStart}'",
    'rejected' => "r.status = 'rejected' AND r.reviewed_at >= '{$monthStart}'",
    'linked'   => "r.status = 'approved' AND r.guest_user_id IS NOT NULL AND r.reviewed_at >= '{$monthStart}'",
];
if (isset($showWhere[$show])) {
    $where[] = $showWhere[$show];
}
if ($f['status'] !== '') {
    $where[] = 'r.status = ?';
    $types .= 's';
    $args[] = $f['status'];
}
if ($f['id_type'] !== '') {
    $where[] = 'r.id_type = ?';
    $types .= 's';
    $args[] = $f['id_type'];
}
if ($f['from'] !== '') {
    $where[] = 'DATE(r.created_at) >= ?';
    $types .= 's';
    $args[] = $f['from'];
}
if ($f['to'] !== '') {
    $where[] = 'DATE(r.created_at) <= ?';
    $types .= 's';
    $args[] = $f['to'];
}
if ($f['record'] === 'linked') {
    $where[] = 'r.guest_user_id IS NOT NULL';
}
if ($f['record'] === 'new') {
    $where[] = 'r.guest_user_id IS NULL';
}
if ($q !== '') {
    $like = '%' . $q . '%';
    $where[] = "(r.request_no LIKE ? OR CONCAT_WS(' ', r.first_name, r.middle_name, r.last_name) LIKE ? OR CONCAT(r.first_name, ' ', r.last_name) LIKE ? OR r.username LIKE ? OR r.email LIKE ? OR r.phone_number LIKE ? OR r.id_number LIKE ?)";
    $types .= str_repeat('s', 7);
    array_push($args, ...array_fill(0, 7, $like));
}
$stmt = $conn->prepare(
    "SELECT r.*, u.first_name AS rv_first, u.last_name AS rv_last
     FROM registration_requests r LEFT JOIN users u ON u.user_id = r.reviewed_by
     WHERE " . implode(' AND ', $where) . "
     ORDER BY r.status = 'id_pending' DESC, CASE WHEN r.status = 'id_pending' THEN r.email_verified_at END ASC, r.reviewed_at DESC
     LIMIT 200"
);
if ($types !== '') {
    $stmt->bind_param($types, ...$args);
}
$stmt->execute();
$rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$detail = null;
if (isset($_GET['id'])) {
    $detail = reg_load($conn, (int) $_GET['id']);
    if ($detail && $detail['status'] === 'email_pending') {
        $detail = null;
    }
    if ($detail && $detail['reviewed_by']) {
        $rv = $conn->query("SELECT first_name, last_name FROM users WHERE user_id = " . (int) $detail['reviewed_by'])->fetch_assoc();
        $detail['reviewer'] = $rv ? trim($rv['first_name'] . ' ' . $rv['last_name']) : '';
    }
    if ($detail && $detail['philhealth_corrected_by']) {
        $rv = $conn->query("SELECT first_name, last_name FROM users WHERE user_id = " . (int) $detail['philhealth_corrected_by'])->fetch_assoc();
        $detail['ph_corrector'] = $rv ? trim($rv['first_name'] . ' ' . $rv['last_name']) : '';
    }
    if ($detail && $detail['status'] === 'id_pending') {
        // The walk-in record this sign-up will link to (same mobile number).
        $stmt = $conn->prepare("SELECT user_id, first_name, middle_name, last_name, birthdate, account_status FROM users WHERE phone_number = ? LIMIT 1");
        $stmt->bind_param('s', $detail['phone_number']);
        $stmt->execute();
        $detail['existing'] = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
}

$age = function (?string $birthdate): string {
    if (!$birthdate) {
        return '';
    }
    return (string) (new DateTime($birthdate))->diff(new DateTime('today'))->y;
};
$fullName = fn(array $r): string => trim($r['first_name'] . ' ' . ($r['middle_name'] ? $r['middle_name'] . ' ' : '') . $r['last_name']);
$waitedFor = function (?string $since): string {
    if (!$since) {
        return '—';
    }
    $m = max(0, (int) floor((time() - strtotime($since)) / 60));
    if ($m < 60) {
        return $m . ' min';
    }
    $h = intdiv($m, 60);
    return $h < 24 ? $h . ' hr' . ($h === 1 ? '' : 's') : intdiv($h, 24) . ' day' . (intdiv($h, 24) === 1 ? '' : 's');
};
$href = fn(array $extra = []): string => 'id-verification.php?' . http_build_query(array_filter(array_merge(['show' => $show, 'q' => $q], $f, $extra), fn($v) => $v !== '' && $v !== null));
$panelHref = fn(string $s): string => $href(['show' => $show === $s ? 'all' : $s, 'id' => null]);

// Photo changes tab (2026-12-05); PhilHealth changes tab (2026-12-08).
$tab = !$detail && in_array($g('tab'), ['photos', 'philhealth'], true) ? $g('tab') : 'signups';
$phPendingCount = (int) $conn->query("SELECT COUNT(*) FROM users WHERE philhealth_status = 'pending' AND philhealth_submitted_at IS NOT NULL AND archived_at IS NULL")->fetch_row()[0];
$phPending = [];
$phRecent = [];
if ($tab === 'philhealth') {
    $phPending = $conn->query(
        "SELECT user_id, first_name, middle_name, last_name, birthdate, sex, phone_number, philhealth_id, philhealth_doc_type,
                philhealth_front_path, philhealth_front_mime, philhealth_back_path, philhealth_back_mime, philhealth_submitted_at
         FROM users
         WHERE philhealth_status = 'pending' AND philhealth_submitted_at IS NOT NULL AND archived_at IS NULL
         ORDER BY philhealth_submitted_at ASC
         LIMIT 100"
    )->fetch_all(MYSQLI_ASSOC);
    $phRecent = $conn->query(
        "SELECT u.user_id, u.first_name, u.middle_name, u.last_name, u.philhealth_id, u.philhealth_status, u.philhealth_reviewed_at, u.philhealth_reject_reason,
                s.first_name AS rv_first, s.last_name AS rv_last
         FROM users u LEFT JOIN users s ON s.user_id = u.philhealth_verified_by
         WHERE u.philhealth_submitted_at IS NOT NULL AND u.philhealth_status <> 'pending' AND u.philhealth_reviewed_at >= NOW() - INTERVAL 30 DAY
         ORDER BY u.philhealth_reviewed_at DESC
         LIMIT 20"
    )->fetch_all(MYSQLI_ASSOC);
}
$photoPendingCount = (int) $conn->query("SELECT COUNT(*) FROM profile_photo_requests WHERE status = 'pending'")->fetch_row()[0];
$photoPending = [];
$photoRecent = [];
if ($tab === 'photos') {
    $photoPending = $conn->query(
        "SELECT r.request_id, r.patient_id, r.requested_at, r.photo_path,
                u.first_name, u.middle_name, u.last_name, u.birthdate, u.sex, u.phone_number,
                u.profile_photo_path, u.profile_photo_set_at
         FROM profile_photo_requests r JOIN users u ON u.user_id = r.patient_id
         WHERE r.status = 'pending'
         ORDER BY r.requested_at ASC
         LIMIT 100"
    )->fetch_all(MYSQLI_ASSOC);
    $photoRecent = $conn->query(
        "SELECT r.request_id, r.patient_id, r.status, r.reviewed_at, r.reject_reason,
                u.first_name, u.middle_name, u.last_name, s.first_name AS rv_first, s.last_name AS rv_last
         FROM profile_photo_requests r
         JOIN users u ON u.user_id = r.patient_id
         LEFT JOIN users s ON s.user_id = r.reviewed_by
         WHERE r.status IN ('approved','rejected') AND r.reviewed_at >= NOW() - INTERVAL 30 DAY
         ORDER BY r.reviewed_at DESC
         LIMIT 20"
    )->fetch_all(MYSQLI_ASSOC);
}

// The document AS A CARD (2026-12-12, assets/js/id-card-viewer.js): front and
// back on one card - flip, tilt, zoom, rotate. $base is the protected URL
// without the side (id-file.php?id=.. or ?user_id=..); $sides is
// [key => [label, mime]], first = front. One side = a single page (MDR): no
// flip. A side with no file shows "No back uploaded" and the Flip button is
// left out. PDFs show in a frame on the card (no zoom / rotate / tilt).
$cardViewer = function (string $base, array $sides, string $kind, string $whose = ''): void {
    $keys = array_keys($sides);
    $single = count($sides) === 1;
    $hasBack = !$single && !empty($sides[$keys[1]][1]);
    $frontPdf = ($sides[$keys[0]][1] ?? '') === 'application/pdf';
    $isPage = $frontPdf || stripos($kind, 'MDR') !== false; // page-shaped, not card-shaped
    $face = function (string $key, string $label, ?string $mime, string $cls) use ($base, $kind, $whose): void {
        $src = $base . '&side=' . $key;
        $alt = $kind . ' ' . strtolower($label) . ($whose !== '' ? ' of ' . $whose : ''); ?>
        <div class="idc-face <?php echo $cls; ?>" data-side="<?php echo htmlspecialchars($key); ?>" <?php echo $mime === 'application/pdf' ? 'data-pdf' : ''; ?>>
            <?php if (!$mime): ?>
                <div class="idc-none"><?php echo $cls === 'idc-back' ? 'No back uploaded' : 'No file uploaded'; ?></div>
            <?php elseif ($mime === 'application/pdf'): ?>
                <div class="idc-pan"><iframe src="<?php echo htmlspecialchars($src); ?>" title="<?php echo htmlspecialchars($alt); ?> (PDF)"></iframe></div>
            <?php else: ?>
                <div class="idc-pan"><img src="<?php echo htmlspecialchars($src); ?>" alt="<?php echo htmlspecialchars($alt); ?>" draggable="false"></div>
                <div class="idc-shine"></div>
            <?php endif; ?>
            <span class="idc-tag"><?php echo htmlspecialchars($label); ?></span>
        </div>
    <?php };
    $first = $keys[0]; ?>
    <div class="idc<?php echo $single ? ' idc-single' : ''; ?>" data-kind="<?php echo htmlspecialchars($kind); ?>" <?php echo $single ? 'data-single' : ''; ?> <?php echo !$single && !$hasBack ? 'data-noback' : ''; ?>
        data-ratio="<?php echo $isPage ? '0.773' : '1.586'; ?>" data-maxh="<?php echo $isPage ? '600' : '420'; ?>" data-maxw="<?php echo $isPage ? '520' : '620'; ?>">
        <div class="idc-stage">
            <div class="idc-scene">
                <div class="idc-card" tabindex="0" role="button" aria-label="<?php echo htmlspecialchars($kind . ($single ? '. Use Zoom to read the details.' : ', front. Press Enter to flip.')); ?>">
                    <?php $face($first, $sides[$first][0], $sides[$first][1], 'idc-front');
                    if (!$single) {
                        $face($keys[1], $sides[$keys[1]][0], $sides[$keys[1]][1], 'idc-back');
                    } ?>
                </div>
            </div>
            <div class="idc-tools" role="toolbar" aria-label="<?php echo htmlspecialchars($kind); ?> tools">
                <?php if ($hasBack): ?><button type="button" class="idc-btn idc-btn-p" data-act="flip">&#8635; Flip to back</button><?php endif; ?>
                <button type="button" class="idc-btn" data-act="zoom" aria-pressed="false">&#128269; Zoom</button>
                <button type="button" class="idc-btn idc-btn-sq" data-act="out" aria-label="Zoom out" hidden>&minus;</button>
                <span class="idc-zl" aria-live="polite" hidden>100%</span>
                <button type="button" class="idc-btn idc-btn-sq" data-act="in" aria-label="Zoom in" hidden>&#65291;</button>
                <button type="button" class="idc-btn" data-act="rotate">&#10227; Rotate</button>
                <a class="idc-btn" data-open target="_blank" rel="noopener" href="<?php echo htmlspecialchars($base . '&side=' . $first); ?>">Open full size</a>
            </div>
            <p class="idc-hint"></p>
        </div>
    </div>
<?php };

$current_page = 'id-verification';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>ID Verification - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/inspector.css">
    <link rel="stylesheet" href="../assets/css/id-verification.css?v=<?php echo @filemtime(__DIR__ . "/../assets/css/id-verification.css"); ?>">
    <link rel="stylesheet" href="../assets/css/philhealth.css?v=<?php echo @filemtime(__DIR__ . "/../assets/css/philhealth.css"); ?>">
    <link rel="stylesheet" href="../assets/css/id-card-viewer.css?v=<?php echo @filemtime(__DIR__ . "/../assets/css/id-card-viewer.css"); ?>">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1>ID Verification</h1>
                    <p class="page-subtitle">People who signed up online and verified their email. Their account is created only when you approve their ID.</p>
                </div>
            </header>

            <?php if ($flash): ?>
                <div class="insp-flash <?php echo $flash['type'] === 'success' ? 'ok' : 'bad'; ?>"><?php echo htmlspecialchars($flash['message']); ?></div>
            <?php endif; ?>

            <?php if ($detail): $d = $detail;
                $isWaiting = $d['status'] === 'id_pending';
                [$stLabel, $stTone] = REG_STATUS[$d['status']];
                $ex = $d['existing'] ?? null;
                $lane = REG_ID_TYPES[$d['id_type']][1] ?? null; ?>
                <section id="review">
                    <div class="idv-head">
                        <div>
                            <h2><?php echo $isWaiting ? 'Review ' : ''; ?><span class="num"><?php echo htmlspecialchars($d['request_no']); ?></span> <span class="insp-pill <?php echo $stTone; ?>"><?php echo $stLabel; ?></span></h2>
                            <span class="card-subtitle"><?php echo htmlspecialchars($fullName($d)); ?> &middot; signed up <?php echo date('M j, Y g:i A', strtotime($d['created_at'])); ?> &middot; email verified <?php echo date('M j, g:i A', strtotime($d['email_verified_at'])); ?></span>
                        </div>
                        <a class="btn btn-secondary btn-sm" href="<?php echo htmlspecialchars($href(['id' => null])); ?>">Back to list</a>
                    </div>
                    <?php
                    // 2026-12-12: the ID (and PhilHealth card / MDR) as a card
                    // on the left - $cardViewer above; the panel on the right
                    // in the order Selfie -> Typed at sign-up -> Checks ->
                    // Reject / Approve. Rules unchanged (id-verification-actions.php).
                    $hasPhDoc = !empty($d['philhealth_doc_type']);
                    $phCorrected = !empty($d['philhealth_corrected_at']);
                    $rid = (int) $d['request_id'];
                    $hasSelfie = !empty($d['selfie_path']);
                    $idFrontImg = !$d['id_files_deleted_at'] && in_array($d['id_front_mime'], ['image/jpeg', 'image/png'], true); ?>
                    <div class="idv-review">
                        <div class="idv-docs">
                            <!-- a. Identity -->
                            <div class="card idv-id-card">
                                <div class="idv-id-top">
                                    <h3><span class="idv-part">Identity</span> <?php echo htmlspecialchars(reg_id_label($d['id_type'])); ?></h3>
                                </div>
                                <?php if ($d['id_files_deleted_at']): ?>
                                    <div class="idv-gone">The ID files were deleted on <?php echo date('M j, Y', strtotime($d['id_files_deleted_at'])); ?> (kept <?php echo REG_KEEP_ID_DAYS; ?> days after the decision, Data Privacy Act).</div>
                                <?php else: $cardViewer('id-file.php?id=' . $rid, ['front' => ['Front', $d['id_front_mime']], 'back' => ['Back', $d['id_back_mime']]], 'ID card', $fullName($d));
                                endif; ?>
                            </div>
                            <!-- b. PhilHealth (2026-12-08) -->
                            <div class="card idv-id-card idv-ph">
                                <div class="idv-id-top">
                                    <h3><span class="idv-part">PhilHealth</span> <?php echo $hasPhDoc ? htmlspecialchars($d['philhealth_doc_type'] === 'mdr' ? 'MDR (Member Data Record)' : 'PhilHealth ID card') : 'No document'; ?></h3>
                                </div>
                                <div class="idv-num">
                                    <span>PhilHealth number they typed</span>
                                    <strong class="idv-pin"><?php echo htmlspecialchars(ph_format($d['philhealth_id']) ?: '—'); ?></strong>
                                    <?php echo ph_badge($d['philhealth_status'] === 'verified' ? 'verified' : null); ?>
                                    <?php if ($phCorrected): ?><small class="idv-fixed">Corrected from the document by <?php echo htmlspecialchars($d['ph_corrector'] ?? 'staff'); ?> on <?php echo date('M j, g:i A', strtotime($d['philhealth_corrected_at'])); ?></small><?php endif; ?>
                                    <?php if ($isWaiting && $hasPhDoc && !$d['id_files_deleted_at']): ?>
                                        <button type="button" class="btn btn-secondary btn-sm idv-fix-btn" data-ph-fix aria-expanded="false" aria-controls="phFixForm">Correct number</button>
                                    <?php endif; ?>
                                </div>
                                <?php if ($isWaiting && $hasPhDoc && !$d['id_files_deleted_at']): ?>
                                    <form method="POST" action="id-verification-actions.php" class="idv-fix" id="phFixForm" hidden>
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="action" value="ph_correct">
                                        <input type="hidden" name="request_id" value="<?php echo $rid; ?>">
                                        <label for="phFix">The number printed on the <?php echo $d['philhealth_doc_type'] === 'mdr' ? 'MDR' : 'card'; ?></label>
                                        <div class="idv-fix-row">
                                            <input type="text" id="phFix" name="philhealth_id" class="num" placeholder="12-345678901-2" maxlength="14" inputmode="numeric" autocomplete="off" required pattern="\d{2}-?\d{9}-?\d" title="12 digits, e.g. 12-345678901-2">
                                            <button type="submit" class="btn btn-primary btn-sm">Save number</button>
                                        </div>
                                        <small>Saved straight away and logged (old and new last 4 digits). The check below then counts as ticked.</small>
                                    </form>
                                <?php endif; ?>
                                <?php if (!$hasPhDoc && trim((string) $d['philhealth_id']) === ''):
                                    // PhilHealth answer (2026-12-20): no number is fine; show which answer they picked.
                                    $phAns = ph_membership($d); ?>
                                    <div class="idv-gone">No PhilHealth number: they answered &ldquo;<?php echo htmlspecialchars(ph_membership_label($phAns)); ?>&rdquo;. You can still approve. <?php echo $phAns === 'not_member'
                                        ? 'If they want to register, the PhilHealth desk (Medical Social Service) can help on their visit.'
                                        : 'At their visit, add the number from their card or MDR at Patient Admission (&ldquo;Mark PhilHealth verified&rdquo;).'; ?></div>
                                <?php elseif (!$hasPhDoc): ?>
                                    <div class="idv-gone">No PhilHealth document: this person signed up before PhilHealth uploads were added. Check their card or MDR at check-in (&ldquo;Mark PhilHealth verified&rdquo;).</div>
                                <?php elseif ($d['id_files_deleted_at']): ?>
                                    <div class="idv-gone">The PhilHealth document was deleted with the ID files.</div>
                                <?php elseif ($d['philhealth_doc_type'] === 'mdr'): $cardViewer('id-file.php?id=' . $rid, ['ph_front' => ['Page', $d['philhealth_front_mime']]], 'MDR page', $fullName($d));
                                else: $cardViewer('id-file.php?id=' . $rid, ['ph_front' => ['Front', $d['philhealth_front_mime']], 'ph_back' => ['Back', $d['philhealth_back_mime']]], 'PhilHealth card', $fullName($d));
                                endif; ?>
                            </div>
                        </div>
                        <div class="idv-panel">
                            <!-- 1. Selfie -->
                            <div class="card idv-selfie-card">
                                <h3 class="idv-h3">Selfie taken at sign-up</h3>
                                <div class="idv-selfie">
                                    <?php if ($hasSelfie): ?>
                                        <img class="idv-selfie-img" src="id-file.php?id=<?php echo $rid; ?>&amp;side=selfie" alt="Selfie of <?php echo htmlspecialchars($fullName($d)); ?>" draggable="false">
                                        <div class="idv-selfie-meta">
                                            <p><?php echo $isWaiting
                                                    ? '<b>Taken with the camera</b> during sign-up, after the patient agreed to the photo consent. Becomes the profile photo when approved.'
                                                    : ($d['status'] === 'approved' ? 'Copied to the patient&rsquo;s profile photo when this was approved.' : 'Deleted with the ID files ' . REG_KEEP_ID_DAYS . ' days after the decision.'); ?></p>
                                            <?php if ($idFrontImg): ?>
                                                <button type="button" class="idc-btn" data-compare
                                                    data-title="Selfie vs ID photo"
                                                    data-a-src="id-file.php?id=<?php echo $rid; ?>&amp;side=selfie" data-a-cap="Selfie (sign-up)"
                                                    data-b-src="id-file.php?id=<?php echo $rid; ?>&amp;side=front" data-b-cap="Photo on the ID (front)"
                                                    data-hint="<?php echo $isWaiting ? 'Same face? Then tick &quot;Selfie matches the ID photo&quot;.' : 'Same face?'; ?>">&#8646; Compare with ID photo</button>
                                            <?php endif; ?>
                                        </div>
                                    <?php else: ?>
                                        <div class="idv-selfie-none" aria-hidden="true"><?php echo htmlspecialchars(mb_strtoupper(mb_substr($d['first_name'], 0, 1) . mb_substr($d['last_name'], 0, 1))); ?></div>
                                        <div class="idv-selfie-meta">
                                            <p><b>No selfie on file.</b> <?php echo $d['id_files_deleted_at'] && $d['status'] === 'rejected'
                                                                                ? 'It was deleted with the ID files.'
                                                                                : 'This person signed up before photos were added. The front desk can take one at the walk-in desk on their next visit.'; ?></p>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <!-- 2. Typed at sign-up -->
                            <div class="card">
                                <h3 class="idv-h3">Typed at sign-up</h3>
                                <table class="idv-cmp">
                                    <tr>
                                        <td>Name</td>
                                        <td><strong><?php echo htmlspecialchars($fullName($d)); ?></strong></td>
                                    </tr>
                                    <tr>
                                        <td>Birthdate</td>
                                        <td><strong><span class="num"><?php echo date('M j, Y', strtotime($d['birthdate'])); ?></span></strong> (<?php echo $age($d['birthdate']); ?>)</td>
                                    </tr>
                                    <tr class="idv-big-row">
                                        <td colspan="2"><span>ID number</span><strong class="idv-big"><span class="num"><?php echo htmlspecialchars($d['id_number']); ?></span></strong></td>
                                    </tr>
                                    <tr>
                                        <td>Sex</td>
                                        <td><strong><?php echo ucfirst($d['sex']); ?></strong></td>
                                    </tr>
                                    <tr>
                                        <td>Address</td>
                                        <td><?php echo htmlspecialchars((string) $d['address']); ?></td>
                                    </tr>
                                    <tr>
                                        <td>Mobile / email</td>
                                        <td><?php echo htmlspecialchars($d['phone_number']); ?> &middot; <?php echo htmlspecialchars($d['email']); ?> <span class="idv-ok">&#10003; email verified</span></td>
                                    </tr>
                                    <tr>
                                        <td>Username</td>
                                        <td><?php echo htmlspecialchars($d['username']); ?></td>
                                    </tr>
                                    <?php if ($isWaiting): ?>
                                        <tr>
                                            <td>Hospital record</td>
                                            <td>
                                                <?php if ($ex && $ex['account_status'] === 'guest'): ?>
                                                    <span class="insp-pill blue">Walk-in record found</span>
                                                    <small>Same mobile number &mdash; approving links to it. Its name stays as the front desk entered it: "<?php echo htmlspecialchars(trim($ex['first_name'] . ' ' . ($ex['middle_name'] ? $ex['middle_name'] . ' ' : '') . $ex['last_name'])); ?>"<?php echo $ex['birthdate'] ? ', born ' . date('M j, Y', strtotime($ex['birthdate'])) : ''; ?>.</small>
                                                <?php elseif ($ex): ?>
                                                    <span class="insp-pill bad">Account already exists</span><small>An account with this mobile number was made in the meantime &mdash; reject with "Other reason" and tell them to sign in.</small>
                                                <?php else: ?>
                                                    <span class="insp-pill gray">None &mdash; a new patient record is created</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php else: ?>
                                        <tr>
                                            <td>Decision</td>
                                            <td><?php echo $d['status'] === 'approved' ? 'Approved' : 'Rejected'; ?> by <?php echo htmlspecialchars($d['reviewer'] ?? ''); ?> on <span class="num"><?php echo date('M j, Y g:i A', strtotime($d['reviewed_at'])); ?></span>
                                                <?php if ($d['status'] === 'approved'): ?><small><?php echo $d['guest_user_id'] ? 'Linked to the walk-in record.' : 'New patient record created.'; ?><?php echo $d['priority_verified'] ? ' Priority lane verified from this ID.' : ''; ?></small><?php endif; ?>
                                                <?php if ($d['reject_reason']): ?><small class="bad-t">"<?php echo htmlspecialchars($d['reject_reason']); ?>"</small><?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                </table>
                            </div>
                            <?php if ($isWaiting): ?>
                                <!-- 3. Checks, 4. Reject / Approve -->
                                <div class="card">
                                    <h3 class="idv-h3">Checks</h3>
                                    <form method="POST" action="id-verification-actions.php" id="approveForm">
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="action" value="approve">
                                        <input type="hidden" name="request_id" value="<?php echo $rid; ?>">
                                        <!-- Every box must be ticked; checked again by id-verification-actions.php (2026-12-08). -->
                                        <p class="idv-chk-part">Identity</p>
                                        <label class="idv-chk"><input type="checkbox" class="idv-must" name="chk_valid" value="1" required> The ID is a real, valid government ID (not expired, not edited)</label>
                                        <?php if ($hasSelfie): ?>
                                            <label class="idv-chk"><input type="checkbox" class="idv-must" name="chk_selfie" value="1" required> The selfie shows the same person as the ID photo</label>
                                        <?php endif; ?>
                                        <label class="idv-chk"><input type="checkbox" class="idv-must" name="chk_name" value="1" required> Name and birthdate match the form (and the sex on the ID)</label>
                                        <label class="idv-chk"><input type="checkbox" class="idv-must" name="chk_idnum" value="1" required> The ID number matches the card (<span class="num"><?php echo htmlspecialchars($d['id_number']); ?></span>)</label>
                                        <?php if ($hasPhDoc): ?>
                                            <p class="idv-chk-part">PhilHealth</p>
                                            <label class="idv-chk"><input type="checkbox" class="idv-must" name="chk_ph" value="1" required <?php echo $phCorrected ? 'checked' : ''; ?>> The PhilHealth number matches the <?php echo $d['philhealth_doc_type'] === 'mdr' ? 'MDR' : 'card'; ?> (<?php echo htmlspecialchars(ph_format($d['philhealth_id'])); ?>)<?php if ($phCorrected): ?> <small>&mdash; corrected from the document</small><?php endif; ?></label>
                                        <?php endif; ?>
                                        <?php if ($lane !== null): ?>
                                            <label class="idv-chk"><input type="checkbox" name="verify_priority" value="1"> Also verify the <?php echo $lane === 'senior' ? 'Senior Citizen' : 'PWD'; ?> classification from this ID</label>
                                        <?php endif; ?>
                                        <div class="idv-acts">
                                            <button type="button" class="btn btn-secondary idv-reject-btn" data-reject-toggle aria-expanded="false" aria-controls="rejectForm">Reject&hellip;</button>
                                            <button type="submit" class="btn btn-primary" id="approveBtn" disabled>Approve &mdash; create the account</button>
                                        </div>
                                        <p class="idv-acts-note" id="approveNote">Tick every check to approve.</p>
                                    </form>
                                    <form method="POST" action="id-verification-actions.php" class="idv-reject" id="rejectForm" hidden>
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="action" value="reject">
                                        <input type="hidden" name="request_id" value="<?php echo $rid; ?>">
                                        <label for="reason">Reject &mdash; reason (emailed to them) <span class="req">*</span></label>
                                        <select id="reason" name="reason" required>
                                            <option value="">Choose a reason</option>
                                            <?php foreach (REG_REJECT_REASONS as $k => $l): ?><option value="<?php echo $k; ?>"><?php echo htmlspecialchars($l); ?></option><?php endforeach; ?>
                                        </select>
                                        <textarea aria-label="Note (needed for Other reason)" name="note" maxlength="180" placeholder="Anything to add (needed for &quot;Other reason&quot;)"></textarea>
                                        <button type="submit" class="btn btn-secondary idv-wide idv-reject-btn" onclick="return confirm('Reject this sign-up? They will be emailed the reason.');">Reject</button>
                                    </form>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </section>
            <?php endif; ?>

            <?php if (!$detail): ?>
                <nav class="idv-tabs" aria-label="ID Verification">
                    <a href="id-verification.php" class="<?php echo $tab === 'signups' ? 'on' : ''; ?>" <?php echo $tab === 'signups' ? 'aria-current="page"' : ''; ?>>New sign-ups<?php if ($panel['waiting']): ?> <em><?php echo $panel['waiting']; ?></em><?php endif; ?></a>
                    <a href="id-verification.php?tab=photos" class="<?php echo $tab === 'photos' ? 'on' : ''; ?>" <?php echo $tab === 'photos' ? 'aria-current="page"' : ''; ?>>Photo changes<?php if ($photoPendingCount): ?> <em><?php echo $photoPendingCount; ?></em><?php endif; ?></a>
                    <a href="id-verification.php?tab=philhealth" class="<?php echo $tab === 'philhealth' ? 'on' : ''; ?>" <?php echo $tab === 'philhealth' ? 'aria-current="page"' : ''; ?>>PhilHealth changes<?php if ($phPendingCount): ?> <em><?php echo $phPendingCount; ?></em><?php endif; ?></a>
                </nav>
            <?php endif; ?>

            <?php if (!$detail && $tab === 'philhealth'): // PhilHealth changes (2026-12-08) ?>
                <section class="card">
                    <div class="card-header">
                        <div>
                            <h2>PhilHealth changes waiting</h2>
                            <span class="card-subtitle">Patients who changed their PhilHealth number on My Profile and uploaded a new card or MDR, oldest first. Compare the number with the document.</span>
                        </div>
                    </div>
                    <?php if (!$phPending): ?>
                        <p class="insp-empty">No PhilHealth changes are waiting.</p>
                    <?php else: ?>
                        <div class="idv-pc-list">
                            <?php foreach ($phPending as $p):
                                $pName = trim($p['first_name'] . ' ' . ($p['middle_name'] ? $p['middle_name'] . ' ' : '') . $p['last_name']);
                                $pid = (int) $p['user_id'];
                                $isMdr = $p['philhealth_doc_type'] === 'mdr';
                                $sides = $isMdr ? ['ph_front' => ['Page', $p['philhealth_front_mime']]] : ['ph_front' => ['Front', $p['philhealth_front_mime']], 'ph_back' => ['Back', $p['philhealth_back_mime']]]; ?>
                                <article class="idv-pc">
                                    <header>
                                        <h3><?php echo htmlspecialchars($pName); ?> <small>Patient #<?php echo $pid; ?></small></h3>
                                        <span class="card-subtitle"><?php echo $p['birthdate'] ? date('M j, Y', strtotime($p['birthdate'])) . ' (' . $age($p['birthdate']) . ')' : ''; ?><?php echo $p['sex'] ? ' &middot; ' . ucfirst($p['sex']) : ''; ?> &middot; sent <?php echo date('M j, Y g:i A', strtotime($p['philhealth_submitted_at'])); ?></span>
                                    </header>
                                    <div class="idv-num">
                                        <span>PhilHealth number they typed</span>
                                        <strong class="idv-pin"><?php echo htmlspecialchars(ph_format($p['philhealth_id'])); ?></strong>
                                        <span class="idv-part"><?php echo $isMdr ? 'MDR' : 'PhilHealth ID card'; ?></span>
                                    </div>
                                    <?php // Same card viewer as the sign-up review (2026-12-12); files come from id-file.php?user_id=.
                                    $cardViewer('id-file.php?user_id=' . $pid, $sides, $isMdr ? 'MDR page' : 'PhilHealth card', $pName); ?>
                                    <div class="idv-pc-actions">
                                        <form method="POST" action="id-verification-actions.php" class="idv-ph-verify">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="ph_change_verify">
                                            <input type="hidden" name="patient_id" value="<?php echo $pid; ?>">
                                            <label class="idv-chk"><input type="checkbox" class="idv-ph-match" name="chk_ph" value="1"> The PhilHealth number matches the <?php echo $isMdr ? 'MDR' : 'card'; ?></label>
                                            <details class="idv-fix-inline">
                                                <summary>Correct number</summary>
                                                <label for="phc<?php echo $pid; ?>">The number printed on the document</label>
                                                <input type="text" id="phc<?php echo $pid; ?>" name="philhealth_id" class="idv-ph-fixnum num" placeholder="12-345678901-2" maxlength="14" inputmode="numeric" autocomplete="off" pattern="\d{2}-?\d{9}-?\d" title="12 digits, e.g. 12-345678901-2">
                                                <small>Saved with the verification and logged (old and new last 4 digits); counts as the check.</small>
                                            </details>
                                            <button type="submit" class="btn btn-primary" disabled>Mark verified</button>
                                        </form>
                                        <form method="POST" action="id-verification-actions.php" class="idv-pc-reject">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="ph_change_reject">
                                            <input type="hidden" name="patient_id" value="<?php echo $pid; ?>">
                                            <label for="phr<?php echo $pid; ?>">Or not verified &mdash; reason (shown to the patient)</label>
                                            <div class="idv-pc-reject-row">
                                                <select id="phr<?php echo $pid; ?>" name="reason" required>
                                                    <option value="">Choose a reason</option>
                                                    <?php foreach (PH_CHANGE_REJECT_REASONS as $k => $l): ?><option value="<?php echo $k; ?>"><?php echo htmlspecialchars($l); ?></option><?php endforeach; ?>
                                                </select>
                                                <input type="text" name="note" maxlength="180" placeholder="Anything to add (needed for &quot;Other reason&quot;)" aria-label="Note">
                                                <button type="submit" class="btn btn-secondary idv-reject-btn" onclick="return confirm('Mark this PhilHealth number as not verified? The patient sees the reason and can upload again.');">Not verified</button>
                                            </div>
                                        </form>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>
                <section class="card">
                    <div class="card-header">
                        <div>
                            <h2>Decided in the last 30 days</h2>
                        </div>
                    </div>
                    <?php if (!$phRecent): ?>
                        <p class="insp-empty">No PhilHealth changes decided in the last 30 days.</p>
                    <?php else: ?>
                        <table class="insp-table">
                            <thead>
                                <tr>
                                    <th>Patient</th>
                                    <th>PhilHealth</th>
                                    <th>Decision</th>
                                    <th>When</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($phRecent as $p): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars(trim($p['first_name'] . ' ' . ($p['middle_name'] ? $p['middle_name'] . ' ' : '') . $p['last_name'])); ?><small>Patient #<?php echo (int) $p['user_id']; ?></small></td>
                                        <td><?php echo htmlspecialchars(ph_mask($p['philhealth_id'])); ?></td>
                                        <td><span class="insp-pill <?php echo $p['philhealth_status'] === 'verified' ? 'ok' : 'bad'; ?>"><?php echo $p['philhealth_status'] === 'verified' ? 'Verified' : 'Not verified'; ?></span>
                                            <?php if ($p['philhealth_status'] === 'verified' && $p['rv_first']): ?><small>by <?php echo htmlspecialchars(trim($p['rv_first'] . ' ' . $p['rv_last'])); ?></small><?php endif; ?>
                                            <?php if ($p['philhealth_reject_reason'] && $p['philhealth_status'] !== 'verified'): ?><small>"<?php echo htmlspecialchars(mb_strimwidth($p['philhealth_reject_reason'], 0, 60, '…')); ?>"</small><?php endif; ?></td>
                                        <td><span class="num"><?php echo date('M j, Y g:i A', strtotime($p['philhealth_reviewed_at'])); ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                    <p class="insp-note">The documents are deleted <?php echo REG_KEEP_ID_DAYS; ?> days after the decision. Lists show the number masked; the full number is on the patient&rsquo;s record.</p>
                </section>
            <?php endif; ?>

            <?php if (!$detail && $tab === 'photos'): // Photo changes (2026-12-05) ?>
                <section class="card">
                    <div class="card-header">
                        <div>
                            <h2>Photo changes waiting</h2>
                            <span class="card-subtitle">Patients who asked for a new profile photo on My Profile, oldest first. Their current photo stays until you approve.</span>
                        </div>
                    </div>
                    <?php if (!$photoPending): ?>
                        <p class="insp-empty">No photo changes are waiting.</p>
                    <?php else: ?>
                        <div class="idv-pc-list">
                            <?php foreach ($photoPending as $p):
                                $pName = trim($p['first_name'] . ' ' . ($p['middle_name'] ? $p['middle_name'] . ' ' : '') . $p['last_name']);
                                $rid = (int) $p['request_id']; ?>
                                <article class="idv-pc">
                                    <header>
                                        <h3><?php echo htmlspecialchars($pName); ?> <small>Patient #<?php echo (int) $p['patient_id']; ?></small></h3>
                                        <span class="card-subtitle"><?php echo $p['birthdate'] ? date('M j, Y', strtotime($p['birthdate'])) . ' (' . $age($p['birthdate']) . ')' : ''; ?><?php echo $p['sex'] ? ' &middot; ' . ucfirst($p['sex']) : ''; ?><?php echo $p['phone_number'] ? ' &middot; ' . htmlspecialchars($p['phone_number']) : ''; ?> &middot; asked <?php echo date('M j, Y g:i A', strtotime($p['requested_at'])); ?></span>
                                    </header>
                                    <div class="idv-pc-cmp">
                                        <figure>
                                            <?php if ($p['profile_photo_path']): ?>
                                                <div class="idv-face"><img src="patient-photo.php?patient_id=<?php echo (int) $p['patient_id']; ?>" alt="Current photo of <?php echo htmlspecialchars($pName); ?>"></div>
                                                <figcaption>Current photo<?php echo $p['profile_photo_set_at'] ? ' (since ' . date('M j, Y', strtotime($p['profile_photo_set_at'])) . ')' : ''; ?></figcaption>
                                            <?php else: ?>
                                                <div class="idv-face idv-face-none" aria-hidden="true"><?php echo htmlspecialchars(mb_strtoupper(mb_substr($p['first_name'], 0, 1) . mb_substr($p['last_name'], 0, 1))); ?></div>
                                                <figcaption>No current photo</figcaption>
                                            <?php endif; ?>
                                        </figure>
                                        <figure>
                                            <div class="idv-face idv-face-new"><img src="patient-photo.php?request_id=<?php echo $rid; ?>" alt="New photo of <?php echo htmlspecialchars($pName); ?> (pending)"></div>
                                            <figcaption>New photo (pending)</figcaption>
                                        </figure>
                                    </div>
                                    <?php if ($p['profile_photo_path']): // Compare pop-up, same as the sign-up review (2026-12-12) ?>
                                        <button type="button" class="idc-btn idv-pc-cmpbtn" data-compare
                                            data-title="New photo vs current photo &middot; <?php echo htmlspecialchars($pName); ?>"
                                            data-a-src="patient-photo.php?request_id=<?php echo $rid; ?>" data-a-cap="New photo (pending)"
                                            data-b-src="patient-photo.php?patient_id=<?php echo (int) $p['patient_id']; ?>" data-b-cap="Current photo"
                                            data-hint="Same person? Then approve the new photo.">&#8646; Compare photos</button>
                                    <?php endif; ?>
                                    <p class="idv-pc-hint">Check it against the patient in person at their next visit, or against their ID while it is still on file.</p>
                                    <div class="idv-pc-actions">
                                        <form method="POST" action="id-verification-actions.php">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="photo_approve">
                                            <input type="hidden" name="photo_request_id" value="<?php echo $rid; ?>">
                                            <button type="submit" class="btn btn-primary">Approve new photo</button>
                                        </form>
                                        <form method="POST" action="id-verification-actions.php" class="idv-pc-reject">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="photo_reject">
                                            <input type="hidden" name="photo_request_id" value="<?php echo $rid; ?>">
                                            <label for="pcReason<?php echo $rid; ?>">Or reject &mdash; reason (shown to the patient)</label>
                                            <div class="idv-pc-reject-row">
                                                <select id="pcReason<?php echo $rid; ?>" name="reason" required>
                                                    <option value="">Choose a reason</option>
                                                    <?php foreach (PP_CHANGE_REJECT_REASONS as $k => $l): ?><option value="<?php echo $k; ?>"><?php echo htmlspecialchars($l); ?></option><?php endforeach; ?>
                                                </select>
                                                <input type="text" name="note" maxlength="180" placeholder="Anything to add (needed for &quot;Other reason&quot;)" aria-label="Note">
                                                <button type="submit" class="btn btn-secondary idv-reject-btn" onclick="return confirm('Reject this photo? The patient keeps their current photo and sees the reason.');">Reject</button>
                                            </div>
                                        </form>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>
                <section class="card">
                    <div class="card-header">
                        <div>
                            <h2>Decided in the last 30 days</h2>
                        </div>
                    </div>
                    <?php if (!$photoRecent): ?>
                        <p class="insp-empty">No photo changes decided in the last 30 days.</p>
                    <?php else: ?>
                        <table class="insp-table">
                            <thead>
                                <tr>
                                    <th>Patient</th>
                                    <th>Decision</th>
                                    <th>By</th>
                                    <th>When</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($photoRecent as $p): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars(trim($p['first_name'] . ' ' . ($p['middle_name'] ? $p['middle_name'] . ' ' : '') . $p['last_name'])); ?><small>Patient #<?php echo (int) $p['patient_id']; ?></small></td>
                                        <td><span class="insp-pill <?php echo $p['status'] === 'approved' ? 'ok' : 'bad'; ?>"><?php echo $p['status'] === 'approved' ? 'Approved' : 'Rejected'; ?></span>
                                            <?php if ($p['reject_reason']): ?><small>"<?php echo htmlspecialchars(mb_strimwidth($p['reject_reason'], 0, 60, '…')); ?>"</small><?php endif; ?></td>
                                        <td><?php echo htmlspecialchars(trim(($p['rv_first'] ?? '') . ' ' . ($p['rv_last'] ?? ''))); ?></td>
                                        <td><span class="num"><?php echo date('M j, Y g:i A', strtotime($p['reviewed_at'])); ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                    <p class="insp-note">A rejected photo is deleted straight away. An approved one replaces the patient&rsquo;s photo everywhere (Patient Records, doctors&rsquo; records, My Profile).</p>
                </section>
            <?php endif; ?>

            <?php if (!$detail && $tab === 'signups'): // 2026-10-15: only the review while reviewing
            ?>
                <section class="stats-grid stats-4i">
                    <?php echo stat_panel($panelHref('waiting'), 'amber', 'clock', $panel['waiting'], 'Waiting for you', $show === 'waiting'); ?>
                    <?php echo stat_panel($panelHref('approved'), 'green', 'check', $panel['approved'], 'Approved this month', $show === 'approved'); ?>
                    <?php echo stat_panel($panelHref('rejected'), 'red', 'return', $panel['rejected'], 'Rejected this month', $show === 'rejected'); ?>
                    <?php echo stat_panel($panelHref('linked'), 'blue', 'split', $panel['linked'], 'Linked to a walk-in record', $show === 'linked'); ?>
                </section>

                <section class="card">
                    <div class="card-header">
                        <div>
                            <h2>Search &amp; filter</h2><span class="card-subtitle">Search by name, request no., username, email, mobile or ID number.</span>
                        </div>
                    </div>
                    <form id="idvFilters" method="GET" class="insp-filters idv-filters">
                        <input type="hidden" name="show" value="<?php echo htmlspecialchars($show); ?>">
                        <label>Search<input type="text" data-search-box name="q" value="<?php echo htmlspecialchars($q); ?>" placeholder="e.g. REG-2026-0001, Dela Cruz, maria.delacruz"></label>
                        <label>Status<select name="status">
                                <option value="">All</option><?php foreach (['id_pending' => 'Waiting', 'approved' => 'Approved', 'rejected' => 'Rejected'] as $k => $l): ?><option value="<?php echo $k; ?>" <?php echo $f['status'] === $k ? ' selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?>
                            </select></label>
                        <label>ID type<select name="id_type">
                                <option value="">All</option><?php foreach (REG_ID_TYPES as $k => [$l]): ?><option value="<?php echo $k; ?>" <?php echo $f['id_type'] === $k ? ' selected' : ''; ?>><?php echo htmlspecialchars($l); ?></option><?php endforeach; ?>
                            </select></label>
                        <label>Signed up from<input type="date" name="from" value="<?php echo htmlspecialchars($f['from']); ?>"></label>
                        <label>To<input type="date" name="to" value="<?php echo htmlspecialchars($f['to']); ?>"></label>
                        <label>Hospital record<select name="record">
                                <option value="">All</option>
                                <option value="linked" <?php echo $f['record'] === 'linked' ? ' selected' : ''; ?>>Has a walk-in record</option>
                                <option value="new" <?php echo $f['record'] === 'new' ? ' selected' : ''; ?>>New patient</option>
                            </select></label>
                    </form>
                    <div class="insp-filterbar">
                        <span><?php echo count($rows); ?> sign-up<?php echo count($rows) === 1 ? '' : 's'; ?></span>
                        <span><a class="btn btn-secondary btn-sm" href="id-verification.php?show=all">Clear filters</a></span>
                    </div>
                </section>

                <section class="card">
                    <div class="card-header">
                        <div>
                            <h2>Sign-up requests<?php if ($show !== 'all'): ?> <a class="rc-chip" href="<?php echo htmlspecialchars($href(['show' => 'all', 'id' => null])); ?>" title="Show all"><?php echo ['waiting' => 'Waiting for you', 'approved' => 'Approved this month', 'rejected' => 'Rejected this month', 'linked' => 'Linked to a walk-in record'][$show]; ?> &times;</a><?php endif; ?></h2>
                            <span class="card-subtitle">Waiting ones first (oldest first), then the rest newest first.</span>
                        </div>
                    </div>
                    <?php if (!$rows): ?>
                        <p class="insp-empty"><?php echo $show === 'waiting' && !$anyFilter ? 'No sign-ups are waiting for an ID check.' : 'No sign-up requests match.'; ?></p>
                    <?php else: ?>
                        <table class="insp-table">
                            <thead>
                                <tr>
                                    <th>Request</th>
                                    <th>Name</th>
                                    <th>Birthdate / Sex</th>
                                    <th>ID</th>
                                    <th>Email</th>
                                    <th>Waiting</th>
                                    <th>Status</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $r): [$label, $tone] = REG_STATUS[$r['status']]; ?>
                                    <tr class="<?php echo $r['status'] === 'id_pending' ? 'rc-wait' : ''; ?>">
                                        <td><strong><span class="num"><?php echo htmlspecialchars($r['request_no']); ?></span></strong></td>
                                        <td><?php echo htmlspecialchars($fullName($r)); ?><small><?php echo htmlspecialchars($r['username']); ?> &middot; <?php echo htmlspecialchars($r['phone_number']); ?></small></td>
                                        <td><span class="num"><?php echo date('M j, Y', strtotime($r['birthdate'])); ?></span><small><?php echo ucfirst($r['sex']); ?> &middot; <?php echo $age($r['birthdate']); ?> yrs</small></td>
                                        <td><?php echo htmlspecialchars(reg_id_label($r['id_type'])); ?><small><?php echo $r['id_files_deleted_at'] ? 'files deleted' : ($r['id_back_path'] ? 'front + back' : 'front'); ?></small></td>
                                        <td><span class="idv-ok">&#10003; verified</span></td>
                                        <td><?php echo $r['status'] === 'id_pending' ? $waitedFor($r['email_verified_at']) : '—'; ?></td>
                                        <td><span class="insp-pill <?php echo $tone; ?>"><?php echo $label; ?></span>
                                            <?php if ($r['status'] === 'rejected' && $r['reject_reason']): ?><small>"<?php echo htmlspecialchars(mb_strimwidth($r['reject_reason'], 0, 40, '…')); ?>"</small>
                                            <?php elseif ($r['status'] === 'approved'): ?><small>by <?php echo htmlspecialchars(trim(($r['rv_first'] ?? '') . ' ' . ($r['rv_last'] ?? ''))); ?> &middot; <?php echo date('M j', strtotime($r['reviewed_at'])); ?><?php echo $r['guest_user_id'] ? ' · linked' : ''; ?></small>
                                            <?php elseif ($r['guest_user_id']): ?><small>Has a walk-in record</small><?php endif; ?></td>
                                        <td class="insp-act"><a class="btn <?php echo $r['status'] === 'id_pending' ? 'btn-primary' : 'btn-secondary'; ?> btn-sm" href="<?php echo htmlspecialchars($href(['id' => (int) $r['request_id']])); ?>#review"><?php echo $r['status'] === 'id_pending' ? 'Review' : 'View'; ?></a></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                    <p class="insp-note">Sign-ups that haven't verified their email aren't listed &mdash; they can't be approved yet and are removed after <?php echo REG_UNVERIFIED_HOURS; ?> hours. ID files are deleted <?php echo REG_KEEP_ID_DAYS; ?> days after a decision; an approved sign-up&rsquo;s selfie is kept as the profile photo, a rejected one&rsquo;s is deleted with the ID files.</p>
                </section>
            <?php endif; ?>
            <footer class="page-footer">
                <p>&copy; <?php echo date('Y'); ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>
    <!-- 12-345678901-2 mask for "Correct number" (2026-12-08). -->
    <script src="../assets/js/input-guard.js"></script>
    <script>
        // Filters apply as you type / pick (GET), like Incoming Stock (2026-10-15).
        (function() {
            const form = document.getElementById('idvFilters');
            if (!form) return;
            form.addEventListener('submit', function() {
                form.querySelectorAll('input, select').forEach(function(el) {
                    if (!el.value) el.disabled = true;
                });
            });
            const submit = function() {
                form.requestSubmit ? form.requestSubmit() : form.submit();
            };
            let t = null;
            form.querySelectorAll('select, input[type=date]').forEach(function(el) {
                el.addEventListener('change', submit);
            });
            const q = form.querySelector('input[name=q]');
            q.addEventListener('input', function() {
                clearTimeout(t);
                t = setTimeout(submit, 450);
            });
            q.addEventListener('keydown', function(e) {
                if (e.key === 'Escape') {
                    q.value = '';
                    submit();
                }
            });
            if (new URLSearchParams(location.search).has('q')) {
                q.focus();
                const v = q.value;
                q.value = '';
                q.value = v;
            }
        })();
        (function() {
            'use strict';
            // Approve only once every check is ticked (checked again by
            // id-verification-actions.php).
            const must = document.querySelectorAll('.idv-must');
            const approve = document.getElementById('approveBtn');
            const note = document.getElementById('approveNote');
            if (approve) {
                const sync = function() {
                    const left = Array.from(must).filter(function(c) {
                        return !c.checked;
                    }).length;
                    approve.disabled = left > 0;
                    if (note) note.textContent = left ? 'Tick every check to approve (' + left + ' left).' : 'All checks ticked.';
                };
                must.forEach(function(c) {
                    c.addEventListener('change', sync);
                });
                sync();
            }
            // "Reject…" (2026-12-12): shows the reason form under the buttons.
            const rejBtn = document.querySelector('[data-reject-toggle]');
            const rejForm = document.getElementById('rejectForm');
            if (rejBtn && rejForm) {
                rejBtn.addEventListener('click', function() {
                    rejForm.hidden = !rejForm.hidden;
                    rejBtn.setAttribute('aria-expanded', String(!rejForm.hidden));
                    if (!rejForm.hidden) rejForm.querySelector('select[name=reason]').focus();
                });
            }
            // "Correct number" (2026-12-08): shows the small form under the PIN.
            const fixBtn = document.querySelector('[data-ph-fix]');
            const fixForm = document.getElementById('phFixForm');
            if (fixBtn && fixForm) {
                fixBtn.addEventListener('click', function() {
                    fixForm.hidden = !fixForm.hidden;
                    fixBtn.setAttribute('aria-expanded', String(!fixForm.hidden));
                    if (!fixForm.hidden) fixForm.querySelector('input[name=philhealth_id]').focus();
                });
            }
            // PhilHealth changes tab: "Mark verified" needs the match box OR a
            // corrected 12-digit number.
            document.querySelectorAll('.idv-ph-verify').forEach(function(f) {
                const box = f.querySelector('.idv-ph-match');
                const num = f.querySelector('.idv-ph-fixnum');
                const btn = f.querySelector('button[type=submit]');
                const sync = function() {
                    const fixed = /^\d{12}$/.test(num.value.replace(/[\s-]/g, ''));
                    btn.disabled = !(box.checked || fixed);
                };
                box.addEventListener('change', sync);
                num.addEventListener('input', sync);
                sync();
            });
            // The cards (flip / tilt / zoom / rotate) and Compare pop-up:
            // assets/js/id-card-viewer.js (2026-12-12).
        })();
    </script>
    <script src="../assets/js/id-card-viewer.js?v=<?php echo @filemtime(__DIR__ . '/../assets/js/id-card-viewer.js'); ?>"></script>
</body>

</html>
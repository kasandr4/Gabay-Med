<?php
// includes/profile_photos.php
//
// Patient profile photos (2026-12-05, sql/profile_photos_2026-12-05.sql).
//
// Doctors must see the patient's face. The sign-up ID scans are deleted
// REG_KEEP_ID_DAYS after the decision (includes/registration.php), so the
// photo is stored separately, on the account (users.profile_photo_*), and
// kept with it.
//
// Where a photo comes from (users.profile_photo_source):
//   signup  - the selfie from online sign-up, copied when the front desk
//             approves the ID (reg_approve -> pp_set_photo)
//   walk_in - taken by the front desk at the walk-in desk when the patient
//             has no photo yet
//   staff   - a NEW photo the front desk took at the walk-in desk with the
//             patient present, replacing the old one (camera only)
//   request - the patient asked on My Profile, the front desk approved
//
// Who can change a photo (2026-12-05 revision): only the front desk (in
// person, staff/walk-in.php) and the patient (request + front desk approval).
// Admins and doctors can only VIEW it. A photo is never deleted without a
// new one taking its place - there is no "remove".
//
// Every stored file is re-encoded here: the real type is read from the
// content (JPG / PNG only, up to 5 MB), phone photos are turned upright from
// their EXIF data, cropped to the centre square and saved as a 600x600 JPEG
// with a random name. Re-encoding also drops EXIF (location, camera).
// uploads/profile_photos/ is blocked from the web (.htaccess); files are only
// sent by pp_serve() from role-checked pages. File names always come from
// the database, never from the request.
//
// QUALITY CHECK (2026-12-05): before saving, the photo is refused if it is too
// small, too dark, too bright or blurry (pp_quality_problem), with the same
// limits and messages as the browser check in assets/js/photo-capture.js -
// which can be bypassed, so this one decides.

const PP_DIR = __DIR__ . '/../uploads/profile_photos';
const PP_MAX_BYTES = 5 * 1024 * 1024;
const PP_SIZE = 600;          // stored photos are PP_SIZE x PP_SIZE

// ---- Quality limits: tune here (keep in step with assets/js/photo-capture.js) ----
// The photo is checked at PP_CHECK_SIZE x PP_CHECK_SIZE after cropping to the
// centred square. Blur scores depend on this size, so change
// PP_MIN_SHARPNESS with it.
const PP_CHECK_SIZE = 256;
// Average grayscale brightness (0 = black, 255 = white) of the square. Below
// the minimum the face is lost in shadow; above the maximum it is washed out
// (strong light on the face, or a window behind it).
const PP_MIN_BRIGHTNESS = 60;
const PP_MAX_BRIGHTNESS = 200;
// Variance of the Laplacian (edge strength) at PP_CHECK_SIZE. A sharp face
// photo usually scores well over 100; camera shake or bad focus drops it
// under ~60. Raise it to be stricter.
const PP_MIN_SHARPNESS = 60;
// Smallest ORIGINAL width and height in pixels; smaller can't show a face
// clearly once it is made PP_SIZE x PP_SIZE.
const PP_MIN_SIDE = 300;
// What the patient / staff see (same words as the browser check).
const PP_QUALITY_MESSAGES = [
    'small'  => 'Too small — use a larger photo.',
    'dark'   => 'Too dark — move to a brighter place and face the light.',
    'bright' => 'Too bright — avoid strong light behind or on your face.',
    'blurry' => 'Blurry — hold still and keep the camera steady.',
];

const PP_SOURCES = [
    'signup'  => 'Sign-up selfie, checked against the ID',
    'walk_in' => 'Taken at the walk-in desk',
    'staff'   => 'New photo taken at the front desk',
    'request' => 'Patient request, approved by the front desk',
];

// Reasons the front desk can give when rejecting a requested photo change.
const PP_CHANGE_REJECT_REASONS = [
    'unclear' => 'Face not clear',
    'notyou'  => "Doesn't look like the patient",
    'rules'   => "Doesn't follow the photo rules (sunglasses, mask, cap or filter)",
    'other'   => 'Other reason',
];

// Shown wherever a photo is taken or uploaded.
const PP_RULES = [
    'Your whole face, looking at the camera',
    'No sunglasses, mask, cap or filters',
    'Plain, bright background',
    'JPG or PNG, up to 5 MB, at least 300 x 300 pixels; it is cropped to a square',
];

const PP_CONSENT_TEXT = 'Your photo is kept with your hospital record so staff can identify you (Data Privacy Act of 2012).';

function pp_available(): bool
{
    return function_exists('imagecreatefromjpeg') && function_exists('imagecreatefrompng');
}

function pp_path(?string $name): ?string
{
    // Only names this file makes (32 hex characters + .jpg) - never .htaccess
    // or anything else that happens to be in the folder.
    if ($name === null || !preg_match('/^[a-f0-9]{32}\.jpg$/', basename($name))) {
        return null;
    }
    $path = PP_DIR . '/' . basename($name);
    return is_file($path) ? $path : null;
}

function pp_delete_file(?string $name): void
{
    $path = pp_path($name);
    if ($path !== null) {
        @unlink($path);
    }
}

/**
 * Checks, crops and stores one uploaded photo. Returns the stored file name,
 * null when no file was sent and $required is false, or a string error.
 * $who is "your" / "the patient's" for the messages.
 */
function pp_store_upload(?array $file, bool $required = true, string $who = 'your')
{
    if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return $required ? "Take or upload {$who} photo." : null;
    }
    if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE || $file['size'] > PP_MAX_BYTES) {
        return 'The photo is too large - up to 5 MB.';
    }
    if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        return "The photo couldn't be uploaded. Please try again.";
    }
    $result = pp_store_file($file['tmp_name']);
    return $result;
}

/**
 * The part of pp_store_upload() that doesn't depend on an HTTP upload (also
 * used by reg_approve to copy a selfie). Returns the stored name or an error.
 */
function pp_store_file(string $source)
{
    if (!pp_available()) {
        return 'Photos can\'t be processed on this server right now (the PHP GD extension is off). Please tell the hospital IT staff.';
    }
    if (!is_file($source) || filesize($source) > PP_MAX_BYTES) {
        return 'The photo is too large - up to 5 MB.';
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($source);
    if (!in_array($mime, ['image/jpeg', 'image/png'], true)) {
        return 'The photo must be a JPG or PNG picture.';
    }
    $info = @getimagesize($source);
    if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
        return "The photo isn't a readable picture.";
    }
    [$w, $h] = $info;
    if ($w < PP_MIN_SIDE || $h < PP_MIN_SIDE) {
        return PP_QUALITY_MESSAGES['small'];
    }
    if ($w * $h > 40000000) { // ~40 megapixels: refuse before GD runs out of memory
        return 'The photo has too many pixels. Please use a smaller picture.';
    }
    $img = $info[2] === IMAGETYPE_JPEG ? @imagecreatefromjpeg($source) : @imagecreatefrompng($source);
    if (!$img) {
        return "The photo isn't a readable picture.";
    }

    // Phone cameras save the picture sideways and say how to turn it in EXIF.
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif = @exif_read_data($source);
        $o = (int) ($exif['Orientation'] ?? 1);
        if (in_array($o, [2, 4, 5, 7], true)) {
            imageflip($img, IMG_FLIP_HORIZONTAL);
            $o = [2 => 1, 4 => 3, 5 => 6, 7 => 8][$o];
        }
        $angle = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
        if ($angle !== 0) {
            $turned = imagerotate($img, $angle, 0);
            if ($turned) {
                unset($img);
                $img = $turned;
            }
        }
    }

    // Centre square, resized to PP_SIZE, on white (PNG transparency).
    $w = imagesx($img);
    $h = imagesy($img);
    $side = min($w, $h);

    // Too dark / too bright / blurry? Ask for another photo instead of saving it.
    $stats = pp_photo_stats($img);
    $problem = pp_quality_problem($w, $h, $stats);
    if ($problem !== null) {
        return $problem;
    }

    $out = imagecreatetruecolor(PP_SIZE, PP_SIZE);
    imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
    imagecopyresampled($out, $img, 0, 0, (int) (($w - $side) / 2), (int) (($h - $side) / 2), PP_SIZE, PP_SIZE, $side, $side);
    unset($img);

    if (!is_dir(PP_DIR)) {
        @mkdir(PP_DIR, 0775, true);
    }
    $name = bin2hex(random_bytes(16)) . '.jpg';
    $ok = imagejpeg($out, PP_DIR . '/' . $name, 86);
    unset($out);
    if (!$ok) {
        return "The photo couldn't be saved. Please try again.";
    }
    return $name;
}

/**
 * Brightness and sharpness of a picture, measured like the browser does:
 * the centred square, drawn on white at PP_CHECK_SIZE x PP_CHECK_SIZE,
 * grayscale (0.299 R + 0.587 G + 0.114 B). Returns
 * ['brightness' => average 0-255, 'sharpness' => variance of the Laplacian].
 */
function pp_photo_stats(\GdImage $img): array
{
    $n = PP_CHECK_SIZE;
    $w = imagesx($img);
    $h = imagesy($img);
    $side = min($w, $h);
    $small = imagecreatetruecolor($n, $n);
    imagefill($small, 0, 0, imagecolorallocate($small, 255, 255, 255));
    imagealphablending($small, true);
    imagecopyresampled($small, $img, 0, 0, (int) (($w - $side) / 2), (int) (($h - $side) / 2), $n, $n, $side, $side);

    $gray = [];
    $sum = 0.0;
    for ($y = 0; $y < $n; $y++) {
        for ($x = 0; $x < $n; $x++) {
            $c = imagecolorat($small, $x, $y);
            $g = 0.299 * (($c >> 16) & 255) + 0.587 * (($c >> 8) & 255) + 0.114 * ($c & 255);
            $gray[$y * $n + $x] = $g;
            $sum += $g;
        }
    }
    unset($small);
    // Laplacian kernel [0 1 0; 1 -4 1; 0 1 0] over the inner pixels.
    $lsum = 0.0;
    $lsq = 0.0;
    $count = 0;
    for ($y = 1; $y < $n - 1; $y++) {
        for ($x = 1; $x < $n - 1; $x++) {
            $k = $y * $n + $x;
            $lap = $gray[$k - $n] + $gray[$k + $n] + $gray[$k - 1] + $gray[$k + 1] - 4 * $gray[$k];
            $lsum += $lap;
            $lsq += $lap * $lap;
            $count++;
        }
    }
    $mean = $lsum / $count;
    return [
        'brightness' => round($sum / ($n * $n), 1),
        'sharpness'  => round($lsq / $count - $mean * $mean, 1),
    ];
}

/** The message to show when the photo isn't good enough, or null when it is. */
function pp_quality_problem(int $width, int $height, array $stats): ?string
{
    if ($width < PP_MIN_SIDE || $height < PP_MIN_SIDE) {
        return PP_QUALITY_MESSAGES['small'];
    }
    if ($stats['brightness'] < PP_MIN_BRIGHTNESS) {
        return PP_QUALITY_MESSAGES['dark'];
    }
    if ($stats['brightness'] > PP_MAX_BRIGHTNESS) {
        return PP_QUALITY_MESSAGES['bright'];
    }
    if ($stats['sharpness'] < PP_MIN_SHARPNESS) {
        return PP_QUALITY_MESSAGES['blurry'];
    }
    return null;
}

/** Copies an already-stored photo (e.g. the sign-up selfie) to a new file. */
function pp_copy_file(?string $name): ?string
{
    $path = pp_path($name);
    if ($path === null) {
        return null;
    }
    $new = bin2hex(random_bytes(16)) . '.jpg';
    return @copy($path, PP_DIR . '/' . $new) ? $new : null;
}

/** The patient's current photo row, or null when they aren't a patient. */
function pp_patient(mysqli $conn, int $patientId): ?array
{
    $stmt = $conn->prepare(
        "SELECT u.user_id, u.first_name, u.last_name, u.profile_photo_path, u.profile_photo_set_at, u.profile_photo_source,
                s.first_name AS set_first, s.last_name AS set_last, s.role AS set_role
         FROM users u LEFT JOIN users s ON s.user_id = u.profile_photo_set_by
         WHERE u.user_id = ? AND u.role = 'patient' LIMIT 1"
    );
    $stmt->bind_param('i', $patientId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/**
 * Makes $name the patient's photo and deletes the file it replaces. The
 * caller has stored $name already; on failure it is deleted.
 */
function pp_set_photo(mysqli $conn, int $patientId, string $name, int $byId, string $source): bool
{
    if (!isset(PP_SOURCES[$source])) {
        pp_delete_file($name);
        return false;
    }
    $old = pp_patient($conn, $patientId);
    if (!$old) {
        pp_delete_file($name);
        return false;
    }
    $by = $byId > 0 ? $byId : null;
    $stmt = $conn->prepare(
        "UPDATE users SET profile_photo_path = ?, profile_photo_set_at = NOW(), profile_photo_set_by = ?, profile_photo_source = ?
         WHERE user_id = ? AND role = 'patient'"
    );
    $stmt->bind_param('sisi', $name, $by, $source, $patientId);
    $ok = $stmt->execute();
    $stmt->close();
    if (!$ok) {
        pp_delete_file($name);
        return false;
    }
    if ($old['profile_photo_path'] && $old['profile_photo_path'] !== $name) {
        pp_delete_file($old['profile_photo_path']);
    }
    return true;
}

// (No pp_remove_photo: a photo is only ever replaced by a new one -
// pp_set_photo - never removed. Admins and doctors can only view it.)

/** "Dec 5, 2026 · taken at ID approval by Staff A" style details for the pop-up. */
function pp_photo_meta(array $p): array
{
    if (!$p['profile_photo_path']) {
        return ['set_at' => null, 'set_by' => null, 'source' => null];
    }
    $by = trim(($p['set_first'] ?? '') . ' ' . ($p['set_last'] ?? ''));
    if ($by !== '' && ($p['set_role'] ?? '') === 'doctor') {
        $by = 'Dr. ' . $by;
    }
    return [
        'set_at' => $p['profile_photo_set_at'] ? date('M j, Y', strtotime($p['profile_photo_set_at'])) : null,
        'set_by' => $by !== '' ? $by : null,
        'source' => PP_SOURCES[$p['profile_photo_source'] ?? ''] ?? null,
    ];
}

/** Sends one stored photo, or a 404. Never cached. */
function pp_serve(?string $name, string $downloadName = 'photo'): void
{
    $path = pp_path($name);
    if ($path === null) {
        http_response_code(404);
        exit('Photo not found.');
    }
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9_-]/', '', $downloadName) . '.jpg"');
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

// ---------------------------------------------------------------------------
// Photo change requests (patient -> front desk)
// ---------------------------------------------------------------------------

function pp_pending_request(mysqli $conn, int $patientId): ?array
{
    $stmt = $conn->prepare("SELECT * FROM profile_photo_requests WHERE patient_id = ? AND status = 'pending' ORDER BY request_id DESC LIMIT 1");
    $stmt->bind_param('i', $patientId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** The latest request that isn't cancelled (pending, or the last decision). */
function pp_latest_request(mysqli $conn, int $patientId): ?array
{
    $stmt = $conn->prepare("SELECT * FROM profile_photo_requests WHERE patient_id = ? AND status <> 'cancelled' ORDER BY request_id DESC LIMIT 1");
    $stmt->bind_param('i', $patientId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function pp_load_request(mysqli $conn, int $requestId): ?array
{
    $stmt = $conn->prepare("SELECT * FROM profile_photo_requests WHERE request_id = ?");
    $stmt->bind_param('i', $requestId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

/** The patient asks for a new photo. Returns ['ok' => bool, 'error' => string]. */
function pp_request_create(mysqli $conn, int $patientId, ?array $file): array
{
    if (pp_pending_request($conn, $patientId)) {
        return ['ok' => false, 'error' => 'You already have a new photo waiting for review. Cancel it first to send a different one.'];
    }
    $name = pp_store_upload($file, true, 'your');
    if (!is_string($name) || !preg_match('/^[a-f0-9]{32}\.jpg$/', $name)) {
        return ['ok' => false, 'error' => is_string($name) ? $name : 'Take or upload your photo.'];
    }
    $stmt = $conn->prepare("INSERT INTO profile_photo_requests (patient_id, photo_path) VALUES (?, ?)");
    $stmt->bind_param('is', $patientId, $name);
    $ok = $stmt->execute();
    $stmt->close();
    if (!$ok) {
        pp_delete_file($name);
        return ['ok' => false, 'error' => 'Could not send your photo. Please try again.'];
    }
    require_once __DIR__ . '/notifications.php';
    $p = pp_patient($conn, $patientId);
    $who = $p ? trim($p['first_name'] . ' ' . $p['last_name']) : 'A patient';
    $fd = $conn->query("SELECT user_id FROM users WHERE role = 'staff' AND staff_type = 'front_desk' AND is_active = 1");
    while ($fd && ($r = $fd->fetch_row())) {
        create_notification($conn, (int) $r[0], "{$who} asked to change their profile photo - please review it.", 'id-verification.php?tab=photos', 'info');
    }
    return ['ok' => true, 'error' => ''];
}

function pp_request_cancel(mysqli $conn, int $patientId): bool
{
    $req = pp_pending_request($conn, $patientId);
    if (!$req) {
        return false;
    }
    $id = (int) $req['request_id'];
    $stmt = $conn->prepare("UPDATE profile_photo_requests SET status = 'cancelled', photo_path = NULL WHERE request_id = ? AND status = 'pending'");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $done = $stmt->affected_rows === 1;
    $stmt->close();
    if ($done) {
        pp_delete_file($req['photo_path']);
    }
    return $done;
}

/** The front desk approves: the new photo replaces the old one everywhere. */
function pp_request_approve(mysqli $conn, int $requestId, int $staffId): array
{
    $req = pp_load_request($conn, $requestId);
    if (!$req || $req['status'] !== 'pending') {
        return ['ok' => false, 'error' => 'This photo change is no longer waiting for review.'];
    }
    if (pp_path($req['photo_path']) === null) {
        return ['ok' => false, 'error' => 'The new photo file could not be found. Reject it ("Other reason") so the patient can send it again.'];
    }
    $stmt = $conn->prepare("UPDATE profile_photo_requests SET status = 'approved', reviewed_by = ?, reviewed_at = NOW() WHERE request_id = ? AND status = 'pending'");
    $stmt->bind_param('ii', $staffId, $requestId);
    $stmt->execute();
    $done = $stmt->affected_rows === 1;
    $stmt->close();
    if (!$done) {
        return ['ok' => false, 'error' => 'This photo change is no longer waiting for review.'];
    }
    $patientId = (int) $req['patient_id'];
    if (!pp_set_photo($conn, $patientId, $req['photo_path'], $staffId, 'request')) {
        return ['ok' => false, 'error' => 'Could not update the photo. Please try again.'];
    }
    require_once __DIR__ . '/notifications.php';
    create_notification($conn, $patientId, 'Your new profile photo was approved.', 'profile.php', 'success');
    return ['ok' => true, 'error' => '', 'request' => $req];
}

function pp_request_reject(mysqli $conn, int $requestId, int $staffId, string $reasonKey, string $note): array
{
    if (!isset(PP_CHANGE_REJECT_REASONS[$reasonKey])) {
        return ['ok' => false, 'error' => 'Choose a reason.'];
    }
    $note = trim(mb_substr($note, 0, 180));
    if ($reasonKey === 'other' && $note === '') {
        return ['ok' => false, 'error' => 'Type the reason for "Other reason".'];
    }
    $reason = $reasonKey === 'other' ? $note : PP_CHANGE_REJECT_REASONS[$reasonKey] . ($note !== '' ? ' - ' . $note : '');
    $req = pp_load_request($conn, $requestId);
    if (!$req || $req['status'] !== 'pending') {
        return ['ok' => false, 'error' => 'This photo change is no longer waiting for review.'];
    }
    $stmt = $conn->prepare(
        "UPDATE profile_photo_requests SET status = 'rejected', reviewed_by = ?, reviewed_at = NOW(), reject_reason = ?, photo_path = NULL
         WHERE request_id = ? AND status = 'pending'"
    );
    $stmt->bind_param('isi', $staffId, $reason, $requestId);
    $stmt->execute();
    $done = $stmt->affected_rows === 1;
    $stmt->close();
    if (!$done) {
        return ['ok' => false, 'error' => 'This photo change is no longer waiting for review.'];
    }
    // A rejected face photo isn't kept.
    pp_delete_file($req['photo_path']);
    require_once __DIR__ . '/notifications.php';
    create_notification($conn, (int) $req['patient_id'], 'Your new profile photo was not approved: "' . mb_strimwidth($reason, 0, 150, '...') . '". Your current photo is unchanged.', 'profile.php', 'warning');
    return ['ok' => true, 'error' => '', 'request' => $req, 'reason' => $reason];
}

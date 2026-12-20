<?php
// staff/walk-in.php
// Front-desk flow for booking a same-day walk-in appointment for a patient
// who is at the desk now.
//
// REDESIGN (2026-10-15, panel revision): 4 steps with a stepper on top and
// a summary on the right that fills in as the staff goes along -
//   1 Patient          search (name / mobile no.) or register a new adult /
//                      child; a patient who already has an active
//                      appointment can't be picked (one active appointment
//                      per patient) - admit them for that one instead
//   2 Reason for visit the same symptom dropdown as the patient's own Book
//                      Appointment (patient/includes/symptom_picker.php)
//   3 Doctor & time    department tabs - ONLY the departments that fit the
//                      patient: a male patient never gets OB-GYN, a child
//                      (under 18) only gets Pediatrics, an adult never gets
//                      Pediatrics. Doctor cards for today; the next free
//                      time is picked for the staff, who can pick another
//                      free time today instead
//   4 Confirm          then a "Walk-in booked" screen with the reference
//                      no., queue position, QR and a printable slip
// "Confirm Department" is no longer its own step: the department is the tab
// picked on step 3 (the suggested one is opened first).
//
// WORDING: "admit / admitted" is only used for a patient who comes to the
// front desk for an appointment they already have (Patient Admission,
// check-in.php). A walk-in is "booked"; it still goes straight into the
// doctor's queue (checked_in_at = NOW()) because the patient is already here.
//
// Uses $_SESSION['walkin'] for the steps (re-checked against the database
// at every step). Every successful POST redirects to ?step=N, so a refresh
// never submits twice. Nothing changed in the database.
//
// PROFILE PHOTO (2026-12-05, sql/profile_photos_2026-12-05.sql,
// includes/profile_photos.php): once a patient is picked, the "This walk-in"
// summary shows their photo. If they have NONE, the front desk can take one
// with the webcam (the shared camera pop-up, assets/js/photo-capture.js;
// getUserMedia needs localhost or HTTPS) or upload a file,
// with the patient's consent; it is saved straight to the account (source
// walk_in) because staff take it in person. If the patient HAS a photo, the
// front desk can take a NEW one with the patient present (camera only, no
// file upload, source staff); the old file is deleted when the new one is
// saved. Nobody can remove a photo without replacing it, and admins /
// doctors can only view it (2026-12-05 revision).
//
// PHILHEALTH (2026-12-20, sql/philhealth_membership_2026-12-20.sql): a new
// patient (adult or child) gets one of the three PhilHealth answers -
// has a number / member without the number on hand / not a member yet. Only
// "has a number" asks for the 12 digits, with an optional "I saw the card or
// MDR" tick that saves it as verified. An older record with no answer and
// no number is asked once, in "Complete <name>'s details". A number already
// on file is never changed here (Patient Admission's "Correct number" does).

require_once '../includes/auth_guard.php';
require_role('staff');
require_staff_type('front_desk');
require_once '../config/db.php';
require_once '../patient/includes/symptom_picker.php';
require_once '../includes/family.php';
require_once '../includes/schedule_resolver.php';
require_once '../includes/slot_grid.php';
require_once '../includes/notifications.php';
require_once '../includes/csrf.php';
require_once '../includes/reference_number.php';
require_once '../includes/no_show_policy.php';
require_once '../includes/address.php';
require_once '../includes/input_rules.php';
require_once '../includes/profile_photos.php';
require_once '../includes/audit_log.php';
require_once '../includes/philhealth.php'; // PhilHealth answer + number (2026-12-20)

// Walk-ins only go to departments that take outpatient bookings - the same
// rule as patient booking (bookable_departments() / is_outpatient_bookable*(),
// includes/slot_grid.php: departments.is_active = 1). Surgery doesn't: it is
// scheduled by the doctor (Doctor > Surgery Schedule). 2026-12-07.
const WI_NOT_BOOKABLE = "Surgery is scheduled by the doctor and can't be booked as a walk-in. Book the patient with a department doctor first.";
const WI_NEEDS_REFERRAL = "This needs a doctor's referral for surgery. Book the patient with a department doctor first.";

const WI_PRIORITY = ['regular' => 'Regular', 'senior' => 'Senior Citizen', 'pwd' => 'PWD', 'ip' => 'Indigenous Peoples (IP)'];
const WI_LEAVE = ['emergency_leave' => 'Emergency leave', 'training' => 'Training', 'meeting' => 'Meeting', 'unavailable' => 'Unavailable'];
const WI_COLORS = ['var(--gm-primary-700)', 'var(--gm-blue)', 'var(--gm-red)', 'var(--gm-purple)', 'var(--gm-red)', 'var(--gm-primary)', 'var(--gm-green)', 'var(--gm-amber-700)', 'var(--gm-purple-700)', 'var(--gm-red-700)'];
const WI_DOWNSTREAM = [
    'symptom_keys',
    'symptom_details',
    'patient_notes',
    'symptom_description',
    'recommended_department',
    'recommendation_rationale',
    'department_override',
    'confirmed_department',
    'doctor_id',
    'doctor_name',
    'slot_start',
    'slot_end'
];

$walkin_field_errors = [];

// ------------------------------------------------------------------
// Helpers
// ------------------------------------------------------------------

/** The walk-in patient's record (+ parent for a child), or null. */
function walkin_patient_info(mysqli $conn, $patientId): ?array
{
    if (!$patientId) {
        return null;
    }
    $pid = (int) $patientId;
    $stmt = $conn->prepare(
        "SELECT u.user_id, u.first_name, u.middle_name, u.last_name, u.sex, u.birthdate, u.phone_number, u.email,
                u.account_status, u.priority_type, u.guardian_id, u.guardian_relationship,
                g.first_name AS g_first, g.last_name AS g_last, g.phone_number AS g_phone
         FROM users u LEFT JOIN users g ON g.user_id = u.guardian_id
         WHERE u.user_id = ? AND u.role = 'patient'"
    );
    $stmt->bind_param('i', $pid);
    $stmt->execute();
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$r) {
        return null;
    }
    $r['name'] = trim($r['first_name'] . ' ' . $r['last_name']);
    $r['is_child'] = !empty($r['guardian_id']) || family_is_minor($r['birthdate']);
    $r['guardian_name'] = $r['g_first'] ? trim($r['g_first'] . ' ' . $r['g_last']) : null;
    $r['sex_l'] = strtolower((string) $r['sex']);
    return $r;
}

/** Departments that fit the patient: male -> no OB-GYN; child -> Pediatrics only; adult -> no Pediatrics. */
function walkin_allowed_departments(array $all, ?array $p): array
{
    if (!$p) {
        return $all;
    }
    $ageKnown = family_age($p['birthdate']) !== null || !empty($p['guardian_id']);
    return array_values(array_filter($all, function ($d) use ($p, $ageKnown) {
        $n = $d['department_name'];
        if ($n === 'OB-GYN' && $p['sex_l'] === 'male') {
            return false;
        }
        if (!$ageKnown) {
            return true;
        }
        return $p['is_child'] ? $n === 'Pediatrics' : $n !== 'Pediatrics';
    }));
}

/** The patient's active (pending / confirmed) appointment, if any. */
function walkin_active_appointment(mysqli $conn, int $patientId): ?array
{
    $stmt = $conn->prepare(
        "SELECT a.appointment_id, a.created_at, a.slot_start, dep.department_name, u.first_name AS doc_first, u.last_name AS doc_last
         FROM appointments a
         JOIN departments dep ON dep.department_id = a.department_id
         JOIN users u ON u.user_id = a.doctor_id
         WHERE a.patient_id = ? AND a.status IN ('pending', 'confirmed')
         ORDER BY a.slot_start LIMIT 1"
    );
    $stmt->bind_param('i', $patientId);
    $stmt->execute();
    $r = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $r ?: null;
}

/** "today at 2:00 PM with Dr. Ana Reyes (Internal Medicine)" */
function walkin_active_when(array $a): string
{
    $when = date('Y-m-d', strtotime($a['slot_start'])) === date('Y-m-d')
        ? 'today at ' . date('g:i A', strtotime($a['slot_start']))
        : 'on ' . date('M j, Y \a\t g:i A', strtotime($a['slot_start']));
    return "{$when} with Dr. " . trim($a['doc_first'] . ' ' . $a['doc_last']) . " ({$a['department_name']})";
}

/** One line about an active appointment. */
function walkin_active_text(array $a, string $who): string
{
    return "{$who} already has an appointment " . walkin_active_when($a) . ".";
}

/** Initials for an avatar. */
function walkin_initials(string $first, string $last): string
{
    return strtoupper(mb_substr(trim($first), 0, 1) . mb_substr(preg_replace('/^.*\s/', '', trim($last)), 0, 1));
}

/** Escaped text with the search words highlighted. */
function walkin_mark(string $text, string $q): string
{
    $out = htmlspecialchars($text);
    foreach (array_filter(preg_split('/\s+/', trim($q))) as $w) {
        $w = htmlspecialchars($w);
        if (mb_strlen($w) >= 2) {
            $out = preg_replace('/(' . preg_quote($w, '/') . ')(?![^<]*>)/iu', '<mark>$1</mark>', $out);
        }
    }
    return $out;
}

/**
 * A doctor's day today for walk-ins: status, hours, booked / max, how many
 * are waiting now, and every time slot left today (free or taken).
 */
function walkin_doctor_today(mysqli $conn, array $doc, int $duration): array
{
    $today = date('Y-m-d');
    $s = resolve_effective_schedule($conn, (int) $doc['user_id'], $today);
    $out = [
        'id' => (int) $doc['user_id'],
        'name' => trim($doc['first_name'] . ' ' . $doc['last_name']),
        'initials' => walkin_initials($doc['first_name'], $doc['last_name']),
        'color' => WI_COLORS[(int) $doc['user_id'] % count(WI_COLORS)],
        'sched' => $s,
        'hours' => $s['start'] && $s['end'] ? date('g:i A', strtotime($s['start'])) . ' – ' . date('g:i A', strtotime($s['end'])) : '',
        'duration' => $duration,
        'booked' => 0,
        'max' => (int) ($s['max_patients'] ?? 0),
        'waiting' => 0,
        'slots' => [],
        'next_free' => null,
        'bookable' => false,
        'state' => 'off',
        'next_in' => null,
    ];

    if (!$s['on_duty']) {
        $out['state'] = $s['calendar_status'] === 'leave' ? 'leave' : 'off';
        for ($i = 1; $i <= 30; $i++) {
            $d = date('Y-m-d', strtotime("+$i days"));
            $n = resolve_effective_schedule($conn, (int) $doc['user_id'], $d);
            if ($n['on_duty']) {
                $out['next_in'] = date('D M j', strtotime($d)) . ($n['start'] ? ', ' . date('g:i A', strtotime($n['start'])) : '');
                break;
            }
        }
        return $out;
    }

    $stmt = $conn->prepare(
        "SELECT slot_start, status, checked_in_at FROM appointments
         WHERE doctor_id = ? AND status IN ('pending', 'confirmed', 'completed')
           AND slot_start >= ? AND slot_start < DATE_ADD(?, INTERVAL 1 DAY)"
    );
    $start = $today . ' 00:00:00';
    $stmt->bind_param('iss', $out['id'], $start, $today);
    $stmt->execute();
    $taken = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $taken[$r['slot_start']] = true;
        $out['booked']++;
        if ($r['checked_in_at'] && $r['status'] !== 'completed') {
            $out['waiting']++;
        }
    }
    $stmt->close();

    foreach (get_clinic_time_slots($duration, $s['start'], $s['end']) as $t) {
        $c = $today . ' ' . $t;
        if (strtotime($c) < time()) {
            continue;
        }
        $free = !isset($taken[$c]);
        $out['slots'][] = ['t' => $c, 'free' => $free];
        if ($free && $out['next_free'] === null) {
            $out['next_free'] = $c;
        }
    }

    $full = $out['max'] > 0 && $out['booked'] >= $out['max'];
    if ($full) {
        $out['state'] = 'full';
    } elseif ($out['next_free'] === null) {
        $out['state'] = 'done';
    } else {
        $out['bookable'] = true;
        $now = date('H:i:s');
        $out['state'] = $now < $s['start'] ? 'later' : ($s['calendar_status'] === 'half_day' ? 'half' : 'in');
    }
    return $out;
}

/** Place in the doctor's queue today (priority lanes first, then time arrived), or null. */
function walkin_queue_position(mysqli $conn, int $appointmentId, int $doctorId): ?int
{
    $stmt = $conn->prepare(
        "SELECT a.appointment_id FROM appointments a JOIN users u ON u.user_id = a.patient_id
         WHERE a.doctor_id = ? AND DATE(a.slot_start) = CURDATE() AND a.checked_in_at IS NOT NULL
           AND a.status IN ('pending', 'confirmed')
         ORDER BY (u.priority_type != 'regular') DESC, a.checked_in_at ASC, a.appointment_id ASC"
    );
    $stmt->bind_param('i', $doctorId);
    $stmt->execute();
    $i = 0;
    $pos = null;
    foreach ($stmt->get_result()->fetch_all(MYSQLI_NUM) as $r) {
        $i++;
        if ((int) $r[0] === $appointmentId) {
            $pos = $i;
            break;
        }
    }
    $stmt->close();
    return $pos;
}

/**
 * The PhilHealth part of a posted form: [answer, 12 digits or null, saw the
 * card / MDR, field errors]. Nothing is saved here.
 */
function walkin_read_ph(): array
{
    $m = ph_membership_posted($_POST['ph_membership'] ?? '');
    if ($m === '') {
        return ['', null, false, ['ph_membership' => PH_MEMBERSHIP_ERROR]];
    }
    if ($m !== 'has_pin') {
        return [$m, null, false, []];
    }
    $typed = trim((string) ($_POST['philhealth_id'] ?? ''));
    if (!ph_valid($typed) || !preg_match('/^[\d\s-]+$/', $typed)) {
        return [$m, null, false, ['philhealth_id' => 'Type the 12-digit PhilHealth number exactly as printed on the card or MDR.']];
    }
    return [$m, ph_digits($typed), !empty($_POST['ph_seen']), []];
}

/**
 * Saves a walk-in's PhilHealth answer (and number) on a patient record. A
 * number already on file is kept as it is.
 */
function walkin_save_ph(mysqli $conn, int $patientId, string $m, ?string $pin, bool $seen, int $staffId): void
{
    $st = $conn->prepare("SELECT first_name, last_name, philhealth_id FROM users WHERE user_id = ? AND role = 'patient'");
    $st->bind_param('i', $patientId);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$row || ph_valid($row['philhealth_id'])) {
        return;
    }
    if ($m === 'has_pin' && $pin !== null) {
        $status = $seen ? 'verified' : 'not_verified';
        $by = $seen ? $staffId : null;
        $st = $conn->prepare(
            "UPDATE users SET philhealth_id = ?, philhealth_status = ?, philhealth_verified_by = ?,
                    philhealth_verified_at = IF(? = 'verified', NOW(), NULL), philhealth_membership = 'has_pin'
             WHERE user_id = ?"
        );
        $st->bind_param('ssisi', $pin, $status, $by, $status, $patientId);
        $st->execute();
        $st->close();
        $who = trim($row['first_name'] . ' ' . $row['last_name']);
        write_audit_log($conn, $staffId, 'staff', $seen ? 'philhealth_verified' : 'philhealth_number_added', 'accounts', "Walk-in: PhilHealth number " . ph_mask($pin) . " of {$who} saved" . ($seen ? ' and verified against the card / MDR.' : ' (not verified yet).'), $patientId);
        return;
    }
    ph_set_membership($conn, $patientId, $m);
}

function walkin_go(string $step, array $extra = []): void
{
    header('Location: walk-in.php?' . http_build_query(['step' => $step] + $extra));
    exit;
}

// ------------------------------------------------------------------
// Mobile number lookup while typing (new patient form): who is already on
// file with this number. Front desk only (guards above), read only.
// ------------------------------------------------------------------
if (($_GET['lookup'] ?? '') === 'phone') {
    header('Content-Type: application/json');
    $phone = phone_normalize($_GET['phone'] ?? '');
    if ($phone === null) {
        echo json_encode(['state' => 'invalid']);
        exit;
    }
    $st = $conn->prepare("SELECT user_id, first_name, last_name, role, account_status, birthdate, guardian_id FROM users WHERE phone_number = ? LIMIT 1");
    $st->bind_param('s', $phone);
    $st->execute();
    $u = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$u) {
        echo json_encode(['state' => 'none']);
    } elseif ($u['role'] !== 'patient') {
        echo json_encode(['state' => 'staff']);
    } else {
        $kids = array_map(fn($c) => trim($c['first_name'] . ' ' . $c['last_name']) . (family_age($c['birthdate']) !== null ? ' (' . family_age($c['birthdate']) . ')' : ''), array_values(family_children($conn, (int) $u['user_id'])));
        echo json_encode([
            'state' => 'found',
            'id' => (int) $u['user_id'],
            'name' => trim($u['first_name'] . ' ' . $u['last_name']),
            'kind' => $u['account_status'] === 'active' ? 'Online account' : 'Walk-in record',
            'minor' => !empty($u['guardian_id']) || family_is_minor($u['birthdate']),
            'children' => $kids,
        ]);
    }
    exit;
}

// Auto-enforce the no-show policy here too, so a slot freed by a late
// patient shows as free (idempotent, see includes/no_show_policy.php).
run_no_show_sweep($conn);

$current_page = 'walk-in';

// Fresh start: no step in the URL and not a POST.
if (!isset($_GET['step']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    unset($_SESSION['walkin'], $_SESSION['walkin_done'], $_SESSION['walkin_prefer']);
}
if (!isset($_SESSION['walkin'])) {
    $_SESSION['walkin'] = [];
}
$walkin = &$_SESSION['walkin'];
$errors = [];

// walk-in.php?doctor_id=N[&date=Y-m-d] - from Doctor Availability's View day
// panel (2026-12-07). A doctor whose department takes no walk-ins (a surgeon)
// gets the message instead of a booking. A bookable doctor, for today, is
// remembered (walkin_prefer) and picked in step 3 once the patient and the
// reason are in - if that doctor's department fits the patient. Walk-ins are
// booked for the same day, so another date only gets a note.
if (ctype_digit((string) ($_GET['doctor_id'] ?? ''))) {
    $urlDoctorId = (int) $_GET['doctor_id'];
    $urlDeptId = get_doctor_department_id($conn, $urlDoctorId);
    if ($urlDeptId !== null && !is_outpatient_bookable($conn, $urlDeptId)) {
        $errors[] = WI_NOT_BOOKABLE;
    } elseif ($urlDeptId !== null && is_outpatient_bookable_doctor($conn, $urlDoctorId)) {
        $urlDate = (string) ($_GET['date'] ?? date('Y-m-d'));
        $pst = $conn->prepare("SELECT u.first_name, u.last_name, d.department_name FROM users u JOIN departments d ON d.department_id = u.department_id WHERE u.user_id = ?");
        $pst->bind_param('i', $urlDoctorId);
        $pst->execute();
        $pdoc = $pst->get_result()->fetch_assoc();
        $pst->close();
        $pname = 'Dr. ' . trim($pdoc['first_name'] . ' ' . $pdoc['last_name']);
        if ($urlDate === date('Y-m-d')) {
            $_SESSION['walkin_prefer'] = ['doctor_id' => $urlDoctorId, 'name' => $pname, 'dept' => $pdoc['department_name']];
            $_SESSION['walkin_note'] = ['ok', "Booking a walk-in with {$pname} ({$pdoc['department_name']}) today. Pick the patient first."];
        } else {
            $_SESSION['walkin_note'] = ['bad', 'Walk-ins are booked for today only. For another day the patient books online, or come back on that day.'];
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf('walk-in.php');
}

$step = (string) ($_GET['step'] ?? '1');
if (!in_array($step, ['1', '2', '3', '4', 'done'], true)) {
    $step = '1';
}
$action = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['action'] ?? '') : '';
$new_form = in_array($_GET['new'] ?? '', ['adult', 'child'], true) ? $_GET['new'] : null;

/** Put this patient on the walk-in (a different patient clears everything after step 1). */
$setPatient = function (int $id, string $name, array $flags = []) use (&$walkin) {
    if ((int) ($walkin['patient_id'] ?? 0) !== $id) {
        foreach (WI_DOWNSTREAM as $k) {
            unset($walkin[$k]);
        }
    }
    $walkin['patient_id'] = $id;
    $walkin['patient_name'] = $name;
    $walkin['patient_is_new'] = !empty($flags['new']);
    $walkin['patient_linked_existing'] = !empty($flags['linked']);
};

// ============================================================
// STEP 1a: pick an existing patient
// ============================================================
if ($action === 'select_existing_patient') {
    $p = walkin_patient_info($conn, (int) ($_POST['patient_id'] ?? 0));
    if (!$p) {
        $errors[] = "That patient could not be found. Please search again.";
        $step = '1';
    } elseif ($act = walkin_active_appointment($conn, (int) $p['user_id'])) {
        $errors[] = walkin_active_text($act, $p['name']) . " A patient can only have one active appointment - admit them for that one in Patient Admission, or cancel it first if this visit is unrelated.";
        $step = '1';
    } else {
        $setPatient((int) $p['user_id'], $p['name']);
        walkin_go('2');
    }
}

// ============================================================
// STEP 1b: register a new walk-in patient (adult, or child under a parent)
// ============================================================
if ($action === 'register_walkin_patient') {
    $first_name = trim($_POST['first_name'] ?? '');
    $middle_name = trim($_POST['middle_name'] ?? '');
    $last_name = trim($_POST['last_name'] ?? '');
    $phone_number = trim($_POST['phone_number'] ?? '');
    $sex = trim($_POST['sex'] ?? '');
    $email = mb_substr(trim($_POST['email'] ?? ''), 0, 150);
    $birthdate = trim($_POST['birthdate'] ?? '');
    $middle_value = $middle_name !== '' ? mb_substr($middle_name, 0, 50) : null;
    // Address: same PSGC picker and rules as Create Account (includes/address.php).
    $walkinAddress = address_from_request($_POST);
    $walkinAddressErrors = address_errors($walkinAddress['parts']);

    // Priority lane: staff are face to face with the patient, so they check
    // the Senior Citizen / PWD / IP ID here.
    $priority_type = trim($_POST['priority_type'] ?? 'regular');
    if (!isset(WI_PRIORITY[$priority_type])) {
        $priority_type = 'regular';
    }

    // Child (under 18): own record with no phone / email, linked to a parent
    // or guardian who is already a patient on file (found by mobile no.).
    $is_minor = !empty($_POST['is_minor']);
    $new_form = $is_minor ? 'child' : 'adult';
    $guardian_phone = (string) (phone_normalize($_POST['guardian_phone'] ?? '') ?? trim($_POST['guardian_phone'] ?? ''));
    $guardian_relationship = trim($_POST['guardian_relationship'] ?? '');
    // PhilHealth answer (2026-12-20): required; the number only for "has a number".
    [$phAns, $phPin, $phSeen, $phErrs] = walkin_read_ph();
    // Per field too, so each name box can show its own message (2026-12-12).
    $nameErrs = array_filter([
        'first_name' => name_error($first_name, 'First name'),
        'middle_name' => name_error($middle_name, 'Middle name', false),
        'last_name' => name_error($last_name, 'Last name'),
    ]);
    $nameProblem = $nameErrs ? reset($nameErrs) : null;

    if ($is_minor) {
        $guardian = null;
        if (phone_normalize($guardian_phone) !== null) {
            $gst = $conn->prepare("SELECT user_id, first_name, last_name, birthdate, address, address_street, address_barangay, address_city, address_province, address_region, address_postal_code, address_psgc_code FROM users WHERE phone_number = ? AND role = 'patient' AND guardian_id IS NULL");
            $gst->bind_param('s', $guardian_phone);
            $gst->execute();
            $guardian = $gst->get_result()->fetch_assoc();
            $gst->close();
        }
        $childBirthError = validate_child_birthdate($birthdate);

        if ($nameProblem) {
            $errors[] = $nameProblem;
            $walkin_field_errors += $nameErrs;
        } elseif (!in_array($sex, ['male', 'female'], true)) {
            $errors[] = $walkin_field_errors['sex'] = "Please select the child's sex.";
        } elseif ($childBirthError) {
            $errors[] = $walkin_field_errors['birthdate'] = $childBirthError;
        } elseif (!in_array($guardian_relationship, FAMILY_RELATIONSHIPS, true)) {
            $errors[] = $walkin_field_errors['guardian_relationship'] = "Please select how the child is related to the parent / guardian.";
        } elseif (!$guardian) {
            $errors[] = $walkin_field_errors['guardian_phone'] = "No adult patient has that mobile number. Register the parent or guardian first (New patient → Adult), then add the child.";
        } elseif (family_is_minor($guardian['birthdate'])) {
            $errors[] = $walkin_field_errors['guardian_phone'] = "The parent / guardian must be 18 or older.";
        } elseif ($phErrs) {
            $errors[] = reset($phErrs);
            $walkin_field_errors += $phErrs;
        } elseif ($phPin !== null && ph_taken($conn, $phPin)) {
            $errors[] = $walkin_field_errors['philhealth_id'] = 'That PhilHealth number is already on another patient record. Check the card or MDR again.';
        } else {
            // Same child already on file under this parent? Use that record.
            $dup = $conn->prepare("SELECT user_id FROM users WHERE guardian_id = ? AND first_name = ? AND last_name = ? AND birthdate = ? LIMIT 1");
            $dup->bind_param('isss', $guardian['user_id'], $first_name, $last_name, $birthdate);
            $dup->execute();
            $dupId = (int) ($dup->get_result()->fetch_row()[0] ?? 0);
            $dup->close();

            if ($dupId > 0) {
                $childId = $dupId;
                $flags = ['linked' => true];
            } else {
                $cst = $conn->prepare(
                    "INSERT INTO users (first_name, middle_name, last_name, phone_number, email, sex, birthdate, role, account_status, status, priority_type,
                                        guardian_id, guardian_relationship,
                                        address, address_street, address_barangay, address_city, address_province, address_region, address_postal_code, address_psgc_code)
                     VALUES (?, ?, ?, NULL, NULL, ?, ?, 'patient', 'guest', 'active', 'regular', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $cst->bind_param(
                    'sssssisssssssss',
                    $first_name,
                    $middle_value,
                    $last_name,
                    $sex,
                    $birthdate,
                    $guardian['user_id'],
                    $guardian_relationship,
                    $guardian['address'],
                    $guardian['address_street'],
                    $guardian['address_barangay'],
                    $guardian['address_city'],
                    $guardian['address_province'],
                    $guardian['address_region'],
                    $guardian['address_postal_code'],
                    $guardian['address_psgc_code']
                );
                $cst->execute();
                $childId = $cst->insert_id;
                $cst->close();
                $flags = ['new' => true];
            }
            if ($dupId > 0 && ($act = walkin_active_appointment($conn, $childId))) {
                $errors[] = walkin_active_text($act, trim($first_name . ' ' . $last_name)) . " Admit them for that one in Patient Admission, or cancel it first.";
            } else {
                walkin_save_ph($conn, (int) $childId, $phAns, $phPin, $phSeen, (int) $_SESSION['user_id']);
                $setPatient($childId, trim($first_name . ' ' . $last_name), $flags);
                walkin_go('2');
            }
        }
    } elseif ($first_name === '' || $last_name === '' || $phone_number === '') {
        $errors[] = "First name, last name, and mobile number are required.";
        $walkin_field_errors += array_filter([
            'first_name' => $first_name === '' ? 'First name is required.' : null,
            'last_name' => $last_name === '' ? 'Last name is required.' : null,
            'phone_number' => $phone_number === '' ? 'Mobile number is required.' : null,
        ]);
    } elseif ($nameProblem) {
        $errors[] = $nameProblem;
        $walkin_field_errors += $nameErrs;
    } elseif (!in_array($sex, ['male', 'female'], true)) {
        $errors[] = $walkin_field_errors['sex'] = "Please select the patient's sex.";
    } elseif ($adultBirthError = validate_adult_birthdate($birthdate, 'walkin')) {
        $errors[] = $walkin_field_errors['birthdate'] = $adultBirthError;
    } elseif (phone_normalize($phone_number) === null) {
        // Saved as +639XXXXXXXXX so it matches when the patient signs up later.
        $errors[] = phone_error($phone_number);
        $walkin_field_errors['phone_number'] = phone_error($phone_number);
    } elseif ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = $walkin_field_errors['email'] = "Enter the patient's email address (e.g. juan@example.com).";
    } elseif ($phErrs) {
        $errors[] = reset($phErrs);
        $walkin_field_errors += $phErrs;
    } else {
        $phone_number = phone_normalize($phone_number);
        // phone_number is UNIQUE: a number that already belongs to a patient
        // uses that record; one that belongs to a staff account is refused.
        $stmt = $conn->prepare("SELECT user_id, first_name, last_name, role, email, address FROM users WHERE phone_number = ?");
        $stmt->bind_param("s", $phone_number);
        $stmt->execute();
        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $emailOwner = $conn->prepare("SELECT user_id FROM users WHERE email = ? LIMIT 1");
        $emailOwner->bind_param('s', $email);
        $emailOwner->execute();
        $emailOwnerId = (int) ($emailOwner->get_result()->fetch_row()[0] ?? 0);
        $emailOwner->close();
        $emailTaken = $emailOwnerId > 0 && (!$existing || $emailOwnerId !== (int) $existing['user_id']);

        $phTaken = $phPin !== null && ph_taken($conn, $phPin, $existing ? (int) $existing['user_id'] : 0);
        if ($existing && $existing['role'] !== 'patient') {
            $errors[] = $walkin_field_errors['phone_number'] = "This mobile number belongs to a staff account. Please check the number and try again.";
        } elseif ($phTaken) {
            $errors[] = $walkin_field_errors['philhealth_id'] = 'That PhilHealth number is already on another patient record. Check the card or MDR again.';
        } elseif ($existing) {
            if ($act = walkin_active_appointment($conn, (int) $existing['user_id'])) {
                $errors[] = walkin_active_text($act, trim($existing['first_name'] . ' ' . $existing['last_name'])) . " Admit them for that one in Patient Admission, or cancel it first.";
            } else {
                // Fill in what an older record is missing; nothing on file is changed.
                $fill = $conn->prepare("UPDATE users SET sex = ? WHERE user_id = ? AND (sex IS NULL OR sex = '')");
                $fill->bind_param('si', $sex, $existing['user_id']);
                $fill->execute();
                $fill->close();
                if (trim((string) $existing['email']) === '' && !$emailTaken) {
                    $fill = $conn->prepare("UPDATE users SET email = ? WHERE user_id = ? AND (email IS NULL OR email = '')");
                    $fill->bind_param('si', $email, $existing['user_id']);
                    $fill->execute();
                    $fill->close();
                }
                if (trim((string) $existing['address']) === '' && !$walkinAddressErrors) {
                    $addrCols = address_columns($walkinAddress);
                    $fill = $conn->prepare("UPDATE users SET " . implode(', ', array_map(fn($c) => "{$c} = ?", array_keys($addrCols))) . " WHERE user_id = ?");
                    $vals = array_merge(array_values($addrCols), [(int) $existing['user_id']]);
                    $fill->bind_param(str_repeat('s', count($addrCols)) . 'i', ...$vals);
                    $fill->execute();
                    $fill->close();
                }
                walkin_save_ph($conn, (int) $existing['user_id'], $phAns, $phPin, $phSeen, (int) $_SESSION['user_id']);
                $setPatient((int) $existing['user_id'], trim($existing['first_name'] . ' ' . $existing['last_name']), ['linked' => true]);
                walkin_go('2');
            }
        } elseif ($emailTaken) {
            $errors[] = $walkin_field_errors['email'] = "That email address is already used by another account.";
        } elseif ($walkinAddressErrors) {
            foreach ($walkinAddressErrors as $field => $message) {
                if ($field === 'summary') {
                    $errors[] = $message;
                    continue;
                }
                $walkin_field_errors[$field] = $message;
                if ($message !== 'Required.') {
                    $errors[] = $message;
                }
            }
            if (!$errors) {
                $errors[] = "Enter the patient's complete address.";
            }
        } else {
            // A hospital record only (account_status 'guest'). The patient can
            // sign up later with this same mobile number (register.php links it).
            $addrCols = address_columns($walkinAddress);
            $stmt = $conn->prepare("
                INSERT INTO users (first_name, middle_name, last_name, phone_number, email, sex, birthdate, role, account_status, status, priority_type,
                                   " . implode(', ', array_keys($addrCols)) . ")
                VALUES (?, ?, ?, ?, ?, ?, ?, 'patient', 'guest', 'active', ?, " . implode(', ', array_fill(0, count($addrCols), '?')) . ")
            ");
            $insertVals = array_merge([$first_name, $middle_value, $last_name, $phone_number, $email, $sex, $birthdate, $priority_type], array_values($addrCols));
            $stmt->bind_param(str_repeat('s', count($insertVals)), ...$insertVals);
            $stmt->execute();
            $newId = $stmt->insert_id;
            $stmt->close();
            walkin_save_ph($conn, (int) $newId, $phAns, $phPin, $phSeen, (int) $_SESSION['user_id']);
            $setPatient($newId, trim($first_name . ' ' . $last_name), ['new' => true]);
            walkin_go('2');
        }
    }
    $step = '1';
}

$patient = walkin_patient_info($conn, $walkin['patient_id'] ?? null);
if (!$patient && isset($walkin['patient_id'])) {
    $walkin = [];
}
$patient_identified = (bool) $patient;

// ============================================================
// Sex, email and address are required: an older record missing any of
// them gets them here (step 1) before the visit continues.
// ============================================================
$walkin_missing = ['sex' => false, 'email' => false, 'address' => false, 'philhealth' => false];
$readMissing = function () use ($conn, &$walkin): array {
    $st = $conn->prepare("SELECT sex, email, address, guardian_id, philhealth_id, philhealth_membership FROM users WHERE user_id = ?");
    $st->bind_param('i', $walkin['patient_id']);
    $st->execute();
    $r = $st->get_result()->fetch_assoc() ?: [];
    $st->close();
    return [
        'sex' => !in_array(strtolower((string) ($r['sex'] ?? '')), ['male', 'female'], true),
        'email' => trim((string) ($r['email'] ?? '')) === '' && empty($r['guardian_id']),
        'address' => trim((string) ($r['address'] ?? '')) === '',
        // PhilHealth answer (2026-12-20): asked once when there is no answer and no number.
        'philhealth' => $r ? ph_membership($r) === null : false,
    ];
};
if ($patient_identified) {
    $walkin_missing = $readMissing();
    if ($action === 'set_patient_details') {
        $sets = [];
        $vals = [];
        if ($walkin_missing['sex']) {
            $newSex = trim($_POST['sex'] ?? '');
            if (in_array($newSex, ['male', 'female'], true)) {
                $sets[] = 'sex = ?';
                $vals[] = $newSex;
            } else {
                $errors[] = $walkin_field_errors['sex'] = "Please select the patient's sex.";
            }
        }
        if ($walkin_missing['email']) {
            $newEmail = mb_substr(trim($_POST['email'] ?? ''), 0, 150);
            if ($newEmail === '' || !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
                $errors[] = $walkin_field_errors['email'] = "Enter the patient's email address (e.g. juan@example.com).";
            } else {
                $dup = $conn->prepare("SELECT 1 FROM users WHERE email = ? AND user_id <> ? LIMIT 1");
                $dup->bind_param('si', $newEmail, $walkin['patient_id']);
                $dup->execute();
                if ($dup->get_result()->fetch_row()) {
                    $errors[] = $walkin_field_errors['email'] = "That email address is already used by another account.";
                } else {
                    $sets[] = 'email = ?';
                    $vals[] = $newEmail;
                }
                $dup->close();
            }
        }
        if ($walkin_missing['address']) {
            $newAddress = address_from_request($_POST);
            $addrErr = address_errors($newAddress['parts']);
            if ($addrErr) {
                foreach ($addrErr as $field => $message) {
                    if ($field === 'summary') {
                        $errors[] = $message;
                        continue;
                    }
                    $walkin_field_errors[$field] = $message;
                }
                if (!isset($addrErr['summary'])) {
                    $errors[] = "Enter the patient's complete address.";
                }
            } else {
                foreach (address_columns($newAddress) as $col => $v) {
                    $sets[] = "{$col} = ?";
                    $vals[] = $v;
                }
            }
        }
        $phNew = null;
        if ($walkin_missing['philhealth']) {
            [$phAns, $phPin, $phSeen, $phErrs] = walkin_read_ph();
            if ($phErrs) {
                $errors[] = reset($phErrs);
                $walkin_field_errors += $phErrs;
            } elseif ($phPin !== null && ph_taken($conn, $phPin, (int) $walkin['patient_id'])) {
                $errors[] = $walkin_field_errors['philhealth_id'] = 'That PhilHealth number is already on another patient record. Check the card or MDR again.';
            } else {
                $phNew = [$phAns, $phPin, $phSeen];
            }
        }
        if (!$errors && $phNew) {
            walkin_save_ph($conn, (int) $walkin['patient_id'], $phNew[0], $phNew[1], $phNew[2], (int) $_SESSION['user_id']);
        }
        if (!$errors && $sets) {
            $vals[] = (int) $walkin['patient_id'];
            $up = $conn->prepare("UPDATE users SET " . implode(', ', $sets) . " WHERE user_id = ? AND role = 'patient'");
            $up->bind_param(str_repeat('s', count($vals) - 1) . 'i', ...$vals);
            $up->execute();
            $up->close();
        }
        if (!$errors) {
            walkin_go('2');
        }
        $step = '1';
    }
}
$details_missing = in_array(true, $walkin_missing, true);

// Where the staff may be: each step needs the ones before it.
if ($step !== 'done') {
    if (!$patient_identified || $details_missing) {
        if (in_array($action, ['submit_symptoms', 'select_slot', 'confirm_booking'], true)) {
            $errors[] = $patient_identified ? "Complete the patient's details first." : "Pick the patient first.";
            $action = '';
        }
        $step = '1';
    } elseif ($step === '4' && !isset($walkin['slot_start'])) {
        $step = isset($walkin['symptom_description']) ? '3' : '2';
    } elseif ($step === '3' && !isset($walkin['symptom_description'])) {
        $step = '2';
    }
}

$all_departments = bookable_departments($conn); // bookable only - never Surgery (same rule as patient booking)
$allowed_departments = walkin_allowed_departments($all_departments, $patient);
$allowed_names = array_column($allowed_departments, 'department_name');

// ============================================================
// Profile photo (2026-12-05): add one, or take a new one with the patient here
// ============================================================
if ($action === 'walkin_add_photo') {
    $back = in_array($_POST['back_step'] ?? '', ['1', '2', '3', '4'], true) ? $_POST['back_step'] : '2';
    $photoPatient = (int) ($walkin['patient_id'] ?? 0);
    $current = $photoPatient > 0 ? pp_patient($conn, $photoPatient) : null;
    if (!$current) {
        $_SESSION['wi_photo_flash'] = ['type' => 'error', 'message' => 'Pick the patient first.'];
    } elseif ($current['profile_photo_path'] && empty($_POST['photo_present'])) {
        $_SESSION['wi_photo_flash'] = ['type' => 'error', 'message' => 'A new photo can only be taken with the patient here at the desk - tick that they are.'];
    } elseif (empty($_POST['photo_consent'])) {
        $_SESSION['wi_photo_flash'] = ['type' => 'error', 'message' => 'Ask the patient (or parent) first and tick that they agreed.'];
    } else {
        // A replacement is camera-only (the camera pop-up / phone camera
        // fill photo_camera); a first photo may also be a file.
        $replacing = (bool) $current['profile_photo_path'];
        $file = $replacing ? null : ($_FILES['photo'] ?? null);
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE && isset($_FILES['photo_camera'])) {
            $file = $_FILES['photo_camera'];
        }
        $name = pp_store_upload($file, true, "the patient's");
        if (is_string($name) && preg_match('/^[a-f0-9]{32}\.jpg$/', $name) && pp_set_photo($conn, $photoPatient, $name, (int) $_SESSION['user_id'], $replacing ? 'staff' : 'walk_in')) {
            write_audit_log($conn, (int) $_SESSION['user_id'], 'staff', $replacing ? 'profile_photo_replaced' : 'profile_photo_added', 'accounts',
                ($replacing ? 'Took a new' : 'Took') . ' profile photo of ' . trim($current['first_name'] . ' ' . $current['last_name']) . ' at the walk-in desk' . ($replacing ? ', replacing the old one.' : '.'), $photoPatient);
            $_SESSION['wi_photo_flash'] = ['type' => 'success', 'message' => $replacing ? 'New photo saved; the old one was replaced.' : 'Photo saved to the patient\'s record.'];
        } else {
            $_SESSION['wi_photo_flash'] = ['type' => 'error', 'message' => is_string($name) && !preg_match('/^[a-f0-9]{32}\.jpg$/', $name) ? $name : 'Could not save the photo. Please try again.'];
        }
    }
    walkin_go($back);
}

// ============================================================
// STEP 2: reason for visit (symptoms)
// ============================================================
if ($patient_identified && $action === 'submit_symptoms') {
    $symptomKeys = (isset($_POST['symptoms']) && is_array($_POST['symptoms'])) ? array_values(array_filter($_POST['symptoms'], 'is_string')) : [];
    $symptomDetails = trim((string) ($_POST['symptom_details'] ?? ''));
    $patientNotes = trim((string) ($_POST['patient_notes'] ?? ''));
    $walkin['symptom_keys'] = $symptomKeys;
    $walkin['symptom_details'] = $symptomDetails;
    $walkin['patient_notes'] = $patientNotes;

    $match = match_department_from_symptoms($symptomKeys, $patient['sex'], $patient['birthdate']);
    $textError = $match['success'] ? validate_symptom_texts($match, $symptomDetails, $patientNotes) : null;

    if (!$match['success']) {
        $errors[] = $match['error'] === 'Please check at least one symptom that applies to you.'
            ? "Please pick at least one symptom for the patient."
            : str_replace('Please check symptoms for just your main concern', "Please pick symptoms for the patient's main concern only", $match['error']);
        $step = '2';
    } elseif ($textError) {
        $errors[] = str_replace('your concern', "the patient's concern", $textError);
        if (str_starts_with($textError, 'Please describe your concern')) {
            $walkin_field_errors['symptom_details'] = end($errors);
        }
        $step = '2';
    } else {
        $changed = ($walkin['recommended_department'] ?? null) !== $match['department'];
        $walkin['symptom_description'] = implode('; ', $match['matched_labels']);
        $walkin['recommended_department'] = $match['department'];
        $walkin['recommendation_rationale'] = !empty($match['not_sure_only'])
            ? ($match['department'] === 'Pediatrics'
                ? "\"None of these fit / not sure\" goes to Pediatrics for a patient under 18 - the doctor can refer if needed."
                : "\"None of these fit / not sure\" goes to the general doctor (Internal Medicine), who can refer if needed.")
            : 'Matched from the symptoms picked.';
        // Symptoms that point to a department taking no walk-ins (Surgery):
        // don't offer it - say why and let staff pick another department.
        $matchBookable = in_array($match['department'], array_column($all_departments, 'department_name'), true);
        if (!$matchBookable) {
            $_SESSION['walkin_note'] = ['bad', WI_NEEDS_REFERRAL];
            $changed = true;
        }
        if ($changed || !isset($walkin['confirmed_department'])) {
            $walkin['confirmed_department'] = in_array($match['department'], $allowed_names, true) ? $match['department'] : ($allowed_names[0] ?? '');
            $walkin['department_override'] = $walkin['confirmed_department'] !== $match['department'];
            unset($walkin['doctor_id'], $walkin['doctor_name'], $walkin['slot_start'], $walkin['slot_end']);
        }
        walkin_go('3');
    }
}

/** The doctors of one department today, each with walkin_doctor_today(). */
$departmentDoctors = function (string $deptName) use ($conn, $all_departments): array {
    $dept = null;
    foreach ($all_departments as $d) {
        if ($d['department_name'] === $deptName) {
            $dept = $d;
        }
    }
    if (!$dept) {
        return [];
    }
    $duration = get_department_duration_minutes($conn, (int) $dept['department_id']);
    $stmt = $conn->prepare("SELECT user_id, first_name, last_name FROM users WHERE role = 'doctor' AND is_active = 1 AND department_id = ? ORDER BY last_name, first_name");
    $stmt->bind_param('i', $dept['department_id']);
    $stmt->execute();
    $docs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    $out = array_map(fn($doc) => walkin_doctor_today($conn, $doc, $duration), $docs);
    // Bookable first (soonest free time first), then the rest.
    usort($out, fn($a, $b) => [$a['bookable'] ? 0 : 1, $a['next_free'] ?? '9', $a['name']] <=> [$b['bookable'] ? 0 : 1, $b['next_free'] ?? '9', $b['name']]);
    return $out;
};

// ============================================================
// STEP 3: doctor & time
// ============================================================
if ($patient_identified && $action === 'select_slot') {
    $deptName = trim($_POST['department'] ?? '');
    $doctorId = (int) ($_POST['doctor_id'] ?? 0);
    $slot = trim($_POST['slot_start'] ?? '');
    $doc = null;
    if (in_array($deptName, $allowed_names, true)) {
        foreach ($departmentDoctors($deptName) as $d) {
            if ($d['id'] === $doctorId) {
                $doc = $d;
            }
        }
    }
    $slotFree = $doc && $doc['bookable'] && in_array(['t' => $slot, 'free' => true], $doc['slots'], true);
    // A real department that takes no walk-ins, or a doctor who belongs only
    // to one (a surgeon), even if the form was changed by hand.
    $pickedDeptId = get_doctor_department_id($conn, $doctorId);
    $deptStmt = $conn->prepare("SELECT department_id FROM departments WHERE department_name = ?");
    $deptStmt->bind_param('s', $deptName);
    $deptStmt->execute();
    $postedDept = $deptStmt->get_result()->fetch_assoc();
    $deptStmt->close();
    $notBookable = ($postedDept && !is_outpatient_bookable($conn, (int) $postedDept['department_id']))
        || ($pickedDeptId !== null && !is_outpatient_bookable($conn, $pickedDeptId));

    if ($notBookable) {
        $errors[] = WI_NOT_BOOKABLE;
    } elseif (!in_array($deptName, $allowed_names, true)) {
        $errors[] = $deptName === 'OB-GYN' ? "OB-GYN is for female patients only." : "That department isn't available for this patient.";
    } elseif (!$doc) {
        $errors[] = "Please pick a doctor.";
    } elseif (!$doc['bookable']) {
        $errors[] = "Dr. {$doc['name']} can't take a walk-in today - please pick another doctor.";
    } elseif (!$slotFree) {
        $errors[] = "That time was just taken or has passed - please pick another free time.";
    } elseif ($act = walkin_active_appointment($conn, (int) $patient['user_id'])) {
        $errors[] = walkin_active_text($act, $patient['name']) . " Admit them for that one in Patient Admission, or cancel it first.";
    } else {
        $walkin['confirmed_department'] = $deptName;
        $walkin['department_override'] = $deptName !== ($walkin['recommended_department'] ?? null);
        $walkin['doctor_id'] = $doc['id'];
        $walkin['doctor_name'] = $doc['name'];
        $walkin['slot_start'] = $slot;
        $walkin['slot_end'] = date('Y-m-d H:i:s', strtotime($slot) + $doc['duration'] * 60);
        walkin_go('4');
    }
    $step = '3';
    $_GET['dep'] = $deptName;
    $_GET['doc'] = (string) $doctorId;
}

// ============================================================
// STEP 4: confirm - insert the appointment
// ============================================================
if ($patient_identified && $action === 'confirm_booking' && isset($walkin['slot_start'])) {
    $step = '4';
    if (empty($_POST['confirm_read'])) {
        $errors[] = "Tick the box once the details were read back to the patient" . ($patient['priority_type'] !== 'regular' ? " and their ID was seen." : ".");
    } else {
        $stmt = $conn->prepare("SELECT appointment_id FROM appointments WHERE doctor_id = ? AND slot_start = ? AND status IN ('pending', 'confirmed', 'completed')");
        $stmt->bind_param("is", $walkin['doctor_id'], $walkin['slot_start']);
        $stmt->execute();
        $taken = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $deptId = null;
        $recId = null;
        foreach ($all_departments as $d) {
            if ($d['department_name'] === $walkin['confirmed_department']) {
                $deptId = (int) $d['department_id'];
            }
            if ($d['department_name'] === ($walkin['recommended_department'] ?? '')) {
                $recId = (int) $d['department_id'];
            }
        }

        if ($taken || strtotime($walkin['slot_start']) < time()) {
            unset($walkin['slot_start'], $walkin['slot_end']);
            $_SESSION['walkin_note'] = ['bad', "That time was just taken or has passed - the next free time is picked below."];
            walkin_go('3');
        } elseif (!is_outpatient_bookable_doctor($conn, (int) $walkin['doctor_id'])) {
            $errors[] = WI_NOT_BOOKABLE;
        } elseif (!$deptId || !in_array($walkin['confirmed_department'], $allowed_names, true)) {
            $errors[] = "That department isn't available for this patient - please pick the doctor again.";
        } else {
            // booking_source 'walk_in'; checked_in_at = NOW() - the patient is
            // already at the desk, so they go straight into the doctor's queue.
            // try/catch is the real guard for the UNIQUE keys (same slot taken a
            // moment ago, or one active appointment per patient).
            $insert_stmt = $conn->prepare("
                INSERT INTO appointments
                    (patient_id, doctor_id, department_id, symptom_description, symptom_details, patient_notes,
                     recommended_department_id, department_override, slot_start, slot_end,
                     status, booking_source, checked_in_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'confirmed', 'walk_in', NOW())
            ");
            $override_int = !empty($walkin['department_override']) ? 1 : 0;
            $walkin_details = ($walkin['symptom_details'] ?? '') !== '' ? $walkin['symptom_details'] : null;
            $walkin_notes = ($walkin['patient_notes'] ?? '') !== '' ? $walkin['patient_notes'] : null;
            $insert_stmt->bind_param(
                "iiisssiiss",
                $walkin['patient_id'],
                $walkin['doctor_id'],
                $deptId,
                $walkin['symptom_description'],
                $walkin_details,
                $walkin_notes,
                $recId,
                $override_int,
                $walkin['slot_start'],
                $walkin['slot_end']
            );
            try {
                $insert_stmt->execute();
                $newId = (int) $insert_stmt->insert_id;
                $insert_stmt->close();

                create_notification($conn, $walkin['patient_id'], "Your walk-in appointment with Dr. " . $walkin['doctor_name'] .
                    " (" . $walkin['confirmed_department'] . ") on " . date('M j, Y \a\t g:i A', strtotime($walkin['slot_start'])) . " is confirmed.", 'dashboard.php');
                create_notification($conn, $walkin['doctor_id'], "New walk-in appointment: " . $walkin['patient_name'] .
                    " on " . date('M j, Y \a\t g:i A', strtotime($walkin['slot_start'])) . ".", "todays-queue.php");

                $_SESSION['walkin_done'] = $newId;
                unset($_SESSION['walkin_prefer']);
                $_SESSION['walkin'] = [];
                walkin_go('done');
            } catch (mysqli_sql_exception $e) {
                $insert_stmt->close();
                if ($e->getCode() === 1062 && str_contains($e->getMessage(), 'unique_active_appointment_per_patient')) {
                    $errors[] = $walkin['patient_name'] . " already has an active appointment - admit them for that one in Patient Admission, or cancel it first.";
                } elseif ($e->getCode() === 1062) {
                    unset($walkin['slot_start'], $walkin['slot_end']);
                    $_SESSION['walkin_note'] = ['bad', "That time was just taken - the next free time is picked below."];
                    walkin_go('3');
                } else {
                    $errors[] = "Something went wrong while booking. Please try again.";
                }
            }
        }
    }
}

// ============================================================
// Data for the page
// ============================================================
$note = $_SESSION['walkin_note'] ?? null;
unset($_SESSION['walkin_note']);
if (!$note && $step === '2' && $patient_identified && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (!empty($walkin['patient_is_new'])) {
        $note = ['ok', "{$patient['name']} is registered - a hospital record only. " . ($patient['is_child'] ? "The parent's account sees the child's visits." : "They can create an online account later with the same mobile number.")];
        $walkin['patient_is_new'] = false;
    } elseif (!empty($walkin['patient_linked_existing'])) {
        $note = ['ok', "This " . ($patient['is_child'] ? "child is already on file under the parent" : "mobile number is already on file") . " - {$patient['name']}'s record is used instead of making a copy."];
        $walkin['patient_linked_existing'] = false;
    }
}

// Step 1: search
$q = trim($_GET['q'] ?? '');
$search_results = [];
if ($step === '1' && $q !== '') {
    $like = '%' . $q . '%';
    $phoneLike = '%' . (phone_search_alt($q) ?? $q) . '%';
    $stmt = $conn->prepare("
        SELECT u.user_id, u.first_name, u.last_name, u.phone_number, u.account_status, u.priority_type, u.sex, u.birthdate,
               u.guardian_id, g.first_name AS guardian_first, g.last_name AS guardian_last, g.phone_number AS guardian_phone
        FROM users u
        LEFT JOIN users g ON g.user_id = u.guardian_id
        WHERE u.role = 'patient' AND u.archived_at IS NULL
          AND (u.first_name LIKE ? OR u.last_name LIKE ? OR CONCAT(u.first_name, ' ', u.last_name) LIKE ?
               OR u.phone_number LIKE ? OR g.phone_number LIKE ?)
        ORDER BY u.last_name, u.first_name
        LIMIT 20
    ");
    $stmt->bind_param("sssss", $like, $like, $like, $phoneLike, $phoneLike);
    $stmt->execute();
    $search_results = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    if ($search_results) {
        $ids = implode(',', array_map(fn($r) => (int) $r['user_id'], $search_results));
        $last = [];
        foreach (
            $conn->query("SELECT a.patient_id, a.slot_start, d.department_name FROM appointments a JOIN departments d ON d.department_id = a.department_id
                               WHERE a.patient_id IN ($ids) AND a.status = 'completed' ORDER BY a.slot_start DESC")->fetch_all(MYSQLI_ASSOC) as $r
        ) {
            $last[(int) $r['patient_id']] ??= $r;
        }
        $active = [];
        foreach (
            $conn->query("SELECT a.patient_id, a.appointment_id, a.created_at, a.slot_start, d.department_name, u.first_name AS doc_first, u.last_name AS doc_last
                               FROM appointments a JOIN departments d ON d.department_id = a.department_id JOIN users u ON u.user_id = a.doctor_id
                               WHERE a.patient_id IN ($ids) AND a.status IN ('pending', 'confirmed') ORDER BY a.slot_start")->fetch_all(MYSQLI_ASSOC) as $r
        ) {
            $active[(int) $r['patient_id']] ??= $r;
        }
        foreach ($search_results as &$r) {
            $r['last'] = $last[(int) $r['user_id']] ?? null;
            $r['active'] = $active[(int) $r['user_id']] ?? null;
        }
        unset($r);
    }
}

// Step 3: department tabs, doctors, chosen doctor + time
$tabs = [];
$doctors = [];
$view_dep = null;
$chosen = null;
$chosen_slot = null;
if ($step === '3') {
    // From View day's "Book walk-in": that doctor's department first (while
    // no doctor has been picked yet and it fits the patient).
    $prefer = $_SESSION['walkin_prefer'] ?? null;
    $preferDep = ($prefer && empty($walkin['doctor_id']) && in_array($prefer['dept'], $allowed_names, true)) ? $prefer['dept'] : null;
    $view_dep = $_GET['dep'] ?? ($preferDep ?? ($walkin['confirmed_department'] ?? null));
    if (!in_array($view_dep, $allowed_names, true)) {
        $view_dep = in_array($walkin['confirmed_department'] ?? '', $allowed_names, true) ? $walkin['confirmed_department'] : ($allowed_names[0] ?? null);
    }
    if ($view_dep !== null && $view_dep !== ($walkin['confirmed_department'] ?? null)) {
        $walkin['confirmed_department'] = $view_dep;
        $walkin['department_override'] = $view_dep !== ($walkin['recommended_department'] ?? null);
        unset($walkin['doctor_id'], $walkin['doctor_name'], $walkin['slot_start'], $walkin['slot_end']);
    }
    foreach ($allowed_names as $n) {
        $list = $departmentDoctors($n);
        $tabs[$n] = count(array_filter($list, fn($d) => $d['bookable']));
        if ($n === $view_dep) {
            $doctors = $list;
        }
    }
    $wantDoc = (int) ($_GET['doc'] ?? ($walkin['doctor_id'] ?? ($prefer['doctor_id'] ?? 0)));
    foreach ($doctors as $d) {
        if ($d['bookable'] && $d['id'] === $wantDoc) {
            $chosen = $d;
        }
    }
    if (!$chosen) {
        foreach ($doctors as $d) {
            if ($d['bookable']) {
                $chosen = $d;
                break;
            }
        }
    }
    if ($chosen) {
        $want = $_POST['slot_start'] ?? (($walkin['doctor_id'] ?? 0) === $chosen['id'] ? ($walkin['slot_start'] ?? null) : null);
        $chosen_slot = in_array(['t' => $want, 'free' => true], $chosen['slots'], true) ? $want : $chosen['next_free'];
    }
}

// Booked screen
$done = null;
if ($step === 'done') {
    $doneId = (int) ($_SESSION['walkin_done'] ?? 0);
    if ($doneId) {
        $st = $conn->prepare(
            "SELECT a.appointment_id, a.created_at, a.slot_start, a.slot_end, a.doctor_id, a.checked_in_at, d.department_name,
                    u.first_name, u.last_name, u.priority_type, u.philhealth_id, u.philhealth_membership,
                    doc.first_name AS doc_first, doc.last_name AS doc_last
             FROM appointments a JOIN departments d ON d.department_id = a.department_id
             JOIN users u ON u.user_id = a.patient_id JOIN users doc ON doc.user_id = a.doctor_id
             WHERE a.appointment_id = ?"
        );
        $st->bind_param('i', $doneId);
        $st->execute();
        $done = $st->get_result()->fetch_assoc();
        $st->close();
    }
    if (!$done) {
        walkin_go('1');
    }
    $done['ref'] = format_appointment_reference($done['appointment_id'], $done['created_at']);
    $done['queue'] = walkin_queue_position($conn, (int) $done['appointment_id'], (int) $done['doctor_id']);
}

// Summary (right)
$age = $patient ? family_age($patient['birthdate']) : null;
$patientSub = $patient
    ? implode(' · ', array_filter([
        ucfirst((string) $patient['sex']),
        $age !== null ? $age . ' yrs' : null,
        $patient['guardian_name'] ? 'Child of ' . $patient['guardian_name'] : (WI_PRIORITY[$patient['priority_type']] ?? 'Regular')
    ]))
    : '';
$reasonSub = trim(implode(' · ', array_filter([$walkin['symptom_details'] ?? '', $walkin['patient_notes'] ?? ''])));
$sum = [
    ['Patient', $patient ? $patient['name'] : null, $patientSub, 'walk-in.php?step=1'],
    ['Reason', $walkin['symptom_description'] ?? null, $reasonSub !== '' ? '“' . mb_strimwidth($reasonSub, 0, 60, '…') . '”' : '', 'walk-in.php?step=2'],
    ['Department', isset($walkin['symptom_description']) ? ($walkin['confirmed_department'] ?? null) : null, '', 'walk-in.php?step=3'],
    ['Doctor', $step === '3' && $chosen ? 'Dr. ' . $chosen['name'] : (isset($walkin['doctor_name']) ? 'Dr. ' . $walkin['doctor_name'] : null), '', 'walk-in.php?step=3'],
    ['Time', $step === '3' && $chosen_slot ? 'Today ' . date('g:i A', strtotime($chosen_slot)) : (isset($walkin['slot_start']) ? 'Today ' . date('g:i A', strtotime($walkin['slot_start'])) : null), '', 'walk-in.php?step=3'],
];
$railNext = [
    '1' => $details_missing && $patient_identified ? ['wi-details-form', 'Save & continue'] : ($new_form ? ['wi-new-form', 'Save & continue'] : null),
    '2' => ['wi-reason-form', 'Continue'],
    '3' => $chosen ? ['wi-slot-form', 'Continue'] : null,
    '4' => ['wi-confirm-form', 'Confirm & book'],
][$step] ?? null;
$railBack = ['1' => $new_form ? ['walk-in.php?step=1', 'Back to search'] : null, '2' => ['walk-in.php?step=1', 'Back'], '3' => ['walk-in.php?step=2', 'Back'], '4' => ['walk-in.php?step=3', 'Back']][$step] ?? null;
if ($step === '1' && $patient_identified && !$details_missing && !$new_form) {
    $railNext = null;
}

$stepNames = [['Patient', 'Find or register'], ['Reason for visit', 'Symptoms'], ['Doctor & time', 'Today'], ['Confirm', 'Check & book']];
$stepNo = $step === 'done' ? 5 : (int) $step;
$stepReady = [1 => true, 2 => $patient_identified && !$details_missing, 3 => isset($walkin['symptom_description']), 4 => isset($walkin['slot_start'])];
$today_label = date('D, M j');
$h = fn($v) => htmlspecialchars((string) $v);
$old = fn(string $k) => htmlspecialchars((string) ($_POST[$k] ?? ''));
// PhilHealth answer + number (2026-12-20): the same block in "New patient"
// and "Complete <name>'s details". The number box only shows for "Has a
// PhilHealth number" (script at the bottom: [data-wi-ph]).
$phFields = function () use ($h, $walkin_field_errors): void {
    $ans = ph_membership_posted($_POST['ph_membership'] ?? '');
    $pinOld = $ans === 'has_pin' ? ph_format($_POST['philhealth_id'] ?? '') : ''; ?>
    <div class="wi-sec">PhilHealth <em>(the number is optional; one answer is required)</em></div>
    <div data-wi-ph>
        <div class="wi-lanes wi-ph-ans<?= isset($walkin_field_errors['ph_membership']) ? ' is-error' : '' ?>" role="radiogroup" aria-label="PhilHealth">
            <?php foreach (PH_MEMBERSHIP_LABELS as $k => $label): ?>
                <label><input type="radio" name="ph_membership" value="<?= $k ?>" <?= $ans === $k ? 'checked' : '' ?> required><?= $h($label) ?></label>
            <?php endforeach; ?>
        </div>
        <div class="wi-g2 wi-ph-pin" data-wi-ph-pin<?= $ans === 'has_pin' ? '' : ' hidden' ?>>
            <label class="wi-f">PhilHealth number
                <input type="text" name="philhealth_id" class="num<?= isset($walkin_field_errors['philhealth_id']) ? ' input-error' : '' ?>" placeholder="12-345678901-2" maxlength="14" inputmode="numeric" autocomplete="off" value="<?= $h($pinOld) ?>"<?= $ans === 'has_pin' ? ' required' : ' disabled' ?>>
            </label>
            <label class="wi-phseen"><input type="checkbox" name="ph_seen" value="1" <?= !empty($_POST['ph_seen']) ? 'checked' : '' ?><?= $ans === 'has_pin' ? '' : ' disabled' ?>> <span>I saw the PhilHealth card or MDR and the number matches</span></label>
        </div>
        <p class="wi-hint wi-ph-hint" data-wi-ph-hint="member_no_pin"<?= $ans === 'member_no_pin' ? '' : ' hidden' ?>>Book them anyway. If they bring their card or MDR next time, add the number at Patient Admission.</p>
        <p class="wi-hint wi-ph-hint" data-wi-ph-hint="not_member"<?= $ans === 'not_member' ? '' : ' hidden' ?>>Book them anyway. If they want to register, send them to the PhilHealth desk (Medical Social Service) with a birth or marriage certificate and a valid ID.</p>
    </div>
<?php };
$lane = $patient['priority_type'] ?? 'regular';
// Profile photo of the picked patient (2026-12-05).
$wiPhoto = !empty($walkin['patient_id']) ? pp_patient($conn, (int) $walkin['patient_id']) : null;
$wiPhotoFlash = $_SESSION['wi_photo_flash'] ?? null;
unset($_SESSION['wi_photo_flash']);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Walk-In Booking - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/address-picker.css">
    <link rel="stylesheet" href="../assets/css/symptom-picker.css?v=<?= @filemtime(__DIR__ . '/../assets/css/symptom-picker.css') ?>">
    <link rel="stylesheet" href="../assets/css/walk-in.css?v=<?= @filemtime(__DIR__ . '/../assets/css/walk-in.css') ?>">
    <link rel="stylesheet" href="../assets/css/photo-capture.css?v=<?= @filemtime(__DIR__ . '/../assets/css/photo-capture.css') ?>">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content wi-page">
            <header class="page-header">
                <div>
                    <h1>Walk-In Booking</h1>
                    <p class="page-subtitle">Book a patient who is at the desk now — today, with the next free doctor.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?= $h(date('F j, Y')) ?></span>
                </div>
            </header>

            <?php if ($step !== 'done'): ?>
                <nav class="wi-stepper" aria-label="Steps">
                    <?php foreach ($stepNames as $i => [$name, $sub]): $n = $i + 1;
                        $cls = $n < $stepNo ? 'done' : ($n === $stepNo ? 'now' : '');
                        $tag = $n < $stepNo && $stepReady[$n] ? 'a' : 'div'; ?>
                        <<?= $tag ?> class="wi-step <?= $cls ?>" <?= $tag === 'a' ? ' href="walk-in.php?step=' . $n . '"' : '' ?><?= $n === $stepNo ? ' aria-current="step"' : '' ?>>
                            <span class="wi-step-n"><?= $n < $stepNo ? '✓' : $n ?></span>
                            <span><?= $h($name) ?><small><?= $h($sub) ?></small></span>
                        </<?= $tag ?>>
                    <?php endforeach; ?>
                </nav>
            <?php endif; ?>

            <div class="wi-cols" <?= $step === 'done' ? ' style="grid-template-columns:minmax(0,1fr)"' : '' ?>>
                <div>
                    <?php foreach ($errors as $error): ?>
                        <div class="wi-err" role="alert"><?= $h($error) ?></div>
                    <?php endforeach; ?>
                    <?php if ($note): ?>
                        <div class="<?= $note[0] === 'bad' ? 'wi-err' : 'wi-ok' ?>"><?= $h($note[1]) ?></div>
                    <?php endif; ?>

                    <?php if ($step === '1' && $patient_identified && $details_missing): ?>
                        <!-- ============ Step 1: complete an older record ============ -->
                        <section class="wi-card">
                            <h2>Complete <?= $h($patient['name']) ?>'s details</h2>
                            <p class="wi-hint">This record is missing details that are now required<?= $walkin_missing['sex'] ? ' — sex decides which concerns and departments (e.g. OB-GYN) they can be booked for' : '' ?>.</p>
                            <form method="POST" action="walk-in.php?step=1" id="wi-details-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="set_patient_details">
                                <div class="wi-g2">
                                    <?php if ($walkin_missing['sex']): ?>
                                        <label class="wi-f">Sex
                                            <select name="sex" required>
                                                <option value="">Select…</option>
                                                <option value="male" <?= ($_POST['sex'] ?? '') === 'male' ? 'selected' : '' ?>>Male</option>
                                                <option value="female" <?= ($_POST['sex'] ?? '') === 'female' ? 'selected' : '' ?>>Female</option>
                                            </select>
                                        </label>
                                    <?php endif; ?>
                                    <?php if ($walkin_missing['email']): ?>
                                        <label class="wi-f">Email
                                            <input type="email" name="email" maxlength="150" placeholder="juan@example.com" value="<?= $old('email') ?>" class="<?= isset($walkin_field_errors['email']) ? 'input-error' : '' ?>" required>
                                        </label>
                                    <?php endif; ?>
                                </div>
                                <?php if ($walkin_missing['philhealth']) $phFields(); ?>
                                <?php if ($walkin_missing['address']): ?>
                                    <div class="wi-sec">Address</div>
                                    <?php render_address_picker([
                                        'street' => $_POST['address_street'] ?? '',
                                        'barangay' => $_POST['address_barangay'] ?? '',
                                        'city' => $_POST['address_city'] ?? '',
                                        'province' => $_POST['address_province'] ?? '',
                                        'region' => $_POST['address_region'] ?? '',
                                        'postal_code' => $_POST['address_postal_code'] ?? '',
                                        'psgc_code' => $_POST['address_psgc_code'] ?? '',
                                    ], ['required' => true, 'finder' => 'search']); ?>
                                <?php endif; ?>
                            </form>
                        </section>

                    <?php elseif ($step === '1' && $new_form): ?>
                        <!-- ============ Step 1: new patient ============ -->
                        <section class="wi-card">
                            <h2>New patient</h2>
                            <p class="wi-hint"><?= $new_form === 'child'
                                                    ? "A child's record is linked to a parent or guardian who is already a patient on file. The parent gets the texts and emails."
                                                    : 'This makes a hospital record only. The patient can create an online account later with the same mobile number.' ?></p>
                            <div class="wi-seg">
                                <a href="walk-in.php?step=1&amp;new=adult" class="<?= $new_form === 'adult' ? 'on' : '' ?>">Adult</a>
                                <a href="walk-in.php?step=1&amp;new=child" class="<?= $new_form === 'child' ? 'on' : '' ?>">Child (under 18)</a>
                            </div>
                            <form method="POST" action="walk-in.php?step=1&amp;new=<?= $new_form ?>" id="wi-new-form" data-ff>
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="register_walkin_patient">
                                <?php if ($new_form === 'child'): ?><input type="hidden" name="is_minor" value="1"><?php endif; ?>
                                <div class="wi-g3">
                                    <label class="wi-f">First name<input type="text" name="first_name" maxlength="50" value="<?= $old('first_name') ?>" required data-ff-rule="name" data-ff-label="First name"></label>
                                    <label class="wi-f"><span>Middle name <em>(optional)</em></span><input type="text" name="middle_name" maxlength="50" value="<?= $old('middle_name') ?>" data-ff-rule="name" data-ff-label="Middle name"></label>
                                    <label class="wi-f">Last name<input type="text" name="last_name" maxlength="50" value="<?= $old('last_name') ?>" required data-ff-rule="name" data-ff-label="Last name"></label>
                                </div>
                                <div class="wi-g3">
                                    <label class="wi-f">Sex
                                        <select name="sex" required>
                                            <option value="">Select…</option>
                                            <option value="male" <?= ($_POST['sex'] ?? '') === 'male' ? 'selected' : '' ?>>Male</option>
                                            <option value="female" <?= ($_POST['sex'] ?? '') === 'female' ? 'selected' : '' ?>>Female</option>
                                        </select>
                                    </label>
                                    <label class="wi-f">Birthdate
                                        <input type="date" name="birthdate" id="wi-birthdate" value="<?= $old('birthdate') ?>" required<?= $new_form === 'child' ? '' : ' data-ff-rule="adult" data-ff-who="walkin"' ?>
                                            <?= $new_form === 'child'
                                                ? 'min="' . family_child_min_birthdate() . '" max="' . family_child_max_birthdate() . '"'
                                                : 'max="' . family_adult_max_birthdate() . '"' ?>>
                                    </label>
                                    <label class="wi-f">Age<input type="text" id="wi-age" readonly tabindex="-1" placeholder="—"></label>
                                </div>

                                <?php if ($new_form === 'child'): ?>
                                    <div class="wi-sec">Parent / guardian</div>
                                    <div class="wi-g2">
                                        <label class="wi-f">Parent's mobile number
                                            <input type="text" name="guardian_phone" id="wi-phone" data-for="child" placeholder="917 123 4567" value="<?= $h(phone_local($_POST['guardian_phone'] ?? '')) ?>" class="<?= isset($walkin_field_errors['guardian_phone']) ? 'input-error' : '' ?>" required>
                                        </label>
                                        <label class="wi-f">The child is the parent's…
                                            <select name="guardian_relationship" required>
                                                <option value="">Select…</option>
                                                <?php foreach (FAMILY_RELATIONSHIPS as $rel): ?>
                                                    <option value="<?= $h($rel) ?>" <?= ($_POST['guardian_relationship'] ?? '') === $rel ? 'selected' : '' ?>><?= $h($rel) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </label>
                                    </div>
                                    <div class="wi-found" id="wi-found" hidden></div>
                                    <?php $phFields(); ?>
                                    <p class="wi-hint" style="margin:0">The child gets the parent's address. The parent must already be a patient on file — if not, register them first under <a href="walk-in.php?step=1&amp;new=adult">Adult</a>.</p>
                                <?php else: ?>
                                    <div class="wi-sec">Contact</div>
                                    <div class="wi-g2">
                                        <label class="wi-f">Mobile number
                                            <input type="tel" name="phone_number" id="wi-phone" data-for="adult" data-ff-rule="mobile" value="<?= $h(phone_local($_POST['phone_number'] ?? '')) ?>" class="<?= isset($walkin_field_errors['phone_number']) ? 'input-error' : '' ?>" required>
                                        </label>
                                        <label class="wi-f">Email
                                            <input type="email" name="email" maxlength="150" placeholder="juan@example.com" value="<?= $old('email') ?>" class="<?= isset($walkin_field_errors['email']) ? 'input-error' : '' ?>" required>
                                        </label>
                                    </div>
                                    <div class="wi-found" id="wi-found" hidden></div>
                                    <div class="wi-sec">Address</div>
                                    <?php render_address_picker([
                                        'street' => $_POST['address_street'] ?? '',
                                        'barangay' => $_POST['address_barangay'] ?? '',
                                        'city' => $_POST['address_city'] ?? '',
                                        'province' => $_POST['address_province'] ?? '',
                                        'region' => $_POST['address_region'] ?? '',
                                        'postal_code' => $_POST['address_postal_code'] ?? '',
                                        'psgc_code' => $_POST['address_psgc_code'] ?? '',
                                    ], ['required' => true, 'finder' => 'search']); ?>
                                    <?php $phFields(); ?>
                                    <div class="wi-sec">Classification <em>(check their Senior Citizen / PWD card or IP certification first)</em></div>
                                    <div class="wi-lanes">
                                        <?php foreach (WI_PRIORITY as $k => $label): ?>
                                            <label><input type="radio" name="priority_type" value="<?= $k ?>" <?= ($_POST['priority_type'] ?? 'regular') === $k ? 'checked' : '' ?>><?= $h($label) ?></label>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </form>
                            <form method="POST" action="walk-in.php?step=1" id="wi-use-form" hidden>
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="select_existing_patient">
                                <input type="hidden" name="patient_id" id="wi-use-id" value="">
                            </form>
                        </section>

                    <?php elseif ($step === '1'): ?>
                        <!-- ============ Step 1: find the patient ============ -->
                        <section class="wi-card">
                            <h2>Who is the patient?</h2>
                            <p class="wi-hint">Search first — most walk-ins already have a record (an online account or an earlier walk-in).</p>
                            <?php if ($patient_identified): ?>
                                <div class="wi-chosen">
                                    <div class="wi-av" style="background:<?= WI_COLORS[$patient['user_id'] % count(WI_COLORS)] ?>"><?= $h(walkin_initials($patient['first_name'], $patient['last_name'])) ?></div>
                                    <div><b><?= $h($patient['name']) ?></b> <span class="wi-pill wi-teal-p">Picked</span>
                                        <div class="wi-meta"><span><?= $h($patientSub) ?></span></div>
                                    </div>
                                    <a class="wi-btn p sm" href="walk-in.php?step=2">Continue →</a>
                                </div>
                            <?php endif; ?>
                            <form method="GET" action="walk-in.php" class="wi-search" role="search">
                                <input type="hidden" name="step" value="1">
                                <input type="text" data-search-box name="q" value="<?= $h($q) ?>" placeholder="Name or mobile number" aria-label="Search patients" autofocus>
                                <button type="submit" class="wi-btn p">Search</button>
                            </form>

                            <?php if ($q !== ''): ?>
                                <?php if ($search_results): ?>
                                    <div class="wi-res">
                                        <?php foreach ($search_results as $r):
                                            $isChild = !empty($r['guardian_id']);
                                            $rAge = family_age($r['birthdate']); ?>
                                            <div class="wi-pt">
                                                <div class="wi-av" style="background:<?= WI_COLORS[$r['user_id'] % count(WI_COLORS)] ?>"><?= $h(walkin_initials($r['first_name'], $r['last_name'])) ?></div>
                                                <div>
                                                    <b><?= walkin_mark(trim($r['first_name'] . ' ' . $r['last_name']), $q) ?></b>
                                                    <?php if ($isChild): ?><span class="wi-pill wi-warn-p">Child</span>
                                                    <?php elseif ($r['account_status'] === 'active'): ?><span class="wi-pill wi-ok-p">Online account</span>
                                                    <?php else: ?><span class="wi-pill wi-gray-p">Walk-in record</span><?php endif; ?>
                                                    <?php if (($r['priority_type'] ?? 'regular') !== 'regular'): ?><span class="wi-pill wi-blue-p"><?= $h(WI_PRIORITY[$r['priority_type']] ?? $r['priority_type']) ?></span><?php endif; ?>
                                                    <div class="wi-meta">
                                                        <span><?= $isChild
                                                                    ? 'Parent: ' . $h(trim($r['guardian_first'] . ' ' . $r['guardian_last'])) . ' · ' . walkin_mark(phone_display($r['guardian_phone']), $q)
                                                                    : walkin_mark(phone_display($r['phone_number']), $q) ?></span>
                                                        <span><?= $h(implode(' · ', array_filter([ucfirst((string) $r['sex']), $rAge !== null ? $rAge . ' yrs' : null]))) ?></span>
                                                        <span><?= $r['last'] ? 'Last visit: ' . $h(date('M j, Y', strtotime($r['last']['slot_start'])) . ' · ' . $r['last']['department_name']) : 'No visits yet' ?></span>
                                                    </div>
                                                </div>
                                                <?php if ($r['active']): ?>
                                                    <button type="button" class="wi-btn sm" disabled>Select</button>
                                                    <div class="wi-warn">⚠ Already has an appointment <?= $h(walkin_active_when($r['active'])) ?>.
                                                        <?php if (date('Y-m-d', strtotime($r['active']['slot_start'])) === date('Y-m-d')): ?>
                                                            <a href="check-in.php?reference_number=<?= urlencode(format_appointment_reference($r['active']['appointment_id'], $r['active']['created_at'])) ?>">Admit for that appointment instead →</a>
                                                        <?php else: ?>
                                                            One active appointment per patient — cancel it first if this visit is unrelated.
                                                        <?php endif; ?>
                                                    </div>
                                                <?php else: ?>
                                                    <form method="POST" action="walk-in.php?step=1&amp;q=<?= urlencode($q) ?>">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="select_existing_patient">
                                                        <input type="hidden" name="patient_id" value="<?= (int) $r['user_id'] ?>">
                                                        <button type="submit" class="wi-btn p sm">Select</button>
                                                    </form>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <div class="wi-empty">No patient found for “<?= $h($q) ?>”. Check the spelling or the number, or register them below.</div>
                                <?php endif; ?>
                            <?php endif; ?>

                            <div class="wi-or"><?= $q !== '' ? 'Not found? Register them' : 'New to the hospital?' ?></div>
                            <div class="wi-newbox">
                                <a href="walk-in.php?step=1&amp;new=adult"><b>＋ New patient (adult)</b><span>18 years old and up — own mobile number</span></a>
                                <a href="walk-in.php?step=1&amp;new=child"><b>＋ New patient (child)</b><span>Under 18 — linked to a parent / guardian</span></a>
                            </div>
                        </section>

                    <?php elseif ($step === '2'):
                        $who = [];
                        $who[] = '<span class="wi-pill wi-gray-p">' . $h($patient['name']) . '</span>';
                        $who[] = '<span class="wi-pill ' . ($patient['is_child'] ? 'wi-warn-p' : 'wi-blue-p') . '">' . $h(implode(' · ', array_filter([ucfirst((string) $patient['sex']), $patient['is_child'] ? 'Child' : null, $age !== null ? $age . ' yrs' : null]))) . '</span>';
                        if ($patient['is_child']) {
                            $who[] = '<span class="wi-pill wi-gray-p">Pediatrics only</span>';
                        } else {
                            if ($patient['sex_l'] === 'male') {
                                $who[] = '<span class="wi-pill wi-gray-p">No women’s health items</span>';
                            }
                            $who[] = '<span class="wi-pill wi-gray-p">No child items</span>';
                        } ?>
                        <!-- ============ Step 2: reason for visit ============ -->
                        <section class="wi-card">
                            <h2>Reason for visit</h2>
                            <p class="wi-hint">The same symptom list as Book Appointment in the patient portal — pick from the dropdown or type to search. It only shows what fits this patient. Not on the list? Pick <strong>Other</strong> in the closest group, or <strong>None of these fit / not sure</strong>, and type it in the patient's own words.</p>
                            <div class="wi-who"><?= implode('', $who) ?></div>
                            <form method="POST" action="walk-in.php?step=2" id="wi-reason-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="submit_symptoms">
                                <?php render_symptom_picker([
                                    'checked'    => $walkin['symptom_keys'] ?? [],
                                    'details'    => $walkin['symptom_details'] ?? '',
                                    'notes'      => $walkin['patient_notes'] ?? '',
                                    'sex'        => $patient['sex'],
                                    'birthdate'  => $patient['birthdate'],
                                    'submit_btn' => 'wi-next',
                                    'for_staff'  => true,
                                ]); ?>
                            </form>
                        </section>

                    <?php elseif ($step === '3'): ?>
                        <!-- ============ Step 3: doctor & time ============ -->
                        <section class="wi-card">
                            <h2>Doctor &amp; time — today, <?= $h($today_label) ?></h2>
                            <p class="wi-hint">The next free time is picked for you. Pick another time if the patient will come back later today.
                                <?= $patient['is_child'] ? 'A child is only booked in Pediatrics.' : ($patient['sex_l'] === 'male' ? 'Only departments for an adult man are shown (no OB-GYN, no Pediatrics).' : 'Only departments for an adult are shown (no Pediatrics).') ?></p>
                            <?php if (!empty($walkin['recommendation_rationale']) && ($walkin['recommended_department'] ?? '') === $view_dep && str_starts_with($walkin['recommendation_rationale'], '"')): ?>
                                <p class="wi-hint"><?= $h($walkin['recommendation_rationale']) ?></p>
                            <?php endif; ?>
                            <div class="wi-dtabs" role="tablist">
                                <?php foreach ($tabs as $n => $cnt): ?>
                                    <a role="tab" href="walk-in.php?step=3&amp;dep=<?= urlencode($n) ?>" class="<?= $n === $view_dep ? 'on' : '' ?>" aria-selected="<?= $n === $view_dep ? 'true' : 'false' ?>">
                                        <?= $h($n) ?>
                                        <?php if ($n === ($walkin['recommended_department'] ?? null)): ?><em class="rec">Suggested</em><?php endif; ?>
                                        <em class="<?= $cnt ? 'in' : '' ?>"><?= $cnt ? $cnt . ' available' : 'None today' ?></em>
                                    </a>
                                <?php endforeach; ?>
                            </div>

                            <?php if (!$doctors): ?>
                                <div class="wi-empty">No active doctors in <?= $h($view_dep) ?>.</div>
                            <?php else: ?>
                                <div class="wi-docs">
                                    <?php foreach ($doctors as $d):
                                        $isOn = $chosen && $chosen['id'] === $d['id'];
                                        $pill = [
                                            'in' => ['wi-ok-p', '<span class="wi-dot"></span> On duty now'],
                                            'half' => ['wi-warn-p', 'Half day'],
                                            'later' => ['wi-blue-p', 'In from ' . date('g:i A', strtotime($d['sched']['start'] ?? '00:00'))],
                                            'full' => ['wi-gray-p', 'Fully booked'],
                                            'done' => ['wi-gray-p', 'No times left'],
                                            'leave' => ['wi-bad-p', 'On leave'],
                                            'off' => ['wi-gray-p', 'Not on duty'],
                                        ][$d['state']];
                                        $tag = $d['bookable'] ? 'a' : 'div';
                                        $pct = $d['max'] ? min(100, round($d['booked'] / $d['max'] * 100)) : 0; ?>
                                        <<?= $tag ?> class="wi-doc<?= $isOn ? ' on' : '' ?><?= $d['bookable'] ? '' : ' off' ?>" <?= $d['bookable'] ? ' href="walk-in.php?step=3&amp;dep=' . urlencode($view_dep) . '&amp;doc=' . $d['id'] . '"' : '' ?>>
                                            <span class="wi-pill <?= $pill[0] ?>"><?= $pill[1] ?></span>
                                            <div class="wi-doc-top">
                                                <div class="wi-av" style="background:<?= $d['bookable'] ? $d['color'] : 'var(--gm-n-400)' ?>"><?= $h($d['initials']) ?></div>
                                                <div>
                                                    <div class="wi-nm">Dr. <?= $h($d['name']) ?></div>
                                                    <div class="wi-sm"><?= $d['sched']['on_duty'] ? $h($d['hours']) . ' · ' . (int) $d['duration'] . ' min each' : 'Not available today' ?></div>
                                                </div>
                                            </div>
                                            <?php if ($d['bookable']): ?>
                                                <div class="wi-kv">
                                                    <div><small>Booked</small><b><?= $d['booked'] ?><?= $d['max'] ? ' / ' . $d['max'] : '' ?></b>
                                                        <div class="wi-load"><i class="<?= $pct >= 80 ? 'hi' : '' ?>" style="width:<?= $pct ?>%"></i></div>
                                                    </div>
                                                    <div><small>Waiting now</small><b><?= $d['waiting'] ?></b></div>
                                                    <div><small>Next free</small><b style="color:var(--gm-primary-700)"><?= $h(date('g:i A', strtotime($d['next_free']))) ?></b></div>
                                                </div>
                                            <?php elseif ($d['state'] === 'leave'): ?>
                                                <div class="wi-why leave"><?= $h((WI_LEAVE[$d['sched']['override_status'] ?? ''] ?? 'On leave') . ($d['sched']['reason'] ? ' — ' . $d['sched']['reason'] : '')) ?><?= $d['next_in'] ? ' · back ' . $h($d['next_in']) : '' ?></div>
                                            <?php elseif ($d['state'] === 'off'): ?>
                                                <div class="wi-why"><?= $d['next_in'] ? 'Next in: ' . $h($d['next_in']) : 'No duty day in the next 30 days' ?></div>
                                            <?php elseif ($d['state'] === 'full'): ?>
                                                <div class="wi-why"><?= $d['booked'] ?> / <?= $d['max'] ?> booked today</div>
                                            <?php else: ?>
                                                <div class="wi-why">All of today's times are taken or have passed (until <?= $h(date('g:i A', strtotime($d['sched']['end']))) ?>)</div>
                                            <?php endif; ?>
                                        </<?= $tag ?>>
                                    <?php endforeach; ?>
                                </div>

                                <?php if ($chosen): ?>
                                    <form method="POST" action="walk-in.php?step=3" id="wi-slot-form" class="wi-slots">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="select_slot">
                                        <input type="hidden" name="department" value="<?= $h($view_dep) ?>">
                                        <input type="hidden" name="doctor_id" value="<?= $chosen['id'] ?>">
                                        <h4>Free times with Dr. <?= $h($chosen['name']) ?></h4>
                                        <p>Taken times can't be picked. Lunch <?= $h(lunch_label()) ?> is skipped.</p>
                                        <div class="wi-sl" role="radiogroup" aria-label="Time">
                                            <?php foreach ($chosen['slots'] as $s): ?>
                                                <label class="<?= $s['free'] ? '' : 'taken' ?>">
                                                    <input type="radio" name="slot_start" value="<?= $h($s['t']) ?>" <?= $s['free'] ? '' : 'disabled' ?> <?= $s['t'] === $chosen_slot ? 'checked' : '' ?> required>
                                                    <span><?= $h(date('g:i A', strtotime($s['t']))) ?><?php if ($s['t'] === $chosen['next_free']): ?><small>Next free</small><?php endif; ?></span>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                    </form>
                                <?php else: ?>
                                    <div class="wi-empty">No doctor in <?= $h($view_dep) ?> can take a walk-in today.<?= count($tabs) > 1 ? ' Try another department tab.' : '' ?> See <a href="schedule-conflicts.php">Doctor Availability</a> for the next duty days.</div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </section>

                    <?php elseif ($step === '4'): ?>
                        <!-- ============ Step 4: confirm ============ -->
                        <section class="wi-card">
                            <h2>Check before booking</h2>
                            <p class="wi-hint">Read the details back to the patient. Once booked, they go straight into the doctor's queue.</p>
                            <div class="wi-sum">
                                <div class="wi-box">
                                    <h4>Patient <a href="walk-in.php?step=1">Change</a></h4>
                                    <div class="wi-big"><?= $h($patient['name']) ?></div>
                                    <p><?= $h(implode(' · ', array_filter([ucfirst((string) $patient['sex']), $age !== null ? $age . ' yrs' : null, $patient['is_child'] ? ($patient['g_phone'] ? phone_display($patient['g_phone']) : null) : ($patient['phone_number'] ? phone_display($patient['phone_number']) : null)]))) ?></p>
                                    <p><?= $patient['guardian_name'] ? 'Child of ' . $h($patient['guardian_name']) : $h(($patient['account_status'] === 'active' ? 'Online account' : 'Walk-in record') . ' · ' . (WI_PRIORITY[$lane] ?? 'Regular')) ?></p>
                                </div>
                                <div class="wi-box">
                                    <h4>Reason for visit <a href="walk-in.php?step=2">Change</a></h4>
                                    <div class="wi-big"><?= $h($walkin['symptom_description']) ?></div>
                                    <?php if (($walkin['symptom_details'] ?? '') !== ''): ?><p>“<?= $h($walkin['symptom_details']) ?>”</p><?php endif; ?>
                                    <?php if (($walkin['patient_notes'] ?? '') !== ''): ?><p>Note: <?= $h($walkin['patient_notes']) ?></p><?php endif; ?>
                                </div>
                                <div class="wi-box">
                                    <h4>Doctor <a href="walk-in.php?step=3">Change</a></h4>
                                    <div class="wi-big">Dr. <?= $h($walkin['doctor_name']) ?></div>
                                    <p><?= $h($walkin['confirmed_department']) ?><?= empty($walkin['department_override']) ? ' (suggested)' : ' (changed from ' . $h($walkin['recommended_department']) . ')' ?></p>
                                </div>
                                <div class="wi-box">
                                    <h4>Time <a href="walk-in.php?step=3">Change</a></h4>
                                    <div class="wi-big">Today · <?= $h(date('g:i', strtotime($walkin['slot_start']))) ?> – <?= $h(date('g:i A', strtotime($walkin['slot_end']))) ?></div>
                                    <p><?= $h(date('l, M j, Y', strtotime($walkin['slot_start']))) ?></p>
                                </div>
                            </div>
                            <form method="POST" action="walk-in.php?step=4" id="wi-confirm-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="confirm_booking">
                                <label class="wi-check">
                                    <input type="checkbox" name="confirm_read" value="1" required>
                                    <span><b>Details were read back to the patient<?= $lane !== 'regular' ? ' and their ' . $h(WI_PRIORITY[$lane]) . ' ID was seen' : '' ?>.</b><br>
                                        <span><?= $lane !== 'regular' ? 'Senior Citizen / PWD / IP patients are served first by classification.' : 'Senior Citizen / PWD / IP patients also show their ID.' ?></span></span>
                                </label>
                                <div class="wi-actions">
                                    <a class="wi-btn" href="walk-in.php?step=3">← Back</a>
                                    <button type="submit" class="wi-btn p">✓ Confirm &amp; book</button>
                                </div>
                            </form>
                        </section>

                    <?php elseif ($step === 'done'): ?>
                        <!-- ============ Booked ============ -->
                        <section class="wi-card wi-done">
                            <div class="wi-tick"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M20 6 9 17l-5-5" />
                                </svg></div>
                            <h2 style="font-size:22px">Walk-in booked</h2>
                            <p class="wi-hint"><?= $h(trim($done['first_name'] . ' ' . $done['last_name'])) ?> is in Dr. <?= $h(trim($done['doc_first'] . ' ' . $done['doc_last'])) ?>'s queue. The patient and the doctor were notified.</p>
                            <div class="wi-slip">
                                <div class="wi-qr" id="wi-qr" data-ref="<?= $h($done['ref']) ?>"></div>
                                <div>
                                    <div class="wi-slip-hosp">GabayMed · OMCDH Walk-in slip</div>
                                    <div class="wi-ref-l">Reference no.</div>
                                    <div class="wi-ref"><?= $h($done['ref']) ?></div>
                                    <div class="wi-kv2">
                                        <span>Patient</span><b><?= $h(trim($done['first_name'] . ' ' . $done['last_name'])) ?></b>
                                        <span>Doctor</span><b>Dr. <?= $h(trim($done['doc_first'] . ' ' . $done['doc_last'])) ?> · <?= $h($done['department_name']) ?></b>
                                        <span>Time</span><b><?= $h(date('M j, Y · g:i A', strtotime($done['slot_start']))) ?></b>
                                        <span>Classification</span><b><?= $h(WI_PRIORITY[$done['priority_type']] ?? 'Regular') ?></b>
                                        <?php // PhilHealth on the slip (2026-12-20): the answer, and what to bring when there's no number.
                                        $doneAns = ph_membership($done); ?>
                                        <span>PhilHealth</span><b><?= $doneAns === 'has_pin' ? '<span class="num">' . $h(ph_format($done['philhealth_id'])) . '</span>' : $h(ph_membership_label($doneAns) . ($doneAns === 'not_member' ? ' · PhilHealth desk can help register' : ($doneAns === 'member_no_pin' ? ' · bring PhilHealth ID or MDR next time' : ''))) ?></b>
                                    </div>
                                </div>
                                <?php if ($done['queue']): ?>
                                    <div class="wi-qno" title="Place in the doctor's queue now - served first by classification"><small>Queue</small><b>#<?= (int) $done['queue'] ?></b></div>
                                <?php endif; ?>
                            </div>
                            <div class="wi-done-acts">
                                <button type="button" class="wi-btn" onclick="window.print()">🖨 Print slip</button>
                                <a class="wi-btn" href="check-in.php">Patient Admission</a>
                                <a class="wi-btn p" href="walk-in.php">＋ Book another walk-in</a>
                            </div>
                        </section>
                    <?php endif; ?>
                </div>

                <?php if ($step !== 'done'): ?>
                    <aside class="wi-card wi-rail" aria-label="This walk-in">
                        <h3>This walk-in</h3>
                        <?php if ($wiPhoto): // Profile photo (2026-12-05) ?>
                            <div class="wi-photo" id="photo">
                                <?php if ($wiPhoto['profile_photo_path']): ?>
                                    <div class="wi-photo-face"><img src="patient-photo.php?patient_id=<?= (int) $wiPhoto['user_id'] ?>&amp;v=<?= (int) strtotime((string) $wiPhoto['profile_photo_set_at']) ?>" alt="Photo of <?= $h($wiPhoto['first_name'] . ' ' . $wiPhoto['last_name']) ?>"></div>
                                    <div>
                                        <p>Check that this is the person at the desk.</p>
                                        <button type="button" class="wi-btn sm" id="wiPhotoOpen">Take new photo</button>
                                    </div>
                                <?php else: ?>
                                    <div class="wi-photo-face none" aria-hidden="true"><?= $h(mb_strtoupper(mb_substr($wiPhoto['first_name'], 0, 1) . mb_substr($wiPhoto['last_name'], 0, 1))) ?></div>
                                    <div>
                                        <p>No photo on file yet.</p>
                                        <button type="button" class="wi-btn sm p" id="wiPhotoOpen">Take photo</button>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <?php if ($wiPhotoFlash): ?>
                                <p class="wi-photo-flash <?= $wiPhotoFlash['type'] === 'error' ? 'bad' : '' ?>" role="status"><?= $h($wiPhotoFlash['message']) ?></p>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php foreach ($sum as $i => [$label, $value, $sub, $href]): ?>
                            <div class="wi-r">
                                <div><small><?= $h($label) ?></small>
                                    <?php if ($value): ?><span class="v"><?= $h($value) ?><?php if ($sub !== ''): ?><em><?= $h($sub) ?></em><?php endif; ?></span>
                                    <?php else: ?><span class="e">Not yet</span><?php endif; ?></div>
                                <?php if ($value && $stepReady[min(4, $i === 0 ? 1 : ($i === 1 ? 2 : 3))]): ?><a href="<?= $href ?>">Change</a><?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                        <div class="wi-foot">
                            <?php if ($railNext): ?>
                                <button type="submit" class="wi-btn p" form="<?= $railNext[0] ?>" id="wi-next"><?= $h($railNext[1]) ?></button>
                            <?php endif; ?>
                            <?php if ($railBack): ?>
                                <a class="wi-btn" href="<?= $railBack[0] ?>">← <?= $h($railBack[1]) ?></a>
                            <?php endif; ?>
                            <a class="wi-over" href="walk-in.php">Start over</a>
                        </div>
                    </aside>
                <?php endif; ?>
            </div>

            <?php if ($wiPhoto): $wiReplacing = (bool) $wiPhoto['profile_photo_path']; ?>
                <!-- Take photo (2026-12-05): the shared camera pop-up
                     (assets/js/photo-capture.js) opens on top of this dialog;
                     without a camera API it falls back to the phone camera.
                     A NEW photo for a patient who has one: camera only, and
                     staff confirm the patient is at the desk. -->
                <dialog class="wi-photo-dlg" id="wiPhotoDlg" aria-labelledby="wiPhotoTitle">
                    <form method="POST" action="walk-in.php?step=<?= $h($step) ?>" enctype="multipart/form-data" id="wiPhotoForm">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="walkin_add_photo">
                        <input type="hidden" name="back_step" value="<?= $h($step) ?>">
                        <div class="wi-photo-dlg-head">
                            <h3 id="wiPhotoTitle"><?= $wiReplacing ? 'New photo of ' : 'Photo of ' ?><?= $h($wiPhoto['first_name'] . ' ' . $wiPhoto['last_name']) ?></h3>
                            <button type="button" class="wi-btn sm" data-wi-photo-close aria-label="Close">&times;</button>
                        </div>
                        <div class="wi-photo-stage">
                            <img id="wiPhotoPreview" alt="The photo to save" hidden>
                            <p id="wiPhotoEmpty"><?= $wiReplacing ? 'Take a new photo of the patient with the webcam. It replaces the current one.' : 'Take a photo with the webcam, or upload one.' ?></p>
                        </div>
                        <p class="wi-photo-err" id="wiPhotoErr" role="alert" hidden></p>
                        <div class="wi-photo-tools">
                            <button type="button" class="wi-btn p" id="wiPhotoTake">Take photo</button>
                            <?php if (!$wiReplacing): ?>
                                <input type="file" id="wiPhotoFile" name="photo" class="wi-photo-input" accept="image/jpeg,image/png">
                                <label for="wiPhotoFile" class="wi-btn">Upload a file</label>
                            <?php endif; ?>
                            <!-- Fallback when the browser has no camera API: opens the phone camera. -->
                            <input type="file" id="wiPhotoCamera" name="photo_camera" class="wi-photo-input" accept="image/jpeg,image/png" capture="user" tabindex="-1" aria-hidden="true">
                        </div>
                        <ul class="wi-photo-rules">
                            <?php foreach (PP_RULES as $rule): ?><li><?= $h($rule) ?></li><?php endforeach; ?>
                        </ul>
                        <?php if ($wiReplacing): ?>
                            <label class="wi-photo-consent"><input type="checkbox" name="photo_present" value="1" required> <span>The patient is here at the desk, and this photo is of them.</span></label>
                        <?php endif; ?>
                        <label class="wi-photo-consent"><input type="checkbox" name="photo_consent" value="1" required> <span>The patient (or parent) agreed. <?= $h(PP_CONSENT_TEXT) ?></span></label>
                        <div class="wi-photo-foot">
                            <button type="button" class="wi-btn" data-wi-photo-close>Cancel</button>
                            <button type="submit" class="wi-btn p" id="wiPhotoSave" disabled><?= $wiReplacing ? 'Save new photo' : 'Save photo' ?></button>
                        </div>
                    </form>
                </dialog>
            <?php endif; ?>

            <footer class="page-footer">
                <p>&copy; <?= date("Y") ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>
    <script src="../assets/js/doctor-dashboard.js"></script>
    <script>
        window.formFieldErrors = <?= json_encode($walkin_field_errors ?: new stdClass()) ?>;
    </script>
    <script src="../assets/js/address-picker.js"></script>
    <script src="../assets/js/location-finder.js"></script>
    <!-- Typing rules: +63 mobile, letters-only names (2026-10-15). -->
    <script src="../assets/js/input-guard.js"></script>
    <script src="../assets/js/symptom-picker.js?v=<?= @filemtime(__DIR__ . '/../assets/js/symptom-picker.js') ?>"></script>
    <?php if ($step === 'done'): ?>
        <script src="../assets/js/qrcode.min.js"></script>
        <script>
            (function() {
                var box = document.getElementById('wi-qr');
                if (box && window.QRCode) {
                    // The QR is drawn on a canvas, which can't read var(): pass the real colours.
                    var tokens = getComputedStyle(document.documentElement);
                    new QRCode(box, {
                        text: box.dataset.ref,
                        width: 150,
                        height: 150,
                        colorDark: tokens.getPropertyValue('--gm-dark-800').trim() || 'black',
                        colorLight: tokens.getPropertyValue('--gm-white').trim() || 'white',
                        correctLevel: QRCode.CorrectLevel.M
                    });
                }
            })();
        </script>
    <?php endif; ?>
    <script>
        // PhilHealth answer (2026-12-20): only "Has a PhilHealth number" opens the number box.
        document.querySelectorAll('[data-wi-ph]').forEach(function(box) {
            function sync() {
                var r = box.querySelector('input[name="ph_membership"]:checked'),
                    v = r ? r.value : '',
                    pin = box.querySelector('[data-wi-ph-pin]');
                pin.hidden = v !== 'has_pin';
                pin.querySelectorAll('input').forEach(function(i) {
                    i.disabled = v !== 'has_pin';
                    if (i.type === 'text') i.required = v === 'has_pin';
                });
                box.querySelectorAll('[data-wi-ph-hint]').forEach(function(p) {
                    p.hidden = p.dataset.wiPhHint !== v;
                });
            }
            box.addEventListener('change', sync);
            sync();
        });
    </script>
    <script>
        (function() {
            // Age from the birthdate (new patient form).
            var bd = document.getElementById('wi-birthdate'),
                age = document.getElementById('wi-age');

            function showAge() {
                if (!bd || !age) return;
                if (!bd.value) {
                    age.value = '';
                    return;
                }
                var b = new Date(bd.value + 'T00:00:00'),
                    t = new Date();
                var y = t.getFullYear() - b.getFullYear(),
                    m = t.getMonth() - b.getMonth();
                if (m < 0 || (m === 0 && t.getDate() < b.getDate())) {
                    y--;
                    m += 12;
                }
                if (t.getDate() < b.getDate()) {
                    m = (m + 11) % 12;
                }
                age.value = y >= 1 ? y + (y === 1 ? ' year' : ' years') : (m >= 1 ? m + (m === 1 ? ' month' : ' months') : 'under 1 month');
            }
            if (bd) {
                bd.addEventListener('input', showAge);
                bd.addEventListener('change', showAge);
                showAge();
            }

            // Who is already on file with this mobile number.
            var phone = document.getElementById('wi-phone'),
                found = document.getElementById('wi-found');
            if (!phone || !found) return;
            var forChild = phone.dataset.for === 'child',
                timer = null,
                last = '';

            function esc(s) {
                var d = document.createElement('div');
                d.textContent = s;
                return d.innerHTML;
            }

            function show(cls, html) {
                found.className = 'wi-found' + (cls ? ' ' + cls : '');
                found.innerHTML = html;
                found.hidden = false;
            }

            function look() {
                var v = (phone.value || '').replace(/\D/g, '');
                if (v.length !== 10) {
                    found.hidden = true;
                    last = '';
                    return;
                }
                if (v === last) return;
                last = v;
                fetch('walk-in.php?lookup=phone&phone=' + encodeURIComponent(v), {
                        credentials: 'same-origin'
                    })
                    .then(function(r) {
                        return r.json();
                    })
                    .then(function(d) {
                        if (d.state === 'staff') {
                            show('is-bad', '<span>This mobile number belongs to a staff account — check the number.</span>');
                            return;
                        }
                        if (forChild) {
                            if (d.state !== 'found') {
                                show('is-warn', '<span>No patient has this number yet. Register the parent first under <a href="walk-in.php?step=1&amp;new=adult">Adult</a>, then add the child.</span>');
                                return;
                            }
                            if (d.minor) {
                                show('is-bad', '<span>' + esc(d.name) + ' is under 18 — a parent / guardian must be an adult.</span>');
                                return;
                            }
                            show('', '<span>✓ Found on file: <b>' + esc(d.name) + '</b> · ' + esc(d.kind) + (d.children.length ? ' · already parent of <b>' + esc(d.children.join(', ')) + '</b>' : '') + '. The child will be added to their family.</span>');
                            return;
                        }
                        if (d.state !== 'found') {
                            found.hidden = true;
                            return;
                        }
                        show('', '<span>ℹ This mobile number is already on file for <b>' + esc(d.name) + '</b> (' + esc(d.kind.toLowerCase()) + '). Saving uses that record instead of making a copy.</span>' +
                            '<button type="submit" class="wi-btn p sm" form="wi-use-form">Use that record</button>');
                        document.getElementById('wi-use-id').value = d.id;
                    })
                    .catch(function() {
                        found.hidden = true;
                    });
            }
            phone.addEventListener('input', function() {
                clearTimeout(timer);
                timer = setTimeout(look, 350);
            });
            look();
        })();
    </script>
    <?php if ($wiPhoto): ?>
        <script src="../assets/js/photo-capture.js?v=<?= @filemtime(__DIR__ . '/../assets/js/photo-capture.js') ?>"></script>
        <script>
            // Take photo (2026-12-05). The camera pop-up (photo-capture.js)
            // puts its JPEG into the file input, so the form posts a normal
            // upload; the server checks the type and crops it to a square.
            // Every photo is quality-checked (PhotoCapture.checkFile: too
            // small / too dark / too bright / blurry); a rejected one is shown
            // with its reason, is NOT saved, and the button reads "Retake
            // photo". The server checks again (pp_store_upload).
            (function() {
                const dlg = document.getElementById('wiPhotoDlg');
                const openBtn = document.getElementById('wiPhotoOpen');
                if (!dlg || !openBtn) return;
                const preview = document.getElementById('wiPhotoPreview');
                const empty = document.getElementById('wiPhotoEmpty');
                const err = document.getElementById('wiPhotoErr');
                const take = document.getElementById('wiPhotoTake');
                const cam = document.getElementById('wiPhotoCamera');
                // No file input when taking a NEW photo (camera only): the
                // camera pop-up then fills the camera input itself.
                const file = document.getElementById('wiPhotoFile');
                const target = file || cam;
                const save = document.getElementById('wiPhotoSave');
                let url = null;
                let seq = 0;

                function say(text) {
                    err.textContent = text || '';
                    err.hidden = !text;
                }

                // state: none | checking | ok | bad
                function render(state, message) {
                    say(state === 'bad' ? message : '');
                    preview.hidden = !url;
                    empty.hidden = !!url;
                    if (state === 'checking') {
                        empty.hidden = true;
                    }
                    preview.classList.toggle('wi-photo-bad', state === 'bad');
                    save.disabled = state !== 'ok';
                    take.textContent = state === 'none' ? 'Take photo' : 'Retake photo';
                }

                function showFile(f) {
                    const my = ++seq;
                    if (url) URL.revokeObjectURL(url);
                    url = null;
                    if (!f) return render('none');
                    let problem = '';
                    if (['image/jpeg', 'image/png'].indexOf(f.type) === -1) problem = 'The photo must be a JPG or PNG picture.';
                    else if (f.size > <?= PP_MAX_BYTES ?>) problem = 'The photo is too large - up to 5 MB.';
                    if (problem) {
                        cam.value = '';
                        if (file) file.value = '';
                        return render('bad', problem);
                    }
                    url = URL.createObjectURL(f);
                    preview.src = url;
                    render('checking');
                    window.PhotoCapture.checkFile(f).then(function(res) {
                        if (my !== seq) return; // a newer photo came in
                        if (res.ok) return render('ok');
                        // Shown with its reason, but not saved.
                        cam.value = '';
                        if (file) file.value = '';
                        render('bad', res.message);
                    });
                }

                openBtn.addEventListener('click', function() {
                    dlg.showModal ? dlg.showModal() : dlg.setAttribute('open', '');
                });
                take.addEventListener('click', function() {
                    window.PhotoCapture.open({
                        title: 'Photo of the patient',
                        onUse: function(photo) {
                            if (!window.PhotoCapture.putInInput(target, photo)) cam.click();
                            take.focus();
                        },
                        onError: function(message) {
                            say(message);
                            take.focus();
                        },
                        onFallback: function() {
                            cam.click();
                        }
                    });
                });
                cam.addEventListener('change', function() {
                    if (cam.files.length && file) file.value = '';
                    showFile(cam.files[0] || null);
                });
                if (file) {
                    file.addEventListener('change', function() {
                        if (file.files.length) cam.value = '';
                        showFile(file.files[0] || null);
                    });
                }
                dlg.querySelectorAll('[data-wi-photo-close]').forEach(function(b) {
                    b.addEventListener('click', function() {
                        dlg.close ? dlg.close() : dlg.removeAttribute('open');
                    });
                });
                dlg.addEventListener('close', function() {
                    window.PhotoCapture.close();
                    openBtn.focus();
                });
                document.getElementById('wiPhotoForm').addEventListener('submit', function() {
                    save.disabled = true;
                    save.textContent = 'Saving…';
                });
            })();
        </script>
    <?php endif; ?>
</body>

</html>
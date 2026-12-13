<?php
// patient/book-appointment-actions.php
// JSON action endpoint backing the single-page booking form on
// patient/book-appointment.php. Mirrors the *-actions.php pattern already
// established elsewhere in this app (see admin/doctor-schedule-actions.php):
// one action-routed JSON endpoint, CSRF-checked, prepared statements only.
// Because the filename ends in "-actions.php", auth_guard.php's
// require_role() already knows to respond with JSON on an auth failure
// instead of redirecting - see is_json_action_endpoint() there.
//
// IMPORTANT: this endpoint ONLY powers the progressive UI - match checked
// symptoms to a department, auto-assign a doctor, and return that
// doctor's open-slot grid. It never writes to the database. The actual
// appointment INSERT still happens in book-appointment.php's
// "confirm_booking" handler, which re-validates everything from scratch
// rather than trusting anything computed here. That keeps the same
// "never trust the client" guarantee the old session-based wizard had,
// without needing session step state.
//
// REWORKED 2026-09-16: department/doctor are no longer patient choices.
// The old 3-action flow (recommend_department from free text -> get_doctors
// for a chosen/overridden department -> get_slots for a chosen doctor) is
// replaced by ONE action, match_symptoms, that does all three server-side:
// match checked symptom checkboxes to a department (symptom_catalog.php),
// pick the least-busy active doctor in that department who actually has
// an open slot in the booking window, and hand back that doctor's slot
// grid in the same shape get_slots used to return. get_slots itself is
// kept (not everything that built it is gone - includes/slot_grid.php's
// build_doctor_slot_grid() is still exactly what match_symptoms calls)
// in case a future flow (e.g. advance booking) needs to re-fetch a
// specific doctor's grid directly.

require_once '../includes/auth_guard.php';
require_role('patient');
require_once '../config/db.php';
require_once 'includes/symptom_catalog.php';
require_once '../includes/csrf.php';
require_once '../includes/hospital_info.php'; // front desk phone (2026-10-17)
require_once '../includes/schedule_resolver.php';
require_once '../includes/slot_grid.php';

// How many days ahead the booking calendar shows, counting from today.
// NOTE: build_doctor_slot_grid() (includes/slot_grid.php) must accept this
// many days - if it clamps to booking_window_days, raise that limit there.
const BOOKING_CALENDAR_DAYS = 90;

header('Content-Type: application/json');

function respond($data, $status = 200)
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond(['success' => false, 'error' => 'Invalid request method.'], 405);
}

$submittedToken = $_POST['csrf_token'] ?? '';
$expectedToken = $_SESSION['csrf_token'] ?? '';
if ($expectedToken === '' || !hash_equals($expectedToken, $submittedToken)) {
    respond(['success' => false, 'error' => 'Your session expired. Please refresh the page and try again.'], 403);
}

// "Who is this appointment for?" (2026-10-12, family members): the
// account holder or one of their linked children - never anyone else.
require_once '../includes/family.php';
$patient_id = (int) $_SESSION['user_id'];
$bookingFor = (int) ($_POST['booking_for'] ?? $_SESSION['booking_for'] ?? $patient_id);
if ($bookingFor !== $patient_id) {
    if (!family_can_act_for($conn, $patient_id, $bookingFor)) {
        respond(['success' => false, 'error' => 'You can only book for yourself or a child in My Family.'], 403);
    }
    $patient_id = $bookingFor;
}

// A blocked/confined account means nothing on this page should be
// actionable - re-check here too, not just on the page's initial load, in
// case it changed mid-session (staff blocked the account, etc.).
$stmt = $conn->prepare("SELECT status FROM users WHERE user_id = ? LIMIT 1");
$stmt->bind_param("i", $patient_id);
$stmt->execute();
$account_status = $stmt->get_result()->fetch_assoc()['status'] ?? '';
$stmt->close();

if (in_array($account_status, ['blocked', 'confined'], true)) {
    respond(['success' => false, 'error' => 'This person cannot be booked right now. Please refresh the page.'], 403);
}

// One active appointment total, system-wide (see book-appointment.php's
// $active_appointments header comment for the policy history).
$stmt = $conn->prepare("SELECT appointment_id FROM appointments WHERE patient_id = ? AND status IN ('pending','confirmed') LIMIT 1");
$stmt->bind_param("i", $patient_id);
$stmt->execute();
$has_pending = $stmt->get_result()->fetch_assoc();
$stmt->close();

if ($has_pending) {
    respond(['success' => false, 'error' => 'There is already an appointment scheduled for this person. Please refresh the page.'], 403);
}

function has_active_appointment_in_department(mysqli $conn, int $patientId, int $departmentId): bool
{
    $stmt = $conn->prepare("
        SELECT appointment_id FROM appointments
        WHERE patient_id = ? AND department_id = ? AND status IN ('pending', 'confirmed')
        LIMIT 1
    ");
    $stmt->bind_param("ii", $patientId, $departmentId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return (bool) $row;
}

$action = $_POST['action'] ?? '';

switch ($action) {

    // ------------------------------------------------------------
    // Symptoms -> department -> auto-assigned doctor -> that doctor's
    // slot grid, all in one round trip. See this file's header comment
    // for why this replaced the old 3-action flow.
    // ------------------------------------------------------------
    case 'match_symptoms': {
            $submittedKeys = $_POST['symptoms'] ?? [];
            if (!is_array($submittedKeys)) {
                $submittedKeys = [];
            }

            // Calendar picker (2026-10-30): the patient now picks any date from
            // a calendar, so the grid always covers one fixed window starting
            // today (BOOKING_CALENDAR_DAYS) instead of the old "soonest" /
            // "specific month" windows. start_date / num_days from an older
            // cached copy of book-appointment.js are ignored on purpose.
            $startDate = null;
            $numDays = BOOKING_CALENDAR_DAYS;

            // Patient's sex: pregnancy / women's health items are refused
            // for a male patient (2026-09-27, symptom_allowed_for_sex()).
            // Birthdate (2026-10-12): "I'm not sure" goes to Pediatrics for
            // a child, Internal Medicine otherwise.
            $sexStmt = $conn->prepare("SELECT sex, birthdate FROM users WHERE user_id = ?");
            $sexStmt->bind_param("i", $patient_id);
            $sexStmt->execute();
            $patientRow = $sexStmt->get_result()->fetch_assoc() ?: [];
            $sexStmt->close();
            $patientSex = $patientRow['sex'] ?? null;
            $patientBirthdate = $patientRow['birthdate'] ?? null;
            // Sex is required (2026-10-10) - set it in My Profile first.
            if (!in_array(strtolower((string) $patientSex), ['male', 'female'], true)) {
                respond(['success' => false, 'error' => 'Please set your sex in My Profile before booking.'], 422);
            }

            $match = match_department_from_symptoms($submittedKeys, $patientSex, $patientBirthdate);
            if (!$match['success']) {
                respond(['success' => false, 'error' => $match['error']], 422);
            }
            // "Describe your concern" is required for "Other" / "I'm not
            // sure" (2026-10-12). Checked again on the final submit.
            $textError = validate_symptom_texts($match, trim((string) ($_POST['symptom_details'] ?? '')), trim((string) ($_POST['patient_notes'] ?? '')));
            if ($textError) {
                respond(['success' => false, 'error' => $textError], 422);
            }

            $departmentName = $match['department'];

            $stmt = $conn->prepare("SELECT department_id FROM departments WHERE department_name = ? AND is_active = 1");
            $stmt->bind_param("s", $departmentName);
            $stmt->execute();
            $deptRow = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$deptRow) {
                // Shouldn't happen - the catalog only contains active
                // departments - but if a department gets deactivated out
                // from under an already-loaded page, fail closed rather
                // than matching something no longer bookable.
                respond(['success' => false, 'error' => 'This type of care is not currently available for booking. Please contact the front desk.'], 422);
            }
            $departmentId = (int) $deptRow['department_id'];

            if (has_active_appointment_in_department($conn, $patient_id, $departmentId)) {
                respond([
                    'success' => false,
                    'error' => "You already have an active appointment in this department. Cancel it first, or visit the front desk for anything else.",
                ], 403);
            }

            $stmt = $conn->prepare("
                SELECT u.user_id, u.first_name, u.last_name
                FROM users u
                WHERE u.role = 'doctor' AND u.is_active = 1 AND u.department_id = ?
                ORDER BY u.last_name, u.first_name
            ");
            $stmt->bind_param("i", $departmentId);
            $stmt->execute();
            $doctors = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();

            // No active doctors at all in this department - terminate
            // right here rather than pretending there's a date/time step
            // to move on to.
            if (empty($doctors)) {
                respond([
                    'success' => true,
                    'department' => $departmentName,
                    'matched_labels' => $match['matched_labels'],
                    'no_doctors' => true,
                    'message' => 'There are currently no doctors available for this concern. Please contact the front desk at ' . hospital_info()['phone'] . ', or visit in person.',
                ]);
            }

            // Auto-assign: least booked this week first, so appointments
            // spread evenly across doctors in the department rather than
            // always landing on the first one alphabetically.
            foreach ($doctors as &$doc) {
                $stmt = $conn->prepare("
                    SELECT COUNT(*) AS booked_count FROM appointments
                    WHERE doctor_id = ? AND status IN ('pending','confirmed','completed')
                      AND slot_start >= CURDATE() AND slot_start < DATE_ADD(CURDATE(), INTERVAL 7 DAY)
                ");
                $stmt->bind_param("i", $doc['user_id']);
                $stmt->execute();
                $doc['booked_this_week'] = (int) $stmt->get_result()->fetch_assoc()['booked_count'];
                $stmt->close();
            }
            unset($doc);

            usort($doctors, fn($a, $b) => $a['booked_this_week'] <=> $b['booked_this_week']);

            // Walk the least-busy-first list and hand back the first
            // doctor who actually has an open slot in the booking window
            // - "least busy" alone isn't enough, since the least-busy
            // doctor could still be fully booked out if they work fewer
            // days than everyone else.
            // Also note whether ANY doctor has even one duty date in the
            // window (2026-12-08): with the duty calendar as the only
            // schedule, "no dates at all" means next month's calendar isn't
            // set yet - not that everyone is fully booked.
            $anyDutyDate = false;
            foreach ($doctors as $doc) {
                $grid = build_doctor_slot_grid($conn, (int) $doc['user_id'], $numDays, $startDate);
                if ($grid && !$anyDutyDate) {
                    foreach ($grid['days'] as $gd) {
                        if (!empty($gd['on_duty'])) {
                            $anyDutyDate = true;
                            break;
                        }
                    }
                }
                if ($grid && grid_has_open_slot($grid)) {
                    respond([
                        'success' => true,
                        'department' => $departmentName,
                        'matched_labels' => $match['matched_labels'],
                        'no_doctors' => false,
                        'doctor_id' => (int) $doc['user_id'],
                        'doctor_name' => trim($doc['first_name'] . ' ' . $doc['last_name']),
                        'grid' => $grid,
                    ]);
                }
            }

            // Every doctor in the department exists but nobody has a real
            // opening in the booking window - terminate the same way as
            // the "no doctors at all" case above, with a message that
            // reflects what actually happened.
            //
            // FIXED 2026-09-17: this used to hardcode "over the next
            // couple of weeks" regardless of which window was actually
            // being searched - misleading when the patient had picked a
            // specific future month (advance booking) rather than the
            // normal rolling window. Now reflects whichever was actually
            // searched.
            $windowLabel = 'over the next ' . (int) round(BOOKING_CALENDAR_DAYS / 30) . ' months';
            if (!$anyDutyDate) {
                respond([
                    'success' => true,
                    'department' => $departmentName,
                    'matched_labels' => $match['matched_labels'],
                    'no_doctors' => true,
                    'no_dates_yet' => true,
                    'message' => 'No available dates yet. The doctors\' duty schedule for the coming dates hasn\'t been posted - please check again later, or contact the front desk at ' . hospital_info()['phone'] . '.',
                ]);
            }
            respond([
                'success' => true,
                'department' => $departmentName,
                'matched_labels' => $match['matched_labels'],
                'no_doctors' => true,
                // "have no open times" (2026-10-16): also true when the doctors
                // simply have no schedule set yet - "fully booked" was wrong then.
                'message' => "There are no open appointment times for this concern {$windowLabel}. Please contact the front desk at " . hospital_info()['phone'] . ", or visit in person.",
            ]);
        }

        // ------------------------------------------------------------
        // Kept for direct re-fetching of one specific doctor's grid
        // (e.g. a future "advance booking" mode) - not called by the
        // normal symptom-checkbox flow above, which gets its grid
        // straight from match_symptoms instead. Mirrors the exact rules
        // the old render-time grid (and the final re-validation) both
        // use: lunch break excluded, on-duty days from the shared
        // schedule resolver, day marked full once max_patients is hit.
        // ------------------------------------------------------------
    case 'get_slots': {
            $doctor_id = (int) ($_POST['doctor_id'] ?? 0);
            $numDays = isset($_POST['num_days']) ? max(1, min(60, (int) $_POST['num_days'])) : null;

            $doctor_department_id = get_doctor_department_id($conn, $doctor_id);
            if ($doctor_department_id !== null && has_active_appointment_in_department($conn, $patient_id, $doctor_department_id)) {
                respond([
                    'success' => false,
                    'error' => "You already have an active appointment in this doctor's department. Cancel it first, or choose a different department.",
                ], 403);
            }

            $grid = build_doctor_slot_grid($conn, $doctor_id, $numDays);
            if (!$grid) {
                respond(['success' => false, 'error' => 'Please select a valid doctor.'], 422);
            }

            respond(array_merge(['success' => true], $grid));
        }

    default:
        respond(['success' => false, 'error' => 'Unknown action.'], 400);
}

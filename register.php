<?php
// register.php
// Public registration page — PATIENTS ONLY.
// Doctors and Admins/Pharmacists are created later by an Admin from inside the system.
//
// USERNAME (2026-09-27): patients choose a username here and sign in with
// it (or their email). The mobile number is still required - it's how the
// hospital reaches them, and how a walk-in patient's existing hospital
// record (account_status 'guest') gets linked to this new online account
// instead of creating a duplicate - but it is no longer the login.
// Rules and helpers: includes/username.php.
//
// REDESIGN (2026-09-28, panel revision): one centered card in four
// sections - Personal Information, Contact Details, Health, Sign-in
// Details (layout in assets/css/register.css). Everything is REQUIRED
// except Middle Name ("only option is middle name"; column added by
// 043_middle_name.sql) - that now includes email, address, PhilHealth ID,
// date of birth and sex, all checked here on the server, not just by the
// browser. The Priority Lane choice was removed from the form for now:
// new accounts start as Regular, and the front desk records a senior /
// PWD / IP priority when they verify the ID (staff/edit-priority.php).
// A linked walk-in record keeps whatever priority the front desk set.
//
// ADDRESS (2026-09-29, panel revision; columns from
// 045_structured_address.sql): Region > Province > City/Municipality >
// Barangay are dropdowns loaded from the PSGC API by
// assets/js/address-picker.js, plus House No. / Street / Purok and a
// 4-digit Postal Code. If the API can't be reached the same fields become
// text boxes. Each part is saved in its own column, and users.address -
// what every other page shows - is built from them.
//
// SIGN-UP VERIFICATION (2026-10-14, panel revision; 058_signup_verification.sql,
// includes/registration.php): this page no longer creates the account. It
// checks the form, saves a SIGN-UP REQUEST with a new section 5 "Valid ID"
// (ID type, ID number, photo / scan of the front, optional back, consent)
// and emails a 6-digit code, then goes to register-verify.php. Once the code
// is entered the front desk checks the ID (staff/id-verification.php); only
// their approval creates the account - or links the walk-in record with the
// same mobile number, as this page used to. Until then the person can't
// sign in. A username / email / mobile number held by a sign-up in progress
// can't be used by another one.
//
// PROFILE PHOTO (2026-12-05, sql/profile_photos_2026-12-05.sql,
// includes/profile_photos.php): a new section 5 "Your photo" (the Valid ID
// is now section 6). A selfie from the phone camera or a file, JPG / PNG up
// to 5 MB, cropped to a square on the server, with a required consent. The
// front desk compares it with the ID; on approval it becomes the account's
// profile photo, which is kept after the ID scans are deleted.
// "Take photo" opens the camera pop-up on every device (assets/js/photo-capture.js);
// without getUserMedia it falls back to the phone-camera file input.
// "I agree" comes FIRST: both photo buttons stay off until it is ticked, and
// the form can't be sent without it (checked here on the server too). Every
// photo - camera or file - is quality-checked in the browser (too small, too
// dark, too bright, blurry) and again on the server before it is saved
// (pp_store_upload in includes/profile_photos.php).
//
// PRIVACY NOTICE + TERMS OF USE (2026-12-06, sql/terms_consent_2026-12-06.sql):
// a required box above the submit button links to privacy.php and terms.php
// (new tab). Checked on the server (reg_error 'terms_consent'); the time is
// saved as registration_requests.terms_accepted_at and copied to
// users.terms_accepted_at on approval (reg_approve).
//
// EDIT MODE (2026-12-08): register.php?edit=1 - the "Change" link on the
// code screen (register-verify.php) - reopens THIS browser's sign-up that is
// still waiting for its code, with every field filled in from the saved
// request, so a mistyped email or number can be fixed before the account is
// made. The photo and ID files stay unless a new one is chosen; the password
// stays if both password boxes are left blank. Saving updates the same
// request (no new one). A new code is sent only when the place the last one
// went to changed (the number for SMS, the email for email).
//
// PHILHEALTH (2026-12-08, sql/philhealth_verification_2026-12-08.sql,
// includes/philhealth.php): its own required item in section 3 Health, not
// a Valid ID type. The PIN first (mask 12-345678901-2, saved as 12 digits,
// refused if another record or sign-up has it - without saying whose), then
// the PhilHealth ID card (front + back) or the MDR (one page); those uploads
// stay off until the PIN has 12 digits. The Valid ID uploads likewise wait
// for the ID number (4-30 letters, digits, dashes). The front desk checks
// both on staff/id-verification.php.
//
// PHILHEALTH ANSWER (2026-12-20, sql/philhealth_membership_2026-12-20.sql):
// the number is optional now, but one of three answers is REQUIRED -
// "I have my PhilHealth number", "I'm a member, but I don't have my number
// right now", "I'm not a PhilHealth member yet" (replaces the 2026-12-17
// "I don't have my PhilHealth number yet" tick box). Only the first one
// opens the number box and the card / MDR uploads. Saved as
// registration_requests.philhealth_membership and copied to users on
// approval (reg_approve).

// Needed for CSRF (added 2026-08-08, see below) - this page never called
// it before since it's otherwise a no-login page with nothing else to
// track in a session. Must run before any HTML output, same requirement
// as includes/auth_guard.php's own session_start(). Without this, the
// token embedded in the form on page load and the token read back on
// submission belong to two disconnected, non-persisted sessions, so
// EVERY submission - not just forged ones - would fail csrf_token()'s
// check, since $_SESSION['csrf_token'] would be empty again on each
// request.
require_once __DIR__ . '/includes/error_handler.php'; // crash page + error reference (2026-12-17)
require_once __DIR__ . '/includes/session.php'; // HttpOnly + SameSite cookie (2026-12-15)
gm_session_start();

require_once 'config/db.php';
require_once 'includes/csrf.php';
require_once 'includes/username.php';
require_once 'includes/address.php';
require_once 'includes/family.php';
require_once 'includes/registration.php';
require_once 'includes/profile_photos.php';
require_once 'includes/input_rules.php';

reg_cleanup($conn);

// Edit mode (see the header): only this browser's own sign-up, and only while
// it's still waiting for its code.
$editReq = null;
if (isset($_GET['edit']) || !empty($_POST['edit_request'])) {
    $editRid = (int) ($_SESSION['reg_request_id'] ?? 0);
    $editRow = $editRid > 0 ? reg_load($conn, $editRid) : null;
    if (!$editRow || $editRow['status'] !== 'email_pending') {
        header('Location: register-verify.php');
        exit;
    }
    $editReq = $editRow;
}
$editId = $editReq ? (int) $editReq['request_id'] : 0;
if ($editReq && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    // Fill the form from the saved request (addresses are restored by name).
    $_POST = [
        'first_name' => $editReq['first_name'], 'middle_name' => (string) $editReq['middle_name'], 'last_name' => $editReq['last_name'],
        'birthdate' => $editReq['birthdate'], 'sex' => $editReq['sex'], 'phone_number' => $editReq['phone_number'],
        'email' => $editReq['email'], 'philhealth_id' => ph_format($editReq['philhealth_id']), 'username' => $editReq['username'],
        'ph_doc_type' => (string) $editReq['philhealth_doc_type'],
        'ph_membership' => trim((string) $editReq['philhealth_id']) !== '' ? 'has_pin' : (string) $editReq['philhealth_membership'],
        'address_region' => (string) $editReq['address_region'], 'address_province' => (string) $editReq['address_province'],
        'address_city' => (string) $editReq['address_city'], 'address_barangay' => (string) $editReq['address_barangay'],
        'address_street' => (string) $editReq['address_street'], 'address_postal_code' => (string) $editReq['address_postal_code'],
        'address_psgc_code' => (string) $editReq['address_psgc_code'],
        'id_type' => $editReq['id_type'], 'id_number' => $editReq['id_number'],
        'selfie_consent' => '1', 'id_consent' => '1', 'terms_consent' => '1',
    ];
}

$errors = [];
// Field-level errors (2026-09-30): which input each error belongs to, so
// the form can outline that field in red with its message under it. The
// full list still shows at the top of the form.
$field_errors = [];
function reg_error(string $field, string $message): void
{
    global $errors, $field_errors;
    $errors[] = $message;
    if (!isset($field_errors[$field])) {
        $field_errors[$field] = $message;
    }
}

if (!empty($_SESSION['csrf_flash'])) {
    $errors[] = $_SESSION['csrf_flash']['message'];
    unset($_SESSION['csrf_flash']);
}

// This block only runs when the form is submitted (POST request)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // CSRF (settled 2026-08-08): registration was missing this entirely,
    // despite includes/csrf.php's own doc comment saying it's "checked on
    // every state-changing POST" - creating a new users row is
    // unambiguously that. Not a classic session-riding CSRF (registration
    // needs no prior session to exploit), but a real, narrower risk
    // remains: a hidden auto-submitting form on another site could
    // silently register an account under a VICTIM's real phone number
    // with a password the attacker chose, before the real owner ever
    // gets to register with their own number. Redirects back to this
    // same page rather than a generic error page, matching how the rest
    // of this form already re-renders with $errors on any failure.
    require_csrf('register.php');

    // Step 1: Collect and clean up the submitted values
    // trim() removes accidental leading/trailing spaces
    $first_name   = trim($_POST['first_name'] ?? '');
    $middle_name  = trim($_POST['middle_name'] ?? '');
    $last_name    = trim($_POST['last_name'] ?? '');
    $username     = username_normalize($_POST['username'] ?? '');
    $phone_number = trim($_POST['phone_number'] ?? '');
    $email        = trim($_POST['email'] ?? '');
    $birthdate    = trim($_POST['birthdate'] ?? '');
    $philhealth_id = trim($_POST['philhealth_id'] ?? '');
    // PhilHealth document (2026-12-08): card (front + back) or MDR (one page).
    $ph_doc_type  = trim($_POST['ph_doc_type'] ?? '');
    // PhilHealth answer (2026-12-20): required, one of three. Anything but
    // "I have my PhilHealth number" goes through without a number or
    // document; the front desk can add the number later at check-in.
    $ph_membership = ph_membership_posted($_POST['ph_membership'] ?? '');
    $ph_none      = $ph_membership !== 'has_pin';
    $sex          = trim($_POST['sex'] ?? '');
    // Address parts (see header note): read, checked and composed by the
    // shared rules in includes/address.php (also used by My Profile and the
    // front desk's walk-in registration since 2026-09-30).
    $addressInput = address_from_request($_POST);
    $addr = $addressInput['parts'];
    $addr_psgc = $addressInput['psgc'];
    $address = $addressInput['full'];
    $password     = $_POST['password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';
    // Valid ID (2026-10-14)
    $id_type      = trim($_POST['id_type'] ?? '');
    $id_number    = trim($_POST['id_number'] ?? '');
    $id_consent   = !empty($_POST['id_consent']);
    // Profile photo (2026-12-05): from the camera button or the file button.
    $selfie_consent = !empty($_POST['selfie_consent']);
    $selfieFile = $_FILES['selfie'] ?? null;
    // Privacy Notice + Terms of Use (2026-12-06, sql/terms_consent_2026-12-06.sql):
    // required; the time it was ticked is saved as terms_accepted_at.
    $terms_consent = !empty($_POST['terms_consent']);
    if (($selfieFile['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE && isset($_FILES['selfie_camera'])) {
        $selfieFile = $_FILES['selfie_camera'];
    }
    $hasSelfie = ($selfieFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

    // No Priority Lane on the form for now (2026-09-28): new accounts are
    // Regular; the front desk sets senior / PWD / IP when they verify the
    // ID at check-in.
    $priority_type = 'regular';

    // Step 2: Validate required fields
    // Names (2026-10-15, includes/input_rules.php): letters only - plus
    // spaces, periods, hyphens and apostrophes. Middle name is optional.
    foreach (['first_name' => [$first_name, 'First name', true], 'middle_name' => [$middle_name, 'Middle name', false], 'last_name' => [$last_name, 'Last name', true]] as $nameField => [$nameValue, $nameLabel, $nameRequired]) {
        if ($nameProblem = name_error($nameValue, $nameLabel, $nameRequired)) {
            reg_error($nameField, $nameProblem);
        }
    }

    // Date of birth and sex: required (were only required by the browser).
    // 18 or older (2026-10-12, family members): a child is added by a
    // parent under My Family instead of having their own account.
    if ($birthError = validate_adult_birthdate($birthdate, 'self')) {
        reg_error('birthdate', $birthError);
    }
    if (!in_array($sex, ['male', 'female'], true)) {
        reg_error('sex', "Please select your sex.");
    }

    // Philippine mobile numbers are typically 10 digits after the +63,
    // or 11 digits if written starting with 0 (e.g. 09171234567).
    $usernameProblem = username_rule_error($username);
    if ($usernameProblem !== null) {
        reg_error('username', $usernameProblem);
    }

    // Mobile number in +63 format (2026-10-15): saved as +639XXXXXXXXX.
    if ($phoneProblem = phone_error($phone_number)) {
        reg_error('phone_number', $phoneProblem);
    } else {
        $phone_number = phone_normalize($phone_number);
    }

    // Email is REQUIRED (2026-09-28) - it's also how a forgotten password
    // is reset (forgot-password.php).
    if ($email === '') {
        reg_error('email', "Email is required.");
    } elseif (strlen($email) > 255) { // the column size (2026-10-17)
        reg_error('email', "That email address is too long.");
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        reg_error('email', "That email address doesn't look valid.");
    }

    // Address: every part required, except Province for Metro Manila
    // (NCR has no provinces) - includes/address.php.
    $addressErrors = address_errors($addr);
    if (isset($addressErrors['summary'])) {
        $errors[] = str_replace('the address', 'your address', $addressErrors['summary']);
    }
    foreach ($addressErrors as $addrField => $addrMessage) {
        if ($addrField === 'summary') {
            continue;
        }
        if ($addrMessage === 'Required.') {
            $field_errors[$addrField] = $addrMessage;
        } else {
            reg_error($addrField, $addrMessage);
        }
    }

    // PhilHealth (2026-12-08, includes/philhealth.php): required, its own
    // item (not a Valid ID type). The PIN typed with or without dashes,
    // SAVED AS 12 DIGITS; then the card (front + back) or the MDR (one
    // page). In edit mode the saved document stays unless new files are
    // chosen (a different document type needs its files).
    // No answer yet: say so (and check nothing else of PhilHealth).
    if ($ph_membership === '') {
        reg_error('ph_membership', PH_MEMBERSHIP_ERROR);
    }
    // Not "I have my PhilHealth number": no number, no document.
    if ($ph_none) {
        $philhealth_id = '';
        $ph_doc_type = '';
    }
    $philhealthOk = ph_valid($philhealth_id) && preg_match('/^[\d\s-]+$/', $philhealth_id);
    if ($ph_none) {
        // nothing to check
    } elseif (!$philhealthOk) {
        reg_error('philhealth_id', PH_FORMAT_ERROR);
    } else {
        $philhealth_id = ph_digits($philhealth_id);
    }
    $phHas = fn(string $k): bool => ($_FILES[$k]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    $phNewFiles = $ph_doc_type === 'mdr' ? $phHas('ph_mdr') : ($phHas('ph_front') || $phHas('ph_back'));
    $phKeepSaved = $editReq && !$ph_none && $ph_doc_type === (string) $editReq['philhealth_doc_type'] && !$phNewFiles;
    if ($ph_none) {
        // no document either
    } elseif (!isset(PH_DOC_TYPES[$ph_doc_type])) {
        reg_error('ph_doc_type', 'Choose what you are uploading: your PhilHealth ID card or your MDR.');
    } elseif ($philhealthOk && !$phKeepSaved) {
        if ($ph_doc_type === 'card') {
            if (!$phHas('ph_front')) {
                reg_error('ph_front', 'Upload a photo or scan of the front of your PhilHealth ID card.');
            }
            if (!$phHas('ph_back')) {
                reg_error('ph_back', 'Upload a photo or scan of the back of your PhilHealth ID card.');
            }
        } elseif (!$phHas('ph_mdr')) {
            reg_error('ph_mdr', 'Upload a photo or scan of your MDR (Member Data Record).');
        }
    }

    // Edit mode: both boxes blank = keep the password from the first try.
    $keepPassword = $editReq && $password === '' && $confirm_password === '';
    if ($keepPassword) {
        // kept
    } elseif ($password === '') {
        reg_error('password', "Password is required.");
    } else {
        // Build up a list of what's missing, so the user knows exactly what to fix
        $password_issues = [];

        if (strlen($password) < 8) {
            $password_issues[] = "at least 8 characters";
        }
        if (strlen($password) > 72) { // 2026-10-17: password hashing only uses 72
            $password_issues[] = "no more than 72 characters";
        }
        if (!preg_match('/[A-Z]/', $password)) {
            $password_issues[] = "one uppercase letter";
        }
        if (!preg_match('/[0-9]/', $password)) {
            $password_issues[] = "one number";
        }
        // Special character = anything that isn't a letter or number
        if (!preg_match('/[^a-zA-Z0-9]/', $password)) {
            $password_issues[] = "one special character (e.g. @, #, !)";
        }

        if (!empty($password_issues)) {
            reg_error('password', "Password must contain " . implode(", ", $password_issues) . ".");
        }
    }

    if (!$keepPassword && $password !== $confirm_password) {
        reg_error('confirm_password', "Passwords do not match.");
    }

    // Valid ID (2026-10-14): type, number, consent here; the files are
    // checked and saved last, once everything else is fine (so a failed
    // form never leaves an ID photo behind).
    if (!isset(REG_ID_TYPES[$id_type])) {
        reg_error('id_type', "Choose the type of valid ID you're uploading.");
    }
    if ($id_number === '') {
        reg_error('id_number', "Enter the ID number printed on your ID.");
    } elseif (!preg_match(REG_ID_NUMBER_PATTERN, $id_number)) {
        reg_error('id_number', "The ID number must be 4 to 30 letters, numbers or dashes, as printed on your ID.");
    }
    if (!$editReq && ($_FILES['id_front']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        reg_error('id_front', "Upload a photo or scan of the front of your ID.");
    }
    if (!$id_consent) {
        reg_error('id_consent', "Please agree to let OMCDH check your ID.");
    }
    // Profile photo (2026-12-05): checked and saved with the ID files below.
    if (!$hasSelfie && !$editReq) {
        reg_error('selfie', "Take or upload a photo of your face.");
    }
    if (!$selfie_consent) {
        reg_error('selfie_consent', "Please agree that your photo is kept with your hospital record.");
    }
    if (!$terms_consent) {
        reg_error('terms_consent', "Please read and agree to the Privacy Notice and Terms of Use.");
    }

    // Step 3: If no errors so far, check the database for an existing
    // record under this phone number. Two different outcomes here:
    //   - account_status = 'active'  -> a real account already exists, block it as before.
    //   - account_status = 'guest'   -> this is a hospital record staff created
    //     during a walk-in/registration visit, with no online account yet.
    //     Instead of rejecting it as a duplicate, we link this signup to
    //     that same record below (Step 4) rather than creating a new patient.
    $existing_guest_id = null;
    if (empty($errors)) {
        $stmt = $conn->prepare("SELECT user_id, account_status FROM users WHERE phone_number = ?");
        $stmt->bind_param("s", $phone_number);
        $stmt->execute();
        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($existing) {
            if ($existing['account_status'] === 'guest') {
                $existing_guest_id = (int) $existing['user_id'];
            } else {
                reg_error('phone_number', "An account with that mobile number already exists.");
            }
        }
    }

    // Username must be free - ignoring the walk-in record being linked,
    // which never has one yet.
    if (empty($errors) && username_taken($conn, $username, $existing_guest_id ?? 0)) {
        reg_error('username', "That username is already taken. Please choose another.");
    }

    // A sign-up still in progress holds its username, email and mobile
    // number (2026-10-14) - so two people can't both wait for the same one.
    if (empty($errors)) {
        if (reg_pending_holds($conn, 'phone_number', $phone_number, $editId)) {
            reg_error('phone_number', "A sign-up with this mobile number is already waiting to be verified. Enter the code we sent you, or wait for the front desk to check your ID.");
        }
        if (reg_pending_holds($conn, 'username', $username, $editId)) {
            reg_error('username', "That username is already taken. Please choose another.");
        }
        if (reg_pending_holds($conn, 'email', $email, $editId)) {
            reg_error('email', "A sign-up with this email is already waiting to be verified. Enter the code we sent you.");
        }
        // PhilHealth number on another record or sign-up (2026-12-08) -
        // the walk-in record being linked is the same person, so not it.
        // Never says whose.
        if (!$ph_none && ph_taken($conn, $philhealth_id, $existing_guest_id ?? 0, $editId)) {
            reg_error('philhealth_id', PH_TAKEN_ERROR);
        }
    }

    // Also check email for duplicates, but only if one was provided, and
    // only against OTHER users — not the guest record we're about to link.
    if (empty($errors) && $email !== '') {
        $exclude_id = $existing_guest_id ?? 0;
        $stmt = $conn->prepare("SELECT user_id FROM users WHERE email = ? AND user_id != ?");
        $stmt->bind_param("si", $email, $exclude_id);
        $stmt->execute();
        $stmt->store_result();

        if ($stmt->num_rows > 0) {
            reg_error('email', "An account with that email already exists.");
        }
        $stmt->close();
    }

    // Step 4 (2026-10-14): save the ID files, then the SIGN-UP REQUEST, and
    // email the code. The account itself is made when the front desk
    // approves the ID (reg_approve() in includes/registration.php) - which
    // also links the walk-in record found above, if any.
    $selfieName = null;
    $front = null;
    $back = null;
    if (empty($errors) && (!$editReq || $hasSelfie)) {
        $selfieName = pp_store_upload($selfieFile, true, 'your');
        if (!is_string($selfieName) || !preg_match('/^[a-f0-9]{32}\.jpg$/', $selfieName)) {
            reg_error('selfie', is_string($selfieName) ? $selfieName : 'Take or upload a photo of your face.');
            $selfieName = null;
        }
    }
    if (empty($errors)) {
        $front = reg_store_id_file($_FILES['id_front'] ?? null, !$editReq, 'front');
        $back = is_string($front) ? null : reg_store_id_file($_FILES['id_back'] ?? null, false, 'back');
        if (is_string($front)) {
            reg_error('id_front', $front);
        } elseif (is_string($back)) {
            reg_error('id_back', $back);
            reg_delete_files(['id_front_path' => $front[0] ?? null]);
        }
    }
    // PhilHealth card (front + back) or MDR (one page), same checks and
    // folder as the ID (2026-12-08). Kept as they are in edit mode when no
    // new files were chosen.
    $phFront = null;
    $phBack = null;
    if (empty($errors) && $ph_none) {
        $phFront = [null, null];   // nothing uploaded
    } elseif (empty($errors) && !$phKeepSaved) {
        if ($ph_doc_type === 'card') {
            $phFront = reg_store_id_file($_FILES['ph_front'] ?? null, true, 'front', 'your PhilHealth ID card');
            $phBack = is_string($phFront) ? null : reg_store_id_file($_FILES['ph_back'] ?? null, true, 'back', 'your PhilHealth ID card');
        } else {
            $phFront = reg_store_id_file($_FILES['ph_mdr'] ?? null, true, 'page', 'your MDR');
        }
        if (is_string($phFront)) {
            reg_error($ph_doc_type === 'card' ? 'ph_front' : 'ph_mdr', $phFront);
        } elseif (is_string($phBack)) {
            reg_error('ph_back', $phBack);
        }
    }
    if (!empty($errors)) {
        // Nothing is kept from a form that failed.
        foreach (['id_front_path' => $front, 'id_back_path' => $back, 'philhealth_front_path' => $phFront, 'philhealth_back_path' => $phBack] as $k => $stored) {
            if (is_array($stored)) {
                reg_delete_files([$k => $stored[0]]);
            }
        }
        $front = $back = $phFront = $phBack = null;
    }
    if (!empty($errors) && $selfieName !== null) {
        pp_delete_file($selfieName);
        $selfieName = null;
    }
    if (empty($errors) && $editReq) {
        $before = $editReq;
        $cols = [
            'first_name' => $first_name, 'middle_name' => $middle_name !== '' ? $middle_name : null, 'last_name' => $last_name,
            'birthdate' => $birthdate, 'sex' => $sex, 'phone_number' => $phone_number, 'email' => $email,
            'philhealth_id' => $ph_none ? null : $philhealth_id, 'address' => $address,
            'philhealth_status' => $ph_none ? 'not_verified' : 'pending',
            'philhealth_membership' => $ph_membership,
            'address_street' => $addr['street'] !== '' ? $addr['street'] : null,
            'address_barangay' => $addr['barangay'] !== '' ? $addr['barangay'] : null,
            'address_city' => $addr['city'] !== '' ? $addr['city'] : null,
            'address_province' => $addr['province'] !== '' ? $addr['province'] : null,
            'address_region' => $addr['region'] !== '' ? $addr['region'] : null,
            'address_postal_code' => $addr['postal_code'] !== '' ? $addr['postal_code'] : null,
            'address_psgc_code' => $addr_psgc, 'username' => $username, 'id_type' => $id_type, 'id_number' => $id_number,
        ];
        $types = str_repeat('s', count($cols));
        $cols['guest_user_id'] = $existing_guest_id;
        $types .= 'i';
        if (!$keepPassword) {
            $cols['password_hash'] = password_hash($password, PASSWORD_BCRYPT);
            $types .= 's';
        }
        $oldFiles = [];
        if (is_array($front)) {
            // A new front replaces the whole ID (its back too, or none).
            $cols += ['id_front_path' => $front[0], 'id_front_mime' => $front[1], 'id_back_path' => $back[0] ?? null, 'id_back_mime' => $back[1] ?? null];
            $types .= 'ssss';
            $oldFiles = ['id_front_path' => $before['id_front_path'], 'id_back_path' => $before['id_back_path']];
        } elseif (is_array($back)) {
            $cols += ['id_back_path' => $back[0], 'id_back_mime' => $back[1]];
            $types .= 'ss';
            $oldFiles = ['id_back_path' => $before['id_back_path']];
        }
        if ($selfieName !== null) {
            $cols['selfie_path'] = $selfieName;
            $types .= 's';
        }
        if (is_array($phFront)) {
            // New PhilHealth document (or none, when they answered they don't
            // have the number): replaces the saved one completely.
            $cols += [
                'philhealth_doc_type' => $ph_none ? null : $ph_doc_type,
                'philhealth_front_path' => $phFront[0], 'philhealth_front_mime' => $phFront[1],
                'philhealth_back_path' => $phBack[0] ?? null, 'philhealth_back_mime' => $phBack[1] ?? null,
            ];
            $types .= 'sssss';
            $oldFiles += ['philhealth_front_path' => $before['philhealth_front_path'], 'philhealth_back_path' => $before['philhealth_back_path']];
        }
        $set = implode(', ', array_map(fn($c) => "{$c} = ?", array_keys($cols)));
        $vals = array_values($cols);
        $vals[] = $editId;
        try {
            $stmt = $conn->prepare("UPDATE registration_requests SET {$set} WHERE request_id = ? AND status = 'email_pending'");
            $stmt->bind_param($types . 'i', ...$vals);
            $stmt->execute();
            $stmt->close();
            reg_delete_files($oldFiles);
            if ($selfieName !== null) {
                pp_delete_file($before['selfie_path']);
            }
            // A new code only when the place the last one went to changed.
            $last = $_SESSION['reg_last'] ?? null;
            $lastChannel = (is_array($last) && (int) ($last['id'] ?? 0) === $editId) ? $last['channel'] : otp_channel($conn);
            $phoneChanged = $phone_number !== $before['phone_number'];
            $emailChanged = strcasecmp($email, $before['email']) !== 0;
            $updated = reg_load($conn, $editId);
            if (($lastChannel === 'sms' && $phoneChanged) || ($lastChannel === 'email' && $emailChanged)) {
                $_SESSION['reg_send_result'] = reg_send_code($conn, $updated, $lastChannel, true);
                $_SESSION['reg_edit_notice'] = 'Your details were saved. We sent a new code - the earlier one no longer works.';
            } else {
                if (is_array($last) && (int) ($last['id'] ?? 0) === $editId) {
                    $last['to'] = otp_mask($lastChannel, ['phone' => $phone_number, 'email' => $email]);
                    $_SESSION['reg_last'] = $last;
                }
                $_SESSION['reg_edit_notice'] = 'Your details were saved. The code we sent still works.';
            }
            header('Location: register-verify.php');
            exit;
        } catch (mysqli_sql_exception $e) {
            reg_delete_files(['id_front_path' => $front[0] ?? null, 'id_back_path' => $back[0] ?? null, 'philhealth_front_path' => $phFront[0] ?? null, 'philhealth_back_path' => $phBack[0] ?? null]);
            pp_delete_file($selfieName);
            $errors[] = $e->getCode() === 1062
                ? 'That username, email or mobile number was just taken. Please choose another.'
                : 'Something went wrong while saving your changes. Please try again.';
        }
    }
    if (empty($errors) && !$editReq) {
        $hashed_password = password_hash($password, PASSWORD_BCRYPT);
        $middle_value = $middle_name !== '' ? $middle_name : null;
        $addr_values = array_map(fn($v) => $v !== '' ? $v : null, $addr);
        $backName = $back[0] ?? null;
        $backMime = $back[1] ?? null;
        $ip = substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45);
        $stmt = $conn->prepare(
            "INSERT INTO registration_requests
                (first_name, middle_name, last_name, birthdate, sex, phone_number, email, philhealth_id, address,
                 address_street, address_barangay, address_city, address_province, address_region, address_postal_code, address_psgc_code,
                 username, password_hash, id_type, id_number, id_front_path, id_front_mime, id_back_path, id_back_mime, selfie_path, selfie_mime, selfie_consent_at, consent_at, terms_accepted_at, guest_user_id, requested_ip,
                 philhealth_status, philhealth_doc_type, philhealth_front_path, philhealth_front_mime, philhealth_back_path, philhealth_back_mime,
                 philhealth_membership)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'image/jpeg', NOW(), NOW(), NOW(), ?, ?,
                     IF(? = 1, 'not_verified', 'pending'), ?, ?, ?, ?, ?, ?)"
        );
        $phBackName = $phBack[0] ?? null;
        $phBackMime = $phBack[1] ?? null;
        $phNoneInt = $ph_none ? 1 : 0;
        if ($ph_none) {
            $philhealth_id = null;   // saved as empty (NULL), not ''
        }
        $phDocValue = $ph_none ? null : $ph_doc_type;
        $stmt->bind_param(
            str_repeat('s', 25) . 'i' . 's' . 'i' . str_repeat('s', 6),
            $first_name,
            $middle_value,
            $last_name,
            $birthdate,
            $sex,
            $phone_number,
            $email,
            $philhealth_id,
            $address,
            $addr_values['street'],
            $addr_values['barangay'],
            $addr_values['city'],
            $addr_values['province'],
            $addr_values['region'],
            $addr_values['postal_code'],
            $addr_psgc,
            $username,
            $hashed_password,
            $id_type,
            $id_number,
            $front[0],
            $front[1],
            $backName,
            $backMime,
            $selfieName,
            $existing_guest_id,
            $ip,
            $phNoneInt,
            $phDocValue,
            $phFront[0],
            $phFront[1],
            $phBackName,
            $phBackMime,
            $ph_membership
        );
        try {
            $stmt->execute();
            $requestId = (int) $stmt->insert_id;
            $stmt->close();
            $request = reg_load($conn, $requestId);
            $sent = reg_send_code($conn, $request);
            $_SESSION['reg_request_id'] = $requestId;
            $_SESSION['reg_send_result'] = $sent;
            session_regenerate_id(true);
            header('Location: register-verify.php');
            exit;
        } catch (mysqli_sql_exception $e) {
            reg_delete_files(['id_front_path' => $front[0], 'id_back_path' => $backName, 'philhealth_front_path' => $phFront[0], 'philhealth_back_path' => $phBackName]);
            pp_delete_file($selfieName);
            $errors[] = "Something went wrong while saving your sign-up. Please try again.";
        }
    }
    // A failed form can't keep the chosen files - ask for them again.
    if (!empty($errors) && (($_FILES['id_front']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) && !isset($field_errors['id_front'])) {
        $field_errors['id_front'] = 'Please choose your ID file again (files can\'t be kept after an error).';
    }
    foreach (['ph_front' => 'PhilHealth card front', 'ph_back' => 'PhilHealth card back', 'ph_mdr' => 'MDR'] as $phKey => $phWhat) {
        if (!empty($errors) && $phHas($phKey) && !isset($field_errors[$phKey])) {
            $field_errors[$phKey] = "Please choose your {$phWhat} file again (files can't be kept after an error).";
        }
    }
    if (!empty($errors) && $hasSelfie && !isset($field_errors['selfie'])) {
        $field_errors['selfie'] = 'Please take or choose your photo again (files can\'t be kept after an error).';
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Create an Account - GabayMed</title>
    <link rel="icon" type="image/png" href="logo-icon.png">
    <meta name="theme-color" content="#0B8FAC">
    <link rel="stylesheet" href="assets/css/fonts.css?v=<?= @filemtime(__DIR__ . '/assets/css/fonts.css') ?>">
    <link rel="stylesheet" href="assets/css/auth.css?v=<?= @filemtime(__DIR__ . '/assets/css/auth.css') ?>">
    <link rel="stylesheet" href="assets/css/register.css?v=<?= @filemtime(__DIR__ . '/assets/css/register.css') ?>">
    <link rel="stylesheet" href="assets/css/photo-capture.css?v=<?= @filemtime(__DIR__ . '/assets/css/photo-capture.css') ?>">
    <!-- The card over the Mindoro picture (2026-12-14, approved design). -->
    <link rel="stylesheet" href="assets/css/auth-card.css?v=<?= @filemtime(__DIR__ . '/assets/css/auth-card.css') ?>">
    <!-- In the head: a page reached through the side wipe starts covered. -->
    <script src="assets/js/page-transitions.js?v=<?= @filemtime(__DIR__ . '/assets/js/page-transitions.js') ?>"></script>
    <noscript>
        <style>
            body {
                opacity: 1 !important;
            }
        </style>
    </noscript>
</head>

<body class="reg-body ac">
    <?php
    // Re-fill a field after a failed submit.
    $old = fn(string $key) => htmlspecialchars($_POST[$key] ?? '');
    ?>

    <?php // Account created / waiting screens moved to register-verify.php (2026-10-14). 
    ?>
    <?php // 2026-12-14: one card (approved design docs/landing-draft). Every field, check and message is unchanged. ?>
    <main class="reg-page">
    <form method="POST" action="register.php" class="reg-card" enctype="multipart/form-data" data-ff>
        <?= csrf_field() ?>
        <?php if ($editReq): ?><input type="hidden" name="edit_request" value="1"><?php endif; ?>

        <a href="index.php" class="ac-back" data-wipe="GabayMed" data-wipe-dir="right">&larr; Back to home</a>
        <div class="reg-intro">
            <ol class="rsteps" aria-label="Sign-up steps">
                <li class="on" aria-current="step"><b>1</b>Your details</li>
                <li><b>2</b>Enter code</li>
                <li><b>3</b>ID check</li>
            </ol>
            <?php if ($editReq): ?>
                <h1>Check and correct your details</h1>
                <p>Fix anything that's wrong and press Save. Your photo, ID and password stay as they are unless you choose new ones.</p>
            <?php else: ?>
                <h1>Create your patient account</h1>
                <p>Book appointments, see your prescriptions and lab results, and check in faster at the front desk with your QR code.</p>
            <?php endif; ?>
        </div>

        <?php if (!empty($errors)): ?>
            <div class="error-banner reg-errors">
                <?php foreach ($errors as $error): ?>
                    <div><?= htmlspecialchars($error) ?></div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <!-- 1. Personal Information -->
        <section class="reg-section">
            <h2 class="reg-section-title"><span class="reg-step">1</span> Personal Information</h2>
            <div class="reg-row reg-cols-3">
                <div class="reg-field">
                    <label for="first_name">First Name<span class="reg-req">*</span></label>
                    <input type="text" id="first_name" name="first_name" placeholder="Juan" maxlength="50" value="<?= $old('first_name') ?>" required autocomplete="given-name" data-ff-rule="name" data-ff-label="First name">
                </div>
                <div class="reg-field">
                    <label for="middle_name">Middle Name<span class="reg-opt">(optional)</span></label>
                    <input type="text" id="middle_name" name="middle_name" placeholder="Santos" maxlength="50" value="<?= $old('middle_name') ?>" autocomplete="additional-name" data-ff-rule="name" data-ff-label="Middle name">
                </div>
                <div class="reg-field">
                    <label for="last_name">Last Name<span class="reg-req">*</span></label>
                    <input type="text" id="last_name" name="last_name" placeholder="Dela Cruz" maxlength="50" value="<?= $old('last_name') ?>" required autocomplete="family-name" data-ff-rule="name" data-ff-label="Last name">
                </div>
            </div>
            <div class="reg-row reg-cols-2">
                <div class="reg-field">
                    <label for="birthdate">Date of Birth<span class="reg-req">*</span></label>
                    <input type="date" id="birthdate" name="birthdate" value="<?= $old('birthdate') ?>" min="<?= family_oldest_birthdate() ?>" max="<?= family_adult_max_birthdate() ?>" required autocomplete="bday" data-ff-rule="adult">
                    <span class="form-hint" style="display:block;font-size:12px;color:var(--gm-n-600);margin-top:4px;font-weight:500">You must be 18 or older. Children are added by a parent under My Family.</span>
                </div>
                <div class="reg-field">
                    <label for="sex">Sex<span class="reg-req">*</span></label>
                    <select id="sex" name="sex" required>
                        <option value="">Select</option>
                        <option value="male" <?= ($_POST['sex'] ?? '') === 'male' ? 'selected' : '' ?>>Male</option>
                        <option value="female" <?= ($_POST['sex'] ?? '') === 'female' ? 'selected' : '' ?>>Female</option>
                    </select>
                </div>
            </div>
        </section>

        <!-- 2. Contact Details -->
        <section class="reg-section">
            <h2 class="reg-section-title"><span class="reg-step">2</span> Contact Details</h2>
            <div class="reg-row reg-cols-2">
                <div class="reg-field">
                    <label for="phone_number">Mobile Number<span class="reg-req">*</span></label>
                    <input type="tel" id="phone_number" name="phone_number" placeholder="917 123 4567" value="<?= htmlspecialchars(phone_local($_POST['phone_number'] ?? '')) ?>" required autocomplete="tel-national" data-ff-rule="mobile">
                    <div class="reg-hint">If you've been to the hospital before, use the number you gave them so your records are linked.</div>
                </div>
                <div class="reg-field">
                    <label for="email">Email<span class="reg-req">*</span></label>
                    <input type="email" id="email" name="email" placeholder="juan@example.com" value="<?= $old('email') ?>" required autocomplete="email" data-ff-rule="email">
                    <div class="reg-hint">Used to reset your password if you forget it.</div>
                </div>
            </div>
            <!-- Address (2026-09-29): dropdowns loaded from the PSGC API by
                     assets/js/address-picker.js; they turn into text boxes
                     if the API can't be reached. The text/hidden inputs
                     carry the values the server reads. -->
            <div class="reg-address" data-address-picker data-default-region="MIMAROPA" data-default-province="Oriental Mindoro">
                <div class="reg-address-head">
                    <span class="reg-address-title">Address<span class="reg-req">*</span></span>
                    <span class="reg-hint addr-status" aria-live="polite"></span>
                </div>
                <!-- "Find my address" (2026-09-30): location / search + map
                         pin that fills the dropdowns below - assets/js/location-finder.js.
                         The coordinates are never sent or saved. -->
                <div data-location-finder data-mode="full"></div>
                <div class="reg-row reg-cols-2">
                    <?php
                    $addrLevels = [
                        'region'   => ['Region', 'Select region'],
                        'province' => ['Province', 'Select province'],
                        'city'     => ['City / Municipality', 'Select city / municipality'],
                        'barangay' => ['Barangay', 'Select barangay'],
                    ];
                    foreach ($addrLevels as $lvl => [$lvlLabel, $lvlPlaceholder]): ?>
                        <div class="reg-field addr-level" data-level="<?= $lvl ?>">
                            <label for="addr_<?= $lvl ?>_select"><?= $lvlLabel ?><span class="reg-req">*</span></label>
                            <select id="addr_<?= $lvl ?>_select" class="addr-select" <?= $lvl === 'region' ? 'required' : 'disabled' ?>>
                                <option value=""><?= $lvlPlaceholder ?></option>
                            </select>
                            <input type="hidden" class="addr-text" name="address_<?= $lvl ?>" maxlength="100" placeholder="<?= $lvlLabel ?>" value="<?= $old('address_' . $lvl) ?>" hidden>
                            <input type="hidden" class="addr-code" name="address_<?= $lvl ?>_code" value="<?= $old('address_' . $lvl . '_code') ?>">
                        </div>
                    <?php endforeach; ?>
                </div>
                <input type="hidden" class="addr-psgc" name="address_psgc_code" value="<?= $old('address_psgc_code') ?>">
                <div class="reg-row reg-cols-street">
                    <div class="reg-field">
                        <label for="address_street">House No. / Street / Purok<span class="reg-req">*</span></label>
                        <input type="text" id="address_street" name="address_street" placeholder="e.g. 123 Rizal St., Purok 2" maxlength="150" value="<?= $old('address_street') ?>" required autocomplete="address-line1">
                    </div>
                    <div class="reg-field">
                        <label for="address_postal_code">Postal Code<span class="reg-req">*</span></label>
                        <input type="text" id="address_postal_code" class="addr-postal" name="address_postal_code" placeholder="5208" maxlength="4" inputmode="numeric" pattern="\d{4}" value="<?= $old('address_postal_code') ?>" required autocomplete="postal-code">
                    </div>
                </div>
            </div>
        </section>

        <!-- 3. Health -->
        <section class="reg-section">
            <h2 class="reg-section-title"><span class="reg-step">3</span> Health</h2>
            <!-- PhilHealth answer (2026-12-20, includes/philhealth.php):
                 REQUIRED, one of three. Only "I have my PhilHealth number"
                 opens the number box; its card / MDR uploads stay off until
                 the number has 12 digits. The front desk checks the number
                 against the document. -->
            <?php $phAnswer = ph_membership_posted($_POST['ph_membership'] ?? '');
            $phNoneOn = $phAnswer !== 'has_pin'; ?>
            <fieldset class="reg-ph-q">
                <legend class="reg-gated-legend">PhilHealth<span class="reg-req">*</span></legend>
                <p class="reg-hint reg-id-intro">You don't need your PhilHealth number to book. Pick the one that fits you.</p>
                <div class="reg-choice reg-ph-answer" role="radiogroup" aria-label="PhilHealth">
                    <?php foreach (PH_MEMBERSHIP_SELF as $phKey => $phLabel): ?>
                        <label class="reg-choice-opt">
                            <input type="radio" name="ph_membership" value="<?= $phKey ?>" <?= $phAnswer === $phKey ? 'checked' : '' ?> required>
                            <span><?= htmlspecialchars($phLabel) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
            <div class="reg-row reg-cols-2" id="phPinRow"<?= $phNoneOn ? ' hidden' : '' ?>>
                <div class="reg-field">
                    <label for="philhealth_id">PhilHealth number (PIN)<span class="reg-req" id="phReq">*</span></label>
                    <input type="text" id="philhealth_id" name="philhealth_id" class="num" placeholder="12-345678901-2" maxlength="14" inputmode="numeric" value="<?= $phNoneOn ? '' : htmlspecialchars(ph_format($_POST['philhealth_id'] ?? '')) ?>" <?= $phNoneOn ? 'disabled' : 'required' ?> autocomplete="off" data-ff-rule="philhealth">
                    <div class="reg-hint">12 digits, exactly as printed on your card or MDR. The dashes are added for you.</div>
                </div>
            </div>
            <p class="reg-hint reg-ph-note" id="phNoteMember"<?= $phAnswer === 'member_no_pin' ? '' : ' hidden' ?>>You can still create your account and book. Bring your PhilHealth ID or MDR on your visit so the front desk can add your number, or add it later in My Profile.</p>
            <p class="reg-hint reg-ph-note" id="phNoteNone"<?= $phAnswer === 'not_member' ? '' : ' hidden' ?>>You can still create your account and book. If you want to register, bring your birth certificate (or marriage certificate) and a valid ID on your visit and ask for the PhilHealth desk.</p>
            <?php $phSaved = $editReq && !empty($editReq['philhealth_doc_type']) ? (string) $editReq['philhealth_doc_type'] : ''; ?>
            <fieldset class="reg-gated" id="phDocs" data-gate="philhealth_id" data-saved="<?= htmlspecialchars($phSaved) ?>"<?= $phNoneOn ? ' hidden' : '' ?>>
                <legend class="reg-gated-legend">Upload your PhilHealth ID card (front and back) <b>or</b> your MDR (Member Data Record)<span class="reg-req">*</span></legend>
                <p class="reg-gate-hint" data-gate-hint>Enter your 12-digit PhilHealth number first.</p>
                <div class="reg-choice" role="radiogroup" aria-label="PhilHealth document">
                    <?php foreach (PH_DOC_TYPES as $phKey => $phLabel): ?>
                        <label class="reg-choice-opt">
                            <input type="radio" name="ph_doc_type" value="<?= $phKey ?>" <?= ($_POST['ph_doc_type'] ?? '') === $phKey ? 'checked' : '' ?> required>
                            <span><?= htmlspecialchars($phLabel) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <?php if ($phSaved): ?><div class="reg-hint">Your <?= $phSaved === 'mdr' ? 'MDR' : 'PhilHealth card' ?> from before is kept. Choose files only to replace it.</div><?php endif; ?>
                <?php
                // One upload box (same look and checks as the Valid ID's).
                $phDrop = function (string $id, string $label, string $small): void { ?>
                    <div class="reg-field">
                        <label for="<?= $id ?>"><?= $label ?><span class="reg-req">*</span></label>
                        <label class="reg-drop" for="<?= $id ?>">
                            <span class="reg-drop-ic" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M12 16V4M7 9l5-5 5 5" />
                                    <path d="M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3" />
                                </svg></span>
                            <span class="reg-drop-text"><b>Choose a file or drag it here</b><small><?= $small ?></small></span>
                            <span class="reg-drop-btn">Browse&hellip;</span>
                        </label>
                        <input type="file" id="<?= $id ?>" name="<?= $id ?>" class="reg-file" accept="image/jpeg,image/png,application/pdf">
                        <div class="reg-file-chosen" data-for="<?= $id ?>" hidden></div>
                    </div>
                <?php }; ?>
                <div class="reg-row reg-cols-2" data-ph-for="card">
                    <?php $phDrop('ph_front', 'PhilHealth ID card &mdash; front', 'JPG, PNG or PDF &middot; up to 5 MB &middot; the whole card, number readable'); ?>
                    <?php $phDrop('ph_back', 'PhilHealth ID card &mdash; back', 'JPG, PNG or PDF &middot; up to 5 MB'); ?>
                </div>
                <div data-ph-for="mdr">
                    <?php $phDrop('ph_mdr', 'MDR &mdash; the page with your PhilHealth number', 'JPG, PNG or PDF &middot; up to 5 MB &middot; the whole page, readable'); ?>
                </div>
            </fieldset>
        </section>

        <!-- 4. Sign-in Details -->
        <section class="reg-section">
            <h2 class="reg-section-title"><span class="reg-step">4</span> Sign-in Details</h2>
            <div class="reg-row">
                <div class="reg-field">
                    <label for="username">Username<span class="reg-req">*</span></label>
                    <input type="text" id="username" name="username" placeholder="juan.delacruz"
                        value="<?= $old('username') ?>" required
                        minlength="<?= USERNAME_MIN ?>" maxlength="<?= USERNAME_MAX ?>"
                        pattern="[A-Za-z][A-Za-z0-9._]*" autocomplete="username" autocapitalize="none" spellcheck="false">
                    <div class="reg-hint">You'll sign in with this or your email. <?= USERNAME_MIN ?>&ndash;<?= USERNAME_MAX ?> characters: letters, numbers, dots or underscores.</div>
                </div>
            </div>
            <div class="reg-row reg-cols-2">
                <div class="reg-field">
                    <label for="password">Password<span class="reg-req">*</span></label>
                    <div class="password-field-wrapper">
                        <input type="password" id="password" name="password" placeholder="<?= $editReq ? 'Leave blank to keep it' : 'At least 8 characters' ?>" <?= $editReq ? '' : 'required' ?>
                            oninput="checkPasswordStrength()" autocomplete="new-password" data-ff-rule="password">
                        <button type="button" class="toggle-password" onclick="togglePassword('password', this)" aria-label="Show password">
                            <svg class="eye-icon" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                                <path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                                <circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2" />
                            </svg>
                        </button>
                    </div>
                </div>
                <div class="reg-field">
                    <label for="confirm_password">Confirm Password<span class="reg-req">*</span></label>
                    <div class="password-field-wrapper">
                        <input type="password" id="confirm_password" name="confirm_password" placeholder="<?= $editReq ? 'Leave blank to keep it' : 'Re-enter your password' ?>" <?= $editReq ? '' : 'required' ?> autocomplete="new-password">
                        <button type="button" class="toggle-password" onclick="togglePassword('confirm_password', this)" aria-label="Show password">
                            <svg class="eye-icon" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                                <path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" />
                                <circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2" />
                            </svg>
                        </button>
                    </div>
                </div>
            </div>
            <ul class="password-checklist reg-checklist" id="password-checklist">
                <li id="check-length">At least 8 characters</li>
                <li id="check-upper">One uppercase letter</li>
                <li id="check-number">One number</li>
                <li id="check-special">One special character (e.g. @, #, !)</li>
            </ul>
        </section>

        <!-- 5. Your photo (2026-12-05): becomes the profile photo once the
                 front desk has compared it with the ID - includes/profile_photos.php.
                 "I agree" first; the buttons stay off until it is ticked.
                 Two file inputs (hidden, filled by the buttons): "selfie" gets
                 the camera pop-up's photo or the chosen file; "selfie_camera"
                 is the phone-camera fallback. The server uses whichever is
                 filled. data-fv-own: this step shows its own messages
                 (assets/js/form-validate.js leaves these inputs alone). -->
        <section class="reg-section" id="photoStep">
            <h2 class="reg-section-title"><span class="reg-step">5</span> Your photo</h2>
            <p class="reg-hint reg-id-intro">A clear photo of your face. The front desk checks it against your ID; after that it becomes your profile photo, so doctors and staff can recognise you.</p>
            <div class="reg-photo">
                <div class="reg-photo-pick">
                    <div class="reg-photo-box" id="selfieBox">
                        <span class="reg-photo-empty" id="selfieEmpty">
                            <svg viewBox="0 0 24 24" width="34" height="34" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M4 8h3l2-3h6l2 3h3v11H4z" />
                                <circle cx="12" cy="13" r="3.5" />
                            </svg>
                            <?= $editReq ? 'Your photo is saved' : 'No photo yet' ?>
                        </span>
                        <img id="selfiePreview" alt="Your photo" hidden>
                    </div>
                </div>
                <div class="reg-photo-side">
                    <b>Photo rules</b>
                    <ul>
                        <?php foreach (PP_RULES as $rule): ?><li><?= htmlspecialchars($rule) ?></li><?php endforeach; ?>
                        <li>Not blurry, not too dark and not too bright &mdash; it is checked when you take it</li>
                    </ul>
                    <label class="reg-consent" for="selfie_consent">
                        <input type="checkbox" id="selfie_consent" name="selfie_consent" value="1" <?= !empty($_POST['selfie_consent']) ? 'checked' : '' ?> required data-ff-msg="Please agree that your photo is kept with your hospital record.">
                        <span>I agree. <?= htmlspecialchars(PP_CONSENT_TEXT) ?></span>
                    </label>
                    <div class="reg-photo-btns">
                        <button type="button" class="reg-photo-btn btn-tint" id="selfieTake" disabled>Take photo</button>
                        <button type="button" class="reg-photo-btn" id="selfieUpload" disabled>Upload a file</button>
                        <input type="file" id="selfie" name="selfie" class="reg-photo-input" accept="image/jpeg,image/png" tabindex="-1" aria-hidden="true" data-fv-own>
                        <!-- Fallback when the browser has no camera API: opens the phone camera. -->
                        <input type="file" id="selfie_camera" name="selfie_camera" class="reg-photo-input" accept="image/jpeg,image/png" capture="user" tabindex="-1" aria-hidden="true" data-fv-own>
                    </div>
                    <p class="reg-photo-hint" id="selfieHint">Click &lsquo;I agree&rsquo; first to take or upload your photo.</p>
                    <?php if ($editReq): ?><p class="reg-photo-hint">Your photo from before is kept. Take or upload a new one only to replace it.</p><?php endif; ?>
                    <p class="reg-photo-msg" id="selfieMsg" role="alert" <?= isset($field_errors['selfie']) ? '' : 'hidden' ?>><?= htmlspecialchars($field_errors['selfie'] ?? '') ?></p>
                </div>
            </div>
        </section>
        <!-- 6. Valid ID (2026-10-14): checked by the front desk before the
                 account is created - includes/registration.php. -->
        <section class="reg-section">
            <h2 class="reg-section-title"><span class="reg-step">6</span> Valid ID</h2>
            <p class="reg-hint reg-id-intro">A government ID with your photo, so the OMCDH front desk can confirm it's really you. The name, date of birth and sex on it must match what you typed above.</p>
            <div class="reg-row reg-cols-2">
                <div class="reg-field">
                    <label for="id_type">ID type<span class="reg-req">*</span></label>
                    <select id="id_type" name="id_type" required>
                        <option value="">Select your ID</option>
                        <?php foreach (REG_ID_TYPES as $idKey => [$idLabel]): ?>
                            <option value="<?= $idKey ?>" <?= ($_POST['id_type'] ?? '') === $idKey ? 'selected' : '' ?>><?= htmlspecialchars($idLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="reg-field">
                    <label for="id_number">ID number<span class="reg-req">*</span></label>
                    <input type="text" id="id_number" name="id_number" minlength="4" maxlength="30" pattern="[A-Za-z0-9\-]{4,30}" placeholder="As printed on the ID" value="<?= $old('id_number') ?>" required autocomplete="off" data-guard="off" title="4 to 30 letters, numbers or dashes">
                    <div class="reg-hint">4&ndash;30 letters, numbers or dashes, as printed on the ID.</div>
                </div>
            </div>
            <!-- The uploads stay off until the ID number is filled (2026-12-08). -->
            <fieldset class="reg-gated" id="idDocs" data-gate="id_number">
            <p class="reg-gate-hint" data-gate-hint>Enter the ID number first.</p>
            <div class="reg-field">
                <label for="id_front">Photo or scan of the ID &mdash; front<span class="reg-req">*</span></label>
                <label class="reg-drop" for="id_front">
                    <span class="reg-drop-ic" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M12 16V4M7 9l5-5 5 5" />
                            <path d="M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3" />
                        </svg></span>
                    <span class="reg-drop-text"><b>Choose a file or drag it here</b><small>JPG, PNG or PDF &middot; up to 5 MB &middot; the whole card, readable, not blurry</small></span>
                    <span class="reg-drop-btn">Browse&hellip;</span>
                </label>
                <input type="file" id="id_front" name="id_front" class="reg-file" accept="image/jpeg,image/png,application/pdf" <?= $editReq ? '' : 'required' ?>>
                <?php if ($editReq): ?><div class="reg-hint">Your ID from before is kept. Choose a file only to replace it.</div><?php endif; ?>
                <div class="reg-file-chosen" data-for="id_front" hidden></div>
            </div>
            <div class="reg-field">
                <label for="id_back">Back of the ID<span class="reg-opt">(optional)</span></label>
                <label class="reg-drop reg-drop-small" for="id_back">
                    <span class="reg-drop-ic" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M12 16V4M7 9l5-5 5 5" />
                            <path d="M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3" />
                        </svg></span>
                    <span class="reg-drop-text"><b>Choose a file</b><small>For IDs with details on the back</small></span>
                    <span class="reg-drop-btn">Browse&hellip;</span>
                </label>
                <input type="file" id="id_back" name="id_back" class="reg-file" accept="image/jpeg,image/png,application/pdf">
                <div class="reg-file-chosen" data-for="id_back" hidden></div>
            </div>
            </fieldset>
            <label class="reg-consent" for="id_consent">
                <input type="checkbox" id="id_consent" name="id_consent" value="1" <?= !empty($_POST['id_consent']) ? 'checked' : '' ?> required data-ff-msg="Please agree to let OMCDH check your ID.">
                <span>I agree that OMCDH may check this ID to confirm my identity. It is used only for that and kept only as long as the Data Privacy Act allows.</span>
            </label>
        </section>

        <div class="reg-actions">
            <!-- 2026-12-18: the box opens a pop-up with the Privacy Notice, then
                 the Terms of Use (privacy.php / terms.php ?embed=1). Each must be
                 scrolled to the end before going on; the "I agree" box is at the
                 end of the Terms and ticks this one. Without JavaScript this is
                 the plain box with links, as before. -->
            <!-- Privacy Notice + Terms of Use (2026-12-06): required; checked on
                 the server too (reg_error 'terms_consent'). 2026-12-12: the
                 red row and the message under it come from form-validate.js /
                 form-feedback.js, also for the server's answer. -->
            <div class="reg-terms">
                <label class="reg-consent" for="terms_consent">
                    <input type="checkbox" id="terms_consent" name="terms_consent" value="1" <?= !empty($_POST['terms_consent']) ? 'checked' : '' ?> required data-ff-msg="Please read and agree to the Privacy Notice and Terms of Use.">
                    <span>I have read and agree to the <a href="privacy.php" target="_blank" rel="noopener" data-legal="privacy">Privacy Notice</a> and <a href="terms.php" target="_blank" rel="noopener" data-legal="terms">Terms of Use</a>.<span class="reg-req">*</span></span>
                </label>
                <p class="reg-hint reg-terms-hint" id="termsHint" hidden>Tick the box to read both first &mdash; you can agree at the end.</p>
            </div>
            <?php if ($editReq): ?>
                <button type="submit" class="btn-primary reg-submit">Save changes</button>
                <p class="reg-note"><a href="register-verify.php">Cancel &mdash; back to the code</a></p>
            <?php else: ?>
                <button type="submit" class="btn-primary reg-submit">Continue &mdash; send my code</button>
            <?php endif; ?>
            <p class="reg-note">Your account is created after you enter the code and the front desk has checked your ID.</p>
            <p class="reg-note"><span class="reg-req">*</span> Required</p>
            <p class="reg-footer">Already have an account? <a href="login.php" data-wipe="Log in">Log in</a></p>
        </div>
    </form>
    </main>

    <!-- Privacy Notice + Terms of Use pop-up (2026-12-18) -->
    <div class="lgm-back" id="legalModal" hidden>
        <div class="lgm" role="dialog" aria-modal="true" aria-labelledby="lgmTitle">
            <header class="lgm-head">
                <div>
                    <h2 id="lgmTitle">Before you create your account</h2>
                    <p class="lgm-sub">Please read both to the end.</p>
                </div>
                <button type="button" class="lgm-x" id="lgmClose" aria-label="Close">&times;</button>
            </header>
            <nav class="lgm-steps" aria-label="Documents">
                <button type="button" data-step="privacy"><span class="lgm-n">1</span> Privacy Notice</button>
                <button type="button" data-step="terms"><span class="lgm-n">2</span> Terms of Use</button>
            </nav>
            <iframe class="lgm-frame" id="lgmFrame" title="Privacy Notice"></iframe>
            <footer class="lgm-foot">
                <p class="lgm-hint" id="lgmHint" aria-live="polite">Scroll to the end to continue.</p>
                <div class="lgm-acts" id="lgmActsPrivacy">
                    <button type="button" class="btn-primary lgm-btn" id="lgmNext" disabled>Next: Terms of Use</button>
                </div>
                <div class="lgm-acts" id="lgmActsTerms" hidden>
                    <label class="reg-consent lgm-agree">
                        <input type="checkbox" id="lgmAgree" disabled>
                        <span>I have read and agree to the Privacy Notice and Terms of Use.</span>
                    </label>
                    <div class="lgm-btns">
                        <button type="button" class="lgm-ghost" id="lgmBack">&larr; Back</button>
                        <button type="button" class="btn-primary lgm-btn" id="lgmOk" disabled>Agree and continue</button>
                    </div>
                </div>
            </footer>
        </div>
    </div>

    <!-- Typing rules: +63 mobile, letters-only names, numbers-only fields (2026-10-15). -->
    <script>
        // Privacy Notice + Terms of Use pop-up (2026-12-18).
        (function() {
            const box = document.getElementById('terms_consent');
            const modal = document.getElementById('legalModal');
            if (!box || !modal) return;
            const frame = document.getElementById('lgmFrame');
            const hint = document.getElementById('lgmHint');
            const next = document.getElementById('lgmNext');
            const agree = document.getElementById('lgmAgree');
            const ok = document.getElementById('lgmOk');
            const actsP = document.getElementById('lgmActsPrivacy');
            const actsT = document.getElementById('lgmActsTerms');
            const SRC = { privacy: 'privacy.php?embed=1', terms: 'terms.php?embed=1' };
            const NAME = { privacy: 'Privacy Notice', terms: 'Terms of Use' };
            // Already ticked (coming back to fix the form): both count as read.
            const read = { privacy: box.checked, terms: box.checked };
            let step = 'privacy', lastFocus = null, unbind = null;

            document.getElementById('termsHint').hidden = false;

            function sync() {
                modal.querySelectorAll('[data-step]').forEach(function(b) {
                    const s = b.dataset.step;
                    b.classList.toggle('on', s === step);
                    b.classList.toggle('done', read[s]);
                    b.setAttribute('aria-current', s === step ? 'step' : 'false');
                    b.querySelector('.lgm-n').textContent = read[s] ? '\u2713' : (s === 'privacy' ? '1' : '2');
                    // The Terms open only after the Privacy Notice was read.
                    b.disabled = s === 'terms' && !read.privacy;
                });
                actsP.hidden = step !== 'privacy';
                actsT.hidden = step !== 'terms';
                next.disabled = !read.privacy;
                agree.disabled = !read.terms;
                if (!read.terms) agree.checked = false;
                ok.disabled = !(read.privacy && read.terms && agree.checked);
                hint.textContent = read[step] ?
                    (step === 'privacy' ? 'Done. Go on to the Terms of Use.' : 'Done. Tick the box to agree.') :
                    'Scroll to the end of the ' + NAME[step] + ' to continue.';
                hint.classList.toggle('ok', read[step]);
            }

            function watch() {
                if (unbind) unbind();
                unbind = null;
                let w;
                try { w = frame.contentWindow; w.document.body; } catch (e) { return; }
                const s = step;
                const check = function() {
                    const d = w.document.documentElement;
                    if (w.scrollY + w.innerHeight >= d.scrollHeight - 40) {
                        if (!read[s]) { read[s] = true; sync(); }
                    }
                };
                w.addEventListener('scroll', check, { passive: true });
                w.addEventListener('resize', check);
                unbind = function() { w.removeEventListener('scroll', check); w.removeEventListener('resize', check); };
                check();
            }
            frame.addEventListener('load', watch);

            function show(s) {
                step = s;
                frame.title = NAME[s];
                frame.src = SRC[s];
                sync();
            }

            function open(s) {
                lastFocus = document.activeElement;
                modal.hidden = false;
                document.body.classList.add('lgm-lock');
                show(s || (read.privacy ? 'terms' : 'privacy'));
                document.getElementById('lgmClose').focus();
            }

            function close() {
                modal.hidden = true;
                document.body.classList.remove('lgm-lock');
                if (unbind) unbind();
                if (lastFocus && lastFocus.focus) lastFocus.focus();
            }

            // The form's box: ticking it opens the pop-up; un-ticking works as usual.
            box.addEventListener('click', function(e) {
                if (box.checked) { // it was about to become ticked
                    e.preventDefault();
                    open();
                }
            });
            modal.parentNode.querySelectorAll('a[data-legal]').forEach(function(a) {
                a.addEventListener('click', function(e) {
                    e.preventDefault();
                    open(a.dataset.legal === 'terms' && read.privacy ? 'terms' : 'privacy');
                });
            });
            modal.querySelectorAll('[data-step]').forEach(function(b) {
                b.addEventListener('click', function() { if (!b.disabled) show(b.dataset.step); });
            });
            next.addEventListener('click', function() { show('terms'); });
            document.getElementById('lgmBack').addEventListener('click', function() { show('privacy'); });
            agree.addEventListener('change', sync);
            ok.addEventListener('click', function() {
                box.checked = true;
                box.dispatchEvent(new Event('change', { bubbles: true }));
                box.dispatchEvent(new Event('input', { bubbles: true }));
                close();
            });
            document.getElementById('lgmClose').addEventListener('click', close);
            modal.addEventListener('click', function(e) { if (e.target === modal) close(); });
            document.addEventListener('keydown', function(e) {
                if (modal.hidden) return;
                if (e.key === 'Escape') { e.preventDefault(); close(); }
                if (e.key === 'Tab') {
                    const f = Array.prototype.filter.call(modal.querySelectorAll('button, input, iframe'), function(x) { return !x.disabled && x.offsetParent !== null; });
                    if (!f.length) return;
                    if (e.shiftKey && document.activeElement === f[0]) { e.preventDefault(); f[f.length - 1].focus(); }
                    else if (!e.shiftKey && document.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
                }
            });
            sync();
        })();
    </script>
    <script src="assets/js/input-guard.js"></script>
    <!-- Red outline on empty / invalid fields; server errors per field (2026-09-30).
         2026-12-12: shake, sliding message, "Please fix N fields" bar and the
         data-ff-rule rules (the same as the checks above) - form-feedback.js. -->
    <script>
        window.formFieldErrors = <?= json_encode($field_errors ?: new stdClass()) ?>;
    </script>
    <script src="assets/js/form-feedback.js?v=<?= @filemtime(__DIR__ . '/assets/js/form-feedback.js') ?>" defer></script>
    <script src="assets/js/form-validate.js?v=<?= @filemtime(__DIR__ . '/assets/js/form-validate.js') ?>" defer></script>
    <!-- No zoom-in on phone inputs (2026-10-18). -->
    <script src="assets/js/responsive-fixes.js?v=<?= @filemtime(__DIR__ . '/assets/js/responsive-fixes.js') ?>" defer></script>
    <script src="assets/js/address-picker.js"></script>
    <script src="assets/js/photo-capture.js?v=<?= @filemtime(__DIR__ . '/assets/js/photo-capture.js') ?>"></script>
    <script src="assets/js/location-finder.js" defer></script>
    <script>
        // Valid ID file boxes (2026-10-14): show the chosen file (with a small
        // preview for photos), check size / type before sending, drag & drop.
        document.querySelectorAll('.reg-file').forEach(function(input) {
            const box = document.querySelector('.reg-file-chosen[data-for="' + input.id + '"]');
            const drop = document.querySelector('.reg-drop[for="' + input.id + '"]');

            function show() {
                const f = input.files[0];
                box.innerHTML = '';
                box.hidden = !f;
                drop.classList.toggle('has-file', !!f);
                if (!f) {
                    input.setCustomValidity('');
                    return;
                }
                const okType = ['image/jpeg', 'image/png', 'application/pdf'].indexOf(f.type) !== -1;
                const okSize = f.size <= <?= REG_ID_MAX_BYTES ?>;
                const thumb = document.createElement('span');
                thumb.className = 'reg-thumb';
                if (okType && f.type !== 'application/pdf') {
                    const img = document.createElement('img');
                    img.alt = '';
                    img.src = URL.createObjectURL(f);
                    thumb.appendChild(img);
                } else {
                    thumb.textContent = f.type === 'application/pdf' ? 'PDF' : '?';
                }
                const info = document.createElement('span');
                info.className = 'reg-file-info';
                const name = document.createElement('b');
                name.textContent = f.name;
                const meta = document.createElement('small');
                meta.textContent = (f.size < 1048576 ? Math.max(1, Math.round(f.size / 1024)) + ' KB' : (f.size / 1048576).toFixed(1) + ' MB') + (!okType ? ' · must be JPG, PNG or PDF' : !okSize ? ' · too large (up to 5 MB)' : '');
                if (!okType || !okSize) meta.className = 'bad';
                info.append(name, meta);
                const rm = document.createElement('button');
                rm.type = 'button';
                rm.className = 'reg-file-rm';
                rm.textContent = 'Remove';
                rm.addEventListener('click', function() {
                    input.value = '';
                    show();
                });
                box.append(thumb, info, rm);
                input.setCustomValidity(!okType ? 'Choose a JPG, PNG or PDF file.' : !okSize ? 'The file is too large - up to 5 MB.' : '');
            }
            input.addEventListener('change', show);
            ['dragover', 'dragenter'].forEach(function(ev) {
                drop.addEventListener(ev, function(e) {
                    e.preventDefault();
                    drop.classList.add('drag');
                });
            });
            ['dragleave', 'drop'].forEach(function(ev) {
                drop.addEventListener(ev, function() {
                    drop.classList.remove('drag');
                });
            });
            drop.addEventListener('drop', function(e) {
                e.preventDefault();
                if (input.disabled) return; // still locked (2026-12-08 gates below)
                if (e.dataTransfer.files.length) {
                    input.files = e.dataTransfer.files;
                    show();
                }
            });
        });

        // Upload gates (2026-12-08): a fieldset[data-gate] stays disabled
        // until its field is valid - the PhilHealth uploads need the 12-digit
        // PIN, the Valid ID uploads need the ID number (4-30 letters, digits,
        // dashes). PhilHealth: "card" shows front + back (both required),
        // "MDR" one page; the other boxes are disabled so they aren't sent.
        // Edit mode: a saved document of the same type needs no new files.
        (function() {
            const GATES = {
                philhealth_id: function(v) { return /^\d{12}$/.test(v.replace(/[\s-]/g, '')) && /^[\d\s-]+$/.test(v); },
                id_number: function(v) { return /^[A-Za-z0-9-]{4,30}$/.test(v.trim()); }
            };
            // PhilHealth answer (2026-12-20): only "has_pin" opens the number.
            const phAnswer = function() {
                const r = document.querySelector('input[name="ph_membership"]:checked');
                return r ? r.value : '';
            };
            document.querySelectorAll('fieldset[data-gate]').forEach(function(fs) {
                const field = document.getElementById(fs.dataset.gate);
                const hint = fs.querySelector('[data-gate-hint]');
                const isPh = fs.id === 'phDocs';
                function sync() {
                    // Any answer but "I have my PhilHealth number": no number, no uploads.
                    const answer = isPh ? phAnswer() : '';
                    const none = isPh && answer !== 'has_pin';
                    if (isPh) {
                        fs.hidden = none;
                        field.disabled = none;
                        field.required = !none;
                        if (none) field.value = '';
                        document.getElementById('phPinRow').hidden = none;
                        document.getElementById('phNoteMember').hidden = answer !== 'member_no_pin';
                        document.getElementById('phNoteNone').hidden = answer !== 'not_member';
                        fs.querySelectorAll('input[name="ph_doc_type"]').forEach(function(r) { r.required = !none; });
                    }
                    const open = !none && GATES[fs.dataset.gate](field.value);
                    fs.disabled = !open;
                    fs.classList.toggle('is-locked', !open);
                    if (hint) hint.hidden = open;
                    if (!isPh) return;
                    const picked = fs.querySelector('input[name="ph_doc_type"]:checked');
                    const type = picked ? picked.value : '';
                    const keep = fs.dataset.saved !== '' && fs.dataset.saved === type;
                    fs.querySelectorAll('[data-ph-for]').forEach(function(group) {
                        const on = group.dataset.phFor === type;
                        group.hidden = !on;
                        group.querySelectorAll('input[type=file]').forEach(function(inp) {
                            inp.disabled = !on || !open;
                            inp.required = on && open && !keep;
                        });
                    });
                }
                field.addEventListener('input', sync);
                fs.addEventListener('change', sync);
                if (isPh) document.querySelectorAll('input[name="ph_membership"]').forEach(function(r) { r.addEventListener('change', sync); });
                sync();
            });
        })();

        // Your photo (2026-12-05).
        //  - "I agree" first: Take photo / Upload a file stay off until it is
        //    ticked; unticking turns them off again and the form can't be sent.
        //  - Every photo (camera pop-up, file, phone-camera fallback) is checked
        //    by PhotoCapture.checkFile: too small / too dark / too bright /
        //    blurry is shown with its reason, NOT kept in the form, and the
        //    button reads "Retake photo". The server checks again.
        //  - "Take or upload a photo of your face." only shows when someone
        //    tries to send the form without a photo.
        (function() {
            const form = document.getElementById('photoStep').closest('form');
            const consent = document.getElementById('selfie_consent');
            const cam = document.getElementById('selfie_camera');
            const file = document.getElementById('selfie');
            const take = document.getElementById('selfieTake');
            const upload = document.getElementById('selfieUpload');
            const img = document.getElementById('selfiePreview');
            const empty = document.getElementById('selfieEmpty');
            const box = document.getElementById('selfieBox');
            const hint = document.getElementById('selfieHint');
            const msg = document.getElementById('selfieMsg');
            const MAX = <?= PP_MAX_BYTES ?>;
            // From the server after a failed submit (the file can't be kept).
            const serverMsg = msg.hidden ? '' : msg.textContent;
            let state = 'none'; // none | checking | ok | bad
            let reason = '';
            let camMsg = ''; // "Camera not available or blocked..."
            let triedSubmit = false;
            let url = null;
            let seq = 0;

            function setPreview(f) {
                if (url) URL.revokeObjectURL(url);
                url = f ? URL.createObjectURL(f) : null;
                if (url) img.src = url;
                else img.removeAttribute('src');
            }

            function render() {
                const agreed = consent.checked;
                take.disabled = !agreed;
                upload.disabled = !agreed;
                hint.hidden = agreed;
                img.hidden = !url;
                empty.hidden = !!url;
                box.classList.toggle('has', state === 'ok');
                box.classList.toggle('bad', state === 'bad');
                let text = '',
                    cls = '';
                if (state === 'bad') text = reason;
                else if (state === 'checking') {
                    text = 'Checking your photo…';
                    cls = 'info';
                } else if (state === 'none' && camMsg) text = camMsg;
                else if (state === 'none' && triedSubmit) text = 'Take or upload a photo of your face.';
                else if (state === 'none' && serverMsg) text = serverMsg;
                msg.textContent = text;
                msg.className = 'reg-photo-msg' + (cls ? ' ' + cls : '');
                msg.hidden = !text;
                take.textContent = state === 'ok' || state === 'bad' ? 'Retake photo' : 'Take photo';
            }

            // A photo arrived in one of the inputs (its "change" event).
            function accept(f, other) {
                if (f) other.value = ''; // one photo only
                camMsg = '';
                const my = ++seq;
                if (!f) {
                    state = 'none';
                    setPreview(null);
                    render();
                    return;
                }
                if (['image/jpeg', 'image/png'].indexOf(f.type) === -1 || f.size > MAX) {
                    reason = f.size > MAX ? 'The photo is too large - up to 5 MB.' : 'The photo must be a JPG or PNG picture.';
                    state = 'bad';
                    setPreview(null);
                    cam.value = '';
                    file.value = '';
                    render();
                    return;
                }
                setPreview(f);
                state = 'checking';
                render();
                window.PhotoCapture.checkFile(f).then(function(res) {
                    if (my !== seq) return; // a newer photo came in
                    if (res.ok) {
                        state = 'ok';
                    } else {
                        // Shown with its reason, but not sent with the form.
                        state = 'bad';
                        reason = res.message;
                        cam.value = '';
                        file.value = '';
                    }
                    render();
                });
            }

            file.addEventListener('change', function() {
                accept(file.files[0] || null, cam);
            });
            cam.addEventListener('change', function() {
                accept(cam.files[0] || null, file);
            });
            consent.addEventListener('change', render);
            upload.addEventListener('click', function() {
                if (consent.checked) file.click();
            });
            // Take photo: the camera pop-up; its photo goes into the normal
            // file input ("change" fires), so the upload and server checks
            // stay the same. No camera API at all -> the phone-camera input.
            take.addEventListener('click', function() {
                if (!consent.checked) return;
                window.PhotoCapture.open({
                    title: 'Take your photo',
                    onUse: function(photo) {
                        if (!window.PhotoCapture.putInInput(file, photo)) cam.click();
                        take.focus();
                    },
                    onError: function(message) {
                        camMsg = message;
                        render();
                        take.focus();
                    },
                    onFallback: function() {
                        cam.click();
                    }
                });
            });
            // Pressing "Create account" (or Enter, which clicks it): the
            // browser may stop the form for an empty field elsewhere before
            // "submit" fires, so say "no photo" here too, next to the others.
            form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function(b) {
                b.addEventListener('click', function() {
                    if (state === 'none') {
                        triedSubmit = true;
                        render();
                    }
                });
            });
            // Sending the form: needs "I agree" and a photo that passed.
            form.addEventListener('submit', function(e) {
                if (consent.checked && state === 'ok' && ((file.files && file.files[0]) || (cam.files && cam.files[0]))) return;
                // Edit mode: the saved photo is kept when no new one is chosen.
                if (<?= $editReq ? 'true' : 'false' ?> && consent.checked && state === 'none') return;
                e.preventDefault();
                if (state === 'none') triedSubmit = true;
                render();
                document.getElementById('photoStep').scrollIntoView({
                    behavior: 'smooth',
                    block: 'start'
                });
                (consent.checked ? take : consent).focus({
                    preventScroll: true
                });
            });
            render();
        })();
        // Toggles a password field between hidden (••••) and visible (plain text)
        function togglePassword(fieldId, button) {
            const field = document.getElementById(fieldId);
            const isHidden = field.type === 'password';
            field.type = isHidden ? 'text' : 'password';
            button.classList.toggle('is-visible', isHidden);
            button.setAttribute('aria-label', isHidden ? 'Hide password' : 'Show password');
        }

        // Live-checks the password as the user types and ticks off each requirement
        function checkPasswordStrength() {
            const password = document.getElementById('password').value;

            const rules = {
                'check-length': password.length >= 8,
                'check-upper': /[A-Z]/.test(password),
                'check-number': /[0-9]/.test(password),
                'check-special': /[^a-zA-Z0-9]/.test(password)
            };

            for (const [id, passed] of Object.entries(rules)) {
                document.getElementById(id).classList.toggle('valid', passed);
            }
        }
    </script>
    <!-- Shared public footer (2026-12-06, includes/public_footer.php). -->
    <?php require_once __DIR__ . '/includes/public_footer.php'; render_public_footer(); ?>
</body>

</html>
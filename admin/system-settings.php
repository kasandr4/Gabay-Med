<?php
// admin/system-settings.php
// Module — System Settings.
//
// Lets admin tune hospital policy numbers (no-show strikes, login
// lockout attempts, expiry thresholds, reorder buffer, booking window)
// without a code change. Backed by the system_settings table
// (020_create_system_settings.sql) and includes/system_settings.php's
// get_setting_int()/update_settings() helpers — every other file in the
// app that used to read a hardcoded constant now reads through those
// instead, so a value changed here takes effect immediately, no
// redeploy needed.
//
// TABS (2026-10-16): see the note above $categoryIcons below.
//
// MONTHS FIELDS (2026-09-24, 039_price_update_months_setting.sql): a
// setting with value_type 'months' (e.g. price_update_months) renders as a
// 12-month checklist instead of a number box. A hidden empty entry is
// always posted alongside the checkboxes, so unticking every month still
// reaches update_settings() - which refuses an empty selection and leaves
// the saved value as it was (flashed as an error below).
//
// Same plain form-POST-to-self + $_SESSION flash pattern as
// staff/check-in.php. Each category card below is its OWN <form> with
// its own Save button — saving one category doesn't touch the others'
// unsaved edits, since update_settings() only ever writes the keys
// actually present in that form's POST body.

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/audit_log.php';
require_once '../includes/system_settings.php';

$current_page = 'system-settings';
$today = date("F j, Y");

$flash = $_SESSION['settings_flash'] ?? null;
unset($_SESSION['settings_flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf('system-settings.php', 'settings_flash');

    // Which category card was submitted — used only to scroll back to
    // it and to word the flash message; update_settings() itself
    // doesn't need to know, since $submitted already only contains that
    // one card's fields.
    $submittedCategory = $_POST['category'] ?? '';

    // Every field on the submitted form is named settings[<setting_key>]
    // — pull the whole sub-array rather than allowlisting field names
    // here, since update_settings() already only touches keys that
    // exist in the table (see its "not a real setting key — ignore"
    // guard).
    $submitted = $_POST['settings'] ?? [];
    $adminId = $_SESSION['user_id'];

    $result = update_settings($conn, $submitted, $adminId);

    if (!empty($result['updated'])) {
        write_audit_log(
            $conn,
            $adminId,
            'admin',
            'system_settings_updated',
            'system_settings',
            'Updated: ' . implode(', ', $result['updated'])
        );
    }

    $message = empty($result['updated'])
        ? 'No changes were made.'
        : count($result['updated']) . ' setting' . (count($result['updated']) === 1 ? '' : 's') . ' updated.';

    if (!empty($result['clamped'])) {
        $message .= ' Note: ' . implode(', ', $result['clamped']) . ' had a value outside the allowed range and was adjusted to fit.';
    }

    // A months setting saved with nothing ticked is refused and kept as it
    // was (see update_settings()).
    if (!empty($result['rejected'])) {
        $message = 'At least one month must stay ticked - the month selection was not changed.'
            . (!empty($result['updated']) ? ' ' . $message : '');
    }

    $_SESSION['settings_flash'] = [
        'type' => !empty($result['rejected']) ? 'error' : (empty($result['clamped']) ? 'success' : 'warning'),
        'message' => $message,
        'category' => $submittedCategory,
    ];
    $redirect = 'system-settings.php' . ($submittedCategory !== '' ? '?tab=' . urlencode($submittedCategory) : '');
    header('Location: ' . $redirect);
    exit;
}

$groups = get_all_settings_grouped($conn);

$categoryLabels = [
    'no_show'    => 'No-Show & Cancellation',
    'security'   => 'Login Security',
    'inventory'  => 'Pharmacy & Inventory',
    'scheduling' => 'Scheduling & Booking',
    'pricing'    => 'Medicine Pricing',
];

// For 'months' settings (checklist).
$monthNames = [
    1 => 'January',
    2 => 'February',
    3 => 'March',
    4 => 'April',
    5 => 'May',
    6 => 'June',
    7 => 'July',
    8 => 'August',
    9 => 'September',
    10 => 'October',
    11 => 'November',
    12 => 'December'
];

// TABS (2026-10-16, panel revisions): one tab per category instead of five
// stacked cards. Each setting shows its unit, allowed range, WHERE in the
// system it takes effect, and who changed it last; a tab warns before you
// leave it with unsaved changes. Saving still posts only that tab's fields.
$categoryIcons = [
    'no_show'    => 'user-x',
    'security'   => 'alert',
    'inventory'  => 'pill',
    'scheduling' => 'calendar',
    'pricing'    => 'trending',
];
$categoryBlurbs = [
    'no_show'    => 'When a patient counts as a no-show, when their account is blocked, and when a cancellation counts as late.',
    'security'   => 'How many wrong passwords are allowed and how long the account and device must wait.',
    'inventory'  => 'When a stock batch is flagged as near expiry, and how reorder points are worked out.',
    'scheduling' => 'How far ahead patients can book, and how far ahead doctor-leave rescheduling looks.',
    'pricing'    => 'Which months the pharmacist may run the bulk medicine price update.',
];
$settingUsedIn = [
    'no_show_grace_minutes'            => 'Patient Admission (late window) · patient Home policy note · automatic no-show',
    'no_show_strike_limit'             => 'Automatic account block · patient Home "x of 3" · Book Appointment · Blocked page',
    'late_cancellation_window_minutes' => 'Patient cancellation · patient Home policy note',
    'login_max_failed_attempts'        => 'Sign-in page',
    'login_lockout_seconds'            => 'Sign-in page',
    'expiry_warning_days'              => 'Expiry Tracking · Stock Batches · pharmacist Home & Reports',
    'expiry_critical_days'             => 'Expiry Tracking · Stock Batches · Reports',
    'reorder_default_lead_time_days'   => 'Reorder Insights · critical stock pop-up · restock quantities',
    'reorder_safety_stock_percent'     => 'Reorder Insights · critical stock pop-up · restock quantities',
    'booking_window_days'              => 'Book Appointment (how far ahead slots show)',
    'reschedule_lookahead_days'        => 'Doctor leave → automatic rescheduling',
    'price_update_months'              => 'Head Pharmacist → Medicine Price Update',
];
function settings_unit(string $key): string
{
    if (str_ends_with($key, '_minutes')) return 'minutes';
    if (str_ends_with($key, '_seconds')) return 'seconds';
    if (str_ends_with($key, '_days')) return 'days';
    if (str_ends_with($key, '_percent')) return '%';
    if (str_contains($key, 'attempts')) return 'attempts';
    if (str_contains($key, 'strike')) return 'no-shows';
    return '';
}
$updaterNames = [];
foreach ($conn->query("SELECT DISTINCT s.updated_by, CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,'')) AS n FROM system_settings s LEFT JOIN users u ON u.user_id = s.updated_by WHERE s.updated_by IS NOT NULL")->fetch_all(MYSQLI_ASSOC) as $r) {
    $updaterNames[(int) $r['updated_by']] = trim($r['n']);
}
// Tabs follow $categoryLabels' order (No-Show first), not the table's.
$groups = array_merge(array_intersect_key(array_flip(array_keys($categoryLabels)), $groups), $groups);

// SMS TAB (2026-12-06, sql/sms_settings_2026-12-06.sql): its own pane, not the
// generic number form - the switch, the encrypted token, credits, a test
// message and the last 10 messages. Saved by system-settings-sms-actions.php.
require_once '../includes/sms.php';
$categoryLabels['sms'] = 'SMS (iProg SMS)';
$categoryIcons['sms'] = 'sms';
$categoryBlurbs['sms'] = 'Choose how sign-up and Forgot Password codes are sent: by SMS (iProg credits) or by email (free). Appointment reminders always go by email.';
$groups['sms'] = [];
$smsStatus = sms_status($conn);
$smsSwitch = sms_switch_on($conn);
$smsHasStored = sms_setting_raw($conn, 'sms_api_token_enc') !== '';
$smsUnreadable = sms_saved_token_unreadable($conn);
$smsTokenSource = sms_token_source($conn);
$smsAppKeyMissing = sms_crypto_key() === '';
$smsForced = sms_env_flag('SMS_TEST_MODE');

$tab = (string) ($_GET['tab'] ?? '');
if (!isset($groups[$tab])) {
    $tab = (string) array_key_first($groups);
}
require_once '../includes/stat_icons.php';
// Icons for the tabs: STAT_ICONS plus a chat bubble for SMS.
$navIcons = STAT_ICONS + ['sms' => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path><line x1="8" y1="9" x2="16" y2="9"></line><line x1="8" y1="13" x2="13" y2="13"></line>'];
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>System Settings - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
    <style>
        .settings-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(320px, 1fr));
            gap: 14px;
            padding: 4px 20px 20px;
        }

        .settings-field {
            display: flex;
            flex-direction: column;
            gap: 4px;
        }

        .settings-field label {
            font-size: 13px;
            font-weight: 600;
            color: var(--text-primary, var(--gm-dark-900));
        }

        .settings-field input[type="number"] {
            width: 140px;
            padding: 8px 10px;
            border: 1px solid var(--gm-n-200);
            border-radius: 8px;
            font-size: 14px;
        }

        .settings-field .settings-help {
            font-size: 12px;
            color: var(--gm-n-600);
            max-width: 420px;
            font-weight: 500;
        }

        .settings-field .settings-bounds {
            font-size:12px;
            color: var(--gm-n-600);
            font-weight: 500;
        }

        .settings-field.settings-field-months {
            grid-column: 1 / -1;
        }

        .settings-months {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(130px, 1fr));
            gap: 8px;
            max-width: 720px;
            margin: 4px 0 2px;
        }

        .settings-month {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 8px 10px;
            border: 1px solid var(--gm-n-200);
            border-radius: 8px;
            font-size: 13.5px;
            cursor: pointer;
        }

        .settings-month input {
            width: 16px;
            height: 16px;
            margin: 0;
            accent-color: var(--teal);
        }

        .settings-month:has(input:checked) {
            border-color: var(--teal);
            background: var(--teal-light, var(--gm-primary-50));
        }

        .settings-card-footer {
            display: flex;
            justify-content: flex-end;
            padding: 6px 20px 18px;
        }

        /* Months field split into a checklist column + a column showing
           what's actually saved/active right now (i.e. what the
           pharmacist portal is currently enforcing), so unsaved
           checkbox clicks can't be mistaken for the live value
           (2026-09-24). */
        .settings-months-split {
            display: flex;
            flex-wrap: wrap;
            gap: 20px;
            align-items: flex-start;
        }

        .settings-months {
            flex: 1 1 420px;
            max-width: 720px;
        }

        .settings-current {
            flex: 0 0 220px;
            border: 1px dashed var(--gm-n-300);
            border-radius: 8px;
            background: var(--gm-n-75);
            padding: 12px 14px;
            cursor: default;
        }

        .settings-current-label {
            display: block;
            font-size:12px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--gm-n-600);
            margin-bottom: 8px;
        }

        .settings-current-value {
            font-size: 14px;
            font-weight: 600;
            color: var(--text-primary, var(--gm-dark-900));
            user-select: none;
        }

        .settings-current-empty {
            font-size: 13px;
            color: var(--gm-n-600);
            font-style: italic;
        }

        @media (max-width: 720px) {
            .settings-current {
                flex-basis: 100%;
            }
        }

        /* Save-confirmation toast (mirrors admin/user-management.php's
           .um-toast so a settings save is as visible as a user-management
           action) (2026-09-24). */
        .settings-toast-host {
            position: fixed;
            top: 20px;
            right: 20px;
            z-index: 2400;
            display: flex;
            flex-direction: column;
            gap: 10px;
            max-width: 340px;
        }

        .settings-toast {
            background: var(--surface, var(--gm-white));
            border-left: 4px solid var(--teal, var(--gm-primary));
            box-shadow: var(--shadow-lg, 0 10px 30px rgb(var(--gm-deep-rgb) / 0.08));
            border-radius: var(--radius-sm, 10px);
            padding: 12px 16px;
            font-size: 13.5px;
            color: var(--text-primary, var(--gm-n-900));
            opacity: 0;
            transform: translateX(20px);
            transition: opacity 0.2s ease, transform 0.2s ease;
        }

        .settings-toast.settings-toast-show {
            opacity: 1;
            transform: translateX(0);
        }

        .settings-toast.settings-toast-error {
            border-left-color: var(--red, var(--gm-red));
        }

        /* Tabs layout (2026-10-16) */
        .st-layout {
            display: grid;
            grid-template-columns: 260px minmax(0, 1fr);
            gap: 20px;
            align-items: start;
        }

        .st-nav {
            display: flex;
            flex-direction: column;
            gap: 6px;
            position: sticky;
            top: 20px;
        }

        .st-nav-item {
            display: flex;
            gap: 12px;
            align-items: center;
            padding: 12px 14px;
            border-radius: 12px;
            border: 2px solid transparent;
            background: var(--surface, var(--gm-white));
            text-decoration: none;
            color: inherit;
            box-shadow: var(--shadow-md);
        }

        .st-nav-item:hover {
            border-color: var(--teal-light, var(--gm-n-200));
        }

        .st-nav-item.is-on {
            border-color: var(--teal);
        }

        .st-nav-ic {
            width: 38px;
            height: 38px;
            border-radius: 10px;
            background: var(--teal-light, var(--gm-primary-50));
            color: var(--teal-dark, var(--gm-primary-700));
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .st-nav-txt b {
            display: block;
            font-size: 14px;
        }

        .st-nav-txt small {
            font-size: 12px;
            color: var(--text-secondary);
            font-weight: 500;
        }

        .st-pane {
            padding: 0;
        }

        .st-pane-head {
            padding: 20px 24px 14px;
            border-bottom: 1px solid var(--border);
        }

        .st-pane-head h2 {
            margin: 0 0 4px;
            font-size: 19px;
        }

        .st-pane-head p {
            margin: 0;
            font-size: 14px; /* was 13.5px - body text min 14px (WCAG, 2026-12-06) */
            color: var(--text-secondary);
        }

        .st-rows {
            padding: 0 24px;
        }

        .st-row {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 240px;
            gap: 20px;
            padding: 18px 0;
            border-bottom: 1px solid var(--border);
            align-items: start;
        }

        .st-row.is-wide {
            grid-template-columns: minmax(0, 1fr);
        }

        .st-row:last-child {
            border-bottom: 0;
        }

        .st-row.is-changed {
            /* eased fade (multi-stop), amber = changed, not saved yet */
            background: linear-gradient(90deg, rgb(var(--gm-amber-rgb) / .07) 0, rgb(var(--gm-amber-rgb) / .043) 15%, rgb(var(--gm-amber-rgb) / .021) 30%, rgb(var(--gm-amber-rgb) / .008) 42%, rgb(var(--gm-amber-rgb) / .003) 51%, rgb(var(--gm-amber-rgb) / 0) 60%);
        }

        .st-row-info b {
            font-size: 14.5px;
        }

        .st-row-info p {
            margin: 4px 0 6px;
            font-size: 14px; /* was 13px - body text min 14px (WCAG, 2026-12-06) */
            color: var(--text-secondary);
            line-height: 1.5;
            max-width: 620px;
        }

        .st-used {
            display: block;
            font-size: 12px;
            color: var(--teal-dark, var(--gm-primary-700));
            font-weight: 600;
        }

        .st-changed {
            display: block;
            font-size:12px;
            color: var(--gm-n-600);
            margin-top: 2px;
            font-weight: 500;
        }

        .st-num {
            display: flex;
            align-items: center;
            border: 1px solid var(--gm-n-200);
            border-radius: 10px;
            overflow: hidden;
            background: var(--gm-white);
        }

        .st-num:focus-within {
            border-color: var(--teal);
            box-shadow: 0 0 0 3px rgb(var(--gm-primary-rgb) / .12);
        }

        .st-num input {
            flex: 1;
            min-width: 0;
            border: 0;
            padding: 10px 12px;
            font: inherit;
            font-size: 15px;
            font-weight: 700;
            outline: none;
        }

        .st-unit {
            padding: 0 12px;
            font-size: 13px;
            color: var(--text-secondary);
            background: var(--gm-n-50);
            align-self: stretch;
            display: flex;
            align-items: center;
            border-left: 1px solid var(--gm-n-200);
        }

        .st-range {
            display: block;
            font-size:12px;
            color: var(--gm-n-600);
            margin-top: 6px;
            font-weight: 500;
        }

        .st-row.is-wide .settings-months {
            grid-template-columns: repeat(6, minmax(0, 1fr));
            max-width: 640px;
        }

        .st-saved {
            display: block;
            font-size: 12.5px;
            color: var(--text-secondary);
            margin-top: 8px;
            font-weight: 500;
        }

        .st-foot {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 10px;
            padding: 14px 24px;
            border-top: 1px solid var(--border);
            background: var(--gm-n-25);
            border-radius: 0 0 var(--radius-lg, 16px) var(--radius-lg, 16px);
            position: sticky;
            bottom: 0;
        }

        .st-foot [hidden] {
            display: none !important;
        }

        .st-dirty {
            margin-right: auto;
            font-size: 13px;
            font-weight: 600;
            color: var(--gm-amber-700);
        }

        .st-foot .btn:disabled {
            opacity: .5;
            cursor: not-allowed;
        }

        @media (max-width: 480px) {
            .st-nav {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .st-nav-txt small {
                display: none;
            }
        }

        @media (max-width: 960px) {
            .st-layout {
                grid-template-columns: minmax(0, 1fr);
            }

            /* Every tab visible at once on small screens - no sideways scrolling. */
            .st-nav {
                position: static;
                display: grid;
                grid-template-columns: repeat(auto-fill, minmax(170px, 1fr));
                gap: 8px;
            }

            .st-nav-item {
                padding: 10px;
                gap: 10px;
                min-width: 0;
            }

            .st-nav-ic {
                width: 32px;
                height: 32px;
            }

            .st-nav-txt {
                min-width: 0;
            }

            .st-nav-txt b {
                font-size: 13px;
                line-height: 1.25;
            }

            .st-row {
                grid-template-columns: minmax(0, 1fr);
            }

            .st-row.is-wide .settings-months {
                grid-template-columns: repeat(4, minmax(0, 1fr));
            }
        }

        .settings-toast.settings-toast-warning {
            border-left-color: var(--gm-amber);
        }

        /* SMS tab (2026-12-06) */
        .sms-pane {
            display: flex;
            flex-direction: column;
            gap: 20px;
            min-width: 0;
        }

        .sms-top {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 280px;
            gap: 20px;
            align-items: start;
        }

        .sms-side {
            display: flex;
            flex-direction: column;
            gap: 20px;
        }

        .sms-card {
            padding: 18px 20px;
        }

        .sms-card-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            margin-bottom: 10px;
        }

        .sms-card-head h3 {
            margin: 0;
            font-size: 15px;
        }

        .sms-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 3px 10px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
        }

        .sms-pill::before {
            content: '';
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: currentColor;
        }

        .sms-pill.is-on {
            background: var(--gm-green-50);
            color: var(--gm-green-700);
        }

        .sms-pill.is-off {
            background: var(--gm-n-75);
            color: var(--gm-n-600);
        }

        .sms-credits b {
            font-size: 30px;
            line-height: 1.1;
        }

        .sms-credits span {
            font-size: 13px;
            color: var(--text-secondary);
        }

        .sms-low {
            margin-top: 8px;
            padding: 8px 10px;
            border-radius: 8px;
            background: var(--gm-amber-50);
            color: var(--gm-amber-700);
            font-size: 12.5px;
            font-weight: 600;
        }

        .sms-muted {
            margin: 8px 0 10px;
            font-size: 12.5px;
            color: var(--text-secondary);
            font-weight: 500;
        }

        .sms-empty {
            padding: 6px 24px 18px;
        }

        .sms-alert {
            margin: 14px 24px 0;
            padding: 10px 12px;
            border-radius: 10px;
            background: var(--gm-amber-50);
            border: 1px solid var(--gm-amber-200);
            color: var(--gm-amber-700);
            font-size: 13px;
            line-height: 1.45;
        }

        .sms-input {
            width: 100%;
            box-sizing: border-box;
            padding: 10px 12px;
            border: 1px solid var(--gm-n-200);
            border-radius: 10px;
            font: inherit;
            font-size: 14px;
            background: var(--gm-white);
        }

        .sms-input:focus {
            outline: none;
            border-color: var(--teal);
            box-shadow: 0 0 0 3px rgb(var(--gm-primary-rgb) / .12);
        }

        .sms-input:disabled {
            background: var(--gm-n-75);
            cursor: not-allowed;
        }

        .sms-check {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-top: 10px;
            font-size: 13px;
            cursor: pointer;
        }

        .sms-check input {
            accent-color: var(--red, var(--gm-red));
        }

        .sms-switch {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            cursor: pointer;
            user-select: none;
        }

        .sms-switch input {
            position: absolute;
            opacity: 0;
            width: 1px;
            height: 1px;
        }

        .sms-switch-track {
            position: relative;
            width: 46px;
            height: 26px;
            border-radius: 999px;
            background: var(--gm-n-300);
            transition: background .15s;
        }

        .sms-switch-track::after {
            content: '';
            position: absolute;
            top: 3px;
            left: 3px;
            width: 20px;
            height: 20px;
            border-radius: 50%;
            background: var(--gm-white);
            box-shadow: 0 1px 3px rgb(var(--gm-deep-rgb) / .2);
            transition: transform .15s;
        }

        .sms-switch input:checked+.sms-switch-track {
            background: var(--teal);
        }

        .sms-switch input:checked+.sms-switch-track::after {
            transform: translateX(20px);
        }

        .sms-switch input:focus-visible+.sms-switch-track {
            box-shadow: 0 0 0 3px rgb(var(--gm-primary-rgb) / .25);
        }

        .sms-switch-txt {
            font-weight: 700;
            font-size: 14px;
        }

        .sms-state {
            margin-right: auto;
            font-size: 13px;
            color: var(--text-secondary);
        }

        .sms-test {
            display: flex;
            gap: 8px;
        }

        .sms-test .btn {
            flex-shrink: 0;
        }

        .sms-card .btn:disabled {
            opacity: .5;
            cursor: not-allowed;
        }

        .sms-test-ok {
            color: var(--gm-green-700);
        }

        .sms-test-err {
            color: var(--gm-red-700);
        }

        .sms-table-wrap {
            overflow-x: auto;
            padding: 0 24px 16px;
        }

        .sms-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13.5px;
        }

        .sms-table th {
            text-align: left;
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: .04em;
            color: var(--text-secondary);
            padding: 12px 10px 8px 0;
            border-bottom: 1px solid var(--border);
            white-space: nowrap;
        }

        .sms-table td {
            padding: 10px 10px 10px 0;
            border-bottom: 1px solid var(--border);
            white-space: nowrap;
        }

        .sms-table tr:last-child td {
            border-bottom: 0;
        }

        .sms-st {
            display: inline-block;
            padding: 2px 9px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
        }

        .sms-st-sent {
            background: var(--gm-green-50);
            color: var(--gm-green-700);
        }

        .sms-st-failed {
            background: var(--gm-red-50);
            color: var(--gm-red-700);
            cursor: help;
        }

        .sms-st-test {
            background: var(--gm-n-75);
            color: var(--gm-n-600);
        }

        @media (max-width: 1200px) {
            .sms-top {
                grid-template-columns: minmax(0, 1fr);
            }

            .sms-side {
                display: grid;
                grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
            }
        }

        @media (max-width: 480px) {
            .sms-test {
                flex-direction: column;
            }

            .st-foot {
                flex-wrap: wrap;
            }
        }
    </style>
</head>

<body>

    <div class="app-shell">

        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content">

            <header class="page-header">
                <div>
                    <h1>System Settings</h1>
                    <p class="page-subtitle">Hospital policy numbers used across the app — change them here instead of editing code.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?php echo htmlspecialchars($today); ?></span>
                </div>
            </header>

            <?php
            // Category label for the save-confirmation toast below — the
            // inline banner that used to render here was removed
            // (2026-09-24); the toast is now the only save confirmation.
            $flashCategoryLabel = $flash && !empty($flash['category'])
                ? ($categoryLabels[$flash['category']] ?? ucfirst($flash['category']))
                : null;
            ?>

            <div class="st-layout">
                <nav class="st-nav" aria-label="Setting categories">
                    <?php foreach ($groups as $category => $settings): $icon = $navIcons[$categoryIcons[$category] ?? 'list'] ?? ''; ?>
                        <a class="st-nav-item<?php echo $tab === $category ? ' is-on' : ''; ?>" href="?tab=<?php echo urlencode($category); ?>" data-tab-link<?php echo $tab === $category ? ' aria-current="page"' : ''; ?>>
                            <span class="st-nav-ic"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><?php echo $icon; ?></svg></span>
                            <span class="st-nav-txt"><b><?php echo htmlspecialchars($categoryLabels[$category] ?? ucfirst($category)); ?></b><small><?php if ($category === 'sms'): echo $smsStatus['on'] ? 'On' : 'Off'; else: echo count($settings); ?> setting<?php echo count($settings) === 1 ? '' : 's'; endif; ?></small></span>
                        </a>
                    <?php endforeach; ?>
                </nav>

                <?php if ($tab === 'sms'):
                    $smsRecent = sms_recent($conn, 10);
                    $smsStateLabel = [
                        'on'         => 'Codes are sent by SMS (not by email).',
                        'off'        => 'Codes are sent by email. No credits are used.',
                        'no_token'   => 'The switch is on, but there is no API token - codes are sent by email.',
                        'forced_off' => 'SMS_TEST_MODE in .env is forcing SMS off - codes are sent by email.',
                    ][$smsStatus['reason']];
                ?>
                <div class="sms-pane" id="cat-sms">
                    <div class="sms-top">
                        <section class="card st-pane">
                            <form method="POST" action="system-settings-sms-actions.php" id="smsForm" autocomplete="off">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="save">
                                <div class="st-pane-head">
                                    <h2>SMS (iProg SMS)</h2>
                                    <p><?php echo htmlspecialchars($categoryBlurbs['sms']); ?></p>
                                </div>

                                <?php if ($smsForced): ?>
                                    <div class="sms-alert">SMS_TEST_MODE is set in the .env file, so SMS stays off whatever this switch says. Remove it from .env to send real messages.</div>
                                <?php elseif ($smsSwitch && $smsStatus['reason'] === 'no_token'): ?>
                                    <div class="sms-alert">SMS is switched on, but no API token is saved - codes are going by email. Paste your iProg API token below.</div>
                                <?php endif; ?>
                                <?php if ($smsUnreadable): ?>
                                    <div class="sms-alert">The saved token can't be read - APP_KEY in .env is missing or was changed. Paste the token again (or remove it).</div>
                                <?php elseif ($smsAppKeyMissing): ?>
                                    <div class="sms-alert">APP_KEY is not set in the .env file. Add it before saving a token here (it is used to store the token encrypted).</div>
                                <?php endif; ?>

                                <div class="st-rows">
                                    <div class="st-row">
                                        <div class="st-row-info">
                                            <label for="smsEnabled"><b>Send verification codes by SMS</b></label>
                                            <p>On: codes go by SMS (uses iProg credits). Off: codes go by email (free).</p>
                                            <span class="st-used">Used in: Sign-up · Forgot Password</span>
                                        </div>
                                        <div class="st-row-input">
                                            <input type="hidden" name="sms_enabled" value="0">
                                            <label class="sms-switch">
                                                <input type="checkbox" id="smsEnabled" name="sms_enabled" value="1" <?php echo $smsSwitch ? 'checked' : ''; ?>>
                                                <span class="sms-switch-track" aria-hidden="true"></span>
                                                <span class="sms-switch-txt" data-on="On" data-off="Off"><?php echo $smsSwitch ? 'On' : 'Off'; ?></span>
                                            </label>
                                        </div>
                                    </div>
                                    <div class="st-row">
                                        <div class="st-row-info">
                                            <label for="smsToken"><b>API token</b></label>
                                            <p>From your iProg SMS account (API page). It is saved encrypted and is never shown again.
                                                <?php if ($smsTokenSource === 'env'): ?>No token is saved here, so the one in .env (IPROG_SMS_API_TOKEN) is used.<?php endif; ?></p>
                                        </div>
                                        <div class="st-row-input">
                                            <input type="password" class="sms-input" id="smsToken" name="api_token" maxlength="200" spellcheck="false"
                                                autocomplete="new-password"
                                                placeholder="<?php echo ($smsHasStored && !$smsUnreadable) ? 'Saved; leave blank to keep it' : 'Paste the API token'; ?>">
                                            <?php if ($smsHasStored): ?>
                                                <label class="sms-check"><input type="checkbox" name="remove_token" value="1"> Remove the saved token</label>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>

                                <div class="st-foot">
                                    <span class="sms-state"><?php echo htmlspecialchars($smsStateLabel); ?></span>
                                    <button type="submit" class="btn btn-primary">Save SMS Settings</button>
                                </div>
                            </form>
                        </section>

                        <aside class="sms-side">
                            <section class="card sms-card" id="smsCredits">
                                <div class="sms-card-head">
                                    <h3>Credits</h3>
                                    <span class="sms-pill <?php echo $smsStatus['on'] ? 'is-on' : 'is-off'; ?>"><?php echo $smsStatus['on'] ? 'On' : 'Off'; ?></span>
                                </div>
                                <?php if ($smsTokenSource === ''): ?>
                                    <p class="sms-muted">Save an API token to see your credits.</p>
                                <?php else: ?>
                                    <div class="sms-credits"><b id="smsCreditNum">…</b> <span>credits left</span></div>
                                    <div class="sms-low" id="smsLow" hidden>Low credits (<?php echo SMS_LOW_CREDITS; ?> or fewer) - top up your iProg SMS account, or turn SMS off so codes go by email.</div>
                                    <p class="sms-muted" id="smsCreditNote">Checking…</p>
                                    <button type="button" class="btn btn-secondary btn-sm" id="smsRefresh">Refresh</button>
                                <?php endif; ?>
                            </section>

                            <section class="card sms-card">
                                <div class="sms-card-head">
                                    <h3>Send a test SMS</h3>
                                </div>
                                <form id="smsTestForm" class="sms-test">
                                    <input aria-label="Mobile number for the test SMS" type="tel" class="sms-input" id="smsTestPhone" placeholder="0917 123 4567" maxlength="20" <?php echo $smsStatus['on'] ? '' : 'disabled'; ?>>
                                    <button type="submit" class="btn btn-primary btn-sm" id="smsTestBtn" <?php echo $smsStatus['on'] ? '' : 'disabled'; ?>>Send test</button>
                                </form>
                                <p class="sms-muted" id="smsTestNote"><?php echo $smsStatus['on'] ? 'Uses 1 credit.' : 'Turn SMS on (with an API token) to send a test.'; ?></p>
                            </section>
                        </aside>
                    </div>

                    <section class="card st-pane">
                        <div class="st-pane-head">
                            <h2>Recent SMS</h2>
                            <p>The last 10 messages. "Failed" shows the reason when you point at it. "Test" means SMS was off - nothing was sent and no credit was used.</p>
                        </div>
                        <?php if (!$smsRecent): ?>
                            <p class="sms-muted sms-empty">No messages yet.</p>
                        <?php else: ?>
                            <div class="sms-table-wrap">
                                <table class="sms-table">
                                    <thead>
                                        <tr>
                                            <th>Date</th>
                                            <th>Purpose</th>
                                            <th>Number</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($smsRecent as $m): ?>
                                            <tr>
                                                <td><span class="num"><?php echo htmlspecialchars(date('M j, Y g:i A', strtotime($m['created_at']))); ?></span></td>
                                                <td><?php echo htmlspecialchars(SMS_PURPOSE_LABELS[$m['purpose']] ?? ucfirst($m['purpose'])); ?></td>
                                                <td><?php echo htmlspecialchars(sms_mask_tail((string) $m['phone_tail'])); ?></td>
                                                <td><span class="sms-st sms-st-<?php echo htmlspecialchars($m['status']); ?>" <?php echo ($m['status'] === 'failed' && $m['error']) ? 'title="' . htmlspecialchars($m['error']) . '"' : ''; ?>><?php echo ['sent' => 'Sent', 'failed' => 'Failed', 'test' => 'Test'][$m['status']] ?? htmlspecialchars($m['status']); ?></span></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </section>
                </div>
                <?php else: ?>
                <?php $settings = $groups[$tab] ?? [];
                $category = $tab; ?>
                <section class="card st-pane" id="cat-<?php echo htmlspecialchars($category); ?>">
                    <form method="POST" action="system-settings.php?tab=<?php echo urlencode($category); ?>" id="stForm">
                        <?= csrf_field() ?>
                        <input type="hidden" name="category" value="<?php echo htmlspecialchars($category); ?>">

                        <div class="st-pane-head">
                            <h2><?php echo htmlspecialchars($categoryLabels[$category] ?? ucfirst($category)); ?></h2>
                            <p><?php echo htmlspecialchars($categoryBlurbs[$category] ?? ''); ?></p>
                        </div>

                        <div class="st-rows">
                            <?php foreach ($settings as $s):
                                $key = $s['setting_key'];
                                $who = $s['updated_by'] ? ($updaterNames[(int) $s['updated_by']] ?? '') : '';
                                $changed = $s['updated_at'] ? 'Last changed ' . date('M j, Y', strtotime($s['updated_at'])) . ($who !== '' ? ' by ' . $who : '') : '';
                            ?>
                                <?php if ($s['value_type'] === 'months'):
                                    $tickedMonths = settings_parse_months($s['setting_value']);
                                ?>
                                    <div class="st-row is-wide">
                                        <div class="st-row-info">
                                            <b><?php echo htmlspecialchars($s['label']); ?></b>
                                            <?php if ($s['description']): ?><p><?php echo htmlspecialchars($s['description']); ?></p><?php endif; ?>
                                            <?php if (isset($settingUsedIn[$key])): ?><span class="st-used">Used in: <?php echo htmlspecialchars($settingUsedIn[$key]); ?></span><?php endif; ?>
                                            <?php if ($changed): ?><span class="st-changed"><?php echo htmlspecialchars($changed); ?></span><?php endif; ?>
                                        </div>
                                        <div class="st-row-input">
                                            <input type="hidden" name="settings[<?php echo htmlspecialchars($key); ?>][]" value="">
                                            <div class="settings-months" role="group" aria-label="<?php echo htmlspecialchars($s['label']); ?>">
                                                <?php foreach ($monthNames as $monthNum => $monthName): ?>
                                                    <label class="settings-month">
                                                        <input type="checkbox" name="settings[<?php echo htmlspecialchars($key); ?>][]" value="<?php echo $monthNum; ?>" <?php echo in_array($monthNum, $tickedMonths, true) ? 'checked' : ''; ?>>
                                                        <?php echo substr($monthName, 0, 3); ?>
                                                    </label>
                                                <?php endforeach; ?>
                                            </div>
                                            <span class="st-saved">Saved now: <b><?php echo $tickedMonths ? htmlspecialchars(implode(', ', array_map(fn($m) => $monthNames[$m], $tickedMonths))) : 'none'; ?></b></span>
                                        </div>
                                    </div>
                                    <?php continue; ?>
                                <?php endif; ?>
                                <div class="st-row">
                                    <div class="st-row-info">
                                        <label for="setting-<?php echo htmlspecialchars($key); ?>"><b><?php echo htmlspecialchars($s['label']); ?></b></label>
                                        <?php if ($s['description']): ?><p><?php echo htmlspecialchars($s['description']); ?></p><?php endif; ?>
                                        <?php if (isset($settingUsedIn[$key])): ?><span class="st-used">Used in: <?php echo htmlspecialchars($settingUsedIn[$key]); ?></span><?php endif; ?>
                                        <?php if ($changed): ?><span class="st-changed"><?php echo htmlspecialchars($changed); ?></span><?php endif; ?>
                                    </div>
                                    <div class="st-row-input">
                                        <div class="st-num">
                                            <input type="number" id="setting-<?php echo htmlspecialchars($key); ?>" name="settings[<?php echo htmlspecialchars($key); ?>]"
                                                value="<?php echo htmlspecialchars($s['setting_value']); ?>" data-saved="<?php echo htmlspecialchars($s['setting_value']); ?>"
                                                <?php if ($s['min_value'] !== null): ?>min="<?php echo (int) $s['min_value']; ?>" <?php endif; ?>
                                                <?php if ($s['max_value'] !== null): ?>max="<?php echo (int) $s['max_value']; ?>" <?php endif; ?>
                                                step="<?php echo $s['value_type'] === 'decimal' ? '0.01' : '1'; ?>" required>
                                            <?php if (settings_unit($key) !== ''): ?><span class="st-unit"><?php echo settings_unit($key); ?></span><?php endif; ?>
                                        </div>
                                        <?php if ($s['min_value'] !== null || $s['max_value'] !== null): ?>
                                            <span class="st-range">Allowed: <?php echo $s['min_value'] !== null ? (int) $s['min_value'] : '—'; ?> – <?php echo $s['max_value'] !== null ? (int) $s['max_value'] : '—'; ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>

                        <div class="st-foot">
                            <span class="st-dirty" id="stDirty" hidden>You have unsaved changes.</span>
                            <button type="button" class="btn btn-secondary" id="stUndo" hidden>Undo changes</button>
                            <button type="submit" class="btn btn-primary" id="stSave" disabled>Save <?php echo htmlspecialchars($categoryLabels[$category] ?? ucfirst($category)); ?></button>
                        </div>
                    </form>
                </section>
                <?php endif; ?>
            </div>

        </main>
    </div>

    <script>
        (function() {
            'use strict';

            /* ---- Unsaved changes (2026-10-16): Save is enabled only after a
               change; leaving the tab with unsaved changes asks first. ---- */
            var form = document.getElementById('stForm');
            if (form) {
                var start = new URLSearchParams(new FormData(form)).toString();
                var save = document.getElementById('stSave'),
                    undo = document.getElementById('stUndo'),
                    dirtyNote = document.getElementById('stDirty');
                var dirty = false;
                var check = function() {
                    dirty = new URLSearchParams(new FormData(form)).toString() !== start;
                    save.disabled = !dirty;
                    undo.hidden = !dirty;
                    dirtyNote.hidden = !dirty;
                    form.querySelectorAll('input[type=number]').forEach(function(i) {
                        i.closest('.st-row').classList.toggle('is-changed', i.value !== i.dataset.saved);
                    });
                };
                form.addEventListener('input', check);
                form.addEventListener('change', check);
                undo.addEventListener('click', function() {
                    form.reset();
                    check();
                });
                form.addEventListener('submit', function() {
                    dirty = false;
                });
                document.querySelectorAll('[data-tab-link]').forEach(function(a) {
                    a.addEventListener('click', function(e) {
                        if (dirty && !window.confirm('You have unsaved changes on this tab. Leave without saving?')) e.preventDefault();
                    });
                });
                window.addEventListener('beforeunload', function(e) {
                    if (dirty) {
                        e.preventDefault();
                        e.returnValue = '';
                    }
                });
            }

            /* ---- SMS tab (2026-12-06) ---- */
            var smsForm = document.getElementById('smsForm');
            if (smsForm) {
                var csrf = smsForm.querySelector('input[name=csrf_token]').value;
                var smsPost = function(data) {
                    var fd = new FormData();
                    fd.append('csrf_token', csrf);
                    Object.keys(data).forEach(function(k) {
                        fd.append(k, data[k]);
                    });
                    return fetch('system-settings-sms-actions.php', {
                        method: 'POST',
                        body: fd,
                        credentials: 'same-origin'
                    }).then(function(r) {
                        return r.json();
                    });
                };

                // Switch label follows the checkbox.
                var sw = document.getElementById('smsEnabled'),
                    swTxt = smsForm.querySelector('.sms-switch-txt');
                sw.addEventListener('change', function() {
                    swTxt.textContent = sw.checked ? swTxt.dataset.on : swTxt.dataset.off;
                });

                // Credits: asked once when the page opens (5-minute cache on the
                // server) and again only on Refresh.
                var num = document.getElementById('smsCreditNum');
                if (num) {
                    var note = document.getElementById('smsCreditNote'),
                        low = document.getElementById('smsLow'),
                        refresh = document.getElementById('smsRefresh');
                    var loadCredits = function(force) {
                        refresh.disabled = true;
                        note.textContent = 'Checking…';
                        smsPost({
                            action: 'credits',
                            force: force ? '1' : '0'
                        }).then(function(res) {
                            if (res.success) {
                                num.textContent = res.credits;
                                low.hidden = !res.low;
                                note.textContent = 'Checked ' + res.checked_at + (res.cached ? ' (saved copy)' : '');
                            } else {
                                num.textContent = '—';
                                low.hidden = true;
                                note.textContent = res.error || 'Could not read the credits.';
                            }
                        }).catch(function() {
                            num.textContent = '—';
                            note.textContent = 'Could not read the credits.';
                        }).finally(function() {
                            refresh.disabled = false;
                        });
                    };
                    refresh.addEventListener('click', function() {
                        loadCredits(true);
                    });
                    loadCredits(false);
                }

                // Test SMS.
                var testForm = document.getElementById('smsTestForm'),
                    testBtn = document.getElementById('smsTestBtn'),
                    testNote = document.getElementById('smsTestNote');
                testForm.addEventListener('submit', function(e) {
                    e.preventDefault();
                    var phone = document.getElementById('smsTestPhone').value.trim();
                    if (testBtn.disabled || phone === '') return;
                    if (!window.confirm('This uses 1 SMS credit. Send?')) return;
                    testBtn.disabled = true;
                    testNote.className = 'sms-muted';
                    testNote.textContent = 'Sending…';
                    smsPost({
                        action: 'test',
                        phone: phone
                    }).then(function(res) {
                        testNote.className = 'sms-muted ' + (res.success ? 'sms-test-ok' : 'sms-test-err');
                        testNote.textContent = res.success ? res.message : (res.error || 'The test message was not sent.');
                    }).catch(function() {
                        testNote.className = 'sms-muted sms-test-err';
                        testNote.textContent = 'The test message was not sent.';
                    }).finally(function() {
                        testBtn.disabled = false;
                    });
                });
            }

            /* ---- Save-confirmation toast, same visual pattern as
               admin/user-management.php's .um-toast (2026-09-24). Driven
               by $_SESSION['settings_flash'] — this toast is the only
               save confirmation now (the inline banner was removed). ---- */
            <?php if ($flash): ?>
                    (function() {
                        var host = document.createElement('div');
                        host.className = 'settings-toast-host';
                        document.body.appendChild(host);

                        var toast = document.createElement('div');
                        toast.className = 'settings-toast' +
                            (<?php echo json_encode($flash['type']); ?> === 'error' ? ' settings-toast-error' : '') +
                            (<?php echo json_encode($flash['type']); ?> === 'warning' ? ' settings-toast-warning' : '');
                        toast.textContent = <?php echo json_encode(
                                                ($flashCategoryLabel ? $flashCategoryLabel . ': ' : '') . $flash['message']
                                            ); ?>;
                        host.appendChild(toast);

                        requestAnimationFrame(function() {
                            toast.classList.add('settings-toast-show');
                        });
                        setTimeout(function() {
                            toast.classList.remove('settings-toast-show');
                            setTimeout(function() {
                                toast.remove();
                            }, 250);
                        }, 3200);
                    })();
            <?php endif; ?>
        })();
    </script>

</body>

</html>
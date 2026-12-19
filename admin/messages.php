<?php
// admin/messages.php
// Messages - Admin Portal (2026-12-14). Questions sent from the landing
// page's "Send a message" form (index.php#contact -> contact-message.php).
//
// The list is the shared records engine (includes/admin_list.php) with the
// module in admin/includes/records/messages.php: search, filters, reports
// and the details panel. Opening a new message marks it read. The panel's
// buttons open the pop-ups below (assets/js/admin-messages.js), which post
// to admin/messages-actions.php:
//   Reply by email   emails the sender; status -> replied (audit logged)
//   Internal note    staff-only note on the message
//   Mark closed      nothing more to do

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/admin_list_ui.php';
require_once '../includes/contact_messages.php';

$module = al_load_module('messages');
if (!$module) {
    http_response_code(500);
    exit('Messages module is not installed.');
}

$state = al_state($conn, $module, $_GET);
$today = date('F j, Y');
$current_page = 'messages';
$v = fn(string $rel) => @filemtime(__DIR__ . '/../' . $rel);
$closeIcon = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Messages - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-list.css?v=<?= $v('assets/css/admin-list.css') ?>">
    <!-- The pop-ups and toasts look like User Management's. -->
    <link rel="stylesheet" href="../assets/css/user-management.css?v=<?= $v('assets/css/user-management.css') ?>">
</head>

<body>

    <div class="app-shell">

        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content">

            <header class="page-header">
                <div>
                    <h1>Messages</h1>
                    <p class="page-subtitle">Questions sent from the home page's &ldquo;Send a message&rdquo; form. Open one to read it, reply by email, add a note or close it.</p>
                </div>
                <div class="header-actions">
                    <span class="header-date"><?= htmlspecialchars($today) ?></span>
                </div>
            </header>

            <?= al_render_module($conn, $module, $state) ?>

            <footer class="page-footer">
                <p>&copy; <?= date('Y') ?> GabayMed Hospital Management System</p>
            </footer>

        </main>
    </div>

    <input type="hidden" id="msgCsrfToken" value="<?= htmlspecialchars(csrf_token()) ?>">

    <!-- ===================== Reply by email ===================== -->
    <div class="modal-backdrop" id="msgReplyModal" aria-hidden="true">
        <div class="modal-box um-modal-box" role="dialog" aria-modal="true" aria-labelledby="msgReplyTitle">
            <div class="um-modal-header">
                <h3 id="msgReplyTitle">Reply by email</h3>
                <button type="button" class="um-modal-close" data-close-modal="msgReplyModal" aria-label="Close"><?= $closeIcon ?></button>
            </div>
            <div class="um-confirm-body">
                <p>To <strong class="msg-who"></strong> &lt;<span class="msg-email"></span>&gt;. Their message is quoted under your reply.</p>
                <label class="um-field"><span>Subject</span>
                    <input type="text" id="msgReplySubject" maxlength="<?= CM_SUBJECT_MAX ?>" required>
                </label>
                <label class="um-field"><span>Reply</span>
                    <textarea id="msgReplyBody" rows="8" maxlength="<?= CM_REPLY_MAX ?>" required></textarea>
                </label>
                <p class="um-help">Sent from the hospital's email address. The message is then marked Replied.</p>
                <div class="um-form-error" id="msgReplyError" role="alert" hidden></div>
            </div>
            <div class="um-modal-actions um-modal-actions-pad">
                <button type="button" class="btn btn-secondary" data-close-modal="msgReplyModal">Cancel</button>
                <button type="button" class="btn btn-primary" id="msgReplySend">Send reply</button>
            </div>
        </div>
    </div>

    <!-- ===================== Internal note ===================== -->
    <div class="modal-backdrop" id="msgNoteModal" aria-hidden="true">
        <div class="modal-box um-modal-box um-modal-box-sm" role="dialog" aria-modal="true" aria-labelledby="msgNoteTitle">
            <div class="um-modal-header">
                <h3 id="msgNoteTitle">Internal note</h3>
                <button type="button" class="um-modal-close" data-close-modal="msgNoteModal" aria-label="Close"><?= $closeIcon ?></button>
            </div>
            <div class="um-confirm-body">
                <p>Only admins see this note on <strong class="msg-ref"></strong>. Leave it empty to remove it.</p>
                <label class="um-field"><span>Note</span>
                    <textarea id="msgNoteText" rows="4" maxlength="<?= CM_NOTE_MAX ?>"></textarea>
                </label>
                <div class="um-form-error" id="msgNoteError" role="alert" hidden></div>
            </div>
            <div class="um-modal-actions um-modal-actions-pad">
                <button type="button" class="btn btn-secondary" data-close-modal="msgNoteModal">Cancel</button>
                <button type="button" class="btn btn-primary" id="msgNoteSave">Save note</button>
            </div>
        </div>
    </div>

    <!-- ===================== Mark closed ===================== -->
    <div class="modal-backdrop" id="msgCloseModal" aria-hidden="true">
        <div class="modal-box um-modal-box um-modal-box-sm" role="dialog" aria-modal="true" aria-labelledby="msgCloseTitle">
            <div class="um-modal-header">
                <h3 id="msgCloseTitle">Mark closed</h3>
                <button type="button" class="um-modal-close" data-close-modal="msgCloseModal" aria-label="Close"><?= $closeIcon ?></button>
            </div>
            <div class="um-confirm-body">
                <p>Close <strong class="msg-ref"></strong> from <strong class="msg-who"></strong>? A closed message can't be replied to here. The sender is not told.</p>
                <div class="um-form-error" id="msgCloseError" role="alert" hidden></div>
            </div>
            <div class="um-modal-actions um-modal-actions-pad">
                <button type="button" class="btn btn-secondary" data-close-modal="msgCloseModal">Cancel</button>
                <button type="button" class="btn btn-primary" id="msgCloseConfirm">Mark closed</button>
            </div>
        </div>
    </div>

    <script src="../assets/js/admin-list.js?v=<?= $v('assets/js/admin-list.js') ?>" defer></script>
    <script src="../assets/js/admin-filter-toast.js" defer></script>
    <script src="../assets/js/admin-messages.js?v=<?= $v('assets/js/admin-messages.js') ?>" defer></script>
</body>

</html>

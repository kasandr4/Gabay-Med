<?php
// doctor/includes/surgery-cancel-modal.php
// "Cancel surgery" dialog, shared by surgery-schedule.php (surgeon) and
// confinement-record.php (attending doctor). Same confirm-modal-* markup
// and classes as confinement-record.php's discharge confirmation, plus a
// required reason. Driven by assets/js/surgery.js.
?>
<div class="confirm-modal-backdrop" id="surgeryCancelModal">
    <div class="confirm-modal-box" role="dialog" aria-modal="true" aria-labelledby="surgeryCancelTitle">
        <div class="confirm-modal-icon">
            <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0Z"></path>
                <line x1="12" y1="9" x2="12" y2="13"></line>
                <line x1="12" y1="17" x2="12.01" y2="17"></line>
            </svg>
        </div>
        <h3 id="surgeryCancelTitle">Cancel this surgery?</h3>
        <p id="surgeryCancelLabel"></p>
        <textarea aria-label="Reason for cancelling" class="form-textarea" id="surgeryCancelReason" rows="3" maxlength="255" placeholder="Reason for cancelling (required) - e.g. patient condition improved, moved to another date" style="width:100%; margin-top:8px;"></textarea>
        <p id="surgeryCancelError" style="color:var(--red); font-size:13px; margin:6px 0 0;" hidden></p>
        <div class="confirm-modal-actions">
            <button type="button" class="btn btn-secondary" id="surgeryCancelBack">Keep Surgery</button>
            <button type="button" class="btn btn-primary" id="surgeryCancelConfirm">Cancel Surgery</button>
        </div>
    </div>
</div>
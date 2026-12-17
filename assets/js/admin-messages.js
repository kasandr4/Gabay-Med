// assets/js/admin-messages.js
// admin/messages.php (2026-12-14): the details panel's buttons
// (admin-list.js sends an "al:action" event) open the Reply / Internal note
// / Mark closed pop-ups, which post to admin/messages-actions.php with the
// CSRF token. After a change the page reloads so the list and counts are
// right; the toast survives the reload via sessionStorage.

(function () {
    'use strict';

    var csrfEl = document.getElementById('msgCsrfToken');
    var csrfToken = csrfEl ? csrfEl.value : '';
    var current = null; // { id, data }

    /* ---------- toasts ---------- */
    function showToast(message, isDanger) {
        var host = document.getElementById('msgToastHost');
        if (!host) {
            host = document.createElement('div');
            host.className = 'um-toast-host';
            host.id = 'msgToastHost';
            document.body.appendChild(host);
        }
        var toast = document.createElement('div');
        toast.className = 'um-toast' + (isDanger ? ' um-toast-danger' : '');
        toast.setAttribute('role', 'status');
        toast.textContent = message;
        host.appendChild(toast);
        requestAnimationFrame(function () { toast.classList.add('um-toast-show'); });
        setTimeout(function () {
            toast.classList.remove('um-toast-show');
            setTimeout(function () { toast.remove(); }, 250);
        }, 3600);
    }
    (function pendingToast() {
        var raw = null;
        try { raw = sessionStorage.getItem('msgPendingToast'); sessionStorage.removeItem('msgPendingToast'); } catch (e) { }
        if (!raw) return;
        try { var d = JSON.parse(raw); showToast(d.message, d.isDanger); } catch (e) { }
    })();
    function toastAndReload(message) {
        try { sessionStorage.setItem('msgPendingToast', JSON.stringify({ message: message })); } catch (e) { }
        window.location.reload();
    }

    /* ---------- modals ---------- */
    var lastFocus = null;
    function openModal(modal, focusEl) {
        if (!modal) return;
        lastFocus = document.activeElement;
        modal.classList.add('active');
        modal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('modal-open');
        setTimeout(function () { (focusEl || modal.querySelector('button.btn-primary')).focus(); }, 30);
    }
    function closeModal(modal) {
        if (!modal) return;
        modal.classList.remove('active');
        modal.setAttribute('aria-hidden', 'true');
        if (!document.querySelector('.modal-backdrop.active')) document.body.classList.remove('modal-open');
        if (lastFocus && lastFocus.focus) lastFocus.focus();
    }
    document.querySelectorAll('[data-close-modal]').forEach(function (btn) {
        btn.addEventListener('click', function () { closeModal(document.getElementById(btn.getAttribute('data-close-modal'))); });
    });
    document.querySelectorAll('.modal-backdrop[id^="msg"]').forEach(function (bd) {
        bd.addEventListener('click', function (e) { if (e.target === bd) closeModal(bd); });
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        var open = document.querySelector('.modal-backdrop.active[id^="msg"]');
        if (open) { e.stopPropagation(); closeModal(open); }
    });

    function setError(id, text) {
        var box = document.getElementById(id);
        if (!box) return;
        box.textContent = text || '';
        box.hidden = !text;
    }
    function fill(modal, data) {
        modal.querySelectorAll('.msg-who').forEach(function (n) { n.textContent = data.sender || data.title || ''; });
        modal.querySelectorAll('.msg-email').forEach(function (n) { n.textContent = data.email || ''; });
        modal.querySelectorAll('.msg-ref').forEach(function (n) { n.textContent = data.ref || ''; });
    }

    /* ---------- backend ---------- */
    function post(params) {
        var body = new URLSearchParams(params);
        body.set('csrf_token', csrfToken);
        return fetch('messages-actions.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
            body: body.toString()
        }).then(function (res) {
            return res.json().catch(function () { return { success: false, error: 'The server returned an unexpected response.' }; });
        }).catch(function () {
            return { success: false, error: 'Network error. Please check your connection and try again.' };
        });
    }
    function run(btn, errorId, params) {
        btn.disabled = true;
        setError(errorId, '');
        post(params).then(function (d) {
            btn.disabled = false;
            if (!d || !d.success) { setError(errorId, (d && d.error) || 'Something went wrong. Please try again.'); return; }
            toastAndReload(d.message || 'Done.');
        });
    }

    var replyModal = document.getElementById('msgReplyModal');
    var noteModal = document.getElementById('msgNoteModal');
    var closeModalEl = document.getElementById('msgCloseModal');
    var subjectEl = document.getElementById('msgReplySubject');
    var bodyEl = document.getElementById('msgReplyBody');
    var noteEl = document.getElementById('msgNoteText');

    document.addEventListener('al:action', function (e) {
        var det = e.detail || {};
        if (!det.id) return;
        current = { id: String(det.id), data: det.data || {} };
        var d = current.data;
        if (det.action === 'reply' && replyModal) {
            fill(replyModal, d);
            setError('msgReplyError', '');
            subjectEl.value = 'Re: your message ' + (d.ref || '') + (d.topic ? ' (' + d.topic + ')' : '');
            bodyEl.value = '';
            openModal(replyModal, bodyEl);
        } else if (det.action === 'note' && noteModal) {
            fill(noteModal, d);
            setError('msgNoteError', '');
            noteEl.value = d.note || '';
            openModal(noteModal, noteEl);
        } else if (det.action === 'close' && closeModalEl) {
            fill(closeModalEl, d);
            setError('msgCloseError', '');
            openModal(closeModalEl);
        }
    });

    var sendBtn = document.getElementById('msgReplySend');
    if (sendBtn) sendBtn.addEventListener('click', function () {
        if (!current) return;
        if (!subjectEl.value.trim()) { setError('msgReplyError', 'Enter a subject.'); subjectEl.focus(); return; }
        if (!bodyEl.value.trim()) { setError('msgReplyError', 'Write your reply.'); bodyEl.focus(); return; }
        sendBtn.textContent = 'Sending…';
        run(sendBtn, 'msgReplyError', { action: 'reply', message_id: current.id, subject: subjectEl.value, body: bodyEl.value });
        // put the label back if the send failed (on success the page reloads)
        var restore = setInterval(function () { if (!sendBtn.disabled) { sendBtn.textContent = 'Send reply'; clearInterval(restore); } }, 200);
    });
    var noteBtn = document.getElementById('msgNoteSave');
    if (noteBtn) noteBtn.addEventListener('click', function () {
        if (!current) return;
        run(noteBtn, 'msgNoteError', { action: 'note', message_id: current.id, note: noteEl.value });
    });
    var closeBtn = document.getElementById('msgCloseConfirm');
    if (closeBtn) closeBtn.addEventListener('click', function () {
        if (!current) return;
        run(closeBtn, 'msgCloseError', { action: 'close', message_id: current.id });
    });
})();

// assets/js/my-account.js - My Profile / My Info (includes/my_account.php, 2026-10-15)
// Edit button for contact details, and the live password-rule checklist.
// The +63 box and the "passwords don't match" line come from input-guard.js.
(function () {
    'use strict';
    var edit = document.getElementById('maEdit');
    if (edit) {
        edit.addEventListener('click', function () {
            document.getElementById('maContactView').hidden = true;
            document.getElementById('maContactForm').hidden = false;
            edit.hidden = true;
            var first = document.querySelector('#maContactForm input[type=tel]');
            if (first) first.focus();
        });
    }
    // The browser must not fill in the saved password (2026-10-15): the
    // current-password box starts read-only (browsers skip read-only boxes)
    // and becomes typeable on focus; anything filled in anyway is cleared.
    document.querySelectorAll('[data-ma-noautofill]').forEach(function (el) {
        var unlock = function () { el.removeAttribute('readonly'); };
        el.addEventListener('focus', unlock);
        el.addEventListener('pointerdown', unlock);
        // Only when the browser did fill something in: an empty box keeps a
        // "not correct" message from the server (2026-12-12).
        var clear = function () { if (document.activeElement !== el && el.value !== '') { el.value = ''; el.classList.remove('is-invalid'); var w = el.parentNode.querySelector('.field-error'); if (w) w.remove(); } };
        clear();
        setTimeout(clear, 300);
        setTimeout(clear, 1200);
    });

    var pw = document.getElementById('maNewPw'), rules = document.getElementById('maRules');
    if (pw && rules) {
        var tests = { len: function (v) { return v.length >= 8; }, upper: function (v) { return /[A-Z]/.test(v); }, num: function (v) { return /[0-9]/.test(v); }, sym: function (v) { return /[^a-zA-Z0-9]/.test(v); } };
        var check = function () {
            rules.querySelectorAll('li').forEach(function (li) { li.classList.toggle('ok', tests[li.dataset.rule](pw.value)); });
        };
        pw.addEventListener('input', check);
        check();
    }
})();
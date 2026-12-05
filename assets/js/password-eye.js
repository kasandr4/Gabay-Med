/* assets/js/password-eye.js
   GabayMed - the "show password" eye button (2026-10-16), the same one the
   Sign In and Create Account pages use (assets/css/auth.css .toggle-password),
   added to every password box on the page that doesn't have one yet:
   Admin > User Management > Add User, and the Change password card on
   every portal's My Profile / My Info page.
   The browser's own reveal icon (Edge) is hidden so there is only one eye. */
(function () {
    'use strict';
    if (window.gmPasswordEye) return;
    window.gmPasswordEye = true;

    var EYE = '<svg class="gm-eye-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">' +
        '<path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7-11-7-11-7z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>' +
        '<circle cx="12" cy="12" r="3" stroke="currentColor" stroke-width="2"/></svg>';

    var css = document.createElement('style');
    css.textContent =
        '.gm-pw-wrap{position:relative;display:block}' +
        '.gm-pw-wrap>input{width:100%;box-sizing:border-box;padding-right:44px !important}' +
        '.gm-pw-eye{position:absolute;right:6px;top:50%;transform:translateY(-50%);display:flex;align-items:center;' +
        'padding:6px;border:0;border-radius:6px;background:none;cursor:pointer;color:var(--text-muted,#8a9a9a)}' +
        '.gm-pw-eye:hover,.gm-pw-eye.is-visible{color:var(--primary,var(--teal,#14b8a6))}' +
        '.gm-pw-eye:focus-visible{outline:2px solid var(--primary,var(--teal,#14b8a6));outline-offset:1px}' +
        '.gm-eye-icon{width:20px;height:20px}' +
        'input[type="password"]::-ms-reveal,input[type="password"]::-ms-clear{display:none}';
    document.head.appendChild(css);

    function hide(input, btn) {
        input.type = 'password';
        btn.classList.remove('is-visible');
        btn.setAttribute('aria-label', 'Show password');
        btn.title = 'Show password';
    }

    function add(input) {
        if (input.dataset.gmEye || input.closest('.password-field-wrapper')) return;
        input.dataset.gmEye = '1';
        var wrap = document.createElement('span');
        wrap.className = 'gm-pw-wrap';
        input.parentNode.insertBefore(wrap, input);
        wrap.appendChild(input);

        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'gm-pw-eye';
        btn.innerHTML = EYE;
        wrap.appendChild(btn);
        hide(input, btn);

        btn.addEventListener('click', function () {
            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            btn.classList.toggle('is-visible', show);
            btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            btn.title = show ? 'Hide password' : 'Show password';
        });
        // Hide it again when the form is reset or sent, so a password is
        // never left showing when the form is opened next time.
        if (input.form) {
            input.form.addEventListener('reset', function () { hide(input, btn); });
            input.form.addEventListener('submit', function () { hide(input, btn); });
        }
    }

    function run() {
        document.querySelectorAll('input[type="password"]').forEach(add);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', run);
    else run();
})();
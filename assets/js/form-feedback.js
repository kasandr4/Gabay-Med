/* assets/js/form-feedback.js
   GabayMed — how a wrong field LOOKS and MOVES (2026-12-12, approved draft
   docs/shake-dissolve-draft.html). Works together with form-validate.js
   (load this file just before it): form-validate.js decides what is wrong,
   this file shows it. It also loads assets/css/form-feedback.css by itself,
   so a page only needs the <script> tag.

   For EVERY form form-validate.js handles (no attribute needed):
     - a wrong field: red border, light red background, red label, the
       message slides open under it ("⚠ ...");
     - it shakes (0.42 s) when you leave it with a wrong value, when you try
       to send the form (every bad field + the submit button), and once when
       the page comes back from the server with errors. Never while typing;
     - a checkbox / radio row gets a red border around the row.

   Opt-in with data attributes:
     <form data-ff>            the red bar at the top of the form when it
                               can't be sent: "Please fix N fields marked in
                               red." (role="alert"); it counts down as fields
                               are fixed and goes away at 0.
     data-ff-rule="NAME"       an extra rule, the SAME one the PHP checks,
                               with the PHP's own message:
         name      letters, spaces, . - ' only, up to 50 (name_error())
                   - data-ff-label="First name" for the message
         email     required, up to 255 bytes, a valid address
                   (filter_var FILTER_VALIDATE_EMAIL)
         mobile    PH mobile: +63 / 63 / 0 / nothing, then 9 + 9 digits;
                   spaces, dashes, dots, brackets ignored (phone_error())
         philhealth  12 digits; only digits, spaces and dashes (ph_valid())
         password  8-72 characters with an uppercase letter, a number and a
                   special character (register.php / change-password.php)
         same:#id  must equal the field #id (re-enter password)
         adult     18 or older, not over 120 (validate_adult_birthdate());
                   data-ff-who="walkin|admin" for those pages' wording
         check     the box must be ticked
         req       must not be empty
       An optional field (no "required") that is left empty passes every
       rule except philhealth / adult / email, which the server requires.
     data-ff-msg="..."         the message for this field instead of the
                               rule's / browser's one.

   prefers-reduced-motion: reduce -> no shake, no sliding, no bar animation;
   the red borders and messages still show.

   The server is still the judge: these rules only show the same answer
   sooner. Every PHP check stays. */
(function () {
    'use strict';

    // ---- the stylesheet ------------------------------------------------------
    (function loadCss() {
        if (document.getElementById('ff-css')) return;
        var me = document.currentScript;
        var src = me && me.src ? me.src : '';
        var href = src ? src.replace(/js\/form-feedback\.js(\?.*)?$/, 'css/form-feedback.css$1') : '';
        if (!href || href === src) return;
        var link = document.createElement('link');
        link.id = 'ff-css';
        link.rel = 'stylesheet';
        link.href = href;
        document.head.appendChild(link);
    })();

    function reduced() {
        return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    }

    // ---- rules (each returns the message, or null when fine) ----------------
    var NAME_RE = /^\p{L}[\p{L}\p{M} .'\-]*$/u;
    var EMAIL_RE = /^[a-zA-Z0-9.!#$%&'*+\/=?^_`{|}~-]+@[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)*$/;
    var PH_FORMAT_ERROR = 'Enter the 12-digit PhilHealth number exactly as printed on your card or MDR.';
    var PASSWORD_RULE = 'Use 8 to 72 characters with an uppercase letter, a number and a special character (e.g. @, #, !).';

    function bytes(s) {
        return window.TextEncoder ? new TextEncoder().encode(s).length : unescape(encodeURIComponent(s)).length;
    }
    function ymd(d) {
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }
    function yearsAgo(n) {
        var t = new Date();
        return ymd(new Date(t.getFullYear() - n, t.getMonth(), t.getDate()));
    }

    /** Like PHP filter_var(FILTER_VALIDATE_EMAIL): checked against it on 30 tricky addresses. */
    function emailOk(v) {
        if (!EMAIL_RE.test(v)) return false;
        var at = v.lastIndexOf('@');
        var local = v.slice(0, at), domain = v.slice(at + 1);
        if (/^\.|\.$|\.\./.test(local)) return false;
        if (domain.indexOf('.') === -1) return false;
        if (/^\d+$/.test(domain.split('.').pop())) return false;
        return true;
    }

    var RULES = {
        req: function (el) {
            return String(el.value).trim() === '' ? 'This field is required.' : null;
        },
        check: function (el) {
            return el.checked ? null : 'Please tick this box to continue.';
        },
        // includes/input_rules.php name_error()
        name: function (el) {
            var v = String(el.value).trim();
            var label = el.dataset.ffLabel || 'Name';
            var max = parseInt(el.dataset.ffMax || '50', 10);
            if (v === '') return el.required ? label + ' is required.' : null;
            if (Array.from(v).length > max) return label + ' can be at most ' + max + ' characters.';
            if (!NAME_RE.test(v)) return label + " can only have letters, spaces, periods (.), hyphens (-) and apostrophes (').";
            return null;
        },
        // register.php: required, strlen > 255, filter_var
        email: function (el) {
            var v = String(el.value).trim();
            if (v === '') return el.required ? 'Email is required.' : null;
            if (bytes(v) > 255) return 'That email address is too long.';
            if (!emailOk(v)) return "That email address doesn't look valid.";
            return null;
        },
        // includes/input_rules.php phone_error() / phone_normalize()
        mobile: function (el) {
            var v = String(el.value);
            if (v.trim() === '') return el.required ? 'Mobile number is required.' : null;
            var d = v.replace(/[\s\-().]/g, '');
            return /^(?:\+?63|0)?(9\d{9})$/.test(d) ? null
                : 'Enter a valid PH mobile number: +63 then 10 digits starting with 9 (e.g. +63 917 123 4567).';
        },
        // includes/philhealth.php ph_valid() + register.php's [\d\s-] check
        philhealth: function (el) {
            var v = String(el.value);
            if (v === '' && !el.required) return null;
            return /^\d{12}$/.test(v.replace(/\D/g, '')) && /^[\d\s-]+$/.test(v) ? null : PH_FORMAT_ERROR;
        },
        // register.php's password rules
        password: function (el) {
            var v = String(el.value);
            if (v === '') return el.required ? 'Password is required.' : null;
            // strlen() in PHP counts bytes, for both limits.
            var ok = bytes(v) >= 8 && bytes(v) <= 72 && /[A-Z]/.test(v) && /[0-9]/.test(v) && /[^a-zA-Z0-9]/.test(v);
            return ok ? null : PASSWORD_RULE;
        },
        same: function (el, arg) {
            var other = arg ? document.querySelector(arg) : null;
            var v = String(el.value);
            if (v === '') return el.required ? 'Please re-enter your password.' : null;
            return other && v !== other.value ? 'Passwords do not match.' : null;
        },
        // includes/family.php validate_adult_birthdate()
        adult: function (el) {
            var v = String(el.value);
            var who = el.dataset.ffWho || 'self';
            // Optional box (Admin > Users: the birthdate may be left blank).
            if (v === '') return el.required ? 'Date of birth is required.' : null;
            var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(v);
            var d = m ? new Date(+m[1], +m[2] - 1, +m[3]) : null;
            if (!d || ymd(d) !== v) return 'Enter a valid date of birth.';
            if (v >= ymd(new Date())) return "The date of birth can't be today or a future date.";
            if (v > yearsAgo(18)) {
                if (who === 'walkin') return 'This patient is under 18 - tick "Patient is a minor" and link a parent or guardian.';
                if (who === 'admin') return 'Accounts are for people 18 or older. A child is added by a parent (My Family) or at walk-in.';
                return 'You must be 18 or older to have your own account. A parent or guardian can add you under their account (My Family).';
            }
            if (v <= yearsAgo(120)) return 'Please check the date of birth.';
            return null;
        }
    };

    /** The first failing data-ff-rule of the field (message), or null. */
    function ruleError(el) {
        var specs = String(el.dataset.ffRule || '').split(/\s+/).filter(Boolean);
        for (var i = 0; i < specs.length; i++) {
            var parts = specs[i].split(':');
            var fn = RULES[parts[0]];
            if (!fn) continue;
            var msg = fn(el, parts.slice(1).join(':'));
            if (msg) return el.dataset.ffMsg || msg;
        }
        return null;
    }

    // ---- shake ---------------------------------------------------------------
    function shake(target) {
        if (!target || reduced()) return;
        target.classList.remove('ff-shake');
        // transform doesn't move an inline element
        if (getComputedStyle(target).display === 'inline') target.classList.add('ff-shake-inline');
        void target.offsetWidth; // restart the animation
        target.classList.add('ff-shake');
        target.addEventListener('animationend', function done(e) {
            if (e.target !== target) return;
            target.classList.remove('ff-shake', 'ff-shake-inline');
            target.removeEventListener('animationend', done);
        });
    }

    function submitButtonOf(form, submitter) {
        if (submitter) return submitter;
        return form.querySelector('button[type="submit"], input[type="submit"], button:not([type])');
    }

    // ---- the "Please fix N fields" bar (forms with data-ff) ------------------
    function badCount(form) {
        var seen = {}, n = 0;
        form.querySelectorAll('.is-invalid, .ig-mismatch').forEach(function (el) {
            if (el.disabled || el.offsetParent === null) return;
            if (el.type === 'radio') {
                if (seen[el.name]) return;
                seen[el.name] = true;
            }
            n++;
        });
        return n;
    }
    function summaryText(n) {
        return 'Please fix ' + n + ' field' + (n === 1 ? '' : 's') + ' marked in red.';
    }
    function summaryOf(form, create) {
        var bar = null;
        for (var c = form.firstElementChild; c; c = c.nextElementSibling) {
            if (c.classList.contains('ff-summary')) { bar = c; break; }
        }
        if (bar || !create) return bar;
        bar = document.createElement('div');
        bar.className = 'ff-summary';
        bar.setAttribute('role', 'alert');
        bar.hidden = true;
        // At the top, after the hidden inputs (CSRF etc.).
        var at = form.firstElementChild;
        while (at && at.tagName === 'INPUT' && at.type === 'hidden') at = at.nextElementSibling;
        form.insertBefore(bar, at);
        return bar;
    }
    function showSummary(form, n) {
        if (!form.hasAttribute('data-ff')) return;
        var bar = summaryOf(form, true);
        bar.textContent = summaryText(n);
        bar.hidden = false;
        bar.classList.remove('ff-show');
        void bar.offsetWidth;
        bar.classList.add('ff-show');
        // The server's list from the last try is out of date now.
        form.querySelectorAll('.error-banner').forEach(function (b) {
            if (b.parentNode === form) b.hidden = true;
        });
    }

    // ---- "re-enter password" boxes run by input-guard.js ----------------------
    // Its live line stays the message; here the box only gets the red label and
    // shakes like every other field.
    function igLabel(el) {
        return el.id ? document.querySelector('label[for="' + (window.CSS && CSS.escape ? CSS.escape(el.id) : el.id) + '"]') : null;
    }
    function syncIg(el) {
        var label = igLabel(el);
        if (label) label.classList.toggle('ff-label-err', el.classList.contains('ig-mismatch'));
        if (el.form) api.refresh(el.form);
    }
    document.addEventListener('input', function (e) {
        var el = e.target;
        if (el && el.dataset && el.dataset.igMatch) setTimeout(function () { syncIg(el); }, 0);
        // Typing a new password re-checks its re-enter box too.
        if (el && el.form && el.type === 'password' && !el.dataset.igMatch) {
            el.form.querySelectorAll('input[data-ig-match]').forEach(function (c) { setTimeout(function () { syncIg(c); }, 0); });
        }
    }, true);
    document.addEventListener('focusout', function (e) {
        var el = e.target;
        if (!el || !el.dataset || !el.dataset.igMatch) return;
        setTimeout(function () {
            syncIg(el);
            if (el.classList.contains('ig-mismatch')) shake(el.closest('.password-field-wrapper, .password-wrapper, .input-with-toggle') || el);
        }, 0);
    }, true);

    // ---- what form-validate.js calls ------------------------------------------
    var api = {
        rules: RULES,
        ruleError: ruleError,
        shake: shake,
        reduced: reduced,

        /** A try to send the form failed: shake every bad field and the button, show the bar. */
        failed: function (form, bad, submitter) {
            var anchorFor = window.FormValidate ? window.FormValidate.anchorFor : function (x) { return x; };
            bad.forEach(function (el) {
                if (el.dataset.igMatch) {
                    var label = igLabel(el);
                    if (label) label.classList.add('ff-label-err');
                    shake(el.closest('.password-field-wrapper, .password-wrapper, .input-with-toggle') || el);
                } else {
                    shake(anchorFor(el));
                }
            });
            var btn = submitButtonOf(form, submitter);
            if (btn) shake(btn);
            showSummary(form, bad.length);
        },

        /** Fields the server sent back as wrong: shake them once. */
        serverShown: function (targets) {
            requestAnimationFrame(function () { targets.forEach(shake); });
        },

        /** A field was fixed: count down the bar, hide it at 0. */
        refresh: function (form) {
            if (!form) return;
            var bar = summaryOf(form, false);
            if (!bar || bar.hidden) return;
            var n = badCount(form);
            if (n === 0) bar.hidden = true;
            else bar.textContent = summaryText(n);
        }
    };
    window.FormFeedback = api;
})();

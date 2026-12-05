/* assets/js/form-validate.js
   GabayMed — red outline on empty / invalid fields in EVERY fill-up form
   (2026-09-30). Loaded on every portal page by the sidebars, and on the
   public pages (Create Account, Sign In, Forgot / Reset Password).

   A field turns red, with a short message under it:
     - when you leave it while it's required but empty, or invalid
       (an email without "@", a number below its minimum, a wrong format);
     - when you press the form's submit button - EVERY problem field at
       once, and the page scrolls to the first one;
     - when the page comes back from the server with errors for specific
       fields: window.formFieldErrors = { field_name: "message" } (Create
       Account sets this; window.regFieldErrors is accepted too).
   It turns back to normal as soon as the field is fixed.

   What counts as "invalid" is the form's own HTML rules (required, type,
   min/max, pattern, minlength), read through el.validity - never
   el.checkValidity(), which fires the "invalid" event this script listens
   to and would loop forever. Extra rules: a required field of only spaces
   is empty, and "Confirm Password" must match the form's New Password /
   Password field.

   Left alone on purpose:
     - search / filter forms (method="get") - a search box is never "wrong";
       forms with no method (submitted by JavaScript) ARE checked;
     - forms marked data-no-validate;
     - fields you can't see (closed tabs, hidden steps, closed pop-ups);
     - inside tables (dispensing / stock grids) a field gets the red border
       only - no message line, so the table layout doesn't jump.
   Address parts on Create Account (Region / Province / City / Barangay)
   are hidden inputs; the visible dropdown (or the text box, when the
   address list can't load) is the one that gets marked. */
(function () {
    'use strict';

    var MESSAGES = {
        valueMissing: 'This field is required.',
        typeMismatch: 'Please check this - it doesn\'t look right.',
        patternMismatch: 'Please check the format.',
        tooShort: 'This is too short.',
        tooLong: 'This is too long.',
        rangeUnderflow: 'This number is too low.',
        rangeOverflow: 'This value is too high.',
        stepMismatch: 'Please enter a whole number.',
        badInput: 'Please enter a valid value.'
    };

    function injectStyles() {
        if (document.getElementById('form-validate-styles')) return;
        var red = 'var(--error, var(--red, #D64545))';
        var css =
            'input.is-invalid,select.is-invalid,textarea.is-invalid{border-color:' + red + ' !important;box-shadow:0 0 0 3px rgba(214,69,69,.12) !important}' +
            'input.is-invalid:focus,select.is-invalid:focus,textarea.is-invalid:focus{box-shadow:0 0 0 3px rgba(214,69,69,.2) !important}' +
            'input[type=checkbox].is-invalid,input[type=radio].is-invalid{outline:2px solid ' + red + ';outline-offset:2px}' +
            '.field-error{margin-top:5px;font-size:12px;font-weight:600;color:' + red + ';line-height:1.35}' +
            '.field-error::before{content:"\\26A0\\FE0E  "}';
        var style = document.createElement('style');
        style.id = 'form-validate-styles';
        style.textContent = css;
        document.head.appendChild(style);
    }

    // Every form, except ones that explicitly say method="get" (search /
    // filter forms) or opt out with data-no-validate. Forms submitted by
    // JavaScript often have no method at all - they are fill-up forms too.
    function managedForm(form) {
        if (!form || form.hasAttribute('data-no-validate')) return false;
        return (form.getAttribute('method') || '').toLowerCase() !== 'get';
    }

    function isField(el) {
        return el && el.matches && el.matches('input, select, textarea') &&
            ['hidden', 'submit', 'button', 'reset', 'image', 'search'].indexOf(el.type) === -1 &&
            !el.hasAttribute('data-list-search') && !el.hasAttribute('data-ig-match') && managedForm(el.form);
        // data-ig-match: a "re-enter password" box checked by input-guard.js,
        // which shows its own live "match / don't match" line (2026-10-15) -
        // so it isn't given a second message here.
    }

    function isVisible(el) {
        return !el.disabled && !el.hidden && el.offsetParent !== null;
    }

    function inTable(el) {
        return !!el.closest('td, th');
    }

    function anchorFor(el) {
        return el.closest('.password-field-wrapper, .password-wrapper, .input-with-toggle') || el;
    }

    function noteAfter(anchor) {
        var n = anchor.nextElementSibling;
        return n && n.classList.contains('field-error') ? n : null;
    }

    function setError(el, message) {
        if (!el) return;
        el.classList.add('is-invalid');
        el.setAttribute('aria-invalid', 'true');
        if (inTable(el) || el.type === 'checkbox' || el.type === 'radio') {
            el.title = message;
            return;
        }
        var anchor = anchorFor(el);
        var note = noteAfter(anchor);
        if (!note) {
            note = document.createElement('div');
            note.className = 'field-error';
            note.setAttribute('role', 'alert');
            anchor.insertAdjacentElement('afterend', note);
        }
        note.textContent = message;
    }

    function clearError(el) {
        if (!el || !el.classList.contains('is-invalid')) return;
        el.classList.remove('is-invalid');
        el.removeAttribute('aria-invalid');
        if (inTable(el) || el.type === 'checkbox' || el.type === 'radio') {
            el.removeAttribute('title');
            return;
        }
        var note = noteAfter(anchorFor(el));
        if (note) note.remove();
    }

    function messageFor(el) {
        var v = el.validity;
        if (v.valueMissing) {
            if (el.tagName === 'SELECT') return 'Please choose one.';
            if (el.type === 'checkbox') return 'Please tick this box to continue.';
            return MESSAGES.valueMissing;
        }
        if (v.typeMismatch && el.type === 'email') return 'Enter a valid email, like juan@example.com.';
        if (v.rangeUnderflow && el.min !== '') return el.type === 'date' ? 'This date is too early.' : 'Must be at least ' + el.min + '.';
        if (v.rangeOverflow && el.max !== '') return el.type === 'date' ? 'This date is too late.' : 'Must be at most ' + el.max + '.';
        if (v.tooShort) return 'At least ' + el.minLength + ' characters.';
        if (v.patternMismatch && el.title) return el.title;
        for (var key in MESSAGES) {
            if (v[key]) return MESSAGES[key];
        }
        return el.validationMessage || 'Please check this field.';
    }

    /** The password a "confirm" field must match, if this is one. */
    function passwordTwin(el) {
        if (el.name !== 'confirm_password' || !el.form) return null;
        return el.form.querySelector('[name="new_password"]') || el.form.querySelector('[name="password"]');
    }

    /** true = fine. */
    function check(el) {
        if (!isField(el) || !isVisible(el)) return true;
        if (el.required && typeof el.value === 'string' && el.value !== '' && el.value.trim() === '' && el.tagName !== 'SELECT') {
            setError(el, MESSAGES.valueMissing);
            return false;
        }
        if (!el.validity.valid) {
            setError(el, messageFor(el));
            return false;
        }
        var twin = passwordTwin(el);
        if (twin && el.value !== '' && el.value !== twin.value) {
            setError(el, 'Passwords do not match.');
            return false;
        }
        clearError(el);
        return true;
    }

    function fieldsOf(form) {
        return Array.prototype.filter.call(form.elements, function (el) { return isField(el); });
    }

    // Leaving a field: check it. Typing in a red one: re-check, so it
    // clears the moment it's right. Changing a password re-checks its
    // confirmation.
    document.addEventListener('focusout', function (e) {
        if (isField(e.target)) check(e.target);
    }, true);
    document.addEventListener('input', function (e) {
        var el = e.target;
        if (!isField(el)) return;
        if (el.classList.contains('is-invalid')) check(el);
        if ((el.name === 'password' || el.name === 'new_password') && el.form) {
            var confirm = el.form.querySelector('[name="confirm_password"].is-invalid');
            if (confirm) check(confirm);
        }
    }, true);
    document.addEventListener('change', function (e) {
        if (isField(e.target) && (e.target.tagName === 'SELECT' || /date|time|checkbox|radio|file/.test(e.target.type))) check(e.target);
    }, true);

    // The browser checks required / format rules BEFORE "submit" and fires
    // "invalid" on every field that fails: mark them all, show our message
    // instead of the browser's grey bubble, and scroll to the first.
    var focusedThisRound = false;
    document.addEventListener('invalid', function (e) {
        var el = e.target;
        if (!isField(el)) return;
        e.preventDefault();
        check(el);
        if (!el.classList.contains('is-invalid')) setError(el, messageFor(el));
        if (!focusedThisRound) {
            focusedThisRound = true;
            el.scrollIntoView({ behavior: 'smooth', block: 'center' });
            try { el.focus({ preventScroll: true }); } catch (err) { el.focus(); }
            setTimeout(function () { focusedThisRound = false; }, 0);
        }
    }, true);

    // Submit (reached only when the browser's own rules passed): the extra
    // rules - spaces-only and password confirmation.
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!managedForm(form)) return;
        var first = null;
        fieldsOf(form).forEach(function (el) {
            if (!check(el) && !first) first = el;
        });
        if (first) {
            e.preventDefault();
            e.stopImmediatePropagation();
            first.scrollIntoView({ behavior: 'smooth', block: 'center' });
            try { first.focus({ preventScroll: true }); } catch (err) { first.focus(); }
        }
    }, true);

    // Errors from the server, per field.
    function visibleControl(name) {
        var level = /^address_(region|province|city|barangay)$/.exec(name);
        if (level) {
            var select = document.getElementById('addr_' + level[1] + '_select');
            if (select && !select.hidden) return select;
        }
        var all = document.querySelectorAll('[name="' + name + '"]');
        for (var i = 0; i < all.length; i++) {
            if (all[i].type !== 'hidden') return all[i];
        }
        return all[0] || null;
    }
    function showServerErrors() {
        var errs = window.formFieldErrors || window.regFieldErrors || {};
        Object.keys(errs).forEach(function (name) {
            var el = visibleControl(name);
            if (el && el.type !== 'hidden') setError(el, errs[name]);
        });
    }

    // ---- Typing limits for every field (2026-10-17, panel revision: "check
    // all the input restrictions") ------------------------------------------
    // A field that doesn't set its own limit gets a safe default, so nothing
    // can be typed that the database can't hold:
    //   text / phone / email / url  -> 255 characters (the usual column size)
    //   password                    -> 72 characters (what password hashing uses)
    //   textarea                    -> 5,000 characters
    //   number                      -> no more than 9,999,999, and a number
    //                                  outside its min / max is pulled back
    //                                  into range when the field is left.
    // Fields that set their own maxlength / max keep them. Also applies to
    // fields added later (pop-ups, rows built by scripts).
    var LIMIT_TEXT = 255, LIMIT_PASSWORD = 72, LIMIT_AREA = 5000, LIMIT_NUMBER = '9999999';

    function applyLimits(el) {
        if (!el || el.dataset.gmLimits) return;
        var tag = el.tagName;
        if (tag !== 'INPUT' && tag !== 'TEXTAREA') return;
        el.dataset.gmLimits = '1';
        if (tag === 'TEXTAREA') {
            if (!el.hasAttribute('maxlength')) el.maxLength = LIMIT_AREA;
            return;
        }
        var t = (el.getAttribute('type') || 'text').toLowerCase();
        if (['text', 'tel', 'email', 'url', 'search'].indexOf(t) !== -1) {
            if (!el.hasAttribute('maxlength')) el.maxLength = LIMIT_TEXT;
        } else if (t === 'password') {
            if (!el.hasAttribute('maxlength')) el.maxLength = LIMIT_PASSWORD;
        } else if (t === 'number') {
            if (!el.hasAttribute('max')) el.max = LIMIT_NUMBER;
            el.addEventListener('change', function () {
                if (el.value === '') return;
                var n = parseFloat(el.value);
                if (isNaN(n)) return;
                var fixed = n;
                if (el.max !== '' && n > parseFloat(el.max)) fixed = parseFloat(el.max);
                if (el.min !== '' && n < parseFloat(el.min)) fixed = parseFloat(el.min);
                if (fixed !== n) {
                    el.value = String(fixed);
                    el.dispatchEvent(new Event('input', { bubbles: true }));
                }
            });
        }
    }

    function applyLimitsIn(root) {
        if (!root || !root.querySelectorAll) return;
        if (root.matches && root.matches('input, textarea')) applyLimits(root);
        root.querySelectorAll('input, textarea').forEach(applyLimits);
    }

    function init() {
        injectStyles();
        applyLimitsIn(document);
        if ('MutationObserver' in window) {
            new MutationObserver(function (list) {
                list.forEach(function (m) {
                    m.addedNodes.forEach(function (n) { if (n.nodeType === 1) applyLimitsIn(n); });
                });
            }).observe(document.body, { childList: true, subtree: true });
        }
        showServerErrors();
        // Create Account's address dropdowns fill in shortly after load.
        setTimeout(showServerErrors, 1200);
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
/* assets/js/form-validate.js
   GabayMed — red outline on empty / invalid fields in EVERY fill-up form
   (2026-09-30). Loaded on every portal page by the sidebars, and on the
   public pages (Create Account, Sign In, Forgot / Reset Password, the
   sign-up code step).

   A field turns red, with a short message under it:
     - when you leave it while it's required but empty, or invalid
       (an email without "@", a number below its minimum, a wrong format);
       a field you typed something wrong into also SHAKES (2026-12-12);
     - when you press the form's submit button - EVERY problem field at
       once (all of them shake, and the submit button too), and the page
       scrolls to the first one;
     - when the page comes back from the server with errors for specific
       fields: window.formFieldErrors = { field_name: "message" } (Create
       Account sets this; window.regFieldErrors is accepted too) - those
       fields shake once when the page opens.
   It turns back to normal as soon as the field is fixed (re-checked on
   every keystroke while it's red - never shaken while typing).

   2026-12-12 (docs/shake-dissolve-draft.html): the look and the motion -
   light red background, red label, the message sliding open, the shake,
   the "Please fix N fields" bar - are in assets/js/form-feedback.js +
   assets/css/form-feedback.css (loaded just before this file). This file
   still decides WHAT is wrong; form-feedback.js only shows it. Each
   message is linked to its field (aria-describedby); a checkbox or radio
   row gets a red border and the message under the row.

   What counts as "invalid" is the form's own HTML rules (required, type,
   min/max, pattern, minlength), read through el.validity - never
   el.checkValidity(), which fires the "invalid" event this script listens
   to and would loop forever. Extra rules: a required field of only spaces
   is empty, "Confirm Password" must match the form's New Password /
   Password field, and a field with data-ff-rule="..." is checked with
   the rule of that name in form-feedback.js (the same rules the PHP
   checks, with the PHP's own messages). data-ff-msg="..." replaces the
   message of a field that fails its HTML rules.

   Left alone on purpose:
     - search / filter forms (method="get") - a search box is never "wrong";
       forms with no method (submitted by JavaScript) ARE checked;
     - forms marked data-no-validate;
     - fields you can't see (closed tabs, hidden steps, closed pop-ups);
     - inside tables (dispensing / stock grids) a field gets the red border
       only - no message line, so the table layout doesn't jump;
     - "re-enter password" boxes run by input-guard.js (its own live
       "match" line) - they are still counted, shaken and listed in the
       summary when the form is sent.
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

    /** assets/js/form-feedback.js (shake, summary bar, extra rules), if loaded. */
    function ff() { return window.FormFeedback || null; }

    function injectStyles() {
        if (document.getElementById('form-validate-styles')) return;
        var red = 'var(--error, var(--red, var(--gm-red)))';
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
            !el.hasAttribute('data-list-search') && !el.hasAttribute('data-ig-match') && !el.hasAttribute('data-fv-own') && managedForm(el.form);
        // data-ig-match: a "re-enter password" box checked by input-guard.js,
        // which shows its own live "match / don't match" line (2026-10-15) -
        // so it isn't given a second message here.
        // data-fv-own: a field whose page shows its own message (2026-12-05: the
        // hidden photo inputs of Create Account's "Your photo" step - a camera
        // photo arrives by script, after this file's "change" check had run).
    }

    function isVisible(el) {
        return !el.disabled && !el.hidden && el.offsetParent !== null;
    }

    function inTable(el) {
        return !!el.closest('td, th');
    }

    function isTick(el) {
        return el.type === 'checkbox' || el.type === 'radio';
    }

    /** A checkbox's row (its label), or a radio group's box. */
    function tickRow(el) {
        if (el.type === 'radio') {
            return el.closest('[role="radiogroup"], fieldset') || el.closest('label') || el;
        }
        return el.closest('label') || el;
    }

    /** What the message goes after (and what shakes). */
    function anchorFor(el) {
        if (isTick(el)) return tickRow(el);
        // .gm-pw-wrap: the show-password eye (password-eye.js) wraps the box after load.
        return el.closest('.password-field-wrapper, .password-wrapper, .input-with-toggle, .ig-phone, .gm-pw-wrap') || el;
    }

    /** The field's own label (not a checkbox's row - that gets a red border instead). */
    function labelFor(el) {
        if (isTick(el)) return null;
        if (el.id) {
            var root = el.form || document;
            var byFor = root.querySelector('label[for="' + (window.CSS && CSS.escape ? CSS.escape(el.id) : el.id) + '"]');
            if (byFor) return byFor;
        }
        // e.g. Create Account's address text boxes (used when the address list
        // can't load): their label points at the hidden dropdown next to them.
        var own = el.parentElement && el.parentElement.querySelector(':scope > label');
        return el.closest('label') || own || null;
    }

    function noteAfter(anchor) {
        var n = anchor.nextElementSibling;
        return n && n.classList.contains('field-error') ? n : null;
    }

    function linkedNote(el) {
        var ids = (el.getAttribute('aria-describedby') || '').split(/\s+/);
        for (var i = 0; i < ids.length; i++) {
            var n = ids[i] && document.getElementById(ids[i]);
            if (n && n.classList.contains('field-error')) return n;
        }
        return null;
    }

    var noteSeq = 0;
    function describe(el, id, on) {
        var ids = (el.getAttribute('aria-describedby') || '').split(/\s+/).filter(function (x) { return x && x !== id; });
        if (on) ids.push(id);
        if (ids.length) el.setAttribute('aria-describedby', ids.join(' '));
        else el.removeAttribute('aria-describedby');
    }

    function setError(el, message) {
        if (!el) return;
        el.classList.add('is-invalid');
        el.setAttribute('aria-invalid', 'true');
        if (inTable(el)) {
            el.title = message;
            return;
        }
        var label = labelFor(el);
        if (label) label.classList.add('ff-label-err');
        var anchor = anchorFor(el);
        if (isTick(el)) anchor.classList.add('ff-row-err');
        var note = noteAfter(anchor);
        if (!note) {
            // Already has a message somewhere else (its box was wrapped since):
            // move that one here instead of adding a second.
            note = linkedNote(el);
            if (note) anchor.insertAdjacentElement('afterend', note);
        }
        if (!note) {
            note = document.createElement('div');
            note.className = 'field-error';
            note.id = 'ff-msg-' + (++noteSeq);
            note.setAttribute('role', 'alert');
            anchor.insertAdjacentElement('afterend', note);
        }
        note.textContent = message;
        // A radio group: every radio in it points at the one message.
        tickGroup(el).forEach(function (r) { describe(r, note.id, true); });
    }

    function clearError(el) {
        if (!el || !el.classList.contains('is-invalid')) return;
        el.classList.remove('is-invalid');
        el.removeAttribute('aria-invalid');
        if (inTable(el)) {
            el.removeAttribute('title');
        } else {
            var label = labelFor(el);
            if (label) label.classList.remove('ff-label-err');
            var anchor = anchorFor(el);
            var note = noteAfter(anchor);
            var group = tickGroup(el);
            var groupStillBad = group.some(function (r) { return r !== el && r.classList.contains('is-invalid'); });
            if (!groupStillBad) {
                if (isTick(el)) anchor.classList.remove('ff-row-err');
                if (note) {
                    group.forEach(function (r) { describe(r, note.id, false); });
                    note.remove();
                }
            }
        }
        if (ff()) ff().refresh(el.form);
    }

    /** The radios sharing el's name (just [el] for anything else). */
    function tickGroup(el) {
        if (el.type !== 'radio' || !el.name || !el.form) return [el];
        return Array.prototype.filter.call(el.form.elements, function (r) { return r.type === 'radio' && r.name === el.name; });
    }

    function messageFor(el) {
        if (el.dataset.ffMsg) return el.dataset.ffMsg;
        var v = el.validity;
        if (v.valueMissing) {
            if (el.tagName === 'SELECT') return 'Please choose one.';
            if (el.type === 'checkbox') return 'Please tick this box to continue.';
            if (el.type === 'radio') return 'Please choose one.';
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
        // data-ff-rule: the same rule (and message) the server checks.
        if (el.dataset.ffRule && ff()) {
            var ruleMsg = ff().ruleError(el);
            if (ruleMsg) {
                setError(el, ruleMsg);
                return false;
            }
        }
        if (el.required && typeof el.value === 'string' && el.value !== '' && el.value.trim() === '' && el.tagName !== 'SELECT') {
            setError(el, el.dataset.ffMsg || MESSAGES.valueMissing);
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
        // A radio group is fixed for every radio in it.
        tickGroup(el).forEach(clearError);
        clearError(el);
        return true;
    }

    function fieldsOf(form) {
        return Array.prototype.filter.call(form.elements, function (el) { return isField(el); });
    }

    function hasTyped(el) {
        return !isTick(el) && el.tagName !== 'SELECT' && typeof el.value === 'string' && el.value !== '';
    }

    /** Every field of the form that is wrong right now, in page order (one per radio group). */
    function badFields(form) {
        var bad = [], radios = {};
        fieldsOf(form).forEach(function (el) {
            if (check(el)) return;
            if (el.type === 'radio') {
                if (radios[el.name]) return;
                radios[el.name] = true;
            }
            bad.push(el);
        });
        // "Re-enter password" boxes (input-guard.js shows their message).
        form.querySelectorAll('input[data-ig-match]').forEach(function (el) {
            if (isVisible(el) && (el.classList.contains('ig-mismatch') || (el.required && el.value === ''))) bad.push(el);
        });
        bad.sort(function (a, b) {
            return a === b ? 0 : (a.compareDocumentPosition(b) & Node.DOCUMENT_POSITION_FOLLOWING ? -1 : 1);
        });
        return bad;
    }

    /** One failed try to send the form: mark, shake, summarise, go to the first. */
    function reportRound(form, submitter) {
        var bad = badFields(form);
        if (!bad.length) return false;
        var first = bad[0];
        first.scrollIntoView({ behavior: 'smooth', block: 'center' });
        try { first.focus({ preventScroll: true }); } catch (err) { first.focus(); }
        if (ff()) ff().failed(form, bad, submitter || null);
        return true;
    }

    // Leaving a field: check it (a wrong value also shakes). Typing in a red
    // one: re-check, so it clears the moment it's right - no shake. Changing
    // a password re-checks its confirmation.
    document.addEventListener('focusout', function (e) {
        var el = e.target;
        if (!isField(el) || el.hasAttribute('data-ff-server')) return;
        if (!check(el) && hasTyped(el) && ff()) ff().shake(anchorFor(el));
    }, true);
    // (Checked just after the field's own input handlers have run - e.g.
    // input-guard.js updates the mobile box's validity on the same keystroke.)
    // A server message stays until the field is changed; then a box in a
    // checked form is simply checked again, and one outside a form clears.
    function clearServerMark(el) {
        if (el && el.hasAttribute && el.hasAttribute('data-ff-server')) {
            el.removeAttribute('data-ff-server');
            if (!isField(el)) clearError(el);
        }
    }
    document.addEventListener('input', function (e) {
        var el = e.target;
        clearServerMark(el);
        if (!isField(el)) return;
        setTimeout(function () {
            if (el.classList.contains('is-invalid')) check(el);
            if ((el.name === 'password' || el.name === 'new_password') && el.form) {
                var confirm = el.form.querySelector('[name="confirm_password"].is-invalid');
                if (confirm) check(confirm);
            }
        }, 0);
    }, true);
    document.addEventListener('change', function (e) {
        clearServerMark(e.target);
        if (isField(e.target) && (e.target.tagName === 'SELECT' || /date|time|checkbox|radio|file/.test(e.target.type))) check(e.target);
    }, true);

    // The browser checks required / format rules BEFORE "submit" and fires
    // "invalid" on every field that fails: show our message instead of the
    // browser's grey bubble. Once the round is over, every problem in the
    // form (the browser's AND the data-ff-rule ones) is marked at once.
    var roundForm = null;
    document.addEventListener('invalid', function (e) {
        var el = e.target;
        if (isField(el)) {
            e.preventDefault();
            check(el);
            if (!el.classList.contains('is-invalid')) setError(el, messageFor(el));
        }
        var form = el.form;
        if (!form || !managedForm(form) || roundForm === form) return;
        roundForm = form;
        var submitter = document.activeElement && document.activeElement.form === form &&
            /^(submit|image)$/.test(document.activeElement.type) ? document.activeElement : null;
        setTimeout(function () {
            roundForm = null;
            reportRound(form, submitter);
        }, 0);
    }, true);

    // Submit (reached only when the browser's own rules passed): the extra
    // rules - spaces-only, password confirmation, data-ff-rule.
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!managedForm(form)) return;
        if (reportRound(form, e.submitter)) {
            e.preventDefault();
            e.stopImmediatePropagation();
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
        // Pages whose boxes have no form / name (saved with fetch()) pass ids.
        return all[0] || document.getElementById(name);
    }
    function markServerErrors(errs) {
        var marked = [];
        Object.keys(errs || {}).forEach(function (name) {
            var el = visibleControl(name);
            if (el && el.type !== 'hidden' && !el.hasAttribute('data-fv-own')) {
                setError(el, errs[name]);
                // Kept until the field is changed (not replaced on blur).
                el.setAttribute('data-ff-server', '');
                marked.push(el);
            }
        });
        return marked;
    }
    var serverShaken = false;
    function showServerErrors() {
        var marked = markServerErrors(window.formFieldErrors || window.regFieldErrors || {});
        // Shake once, when the page opens (not again on the late pass).
        if (!serverShaken && marked.length && ff()) {
            serverShaken = true;
            ff().serverShown(marked.map(anchorFor));
        }
    }
    // Forms saved with fetch() (e.g. the patient's My Profile): the page
    // passes the server's { field_name: "message" } here. Each save that
    // comes back with errors shakes once; the first one gets focus.
    function showErrors(errs) {
        var marked = markServerErrors(errs);
        if (!marked.length) return false;
        if (ff()) ff().serverShown(marked.map(anchorFor));
        try { marked[0].focus({ preventScroll: true }); } catch (e) { marked[0].focus(); }
        marked[0].scrollIntoView({ block: 'center', behavior: ff() && ff().reduced() ? 'auto' : 'smooth' });
        return true;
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

    window.FormValidate = { check: check, anchorFor: anchorFor, isVisible: isVisible, showErrors: showErrors };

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

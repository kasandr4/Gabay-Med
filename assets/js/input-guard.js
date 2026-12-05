/*
 * assets/js/input-guard.js
 * Typing rules for form fields (2026-10-15, panel revision: "mobile numbers
 * in +63 format; number fields take only numbers, name fields only letters").
 * The same rules are checked again on the server (includes/input_rules.php).
 *
 * Applies by itself to fields with these names (or any field with
 * data-guard="phone|name|digits|philhealth"), including fields added to the
 * page later (pop-ups, rows built by scripts):
 *
 *   phone       phone_number, phone, emergency_contact_number, guardian_phone
 *               A fixed "+63" in front; only the 10 digits after it can be
 *               typed, starting with 9. Pasting 0917..., 63917... or
 *               +63917... keeps just the 10 digits. Saved as +639XXXXXXXXX.
 *   name        first_name, middle_name, last_name, emergency_contact_name,
 *               guardian_name and any [data-guard=name]
 *               Letters (with ñ / accents), spaces, . - ' only.
 *   digits      address_postal_code, prc_license_no, ptr_no, [data-guard=digits]
 *               Numbers only (maxlength still applies).
 *   philhealth  philhealth_id - numbers only, shown as 12-345678901-2.
 *
 * A wrong character simply doesn't appear, and a small note says why.
 * Leave a field alone with data-guard="off".
 *
 * PASSWORD CHECK (2026-10-15): a "re-enter password" box (confirm_password,
 * or any [data-match="name-of-the-password-box"]) says under it, as you type,
 * whether it matches the password ("Passwords don't match" / "Passwords
 * match"), and the form can't be sent while they differ.
 */
(function () {
    'use strict';

    const BY_NAME = {
        phone_number: 'phone', phone: 'phone', emergency_contact_number: 'phone', guardian_phone: 'phone',
        first_name: 'name', middle_name: 'name', last_name: 'name', emergency_contact_name: 'name', guardian_name: 'name',
        address_postal_code: 'digits', prc_license_no: 'digits', ptr_no: 'digits',
        philhealth_id: 'philhealth'
    };
    const NOTE = {
        phone: 'Numbers only - the 10 digits after +63, starting with 9',
        name: "Letters only (spaces, . - ' allowed)",
        digits: 'Numbers only',
        philhealth: 'Numbers only (12 digits)'
    };
    const NAME_CHAR = /[\p{L}\p{M} .'\-]/u;

    function ruleOf(el) {
        if (!el || el.tagName !== 'INPUT') return null;
        if (['text', 'tel', 'search', ''].indexOf(el.type) === -1 && el.type !== 'number') return null;
        const g = el.dataset.guard;
        if (g === 'off') return null;
        if (g && NOTE[g]) return g;
        return BY_NAME[el.name] || null;
    }

    // ---- cleaners -------------------------------------------------------
    function phoneLocal(v) {
        let d = String(v == null ? '' : v).replace(/\D/g, '');
        if (d.indexOf('63') === 0 && d.length > 10) d = d.slice(2);
        if (d.charAt(0) === '0') d = d.slice(1);
        while (d.length && d.charAt(0) !== '9') d = d.slice(1); // PH mobiles start with 9
        return d.slice(0, 10);
    }
    function cleanName(v) {
        return Array.from(String(v)).filter(function (c) { return NAME_CHAR.test(c); }).join('').replace(/^[ .'\-]+/, '');
    }
    function cleanDigits(v) { return String(v).replace(/\D/g, ''); }
    // PhilHealth ID 12-345678901-2 (2026-10-15): the dashes appear by
    // themselves as soon as the first 2 and the next 9 digits are in; typing
    // a dash yourself is fine too. While deleting, a dash left at the end is
    // dropped so Backspace never gets stuck on it.
    function philhealth(v, deleting) {
        const d = cleanDigits(v).slice(0, 12);
        let out = d.slice(0, 2);
        if (d.length > 2 || (d.length === 2 && !deleting)) out += '-' + d.slice(2, 11);
        if (d.length > 11 || (d.length === 11 && !deleting)) out += '-' + d.slice(11);
        return out;
    }
    function clean(rule, v, deleting) {
        if (rule === 'phone') return phoneLocal(v);
        if (rule === 'name') return cleanName(v);
        if (rule === 'digits') return cleanDigits(v);
        if (rule === 'philhealth') return philhealth(v, deleting);
        return v;
    }

    // ---- the little "why" note -------------------------------------------
    let noteEl = null, noteTimer = null;
    function note(el, rule) {
        if (!noteEl) {
            noteEl = document.createElement('div');
            noteEl.className = 'ig-note';
            noteEl.setAttribute('role', 'status');
            document.body.appendChild(noteEl);
        }
        noteEl.textContent = NOTE[rule];
        const r = el.getBoundingClientRect();
        noteEl.style.left = Math.max(8, r.left + window.scrollX) + 'px';
        noteEl.style.top = (r.bottom + window.scrollY + 4) + 'px';
        noteEl.classList.add('on');
        clearTimeout(noteTimer);
        noteTimer = setTimeout(function () { noteEl.classList.remove('on'); }, 1800);
    }

    // ---- phone box: fixed +63 in front -------------------------------------
    const valueDesc = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value');
    function decoratePhone(el) {
        if (el.dataset.igReady) return;
        el.dataset.igReady = '1';
        if (el.type === 'number') el.type = 'tel';
        el.setAttribute('inputmode', 'numeric');
        // No maxlength: a pasted "0917..." / "+63917..." must reach the cleaner
        // whole (it keeps 10 digits); typing an 11th digit is stopped below.
        el.removeAttribute('maxlength');
        el.setAttribute('autocomplete', el.getAttribute('autocomplete') === 'off' ? 'off' : 'tel-national');
        if (!el.placeholder || /09|\+63|^\d/.test(el.placeholder)) el.placeholder = '917 123 4567';
        el.removeAttribute('pattern');
        // Scripts that fill the box (e.g. "+639171234567" from the server) get
        // just the 10 digits shown after the fixed +63.
        Object.defineProperty(el, 'value', {
            configurable: true,
            get: function () { return valueDesc.get.call(this); },
            set: function (v) { valueDesc.set.call(this, phoneLocal(v)); }
        });
        valueDesc.set.call(el, phoneLocal(valueDesc.get.call(el)));
        el.defaultValue = phoneLocal(el.defaultValue);
        const wrap = document.createElement('span');
        wrap.className = 'ig-phone';
        el.parentNode.insertBefore(wrap, el);
        const pre = document.createElement('span');
        pre.className = 'ig-phone-pre';
        pre.textContent = '+63';
        pre.setAttribute('aria-hidden', 'true');
        wrap.appendChild(pre);
        wrap.appendChild(el);
        pre.addEventListener('click', function () { el.focus(); });
        el.setAttribute('aria-label', (el.getAttribute('aria-label') || 'Mobile number') + ' (+63)');
        // A mobile number must be the full 10 digits.
        const check = function () {
            const v = valueDesc.get.call(el);
            el.setCustomValidity(v === '' || /^9\d{9}$/.test(v) ? '' : 'Enter the 10 digits after +63 (e.g. 917 123 4567).');
        };
        el.addEventListener('input', check);
        check();
    }

    function prepare(el) {
        const rule = ruleOf(el);
        if (!rule) return;
        if (rule === 'phone') { decoratePhone(el); return; }
        if (el.dataset.igReady) return;
        el.dataset.igReady = '1';
        if (rule === 'digits' || rule === 'philhealth') el.setAttribute('inputmode', 'numeric');
        if (rule === 'philhealth') { el.removeAttribute('pattern'); el.setAttribute('maxlength', '14'); }
        if (el.type === 'number' && rule !== 'digits') return;
        const v = el.value, c = clean(rule, v);
        if (c !== v && !(rule === 'name' && v === '')) el.value = c;
    }

    // Block a wrong character before it appears (typing).
    document.addEventListener('beforeinput', function (e) {
        const el = e.target, rule = ruleOf(el);
        if (!rule || !e.data || e.inputType === 'insertFromPaste' || e.inputType === 'insertReplacementText') return;
        const ok = rule === 'name' ? Array.from(e.data).every(function (c) { return NAME_CHAR.test(c); })
            : rule === 'philhealth' ? /^[\d\- ]+$/.test(e.data)
            : rule === 'phone' ? /^[\d+\- ]+$/.test(e.data) && (e.data.length > 1 || /\d/.test(e.data))
            : /^\d+$/.test(e.data);
        const full = rule === 'phone' && /^\d$/.test(e.data) && valueDesc.get.call(el).length >= 10 && el.selectionStart === el.selectionEnd;
        // One key at a time: the first digit after +63 must be 9 (a leading 0 is
        // allowed and simply dropped). Longer inserts are cleaned on 'input'.
        if (rule === 'phone' && ok && e.data.length === 1 && valueDesc.get.call(el).length === 0 && el.selectionStart === 0 && e.data !== '9' && e.data !== '0') {
            e.preventDefault(); note(el, rule); return;
        }
        if (!ok || full) { e.preventDefault(); if (!ok) note(el, rule); }
    }, true);
    // Paste / autofill / anything else: clean what got in.
    document.addEventListener('input', function (e) {
        const el = e.target, rule = ruleOf(el);
        if (!rule) return;
        const raw = rule === 'phone' ? valueDesc.get.call(el) : el.value;
        const c = clean(rule, raw, /^delete/.test(e.inputType || ''));
        if (c !== raw) {
            const pos = el.selectionStart;
            if (rule === 'phone') valueDesc.set.call(el, c); else el.value = c;
            if (rule === 'philhealth' && pos !== null) {
                // Keep the cursor after the same number of digits as before.
                const digitsBefore = cleanDigits(raw.slice(0, pos)).length;
                let at = 0, seen = 0;
                while (at < c.length && seen < digitsBefore) { if (/\d/.test(c[at])) seen++; at++; }
                if (at < c.length && c[at] === '-' && !/^delete/.test(e.inputType || '')) at++;
                try { el.setSelectionRange(at, at); } catch (err) { /* not a text box */ }
            } else if (pos !== null) { try { el.setSelectionRange(Math.max(0, pos - (raw.length - c.length)), Math.max(0, pos - (raw.length - c.length))); } catch (err) { /* not a text box */ } }
            if (rule !== 'philhealth' && !(rule === 'phone' && /^(\+?63|0)/.test(raw))) note(el, rule);
        }
    }, true);

    // ---- Re-enter password must match (2026-10-15) ----------------------
    // One live line under the box. form-validate.js leaves these boxes to
    // this check (data-ig-match), so there is never a second message.
    function pairPassword(confirm) {
        if (confirm.dataset.igMatch || confirm.type !== 'password') return;
        const form = confirm.form || confirm.closest('form') || document;
        const want = confirm.dataset.match;
        const pass = want ? form.querySelector('[name="' + want + '"]')
            : (form.querySelector('input[name="new_password"]') || form.querySelector('input[name="password"]'));
        if (!pass || pass === confirm) return;
        confirm.dataset.igMatch = '1';
        const anchor = confirm.closest('.password-field-wrapper') || confirm;
        // A message form-validate.js may have put there before this ran.
        const old = anchor.nextElementSibling;
        if (old && old.classList.contains('field-error')) old.remove();
        confirm.classList.remove('is-invalid');
        const msg = document.createElement('div');
        msg.className = 'ig-match';
        msg.setAttribute('aria-live', 'polite');
        anchor.insertAdjacentElement('afterend', msg);
        let touched = confirm.value !== '';
        function show(kind, text) {
            msg.className = 'ig-match' + (kind ? ' ' + kind : '');
            msg.textContent = text;
            confirm.classList.toggle('ig-mismatch', kind === 'bad');
        }
        function check(forSubmit) {
            const a = pass.value, b = confirm.value;
            const bad = b !== '' && a !== b;
            confirm.setCustomValidity(bad ? "Passwords don't match." : '');
            if (b === '') {
                if (forSubmit && confirm.required) show('bad', '\u2715 Please re-enter your password.');
                else show('', '');
                return;
            }
            if (!touched) { show('', ''); return; }
            show(bad ? 'bad' : 'ok', bad ? "\u2715 Passwords don't match - re-enter the same password." : '\u2713 Passwords match');
        }
        confirm.addEventListener('input', function () { touched = true; check(false); });
        confirm.addEventListener('focusout', function () { if (confirm.value !== '') { touched = true; } check(false); });
        pass.addEventListener('input', function () { check(false); });
        // Sending with a wrong / empty box: say it here, not in a browser bubble.
        confirm.addEventListener('invalid', function (e) {
            e.preventDefault();
            touched = true;
            check(true);
            confirm.scrollIntoView({ behavior: 'smooth', block: 'center' });
        });
        check(false);
    }

    function scan(root) {
        (root.querySelectorAll ? root : document).querySelectorAll('input').forEach(prepare);
        if (root.tagName === 'INPUT') prepare(root);
        (root.querySelectorAll ? root : document).querySelectorAll('input[name="confirm_password"], input[data-match]').forEach(pairPassword);
    }

    const css = document.createElement('style');
    css.textContent =
        '.ig-phone{display:flex;align-items:stretch;width:100%;position:relative}' +
        '.ig-phone-pre{display:flex;align-items:center;padding:0 10px 0 12px;border:1px solid var(--border-color,var(--border,#d6dde3));border-right:0;border-radius:10px 0 0 10px;background:#f3f6f8;color:#334155;font-weight:600;font-size:14px;cursor:text;white-space:nowrap;user-select:none}' +
        '.ig-phone>input{flex:1;min-width:0;border-top-left-radius:0!important;border-bottom-left-radius:0!important;letter-spacing:.02em}' +
        '.ig-phone>input[readonly],.ig-phone>input:disabled{background:inherit}' +
        '.ig-phone:has(>input:disabled) .ig-phone-pre,.ig-phone:has(>input[readonly]) .ig-phone-pre{border:0;background:none;padding:0 5px 0 0;font-weight:inherit;color:inherit}' +
        '.ig-note{position:absolute;z-index:3000;background:#1f2a33;color:#fff;font-size:12px;line-height:1.3;padding:5px 9px;border-radius:7px;pointer-events:none;opacity:0;transform:translateY(-3px);transition:opacity .15s,transform .15s;max-width:280px}' +
        '.ig-note.on{opacity:1;transform:none}' +
        '.ig-match{font-size:12.5px;font-weight:600;margin-top:5px;min-height:0}' +
        '.ig-match:empty{display:none}' +
        '.ig-match.bad{color:#b91c1c}.ig-match.ok{color:#15803d}' +
        'input.ig-mismatch{border-color:#dc2626!important;box-shadow:0 0 0 3px rgba(220,38,38,.12)!important}';
    document.head.appendChild(css);

    function start() {
        scan(document);
        new MutationObserver(function (list) {
            list.forEach(function (m) { m.addedNodes.forEach(function (n) { if (n.nodeType === 1) scan(n); }); });
        }).observe(document.body, { childList: true, subtree: true });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();

    window.GabayInputGuard = { phoneLocal: phoneLocal, prepare: prepare };
})();
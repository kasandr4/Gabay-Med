// assets/js/user-management.js
// GabayMed — Admin Portal: User Management page.
//
// 2026-12-05 redesign: searching, filtering, sorting, paging, the stat cards
// and the details panel all come from the shared records engine
// (includes/admin_list*.php + assets/js/admin-list.js), so this file only
// handles the page's own pop-ups:
//   - Add / Edit User (the username is a read-only live preview from
//     user-management-actions.php?action=preview_username; no password field)
//   - the one-time "Account created" / "Password reset" pop-up with Copy and
//     Print slip (the temporary password is never stored in the page)
//   - Reset Password, Set status, Deactivate, Archive, Restore confirmations
// Actions come from the table row (View / Edit / ⋮ menu) and from the
// panel's header buttons (admin-list.js sends an "al:action" event).
// Every change posts to admin/user-management-actions.php with the CSRF
// token; after a change the page reloads so the server-made counts stay
// right, and a toast survives the reload via sessionStorage.

(function () {
    'use strict';

    // umUsers / umCurrentView / umLoginUrl are set inline in user-management.php.
    const usersById = (typeof umUsers !== 'undefined' && umUsers) ? umUsers : {};
    const currentView = (typeof umCurrentView !== 'undefined') ? umCurrentView : 'active';
    const loginUrl = (typeof umLoginUrl !== 'undefined') ? umLoginUrl : '';
    const csrfTokenEl = document.getElementById('umCsrfToken');
    const csrfToken = csrfTokenEl ? csrfTokenEl.value : '';

    const statusLabels = {
        active: 'Active', pending: 'Pending', blocked: 'Blocked',
        confined: 'Confined', deceased: 'Deceased', deactivated: 'Deactivated', archived: 'Archived'
    };

    /* ============================= Toasts ============================= */

    function showToast(message, isDanger) {
        let host = document.getElementById('umToastHost');
        if (!host) {
            host = document.createElement('div');
            host.className = 'um-toast-host';
            host.id = 'umToastHost';
            document.body.appendChild(host);
        }
        const toast = document.createElement('div');
        toast.className = 'um-toast' + (isDanger ? ' um-toast-danger' : '');
        toast.setAttribute('role', 'status');
        toast.textContent = message;
        host.appendChild(toast);
        requestAnimationFrame(function () { toast.classList.add('um-toast-show'); });
        setTimeout(function () {
            toast.classList.remove('um-toast-show');
            setTimeout(function () { toast.remove(); }, 250);
        }, 3200);
    }

    (function showPendingToast() {
        const pending = sessionStorage.getItem('umPendingToast');
        if (!pending) return;
        sessionStorage.removeItem('umPendingToast');
        try {
            const data = JSON.parse(pending);
            showToast(data.message, data.isDanger);
        } catch (e) { /* ignore a malformed entry */ }
    })();

    // Reloads without ?action=add so a deep link doesn't reopen the form.
    function queueToastAndReload(message, isDanger) {
        sessionStorage.setItem('umPendingToast', JSON.stringify({ message: message, isDanger: !!isDanger }));
        const url = new URL(window.location.href);
        url.searchParams.delete('action');
        window.location.replace(url.toString());
    }

    /* ============================ Backend calls =========================== */

    function postAction(params) {
        const body = new URLSearchParams(params);
        body.set('csrf_token', csrfToken);
        return fetch('user-management-actions.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
            body: body.toString()
        }).then(function (res) {
            return res.json().then(function (data) { return { ok: res.ok, data: data }; })
                .catch(function () { return { ok: false, data: { success: false, error: 'The server returned an unexpected response.' } }; });
        }).catch(function () {
            return { ok: false, data: { success: false, error: 'Network error. Please check your connection and try again.' } };
        });
    }

    /* ============================ Modal helpers ========================== */

    function openModal(modal) {
        if (!modal) return;
        modal.classList.add('active');
        modal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('modal-open');
        const focusable = modal.querySelector('input:not([disabled]):not([type="hidden"]), select, button.btn-primary, button');
        if (focusable) setTimeout(function () { focusable.focus(); }, 30);
    }

    function closeModal(modal) {
        if (!modal) return;
        modal.classList.remove('active');
        modal.setAttribute('aria-hidden', 'true');
        if (!document.querySelector('.modal-backdrop.active')) document.body.classList.remove('modal-open');
    }

    const credModal = document.getElementById('umCredModal');

    document.querySelectorAll('[data-close-modal]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            closeModal(document.getElementById(btn.getAttribute('data-close-modal')));
        });
    });
    // Clicking outside closes a pop-up - except the login-details one, which
    // must be closed with Done so the password isn't lost by a stray click.
    document.querySelectorAll('.modal-backdrop').forEach(function (backdrop) {
        backdrop.addEventListener('click', function (e) {
            if (e.target === backdrop && backdrop !== credModal) closeModal(backdrop);
        });
    });

    // Capture phase, so a pop-up open over the details panel gets Esc / Tab
    // first (admin-list.js would otherwise close the panel underneath).
    window.addEventListener('keydown', function (e) {
        const open = document.querySelectorAll('.modal-backdrop.active');
        if (!open.length) {
            if (e.key === 'Escape') {
                closeMenus();
                if (closeViewDd(true)) e.stopPropagation();
            }
            return;
        }
        const top = open[open.length - 1];
        if (e.key === 'Escape') {
            e.stopPropagation();
            e.preventDefault();
            if (top !== credModal) closeModal(top);
        } else if (e.key === 'Tab') {
            e.stopPropagation();
            const items = Array.from(top.querySelectorAll('button, input:not([disabled]):not([type="hidden"]), select, a[href]'))
                .filter(function (n) { return n.offsetParent !== null; });
            if (!items.length) return;
            const first = items[0], last = items[items.length - 1];
            if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
            else if (!top.contains(document.activeElement)) { e.preventDefault(); first.focus(); }
        }
    }, true);

    /* ========================== Row kebab dropdown ======================= */

    function closeMenus(except) {
        document.querySelectorAll('.um-kebab-wrap.um-menu-open').forEach(function (w) {
            if (w !== except) {
                w.classList.remove('um-menu-open');
                const b = w.querySelector('.um-kebab-btn');
                if (b) b.setAttribute('aria-expanded', 'false');
            }
        });
    }

    document.addEventListener('click', function (e) {
        if (!e.target.closest('.um-kebab-wrap')) closeMenus();
    });

    /* ======================== Role tabs (scroll) ======================== */
    // The tab list never wraps; on a narrow screen it scrolls sideways.
    // Bring the selected tab into view on load so it's never hidden.
    // A fade on the side(s) with hidden tabs (the scrollbar itself is hidden).
    (function roleTabsScroll() {
        const nav = document.querySelector('.um-tabs .tabs-nav');
        if (!nav) return;
        function markEdges() {
            const max = nav.scrollWidth - nav.clientWidth;
            nav.classList.toggle('um-more-left', max > 1 && nav.scrollLeft > 1);
            nav.classList.toggle('um-more-right', max > 1 && nav.scrollLeft < max - 1);
        }
        const active = nav.querySelector('.tab-btn.active');
        if (active && nav.scrollWidth > nav.clientWidth) {
            const left = active.getBoundingClientRect().left - nav.getBoundingClientRect().left + nav.scrollLeft;
            if (left + active.offsetWidth > nav.scrollLeft + nav.clientWidth || left < nav.scrollLeft) {
                nav.scrollLeft = Math.max(0, left - (nav.clientWidth - active.offsetWidth) / 2);
            }
        }
        // Keyboard: focusing a hidden tab scrolls it into view.
        nav.addEventListener('focusin', function (e) {
            const t = e.target.closest('.tab-btn');
            if (t) t.scrollIntoView({ block: 'nearest', inline: 'nearest' });
        });
        nav.addEventListener('scroll', markEdges, { passive: true });
        window.addEventListener('resize', markEdges);
        markEdges();
    })();

    /* =================== Active / Archived dropdown =================== */
    // A <details> menu at the end of the role-tab row (opens without JS).
    // Here: Esc / click outside close it, arrow keys move between the two
    // links. Choosing one is a normal link (same ?view=archived as before,
    // keeping the role tab, search and filters).

    const viewDd = document.getElementById('umViewDd');

    function closeViewDd(returnFocus) {
        if (!viewDd || !viewDd.open) return false;
        viewDd.open = false;
        if (returnFocus) viewDd.querySelector('summary').focus();
        return true;
    }

    if (viewDd) {
        const summary = viewDd.querySelector('summary');
        const items = function () { return Array.from(viewDd.querySelectorAll('.um-view-item')); };
        summary.setAttribute('aria-haspopup', 'menu');
        summary.setAttribute('aria-expanded', 'false');

        viewDd.addEventListener('toggle', function () {
            summary.setAttribute('aria-expanded', viewDd.open ? 'true' : 'false');
            if (viewDd.open) {
                const sel = viewDd.querySelector('.um-view-item.is-selected') || items()[0];
                if (sel) sel.focus();
            }
        });

        document.addEventListener('click', function (e) {
            if (viewDd.open && !viewDd.contains(e.target)) closeViewDd(false);
        });

        viewDd.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                if (closeViewDd(true)) { e.preventDefault(); e.stopPropagation(); }
                return;
            }
            if (e.target === summary && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
                e.preventDefault();
                viewDd.open = true;
                return;
            }
            if (!viewDd.open || !e.target.classList.contains('um-view-item')) return;
            const list = items();
            const i = list.indexOf(e.target);
            if (e.key === 'ArrowDown') { e.preventDefault(); list[(i + 1) % list.length].focus(); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); list[(i - 1 + list.length) % list.length].focus(); }
            else if (e.key === 'Home') { e.preventDefault(); list[0].focus(); }
            else if (e.key === 'End') { e.preventDefault(); list[list.length - 1].focus(); }
            else if (e.key === 'Tab') { closeViewDd(false); }
        });
    }

    /* ======================= Add / Edit User modal ======================= */

    const userModal = document.getElementById('umUserModal');
    const userForm = document.getElementById('umUserForm');
    const userModalTitle = document.getElementById('umUserModalTitle');
    const userModalSubmitBtn = document.getElementById('umUserModalSubmitBtn');
    const formErrorEl = document.getElementById('umFormError');
    const usernameEl = document.getElementById('umUsername');
    const usernameHelp = document.getElementById('umUsernameHelp');
    const passwordNote = document.getElementById('umPasswordNote');
    const field = function (name) { return userForm ? userForm.querySelector('[name="' + name + '"]') : null; };
    const roleSelectEl = field('role');
    const staffTypeRow = userForm ? userForm.querySelector('.um-form-row-staff-type') : null;
    const labSectionRow = userForm ? userForm.querySelector('.um-form-row-lab-section') : null;
    const licenseRow = userForm ? userForm.querySelector('.um-form-row-license') : null;
    const USERNAME_HELP = 'Created automatically from the name and role.';

    // Incomplete profiles (2026-12-08): when editing, a required detail that
    // is blank ON FILE (email, phone, sex, address, PRC) isn't required, so
    // the admin can save other changes; the server applies the same rule.
    // Add User keeps every field required.
    let blankOnFile = {};
    const OPTIONAL_IF_BLANK = { email: 'email', phone: 'phone', sex: 'sex', address: 'address', prc_license_no: 'prc_license_no' };
    function applyBlankOnFile() {
        Object.keys(OPTIONAL_IF_BLANK).forEach(function (name) {
            const input = field(name);
            if (!input || name === 'prc_license_no') return; // PRC: syncRoleFields (role-dependent)
            input.required = !blankOnFile[name];
        });
    }

    function isEditMode() {
        return field('action') && field('action').value === 'update_user';
    }

    // Staff Type only for role=staff, Position / Lab Section only for
    // role=laboratory, Department only for doctors, PRC for doctors and
    // laboratory (PTR doctors only). The server clears whichever doesn't
    // apply, so a hidden value never sticks.
    function syncRoleFields() {
        if (!roleSelectEl) return;
        const role = roleSelectEl.value;
        if (staffTypeRow) staffTypeRow.hidden = role !== 'staff';
        if (labSectionRow) labSectionRow.hidden = role !== 'laboratory';
        const deptField = userForm.querySelector('.um-field-department');
        if (deptField) {
            const isDoc = role === 'doctor';
            deptField.hidden = !isDoc;
            const sel = deptField.querySelector('select');
            sel.required = isDoc;
            if (!isDoc) sel.value = '';
        }
        const codeField = userForm.querySelector('.um-field-shortcode');
        if (codeField) codeField.hidden = role !== 'doctor';
        if (licenseRow) {
            const isDoctor = role === 'doctor';
            const isLab = role === 'laboratory';
            licenseRow.hidden = !(isDoctor || isLab);
            const prc = licenseRow.querySelector('[name="prc_license_no"]');
            if (prc) prc.required = (isDoctor || isLab) && !blankOnFile.prc_license_no;
            const ptr = licenseRow.querySelector('[name="ptr_no"]');
            if (ptr) ptr.closest('label').hidden = !isDoctor;
        }
    }

    // Live username preview (Add mode only). Debounced; a newer request
    // wins over an older one still in flight.
    let previewTimer = null;
    let previewSeq = 0;

    function setUsernamePreview(value, help) {
        if (!usernameEl) return;
        usernameEl.value = value || '';
        if (usernameHelp) usernameHelp.textContent = help || USERNAME_HELP;
    }

    function requestUsernamePreview() {
        if (!userForm || isEditMode()) return;
        clearTimeout(previewTimer);
        previewTimer = setTimeout(function () {
            const seq = ++previewSeq;
            postAction({
                action: 'preview_username',
                role: roleSelectEl ? roleSelectEl.value : '',
                staff_type: field('staff_type') ? field('staff_type').value : '',
                first_name: field('first_name') ? field('first_name').value : '',
                last_name: field('last_name') ? field('last_name').value : ''
            }).then(function (result) {
                if (seq !== previewSeq || isEditMode()) return;
                const d = result.data || {};
                if (d.success && d.username) {
                    setUsernamePreview(d.username, USERNAME_HELP + ' The final one is set when you save.');
                } else if (d.success) {
                    setUsernamePreview('', d.hint || USERNAME_HELP);
                } else {
                    setUsernamePreview('', d.error || USERNAME_HELP);
                }
            });
        }, 300);
    }

    if (userForm) {
        if (roleSelectEl) roleSelectEl.addEventListener('change', syncRoleFields);
        ['role', 'staff_type', 'first_name', 'last_name'].forEach(function (name) {
            const el = field(name);
            if (!el) return;
            el.addEventListener('change', requestUsernamePreview);
            if (el.tagName === 'INPUT') el.addEventListener('input', requestUsernamePreview);
        });
    }

    function showFormError(message) {
        if (!formErrorEl) return;
        formErrorEl.textContent = message;
        formErrorEl.hidden = false;
        formErrorEl.scrollIntoView({ block: 'nearest' });
    }

    function clearFormError() {
        if (!formErrorEl) return;
        formErrorEl.hidden = true;
        formErrorEl.textContent = '';
    }

    function openUserModal(mode, userId, presetRole) {
        if (!userForm) return;
        userForm.reset();
        clearFormError();
        previewSeq++;
        const u = (mode === 'edit' && userId) ? usersById[userId] : null;
        if (mode === 'edit' && !u) {
            showToast('That user is not on this page any more. Refresh and try again.', true);
            return;
        }
        blankOnFile = {};
        if (u) {
            Object.keys(OPTIONAL_IF_BLANK).forEach(function (name) {
                blankOnFile[name] = String(u[OPTIONAL_IF_BLANK[name]] || '').trim() === '';
            });
        }
        applyBlankOnFile();

        if (u) {
            userModalTitle.textContent = 'Edit User';
            userModalSubmitBtn.textContent = 'Save Changes';
            field('action').value = 'update_user';
            field('first_name').value = u.first_name || '';
            field('middle_name').value = u.middle_name || '';
            field('last_name').value = u.last_name || '';
            field('email').value = u.email || '';
            field('phone').value = u.phone || '';
            field('role').value = u.role;
            field('department_id').value = u.department_id || '';
            field('staff_type').value = u.staff_type || 'front_desk';
            field('lab_section_id').value = u.lab_section_id || '';
            field('lab_position').value = u.lab_position || 'medtech';
            field('prc_license_no').value = u.prc_license_no || '';
            field('short_code').value = u.short_code || '';
            field('ptr_no').value = u.ptr_no || '';
            field('sex').value = u.sex || '';
            field('birthdate').value = u.birthdate || '';
            field('address').value = u.address || '';
            setUsernamePreview(u.username || '', 'The username can’t be changed.');
            if (passwordNote) passwordNote.hidden = true;
        } else {
            userModalTitle.textContent = 'Add User';
            userModalSubmitBtn.textContent = 'Create User';
            field('action').value = 'create_user';
            if (presetRole && roleSelectEl && roleSelectEl.querySelector('option[value="' + presetRole + '"]')) {
                roleSelectEl.value = presetRole;
            }
            setUsernamePreview('', USERNAME_HELP);
            if (passwordNote) passwordNote.hidden = false;
        }
        field('user_id').value = u ? userId : '';
        syncRoleFields();
        openModal(userModal);
        if (!u) requestUsernamePreview();
    }

    const addUserBtn = document.getElementById('umAddUserBtn');
    if (addUserBtn) addUserBtn.addEventListener('click', function () { openUserModal('add', null); });

    if (userForm) {
        userForm.addEventListener('submit', function (e) {
            e.preventDefault();
            clearFormError();
            if (!userForm.checkValidity()) {
                userForm.reportValidity();
                return;
            }
            const editing = isEditMode();
            const originalLabel = userModalSubmitBtn.textContent;
            userModalSubmitBtn.disabled = true;
            userModalSubmitBtn.textContent = editing ? 'Saving…' : 'Creating…';

            const params = {};
            new FormData(userForm).forEach(function (value, key) { params[key] = value; });

            postAction(params).then(function (result) {
                userModalSubmitBtn.disabled = false;
                userModalSubmitBtn.textContent = originalLabel;
                const d = result.data || {};
                if (!d.success) {
                    showFormError(d.error || 'Something went wrong. Please try again.');
                    // Mark each field the server named (form-validate.js, 2026-12-12).
                    if (d.fields && window.FormValidate && FormValidate.showErrors) FormValidate.showErrors(d.fields);
                    return;
                }
                closeModal(userModal);
                if (editing) {
                    queueToastAndReload(d.message || 'Changes saved.');
                } else {
                    showCredentials('created', d);
                }
            });
        });
    }

    /* ================== One-time login details pop-up ================== */
    // Filled with textContent only. The password lives in this pop-up (and
    // the print slip) until Done, which clears both and reloads.

    let credData = null;

    function showCredentials(kind, d) {
        credData = {
            kind: kind,
            name: d.full_name || '',
            role: d.role_label || '',
            username: d.username || '',
            password: d.temp_password || ''
        };
        document.getElementById('umCredTitle').textContent = kind === 'reset' ? 'Password reset' : 'Account created';
        document.getElementById('umCredWho').textContent = credData.name + (credData.role ? ' · ' + credData.role : '');
        document.getElementById('umCredUser').textContent = credData.username;
        document.getElementById('umCredPass').textContent = credData.password;
        const mail = document.getElementById('umCredMail');
        mail.classList.remove('um-cred-mail-ok', 'um-cred-mail-warn');
        if (d.emailed) {
            mail.textContent = 'The username and temporary password were also emailed to ' + d.email + '.';
            mail.classList.add('um-cred-mail-ok');
        } else if (d.email) {
            mail.textContent = 'The email to ' + d.email + ' could not be sent. Give the details to the user directly.';
            mail.classList.add('um-cred-mail-warn');
        } else {
            mail.textContent = 'This user has no email address, so nothing was emailed. Give the details to the user directly.';
            mail.classList.add('um-cred-mail-warn');
        }
        openModal(credModal);
        const done = document.getElementById('umCredDone');
        if (done) setTimeout(function () { done.focus(); }, 40);
    }

    function credText() {
        if (!credData) return '';
        return 'GabayMed sign-in details\n'
            + 'Name: ' + credData.name + '\n'
            + 'Username: ' + credData.username + '\n'
            + 'Temporary password: ' + credData.password + '\n'
            + (loginUrl ? 'Sign in at: ' + loginUrl + '\n' : '')
            + 'You will be asked to choose your own password when you sign in.';
    }

    function fallbackCopy(text) {
        const ta = document.createElement('textarea');
        ta.value = text;
        ta.setAttribute('readonly', '');
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        credModal.appendChild(ta);
        ta.select();
        let ok = false;
        try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
        ta.remove();
        return ok;
    }

    const credCopy = document.getElementById('umCredCopy');
    if (credCopy) credCopy.addEventListener('click', function () {
        const text = credText();
        const done = function () { showToast('Sign-in details copied.'); };
        const fail = function () {
            if (fallbackCopy(text)) done();
            else showToast('Could not copy automatically. Select the details and copy them by hand.', true);
        };
        if (navigator.clipboard && window.isSecureContext) navigator.clipboard.writeText(text).then(done, fail);
        else fail();
    });

    const slip = document.getElementById('umSlip');

    function fillSlip(data) {
        if (!slip) return;
        const set = function (key, value) {
            const cell = slip.querySelector('[data-slip="' + key + '"]');
            if (cell) cell.textContent = value;
        };
        set('name', data ? data.name : '');
        set('role', data ? data.role : '');
        set('user', data ? data.username : '');
        set('pass', data ? data.password : '');
        set('date', data ? new Date().toLocaleString('en-PH', { dateStyle: 'long', timeStyle: 'short' }) : '');
        set('url', data ? loginUrl : '');
    }

    const credPrint = document.getElementById('umCredPrint');
    if (credPrint) credPrint.addEventListener('click', function () {
        if (!credData) return;
        fillSlip(credData);
        // The details panel may be open under this pop-up; its print rule
        // (admin-list.css) would print the panel instead of the slip.
        panelWasOpen = document.body.classList.contains('al-panel-open');
        document.body.classList.remove('al-panel-open');
        document.body.classList.add('um-print-slip');
        window.print();
    });
    let panelWasOpen = false;
    window.addEventListener('afterprint', function () {
        if (document.body.classList.contains('um-print-slip')) {
            document.body.classList.remove('um-print-slip');
            if (panelWasOpen) document.body.classList.add('al-panel-open');
            panelWasOpen = false;
            fillSlip(null);
        }
    });

    const credDone = document.getElementById('umCredDone');
    if (credDone) credDone.addEventListener('click', function () {
        const kind = credData ? credData.kind : 'created';
        credData = null;
        fillSlip(null);
        document.getElementById('umCredUser').textContent = '';
        document.getElementById('umCredPass').textContent = '';
        closeModal(credModal);
        queueToastAndReload(kind === 'reset' ? 'Password reset.' : 'User created.');
    });

    /* ===================== Confirmation pop-ups (shared) =================== */

    const confirmModals = {
        reset: document.getElementById('umResetPasswordModal'),
        status: document.getElementById('umSetStatusModal'),
        'toggle-active': document.getElementById('umDeactivateModal'),
        archive: document.getElementById('umArchiveModal'),
        restore: document.getElementById('umRestoreModal')
    };

    let confirmTargetUserId = null;
    let confirmTargetStatusValue = null;

    // A user from this page, or (panel opened some other way) a minimal one
    // built from the panel's data so the confirm pop-up can still name them.
    function userFor(userId, panelData) {
        if (usersById[userId]) return usersById[userId];
        if (!panelData) return null;
        const name = panelData.title || 'This user';
        const parts = name.trim().split(/\s+/);
        return {
            full_name: name,
            role_label: panelData.subtitle || '',
            department_name: '',
            initials: ((parts[0] || '').charAt(0) + (parts.length > 1 ? parts[parts.length - 1].charAt(0) : '')).toUpperCase(),
            is_active: 1
        };
    }

    function openConfirmModal(type, userId, statusValue, panelData) {
        const u = userFor(userId, panelData);
        const modal = confirmModals[type];
        if (!u || !modal) return;
        confirmTargetUserId = userId;
        confirmTargetStatusValue = statusValue || null;

        modal.querySelector('.um-confirm-user-name').textContent = u.full_name;
        const sub = [u.role_label, u.department_name && u.department_name !== 'No Department' ? u.department_name : ''].filter(Boolean).join(' · ');
        modal.querySelector('.um-confirm-user-sub').textContent = sub;
        modal.querySelector('.um-confirm-user-avatar').textContent = u.initials || '';

        if (type === 'status') {
            const label = statusLabels[statusValue] || statusValue;
            document.getElementById('umSetStatusTitle').textContent = 'Mark as ' + label;
            document.getElementById('umSetStatusCopy').textContent = 'Set this user’s status to "' + label + '"?';
        }
        if (type === 'toggle-active') {
            const willDeactivate = !!Number(u.is_active);
            document.getElementById('umDeactivateTitle').textContent = willDeactivate ? 'Deactivate User' : 'Reactivate User';
            document.getElementById('umDeactivateCopy').textContent = willDeactivate
                ? 'The account will be marked deactivated and hidden from active rosters. Continue for:'
                : 'The account will be able to sign in again. Continue for:';
            document.getElementById('umDeactivateConfirmBtn').textContent = willDeactivate ? 'Deactivate User' : 'Reactivate User';
        }
        openModal(modal);
    }

    document.querySelectorAll('[data-confirm-action]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const type = btn.getAttribute('data-confirm-action');
            if (!confirmTargetUserId || btn.disabled) return;
            const userId = confirmTargetUserId;
            let params = null;
            if (type === 'reset') params = { action: 'reset_password', user_id: userId };
            else if (type === 'status') params = { action: 'set_status', user_id: userId, status: confirmTargetStatusValue };
            else if (type === 'toggle-active') params = { action: 'toggle_active', user_id: userId };
            else if (type === 'archive') params = { action: 'archive_user', user_id: userId };
            else if (type === 'restore') params = { action: 'restore_user', user_id: userId };
            if (!params) return;

            btn.disabled = true;
            postAction(params).then(function (result) {
                btn.disabled = false;
                closeModal(confirmModals[type]);
                const d = result.data || {};
                if (!d.success) {
                    showToast(d.error || 'Something went wrong. Please try again.', true);
                    return;
                }
                if (type === 'reset') showCredentials('reset', d);
                else queueToastAndReload(d.message || 'Done.', type === 'archive');
            });
        });
    });

    /* ============================ Dispatch ============================ */

    function runAction(action, userId, extra, panelData) {
        if (!userId) return;
        if (action === 'edit') openUserModal('edit', userId);
        else if (action === 'reset') openConfirmModal('reset', userId, null, panelData);
        else if (action === 'status') openConfirmModal('status', userId, extra, panelData);
        else if (action === 'toggle-active') openConfirmModal('toggle-active', userId, null, panelData);
        else if (action === 'archive') openConfirmModal('archive', userId, null, panelData);
        else if (action === 'restore') openConfirmModal('restore', userId, null, panelData);
    }

    // Row actions cell. Its own listener so a click here never also opens
    // the details panel (admin-list.js opens it for any click in the row) -
    // except "View", which is exactly that and is left to bubble.
    document.querySelectorAll('.um-row-actions').forEach(function (cell) {
        cell.addEventListener('click', function (e) {
            const kebab = e.target.closest('.um-kebab-btn');
            if (kebab) {
                e.stopPropagation();
                const wrap = kebab.closest('.um-kebab-wrap');
                closeMenus(wrap);
                const open = wrap.classList.toggle('um-menu-open');
                kebab.setAttribute('aria-expanded', open ? 'true' : 'false');
                return;
            }
            const btn = e.target.closest('[data-um-action]');
            if (!btn) {
                e.stopPropagation();
                return;
            }
            const action = btn.getAttribute('data-um-action');
            if (action === 'view') {
                closeMenus();
                return; // bubbles to the row -> admin-list.js opens the panel
            }
            e.stopPropagation();
            closeMenus();
            const row = btn.closest('.um-row');
            runAction(action, row ? row.getAttribute('data-user-id') : null, btn.getAttribute('data-status-value'));
        });
        // Enter / Space on a button in the cell must not open the panel.
        cell.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' || e.key === ' ') e.stopPropagation();
        });
    });

    // Buttons in the details panel header.
    /* ===================== Closure requests (2026-12-06) ===================== */
    // ?view=closures: the panel's "Approve & close account" / "Reject"
    // buttons. Approve archives the login (um_archive_user on the server);
    // Reject needs a reason. The patient is emailed either way.
    const closureApproveModal = document.getElementById('umClosureApproveModal');
    const closureRejectModal = document.getElementById('umClosureRejectModal');
    let closureRequestId = null;

    function closureError(id, message) {
        const box = document.getElementById(id);
        if (!box) return;
        box.textContent = message || '';
        box.hidden = !message;
    }

    function openClosureModal(action, id, data) {
        closureRequestId = String(id);
        const modal = action === 'closure_approve' ? closureApproveModal : closureRejectModal;
        if (!modal) return;
        modal.querySelectorAll('.um-closure-who').forEach(function (n) { n.textContent = (data && (data.patient || data.title)) || 'this patient'; });
        closureError('umClosureApproveError', '');
        closureError('umClosureRejectError', '');
        const note = document.getElementById('umClosureRejectNote');
        if (note) note.value = '';
        openModal(modal);
        if (note && action === 'closure_reject') setTimeout(function () { note.focus(); }, 40);
    }

    function sendClosureDecision(action, btn, errorId, reviewNote) {
        if (!closureRequestId) return;
        btn.disabled = true;
        postAction({ action: action, request_id: closureRequestId, review_note: reviewNote || '' }).then(function (result) {
            btn.disabled = false;
            if (!result.data || !result.data.success) {
                closureError(errorId, (result.data && result.data.error) || 'Something went wrong. Please try again.');
                return;
            }
            queueToastAndReload(result.data.message || 'Done.', action === 'closure_reject');
        });
    }

    const closureApproveBtn = document.getElementById('umClosureApproveBtn');
    if (closureApproveBtn) {
        closureApproveBtn.addEventListener('click', function () {
            sendClosureDecision('closure_approve', closureApproveBtn, 'umClosureApproveError', '');
        });
    }
    const closureRejectBtn = document.getElementById('umClosureRejectBtn');
    if (closureRejectBtn) {
        closureRejectBtn.addEventListener('click', function () {
            const note = document.getElementById('umClosureRejectNote');
            const text = note ? note.value.trim() : '';
            if (!text) {
                closureError('umClosureRejectError', 'Please give the patient a reason.');
                if (note) note.focus();
                return;
            }
            sendClosureDecision('closure_reject', closureRejectBtn, 'umClosureRejectError', text);
        });
    }

    document.addEventListener('al:action', function (e) {
        const det = e.detail || {};
        if (!det.id) return;
        if (currentView === 'closures') {
            if (det.action === 'closure_approve' || det.action === 'closure_reject') openClosureModal(det.action, det.id, det.data);
            return;
        }
        if (currentView === 'archived' && det.action !== 'restore') return;
        runAction(det.action, String(det.id), null, det.data);
    });

    /* ============================ Deep links ============================ */
    // Dashboard Quick Actions: ?tab=doctors&action=add or ?role=doctor&action=add
    // opens Add User with that role picked.
    (function handleQueryParams() {
        const params = new URLSearchParams(window.location.search);
        if (params.get('action') !== 'add' || currentView !== 'active') return;
        const roleMap = { patients: 'patient', doctors: 'doctor', pharmacists: 'pharmacist', administrators: 'admin', staff: 'staff', laboratory: 'laboratory' };
        const role = params.get('role') || roleMap[params.get('tab')] || '';
        openUserModal('add', null, role);
    })();
})();

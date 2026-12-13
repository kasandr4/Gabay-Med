/**
 * Profile Page — Edit / Cancel / Save (AJAX)
 * Handles toggling the Personal Information + Address fields between
 * read-only and editable states, and submits changes via fetch().
 */
(function () {
    'use strict';

    const form       = document.getElementById('profileForm');
    const editBtn    = document.getElementById('editBtn');
    const saveBtn    = document.getElementById('saveBtn');
    const cancelBtn  = document.getElementById('cancelBtn');
    const toast      = document.getElementById('profileToast');

    const profileAvatar     = document.getElementById('profileAvatar');
    const profileFullName   = document.getElementById('profileFullName');
    const profileHeaderAddr = document.getElementById('profileHeaderAddress');

    if (!form) return;

    // All editable fields, including the address textarea (linked via form="profileForm")
    const editableFields = [
        document.getElementById('first_name'),
        document.getElementById('middle_name'),
        document.getElementById('last_name'),
        document.getElementById('birthdate'),
        // Email is locked (2026-10-16): shown, never edited here.
        document.getElementById('phone_number'),
        document.getElementById('sex'),
        document.getElementById('address'),
        document.getElementById('blood_type'),
        document.getElementById('civil_status'),
        document.getElementById('emergency_contact_name'),
        document.getElementById('emergency_contact_number'),
    ].filter(Boolean);

    // Address (2026-09-30): shown as text while viewing; the PSGC picker
    // (assets/js/address-picker.js) while editing. It is only sent when the
    // patient actually changed something in it, so an untouched address -
    // including an older typed one - is kept exactly as it is.
    const addressDisplay = document.getElementById('addressDisplay');
    const addressDisplayText = document.getElementById('addressDisplayText');
    const addressEditor = document.getElementById('addressEditor');
    let addressTouched = false;
    let unrequired = []; // picker boxes Save stopped requiring (see below)
    function touchAddress() {
        addressTouched = true;
        // Editing the address after a Save: its boxes are required again.
        unrequired.forEach(function (el) { el.required = true; });
        unrequired = [];
    }
    if (addressEditor) {
        ['input', 'change'].forEach(function (evt) {
            // The picker fills itself in without firing events, so any
            // input/change here is the patient's own edit.
            addressEditor.addEventListener(evt, touchAddress);
        });
        // Filled from the patient's location / a search (location-finder.js).
        addressEditor.addEventListener('gabay:address-filled', touchAddress);
    }

    // Snapshot of original values, used to restore on Cancel
    let originalValues = captureValues();

    function captureValues() {
        const snapshot = {};
        editableFields.forEach(field => {
            snapshot[field.name] = field.value;
        });
        return snapshot;
    }

    function restoreValues(snapshot) {
        editableFields.forEach(field => {
            if (snapshot.hasOwnProperty(field.name)) {
                field.value = snapshot[field.name];
            }
        });
    }

    function enterEditMode() {
        originalValues = captureValues();

        editableFields.forEach(field => field.disabled = false);
        form.classList.add('profile-form--editing');
        if (addressEditor) {
            addressEditor.hidden = false;
            addressDisplay.hidden = true;
        }

        editBtn.hidden = true;
        saveBtn.hidden = false;
        cancelBtn.hidden = false;

        // Focus the first field for convenience
        editableFields[0] && editableFields[0].focus();
    }

    function exitEditMode() {
        editableFields.forEach(field => field.disabled = true);
        form.classList.remove('profile-form--editing');
        if (addressEditor) {
            addressEditor.hidden = true;
            addressDisplay.hidden = false;
        }

        editBtn.hidden = false;
        saveBtn.hidden = true;
        cancelBtn.hidden = true;
    }

    function showToast(message, isError) {
        toast.textContent = message;
        toast.classList.toggle('error', !!isError);
        toast.classList.add('show');

        clearTimeout(showToast._timer);
        showToast._timer = setTimeout(() => {
            toast.classList.remove('show');
        }, 3500);
    }

    function setSaving(isSaving) {
        saveBtn.disabled = isSaving;
        saveBtn.textContent = isSaving ? 'Saving…' : 'Save Changes';
    }

    function updateHeaderDisplay(data) {
        // Not over the profile photo (2026-12-05): only the initials avatar changes.
        if (profileAvatar && !profileAvatar.querySelector('img')) profileAvatar.textContent = data.initials || '';
        if (profileFullName)   profileFullName.textContent = data.full_name || '';
        if (profileHeaderAddr) {
            const addr = (data.address || '').trim();
            profileHeaderAddr.innerHTML = addr === ''
                ? '<span class="empty">Not provided</span>'
                : addr;
        }
        if (addressDisplayText) {
            const addr = (data.address || '').trim();
            addressDisplayText.innerHTML = addr === '' ? '<span class="empty">Not provided</span>' : addr;
        }
    }

    // ─── Event: Edit Profile ────────────────────────────────────────────────
    editBtn.addEventListener('click', enterEditMode);

    // ─── Event: Cancel ──────────────────────────────────────────────────────
    cancelBtn.addEventListener('click', function () {
        if (addressTouched) {
            // The picker has no "undo" - reload to show the saved address.
            window.location.reload();
            return;
        }
        restoreValues(originalValues);
        exitEditMode();
    });

    // ─── Untouched address: don't let the picker block Save (2026-12-09) ──
    // An address typed before the picker existed has no region / city /
    // barangay parts, so the picker's required boxes are empty and the
    // browser refused to submit at all - the patient couldn't save ANY
    // change. An untouched address isn't sent (see the submit handler) and
    // the server keeps the one on file, so its boxes needn't be filled.
    // Click runs before the browser's check (Enter in a field "clicks" Save
    // too). Once the patient edits the address it is checked as usual; an
    // account with no address at all still has to fill it in.
    const hasSavedAddress = !!(addressDisplayText && !addressDisplayText.querySelector('.empty') && addressDisplayText.textContent.trim() !== '');
    saveBtn.addEventListener('click', function () {
        if (!addressEditor || addressTouched || !hasSavedAddress) return;
        document.querySelectorAll('#addressEditor [required]').forEach(function (el) {
            el.required = false;
            unrequired.push(el);
        });
    });

    // ─── Event: Save Changes (AJAX submit) ─────────────────────────────────
    form.addEventListener('submit', function (e) {
        e.preventDefault();

        setSaving(true);

        const formData = new FormData(form);
        formData.append('action', 'update_profile');
        if (!addressTouched) {
            ['address_street', 'address_barangay', 'address_city', 'address_province', 'address_region',
             'address_postal_code', 'address_psgc_code', 'address_region_code', 'address_province_code',
             'address_city_code', 'address_barangay_code'].forEach(function (k) { formData.delete(k); });
        }

        fetch(window.location.href, {
            method: 'POST',
            body: formData,
            headers: {
                'X-Requested-With': 'XMLHttpRequest'
            }
        })
            .then(response => {
                return response.text().then(text => {
                    if (!response.ok) {
                        throw new Error('Server returned ' + response.status + ': ' + text.slice(0, 300));
                    }
                    try {
                        return JSON.parse(text);
                    } catch (parseErr) {
                        console.error('Raw server response (not valid JSON):', text);
                        throw new Error('Unexpected server response: ' + text.slice(0, 300));
                    }
                });
            })
            .then(result => {
                if (result.success) {
                    showToast(result.message || 'Profile updated successfully.', false);
                    addressTouched = false;
                    updateHeaderDisplay(result.data || {});
                    exitEditMode();
                } else {
                    showToast(result.message || 'Unable to save changes. Please check your input.', true);
                    // Mark each field the server rejected (form-validate.js, 2026-12-12).
                    if (window.FormValidate && FormValidate.showErrors && result.field_errors) {
                        FormValidate.showErrors(result.field_errors);
                    }
                }
            })
            .catch(err => {
                console.error('Profile save error:', err);
                showToast(err.message || 'Something went wrong. Please try again.', true);
            })
            .finally(() => {
                setSaving(false);
            });
    });

})();
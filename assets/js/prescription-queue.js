// assets/js/prescription-queue.js
// Dispense Medicines (staff/prescription-queue.php, 2026-10-15 redesign).
//   * instant search of the waiting list (name / reference no.); a full
//     reference no. that isn't waiting asks the page why
//   * QR scan with the camera (assets/js/html5-qrcode.min.js) - or a USB
//     scanner, which simply types into the search box
//   * "pcs to give" shows boxes + pcs as you type (includes/pack_units.php)
//   * Release / Mark Out of Stock / Mark Not Available post to
//     staff/dispense-actions.php, which re-verifies everything server-side.
(function () {
    'use strict';
    var D = window.dmData || {};
    var $ = function (id) { return document.getElementById(id); };
    var REF_RE = /^GMC?-\d{4}-\d{6}-[0-9A-Z]{4}$/i;

    // ---- toast (survives the reload after an action) -----------------------
    function toast(msg) {
        var t = $('dmToast');
        if (!t) return;
        t.textContent = msg;
        t.hidden = false;
        setTimeout(function () { t.hidden = true; }, 4200);
    }
    try {
        var saved = sessionStorage.getItem('dm_toast');
        if (saved) { sessionStorage.removeItem('dm_toast'); toast(saved); }
    } catch (e) { /* storage off */ }
    function reloadWith(msg, url) {
        try { sessionStorage.setItem('dm_toast', msg); } catch (e) { /* storage off */ }
        location.href = url;
    }

    function post(fields) {
        fields.csrf_token = D.csrf;
        return fetch('dispense-actions.php', { method: 'POST', credentials: 'same-origin', body: new URLSearchParams(fields) })
            .then(function (r) { return r.json().catch(function () { return { success: false, error: 'Something went wrong. Please try again.' }; }); });
    }

    // ---- boxes / pcs (strips removed 2026-12-03) ----------------------------------------------
    function word(n, label) {
        var w = String(label).toLowerCase();
        if (n === 1) return w;
        return /(x|s|ch|sh)$/.test(w) ? w + 'es' : w + 's';
    }
    function breakdown(pcs, p) {
        var parts = [], rest = pcs;
        if (p.box) { var b = Math.floor(rest / p.box); rest -= b * p.box; if (b) parts.push(b + ' ' + word(b, p.box_label)); }
        if (rest || !parts.length) parts.push(rest + ' ' + (/^pcs$/i.test(p.unit) || rest === 1 ? gmUnitLabel(p.unit) : p.unit + 's'));
        return parts.join(' + ');
    }
    // Blind counts (2026-12-06): the page carries no stock number, so the
    // box only checks for a whole number of 1 or more. More than is in stock
    // is refused by dispense-actions.php, with a message that has no number.
    var inputs = Array.prototype.slice.call(document.querySelectorAll('.dm-pcs'));
    function showPack(input) {
        var out = input.parentNode.querySelector('.dm-pack-out');
        var p = JSON.parse(input.dataset.pack || '{}');
        var n = parseInt(input.value, 10);
        input.classList.toggle('is-bad', !isNaN(n) && n < 1);
        if (isNaN(n) || n < 1) { out.textContent = gmUnitLabel(p.unit || 'PCS'); return; }
        out.textContent = p.box ? '= ' + breakdown(n, p) : gmUnitLabel(p.unit || 'PCS');
    }
    inputs.forEach(function (i) { i.addEventListener('input', function () { showPack(i); }); showPack(i); });

    // ---- Release ---------------------------------------------------------------
    var release = $('dmRelease'), err = $('dmErr');
    if (release && D.group) {
        release.addEventListener('click', function () {
            err.hidden = true;
            var g = D.group, items = [], bad = null;
            inputs.forEach(function (i) {
                var n = parseInt(i.value, 10);
                if (isNaN(n) || n < 1 || String(n) !== String(i.value).trim()) { bad = bad || i; return; }
                var it = { medicine_id: parseInt(i.dataset.medicine, 10), pieces: n };
                it[g.type === 'discharge' ? 'discharge_medication_id' : 'prescription_id'] = parseInt(i.dataset.line, 10);
                items.push(it);
            });
            if (bad) {
                err.textContent = 'Enter how many pcs you are handing over for every medicine — a whole number of 1 or more.';
                err.hidden = false;
                bad.focus();
                return;
            }
            release.disabled = true;
            var label = release.textContent;
            release.textContent = 'Releasing…';
            var fields = g.type === 'discharge'
                ? { action: 'dispense_confinement_medications', confinement_id: g.confinement_id, reference_number: g.reference, items: JSON.stringify(items) }
                : { action: 'dispense_prescription', appointment_id: g.appointment_id, consultation_id: g.consultation_id, reference_number: g.reference, items: JSON.stringify(items) };
            post(fields).then(function (d) {
                if (d.success) {
                    reloadWith('Released ' + items.length + ' medicine' + (items.length === 1 ? '' : 's') + ' to ' + g.patient + '.', D.next);
                } else {
                    err.textContent = d.error || 'Could not release. Please try again.';
                    err.hidden = false;
                    release.disabled = false;
                    release.textContent = label;
                }
            }).catch(function () {
                err.textContent = 'Could not reach the server. Please try again.';
                err.hidden = false;
                release.disabled = false;
                release.textContent = label;
            });
        });
    }

    // ---- Mark Out of Stock / Not Available -----------------------------------
    var modal = $('dmModal'), mTitle = $('dmModalTitle'), mText = $('dmModalText'), mErr = $('dmModalErr'), mOk = $('dmModalOk'), target = null;
    function closeModal() { modal.hidden = true; target = null; }
    document.querySelectorAll('.dm-mark').forEach(function (b) {
        b.addEventListener('click', function () {
            target = b;
            var out = b.dataset.mark === 'out';
            mTitle.textContent = 'Mark ' + b.dataset.name + ' as ' + (out ? 'Out of Stock' : 'Not Available') + '?';
            mText.textContent = out
                ? 'There is none left to give. This closes just this medicine — the patient sees “Out of Stock”, gets a notice to buy it outside, and the other medicines can be released now. It is recorded in the audit trail.'
                : 'This medicine isn’t in the pharmacy catalog, so it can’t be given here. This closes just this medicine — the patient sees “Not Available”, and the other medicines can be released now. The pharmacist is told.';
            mOk.textContent = out ? 'Mark Out of Stock' : 'Mark Not Available';
            mOk.disabled = false;
            mErr.hidden = true;
            modal.hidden = false;
            mOk.focus();
        });
    });
    if (modal) {
        $('dmModalCancel').addEventListener('click', closeModal);
        modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !modal.hidden) closeModal(); });
        mOk.addEventListener('click', function () {
            if (!target || !D.group) return;
            var g = D.group, line = parseInt(target.dataset.line, 10), out = target.dataset.mark === 'out', fields;
            if (out) {
                fields = { action: 'mark_out_of_stock', kind: g.type === 'discharge' ? 'discharge' : 'prescription', reference_number: g.reference, line_id: line, visit_id: g.type === 'discharge' ? g.confinement_id : g.appointment_id };
            } else if (g.type === 'discharge') {
                fields = { action: 'void_confinement_medication_line', confinement_id: g.confinement_id, reference_number: g.reference, discharge_medication_id: line };
            } else {
                fields = { action: 'void_prescription_line', appointment_id: g.appointment_id, reference_number: g.reference, prescription_id: line };
            }
            mOk.disabled = true;
            post(fields).then(function (d) {
                if (d.success) {
                    reloadWith(target.dataset.name + ' marked ' + (out ? 'Out of Stock' : 'Not Available') + '.', D.here);
                } else {
                    mErr.textContent = d.error || 'Could not save. Please try again.';
                    mErr.hidden = false;
                    mOk.disabled = false;
                }
            }).catch(function () {
                mErr.textContent = 'Could not reach the server. Please try again.';
                mErr.hidden = false;
                mOk.disabled = false;
            });
        });
    }

    // ---- search the waiting list ---------------------------------------------
    var search = $('dmSearch'), items = Array.prototype.slice.call(document.querySelectorAll('.dm-it')), why = $('dmWhy'), noMatch = $('dmNoMatch');
    var whyTimer = null;
    function filter() {
        if (!search) return;
        var q = search.value.trim().toLowerCase(), shown = 0;
        items.forEach(function (a) {
            var ok = q === '' || a.dataset.search.indexOf(q) !== -1;
            a.hidden = !ok;
            if (ok) shown++;
            var u = new URL(a.href);
            if (q) { u.searchParams.set('q', search.value.trim()); } else { u.searchParams.delete('q'); }
            a.href = u.toString();
        });
        if (noMatch) noMatch.hidden = shown > 0 || q === '';
        why.hidden = true;
        clearTimeout(whyTimer);
        if (REF_RE.test(search.value.trim()) && shown === 0) {
            whyTimer = setTimeout(function () {
                fetch('prescription-queue.php?why=' + encodeURIComponent(search.value.trim()), { credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (d) { why.textContent = d.message; why.hidden = false; if (noMatch) noMatch.hidden = true; })
                    .catch(function () { /* leave "no match" */ });
            }, 250);
        }
        return shown;
    }
    if (search) {
        search.addEventListener('input', filter);
        // Enter (a USB scanner ends with Enter): open the only / first match.
        $('dmSearchForm').addEventListener('submit', function (e) {
            e.preventDefault();
            var first = items.filter(function (a) { return !a.hidden; })[0];
            if (filter() && first) location.href = first.href;
        });
        if (search.value) filter();
    }

    // ---- camera QR scan --------------------------------------------------------
    var scanBtn = $('dmScanBtn'), scanBox = $('dmScan'), cam = null;
    function stopCam() {
        if (cam) { try { cam.stop().catch(function () {}); } catch (e) { /* not started */ } cam = null; }
        if (scanBox) scanBox.hidden = true;
    }
    if (scanBtn) {
        scanBtn.addEventListener('click', function () {
            if (cam) { stopCam(); return; }
            if (!window.Html5Qrcode) { toast('The camera scanner could not load. Type the reference no. instead.'); return; }
            scanBox.hidden = false;
            cam = new window.Html5Qrcode('dmCamView', { verbose: false });
            cam.start({ facingMode: 'environment' }, { fps: 10, qrbox: { width: 200, height: 200 } }, function (text) {
                stopCam();
                search.value = String(text).trim();
                var n = filter();
                var first = items.filter(function (a) { return !a.hidden; })[0];
                if (n === 1 && first) location.href = first.href;
            }, function () { /* keep looking */ }).catch(function () {
                stopCam();
                toast('No camera, or camera access was blocked. Type the reference no. instead.');
            });
        });
        $('dmScanStop').addEventListener('click', stopCam);
    }

    // ---- Released today search -------------------------------------------------
    var hs = $('dmHistSearch');
    if (hs) {
        hs.addEventListener('input', function () {
            var q = hs.value.trim().toLowerCase();
            document.querySelectorAll('#dmHist tbody tr').forEach(function (tr) { tr.hidden = q !== '' && tr.dataset.search.indexOf(q) === -1; });
        });
    }
})();

// 'PCS' is SHOWN as 'pcs' (2026-12-06; PHP twin: includes/unit_label.php).
// Display only - values sent back to the server are never passed through it.
function gmUnitLabel(u) {
    var s = String(u == null ? '' : u).trim();
    return /^(pcs|piece)$/i.test(s) ? 'pcs' : s;
}

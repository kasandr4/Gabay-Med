/* assets/js/admission.js
   Patient Admission (staff/check-in.php), 2026-10-16:
   - "Scan QR": reads the patient's QR with the camera (html5-qrcode) and
     opens that reference number. A USB scanner needs nothing - it types
     into the search box and presses Enter.
   - Quick filter on each list (data-adm-filter="#tableId"). */
(function () {
    'use strict';
    var $ = function (id) { return document.getElementById(id); };

    // ---- camera QR ----
    var btn = $('admScanBtn'), box = $('admCam'), cam = null;
    function stop() {
        if (cam) { try { cam.stop().catch(function () {}); } catch (e) { /* not started */ } cam = null; }
        if (box) box.hidden = true;
        if (btn) btn.classList.remove('is-on');
    }
    if (btn) {
        btn.addEventListener('click', function () {
            if (cam) { stop(); return; }
            if (!window.Html5Qrcode) { alertBox('The camera scanner could not load. Type the reference number instead.'); return; }
            box.hidden = false;
            btn.classList.add('is-on');
            cam = new window.Html5Qrcode('admCamView', { verbose: false });
            cam.start({ facingMode: 'environment' }, { fps: 10, qrbox: { width: 200, height: 200 } }, function (text) {
                stop();
                window.location.href = 'check-in.php?reference_number=' + encodeURIComponent(String(text).trim());
            }, function () { /* keep looking */ }).catch(function () {
                stop();
                alertBox('No camera, or camera access was blocked. Type the reference number or use a USB scanner instead.');
            });
        });
        $('admCamStop').addEventListener('click', stop);
    }
    function alertBox(msg) {
        var hint = document.querySelector('.adm-lookup .form-hint');
        if (hint) { hint.textContent = msg; hint.style.color = 'var(--red)'; }
    }

    // ---- list filters ----
    Array.prototype.forEach.call(document.querySelectorAll('[data-adm-filter]'), function (input) {
        var table = document.querySelector(input.getAttribute('data-adm-filter'));
        if (!table) { input.hidden = true; return; }
        var rows = Array.prototype.slice.call(table.tBodies[0].rows);
        var none = document.createElement('tr');
        none.className = 'adm-nomatch';
        none.hidden = true;
        none.innerHTML = '<td colspan="' + table.tHead.rows[0].cells.length + '">No one matches.</td>';
        table.tBodies[0].appendChild(none);
        input.addEventListener('input', function () {
            var words = input.value.toLowerCase().trim().split(/\s+/).filter(Boolean), shown = 0;
            rows.forEach(function (tr) {
                var t = tr.textContent.toLowerCase();
                var ok = words.every(function (w) { return t.indexOf(w) !== -1; });
                tr.hidden = !ok; if (ok) shown++;
            });
            none.hidden = shown !== 0;
        });
    });
})();
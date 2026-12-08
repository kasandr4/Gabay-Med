// assets/js/lab-picker.js
// OMCDH LF-001 (2026-12-08): shared by the two lab order forms
// (doctor/consultation.php via consultation.js, doctor/confinement-record.php
// via confinement-record.js).
//
//   GabayLabPicker.label(name)  "CBC · ₱350 · Every Tue & Fri · fasting"
//                               for the Test dropdown. The option VALUE stays
//                               the plain test name (the server and
//                               diagnosis-suggest.js match on it).
//   GabayLabPicker.bind(list)   watches a list of labTestName[] selects and
//                               keeps the block from lab_picker_extras_html()
//                               (includes/lab_catalog.php) up to date:
//                               Fasting / Non-fasting shown and required only
//                               while a selected test requires fasting, and
//                               the total, information only (not a bill).
//
// Data: window.labTestInfo = { "test name": {price, amount, days, fasting} }.
(function () {
    "use strict";

    function info(name) {
        return (window.labTestInfo || {})[name] || null;
    }

    function label(name) {
        var i = info(name);
        if (!i) return name;
        var parts = [name];
        if (i.price) parts.push(i.price);
        if (i.days) parts.push(i.days);
        if (i.fasting) parts.push("fasting");
        return parts.join(" · ");
    }

    function peso(n) {
        var fixed = Math.round(n * 100) / 100;
        var whole = Math.floor(fixed);
        var cents = Math.round((fixed - whole) * 100);
        return "₱" + whole.toLocaleString("en-US") + (cents ? "." + (cents < 10 ? "0" : "") + cents : "");
    }

    function bind(list) {
        if (!list) return;
        var scope = list.closest("section, form, .card") || list.parentNode;
        var fastBlock = scope.querySelector("[data-lab-fasting]");
        var totalEl = scope.querySelector("[data-lab-total]");

        function update() {
            var names = Array.prototype.map.call(
                list.querySelectorAll('select[name="labTestName[]"]'),
                function (s) { return s.value; }
            ).filter(Boolean);

            if (fastBlock) {
                var needs = names.some(function (n) { var i = info(n); return i && i.fasting; });
                fastBlock.hidden = !needs;
                Array.prototype.forEach.call(fastBlock.querySelectorAll('input[name="labFasting"]'), function (r) {
                    r.required = needs;
                    r.disabled = !needs; // not sent when no test needs it
                });
            }

            if (totalEl) {
                var sum = 0, priced = 0, unpriced = 0;
                names.forEach(function (n) {
                    var i = info(n);
                    if (i && i.amount !== null && i.amount !== undefined) { sum += i.amount; priced++; }
                    else unpriced++;
                });
                totalEl.hidden = priced === 0;
                totalEl.textContent = priced === 0 ? "" :
                    "Estimated total: " + peso(sum) +
                    (unpriced ? " (+ " + unpriced + " test" + (unpriced === 1 ? "" : "s") + " without a listed price)" : "") +
                    " — for information only, not a bill.";
            }
        }

        list.addEventListener("change", update);
        if (window.MutationObserver) {
            new MutationObserver(update).observe(list, { childList: true, subtree: true });
        }
        update();
        followDiagnosis(scope.querySelector("[data-lab-follow-dx]"));
    }

    // Admitting diagnosis / complaints on the consultation form: the chosen
    // diagnoses (diagnosis-suggest.js chips, diagnosis_names[]), else the
    // chief complaint - kept in step until the doctor types in the box.
    // Left blank, the server fills it in the same way.
    function followDiagnosis(input) {
        if (!input) return;
        var form = input.form || document;
        var chips = document.getElementById("dxChips");
        var cc = document.getElementById("chief_complaint");
        var edited = false;

        function current() {
            var names = Array.prototype.map.call(
                form.querySelectorAll('input[name="diagnosis_names[]"]'),
                function (i) { return i.value.trim(); }
            ).filter(Boolean);
            names = names.filter(function (n, k) { return names.indexOf(n) === k; });
            var text = names.length ? names.join("; ") : (cc ? cc.value.trim().replace(/\s+/g, " ") : "");
            return text.slice(0, 255);
        }
        function refresh() {
            if (!edited) input.value = current();
        }
        input.addEventListener("input", function () {
            // Emptying the box hands it back to the diagnosis / complaint.
            edited = input.value.trim() !== "";
            if (!edited) refresh();
        });
        if (cc) cc.addEventListener("input", refresh);
        if (chips && window.MutationObserver) {
            new MutationObserver(refresh).observe(chips, { childList: true, subtree: true });
        }
        refresh();
    }

    window.GabayLabPicker = { label: label, bind: bind, info: info };
})();

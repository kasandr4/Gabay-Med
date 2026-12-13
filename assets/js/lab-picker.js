// assets/js/lab-picker.js
// OMCDH LF-001 (2026-12-08): shared by the two lab order forms
// (doctor/consultation.php via consultation.js, doctor/confinement-record.php
// via confinement-record.js).
//
//   GabayLabPicker.label(name)  "CBC · ₱350 · Every Tue & Fri · fasting"
//                               for the Test dropdown. The option VALUE stays
//                               the plain test name (the server and
//                               diagnosis-suggest.js match on it).
//   GabayLabPicker.optionsHtml(names, esc)
//                               the Test dropdown's options: in-house tests
//                               first, then the group "Referred out (done
//                               outside OMCDH)" (2026-12-10).
//   GabayLabPicker.bind(list)   watches a list of labTestName[] selects and
//                               keeps the block from lab_picker_extras_html()
//                               (includes/lab_catalog.php) up to date:
//                               Fasting / Non-fasting shown and required only
//                               while a selected test requires fasting, the
//                               total (information only, not a bill), and a
//                               "Referred out · <where>" badge under a chosen
//                               referred-out test.
//   GabayLabPicker.summary(names)
//                               {total, inHouse, referred: [{name, where}]}
//                               for the "will be sent to the laboratory" line.
//
// Data: window.labTestInfo = { "test name": {price, amount, days, fasting,
// referred, where} }.
(function () {
    "use strict";

    var REFERRED_GROUP = "Referred out (done outside OMCDH)";

    function info(name) {
        return (window.labTestInfo || {})[name] || null;
    }

    function isReferred(name) {
        var i = info(name);
        return !!(i && i.referred);
    }

    function label(name) {
        var i = info(name);
        if (!i) return name;
        var parts = [name];
        if (i.referred) parts.push("Referred out — " + (i.where || "Outside laboratory"));
        if (i.price) parts.push(i.price);
        if (i.days) parts.push(i.days);
        if (i.fasting) parts.push("fasting");
        return parts.join(" · ");
    }

    function defaultEsc(s) {
        return String(s).replace(/[&<>"']/g, function (c) {
            return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
        });
    }

    // <option>s for the Test dropdown: in-house first, referred out in their own group.
    function optionsHtml(names, esc) {
        esc = esc || defaultEsc;
        var inHouse = "", referred = "";
        (names || []).forEach(function (name) {
            var opt = '<option value="' + esc(name) + '">' + esc(label(name)) + "</option>";
            if (isReferred(name)) referred += opt; else inHouse += opt;
        });
        var html = '<option value="">Select test</option>';
        if (referred) {
            html += '<optgroup label="Done at OMCDH">' + inHouse + "</optgroup>";
            html += '<optgroup label="' + esc(REFERRED_GROUP) + '">' + referred + "</optgroup>";
        } else {
            html += inHouse;
        }
        return html;
    }

    function summary(names) {
        var out = { total: 0, inHouse: 0, referred: [] };
        (names || []).forEach(function (n) {
            if (!n) return;
            out.total++;
            var i = info(n);
            if (i && i.referred) out.referred.push({ name: n, where: i.where || "Outside laboratory" });
            else out.inHouse++;
        });
        return out;
    }

    function peso(n) {
        var fixed = Math.round(n * 100) / 100;
        var whole = Math.floor(fixed);
        var cents = Math.round((fixed - whole) * 100);
        return "₱" + whole.toLocaleString("en-US") + (cents ? "." + (cents < 10 ? "0" : "") + cents : "");
    }

    // "Referred out · Pinamalayan RHU (TB DOTS)" under a select whose test is referred out.
    function badge(select) {
        var box = select.parentNode;
        var b = box.querySelector(".lab-ref-badge");
        var i = info(select.value);
        if (!(i && i.referred)) {
            if (b) b.remove();
            return;
        }
        var where = i.where || "Outside laboratory";
        // Only touch the DOM when something changed: bind() watches the list's
        // subtree, so rewriting the badge every time would loop forever.
        if (b && b.getAttribute("data-where") === where) return;
        if (!b) {
            b = document.createElement("span");
            b.className = "lab-ref-badge";
            box.appendChild(b);
        }
        b.setAttribute("data-where", where);
        b.innerHTML = '<span class="lab-ref-tag">Referred out</span> ' + defaultEsc("done at " + where);
    }

    function bind(list) {
        if (!list) return;
        var scope = list.closest("section, form, .card") || list.parentNode;
        var fastBlock = scope.querySelector("[data-lab-fasting]");
        var totalEl = scope.querySelector("[data-lab-total]");

        function update() {
            var selects = list.querySelectorAll('select[name="labTestName[]"]');
            Array.prototype.forEach.call(selects, badge);
            var names = Array.prototype.map.call(selects, function (s) { return s.value; }).filter(Boolean);

            if (fastBlock) {
                var needs = names.some(function (n) { var i = info(n); return i && i.fasting; });
                fastBlock.hidden = !needs;
                Array.prototype.forEach.call(fastBlock.querySelectorAll('input[name="labFasting"]'), function (r) {
                    r.required = needs;
                    r.disabled = !needs; // not sent when no test needs it
                });
            }

            if (totalEl) {
                // The total is for the tests done at OMCDH (LF-001's prices).
                var sum = 0, priced = 0, unpriced = 0, referred = 0;
                names.forEach(function (n) {
                    var i = info(n);
                    if (i && i.referred) { referred++; return; }
                    if (i && i.amount !== null && i.amount !== undefined) { sum += i.amount; priced++; }
                    else unpriced++;
                });
                totalEl.hidden = priced === 0;
                totalEl.textContent = priced === 0 ? "" :
                    "Estimated total: " + peso(sum) +
                    (unpriced ? " (+ " + unpriced + " test" + (unpriced === 1 ? "" : "s") + " without a listed price)" : "") +
                    (referred ? " (referred-out tests not included)" : "") +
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

    window.GabayLabPicker = { label: label, bind: bind, info: info, optionsHtml: optionsHtml, summary: summary, isReferred: isReferred };
})();

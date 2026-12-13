// assets/js/consultation-vitals.js
// GabayMed - Chief Complaint & Vital Signs card on doctor/consultation.php
// (2026-12-07).
//
// Ranges, labels and limits come from includes/vital_ranges.php as
// window.GM_VITALS = { config, age, bpRequired, booked } so the flags here
// use exactly the numbers PHP uses. This file:
//   - shows the live Normal / Low / High ... flag under each value
//   - works out BMI from weight and height
//   - "Not taken" checkboxes: disable the input, ask for a reason
//   - lists red-flag values in the "Needs attention" bar (warning only)
//   - checks the required fields before the form is sent, with the same
//     messages consultation-process.php uses (the server checks again).

document.addEventListener("DOMContentLoaded", function () {
    var V = window.GM_VITALS;
    var card = document.getElementById("vitalsCard");
    var form = document.getElementById("consultationForm");
    if (!V || !card || !form) return;

    var cfg = V.config;
    var fields = cfg.fields;
    var band = V.age === null || V.age === undefined ? "adult" : (V.age < 6 ? "under6" : (V.age < 18 ? "under18" : "adult"));
    var isAdult = band === "adult";

    function $(id) { return document.getElementById(id); }

    function numVal(id) {
        var e = $(id);
        if (!e || e.disabled) return null;
        var raw = String(e.value).trim();
        if (raw === "") return e.validity && e.validity.badInput ? NaN : null;
        var n = Number(raw);
        return isFinite(n) ? n : NaN;
    }

    function inLimits(key, v) {
        return v >= fields[key].min && v <= fields[key].max;
    }

    function isWhole(v) { return Math.floor(v) === v; }

    function grade(key, v) {
        if (isNaN(v) || !inLimits(key, v) || (fields[key].int && !isWhole(v))) return { tone: "bad", label: "Check value", alert: false };
        var g = cfg.graded[key], c = g.cuts[band], i;
        if (v < c[0]) i = 0;
        else if (v < c[1]) i = 1;
        else if (v <= c[2]) i = 2;
        else if (v <= c[3]) i = 3;
        else i = 4;
        return { tone: g.tones[i], label: g.labels[i], alert: g.alert[i] };
    }

    function bpGrade(s, d) {
        var b = cfg.bp;
        if (isNaN(s) || isNaN(d) || !inLimits("bp_systolic", s) || !inLimits("bp_diastolic", d) || !isWhole(s) || !isWhole(d) || d >= s) {
            return { tone: "bad", label: "Check value", alert: false };
        }
        if (!isAdult) return s < b.child_low_sys ? { tone: "warn", label: "Low", alert: false } : { tone: "ok", label: "Recorded", alert: false };
        if (s >= b.very_high[0] || d >= b.very_high[1]) return { tone: "bad", label: "Very high", alert: true };
        if (s >= b.high[0] || d >= b.high[1]) return { tone: "bad", label: "High (hypertension)", alert: false };
        if (s >= b.elevated[0] || d >= b.elevated[1]) return { tone: "warn", label: "Elevated", alert: false };
        if (s < b.low[0] || d < b.low[1]) return { tone: "warn", label: "Low", alert: false };
        return { tone: "ok", label: "Normal", alert: false };
    }

    function setFlag(key, tone, label) {
        var box = card.querySelector('[data-vbox="' + key + '"]');
        var flag = $("vf_" + key);
        if (box) {
            box.classList.remove("is-ok", "is-warn", "is-bad");
            if (tone === "ok" || tone === "warn" || tone === "bad") box.classList.add("is-" + tone);
        }
        if (flag) {
            flag.className = "vflag" + (label ? " " + tone : "");
            flag.textContent = label || "";
        }
    }

    function update() {
        var alerts = [];

        ["temp_c", "pulse_rate", "resp_rate", "o2_sat"].forEach(function (key) {
            var v = numVal("v_" + key);
            if (v === null) { setFlag(key, "none", ""); return; }
            var g = grade(key, v);
            setFlag(key, g.tone, g.label);
            if (g.alert) alerts.push(fields[key].label + ": " + g.label.toLowerCase());
        });

        // Blood pressure
        var s = numVal("v_bp_systolic"), d = numVal("v_bp_diastolic");
        if (s === null && d === null) setFlag("bp", "none", "");
        else if (s === null || d === null) setFlag("bp", "warn", "Enter both numbers");
        else {
            var bg = bpGrade(s, d);
            setFlag("bp", bg.tone, bg.label);
            if (bg.alert) alerts.push("Blood pressure: very high (≥" + cfg.bp.very_high[0] + "/" + cfg.bp.very_high[1] + ")");
        }

        // Weight / height: only a "Check value" flag
        ["weight_kg", "height_cm"].forEach(function (key) {
            var v = numVal("v_" + key);
            if (v === null) setFlag(key, "none", "");
            else if (isNaN(v) || !inLimits(key, v)) setFlag(key, "bad", "Check value");
            else setFlag(key, "none", "");
        });

        // BMI (weight / height squared, 1 decimal) - same rounding as PHP
        var w = numVal("v_weight_kg"), h = numVal("v_height_cm");
        var bmiOut = $("vbmi_value"), bmiFlag = $("vf_bmi");
        if (w !== null && h !== null && !isNaN(w) && !isNaN(h) && h >= 30 && w > 0) {
            var bmi = Math.round(w / Math.pow(h / 100, 2) * 10) / 10;
            bmiOut.textContent = bmi.toFixed(1);
            if (!isAdult) {
                bmiFlag.className = "vflag none";
                bmiFlag.textContent = cfg.bmi.child;
            } else {
                var c = cfg.bmi.cuts;
                var i = bmi < c[0] ? 0 : (bmi < c[1] ? 1 : (bmi < c[2] ? 2 : 3));
                bmiFlag.className = "vflag " + cfg.bmi.tones[i];
                bmiFlag.textContent = cfg.bmi.labels[i];
            }
        } else {
            bmiOut.textContent = "—";
            bmiFlag.className = "vflag none";
            bmiFlag.textContent = "From weight and height";
        }

        var bar = $("vitalsAlert");
        bar.hidden = alerts.length === 0;
        bar.innerHTML = "";
        if (alerts.length) {
            var b = document.createElement("b");
            b.textContent = "⚠ Needs attention: ";
            bar.appendChild(b);
            bar.appendChild(document.createTextNode(alerts.join(" · ")));
        }
    }

    // ---- "Not taken" -------------------------------------------------
    function inputsFor(key) {
        return key === "bp" ? [$("v_bp_systolic"), $("v_bp_diastolic")] : [$("v_" + key)];
    }

    function syncNotTaken(cb) {
        var key = cb.getAttribute("data-nt");
        var why = card.querySelector('[data-nt-why="' + key + '"]');
        inputsFor(key).forEach(function (inp) { if (inp) inp.disabled = cb.checked; });
        if (why) {
            why.hidden = !cb.checked;
            var sel = why.querySelector("select"), other = why.querySelector("input");
            if (sel) sel.disabled = !cb.checked;
            if (other) {
                other.hidden = !(cb.checked && sel && sel.value === "other");
                other.disabled = other.hidden;
            }
        }
    }

    card.querySelectorAll("[data-nt]").forEach(function (cb) {
        syncNotTaken(cb);
        cb.addEventListener("change", function () {
            syncNotTaken(cb);
            clearError(cb.getAttribute("data-nt"));
            if (cb.checked) {
                var sel = card.querySelector('[data-nt-why="' + cb.getAttribute("data-nt") + '"] select');
                if (sel) sel.focus();
            }
            update();
        });
    });
    card.querySelectorAll("[data-nt-why] select").forEach(function (sel) {
        sel.addEventListener("change", function () {
            var key = sel.closest("[data-nt-why]").getAttribute("data-nt-why");
            syncNotTaken(card.querySelector('[data-nt="' + key + '"]'));
            clearError(key);
            var other = sel.parentNode.querySelector("input");
            if (other && !other.hidden) other.focus();
        });
    });

    // ---- Chief complaint reset ------------------------------------------
    var cc = $("chief_complaint");
    var resetBtn = $("ccReset");
    if (resetBtn && cc) {
        resetBtn.addEventListener("click", function () {
            cc.value = V.booked || "";
            clearError("chief_complaint");
            cc.focus();
        });
    }

    // ---- Errors ---------------------------------------------------------
    function errorKeyFor(inputKey) {
        return inputKey === "bp_systolic" || inputKey === "bp_diastolic" ? "bp" : inputKey;
    }

    // The red look (2026-12-12, docs/shake-dissolve-draft.html): the box or
    // the Chief Complaint field goes red with its label, the message slides
    // open (assets/css/form-feedback.css), and the box shakes once per Save.
    var ccLabel = document.querySelector('label[for="chief_complaint"]');
    function errTarget(key) {
        return key === "chief_complaint" ? cc : card.querySelector('[data-vbox="' + key + '"]');
    }

    function setError(key, msg) {
        var e = $("ve_" + key);
        if (e) e.textContent = msg;
        var box = card.querySelector('[data-vbox="' + key + '"]');
        if (box) box.classList.add("has-error");
        if (key === "chief_complaint") {
            cc.classList.add("is-invalid");
            cc.setAttribute("aria-invalid", "true");
            if (ccLabel) ccLabel.classList.add("ff-label-err");
        }
    }

    function clearError(key) {
        var e = $("ve_" + key);
        if (e) e.textContent = "";
        var box = card.querySelector('[data-vbox="' + key + '"]');
        if (box) box.classList.remove("has-error");
        if (key === "chief_complaint") {
            cc.classList.remove("is-invalid");
            cc.removeAttribute("aria-invalid");
            if (ccLabel) ccLabel.classList.remove("ff-label-err");
        }
    }

    function shakeKeys(keys) {
        var FF = window.FormFeedback;
        if (!FF) return;
        keys.forEach(function (k) { var t = errTarget(k); if (t) FF.shake(t); });
    }

    card.addEventListener("input", function (e) {
        var t = e.target;
        if (t.id && t.id.indexOf("v_") === 0) clearError(errorKeyFor(t.id.slice(2)));
        if (t === cc) clearError("chief_complaint");
        if (t.matches && t.matches("[data-nt-why] input")) clearError(t.closest("[data-nt-why]").getAttribute("data-nt-why"));
        update();
    });

    function notTakenProblem(key, noun) {
        var cb = card.querySelector('[data-nt="' + key + '"]');
        if (!cb || !cb.checked) return "";
        var why = card.querySelector('[data-nt-why="' + key + '"]');
        var sel = why.querySelector("select"), other = why.querySelector("input");
        if (!sel.value) return "Choose why the " + noun + " was not taken.";
        if (sel.value === "other" && other.value.trim() === "") return "Type the reason the " + noun + " was not taken.";
        return null; // ticked and complete
    }

    function rangeMsg(key) {
        var f = fields[key];
        return "Check the " + f.noun + " value (" + (f.int ? "whole number, " : "") + f.min + "–" + f.max + " " + f.unit + ").";
    }

    function validate() {
        var errs = {};
        if (!cc.value.trim()) errs.chief_complaint = "Enter the chief complaint.";
        else if (cc.value.trim().length > 500) errs.chief_complaint = "The chief complaint can be up to 500 characters.";

        [["temp_c", true], ["weight_kg", true], ["pulse_rate", false], ["resp_rate", false], ["height_cm", false], ["o2_sat", false]].forEach(function (p) {
            var key = p[0], required = p[1], f = fields[key];
            if (required) {
                var nt = notTakenProblem(key, f.noun);
                if (nt) { errs[key] = nt; return; }
                if (nt === null) return;
            }
            var v = numVal("v_" + key);
            if (v === null) {
                if (required) errs[key] = "Enter the " + f.noun + ", or tick Not taken and give a reason.";
            } else if (isNaN(v) || !inLimits(key, v) || (f.int && !isWhole(v))) {
                errs[key] = rangeMsg(key);
            }
        });

        var bpNt = V.bpRequired ? notTakenProblem("bp", "blood pressure") : "";
        if (bpNt) errs.bp = bpNt;
        else if (bpNt !== null) {
            var s = numVal("v_bp_systolic"), d = numVal("v_bp_diastolic");
            if (s === null && d === null) {
                if (V.bpRequired) errs.bp = "Enter the blood pressure, or tick Not taken and give a reason.";
            } else if (s === null || d === null) {
                errs.bp = "Enter both blood pressure numbers.";
            } else if (isNaN(s) || isNaN(d) || !inLimits("bp_systolic", s) || !inLimits("bp_diastolic", d) || !isWhole(s) || !isWhole(d)) {
                errs.bp = "Check the blood pressure value (whole numbers, upper 50–260, lower 30–160 mmHg).";
            } else if (d >= s) {
                errs.bp = "Check the blood pressure value (the lower number must be below the upper number).";
            }
        }
        return errs;
    }

    // Runs the check and shows the messages. true = all fine.
    function checkCard() {
        ["chief_complaint", "temp_c", "pulse_rate", "resp_rate", "bp", "weight_kg", "height_cm", "o2_sat"].forEach(clearError);
        var errs = validate();
        var keys = Object.keys(errs);
        keys.forEach(function (k) { setError(k, errs[k]); });
        if (!keys.length) return true;
        shakeKeys(keys);
        var first = keys[0];
        var target = first === "chief_complaint" ? cc
            : (card.querySelector('[data-vbox="' + first + '"] select:not([disabled]):not([hidden])')
                || card.querySelector('[data-vbox="' + first + '"] input:not([disabled]):not([hidden])'));
        // After assets/js/form-validate.js has scrolled to its own first
        // problem (e.g. an empty Findings box further down), bring the
        // doctor back up to this card - it comes first on the page.
        setTimeout(function () {
            card.scrollIntoView({ behavior: "smooth", block: "start" });
            if (target) target.focus({ preventScroll: true });
        }, 0);
        return false;
    }

    // Save buttons: checked on the click, BEFORE the browser's own check of
    // required fields, so the card's messages and the page's usual ones
    // (form-validate.js, e.g. an empty Findings box) appear together.
    form.addEventListener("click", function (e) {
        var btn = e.target.closest ? e.target.closest("button, input[type=submit]") : null;
        if (!btn || btn.form !== form || btn.type !== "submit") return;
        if (checkCard()) return;
        e.preventDefault();
        form.reportValidity(); // marks the other problem fields the usual way
    }, true);

    // Safety net for any other way the form gets sent.
    form.addEventListener("submit", function (e) {
        if (checkCard()) return;
        e.preventDefault();
        e.stopImmediatePropagation();
    }, true);

    // Errors sent back by consultation-process.php: same look, one shake.
    (function () {
        var keys = [];
        card.querySelectorAll(".verr").forEach(function (e) {
            if (e.textContent.trim() !== "" && e.id.indexOf("ve_") === 0) {
                var k = e.id.slice(3);
                setError(k, e.textContent);
                keys.push(k);
            }
        });
        if (keys.length) setTimeout(function () { shakeKeys(keys); }, 150);
    })();

    update();
});

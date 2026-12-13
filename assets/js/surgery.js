// assets/js/surgery.js
// The surgery workflow's buttons and dialogs (2026-12-08, includes/surgery.php).
// Used by:
//   doctor/confinement-record.php  Request Surgery form (surgeons on duty on
//                                  the suggested date), Withdraw / Cancel
//   doctor/surgery-schedule.php    Accept & schedule (with the "Anesthesia
//                                  request will go to Dr. ..." preview BEFORE
//                                  saving), Decline, Assign anesthesiologist,
//                                  Mark completed, Cancel
//   doctor/my-surgeries.php        Hand over (anesthesia-actions.php)
// Needs window.surgeryCsrfToken. The server decides who may do what - these
// buttons only appear where it would allow it anyway.

document.addEventListener("DOMContentLoaded", function () {
    var NET_ERR = "Could not reach the server. Please check your connection and try again.";

    function post(action, data, endpoint) {
        var body = new URLSearchParams({ action: action, csrf_token: window.surgeryCsrfToken || "" });
        Object.keys(data || {}).forEach(function (k) { body.append(k, data[k]); });
        return fetch(endpoint || "surgery-actions.php", { method: "POST", body: body })
            .then(function (res) { return res.json(); });
    }

    function el(tag, attrs, text) {
        var e = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (k) { e.setAttribute(k, attrs[k]); });
        if (text != null) e.textContent = text;
        return e;
    }

    function showErr(node, msg) {
        node.textContent = msg;
        node.hidden = !msg;
    }

    function wireDialog(dlg) {
        if (!dlg) return;
        dlg.querySelectorAll("[data-close]").forEach(function (b) {
            b.addEventListener("click", function () { dlg.close(); });
        });
        dlg.addEventListener("click", function (e) { if (e.target === dlg) dlg.close(); });
    }

    /* ---------- Mark completed ---------- */
    document.querySelectorAll(".surgery-complete-btn").forEach(function (btn) {
        btn.addEventListener("click", function () {
            btn.disabled = true;
            post("complete_surgery", { surgery_id: btn.dataset.surgeryId }).then(function (data) {
                if (!data.success) {
                    btn.disabled = false;
                    alert(data.error || "Something went wrong. Please try again.");
                    return;
                }
                window.location.reload();
            }).catch(function () { btn.disabled = false; alert(NET_ERR); });
        });
    });

    /* ---------- Assign anesthesiologist (retry) ---------- */
    document.querySelectorAll(".surgery-assign-btn").forEach(function (btn) {
        btn.addEventListener("click", function () {
            btn.disabled = true;
            post("assign_anesthesiologist", { surgery_id: btn.dataset.surgeryId }).then(function (data) {
                btn.disabled = false;
                if (!data.success) { alert(data.error || "Something went wrong."); return; }
                alert(data.message);
                window.location.reload();
            }).catch(function () { btn.disabled = false; alert(NET_ERR); });
        });
    });

    /* ---------- Request Surgery form (confinement record) ---------- */
    var reqForm = document.getElementById("surgeryRequestForm");
    if (reqForm) {
        var dateEl = document.getElementById("surgerySuggestedDate");
        var list = document.getElementById("surgeonList");
        var seq = 0;

        var radio = function (s, sub, checked) {
            var lab = el("label");
            var inp = el("input", { type: "radio", name: "surgeon_id", value: String(s.id), required: "" });
            if (checked) inp.checked = true;
            var span = el("span");
            span.appendChild(el("b", null, s.name));
            span.appendChild(document.createTextNode(" "));
            span.appendChild(el("small", null, sub));
            lab.appendChild(inp);
            lab.appendChild(span);
            return lab;
        };

        var load = function () {
            var d = dateEl.value;
            list.replaceChildren(el("p", { class: "sx-hint", style: "margin:0;" }, d ? "Checking the duty calendar…" : "Choose the suggested date first."));
            if (!d) return;
            var mine = ++seq;
            post("surgeon_options", { confinement_id: reqForm.dataset.confinementId, date: d }).then(function (data) {
                if (mine !== seq) return;
                list.replaceChildren();
                if (!data.success) {
                    list.appendChild(el("div", { class: "sx-note is-warn", style: "margin:0;" }, data.error || "Could not load the surgeons."));
                    return;
                }
                if (data.on_duty.length) {
                    data.on_duty.forEach(function (s, i) { list.appendChild(radio(s, "· on duty " + data.date_label, i === 0)); });
                    return;
                }
                var warn = el("div", { class: "sx-note is-warn", style: "margin:0;" }, "No surgeon on duty on " + data.date_label + ".");
                list.appendChild(warn);
                if (!data.nearby.length) {
                    warn.textContent += " No surgeon is on duty in the 7 days after it either. Please choose another date.";
                    return;
                }
                warn.textContent += " Pick a nearby date, or send to a surgeon on duty soon:";
                data.nearby.forEach(function (s, i) {
                    var r = radio(s, "· on duty " + s.dates.join(", "), i === 0);
                    if (i === 0) r.style.marginTop = "6px";
                    list.appendChild(r);
                });
            }).catch(function () {
                if (mine === seq) list.replaceChildren(el("div", { class: "sx-note is-warn", style: "margin:0;" }, NET_ERR));
            });
        };
        dateEl.addEventListener("change", load);
        if (dateEl.value) load();

        reqForm.addEventListener("submit", function (e) {
            if (!reqForm.querySelector('input[name="surgeon_id"]:checked')) {
                e.preventDefault();
                alert("Please choose the surgeon.");
                return;
            }
            document.getElementById("surgeryRequestSubmit").disabled = true;
        });
    }

    /* ---------- Accept & schedule (surgeon) ---------- */
    var acceptDlg = document.getElementById("surgeryAcceptDialog");
    if (acceptDlg) {
        wireDialog(acceptDlg);
        var aId = null, aTimer = null, aSeq = 0;
        var f = {
            proc: document.getElementById("acceptProcedure"),
            date: document.getElementById("acceptDate"),
            time: document.getElementById("acceptTime"),
            dur: document.getElementById("acceptDuration")
        };
        var preview = document.getElementById("surgeryAcceptPreview");
        var aErr = document.getElementById("surgeryAcceptError");
        var saveBtn = document.getElementById("surgeryAcceptSave");
        var fields = function () {
            return { surgery_id: aId, procedure_name: f.proc.value.trim(), surgery_date: f.date.value, surgery_time: f.time.value, duration_minutes: f.dur.value };
        };
        var runPreview = function () {
            showErr(aErr, "");
            if (!f.date.value || !f.time.value) { preview.replaceChildren(); return; }
            var mine = ++aSeq;
            post("preview_accept", fields()).then(function (data) {
                if (mine !== aSeq) return;
                preview.replaceChildren();
                if (!data.success) { preview.appendChild(el("div", { class: "sx-note is-bad" }, data.error)); return; }
                if (!data.ok) { preview.appendChild(el("div", { class: "sx-note is-bad" }, data.error)); return; }
                if (data.anes) preview.appendChild(el("div", { class: "sx-note is-info" }, data.anes));
                (data.warnings || []).forEach(function (w) { preview.appendChild(el("div", { class: "sx-note is-warn" }, w)); });
            }).catch(function () { if (mine === aSeq) { preview.replaceChildren(el("div", { class: "sx-note is-bad" }, NET_ERR)); } });
        };
        var schedule = function () { clearTimeout(aTimer); aTimer = setTimeout(runPreview, 250); };
        [f.date, f.time, f.dur].forEach(function (x) { x.addEventListener("change", schedule); x.addEventListener("input", schedule); });

        document.querySelectorAll(".surgery-accept-btn").forEach(function (btn) {
            btn.addEventListener("click", function () {
                aId = btn.dataset.surgeryId;
                document.getElementById("surgeryAcceptLabel").textContent = btn.dataset.surgeryLabel || "";
                f.proc.value = "";
                var today = f.date.min, sug = btn.dataset.suggested || "";
                f.date.value = sug && sug >= today ? sug : today;
                preview.replaceChildren();
                showErr(aErr, "");
                saveBtn.disabled = false;
                acceptDlg.showModal();
                f.proc.focus();
                runPreview();
            });
        });

        saveBtn.addEventListener("click", function () {
            var v = fields();
            if (!v.procedure_name) { showErr(aErr, "Please enter the procedure."); f.proc.focus(); return; }
            if (!v.surgery_date || !v.surgery_time) { showErr(aErr, "Please enter the date and start time."); return; }
            saveBtn.disabled = true;
            post("accept_surgery", v).then(function (data) {
                if (!data.success) { saveBtn.disabled = false; showErr(aErr, data.error || "Something went wrong."); return; }
                var msg = data.message + ((data.warnings || []).length ? "\n\n" + data.warnings.join("\n") : "");
                alert(msg);
                window.location.href = "surgery-schedule.php?tab=schedule";
            }).catch(function () { saveBtn.disabled = false; showErr(aErr, NET_ERR); });
        });
    }

    /* ---------- Decline (surgeon) ---------- */
    var declineDlg = document.getElementById("surgeryDeclineDialog");
    if (declineDlg) {
        wireDialog(declineDlg);
        var dId = null;
        var dReason = document.getElementById("surgeryDeclineReason");
        var dErr = document.getElementById("surgeryDeclineError");
        var dSave = document.getElementById("surgeryDeclineSave");
        document.querySelectorAll(".surgery-decline-btn").forEach(function (btn) {
            btn.addEventListener("click", function () {
                dId = btn.dataset.surgeryId;
                document.getElementById("surgeryDeclineLabel").textContent = btn.dataset.surgeryLabel || "";
                dReason.value = "";
                showErr(dErr, "");
                dSave.disabled = false;
                declineDlg.showModal();
                dReason.focus();
            });
        });
        dSave.addEventListener("click", function () {
            var r = dReason.value.trim();
            if (!r) { showErr(dErr, "Please give a reason for declining."); return; }
            dSave.disabled = true;
            post("decline_surgery", { surgery_id: dId, reason: r }).then(function (data) {
                if (!data.success) { dSave.disabled = false; showErr(dErr, data.error || "Something went wrong."); return; }
                window.location.reload();
            }).catch(function () { dSave.disabled = false; showErr(dErr, NET_ERR); });
        });
    }

    /* ---------- Hand over (anesthesiologist) ---------- */
    var hoDlg = document.getElementById("anesHandoverDialog");
    if (hoDlg) {
        wireDialog(hoDlg);
        var hId = null;
        var hTo = document.getElementById("anesHandoverTo");
        var hReason = document.getElementById("anesHandoverReason");
        var hErr = document.getElementById("anesHandoverError");
        var hSave = document.getElementById("anesHandoverSave");
        document.querySelectorAll(".anes-handover-btn").forEach(function (btn) {
            btn.addEventListener("click", function () {
                hId = btn.dataset.surgeryId;
                document.getElementById("anesHandoverLabel").textContent = btn.dataset.surgeryLabel || "";
                var opts = JSON.parse(btn.dataset.candidates || "[]");
                hTo.replaceChildren();
                opts.forEach(function (o) { hTo.appendChild(el("option", { value: String(o.id) }, o.name)); });
                hReason.value = "";
                showErr(hErr, opts.length ? "" : "No other anesthesiologist is on duty that date, so this surgery can't be handed over. Ask the admin to update the duty calendar.");
                hSave.disabled = !opts.length;
                hTo.disabled = !opts.length;
                hoDlg.showModal();
            });
        });
        hSave.addEventListener("click", function () {
            var r = hReason.value.trim();
            if (!r) { showErr(hErr, "Please give a reason for the hand-over."); return; }
            hSave.disabled = true;
            post("handover", { surgery_id: hId, to_doctor_id: hTo.value, reason: r }, "anesthesia-actions.php").then(function (data) {
                if (!data.success) { hSave.disabled = false; showErr(hErr, data.error || "Something went wrong."); return; }
                alert(data.message);
                window.location.reload();
            }).catch(function () { hSave.disabled = false; showErr(hErr, NET_ERR); });
        });
    }

    /* ---------- Cancel / withdraw (modal from surgery-cancel-modal.php) ---------- */
    var modal = document.getElementById("surgeryCancelModal");
    if (!modal) return;
    var reasonEl = document.getElementById("surgeryCancelReason");
    var labelEl = document.getElementById("surgeryCancelLabel");
    var errorEl = document.getElementById("surgeryCancelError");
    var confirmBtn = document.getElementById("surgeryCancelConfirm");
    var backBtn = document.getElementById("surgeryCancelBack");
    var pendingId = null;

    function openModal(id, label) {
        pendingId = id;
        labelEl.textContent = label || "";
        reasonEl.value = "";
        errorEl.hidden = true;
        modal.classList.add("active");
        document.body.classList.add("modal-open");
        reasonEl.focus();
    }
    function closeModal() {
        pendingId = null;
        modal.classList.remove("active");
        document.body.classList.remove("modal-open");
    }
    document.querySelectorAll(".surgery-cancel-btn").forEach(function (btn) {
        btn.addEventListener("click", function () { openModal(btn.dataset.surgeryId, btn.dataset.surgeryLabel); });
    });
    backBtn.addEventListener("click", closeModal);
    modal.addEventListener("click", function (e) { if (e.target === modal) closeModal(); });
    document.addEventListener("keydown", function (e) {
        if (e.key === "Escape" && modal.classList.contains("active")) closeModal();
    });
    confirmBtn.addEventListener("click", function () {
        var reason = reasonEl.value.trim();
        if (reason === "") { showErr(errorEl, "Please give a reason for cancelling."); return; }
        confirmBtn.disabled = true;
        post("cancel_surgery", { surgery_id: pendingId, reason: reason }).then(function (data) {
            confirmBtn.disabled = false;
            if (!data.success) { showErr(errorEl, data.error || "Something went wrong. Please try again."); return; }
            window.location.reload();
        }).catch(function () { confirmBtn.disabled = false; showErr(errorEl, NET_ERR); });
    });
});

// assets/js/surgery.js
// Complete / Cancel buttons for scheduled surgeries, on both the
// surgeon's Surgery Schedule page and the attending doctor's confinement
// record. Posts to doctor/surgery-actions.php (same folder as both
// pages). Needs window.surgeryCsrfToken and, for Cancel, the modal from
// doctor/includes/surgery-cancel-modal.php. The server decides who may
// do what - these buttons only appear where it would allow it anyway.

document.addEventListener("DOMContentLoaded", function () {
    var modal = document.getElementById("surgeryCancelModal");
    var reasonEl = document.getElementById("surgeryCancelReason");
    var labelEl = document.getElementById("surgeryCancelLabel");
    var errorEl = document.getElementById("surgeryCancelError");
    var confirmBtn = document.getElementById("surgeryCancelConfirm");
    var backBtn = document.getElementById("surgeryCancelBack");
    var pendingId = null;

    function post(action, surgeryId, extra) {
        var body = new URLSearchParams({ action: action, surgery_id: surgeryId, csrf_token: window.surgeryCsrfToken || "" });
        Object.keys(extra || {}).forEach(function (k) { body.append(k, extra[k]); });
        return fetch("surgery-actions.php", { method: "POST", body: body })
            .then(function (res) { return res.json(); });
    }

    document.querySelectorAll(".surgery-complete-btn").forEach(function (btn) {
        btn.addEventListener("click", function () {
            btn.disabled = true;
            post("complete_surgery", btn.dataset.surgeryId)
                .then(function (data) {
                    if (!data.success) {
                        btn.disabled = false;
                        alert(data.error || "Something went wrong. Please try again.");
                        return;
                    }
                    window.location.reload();
                })
                .catch(function () {
                    btn.disabled = false;
                    alert("Could not reach the server. Please check your connection and try again.");
                });
        });
    });

    if (!modal) return;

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
        btn.addEventListener("click", function () {
            openModal(btn.dataset.surgeryId, btn.dataset.surgeryLabel);
        });
    });

    backBtn.addEventListener("click", closeModal);
    modal.addEventListener("click", function (e) { if (e.target === modal) closeModal(); });
    document.addEventListener("keydown", function (e) {
        if (e.key === "Escape" && modal.classList.contains("active")) closeModal();
    });

    confirmBtn.addEventListener("click", function () {
        var reason = reasonEl.value.trim();
        if (reason === "") {
            errorEl.textContent = "Please give a reason for cancelling.";
            errorEl.hidden = false;
            return;
        }
        confirmBtn.disabled = true;
        post("cancel_surgery", pendingId, { reason: reason })
            .then(function (data) {
                confirmBtn.disabled = false;
                if (!data.success) {
                    errorEl.textContent = data.error || "Something went wrong. Please try again.";
                    errorEl.hidden = false;
                    return;
                }
                window.location.reload();
            })
            .catch(function () {
                confirmBtn.disabled = false;
                errorEl.textContent = "Could not reach the server. Please check your connection and try again.";
                errorEl.hidden = false;
            });
    });
});
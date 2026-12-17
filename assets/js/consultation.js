// consultation.js
// GabayMed — Consultation page: outcome toggle + dynamic medicine rows.
// The actual save happens server-side in consultation-process.php;
// this file only manages which section of the form is visible and
// builds the medicine rows the backend expects (medicine_id[], quantity[], instructions[]).
//
// Medicines come from window.medicineOptions, an array of
// {id, name, available} objects sourced from inventory_medicines (see
// consultation.php). The <select> value is the catalog medicine_id, not
// free text — that's what lets a prescription be traced back to a real
// catalog row later, for staff to verify and dispense against. An item
// with available === false (current_stock is 0) is still selectable, but
// labeled "Not available in pharmacy" so the doctor sees it up front.
//
// Lab test rows (labTestName[], labTestNotes[]) are handled separately
// from the outcome logic below - ordering a lab test is optional and
// independent of whichever outcome the doctor picks, so that section is
// never hidden/shown by selectOutcome() the way the prescription and
// confine sections are.

document.addEventListener("DOMContentLoaded", function () {
    initConsultationOutcome();
    initLabTests();
});

function initConsultationOutcome() {
    var form = document.getElementById("consultationForm");
    if (!form) return; // Not on the consultation page

    var consultationOnlyBtn = document.getElementById("consultationOnlyBtn");
    var dischargeBtn = document.getElementById("dischargeBtn"); // "Prescription Issued" card, data-action="prescribed"
    var followUpBtn = document.getElementById("followUpBtn");
    var confineBtn = document.getElementById("confineBtn"); // "Admit Patient" card, data-action="admitted"
    var outcomeButtons = [consultationOnlyBtn, dischargeBtn, followUpBtn, confineBtn];

    var prescriptionSection = document.getElementById("prescriptionSection");
    var confineSection = document.getElementById("confineConfirmation");
    // Lab tests with every outcome + Finish step (2026-10-05).
    var labSection = document.getElementById("labSection");
    var finishSection = document.getElementById("finishSection");
    var outcomeField = document.getElementById("outcomeField");
    var medicinesList = document.getElementById("medicinesList");
    var addMedicineBtn = document.getElementById("addMedicineBtn");

    var medicineRowCount = 0;

    function setActiveButton(activeBtn) {
        outcomeButtons.forEach(function (btn) {
            if (btn) btn.classList.remove("selected");
        });
        if (activeBtn) activeBtn.classList.add("selected");
    }

    // action is read from each button's data-action attribute, so it always
    // matches what consultation-process.php expects:
    // consultation_only | prescribed | follow_up | admitted
    // Since 2026-10-05 no outcome saves on click: every outcome shows the
    // Laboratory Tests section (optional) plus its own final step -
    // prescription rows, the admit confirmation, or the new Finish step for
    // "consultation only" / "follow-up".
    function selectOutcome(action, btn) {
        outcomeField.value = action;
        setActiveButton(btn);

        if (labSection) labSection.hidden = false;
        var urgentNote = document.getElementById("labUrgentNote");
        if (urgentNote) urgentNote.hidden = action !== "admitted";
        prescriptionSection.hidden = action !== "prescribed";
        confineSection.hidden = action !== "admitted";
        if (finishSection) finishSection.hidden = !(action === "consultation_only" || action === "follow_up");

        if (action === "prescribed" && medicinesList.children.length === 0) {
            addMedicineRow();
        }
        if (finishSection && (action === "consultation_only" || action === "follow_up")) {
            document.getElementById("finishTitle").textContent = action === "follow_up" ? "Finish and schedule the follow-up" : "Finish consultation";
            document.getElementById("finishText").textContent = action === "follow_up"
                ? "Add laboratory tests above if the patient should come back with results, then finish to pick the follow-up date."
                : "Add laboratory tests above if needed, then finish.";
            document.getElementById("finishBtn").textContent = action === "follow_up" ? "Finish & Schedule Follow-up" : "Finish Consultation";
        }
        updateLabSummary();
    }

    // "+ 2 lab tests will be sent to the laboratory" beside each final button.
    // 2026-12-10: referred-out tests are named with a "Referred out" badge and
    // where they are done.
    function updateLabSummary() {
        var list = document.getElementById("labTestsList");
        var names = list ? Array.prototype.map.call(list.querySelectorAll('select[name="labTestName[]"]'), function (s) { return s.value; }).filter(Boolean) : [];
        var n = names.length;
        var sum = window.GabayLabPicker && window.GabayLabPicker.summary ? window.GabayLabPicker.summary(names) : { referred: [] };
        var urgent = outcomeField.value === "admitted";
        document.querySelectorAll("[data-lab-summary]").forEach(function (p) {
            p.hidden = n === 0;
            if (!n) { p.textContent = ""; return; }
            var html = escapeHtml("+ " + n + " laboratory test" + (n === 1 ? "" : "s") + " will be sent to the laboratory" + (urgent ? " as Urgent" : "") + ". Results will come back to you to review.");
            if (sum.referred.length) {
                html += '<span class="lab-summary-ref">' + escapeHtml(sum.referred.length === n ? "All of them are done outside OMCDH:" : sum.referred.length + " of them " + (sum.referred.length === 1 ? "is" : "are") + " done outside OMCDH:") + "</span>";
                sum.referred.forEach(function (r) {
                    html += '<span class="lab-summary-ref-item"><span class="lab-ref-tag">Referred out</span> ' + escapeHtml(r.name + " — " + r.where) + "</span>";
                });
            }
            p.innerHTML = html;
        });
    }
    document.addEventListener("change", function (e) {
        if (e.target && e.target.name === "labTestName[]") updateLabSummary();
    });
    // Rows added / removed (the remove button deletes the row itself).
    var labListForSummary = document.getElementById("labTestsList");
    if (labListForSummary && window.MutationObserver) {
        new MutationObserver(updateLabSummary).observe(labListForSummary, { childList: true });
    }
    window.gabayUpdateLabSummary = updateLabSummary;

    function addMedicineRow() {
        medicineRowCount++;
        var row = document.createElement("div");
        row.className = "medicine-row";
        row.setAttribute("data-row-id", medicineRowCount);

        var optionsHtml = '<option value="">Select medicine</option>';
        (window.medicineOptions || []).forEach(function (med) {
            var label = escapeHtml(med.name);
            var style = "";
            if (!med.available) {
                label += " \u2014 Not available in pharmacy";
                style = ' style="color:var(--gm-red-700);"';
            }
            optionsHtml += '<option value="' + med.id + '"' + style + ">" + label + "</option>";
        });

        row.innerHTML =
            '<div>' +
            '<label>Medicine</label>' +
            '<select aria-label="Medicine" name="medicine_id[]" required>' + optionsHtml + '</select>' +
            '</div>' +
            '<div>' +
            '<label>Quantity</label>' +
            // Same rule as consultation-process.php (blank, or a whole number 1-9999).
            '<input aria-label="Quantity" type="text" name="quantity[]" placeholder="e.g. 30" pattern="\\s*[1-9][0-9]{0,3}\\s*" data-ff-msg="Each medicine&#39;s quantity must be a whole number from 1 to 9999.">' +
            '</div>' +
            '<div>' +
            '<label>Instructions</label>' +
            '<input aria-label="Instructions" type="text" name="instructions[]" placeholder="e.g. Twice daily after meals">' +
            '</div>' +
            '<button type="button" class="medicine-remove-btn" aria-label="Remove medicine">' +
            '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' +
            '<line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line>' +
            '</svg>' +
            '</button>';

        row.querySelector(".medicine-remove-btn").addEventListener("click", function () {
            row.remove();
        });

        medicinesList.appendChild(row);
        // Dosage dropdowns (assets/js/dosage-builder.js, 2026-10-01).
        if (window.GabayDosage) window.GabayDosage.enhance(row);
    }

    function escapeHtml(str) {
        var div = document.createElement("div");
        div.textContent = str;
        return div.innerHTML;
    }

    // Wire every outcome button generically off its own data-action, instead
    // of hardcoding action names per button - keeps this file in sync with
    // whatever data-action values consultation.php's cards declare.
    outcomeButtons.forEach(function (btn) {
        if (!btn) return;
        btn.addEventListener("click", function () {
            selectOutcome(btn.getAttribute("data-action"), btn);
        });
    });

    if (addMedicineBtn) {
        addMedicineBtn.addEventListener("click", addMedicineRow);
    }

    // Guard rails so the form can't be submitted without an outcome chosen,
    // or with an empty findings box (native `required` already covers findings,
    // this just gives a clearer message for the outcome choice).
    form.addEventListener("submit", function (e) {
        if (!outcomeField.value) {
            e.preventDefault();
            alert("Please select a consultation outcome before saving.");
        }
    });
}

// Laboratory Tests section - same add/remove-row pattern as the medicine
// rows above, but its own list/field names (labTestName[]/labTestNotes[])
// and reuses the .medicine-row/.medicines-list styling as-is rather than
// introducing new CSS. Always visible, never toggled by outcome selection.
function initLabTests() {
    var labTestsList = document.getElementById("labTestsList");
    var addLabTestBtn = document.getElementById("addLabTestBtn");
    if (!labTestsList || !addLabTestBtn) return; // Not on the consultation page

    var labTestRowCount = 0;

    function escapeHtml(str) {
        var div = document.createElement("div");
        div.textContent = str;
        return div.innerHTML;
    }

    // "Auto - Hematology" / "Auto - lab will assign" for a chosen test.
    function autoSectionLabel(testName) {
        if (!testName) return "Auto";
        var suggested = (window.labTestSuggestedSection || {})[testName];
        var match = (window.labSections || []).filter(function (s) { return s.id === suggested; })[0];
        return match ? "Auto \u2014 " + match.name : "Auto \u2014 lab will assign";
    }

    function addLabTestRow() {
        labTestRowCount++;
        var row = document.createElement("div");
        row.className = "medicine-row lab-test-row";
        row.setAttribute("data-row-id", labTestRowCount);

        // Label: name · price · test days · fasting (assets/js/lab-picker.js);
        // the value stays the plain test name. In-house tests first, then the
        // group "Referred out (done outside OMCDH)" (2026-12-10).
        var optionsHtml;
        if (window.GabayLabPicker && window.GabayLabPicker.optionsHtml) {
            optionsHtml = window.GabayLabPicker.optionsHtml(window.labTestOptions || [], escapeHtml);
        } else {
            optionsHtml = '<option value="">Select test</option>';
            (window.labTestOptions || []).forEach(function (name) {
                optionsHtml += '<option value="' + escapeHtml(name) + '">' + escapeHtml(name) + "</option>";
            });
        }

        // Section (lab rework Phase 4): "Auto" (value "") lets the server
        // route the test with the lab keyword map; picking a section is
        // the doctor's override. The Auto label previews what the server
        // will pick, from window.labTestSuggestedSection - a preview only,
        // the server works it out again on save.
        var sectionOptionsHtml = '<option value="">Auto</option>';
        (window.labSections || []).forEach(function (section) {
            sectionOptionsHtml += '<option value="' + section.id + '">' + escapeHtml(section.name) + "</option>";
        });

        row.innerHTML =
            '<div>' +
            '<label>Test</label>' +
            '<select aria-label="Test" name="labTestName[]" required>' + optionsHtml + '</select>' +
            '</div>' +
            '<div>' +
            '<label>Section</label>' +
            '<select aria-label="Section" name="labTestSection[]">' + sectionOptionsHtml + '</select>' +
            '</div>' +
            '<div>' +
            '<label>Notes</label>' +
            '<input aria-label="Notes" type="text" name="labTestNotes[]" placeholder="e.g. Repeat after 6 hours">' +
            '</div>' +
            '<button type="button" class="medicine-remove-btn" aria-label="Remove lab test">' +
            '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' +
            '<line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line>' +
            '</svg>' +
            '</button>';

        row.querySelector(".medicine-remove-btn").addEventListener("click", function () {
            row.remove();
        });

        var testSelect = row.querySelector('select[name="labTestName[]"]');
        var autoOption = row.querySelector('select[name="labTestSection[]"] option[value=""]');
        function refreshAutoLabel() {
            autoOption.textContent = autoSectionLabel(testSelect.value);
        }
        testSelect.addEventListener("change", refreshAutoLabel);
        refreshAutoLabel();

        labTestsList.appendChild(row);
    }

    addLabTestBtn.addEventListener("click", addLabTestRow);

    // Fasting / Non-fasting and the information-only total (OMCDH LF-001).
    if (window.GabayLabPicker) window.GabayLabPicker.bind(labTestsList);
}
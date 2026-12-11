// assets/js/admin-lab-tests.js
// Admin > Lab Tests (admin/lab-tests.php, 2026-12-10): section dropdown,
// search box and "Show inactive", all instant and kept in the URL
// (?section=&q=&inactive=1) so the view survives reload and Back.
//   * search matches the test's code and name (data-search), case-
//     insensitive, within the chosen section; matches are highlighted;
//   * each group heading shows how many of its tests are shown, a group with
//     none is hidden; "N tests shown" under the list;
//   * nothing found in one section -> 'No lab test matches "…" in <Section>.
//     Search all sections'.
(function () {
    "use strict";

    var form = document.getElementById("ltBar");
    var sec = document.getElementById("ltSection");
    var q = document.getElementById("ltQ");
    var clear = document.getElementById("ltClear");
    var inactive = document.getElementById("ltInactive");
    var empty = document.getElementById("ltEmpty");
    var count = document.getElementById("ltCount");
    if (!form || !sec || !q) return;

    var groups = Array.prototype.slice.call(document.querySelectorAll(".lt-group"));

    function esc(s) {
        return String(s).replace(/[&<>"']/g, function (c) {
            return { "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c];
        });
    }

    // Wrap every case-insensitive match of term in <mark>, from the original text.
    function highlight(el, term) {
        if (el.getAttribute("data-orig") === null) el.setAttribute("data-orig", el.textContent);
        var text = el.getAttribute("data-orig");
        if (!term) {
            if (el.innerHTML !== esc(text)) el.textContent = text;
            return;
        }
        var lower = text.toLowerCase(), out = "", i = 0, at;
        while ((at = lower.indexOf(term, i)) !== -1) {
            out += esc(text.slice(i, at)) + "<mark>" + esc(text.slice(at, at + term.length)) + "</mark>";
            i = at + term.length;
        }
        el.innerHTML = out + esc(text.slice(i));
    }

    function sectionLabel(value) {
        var opt = sec.querySelector('option[value="' + (window.CSS && CSS.escape ? CSS.escape(value) : value) + '"]');
        return opt ? opt.getAttribute("data-label") : "";
    }

    // Dropdown counts follow "Show inactive".
    function updateCounts(withInactive) {
        var all = 0;
        groups.forEach(function (g) {
            var n = g.querySelectorAll(withInactive ? ".lt-row" : '.lt-row[data-active="1"]').length;
            all += n;
            var opt = sec.querySelector('option[value="' + g.getAttribute("data-group") + '"]');
            if (opt) opt.textContent = opt.getAttribute("data-label") + " (" + n + ")";
        });
        var first = sec.querySelector('option[value=""]');
        if (first) first.textContent = "All sections (" + all + ")";
    }

    function syncUrl(section, term, withInactive) {
        var p = new URLSearchParams();
        if (section) p.set("section", section);
        if (term) p.set("q", term);
        if (withInactive) p.set("inactive", "1");
        var qs = p.toString();
        history.replaceState(null, "", location.pathname + (qs ? "?" + qs : ""));
    }

    function apply() {
        var section = sec.value;
        var raw = q.value.trim();
        var term = raw.toLowerCase();
        var withInactive = inactive && inactive.checked;
        var shown = 0;

        clear.hidden = q.value === "";
        updateCounts(withInactive);

        groups.forEach(function (g) {
            var inSection = !section || g.getAttribute("data-group") === section;
            var n = 0;
            Array.prototype.forEach.call(g.querySelectorAll(".lt-row"), function (row) {
                var ok = inSection
                    && (withInactive || row.getAttribute("data-active") === "1")
                    && (!term || row.getAttribute("data-search").indexOf(term) !== -1);
                row.hidden = !ok;
                if (ok) {
                    n++;
                    Array.prototype.forEach.call(row.querySelectorAll("[data-hl]"), function (el) { highlight(el, term); });
                }
            });
            g.hidden = n === 0;
            var c = g.querySelector("[data-group-count]");
            if (c) c.textContent = n;
            shown += n;
        });

        if (shown === 0) {
            var where = section ? sectionLabel(section) : "";
            var html;
            if (raw) {
                html = "No lab test matches “" + esc(raw) + "”" + (where ? " in " + esc(where) + '. <a href="#" data-all>Search all sections</a>' : ".");
            } else {
                html = "No " + (withInactive ? "" : "active ") + "lab tests" + (where ? " in " + esc(where) : "") + "." +
                    (withInactive ? "" : ' <a href="#" data-inactive>Show inactive</a>');
            }
            empty.innerHTML = html;
            empty.hidden = false;
        } else {
            empty.hidden = true;
        }
        count.textContent = shown + " test" + (shown === 1 ? "" : "s") + " shown";
        syncUrl(section, raw, withInactive);
    }

    sec.addEventListener("change", apply);
    q.addEventListener("input", apply);
    q.addEventListener("keydown", function (e) {
        if (e.key === "Escape" && q.value !== "") { q.value = ""; apply(); }
    });
    if (inactive) inactive.addEventListener("change", apply);
    clear.addEventListener("click", function () { q.value = ""; apply(); q.focus(); });
    form.addEventListener("submit", function (e) { e.preventDefault(); apply(); });
    empty.addEventListener("click", function (e) {
        var a = e.target.closest("a");
        if (!a) return;
        e.preventDefault();
        if (a.hasAttribute("data-all")) { sec.value = ""; apply(); q.focus(); }
        if (a.hasAttribute("data-inactive") && inactive) { inactive.checked = true; apply(); }
    });

    apply();
})();

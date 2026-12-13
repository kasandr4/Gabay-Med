<?php
// includes/unit_label.php
// How a medicine unit is SHOWN (2026-12-06): the piece unit is written in
// lower case, "pcs" ("100 pcs", "pcs Left", "pcs / Box"). The database,
// enum values, array keys and code comparisons keep 'PCS' - convert only
// when printing. Every other unit (Tablet, Bottle, Vial, Box...) is shown
// exactly as stored. JS twin: unitLabel() in assets/js/pack-qty.js
// (window.GabayUnit) and the small copies noted where it's used.

if (!function_exists('unit_label')) {
    /** 'PCS' (or the old 'Piece') -> 'pcs'; any other unit unchanged. */
    function unit_label(?string $unit): string
    {
        $u = trim((string) $unit);
        return (strcasecmp($u, 'PCS') === 0 || strcasecmp($u, 'Piece') === 0) ? 'pcs' : $u;
    }

    /**
     * Free text already saved with the unit in it (audit-log details,
     * older notifications): "12 PCS" -> "12 pcs". Only the whole word PCS.
     */
    function unit_label_text(?string $text): string
    {
        return preg_replace('/\bPCS\b/', 'pcs', (string) $text);
    }

    /**
     * For column headers styled text-transform: uppercase ONLY: takes
     * already-escaped HTML and wraps the word "pcs" in
     * <span class="unit-lc">, so "pcs Left" reads "pcs LEFT" instead of
     * "PCS LEFT". .unit-lc { text-transform: none } lives in
     * assets/css/doctor-dashboard.css (and in each print page's own CSS).
     */
    function unit_lc_html(string $escapedHtml): string
    {
        return preg_replace('/\bpcs\b/', '<span class="unit-lc">pcs</span>', $escapedHtml);
    }
}

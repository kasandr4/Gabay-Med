<?php
// includes/medicine_strength.php
//
// Strength shown for a medicine (2026-09-25).
//
// inventory_medicines.strength is empty for almost the whole catalog (7 of
// 426 at the time of writing): the pharmacy's real inventory record put
// the strength inside the medicine name, e.g. "Amoxicillin trihydrate
// 250mg/5ml 60ml (Powder for Oral Suspension)". Rather than rewrite the
// catalog - strength is also part of the duplicate check in
// includes/inventory_helpers.php find_or_create_medicine(), so changing
// stored values would change which rows count as "the same medicine" -
// the strength is read from the name at display time:
//
//   1. a stored strength always wins, exactly as entered;
//   2. otherwise the first dose in the name: a number with a mass, IU,
//      unit, mEq or % unit, plus any "/5ml", "/dose", "/0.5ml" part.
//      "250mg/5ml 60ml" -> "250mg/5ml" (60ml is the pack size, not the
//      strength); "25mg/5mg" and "2.5mg/500mcg/2.5ml" stay whole;
//   3. no dose in the name (IV fluids like "PNSS 1L", plain syrups like
//      "Zinc sulfate 60ml", vaccines, multivitamins) -> null, shown as "—".
//      A volume alone is never reported as a strength.
//
// Done in PHP rather than SQL REGEXP_SUBSTR because MariaDB (PCRE) and
// MySQL 8 (ICU) disagree on lookbehind support - this runs the same
// everywhere.

const MEDICINE_STRENGTH_PATTERN = '~(?<![a-z0-9.])[0-9][0-9.,]*(?:[ ]*/[ ]*[0-9][0-9.,]*)*[ ]*'
    . '(?:mcg|mg|grams?|g|m[ ]*i[.]?u[.]?|i[.]?u[.]?|units?|meq|lsu|%)(?![a-z])'
    . '(?:[ ]*/[ ]*[0-9.]*[ ]*(?:mcg|mg|g|ml|l|iu|dose|actuation)(?![a-z]))*~i';

/** Strength for display: the stored value if set, else the dose in the name, else null. */
function medicine_strength(?string $storedStrength, ?string $name): ?string
{
    $stored = trim((string) $storedStrength);
    if ($stored !== '') {
        return $stored;
    }
    if ($name !== null && preg_match(MEDICINE_STRENGTH_PATTERN, $name, $m)) {
        return trim($m[0]);
    }
    return null;
}

/**
 * Stored strengths keyed by medicine_id, loaded once per request - for
 * list columns computed in PHP (includes/admin_list.php 'compute'), which
 * only see the row's selected columns.
 */
function medicine_stored_strengths(mysqli $conn): array
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        $res = $conn->query("SELECT medicine_id, strength FROM inventory_medicines WHERE strength IS NOT NULL AND TRIM(strength) <> ''");
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $cache[(int) $r['medicine_id']] = $r['strength'];
            }
        }
    }
    return $cache;
}

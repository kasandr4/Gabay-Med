<?php
// includes/pr_units.php
//
// A Purchase Request is only ever written in one of two units of issue -
// PCS or Bottle - never the full medicine_units catalog (Tablet,
// Capsule, Ampule, Vial, Box, Tube, Sachet, Pre-filled Syringe, Can,
// Syrup, IV Infusion, Solution for Inhalation...). Those catalog units
// describe how a medicine is DISPENSED to a patient; a PR is about how
// it's ORDERED from Capitol, and every dispensing form is already a
// sub-unit of either a countable piece or a filled liquid container, so
// exposing all of them as separate PR units is redundant and confusing.
//
// pr_unit_of_issue() does the mapping. pr_display_name_with_form() keeps
// the original dispensing form visible on the request by folding it into
// the medicine name instead, e.g. "Amoxicillin 500mg" + "Capsule" ->
// "Amoxicillin 500mg (Capsule)", so nothing is lost by collapsing the
// unit down to just Piece.
//
// Used by staff/restock-management.php + staff/restock-actions.php (where
// a PR is first created from the catalog) and pharmacist/purchase-requests.php
// (where the unit is shown but is fixed - not editable).

// Catalog units that count as "Bottle" - anything procured/dispensed as a
// filled liquid container. Everything else in medicine_units (Ampule, Box,
// Capsule, Pre-filled Syringe, Sachet, Tablet, Tube, Vial, Piece itself...)
// is treated as "PCS" - a discrete, individually-counted item.
//
// "Piece" was renamed "PCS" on 2026-09-27 (panel revision; data renamed by
// 041_unit_piece_to_pcs.sql). The old spelling is still recognised below
// so an old value can never be written back out as "Piece".
const PR_BOTTLE_CATALOG_UNITS = ['Bottle', 'Syrup', 'IV Infusion', 'Solution for Inhalation', 'Can'];

function pr_unit_of_issue(?string $catalogUnit): string
{
    $catalogUnit = trim((string) $catalogUnit);
    foreach (PR_BOTTLE_CATALOG_UNITS as $bottleUnit) {
        if (strcasecmp($catalogUnit, $bottleUnit) === 0) {
            return 'Bottle';
        }
    }
    return 'PCS';
}

// Folds the catalog dispensing form into the medicine name so it isn't
// lost when the unit is collapsed to Piece/Bottle. Skipped when the
// catalog unit already IS Piece or Bottle (no point writing "(Piece)"),
// or when there's no catalog unit to add.
function pr_display_name_with_form(string $name, ?string $catalogUnit): string
{
    $catalogUnit = trim((string) $catalogUnit);
    if ($catalogUnit === '' || strcasecmp($catalogUnit, 'PCS') === 0 || strcasecmp($catalogUnit, 'Piece') === 0 || strcasecmp($catalogUnit, 'Bottle') === 0) {
        return $name;
    }
    return $name . ' (' . $catalogUnit . ')';
}

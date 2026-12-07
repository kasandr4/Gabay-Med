<?php
// includes/pack_units.php
//
// Boxes and pieces (2026-10-06, 051_packaging_boxes_strips.sql; strips
// removed 2026-12-03).
// Stock is always SAVED in pieces (the medicine's unit); these helpers only
// turn a pieces number into words like "4 boxes + 32 pcs" and give the
// packaging to the page (assets/js/pack-qty.js does the typing side).
// A medicine with no box size simply reads in pieces, as before.
// STRIPS ARE GONE: units_per_strip / strip_label stay in the database for
// now but are ignored here. pack_of() still returns 'strip' => 0 and a
// 'strip_label' so pages not yet cleaned up keep working; they can be
// dropped from callers (and later from the table).
// Display (2026-12-06): the piece unit is SHOWN as "pcs" (includes/unit_label.php);
// pack_of()['unit'] carries that display label - it is never saved.

require_once __DIR__ . '/unit_label.php';

/** Packaging of one medicine row (needs units_per_box, box_label, unit). */
function pack_of(array $m): array
{
    $box = isset($m['units_per_box']) ? (int) $m['units_per_box'] : 0;
    if ($box <= 1) {
        $box = 0;
    }
    return [
        'box' => $box,
        'strip' => 0, // strips removed 2026-12-03 - always 0
        'box_label' => trim((string) ($m['box_label'] ?? '')) ?: 'Box',
        'strip_label' => 'Strip', // unused
        'unit' => unit_label(trim((string) ($m['unit'] ?? '')) ?: 'PCS'), // display label: 'pcs'
    ];
}

function pack_word(int $n, string $label): string
{
    $w = mb_strtolower($label);
    if ($n === 1) {
        return $w;
    }
    return preg_match('/(x|s|ch|sh)$/', $w) ? $w . 'es' : $w . 's';
}

function pack_unit_word(int $n, string $unit): string
{
    return (strcasecmp($unit, 'PCS') === 0 || $n === 1) ? unit_label($unit) : $unit . 's';
}

/** 432 (100 per box) -> "4 boxes + 32 pcs"; no packaging -> "432 pcs". */
function pack_breakdown(int $pieces, array $pack): string
{
    $parts = [];
    $rest = max(0, $pieces);
    if ($pack['box']) {
        $b = intdiv($rest, $pack['box']);
        $rest -= $b * $pack['box'];
        if ($b) {
            $parts[] = $b . ' ' . pack_word($b, $pack['box_label']);
        }
    }
    if ($rest || !$parts) {
        $parts[] = number_format($rest) . ' ' . pack_unit_word($rest, $pack['unit']);
    }
    return implode(' + ', $parts);
}

/** "1 box = 100 pcs" (or '' when no box size). */
function pack_description(array $pack): string
{
    if (!$pack['box']) {
        return '';
    }
    return '1 ' . mb_strtolower($pack['box_label']) . ' = ' . number_format($pack['box']) . ' ' . pack_unit_word($pack['box'], $pack['unit']);
}

/** Pieces -> whole boxes needed (rounded UP), for reorder suggestions. */
function pack_boxes_needed(int $pieces, array $pack): ?int
{
    return $pack['box'] ? (int) ceil(max(0, $pieces) / $pack['box']) : null;
}

/** data-* attributes for assets/js/pack-qty.js. */
function pack_data_attrs(array $pack): string
{
    return sprintf(
        'data-per-box="%d" data-box-label="%s" data-unit="%s"',
        $pack['box'],
        htmlspecialchars($pack['box_label']),
        htmlspecialchars($pack['unit'])
    );
}

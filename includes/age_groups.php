<?php
// includes/age_groups.php
//
// Age groups (2026-12-05). The admin types any age range ("from 12 to 15")
// and the system names the group(s) it covers: "Child to Teen (minors)".
// Shown under the Age range filter (live, assets/js/admin-list.js reads the
// same bands from a data attribute), on the filter chip and in the printed
// report title.
//
// Bands are whole years (age today), matching the age filter itself:
//   Infant          under 1          minor
//   Child           1 - 12           minor
//   Teen            13 - 17          minor   (minor = under 18)
//   Adult           18 - 59
//   Senior Citizen  60 and over              (RA 9994: 60+)
// Change them here only; the page script gets them from age_bands().

function age_bands(): array
{
    return [
        ['label' => 'Infant',         'min' => 0,  'max' => 0,    'minor' => true],
        ['label' => 'Child',          'min' => 1,  'max' => 12,   'minor' => true],
        ['label' => 'Teen',           'min' => 13, 'max' => 17,   'minor' => true],
        ['label' => 'Adult',          'min' => 18, 'max' => 59,   'minor' => false],
        ['label' => 'Senior Citizen', 'min' => 60, 'max' => null, 'minor' => false],
    ];
}

/**
 * Name of the age group(s) a range covers. Either end may be null (open).
 *   (12, 15)      -> "Child to Teen (minors)"
 *   (13, 17)      -> "Teen (minor)"
 *   (0, 17)       -> "Infant to Teen (minors)"
 *   (20, 40)      -> "Adult"
 *   (55, null)    -> "Adult to Senior Citizen"
 *   (null, null)  -> ""  (no range)
 */
function age_range_label(?int $from, ?int $to): string
{
    if ($from === null && $to === null) {
        return '';
    }
    if ($from !== null && $to !== null && $from > $to) {
        [$from, $to] = [$to, $from];
    }
    $lo = $from ?? 0;
    $hi = $to ?? PHP_INT_MAX;

    $hit = [];
    foreach (age_bands() as $b) {
        $bMax = $b['max'] ?? PHP_INT_MAX;
        if ($lo <= $bMax && $hi >= $b['min']) {
            $hit[] = $b;
        }
    }
    if (!$hit) {
        return '';
    }
    if (count($hit) === count(age_bands())) {
        return 'All ages';
    }
    $text = count($hit) === 1
        ? $hit[0]['label']
        : $hit[0]['label'] . ' to ' . $hit[count($hit) - 1]['label'];
    $allMinor = !in_array(false, array_column($hit, 'minor'), true);
    if ($allMinor) {
        $text .= count($hit) === 1 ? ' (minor)' : ' (minors)';
    }
    return $text;
}

/** "12 to 15", "60 and over", "up to 17" (or '' with no range). */
function age_range_text(?int $from, ?int $to): string
{
    if ($from !== null && $to !== null && $from > $to) {
        [$from, $to] = [$to, $from];
    }
    if ($from !== null && $to !== null) {
        return $from === $to ? (string) $from : $from . ' to ' . $to;
    }
    if ($from !== null) {
        return $from . ' and over';
    }
    if ($to !== null) {
        return 'up to ' . $to;
    }
    return '';
}

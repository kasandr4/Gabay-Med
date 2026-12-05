<?php
// includes/input_rules.php
//
// One set of rules for what people may type (2026-10-15, panel revision:
// "mobile numbers in +63 format; number fields take only numbers, name
// fields only letters"). The browser side is assets/js/input-guard.js,
// which stops wrong characters while typing; these are the same rules on
// the server, so a form can't get around them.
//
// MOBILE NUMBERS are saved as +639XXXXXXXXX (059_phone_plus63.sql changed
// the older 09XXXXXXXXX ones). People type the 10 digits after a fixed "+63";
// 09..., 639... and +639... are all accepted and saved the same way.
//
// NAMES: letters (including ñ and accents), spaces, periods, hyphens and
// apostrophes - "Ma. Teresa", "Dela Cruz-Santos", "O'Neil". No digits.

const PHONE_PREFIX = '+63';

/** Any accepted way of writing a PH mobile number -> "+639171234567", or null. */
function phone_normalize(?string $value): ?string
{
    $v = preg_replace('/[\s\-().]/', '', (string) $value);
    if (preg_match('/^(?:\+?63|0)?(9\d{9})$/', $v, $m)) {
        return PHONE_PREFIX . $m[1];
    }
    return null;
}

/** "+639171234567" -> "+63 917 123 4567" (anything else is shown as it is). */
function phone_display(?string $value): string
{
    $n = phone_normalize($value);
    if ($n === null) {
        return (string) $value;
    }
    return PHONE_PREFIX . ' ' . substr($n, 3, 3) . ' ' . substr($n, 6, 3) . ' ' . substr($n, 9);
}

/** The 10 digits after +63, for filling the input box ("9171234567"), or ''. */
function phone_local(?string $value): string
{
    $n = phone_normalize($value);
    return $n === null ? '' : substr($n, 3);
}

/** The message for a mobile number field, or null when it is fine. */
function phone_error(string $value, bool $required = true): ?string
{
    if (trim($value) === '') {
        return $required ? 'Mobile number is required.' : null;
    }
    return phone_normalize($value) === null ? 'Enter a valid PH mobile number: +63 then 10 digits starting with 9 (e.g. +63 917 123 4567).' : null;
}

/**
 * Searching by mobile number: someone may type it the old way (0917...).
 * Returns the +63 form of what was typed when it looks like the start of a
 * mobile number, so a search can also look for that (null otherwise).
 */
function phone_search_alt(string $q): ?string
{
    $v = preg_replace('/[\s\-().]/', '', $q);
    if (preg_match('/^0(9\d{2,9})$/', $v, $m) || preg_match('/^63(9\d{2,9})$/', $v, $m)) {
        return PHONE_PREFIX . $m[1];
    }
    return null;
}

/** Letters (any language), spaces, periods, hyphens, apostrophes; starts with a letter. */
function name_is_valid(string $value): bool
{
    return (bool) preg_match("/^\\p{L}[\\p{L}\\p{M} .'\\-]*$/u", $value);
}

/** The message for a name field, or null when it is fine. $label e.g. "First name". */
function name_error(string $value, string $label, bool $required = true, int $max = 50): ?string
{
    $value = trim($value);
    if ($value === '') {
        return $required ? "{$label} is required." : null;
    }
    if (mb_strlen($value) > $max) {
        return "{$label} can be at most {$max} characters.";
    }
    if (!name_is_valid($value)) {
        return "{$label} can only have letters, spaces, periods (.), hyphens (-) and apostrophes (').";
    }
    return null;
}

/** Digits only, $min..$max of them. */
function digits_are_valid(string $value, int $min, int $max): bool
{
    return (bool) preg_match('/^\d{' . $min . ',' . $max . '}$/', $value);
}

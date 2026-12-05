<?php
// includes/reference_number.php
// Formats an appointment's database ID into a human-readable reference
// number patients and front-desk staff can use to look up an appointment
// quickly — much faster than searching by name.
//
// Format: GM-YYYY-NNNNNN-<32 hex characters>
//   GM     = GabayMed
//   YYYY   = year the appointment was CREATED (not the visit date),
//            since that's what determines which "batch" of IDs it falls in
//   NNNNNN = appointment_id, zero-padded to 6 digits
//   The signature is the first 128 bits of an HMAC-SHA256 over the prefix,
//   keyed with a server-side secret.
//
// Previously issued 4-character references remain accepted by authenticated
// staff workflows; the public visit lookup rejects those legacy references.
//
// SECRET SOURCE: loaded from .env via config/env.php (REFERENCE_NUMBER_SECRET).
// Copy .env.example to .env and generate a real value with:
//   php -r "echo bin2hex(random_bytes(32));"
// If .env isn't set up yet, this falls back to a placeholder so local dev
// doesn't hard-crash — but that fallback is NOT safe to deploy with, since
// its value is visible to anyone with this source code. The warning below
// makes that impossible to miss instead of failing silently.
require_once __DIR__ . '/../config/env.php';

if (!defined('REFERENCE_NUMBER_SECRET')) {
    $secret = getenv('REFERENCE_NUMBER_SECRET');

    if ($secret === false || $secret === '') {
        trigger_error(
            'REFERENCE_NUMBER_SECRET is not set in .env — using an insecure ' .
                'placeholder. Reference numbers can be forged by anyone with this ' .
                'source code. Copy .env.example to .env and set a real secret ' .
                'before deploying.',
            E_USER_WARNING
        );
        $secret = 'CHANGE_THIS_TO_A_LONG_RANDOM_SECRET_BEFORE_PRODUCTION';
    }

    define('REFERENCE_NUMBER_SECRET', $secret);
}

function reference_signature($base)
{
    return strtoupper(substr(hash_hmac('sha256', $base, REFERENCE_NUMBER_SECRET), 0, 32));
}

function legacy_reference_signature($base)
{
    return strtoupper(substr(hash_hmac('sha256', $base, REFERENCE_NUMBER_SECRET), 0, 4));
}

function reference_signature_matches($base, $submitted_signature, bool $allow_legacy)
{
    if (strlen($submitted_signature) === 32) {
        return hash_equals(reference_signature($base), $submitted_signature);
    }

    return $allow_legacy
        && strlen($submitted_signature) === 4
        && hash_equals(legacy_reference_signature($base), $submitted_signature);
}

function format_appointment_reference($appointment_id, $created_at)
{
    $year = date('Y', strtotime($created_at));
    $padded_id = str_pad($appointment_id, 6, '0', STR_PAD_LEFT);
    $base = "GM-{$year}-{$padded_id}";
    return "{$base}-" . reference_signature($base);
}

// Reverses format_appointment_reference(): given a reference number a
// patient or front-desk staff typed/scanned, extract the appointment_id
// — but only if the signature actually checks out. A string that merely
// LOOKS like a reference (right shape, wrong/guessed digits) will fail
// here and return null, since its signature won't match.
function parse_appointment_reference($reference, bool $allow_legacy = true)
{
    $reference = trim($reference);

    if (!preg_match('/^(GM-\d{4}-(\d{6}))-([A-F0-9]{32}|[A-F0-9]{4})$/', $reference, $matches)) {
        return null;
    }

    $base = $matches[1];
    $appointment_id = (int) $matches[2];
    $submitted_signature = $matches[3];

    if (!reference_signature_matches($base, $submitted_signature, $allow_legacy)) {
        return null;
    }

    return $appointment_id;
}

// Confirms a reference number actually belongs to the given appointment
// (i.e. re-derives it from the appointment's own data and compares),
// rather than just trusting that the id + signature parsed out of it are
// internally consistent. Catches a reference copied from a different
// record whose id/signature both happen to be individually valid.
function verify_appointment_reference($reference, $appointment_id, $created_at, bool $allow_legacy = true)
{
    $reference = trim($reference);
    if (hash_equals(format_appointment_reference($appointment_id, $created_at), $reference)) {
        return true;
    }

    if (!$allow_legacy) {
        return false;
    }

    $year = date('Y', strtotime($created_at));
    $padded_id = str_pad($appointment_id, 6, '0', STR_PAD_LEFT);
    $base = "GM-{$year}-{$padded_id}";
    return hash_equals($base . '-' . legacy_reference_signature($base), $reference);
}

// CONFINEMENT REFERENCES (2026-09-05): confinements aren't appointments —
// no appointment_id, no visit slot — so they need their own reference
// scheme rather than reusing format_appointment_reference(). Same HMAC
// approach, same secret, but prefixed "GMC-" (GabayMed Confinement)
// instead of "GM-" so the two are visually distinct and, more
// importantly, so staff/dispense-stock.php's lookup can tell which kind
// of reference was typed in before it knows which table to query.
// "GMC-" can never be mistaken for a valid "GM-..." appointment reference
// or vice versa: parse_appointment_reference() requires "GM-" followed
// immediately by 4 digits, which "GMC-" (a C in that position) never
// satisfies, and the reverse holds for parse_confinement_reference() below.
//
// Format: GMC-YYYY-NNNNNN-<32 hex characters>
//   YYYY   = year the confinement record was CREATED
//   NNNNNN = confinement_id, zero-padded to 6 digits
//   The signature is the first 128 bits of an HMAC-SHA256 over the prefix.
function format_confinement_reference($confinement_id, $created_at)
{
    $year = date('Y', strtotime($created_at));
    $padded_id = str_pad($confinement_id, 6, '0', STR_PAD_LEFT);
    $base = "GMC-{$year}-{$padded_id}";
    return "{$base}-" . reference_signature($base);
}

function parse_confinement_reference($reference, bool $allow_legacy = true)
{
    $reference = trim($reference);

    if (!preg_match('/^(GMC-\d{4}-(\d{6}))-([A-F0-9]{32}|[A-F0-9]{4})$/', $reference, $matches)) {
        return null;
    }

    $base = $matches[1];
    $confinement_id = (int) $matches[2];
    $submitted_signature = $matches[3];

    if (!reference_signature_matches($base, $submitted_signature, $allow_legacy)) {
        return null;
    }

    return $confinement_id;
}

function verify_confinement_reference($reference, $confinement_id, $created_at, bool $allow_legacy = true)
{
    $reference = trim($reference);
    if (hash_equals(format_confinement_reference($confinement_id, $created_at), $reference)) {
        return true;
    }

    if (!$allow_legacy) {
        return false;
    }

    $year = date('Y', strtotime($created_at));
    $padded_id = str_pad($confinement_id, 6, '0', STR_PAD_LEFT);
    $base = "GMC-{$year}-{$padded_id}";
    return hash_equals($base . '-' . legacy_reference_signature($base), $reference);
}

// LAB REQUEST NUMBERS (2026-09-23, migrations/035_laboratory_role_and_sections.sql):
// the parent lab_requests row a doctor's multi-test order is grouped
// under. Shown on the lab queue, print slips and the patient's Lab Orders
// page so everyone refers to the same order the same way.
//
// Format: LR-NNNN - lab_request_id zero-padded to 4 digits. Past 9999 it
// simply grows (LR-10000), it never wraps or collides.
//
// Why plain, not HMAC-signed like GM-/GMC- above: those two are LOOKUP
// keys - someone types one in (lookup-visit.php, dispense-stock.php) and
// the system pulls up the record, so a guessable one would be a way in.
// LR numbers are display-only; nothing looks a request up by its number.
// If that ever changes, sign it the same way as the two above first.
//
// Derived from the auto-increment id rather than COUNT(*)+1 (the PR-/PO-
// pattern), so two doctors ordering at the same moment can never be
// handed the same number. Stored in lab_requests.request_no right after
// the insert so it can be searched/sorted in SQL.
function format_lab_request_number($lab_request_id)
{
    return 'LR-' . str_pad((int) $lab_request_id, 4, '0', STR_PAD_LEFT);
}

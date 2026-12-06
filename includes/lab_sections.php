<?php
// includes/lab_sections.php
// Laboratory sections (Hematology, Clinical Chemistry, ...) and the
// keyword map that routes a test to one. Added 2026-09-23 with
// migrations/035_laboratory_role_and_sections.sql.
//
// Used by scripts/backfill-lab-requests.php, laboratory/queue.php and
// queue-actions.php (who can see/handle which test), and by the
// doctor-side order forms in Phase 4 (same map, so a test lands in the
// same section whether it was ordered before or after the rework).
//
// The keywords live in lab_sections.match_keywords, not in this file, so
// adding a section (e.g. Histopathology) is a data change only.
//
// Matching rules - conservative on purpose, a wrong section is worse than
// none because the test silently disappears from the right tech's queue:
//   - case-insensitive, whole-word/phrase ("bun" matches "Creatinine, BUN"
//     but not "bundle"; "hcg" matches "Beta-hCG")
//   - inactive sections are ignored
//   - a hit inside a longer hit from another section is dropped
//     ("Hemoglobin A1c" is Chemistry, not Hematology - see below)
//   - exactly one section matching  -> that section
//   - no section matching           -> NULL, reason 'no_match'
//   - two or more sections matching -> NULL, reason 'ambiguous'
//     (never "first one wins" - that's a guess dressed up as a rule)

/**
 * Active sections, in display order, with their parsed keyword lists.
 * Cached per request - the list is tiny and read on every order.
 *
 * @return array<int, array{section_id:int, code:string, name:string, keywords:string[]}>
 *         keyed by section_id
 */
function get_lab_sections(mysqli $conn, bool $refresh = false): array
{
    static $cache = null;
    if ($cache !== null && !$refresh) {
        return $cache;
    }

    $cache = [];
    $result = $conn->query(
        "SELECT section_id, code, name, match_keywords
         FROM lab_sections
         WHERE is_active = 1
         ORDER BY sort_order ASC, name ASC"
    );
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $keywords = [];
            foreach (explode(',', (string) $row['match_keywords']) as $keyword) {
                $keyword = strtolower(trim($keyword));
                if ($keyword !== '') {
                    $keywords[] = $keyword;
                }
            }
            $cache[(int) $row['section_id']] = [
                'section_id' => (int) $row['section_id'],
                'code' => $row['code'],
                'name' => $row['name'],
                'keywords' => $keywords,
            ];
        }
    }
    return $cache;
}

/**
 * Every whole-word/phrase occurrence of $keywordLower in $haystackLower,
 * as [start, end) offsets. \b doesn't behave next to non-word characters
 * (e.g. "beta-hcg"), so the boundaries are spelled out as "not a letter
 * or digit" instead.
 *
 * @return array<int, array{0:int, 1:int}>
 */
function lab_keyword_spans(string $haystackLower, string $keywordLower): array
{
    $pattern = '/(?<![a-z0-9])' . preg_quote($keywordLower, '/') . '(?![a-z0-9])/';
    $spans = [];
    if (preg_match_all($pattern, $haystackLower, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[0] as [$text, $offset]) {
            $spans[] = [$offset, $offset + strlen($text)];
        }
    }
    return $spans;
}

/**
 * Routes one test name to a section.
 *
 * A keyword hit that sits entirely inside a LONGER hit from another
 * section is dropped first - the more specific phrase describes the test
 * better. "Hemoglobin A1c" hits Hematology's "hemoglobin" and Clinical
 * Chemistry's "hemoglobin a1c"; the first is part of the second, so it's
 * Clinical Chemistry. That's not a tie-break: two hits that merely sit
 * side by side ("Blood Typing / Urinalysis") both survive and the result
 * is 'ambiguous'.
 *
 * @return array{section_id: ?int, reason: string, matched: string[]}
 *   reason is 'matched', 'no_match' or 'ambiguous'; matched lists the
 *   codes of every section that still hit (so the review log can say which).
 */
function match_lab_section(mysqli $conn, string $testName): array
{
    $haystack = strtolower($testName);
    $sections = get_lab_sections($conn);

    $hits = []; // [section_id, start, end]
    foreach ($sections as $section) {
        foreach ($section['keywords'] as $keyword) {
            foreach (lab_keyword_spans($haystack, $keyword) as [$start, $end]) {
                $hits[] = [$section['section_id'], $start, $end];
            }
        }
    }

    $surviving = [];
    foreach ($hits as $i => [$sectionId, $start, $end]) {
        foreach ($hits as $j => [$otherId, $otherStart, $otherEnd]) {
            $inside = $otherStart <= $start && $end <= $otherEnd && ($otherEnd - $otherStart) > ($end - $start);
            if ($i !== $j && $otherId !== $sectionId && $inside) {
                continue 2;
            }
        }
        $surviving[$sectionId] = $sections[$sectionId]['code'];
    }

    if (count($surviving) === 1) {
        return ['section_id' => (int) array_key_first($surviving), 'reason' => 'matched', 'matched' => array_values($surviving)];
    }
    return [
        'section_id' => null,
        'reason' => empty($surviving) ? 'no_match' : 'ambiguous',
        'matched' => array_values($surviving),
    ];
}

// ---------------------------------------------------------------------------
// Who handles what (laboratory/queue.php + queue-actions.php, 2026-09-23)
// ---------------------------------------------------------------------------
//
// A tech with users.lab_section_id set sees and handles their own
// section's tests. A tech with it NULL (unassigned) sees every section.
//
// Tests with section_id NULL are visible to EVERY tech, assigned or not.
// Those are tests the keyword map couldn't place (ECG, ambiguous names)
// and, until Phase 4, every newly ordered test. If they were shown only
// to unassigned techs, then the day every tech has a section, those
// tests would be on nobody's queue and never get done - so they go to
// everyone, clearly marked "Unassigned", and whoever takes it takes it.

/**
 * The signed-in tech's assigned section, read fresh from the database
 * (not the session) so an admin reassignment applies on the next page
 * load. Returns null for an unassigned tech, or when the assigned
 * section has since been deactivated - an inactive section's tech falls
 * back to seeing everything rather than a queue that can never fill.
 *
 * @return array{section_id:int, name:string}|null
 */
function get_lab_user_section(mysqli $conn, int $userId): ?array
{
    $stmt = $conn->prepare(
        "SELECT ls.section_id, ls.name
         FROM users u
         JOIN lab_sections ls ON ls.section_id = u.lab_section_id AND ls.is_active = 1
         WHERE u.user_id = ?"
    );
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $row ? ['section_id' => (int) $row['section_id'], 'name' => $row['name']] : null;
}

/**
 * Whether a tech (their section id, or null = unassigned) may see and
 * act on a test (its section id, or null = a test no section's keywords
 * matched, e.g. Chest X-Ray, ECG). Same rule the queue's SQL filter
 * applies, kept here so the action endpoint and the new-request
 * notifications enforce exactly what the page shows.
 *
 * STRICT BY SECTION (2026-09-27, panel revision): a section tech handles
 * ONLY their own section's tests - all Hematology tests go to the
 * Hematology accounts, and nothing else does. Tests with no section go
 * only to unassigned ("All Sections") techs; they used to be shown to
 * every tech. An unassigned tech still sees everything.
 */
function lab_section_can_handle(?int $techSectionId, ?int $testSectionId): bool
{
    if ($techSectionId === null) {
        return true;
    }
    return $testSectionId !== null && $techSectionId === $testSectionId;
}

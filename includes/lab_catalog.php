<?php
// includes/lab_catalog.php
// The lab test catalog's OMCDH LF-001 details (2026-12-08,
// sql/lab_catalog_omcdh_lf001_2026-12-08.sql):
//   * price            - the request form's price in pesos, information only
//                        (no billing). Shown in the doctor's test picker, the
//                        request and the request slip; lab_orders.price keeps
//                        the price at the time of ordering.
//   * run_days         - 'TUE,FRI': the days the lab runs the test (NULL =
//                        every day). Picker: "Every Tue & Fri"; lab queue: the
//                        next run date.
//   * requires_fasting - the request then needs Fasting / Non-fasting
//                        (lab_requests.fasting); the queue warns when a
//                        fasting specimen is collected after the 9:00 AM
//                        cut-off.
//   * is_composite     - Chem 5 / 8 / 10: a panel made of other tests
//                        (lab_test_components), chosen by the admin.

// Always loaded with require_once.
const LAB_FASTING_CHOICES = ['fasting' => 'Fasting', 'non_fasting' => 'Non-fasting'];
// Printed on OMCDH LF-001 next to the Fasting box.
const LAB_FASTING_NOTE = 'Fasting 8–10 hours (11 PM last meal), 7 AM blood collection, cut-off 9:00 AM';
const LAB_FASTING_CUTOFF = '09:00';
// Week order; the stored value is these codes joined by commas.
const LAB_RUN_DAYS = ['MON' => 'Mon', 'TUE' => 'Tue', 'WED' => 'Wed', 'THU' => 'Thu', 'FRI' => 'Fri', 'SAT' => 'Sat', 'SUN' => 'Sun'];

/** 'TUE,FRI' (any order / case / spaces) -> ['TUE', 'FRI'] in week order. */
function lab_run_days_list(?string $runDays): array
{
    $given = array_map('trim', explode(',', strtoupper((string) $runDays)));
    return array_values(array_filter(array_keys(LAB_RUN_DAYS), fn($d) => in_array($d, $given, true)));
}

/** Posted checkboxes (or a string) -> 'TUE,FRI', or null for every day / none. */
function lab_run_days_normalize($days): ?string
{
    $list = lab_run_days_list(is_array($days) ? implode(',', $days) : (string) $days);
    return ($list && count($list) < 7) ? implode(',', $list) : null;
}

/** 'TUE,FRI' -> "Every Tue & Fri"; 'MON,WED,FRI' -> "Every Mon, Wed & Fri"; '' -> ''. */
function lab_run_days_label(?string $runDays): string
{
    $names = array_map(fn($d) => LAB_RUN_DAYS[$d], lab_run_days_list($runDays));
    if (!$names) {
        return '';
    }
    $last = array_pop($names);
    return 'Every ' . ($names ? implode(', ', $names) . ' & ' : '') . $last;
}

/** The next date (today included) the test is run, 'Y-m-d'; null = every day. */
function lab_next_run_date(?string $runDays, ?string $from = null): ?string
{
    $list = lab_run_days_list($runDays);
    if (!$list) {
        return null;
    }
    $d = new DateTime($from ?? 'today');
    for ($i = 0; $i < 7; $i++) {
        if (in_array(strtoupper($d->format('D')), $list, true)) {
            return $d->format('Y-m-d');
        }
        $d->modify('+1 day');
    }
    return null;
}

/** 350 -> "₱350", 2800 -> "₱2,800", 12.5 -> "₱12.50", null -> ''. */
function lab_peso($price): string
{
    if ($price === null || $price === '') {
        return '';
    }
    $p = (float) $price;
    return '₱' . number_format($p, floor($p) == $p ? 0 : 2);
}

/** "Fasting" / "Non-fasting" / '' */
function lab_fasting_label(?string $fasting): string
{
    return LAB_FASTING_CHOICES[(string) $fasting] ?? '';
}

/** True when a specimen collected at $collectedAt is after the fasting cut-off. */
function lab_fasting_late(?string $collectedAt): bool
{
    return $collectedAt !== null && $collectedAt !== '' && date('H:i', strtotime($collectedAt)) > LAB_FASTING_CUTOFF;
}

// In-house / referred out (2026-12-10, sql/lab_in_house_referred_lf001_2026-12-10.sql):
// the tests on OMCDH LF-001 are done at OMCDH; every other lab test is
// referred out (lab_tests.performed_where / referred_to).
const LAB_REFERRED_GROUP = 'Referred out (done outside OMCDH)';
const LAB_REFERRED_DEFAULT_PLACE = 'Outside laboratory';

/**
 * Is this lab order done outside OMCDH? Yes once the lab has referred it
 * out (referred_at); no once the lab has worked on it here (sample
 * collected or results entered); otherwise what the catalog says
 * (performed_where). Expects keys referred_at, collected_at, entered_at,
 * performed_where (any may be missing).
 */
function lab_order_is_referred(array $o): bool
{
    if (!empty($o['referred_at'])) {
        return true;
    }
    if (!empty($o['collected_at']) || !empty($o['entered_at'])) {
        return false;
    }
    return ($o['performed_where'] ?? 'in_house') === 'referred';
}

/** Where a referred order is done: the lab's own entry, else the catalog's, else "Outside laboratory". */
function lab_order_referred_place(array $o): string
{
    foreach (['referred_to', 'default_referred_to', 'catalog_referred_to'] as $k) {
        if (trim((string) ($o[$k] ?? '')) !== '') {
            return trim((string) $o[$k]);
        }
    }
    return LAB_REFERRED_DEFAULT_PLACE;
}

/**
 * What the doctors' order forms need: the active tests - in-house ones
 * first (section, then the form's order), then the referred-out ones - and
 * per test name its price, run days, fasting flag and, for a referred-out
 * test, where it is done.
 *
 * @return array{names: string[], info: array<string, array{price: string, amount: ?float, days: string, fasting: bool, referred: bool, where: string}>}
 */
function lab_picker_catalog(mysqli $conn): array
{
    $names = [];
    $info = [];
    $res = $conn->query(
        "SELECT t.test_name, t.price, t.run_days, t.requires_fasting, t.performed_where, t.referred_to
         FROM lab_tests t
         LEFT JOIN lab_sections s ON s.section_id = t.section_id
         WHERE t.is_active = 1
         ORDER BY t.performed_where = 'referred', s.sort_order IS NULL, s.sort_order, t.sort_order, t.test_name"
    );
    while ($r = $res->fetch_assoc()) {
        $referred = $r['performed_where'] === 'referred';
        $names[] = $r['test_name'];
        $info[$r['test_name']] = [
            'price' => lab_peso($r['price']),
            'amount' => $r['price'] !== null ? (float) $r['price'] : null,
            'days' => lab_run_days_label($r['run_days']),
            'fasting' => (int) $r['requires_fasting'] === 1,
            'referred' => $referred,
            'where' => $referred ? (trim((string) $r['referred_to']) ?: LAB_REFERRED_DEFAULT_PLACE) : '',
        ];
    }
    return ['names' => $names, 'info' => $info];
}

/**
 * The block under the lab test rows on the doctors' order forms (OMCDH
 * LF-001): Admitting diagnosis / complaints (prefilled - on the
 * consultation form assets/js/lab-picker.js keeps it in step with the
 * diagnosis / chief complaint until the doctor edits it), Fasting /
 * Non-fasting (shown and required only while a selected test requires
 * fasting), Other tests / remarks, and the information-only total.
 */
function lab_picker_extras_html(string $clinicalInfo = '', bool $followDiagnosis = false): string
{
    $radios = '';
    foreach (LAB_FASTING_CHOICES as $value => $label) {
        $radios .= '<label class="lab-fast-opt"><input type="radio" name="labFasting" value="' . $value . '"> ' . $label . '</label>';
    }
    $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    return '<div class="lab-req-fields">'
        . '<label class="lab-req-field"><span>Admitting diagnosis / complaints</span>'
        . '<input type="text" name="labClinicalInfo" maxlength="255" value="' . $h($clinicalInfo) . '"'
        . ($followDiagnosis ? ' data-lab-follow-dx' : '')
        . ' placeholder="Filled in from the diagnosis or chief complaint" autocomplete="off"></label>'
        . '<label class="lab-req-field"><span>Other tests / remarks</span>'
        . '<input type="text" name="labRemarks" maxlength="255" placeholder="Optional" autocomplete="off"></label>'
        . '</div>'
        . '<fieldset class="lab-fasting" data-lab-fasting hidden>'
        . '<legend>Fasting or non-fasting? <span class="lab-req" aria-hidden="true">*</span></legend>'
        . '<div class="lab-fast-opts">' . $radios . '</div>'
        . '<p class="lab-fast-note">' . $h(LAB_FASTING_NOTE) . '</p>'
        . '</fieldset>'
        . '<p class="lab-total" data-lab-total hidden></p>';
}

/**
 * Laboratory queue: "Runs Tue & Fri · next run today" /
 * "Runs Tue & Fri · next run Fri, Dec 11"; '' for a test run every day.
 */
function lab_queue_schedule(?string $runDays, ?string $today = null): string
{
    $next = lab_next_run_date($runDays, $today);
    if ($next === null) {
        return '';
    }
    $todayYmd = date('Y-m-d', strtotime($today ?? 'today'));
    $days = substr(lab_run_days_label($runDays), strlen('Every '));
    return 'Runs ' . $days . ' · next run ' . ($next === $todayYmd ? 'today' : date('D, M j', strtotime($next)));
}

/**
 * Laboratory queue: a warning when the request says Fasting, the test
 * requires fasting, and the specimen was collected after the 9:00 AM
 * cut-off - or, not collected yet, it is already past the cut-off today.
 * $row needs 'fasting' (lab_requests), 'requires_fasting', 'collected_at', 'status'.
 */
function lab_queue_fasting_warning(array $row, ?string $now = null): string
{
    if (($row['fasting'] ?? null) !== 'fasting' || (int) ($row['requires_fasting'] ?? 0) !== 1) {
        return '';
    }
    $cutoff = date('g:i A', strtotime(LAB_FASTING_CUTOFF));
    if (!empty($row['collected_at'])) {
        return lab_fasting_late($row['collected_at'])
            ? 'Fasting specimen collected ' . date('g:i A', strtotime($row['collected_at'])) . ', after the ' . $cutoff . ' cut-off'
            : '';
    }
    if (($row['status'] ?? '') === 'pending' && date('H:i', strtotime($now ?? 'now')) > LAB_FASTING_CUTOFF) {
        return 'Fasting specimen not collected yet - past the ' . $cutoff . ' cut-off';
    }
    return '';
}

/** A panel's component tests, in order: [['lab_test_id','test_name','is_active'], ...]. */
function lab_test_components(mysqli $conn, int $panelTestId): array
{
    $stmt = $conn->prepare(
        "SELECT t.lab_test_id, t.test_name, t.is_active
         FROM lab_test_components c JOIN lab_tests t ON t.lab_test_id = c.component_test_id
         WHERE c.panel_test_id = ?
         ORDER BY c.sort_order, t.test_name"
    );
    $stmt->bind_param('i', $panelTestId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

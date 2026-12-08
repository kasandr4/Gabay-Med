<?php
// includes/lab_requests.php
// Creating a doctor's lab order the Phase 4 way (2026-09-23, lab rework):
// ONE lab_requests row (LR-####) per submission, with the selected tests
// as its lab_orders children, each routed to a lab section.
//
// Shared by doctor/consultation-process.php (outpatient) and
// doctor/confinement-lab-order-process.php (inpatient) so the two order
// paths can't drift - before this, each inserted N unrelated lab_orders
// rows itself and the "order" only existed as an on-the-fly grouping.
//
// Section per test:
//   - The form sends labTestSection[] alongside labTestName[]. Blank means
//     "Auto": the section is worked out HERE, server-side - the test's own
//     section from the catalog (lab_tests.section_id, 056_lab_results.sql)
//     when it has one, else the same keyword map the backfill used
//     (includes/lab_sections.php). The suggestion shown on the form is only
//     a preview, never trusted.
//   - Any other value is the doctor's manual override and must be an
//     active lab section, or the whole order is rejected.
//   - Auto with no match leaves section_id NULL; the test then shows as
//     "Unassigned" on every lab tech's queue (see lab_sections.php).

//
// OMCDH LF-001 (2026-12-08, sql/lab_catalog_omcdh_lf001_2026-12-08.sql):
//   - each test's price (lab_tests.price, information only) is copied to
//     lab_orders.price when ordered, so a later price change never rewrites
//     an old request or slip;
//   - when any selected test requires fasting, the request needs Fasting /
//     Non-fasting (labFasting), saved as lab_requests.fasting.

require_once __DIR__ . '/lab_sections.php';
require_once __DIR__ . '/reference_number.php';
require_once __DIR__ . '/lab_catalog.php';
require_once __DIR__ . '/lab_request_slip.php';

/**
 * Collects the posted lab test rows, validates each test against the
 * active catalog and each section override against the active sections,
 * and works out the final section per row.
 *
 * @param array $names     $_POST['labTestName']
 * @param array $notes     $_POST['labTestNotes']
 * @param array $sections  $_POST['labTestSection'] ('' = auto)
 * @param string $fasting  $_POST['labFasting']: 'fasting' | 'non_fasting' | ''
 * @return array{rows: array, error: ?string, fasting: ?string}
 *   rows: [['test_name','notes','lab_test_id','section_id','price'], ...] -
 *   empty rows (no test picked) are dropped, same as before.
 *   fasting: the request's choice - required (else an error) when any
 *   selected test requires fasting; null when none does.
 */
function collect_lab_order_rows(mysqli $conn, array $names, array $notes, array $sections, string $fasting = ''): array
{
    $rows = [];
    foreach ($names as $i => $name) {
        $name = trim((string) $name);
        if ($name === '') {
            continue;
        }
        $rows[] = [
            'test_name' => $name,
            'notes' => trim((string) ($notes[$i] ?? '')),
            'section_raw' => trim((string) ($sections[$i] ?? '')),
        ];
    }
    if (empty($rows)) {
        return ['rows' => [], 'error' => null, 'fasting' => null];
    }

    // Every selected test must exist in the active lab_tests catalog; the
    // catalog id is stored alongside the test_name snapshot.
    $catalog = [];
    $catalogSection = [];
    $catalogPrice = [];
    $catalogFasting = [];
    $result = $conn->query("SELECT lab_test_id, test_name, section_id, price, requires_fasting FROM lab_tests WHERE is_active = 1");
    if ($result) {
        while ($r = $result->fetch_assoc()) {
            $catalog[$r['test_name']] = (int) $r['lab_test_id'];
            $catalogSection[$r['test_name']] = $r['section_id'] !== null ? (int) $r['section_id'] : null;
            $catalogPrice[$r['test_name']] = $r['price'] !== null ? (string) $r['price'] : null;
            $catalogFasting[$r['test_name']] = (int) $r['requires_fasting'] === 1;
        }
    }

    $activeSections = get_lab_sections($conn);
    $needsFasting = false;

    foreach ($rows as $i => $row) {
        if (!isset($catalog[$row['test_name']])) {
            return ['rows' => [], 'error' => "One of the selected lab tests is no longer available. Please review the lab tests.", 'fasting' => null];
        }
        $rows[$i]['lab_test_id'] = $catalog[$row['test_name']];
        $rows[$i]['price'] = $catalogPrice[$row['test_name']];
        $needsFasting = $needsFasting || $catalogFasting[$row['test_name']];

        if ($row['section_raw'] === '') {
            $own = $catalogSection[$row['test_name']] ?? null;
            $rows[$i]['section_id'] = ($own !== null && isset($activeSections[$own])) ? $own : match_lab_section($conn, $row['test_name'])['section_id'];
        } else {
            $sectionId = ctype_digit($row['section_raw']) ? (int) $row['section_raw'] : 0;
            if (!isset($activeSections[$sectionId])) {
                return ['rows' => [], 'error' => "One of the selected lab sections is no longer available. Please review the lab tests.", 'fasting' => null];
            }
            $rows[$i]['section_id'] = $sectionId;
        }
        unset($rows[$i]['section_raw']);
    }

    // Fasting / Non-fasting: required when a selected test needs fasting.
    $fastingValue = null;
    if ($needsFasting) {
        if (!isset(LAB_FASTING_CHOICES[$fasting])) {
            return ['rows' => [], 'error' => "Please choose Fasting or Non-fasting for the lab request (a selected test requires fasting).", 'fasting' => null];
        }
        $fastingValue = $fasting;
    }

    return ['rows' => $rows, 'error' => null, 'fasting' => $fastingValue];
}

/**
 * Writes one lab request and its tests. Does NOT open or commit a
 * transaction - the caller owns it, so the consultation save keeps its
 * appointment claim + consultation + prescriptions + lab order
 * all-or-nothing, and the confinement path wraps just this.
 *
 * Exactly one of $consultationId / $confinementId must be set - the
 * lab_requests CHECK constraint enforces the same thing in the database.
 *
 * @param array $rows from collect_lab_order_rows()
 * @param ?string $fasting from collect_lab_order_rows(): 'fasting' | 'non_fasting' | null
 * @param ?string $clinicalInfo LF-001 "Admitting diagnosis / complaints" (2026-12-08)
 * @param ?string $remarks      LF-001 "Other tests / remarks"
 * @return array{lab_request_id:int, request_no:string, lab_order_ids:int[]}
 */
function create_lab_request(mysqli $conn, int $patientId, int $doctorId, ?int $consultationId, ?int $confinementId, array $rows, ?string $fasting = null, ?string $clinicalInfo = null, ?string $remarks = null): array
{
    $fasting = isset(LAB_FASTING_CHOICES[(string) $fasting]) ? $fasting : null;
    $clinicalInfo = lab_request_text($clinicalInfo);
    $remarks = lab_request_text($remarks);
    $stmt = $conn->prepare(
        "INSERT INTO lab_requests (patient_id, doctor_id, consultation_id, confinement_id, fasting, clinical_info, remarks)
         VALUES (?, ?, ?, ?, ?, ?, ?)"
    );
    $stmt->bind_param("iiiisss", $patientId, $doctorId, $consultationId, $confinementId, $fasting, $clinicalInfo, $remarks);
    $stmt->execute();
    $requestId = (int) $conn->insert_id;
    $stmt->close();

    // Derived from the id, so it can only be set after the insert
    // (format_lab_request_number() in includes/reference_number.php).
    $requestNo = format_lab_request_number($requestId);
    $stmt = $conn->prepare("UPDATE lab_requests SET request_no = ? WHERE lab_request_id = ?");
    $stmt->bind_param("si", $requestNo, $requestId);
    $stmt->execute();
    $stmt->close();

    $orderIds = [];
    $stmt = $conn->prepare(
        "INSERT INTO lab_orders
            (lab_request_id, consultation_id, confinement_id, patient_id, doctor_id, lab_test_id, section_id, test_name, price, notes)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    foreach ($rows as $row) {
        $notesValue = $row['notes'] === '' ? null : $row['notes'];
        $labTestId = $row['lab_test_id'];
        $sectionId = $row['section_id'];
        $testName = $row['test_name'];
        $price = $row['price'] ?? null;
        $stmt->bind_param(
            "iiiiiiisss",
            $requestId,
            $consultationId,
            $confinementId,
            $patientId,
            $doctorId,
            $labTestId,
            $sectionId,
            $testName,
            $price,
            $notesValue
        );
        $stmt->execute();
        // insert_id is a connection property - read it right after each
        // execute(), before the next iteration overwrites it.
        $orderIds[] = (int) $conn->insert_id;
    }
    $stmt->close();

    return ['lab_request_id' => $requestId, 'request_no' => $requestNo, 'lab_order_ids' => $orderIds];
}

/**
 * What the order forms need for their per-test Section dropdown: every
 * active section, and the section the keyword map would pick for each
 * active catalog test (null = no confident match). The form uses the
 * second list only to label the "Auto" option - the real decision is
 * made again server-side in collect_lab_order_rows().
 *
 * @return array{sections: array<int, array{id:int, name:string}>, suggested: array<string, ?int>}
 */
function lab_order_form_section_data(mysqli $conn): array
{
    $sections = [];
    foreach (get_lab_sections($conn) as $s) {
        $sections[] = ['id' => $s['section_id'], 'name' => $s['name']];
    }

    $suggested = [];
    $active = get_lab_sections($conn);
    $result = $conn->query("SELECT test_name, section_id FROM lab_tests WHERE is_active = 1");
    if ($result) {
        while ($r = $result->fetch_assoc()) {
            $own = $r['section_id'] !== null ? (int) $r['section_id'] : null;
            $suggested[$r['test_name']] = ($own !== null && isset($active[$own])) ? $own : match_lab_section($conn, $r['test_name'])['section_id'];
        }
    }

    return ['sections' => $sections, 'suggested' => $suggested];
}

<?php
require_once __DIR__ . '/favicon.php';
// includes/lab_request_slip.php
// The lab request as on OMCDH's paper form LF-001 (2026-12-08,
// sql/lab_request_lf001_2026-12-08.sql; docs/omcdh-lab-forms/request-form.jpg).
//
//   * Station          Out-patient (a consultation's request) / In-patient
//                      (a confinement's request) - not stored.
//   * Admitting diagnosis / complaints (lab_requests.clinical_info) and
//     Other tests / remarks (lab_requests.remarks) - from the order forms.
//   * Lab number = LR-####; Sample ID = YY-NNNNN, one per request, given at
//     the lab's first "Sample collected" on any of its tests (numbers
//     restart every year, lab_sample_counters).
//   * Request tracking: received (lab_requests.received_by/_at, the lab's
//     first "Sample collected" or "Refer out"), collected by/at (the
//     earliest lab_orders.collected_at and who collected it), encoded
//     by/at (the latest lab_orders.entered_at and who entered it).
//   * The printed slip: one LF-001 page per request - doctor/, patient/ and
//     laboratory/ print pages all use lab_request_slip_document().

require_once __DIR__ . '/lab_catalog.php';
require_once __DIR__ . '/hospital_info.php';

const LAB_CONFORME_FIL = 'Ipinaalam at naunawaan ko ang tungkol sa eksaminasyon na gagawin sa akin, mga pamamaraan at proseso, pati na rin ang kaukulang bayarin na napapaloob dito.';
const LAB_CONFORME_EN = 'I have been informed about and understand the examination to be performed on me, including the procedures involved and the corresponding fees.';
// The hospital's own logo (right of the seal on LF-001): shown once this
// file exists.
const LAB_SLIP_LOGO = 'assets/img/omcdh-logo.png';

/** "Out-patient" / "In-patient" from a request (or order) row. */
function lab_request_station(array $row): string
{
    return !empty($row['confinement_id']) ? 'In-patient' : 'Out-patient';
}

/** Trim and cut a free-text request field to its column size; '' -> null. */
function lab_request_text(?string $value, int $max = 255): ?string
{
    $value = trim(preg_replace('/\s+/u', ' ', (string) $value));
    return $value === '' ? null : mb_substr($value, 0, $max);
}

/** Admitting diagnosis / complaints for a consultation: its diagnoses, else the chief complaint. */
function lab_clinical_info_from(array $diagnosisNames, ?string $chiefComplaint): ?string
{
    $names = array_values(array_filter(array_map(fn($n) => trim((string) $n), $diagnosisNames), 'strlen'));
    return lab_request_text($names ? implode('; ', array_unique($names)) : (string) $chiefComplaint);
}

/**
 * Admitting diagnosis / complaints for a confinement: the consultation that
 * admitted the patient (the latest "Admitted" consultation on or before the
 * day of admission) - its diagnoses, else its chief complaint. Falls back
 * to the stay's last lab request. '' when nothing is on file.
 */
function lab_confinement_clinical_info(mysqli $conn, int $confinementId): string
{
    $stmt = $conn->prepare(
        "SELECT c.consultation_id, c.chief_complaint
         FROM confinements cf
         JOIN consultations c ON c.patient_id = cf.patient_id AND c.outcome = 'admitted'
                             AND DATE(c.created_at) <= cf.date_confined
         WHERE cf.confinement_id = ?
         ORDER BY c.created_at DESC, c.consultation_id DESC LIMIT 1"
    );
    $stmt->bind_param('i', $confinementId);
    $stmt->execute();
    $consult = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($consult) {
        $names = [];
        $res = $conn->query("SELECT name FROM consultation_diagnoses WHERE consultation_id = " . (int) $consult['consultation_id'] . " ORDER BY sort_order, id");
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $names[] = $r['name'];
            }
        }
        $info = lab_clinical_info_from($names, $consult['chief_complaint']);
        if ($info !== null) {
            return $info;
        }
    }
    $stmt = $conn->prepare("SELECT clinical_info FROM lab_requests WHERE confinement_id = ? AND clinical_info IS NOT NULL ORDER BY lab_request_id DESC LIMIT 1");
    $stmt->bind_param('i', $confinementId);
    $stmt->execute();
    $last = $stmt->get_result()->fetch_row();
    $stmt->close();
    return (string) ($last[0] ?? '');
}

/** "Request received": the first time only. */
function lab_mark_request_received(mysqli $conn, ?int $requestId, int $staffId): void
{
    if (!$requestId) {
        return;
    }
    $stmt = $conn->prepare("UPDATE lab_requests SET received_by = ?, received_at = NOW() WHERE lab_request_id = ? AND received_at IS NULL");
    $stmt->bind_param('ii', $staffId, $requestId);
    $stmt->execute();
    $stmt->close();
}

/**
 * The request's Sample ID, given now if it has none: "26-00001" - the
 * year's next number (lab_sample_counters). Call inside the caller's
 * transaction: the request row and the year's counter are locked until it
 * commits, so two techs can't get the same number.
 */
function lab_assign_sample_id(mysqli $conn, ?int $requestId): ?string
{
    if (!$requestId) {
        return null;
    }
    $stmt = $conn->prepare("SELECT sample_id FROM lab_requests WHERE lab_request_id = ? FOR UPDATE");
    $stmt->bind_param('i', $requestId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_row();
    $stmt->close();
    if (!$row) {
        return null;
    }
    if ($row[0] !== null && $row[0] !== '') {
        return $row[0];
    }
    $year = (int) date('Y');
    $stmt = $conn->prepare("INSERT INTO lab_sample_counters (sample_year, last_no) VALUES (?, 1) ON DUPLICATE KEY UPDATE last_no = last_no + 1");
    $stmt->bind_param('i', $year);
    $stmt->execute();
    $stmt->close();
    $no = (int) $conn->query("SELECT last_no FROM lab_sample_counters WHERE sample_year = " . $year)->fetch_row()[0];
    $sampleId = sprintf('%02d-%05d', $year % 100, $no);
    $stmt = $conn->prepare("UPDATE lab_requests SET sample_id = ? WHERE lab_request_id = ?");
    $stmt->bind_param('si', $sampleId, $requestId);
    $stmt->execute();
    $stmt->close();
    return $sampleId;
}

/**
 * Request tracking for some requests: [lab_request_id => [received_at,
 * received_by, collected_at, collected_by, encoded_at, encoded_by]] -
 * names are "First Last", times are 'Y-m-d H:i:s' or null.
 *
 * @param int[] $requestIds
 */
function lab_request_tracking(mysqli $conn, array $requestIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $requestIds))));
    if (!$ids) {
        return [];
    }
    $in = implode(',', $ids);
    $out = [];
    $res = $conn->query(
        "SELECT r.lab_request_id, r.received_at, TRIM(CONCAT(IFNULL(ru.first_name, ''), ' ', IFNULL(ru.last_name, ''))) AS received_by
         FROM lab_requests r LEFT JOIN users ru ON ru.user_id = r.received_by
         WHERE r.lab_request_id IN ($in)"
    );
    while ($r = $res->fetch_assoc()) {
        $out[(int) $r['lab_request_id']] = [
            'received_at' => $r['received_at'], 'received_by' => $r['received_by'] ?: null,
            'collected_at' => null, 'collected_by' => null, 'encoded_at' => null, 'encoded_by' => null,
        ];
    }
    $res = $conn->query(
        "SELECT o.lab_request_id, o.collected_at, o.entered_at,
                TRIM(CONCAT(IFNULL(a.first_name, ''), ' ', IFNULL(a.last_name, ''))) AS collector,
                TRIM(CONCAT(IFNULL(e.first_name, ''), ' ', IFNULL(e.last_name, ''))) AS encoder
         FROM lab_orders o
         LEFT JOIN users a ON a.user_id = o.accepted_by
         LEFT JOIN users e ON e.user_id = o.entered_by
         WHERE o.lab_request_id IN ($in)
         ORDER BY o.lab_order_id"
    );
    while ($o = $res->fetch_assoc()) {
        $t = &$out[(int) $o['lab_request_id']];
        if ($o['collected_at'] && ($t['collected_at'] === null || $o['collected_at'] < $t['collected_at'])) {
            $t['collected_at'] = $o['collected_at'];
            $t['collected_by'] = $o['collector'] ?: null;
        }
        if ($o['entered_at'] && ($t['encoded_at'] === null || $o['entered_at'] > $t['encoded_at'])) {
            $t['encoded_at'] = $o['entered_at'];
            $t['encoded_by'] = $o['encoder'] ?: null;
        }
        unset($t);
    }
    return $out;
}

/** "Dec 8, 2026 9:42 AM" or ''. */
function lab_slip_datetime(?string $at): string
{
    return $at ? date('M j, Y g:i A', strtotime($at)) : '';
}

/**
 * Everything the slip needs for some lab orders, one entry per lab request
 * (orders from before lab request numbers existed are grouped by their
 * visit / stay). The caller has already checked who may see these orders.
 *
 * @param int[] $orderIds
 * @return array<int, array{request: array, patient: array, doctor: array, tests: array, tracking: array}>
 */
function lab_slip_requests(mysqli $conn, array $orderIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
    if (!$ids) {
        return [];
    }
    $in = implode(',', $ids);
    $res = $conn->query(
        "SELECT lo.lab_order_id, lo.lab_request_id, lo.consultation_id, lo.confinement_id, lo.test_name, lo.price, lo.notes,
                lo.created_at, lo.accepted_by, lo.accepted_at, lo.collected_at, lo.entered_by, lo.entered_at,
                lo.referred_to, lo.referred_at, t.performed_where, t.referred_to AS catalog_referred_to,
                ls.name AS section_name, ls.sort_order AS section_sort,
                lr.request_no, lr.fasting, lr.clinical_info, lr.remarks, lr.received_at, lr.sample_id, lr.priority,
                lr.created_at AS request_created_at,
                pat.first_name AS p_first, pat.middle_name AS p_middle, pat.last_name AS p_last, pat.birthdate AS p_birthdate,
                pat.sex AS p_sex, pat.phone_number AS p_phone, g.phone_number AS g_phone,
                pat.address AS p_address, pat.address_street, pat.address_barangay, pat.address_city, pat.address_province,
                doc.first_name AS d_first, doc.last_name AS d_last, doc.prc_license_no AS d_prc,
                cf.room_location
         FROM lab_orders lo
         LEFT JOIN lab_requests lr ON lr.lab_request_id = lo.lab_request_id
         LEFT JOIN lab_sections ls ON ls.section_id = lo.section_id
         LEFT JOIN lab_tests t ON t.lab_test_id = lo.lab_test_id
         JOIN users pat ON pat.user_id = lo.patient_id
         LEFT JOIN users g ON g.user_id = pat.guardian_id
         LEFT JOIN users doc ON doc.user_id = lo.doctor_id
         LEFT JOIN confinements cf ON cf.confinement_id = lo.confinement_id
         WHERE lo.lab_order_id IN ($in)
         ORDER BY lo.lab_order_id"
    );
    $slips = [];
    while ($r = $res->fetch_assoc()) {
        $key = $r['lab_request_id'] !== null ? 'r' . $r['lab_request_id']
            : ($r['consultation_id'] !== null ? 'c' . $r['consultation_id'] : 'f' . $r['confinement_id']);
        if (!isset($slips[$key])) {
            $address = trim((string) $r['p_address']);
            if ($address === '') {
                $address = implode(', ', array_filter([$r['address_street'], $r['address_barangay'], $r['address_city'], $r['address_province']], fn($x) => trim((string) $x) !== ''));
            }
            $requestedAt = $r['request_created_at'] ?? $r['created_at'];
            $age = null;
            if ($r['p_birthdate']) {
                $age = (new DateTime($r['p_birthdate']))->diff(new DateTime(date('Y-m-d', strtotime($requestedAt))))->y;
            }
            $slips[$key] = [
                'request' => [
                    'lab_request_id' => $r['lab_request_id'] !== null ? (int) $r['lab_request_id'] : null,
                    'request_no' => $r['request_no'],
                    'sample_id' => $r['sample_id'],
                    'station' => lab_request_station($r),
                    'room' => $r['room_location'],
                    'urgent' => ($r['priority'] ?? 'routine') === 'urgent',
                    'fasting' => $r['fasting'],
                    'clinical_info' => $r['clinical_info'],
                    'remarks' => $r['remarks'],
                    'requested_at' => $requestedAt,
                ],
                'patient' => [
                    'name' => trim($r['p_last'] . ', ' . trim($r['p_first'] . ' ' . (string) $r['p_middle']), ', '),
                    'age' => $age,
                    'sex' => $r['p_sex'] ? strtoupper(substr($r['p_sex'], 0, 1)) : '',
                    'birthdate' => $r['p_birthdate'],
                    'address' => $address,
                    'contact' => $r['p_phone'] ?: ($r['g_phone'] ?: ''),
                ],
                'doctor' => [
                    'name' => trim($r['d_first'] . ' ' . $r['d_last']),
                    'prc' => $r['d_prc'],
                ],
                'tests' => [],
                'tracking' => ['received_at' => $r['received_at'], 'received_by' => null, 'collected_at' => null, 'collected_by' => null, 'encoded_at' => null, 'encoded_by' => null],
                '_orders' => [],
            ];
        }
        $slips[$key]['tests'][] = [
            'name' => $r['test_name'],
            'section' => $r['section_name'] ?? 'To be assigned by the lab',
            'section_sort' => $r['section_sort'] !== null ? (int) $r['section_sort'] : 9999,
            'price' => $r['price'],
            'notes' => $r['notes'],
            // 2026-12-10: done outside OMCDH (includes/lab_catalog.php).
            'referred' => lab_order_is_referred($r),
            'where' => lab_order_referred_place($r),
        ];
        $slips[$key]['_orders'][] = $r;
    }

    // Tracking: stored / worked out for numbered requests; for older,
    // unnumbered orders from the orders themselves.
    $tracking = lab_request_tracking($conn, array_filter(array_map(fn($s) => $s['request']['lab_request_id'], $slips)));
    foreach ($slips as &$s) {
        $rid = $s['request']['lab_request_id'];
        if ($rid && isset($tracking[$rid])) {
            $s['tracking'] = $tracking[$rid];
        } else {
            foreach ($s['_orders'] as $o) {
                if ($o['accepted_at'] && ($s['tracking']['received_at'] === null || $o['accepted_at'] < $s['tracking']['received_at'])) {
                    $s['tracking']['received_at'] = $o['accepted_at'];
                }
                if ($o['collected_at'] && ($s['tracking']['collected_at'] === null || $o['collected_at'] < $s['tracking']['collected_at'])) {
                    $s['tracking']['collected_at'] = $o['collected_at'];
                }
                if ($o['entered_at'] && ($s['tracking']['encoded_at'] === null || $o['entered_at'] > $s['tracking']['encoded_at'])) {
                    $s['tracking']['encoded_at'] = $o['entered_at'];
                }
            }
        }
        unset($s['_orders']);
        // Tests grouped by section in the lab's order, as on the form.
        usort($s['tests'], fn($a, $b) => [$a['section_sort'], $a['section']] <=> [$b['section_sort'], $b['section']]);
    }
    unset($s);
    return array_values($slips);
}

/** One LF-001 page. */
function lab_request_slip_html(array $slip): string
{
    $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $line = fn($v) => $v !== null && $v !== '' ? $h($v) : '&nbsp;';
    $req = $slip['request'];
    $pat = $slip['patient'];
    $doc = $slip['doctor'];
    $trk = $slip['tracking'];
    $hosp = hospital_info();
    $root = dirname(__DIR__) . '/';

    $logos = '<img class="lf-logo" src="../assets/img/omcdh-seal.jpg" alt="Official seal of the Province of Oriental Mindoro">';
    if (is_file($root . LAB_SLIP_LOGO)) {
        $logos .= '<img class="lf-logo" src="../' . LAB_SLIP_LOGO . '?v=' . filemtime($root . LAB_SLIP_LOGO) . '" alt="' . $h($hosp['short'] ?? 'Hospital') . ' logo">';
    }
    $inPatient = $req['station'] === 'In-patient';

    $html = '<article class="lf">';
    // ---- header
    $html .= '<header class="lf-head">'
        . '<div class="lf-logos">' . $logos . '</div>'
        . '<div class="lf-title">'
        . '<div class="lf-hosp">' . $h(mb_strtoupper($hosp['name'])) . '</div>'
        . '<div class="lf-addr">' . $h(mb_strtoupper($hosp['address'])) . '</div>'
        . '<div class="lf-dept">CLINICAL LABORATORY</div>'
        . '<div class="lf-form">LABORATORY REQUEST FORM</div>'
        . '</div>'
        . '<div class="lf-side">'
        . '<div class="lf-receipt"><span>TIME SPECIMEN RECEIPT:</span><b>' . $line(lab_slip_datetime($trk['collected_at'])) . '</b></div>'
        . '<div class="lf-station">' . ($inPatient ? 'IN PATIENT' : 'OUT PATIENT') . '</div>'
        . '</div>'
        . '</header>';

    // ---- patient + tracking
    $html .= '<div class="lf-top"><div class="lf-patient">'
        . '<div class="lf-row lf-labno"><span>LAB NUMBER:</span><b>' . $line($req['request_no']) . '</b>'
        . '<span class="lf-sid">SAMPLE ID:</span><b>' . $line($req['sample_id']) . '</b></div>'
        . '<div class="lf-row"><span>NAME OF PATIENT:</span><b>' . $line($pat['name']) . '</b></div>'
        . '<div class="lf-caption">LAST NAME, FIRST NAME MIDDLE NAME</div>'
        . '<div class="lf-row lf-two"><span>AGE/SEX:</span><b>' . $line(trim(($pat['age'] !== null ? $pat['age'] : '') . ($pat['sex'] !== '' ? ' / ' . $pat['sex'] : ''), ' /')) . '</b>'
        . '<span>BIRTHDATE:</span><b>' . $line($pat['birthdate'] ? date('M j, Y', strtotime($pat['birthdate'])) : '') . '</b></div>'
        . '<div class="lf-row"><span>ADDRESS:</span><b>' . $line($pat['address']) . '</b></div>'
        . '<div class="lf-row"><span>ADMITTING DIAGNOSIS/COMPLAINTS:</span><b>' . $line($req['clinical_info']) . '</b></div>'
        . '<div class="lf-row"><span>REQUESTING PHYSICIAN:</span><b>' . $line($doc['name'] !== '' ? 'Dr. ' . $doc['name'] . ($doc['prc'] ? ' (PRC ' . $doc['prc'] . ')' : '') : '') . '</b></div>'
        . '</div>'
        . '<div class="lf-track"><div class="lf-track-h">REQUEST TRACKING</div>'
        . '<div class="lf-row"><span>Request Received Date/Time:</span><b>' . $line(lab_slip_datetime($trk['received_at'])) . '</b></div>'
        . '<div class="lf-row"><span>Sample Collected/Extracted by:</span><b>' . $line($trk['collected_by']) . '</b></div>'
        . '<div class="lf-row"><span>Date/Time:</span><b>' . $line(lab_slip_datetime($trk['collected_at'])) . '</b></div>'
        . '<div class="lf-row"><span>Encoded by:</span><b>' . $line($trk['encoded_by']) . '</b></div>'
        . '<div class="lf-row"><span>Date/Time:</span><b>' . $line(lab_slip_datetime($trk['encoded_at'])) . '</b></div>'
        . '</div></div>';

    // ---- tests requested, by section. 2026-12-10: the LF-001 list holds only
    // the tests done at OMCDH; referred-out tests are listed apart, marked
    // "Referred out" with where they are done (the lab prints each one's
    // referral slip).
    $inHouse = array_values(array_filter($slip['tests'], fn($t) => empty($t['referred'])));
    $referred = array_values(array_filter($slip['tests'], fn($t) => !empty($t['referred'])));
    $html .= '<section class="lf-tests"><div class="lf-tests-h">TESTS REQUESTED'
        . ($req['urgent'] ? ' <span class="lf-stat">STAT</span>' : '')
        . '<span class="lf-date">' . $h(date('M j, Y g:i A', strtotime($req['requested_at']))) . '</span></div>'
        . '<table><thead><tr><th>Test</th><th>Notes</th><th class="lf-num">Price</th></tr></thead><tbody>';
    $sum = 0.0;
    $priced = 0;
    $lastSection = null;
    foreach ($inHouse as $t) {
        if ($t['section'] !== $lastSection) {
            $html .= '<tr class="lf-sec"><td colspan="3">' . $h(mb_strtoupper($t['section'])) . '</td></tr>';
            $lastSection = $t['section'];
        }
        if ($t['price'] !== null && $t['price'] !== '') {
            $sum += (float) $t['price'];
            $priced++;
        }
        $html .= '<tr><td><span class="lf-box">&#10003;</span> ' . $h($t['name']) . '</td><td>' . $h($t['notes'] ?? '') . '</td>'
            . '<td class="lf-num">' . ($t['price'] !== null && $t['price'] !== '' ? lab_peso($t['price']) : '&mdash;') . '</td></tr>';
    }
    if (!$inHouse) {
        $html .= '<tr><td colspan="3" class="lf-none">No tests on this request are done at OMCDH &mdash; see Referred out below.</td></tr>';
    }
    $unpriced = count($inHouse) - $priced;
    $html .= '</tbody><tfoot><tr><td colspan="2">TOTAL <small>(for information only &mdash; not a bill'
        . ($unpriced > 0 ? '; ' . $unpriced . ' test' . ($unpriced === 1 ? '' : 's') . ' without a listed price' : '') . ')</small></td>'
        . '<td class="lf-num">' . ($priced > 0 ? lab_peso($sum) : '&mdash;') . '</td></tr></tfoot></table>';
    if ($referred) {
        $html .= '<div class="lf-ref"><div class="lf-ref-h">' . $h(mb_strtoupper(LAB_REFERRED_GROUP)) . '</div>'
            . '<table><thead><tr><th>Test</th><th>Done at</th><th>Notes</th></tr></thead><tbody>';
        foreach ($referred as $t) {
            $html .= '<tr><td><span class="lf-ref-tag">Referred out</span> ' . $h($t['name']) . '</td><td>' . $h($t['where']) . '</td><td>' . $h($t['notes'] ?? '') . '</td></tr>';
        }
        $html .= '</tbody></table><p class="lf-ref-note">Not done at OMCDH. The laboratory gives a referral slip for each of these.</p></div>';
    }
    $html .= '</section>';

    // ---- fasting, remarks, contact
    $tick = fn($on) => '<span class="lf-box">' . ($on ? '&#10003;' : '&nbsp;') . '</span>';
    $html .= '<div class="lf-bottom"><div class="lf-fast">'
        . '<div>' . $tick($req['fasting'] === 'non_fasting') . ' NON-FASTING</div>'
        . '<div class="lf-fast-y">' . $tick($req['fasting'] === 'fasting') . ' FASTING <small>(8-10 HOURS/11 PM LAST MEAL; 7 AM BLOOD COLLECTION) CUT OFF: 9:00 AM</small></div>'
        . '</div><div class="lf-remarks"><div class="lf-remarks-h">OTHER TESTS/REMARKS</div><div class="lf-remarks-v">' . $line($req['remarks']) . '</div>'
        . '<div class="lf-row"><span>CONTACT NUMBER:</span><b>' . $line($pat['contact']) . '</b></div></div></div>';

    // ---- conforme
    $html .= '<div class="lf-conforme"><b>CONFORME:</b>'
        . '<p class="lf-fil">' . $h(LAB_CONFORME_FIL) . '</p>'
        . '<p class="lf-en">(' . $h(LAB_CONFORME_EN) . ')</p>'
        . '<div class="lf-sign"><div class="lf-sign-line"></div><div>Pangalan at Lagda ng Pasyente</div><small>Patient\'s name and signature</small></div>'
        . '</div>';

    $html .= '<footer class="lf-foot"><span class="lf-code">OMCDH LF-001</span><span>Printed ' . $h(date('M j, Y g:i A')) . ' &middot; GabayMed</span></footer>';
    return $html . '</article>';
}

/** A whole printable document: one LF-001 page per request. */
function lab_request_slip_document(array $slips, string $title, bool $autoPrint = true): string
{
    $root = dirname(__DIR__) . '/';
    $css = 'assets/css/lab-request-slip.css';
    $out = '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">' . gm_favicon_tag()
        . '<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">'
        . '<title>' . htmlspecialchars($title) . '</title>'
        . '<link rel="stylesheet" href="../' . $css . '?v=' . @filemtime($root . $css) . '">'
        . '</head><body class="lf-body">';
    foreach ($slips as $slip) {
        $out .= lab_request_slip_html($slip);
    }
    if ($autoPrint) {
        $out .= '<script>window.addEventListener("load", function () { window.print(); });</script>';
    }
    return $out . '</body></html>';
}

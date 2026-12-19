<?php
// patient/appointment-history.php
// Implements spec 1.6 — Appointment History.
// Detail view now opens as a modal dialog with blurred backdrop
// instead of navigating to a separate page.
//
// EXPANDED 2026-09-18: the modal used to only show the appointment's own
// fields (reference/date/department/doctor/status). Now also shows what
// happened AT the visit - diagnosis/notes, prescriptions, and lab orders
// - all genuinely linked via consultations.consultation_id (one
// consultation per appointment, prescriptions/lab_orders both carry
// consultation_id). A LEFT JOIN to consultations is required, not INNER
// - a cancelled or no_show appointment never got a consultation row at
// all (the doctor never saw the patient), so this has to render
// gracefully with no diagnosis/notes/prescriptions/labs section for
// those, not silently drop them from the list.
//
// DELIBERATELY NOT INCLUDED: a specific confinement's details (diagnosis
// on discharge, medications, room, etc.) for a visit that led to
// admission. confinements has NO foreign key back to appointments OR
// consultations anywhere in the schema - only patient_id and
// attending_doctor_id. There is no reliable way to say "THIS confinement
// came from THIS appointment" without guessing (e.g. matching by nearest
// date), and guessing wrong on a patient's own medical history is worse
// than not showing it. What IS reliably known - consultations.outcome
// being 'admitted' - is shown as part of the outcome text below. If
// admission details per-visit are wanted, that needs a real column
// (e.g. confinements.originating_appointment_id) added first.
//
// REDESIGN 2026-10-30 (pop-up UI): rows now have a visible "View" button
// (patients missed that the whole card was clickable), and the details
// pop-up is wider with the date badge + doctor/department in its header,
// Date / Time / Doctor cards, a copyable reference number, and the visit
// outcome (diagnosis, notes, prescriptions, laboratory). Prescriptions link
// to the existing print-pharmacy-slip.php and laboratory to lab-result.php,
// so nothing new is exposed beyond what those pages already allow.
//
// REDESIGN 2026-10-15 (panel revisions): clickable panels with icons
// (Completed / Missed / Cancelled / All, ?show=) and one card per visit
// (date, doctor, reference, and what came out of it) instead of the table;
// clicking a card still opens the same details pop-up.

require_once '../includes/auth_guard.php';
require_role('patient');
require_once '../config/db.php';
require_active_patient($conn);
require_once '../includes/reference_number.php';
require_once '../includes/status_labels.php';
require_once '../includes/vital_ranges.php';

$active_page = 'appointment-history';
$patient_id = $_SESSION['user_id'];

// Family members (2026-10-12): also the children in My Family. ?person=
// picks one person (0 / none = everyone); the Patient column only shows
// for "everyone" when there are children.
require_once '../includes/family.php';
$family = family_people($conn, (int) $patient_id);
$person = family_selected_person($family);
$familyIdsSql = family_ids_sql($family, $person);
$show_patient_col = count($family) > 1 && $person === 0;

// List view: all PAST appointments, most recent first, plus whatever
// consultation resulted from each (LEFT JOIN - see header comment on why
// this can't be an INNER JOIN).
//
// FIXED 2026-09-19: consultations.appointment_id has no UNIQUE constraint
// (only a plain index) - found while testing this against a real data
// dump, one appointment genuinely had 3 consultation rows against it. A
// straight LEFT JOIN fans out into 3 duplicate rows for that one
// appointment (same row 3x in the list, and worse, $appointments_json
// silently keeps only the LAST one under that appointment_id key,
// dropping the other two consultations' prescriptions/lab orders
// entirely with no indication anything was lost). The subquery below
// picks only the most-recently-created consultation per appointment_id,
// same "latest write is authoritative" convention already used
// elsewhere in this app, guaranteeing exactly one row per appointment
// regardless of how many consultation rows exist for it.
$stmt = $conn->prepare("
    SELECT a.appointment_id, a.patient_id, a.slot_start, a.status, a.created_at, d.department_name,
           doc.first_name AS doctor_first, doc.last_name AS doctor_last,
           c.consultation_id, c.findings, c.clinical_notes, c.outcome,
           c.chief_complaint, c.temp_c, c.pulse_rate, c.resp_rate, c.bp_systolic, c.bp_diastolic,
           c.weight_kg, c.height_cm, c.o2_sat, c.vitals_not_taken, c.vitals_recorded_at
    FROM appointments a
    JOIN departments d ON a.department_id = d.department_id
    JOIN users doc ON a.doctor_id = doc.user_id
    LEFT JOIN (
        SELECT c1.*
        FROM consultations c1
        INNER JOIN (
            SELECT appointment_id, MAX(consultation_id) AS max_id
            FROM consultations
            GROUP BY appointment_id
        ) latest ON latest.appointment_id = c1.appointment_id AND latest.max_id = c1.consultation_id
    ) c ON c.appointment_id = a.appointment_id
    WHERE a.patient_id IN ($familyIdsSql) AND a.status IN ('completed', 'no_show', 'cancelled')
    ORDER BY a.slot_start DESC
");
$stmt->execute();
$history = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// "Covering for Dr. A" (doctor emergency hand-over, 2026-12-12).
require_once '../includes/doctor_emergency.php';
$covering = de_covering_for($conn, array_column($history, 'appointment_id'));
foreach ($history as &$hrow) {
    $c = $covering[(int) $hrow['appointment_id']] ?? null;
    $hrow['cover_txt'] = $c ? ' (covering for ' . $c['name'] . ')' : '';
}
unset($hrow);

// Batch-fetch prescriptions and lab orders for every consultation found
// above in two queries total, rather than one query per appointment.
$consultationIds = array_values(array_unique(array_filter(array_column($history, 'consultation_id'))));

$prescriptionsByConsultation = [];
$labOrdersByConsultation = [];

if (!empty($consultationIds)) {
    $placeholders = implode(',', array_fill(0, count($consultationIds), '?'));
    $types = str_repeat('i', count($consultationIds));

    $stmt = $conn->prepare("
        SELECT p.consultation_id, p.medicine_name, p.quantity, p.instructions, p.status,
               p.medicine_id, im.current_stock
        FROM prescriptions p
        LEFT JOIN inventory_medicines im ON im.medicine_id = p.medicine_id
        WHERE p.consultation_id IN ($placeholders)
        ORDER BY p.prescription_id ASC
    ");
    $stmt->bind_param($types, ...$consultationIds);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $prescriptionsByConsultation[(int) $row['consultation_id']][] = $row;
    }
    $stmt->close();

    $stmt = $conn->prepare("
        SELECT consultation_id, lab_request_id, test_name, notes, status
        FROM lab_orders
        WHERE consultation_id IN ($placeholders)
        ORDER BY lab_order_id ASC
    ");
    $stmt->bind_param($types, ...$consultationIds);
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $labOrdersByConsultation[(int) $row['consultation_id']][] = $row;
    }
    $stmt->close();
}

function get_outcome_summary($status, $consultationOutcome = null)
{
    switch ($status) {
        case 'completed':
            if ($consultationOutcome === 'admitted') {
                return "Visit completed. The patient was admitted for further care.";
            }
            if ($consultationOutcome === 'follow_up') {
                return "Visit completed. A follow-up was recommended.";
            }
            return "Visit completed.";
        case 'no_show':
            return "This appointment was marked as a no-show.";
        case 'cancelled':
            return "This appointment was cancelled.";
        default:
            return "";
    }
}

// Shared labels (2026-09-27): void = "Not Available", plus "Out of Stock".
$rxStatusLabels = get_rx_status_labels();
$labStatusLabels = get_lab_status_labels(); // includes/status_labels.php (2026-10-14: was a copy here)

// Pre-build the data for all appointments so JS can open the modal
// without any extra network request — just read from a JS object.
$appointments_json = [];
foreach ($history as $row) {
    $consultationId = $row['consultation_id'] !== null ? (int) $row['consultation_id'] : null;

    $prescriptions = [];
    foreach ($prescriptionsByConsultation[$consultationId] ?? [] as $rx) {
        $prescriptions[] = [
            'name' => $rx['medicine_name'],
            'quantity' => $rx['quantity'],
            'instructions' => $rx['instructions'],
            'status' => $rx['status'],
            'status_label' => $rxStatusLabels[rx_display_status($rx['status'], $rx['medicine_id'], $rx['current_stock'])] ?? ucfirst($rx['status']),
        ];
    }

    $labOrders = [];
    foreach ($labOrdersByConsultation[$consultationId] ?? [] as $lo) {
        $labOrders[] = [
            'request_id' => (int) ($lo['lab_request_id'] ?? 0),
            'name' => $lo['test_name'],
            'notes' => $lo['notes'],
            'status' => $lo['status'],
            'status_label' => $labStatusLabels[$lo['status']] ?? ucfirst($lo['status']),
        ];
    }

    // Distinct lab requests behind this visit's tests (for the "View full results" links).
    $labRequestIds = array_values(array_unique(array_filter(array_column($labOrders, 'request_id'))));

    $appointments_json[$row['appointment_id']] = [
        'reference'  => format_appointment_reference($row['appointment_id'], $row['created_at']),
        'date'       => date('l, F j, Y \a\t g:i A', strtotime($row['slot_start'])),
        'department' => $row['department_name'],
        'doctor'     => 'Dr. ' . $row['doctor_first'] . ' ' . $row['doctor_last'] . $row['cover_txt'],
        'status'     => $row['status'],
        'status_label' => $row['status'] === 'no_show' ? 'Missed (No Show)' : ucwords(str_replace('_', ' ', $row['status'])),
        'outcome'    => get_outcome_summary($row['status'], $row['outcome']),
        'day'        => date('j', strtotime($row['slot_start'])),
        'mon'        => date('M', strtotime($row['slot_start'])),
        'date_long'  => date('l, F j, Y', strtotime($row['slot_start'])),
        'time'       => date('g:i A', strtotime($row['slot_start'])),
        'consultation_id' => $consultationId,
        'lab_request_ids' => $labRequestIds,
        'has_consultation' => $consultationId !== null,
        'diagnosis'  => $row['findings'],
        'notes'      => $row['clinical_notes'],
        'prescriptions' => $prescriptions,
        'lab_orders' => $labOrders,
        // Chief complaint + vital signs (2026-12-07): read-only plain values,
        // no flag colours. Blank vitals are left out.
        'vitals' => $consultationId === null ? null : [
            'recorded' => vital_has_record($row),
            'cc' => $row['chief_complaint'] ?? null,
            'rows' => array_values(array_map(
                fn($v) => ['label' => $v['label'], 'text' => $v['text']],
                array_filter(vital_display_rows($row, null, false), fn($v) => $v['text'] !== '')
            )),
        ],
    ];
}

// If ?appointment_id= is in the URL, auto-open that appointment's modal on load
$auto_open_id = isset($_GET['appointment_id']) ? (int)$_GET['appointment_id'] : null;

// Panels (2026-10-15 redesign): ?show=completed / no_show / cancelled,
// default all past visits.
require_once 'includes/portal_ui.php';
$hist_counts = ['completed' => 0, 'no_show' => 0, 'cancelled' => 0];
foreach ($history as $row) {
    $hist_counts[$row['status']] = ($hist_counts[$row['status']] ?? 0) + 1;
}
$show = pp_show(['completed', 'no_show', 'cancelled']);
$shown = $show === '' ? $history : array_values(array_filter($history, fn($r) => $r['status'] === $show));
$hist_pill = ['completed' => 'is-green', 'no_show' => 'is-red', 'cancelled' => ''];
$hist_label = ['completed' => 'Completed', 'no_show' => 'Missed', 'cancelled' => 'Cancelled'];
$show_titles = ['' => 'All past visits', 'completed' => 'Completed visits', 'no_show' => 'Missed visits', 'cancelled' => 'Cancelled appointments'];
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Appointment History - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="../assets/css/booking.css">
    <link rel="stylesheet" href="../assets/css/history.css">
    <link rel="stylesheet" href="../assets/css/family.css?v=<?= @filemtime(__DIR__ . '/../assets/css/family.css') ?>">
    <link rel="stylesheet" href="../assets/css/patient-portal.css?v=<?= @filemtime(__DIR__ . '/../assets/css/patient-portal.css') ?>">
</head>

<body>
    <div class="app-layout">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content pp-page">

            <div class="page-header">
                <h1 class="page-title">Appointment History</h1>
                <p class="page-subtitle"><?= count($family) > 1 ? 'A record of past visits for you and your family.' : 'A record of your past visits.' ?></p>
            </div>

            <?php family_render_person_filter($family, $person); ?>

            <div class="pp-stats">
                <?= stat_panel(pp_panel_href('completed', $show), 'green', 'check', $hist_counts['completed'], 'Completed', $show === 'completed') ?>
                <?= stat_panel(pp_panel_href('no_show', $show), 'red', 'user-x', $hist_counts['no_show'], 'Missed (no-show)', $show === 'no_show') ?>
                <?= stat_panel(pp_panel_href('cancelled', $show), 'gray', 'x-circle', $hist_counts['cancelled'], 'Cancelled', $show === 'cancelled') ?>
                <?= stat_panel(pp_panel_href('', $show), 'teal', 'calendar', count($history), 'All past visits', $show === '') ?>
            </div>

            <?php if (empty($history)): ?>
                <section class="pp-card">
                    <div class="pp-empty">
                        <div class="pp-empty-ic"><?= pp_icon('calendar', 24) ?></div>
                        <h3><?= $person > 0 && !$family[$person]['is_self'] ? htmlspecialchars($family[$person]['first_name']) . " hasn't had any appointments yet" : "No past visits yet" ?></h3>
                        <p>Once a visit is done, cancelled or missed, it shows here with the diagnosis, medicines and lab tests from that day.</p>
                        <a href="book-appointment.php" class="pp-btn is-primary"><?= pp_icon('plus', 14) ?> Book an appointment</a>
                    </div>
                </section>
            <?php else: ?>
                <?php pp_toolbar($show_titles[$show], 'historyList', 'Search doctor, department, reference…', $show, 'Show all', ['doctor' => 'All doctors', 'dept' => 'All departments'], true); ?>

                <div class="pp-list" id="historyList">
                    <?php if (!$shown): ?>
                        <div class="pp-nomatch">Nothing here right now.</div>
                    <?php endif; ?>
                    <?php foreach ($shown as $row):
                        $ts = strtotime($row['slot_start']);
                        $d = $appointments_json[$row['appointment_id']];
                    ?>
                        <article class="pp-item is-click" data-f-doctor="Dr. <?= htmlspecialchars($row['doctor_first'] . ' ' . $row['doctor_last']) ?>" data-f-dept="<?= htmlspecialchars($row['department_name']) ?>" data-date="<?= date('Y-m-d', $ts) ?>" onclick="openDetailModal(<?= (int) $row['appointment_id'] ?>)">
                            <div class="pp-row">
                                <?= pp_dateblk($ts) ?>
                                <div class="pp-main">
                                    <div class="pp-title">
                                        <?= htmlspecialchars($row['department_name']) ?>
                                        <?php if ($show_patient_col): ?><?= family_person_tag($family, (int) $row['patient_id']) ?><?php endif; ?>
                                    </div>
                                    <div class="pp-meta">
                                        <span><?= pp_icon('user', 13) ?>Dr. <?= htmlspecialchars($row['doctor_first'] . ' ' . $row['doctor_last'] . $row['cover_txt']) ?></span>
                                        <span><?= pp_icon('clock-s', 13) ?><?= date('D, g:i A', $ts) ?></span>
                                        <span class="pp-ref"><?= htmlspecialchars($d['reference']) ?></span>
                                    </div>
                                    <?php if ($row['status'] === 'completed' && ($row['findings'] || $d['prescriptions'] || $d['lab_orders'])): ?>
                                        <div class="pp-meta" style="margin-top:6px;">
                                            <?php if ($row['findings']): ?><span><?= pp_icon('clipboard', 13) ?><?= htmlspecialchars(mb_strimwidth($row['findings'], 0, 60, '…')) ?></span><?php endif; ?>
                                            <?php if ($d['prescriptions']): ?><span><?= pp_icon('pill', 13) ?><?= count($d['prescriptions']) ?> medicine<?= count($d['prescriptions']) === 1 ? '' : 's' ?></span><?php endif; ?>
                                            <?php if ($d['lab_orders']): ?><span><?= pp_icon('flask', 13) ?><?= count($d['lab_orders']) ?> lab test<?= count($d['lab_orders']) === 1 ? '' : 's' ?></span><?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                <div class="pp-side">
                                    <span class="pp-pill <?= $hist_pill[$row['status']] ?? '' ?>"><?= $hist_label[$row['status']] ?? ucwords(str_replace('_', ' ', $row['status'])) ?></span>
                                    <button type="button" class="pp-btn" onclick="event.stopPropagation(); openDetailModal(<?= (int) $row['appointment_id'] ?>)" aria-label="View details for <?= htmlspecialchars($d['reference']) ?>">View</button>
                                    <span class="pp-chev"><?= pp_icon('chevron', 18) ?></span>
                                </div>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

        </main>
    </div>

    <!-- ===== Appointment Detail Modal (redesigned 2026-10-30) ===== -->
    <div class="modal-backdrop" id="modal-backdrop" onclick="closeDetailModal()"></div>

    <div class="modal-card modal-wide" id="detail-modal" role="dialog" aria-modal="true" aria-labelledby="modal-title">
        <div class="apd-head">
            <div class="apd-date" aria-hidden="true"><span id="modal-mon"></span><b id="modal-day"></b></div>
            <div class="apd-headtext">
                <h2 class="modal-title" id="modal-title">Appointment Details</h2>
                <p class="apd-sub"><span id="modal-doctor-sub"></span> &middot; <span id="modal-department"></span></p>
            </div>
            <span class="status-chip" id="modal-status"></span>
            <button class="modal-close-btn" onclick="closeDetailModal()" aria-label="Close">
                <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <path d="M18 6L6 18M6 6l12 12" stroke="currentColor" stroke-width="2" stroke-linecap="round" />
                </svg>
            </button>
        </div>

        <div class="modal-body">
            <div class="apd-facts">
                <div class="apd-fact"><span class="apd-lbl">Date</span><b id="modal-date"></b></div>
                <div class="apd-fact"><span class="apd-lbl">Time</span><b id="modal-time"></b></div>
                <div class="apd-fact"><span class="apd-lbl">Doctor</span><b id="modal-doctor"></b></div>
            </div>

            <div class="apd-ref">
                <div>
                    <span class="apd-lbl">Reference No.</span>
                    <code id="modal-reference"></code>
                </div>
                <button type="button" class="pp-btn" id="modal-copy">Copy</button>
            </div>

            <div class="outcome-box">
                <div class="card-title">Outcome</div>
                <p id="modal-outcome"></p>
            </div>

            <div id="modal-no-consultation" class="outcome-box" hidden>
                <p style="margin:0; color:var(--text-muted, var(--gm-n-700));">No consultation was recorded for this visit.</p>
            </div>

            <div id="modal-consultation-sections" hidden>
                <div class="apd-card" id="modal-vitals-box">
                    <span class="apd-lbl">Chief Complaint &amp; Vital Signs</span>
                    <p id="modal-cc"></p>
                    <dl class="apd-vitals" id="modal-vitals-list"></dl>
                </div>

                <div class="apd-card">
                    <span class="apd-lbl">Diagnosis</span>
                    <p id="modal-diagnosis"></p>
                    <div id="modal-notes-box" hidden>
                        <span class="apd-lbl" style="margin-top:12px;">Doctor's Notes</span>
                        <p id="modal-notes"></p>
                    </div>
                </div>

                <div class="apd-two">
                    <div class="apd-card" id="modal-prescriptions-box" hidden>
                        <span class="apd-lbl">Prescriptions</span>
                        <ul class="history-detail-list" id="modal-prescriptions-list"></ul>
                        <a class="pp-btn" id="modal-rx-link" target="_blank" rel="noopener">View prescription slip</a>
                    </div>

                    <div class="apd-card" id="modal-lab-orders-box" hidden>
                        <span class="apd-lbl">Laboratory</span>
                        <ul class="history-detail-list" id="modal-lab-orders-list"></ul>
                        <div class="apd-links" id="modal-lab-links"></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="apd-foot">
            <button type="button" class="pp-btn is-primary" onclick="closeDetailModal()">Close</button>
        </div>
    </div>

    <script>
        // All appointment data pre-loaded from PHP — no extra fetch needed
        const appointments = <?= json_encode($appointments_json, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

        let lastFocus = null;

        function renderList(listEl, boxEl, items, formatter) {
            if (!items || items.length === 0) {
                boxEl.hidden = true;
                return false;
            }
            boxEl.hidden = false;
            listEl.innerHTML = '';
            items.forEach(item => {
                const li = document.createElement('li');
                li.textContent = formatter(item);
                listEl.appendChild(li);
            });
            return true;
        }

        function openDetailModal(id) {
            const data = appointments[id];
            if (!data) return;
            lastFocus = document.activeElement;

            const set = (el, text) => { document.getElementById(el).textContent = text; };
            set('modal-mon', data.mon);
            set('modal-day', data.day);
            set('modal-doctor-sub', data.doctor);
            set('modal-department', data.department);
            set('modal-date', data.date_long);
            set('modal-time', data.time);
            set('modal-doctor', data.doctor);
            set('modal-reference', data.reference);
            set('modal-outcome', data.outcome);
            document.getElementById('modal-copy').textContent = 'Copy';

            const chip = document.getElementById('modal-status');
            chip.textContent = data.status_label;
            chip.className = 'status-chip status-chip-' + data.status;

            // Diagnosis/notes/prescriptions/lab orders only exist when a
            // consultation actually happened (see this file's PHP header
            // comment on why cancelled/no_show visits never have one).
            document.getElementById('modal-no-consultation').hidden = data.has_consultation;
            document.getElementById('modal-consultation-sections').hidden = !data.has_consultation;

            if (data.has_consultation) {
                // Chief complaint + vital signs (plain values, 2026-12-07).
                const vList = document.getElementById('modal-vitals-list');
                vList.innerHTML = '';
                const v = data.vitals;
                if (!v || !v.recorded) {
                    set('modal-cc', 'Not recorded');
                    vList.hidden = true;
                } else {
                    set('modal-cc', v.cc ? 'Chief complaint: ' + v.cc : '');
                    vList.hidden = v.rows.length === 0;
                    v.rows.forEach(r => {
                        const wrap = document.createElement('div');
                        const dt = document.createElement('dt');
                        const dd = document.createElement('dd');
                        dt.textContent = r.label;
                        dd.textContent = r.text;
                        wrap.appendChild(dt);
                        wrap.appendChild(dd);
                        vList.appendChild(wrap);
                    });
                }

                set('modal-diagnosis', data.diagnosis || '—');

                const notesBox = document.getElementById('modal-notes-box');
                notesBox.hidden = !data.notes;
                if (data.notes) set('modal-notes', data.notes);

                const hasRx = renderList(
                    document.getElementById('modal-prescriptions-list'),
                    document.getElementById('modal-prescriptions-box'),
                    data.prescriptions,
                    rx => rx.name + (rx.quantity ? ' — ' + rx.quantity : '') + (rx.instructions ? ' (' + rx.instructions + ')' : '') + ' [' + rx.status_label + ']'
                );
                if (hasRx) {
                    document.getElementById('modal-rx-link').href = 'print-pharmacy-slip.php?consultation_id=' + encodeURIComponent(data.consultation_id);
                }

                const hasLab = renderList(
                    document.getElementById('modal-lab-orders-list'),
                    document.getElementById('modal-lab-orders-box'),
                    data.lab_orders,
                    lo => lo.name + (lo.notes ? ' — ' + lo.notes : '') + ' [' + lo.status_label + ']'
                );
                const links = document.getElementById('modal-lab-links');
                links.innerHTML = '';
                if (hasLab) {
                    (data.lab_request_ids || []).forEach((rid, i, all) => {
                        const a = document.createElement('a');
                        a.className = 'pp-btn';
                        a.href = 'lab-result.php?lab_request_id=' + encodeURIComponent(rid);
                        a.textContent = all.length > 1 ? 'View full results (' + (i + 1) + ')' : 'View full results';
                        links.appendChild(a);
                    });
                }
            }

            document.getElementById('modal-backdrop').classList.add('modal-visible');
            document.getElementById('detail-modal').classList.add('modal-visible');
            document.body.classList.add('modal-open');
            document.querySelector('#detail-modal .modal-close-btn').focus();
        }

        function closeDetailModal() {
            document.getElementById('modal-backdrop').classList.remove('modal-visible');
            document.getElementById('detail-modal').classList.remove('modal-visible');
            document.body.classList.remove('modal-open');
            // Clean up the URL if ?appointment_id= was set
            if (window.location.search.includes('appointment_id')) {
                history.replaceState(null, '', 'appointment-history.php');
            }
            if (lastFocus && lastFocus.focus) lastFocus.focus();
        }

        // Copy the reference number (clipboard API needs https/localhost; falls back to a hidden textarea).
        document.getElementById('modal-copy').addEventListener('click', function () {
            const text = document.getElementById('modal-reference').textContent;
            const done = () => { this.textContent = 'Copied'; };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(done, done);
                return;
            }
            const ta = document.createElement('textarea');
            ta.value = text;
            document.body.appendChild(ta);
            ta.select();
            try { document.execCommand('copy'); } catch (e) {}
            ta.remove();
            done();
        });

        // Close on Escape key
        document.addEventListener('keydown', e => {
            if (e.key === 'Escape') closeDetailModal();
        });

        // Auto-open if ?appointment_id= was in the URL
        <?php if ($auto_open_id && isset($appointments_json[$auto_open_id])): ?>
            document.addEventListener('DOMContentLoaded', () => openDetailModal(<?= $auto_open_id ?>));
        <?php endif; ?>
    </script>

    <script src="../assets/js/patient-portal.js?v=<?= @filemtime(__DIR__ . '/../assets/js/patient-portal.js') ?>"></script>
</body>

</html>
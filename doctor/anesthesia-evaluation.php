<?php
// doctor/anesthesia-evaluation.php?surgery_id=N
// Pre-anesthesia Evaluation (2026-12-08, includes/surgery.php). Only the
// ASSIGNED anesthesiologist opens it (anyone else: "not found"); the ANES
// portal reaches it through includes/doctor_portal.php.
//
// Top: the status tracker and a READ-ONLY box from the patient record -
// latest vital signs, weight / height / BMI, allergies, blood type, current
// medicines (active medication orders of this stay + what the patient
// listed), released lab results. Below: the evaluation form (ASA I-V + E,
// Mallampati, NPO since, plan, blood / units, notes, consent).
//
// "Cleared for anesthesia" -> status cleared; "On hold" (reason required)
// -> status on_hold. Every save adds a row to anesthesia_evaluations (the
// newest counts) and notifies the surgeon and the attending doctor.
// Saved by POST to this page (PRG), through record_anesthesia_evaluation(),
// which re-checks that the signed-in doctor is the assigned one - a forged
// post from anyone else is refused.

require_once '../includes/auth_guard.php';
require_role('doctor');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/notifications.php';
require_once '../includes/surgery.php';
require_once '../includes/surgery_tracker.php';
require_once '../includes/vital_ranges.php';
require_once '../includes/doctor_portal.php';

$doctorId = (int) $_SESSION['user_id'];
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$surgeryId = (int) ($_GET['surgery_id'] ?? $_POST['surgery_id'] ?? 0);
$surgery = $surgeryId > 0 ? get_surgery($conn, $surgeryId) : null;

if (!$surgery || (int) ($surgery['anesthesiologist_id'] ?? 0) !== $doctorId) {
    // Same answer for "doesn't exist" and "not yours" (a forged post included).
    $_SESSION['my_surgeries_flash'] = ['type' => 'error', 'message' => 'That surgery could not be found among the ones assigned to you.'];
    header('Location: my-surgeries.php');
    exit;
}

$errors = [];
$old = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submitted = (string) ($_POST['csrf_token'] ?? '');
    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $submitted)) {
        $errors[] = 'Your session expired. Please try again.';
    } else {
        $res = record_anesthesia_evaluation($conn, $surgeryId, $doctorId, $_POST);
        if (!$res['ok']) {
            $errors[] = $res['error'];
        } else {
            $s = get_surgery($conn, $surgeryId);
            $e = latest_anesthesia_evaluation($conn, $surgeryId);
            $slot = format_surgery_slot($s['scheduled_start'], (int) $s['duration_minutes']);
            $me = 'Dr. ' . trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
            if ($res['result'] === 'cleared') {
                $msg = "Cleared for anesthesia: {$s['procedure_name']} for {$s['patient_name']} ({$slot}) by {$me} - ASA {$e['asa_class']}" . ($e['asa_emergency'] ? 'E' : '') . ', ' . ANES_PLAN_LABELS[$e['anesthesia_plan']] . '.';
                $type = 'success';
            } else {
                $msg = "Surgery ON HOLD: {$s['procedure_name']} for {$s['patient_name']} ({$slot}), by {$me}. Reason: {$e['hold_reason']}";
                $type = 'warning';
            }
            $targets = [
                (int) $s['surgeon_id'] => 'surgery-schedule.php?tab=schedule',
                (int) $s['attending_doctor_id'] => 'confinement-record.php?confinement_id=' . (int) $s['confinement_id'],
            ];
            $targets[(int) $s['requested_by']] ??= null;
            foreach ($targets as $rid => $link) {
                if ($rid !== $doctorId) {
                    surgery_notify($conn, $rid, $msg, $link, $type);
                }
            }
            $_SESSION['my_surgeries_flash'] = [
                'type' => 'success',
                'message' => $res['result'] === 'cleared'
                    ? 'Cleared for anesthesia. The surgeon and the attending doctor were notified.'
                    : 'Put on hold. The surgeon and the attending doctor were notified.',
            ];
            header('Location: anesthesia-evaluation.php?surgery_id=' . $surgeryId);
            exit;
        }
    }
    $old = $_POST;
}

$flash = $_SESSION['my_surgeries_flash'] ?? null;
unset($_SESSION['my_surgeries_flash']);

$patientId = (int) $surgery['patient_id'];
$eval = latest_anesthesia_evaluation($conn, $surgeryId);
$history = anesthesia_evaluation_history($conn, $surgeryId);
$handovers = surgery_handovers($conn, $surgeryId);
$canEvaluate = surgery_can_evaluate($surgery, $doctorId);
$age = !empty($surgery['patient_dob']) ? (new DateTime($surgery['patient_dob']))->diff(new DateTime())->y : null;

/* ---- read-only box: from the patient record ---- */
$stmt = $conn->prepare(
    "SELECT temp_c, pulse_rate, resp_rate, bp_systolic, bp_diastolic, weight_kg, height_cm, o2_sat,
            COALESCE(vitals_recorded_at, created_at) AS taken_at
     FROM consultations
     WHERE patient_id = ? AND (vitals_not_taken IS NULL OR vitals_not_taken = 0)
       AND (temp_c IS NOT NULL OR pulse_rate IS NOT NULL OR bp_systolic IS NOT NULL OR o2_sat IS NOT NULL OR weight_kg IS NOT NULL)
     ORDER BY COALESCE(vitals_recorded_at, created_at) DESC LIMIT 1"
);
$stmt->bind_param('i', $patientId);
$stmt->execute();
$vitals = $stmt->get_result()->fetch_assoc();
$stmt->close();

// Weight / height may be on an older visit than the last vitals.
$stmt = $conn->prepare(
    "SELECT weight_kg, height_cm, COALESCE(vitals_recorded_at, created_at) AS taken_at FROM consultations
     WHERE patient_id = ? AND weight_kg IS NOT NULL ORDER BY COALESCE(vitals_recorded_at, created_at) DESC LIMIT 1"
);
$stmt->bind_param('i', $patientId);
$stmt->execute();
$body = $stmt->get_result()->fetch_assoc();
$stmt->close();

$stmt = $conn->prepare(
    "SELECT u.blood_type AS u_blood, pp.blood_type AS p_blood, pp.allergies, pp.current_medications,
            mh.allergy_none, mh.allergy_food, mh.allergy_food_text, mh.allergy_drug, mh.allergy_drug_text
     FROM users u
     LEFT JOIN patient_profiles pp ON pp.patient_id = u.user_id
     LEFT JOIN patient_medical_history mh ON mh.patient_id = u.user_id
     WHERE u.user_id = ? LIMIT 1"
);
$stmt->bind_param('i', $patientId);
$stmt->execute();
$prof = $stmt->get_result()->fetch_assoc() ?: [];
$stmt->close();

$allergies = [];
if (!empty($prof['allergy_drug'])) {
    $allergies[] = 'Drug: ' . (trim((string) $prof['allergy_drug_text']) ?: 'yes, not specified');
}
if (!empty($prof['allergy_food'])) {
    $allergies[] = 'Food: ' . (trim((string) $prof['allergy_food_text']) ?: 'yes, not specified');
}
if (trim((string) ($prof['allergies'] ?? '')) !== '') {
    $allergies[] = trim($prof['allergies']);
}
$allergyText = $allergies ? implode(' · ', $allergies) : (!empty($prof['allergy_none']) ? 'No known allergies' : 'None recorded');
$bloodType = trim((string) ($prof['u_blood'] ?? '')) ?: trim((string) ($prof['p_blood'] ?? ''));

$stmt = $conn->prepare(
    "SELECT description FROM confinement_orders
     WHERE confinement_id = ? AND order_type = 'medication' AND status = 'active' ORDER BY created_at"
);
$confId = (int) $surgery['confinement_id'];
$stmt->bind_param('i', $confId);
$stmt->execute();
$meds = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'description');
$stmt->close();
if (trim((string) ($prof['current_medications'] ?? '')) !== '') {
    $meds[] = 'Listed by patient: ' . trim($prof['current_medications']);
}

// Released (completed) lab tests, newest first, with abnormal flags counted.
$stmt = $conn->prepare(
    "SELECT lo.lab_order_id, lo.test_name, COALESCE(lo.completed_at, lo.created_at) AS done_at,
            SUM(CASE WHEN lr.flag IN ('H','L','HH','LL','A') THEN 1 ELSE 0 END) AS abnormal,
            SUM(CASE WHEN lr.flag IN ('HH','LL') THEN 1 ELSE 0 END) AS critical
     FROM lab_orders lo LEFT JOIN lab_results lr ON lr.lab_order_id = lo.lab_order_id
     WHERE lo.patient_id = ? AND lo.status = 'completed'
     GROUP BY lo.lab_order_id ORDER BY done_at DESC LIMIT 8"
);
$stmt->bind_param('i', $patientId);
$stmt->execute();
$labs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$vitalBits = [];
$vitalFlags = [];
if ($vitals) {
    if ($vitals['bp_systolic'] !== null && $vitals['bp_diastolic'] !== null) {
        $g = vital_bp_grade((int) $vitals['bp_systolic'], (int) $vitals['bp_diastolic'], $age);
        $vitalBits[] = 'BP ' . (int) $vitals['bp_systolic'] . '/' . (int) $vitals['bp_diastolic'];
        if ($g['tone'] === 'bad') $vitalFlags[] = 'BP ' . $g['label'];
    }
    foreach (['pulse_rate' => 'PR', 'resp_rate' => 'RR', 'temp_c' => 'Temp', 'o2_sat' => 'O2'] as $k => $lab) {
        if ($vitals[$k] === null) continue;
        $val = $k === 'temp_c' ? number_format((float) $vitals[$k], 1) . ' °C' : ((int) $vitals[$k]) . ($k === 'o2_sat' ? '%' : '');
        $vitalBits[] = $lab . ' ' . $val;
        $g = vital_grade($k, (float) $vitals[$k], $age);
        if ($g['tone'] === 'bad') $vitalFlags[] = $lab . ' ' . $g['label'];
    }
}
$bmi = $body ? vital_bmi($body['weight_kg'], $body['height_cm']) : null;

/* ---- form defaults: what was posted, else the latest evaluation ---- */
$val = function (string $k, $default = '') use ($old, $eval) {
    if ($old) return (string) ($old[$k] ?? '');
    if ($eval && array_key_exists($k, $eval) && $eval[$k] !== null) {
        return $k === 'npo_since' ? date('Y-m-d\TH:i', strtotime($eval[$k])) : (string) $eval[$k];
    }
    return (string) $default;
};
$checked = function (string $k) use ($old, $eval): bool {
    if ($old) return !empty($old[$k]);
    return $eval ? (bool) $eval[$k] : false;
};

$slot = format_surgery_slot($surgery['scheduled_start'], (int) $surgery['duration_minutes']);
$today = date('F j, Y');
$current_page = 'my-surgeries';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Pre-anesthesia Evaluation - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css?v=<?= @filemtime(__DIR__ . '/../assets/css/doctor-dashboard.css') ?>">
    <link rel="stylesheet" href="../assets/css/anes-portal.css?v=<?= @filemtime(__DIR__ . '/../assets/css/anes-portal.css') ?>">
    <link rel="stylesheet" href="../assets/css/surgery-workflow.css?v=<?= @filemtime(__DIR__ . '/../assets/css/surgery-workflow.css') ?>">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>

        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1>Pre-anesthesia Evaluation</h1>
                    <p class="page-subtitle">
                        <?= $h($surgery['patient_name']) ?><?= $age !== null ? ', ' . $age : '' ?><?= !empty($surgery['patient_sex']) ? ' · ' . $h(ucfirst($surgery['patient_sex'])) : '' ?>
                        · <?= $h($surgery['procedure_name']) ?> · <?= $h($slot) ?>
                    </p>
                </div>
                <div class="header-actions">
                    <a class="btn btn-secondary" href="my-surgeries.php">← My Surgeries</a>
                </div>
            </header>

            <?php if ($flash): ?>
                <div class="sx-note <?= $flash['type'] === 'success' ? 'is-ok' : 'is-bad' ?>" role="status" style="margin:0 0 16px;"><?= $h($flash['message']) ?></div>
            <?php endif; ?>
            <?php foreach ($errors as $e): ?>
                <div class="sx-note is-bad" role="alert" style="margin:0 0 16px;"><?= $h($e) ?></div>
            <?php endforeach; ?>

            <section class="card">
                <div class="sx-item-h">
                    <div>
                        <h2 style="margin:0;"><?= $h($surgery['procedure_name']) ?></h2>
                        <div class="sx-meta">
                            <span>Surgeon: <b><?= $h($surgery['surgeon_name']) ?></b></span>
                            <span>Attending: <b><?= $h($surgery['attending_name']) ?></b></span>
                            <span>Reason: <b><?= $h($surgery['reason_diagnosis']) ?></b></span>
                            <span><?= $h(SURGERY_URGENCY_LABELS[$surgery['urgency']]) ?></span>
                            <span>Confinement #<?= (int) $surgery['confinement_id'] ?><?= $surgery['room_location'] ? ' · ' . $h($surgery['room_location']) : '' ?></span>
                        </div>
                    </div>
                    <?= surgery_status_pill($surgery['status']) ?>
                </div>
                <?= render_surgery_tracker($surgery, $eval) ?>
                <?php foreach ($handovers as $ho): ?>
                    <p class="sx-hint">Handed over <?= $h(date('M j, g:i A', strtotime($ho['created_at']))) ?>: <?= $h($ho['from_name']) ?> → <?= $h($ho['to_name']) ?> (<?= $h($ho['reason']) ?>)</p>
                <?php endforeach; ?>
            </section>

            <div class="sx-grid sx-g2" style="margin-top:16px; align-items:start;">
                <section class="card" style="margin:0;">
                    <h2 style="margin:0 0 8px; font-size:15px;">From the patient record</h2>
                    <div class="sx-box">
                        <div class="sx-kv"><span>Latest vitals</span><b>
                                <?php if ($vitalBits): ?>
                                    <?= $h(implode(' · ', $vitalBits)) ?>
                                    <small style="display:block; font-weight:400; color:var(--gm-n-600);"><?= $h(date('M j, Y g:i A', strtotime($vitals['taken_at']))) ?></small>
                                    <?php if ($vitalFlags): ?><span class="sx-flag" style="display:block;"><?= $h(implode(' · ', $vitalFlags)) ?></span><?php endif; ?>
                                <?php else: ?>None recorded<?php endif; ?>
                            </b></div>
                        <div class="sx-kv"><span>Weight · Height</span><b>
                                <?php if ($body): ?>
                                    <?= $h(rtrim(rtrim(number_format((float) $body['weight_kg'], 1), '0'), '.')) ?> kg<?= $body['height_cm'] !== null ? ' · ' . $h(rtrim(rtrim(number_format((float) $body['height_cm'], 1), '0'), '.')) . ' cm' : '' ?><?= $bmi !== null ? ' (BMI ' . $h(number_format($bmi, 1)) . ')' : '' ?>
                                <?php else: ?>None recorded<?php endif; ?>
                            </b></div>
                        <div class="sx-kv"><span>Allergies</span><b<?= $allergies ? ' class="sx-flag"' : '' ?>><?= $h($allergyText) ?></b></div>
                        <div class="sx-kv"><span>Blood type</span><b><?= $h($bloodType ?: 'Not recorded') ?></b></div>
                        <div class="sx-kv"><span>Current medicines</span><b><?= $meds ? $h(implode(' · ', $meds)) : 'None recorded' ?></b></div>
                        <div class="sx-kv"><span>Lab results</span><b>
                                <?php if ($labs): ?>
                                    <?php foreach ($labs as $l): ?>
                                        <span style="display:block;"><?= $h($l['test_name']) ?> · <?= $h(date('M j, Y', strtotime($l['done_at']))) ?>
                                            <?php if ((int) $l['critical'] > 0): ?><span class="sx-flag">· critical</span><?php elseif ((int) $l['abnormal'] > 0): ?><span class="sx-flag">· <?= (int) $l['abnormal'] ?> abnormal</span><?php endif; ?>
                                        </span>
                                    <?php endforeach; ?>
                                <?php else: ?>No released results<?php endif; ?>
                            </b></div>
                    </div>
                    <?php if (count($history) > 0): ?>
                        <h2 style="margin:16px 0 8px; font-size:15px;">Evaluations</h2>
                        <?php foreach ($history as $i => $ev): ?>
                            <div class="sx-kv"><span><?= $h(date('M j, g:i A', strtotime($ev['evaluated_at']))) ?><?= $i === 0 ? ' (counts)' : '' ?></span>
                                <b><?= $h(anesthesia_evaluation_summary($ev, $ev['result'])) ?><small style="display:block; font-weight:400; color:var(--gm-n-600);"><?= $h($ev['anesthesiologist_name']) ?></small></b></div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </section>

                <section class="card" style="margin:0;">
                    <?php if (!$canEvaluate): ?>
                        <h2 style="margin:0 0 8px; font-size:15px;">Evaluation</h2>
                        <p class="sx-hint">This surgery is <?= $h(strtolower(SURGERY_STATUS_LABELS[$surgery['status']])) ?>; it can't be evaluated any more.</p>
                    <?php else: ?>
                        <form method="POST" action="anesthesia-evaluation.php?surgery_id=<?= (int) $surgeryId ?>" id="anesEvalForm" novalidate>
                            <?= csrf_field() ?>
                            <input type="hidden" name="surgery_id" value="<?= (int) $surgeryId ?>">
                            <fieldset style="border:0; padding:0; margin:0;">
                                <legend class="form-label">ASA physical status <span class="required">*</span></legend>
                                <div class="sx-opt is-anes">
                                    <?php foreach (ANES_ASA_LABELS as $k => $lab): ?>
                                        <label><input type="radio" name="asa_class" value="<?= $k ?>" <?= $val('asa_class') === $k ? 'checked' : '' ?>> <span><b>ASA <?= $k ?></b> <small><?= $h($lab) ?></small></span></label>
                                    <?php endforeach; ?>
                                </div>
                                <label class="sx-check"><input type="checkbox" name="asa_emergency" value="1" <?= $checked('asa_emergency') || (!$old && !$eval && $surgery['urgency'] === 'emergency') ? 'checked' : '' ?>> E (emergency surgery)</label>
                            </fieldset>
                            <div class="sx-grid sx-g2" style="margin-top:14px;">
                                <div class="form-group">
                                    <label class="form-label" for="mallampati">Airway (Mallampati)</label>
                                    <select class="form-input" id="mallampati" name="mallampati">
                                        <option value="">Not assessed</option>
                                        <?php foreach (ANES_MALLAMPATI as $m): ?><option value="<?= $m ?>" <?= $val('mallampati') === $m ? 'selected' : '' ?>>Class <?= $m ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label class="form-label" for="npoSince">Fasting (NPO) since <span class="required">*</span></label>
                                    <input class="form-input" type="datetime-local" id="npoSince" name="npo_since" value="<?= $h($val('npo_since')) ?>" max="<?= date('Y-m-d\TH:i') ?>">
                                </div>
                                <div class="form-group">
                                    <label class="form-label" for="anesPlan">Anesthesia plan <span class="required">*</span></label>
                                    <select class="form-input" id="anesPlan" name="anesthesia_plan">
                                        <option value="">Choose…</option>
                                        <?php foreach (ANES_PLAN_LABELS as $k => $lab): ?><option value="<?= $k ?>" <?= $val('anesthesia_plan') === $k ? 'selected' : '' ?>><?= $h($lab) ?></option><?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label class="form-label" for="bloodUnits">Blood type / units ready</label>
                                    <input class="form-input" type="text" id="bloodUnits" name="blood_type_units" maxlength="60" value="<?= $h($val('blood_type_units', $bloodType ? $bloodType . ' · ' : '')) ?>" placeholder="e.g. O+ · 1 unit">
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="anesNotes">Notes / risks discussed</label>
                                <textarea class="form-textarea" id="anesNotes" name="notes" rows="3" maxlength="2000"><?= $h($val('notes')) ?></textarea>
                            </div>
                            <label class="sx-check"><input type="checkbox" name="consent_signed" value="1" <?= $checked('consent_signed') ? 'checked' : '' ?>> Anesthesia consent signed (paper form on file)</label>
                            <div class="form-group" style="margin-top:14px;">
                                <label class="form-label" for="holdReason">Reason for hold <small style="font-weight:400;">(required for On hold)</small></label>
                                <input class="form-input" type="text" id="holdReason" name="hold_reason" maxlength="255" value="<?= $h($old['hold_reason'] ?? '') ?>" placeholder="e.g. BP 182/110 - control first, re-evaluate tomorrow">
                            </div>
                            <div class="sx-note is-warn">On hold needs a reason. The surgeon and the attending doctor are notified, and the surgery stays on hold until you re-evaluate.</div>
                            <div class="sx-acts">
                                <button type="submit" class="btn btn-secondary sx-btn-danger" name="result" value="on_hold">On hold…</button>
                                <button type="submit" class="btn sx-btn-anes" name="result" value="cleared">Cleared for anesthesia</button>
                            </div>
                        </form>
                    <?php endif; ?>
                </section>
            </div>

            <footer class="page-footer">
                <p>&copy; <?= date('Y') ?> GabayMed Hospital Management System</p>
            </footer>
        </main>
    </div>
    <script>
        // On hold needs a reason; the server checks every rule again.
        (function() {
            var f = document.getElementById('anesEvalForm');
            if (!f) return;
            f.addEventListener('submit', function(e) {
                var btn = e.submitter;
                if (btn && btn.value === 'on_hold' && !document.getElementById('holdReason').value.trim()) {
                    e.preventDefault();
                    alert('Please give the reason for putting this surgery on hold.');
                    document.getElementById('holdReason').focus();
                }
            });
        })();
    </script>
    <script src="../assets/js/doctor-dashboard.js"></script>
</body>

</html>

<?php
// patient/includes/medical_history.php
//
// "Past Medical History" + "Allergies" block on patient/book-appointment.php
// (2026-10-30). Stored per person being booked in patient_medical_history
// (migrations/017_patient_medical_history.sql): saved when a booking is
// confirmed, pre-filled the next time.
//
// Form field names (Past history and Allergies must each be answered - "None" counts):
//   past_history[]          none | hypertension | diabetes | asthma | ptb | others
//                           ("none" excludes the rest)
//   past_history_others     text, needed when "others" is checked
//   allergies[]             none | food | drug   ("none" excludes the others)
//   allergy_food_text       text, needed when "food" is checked
//   allergy_drug_text       text, needed when "drug" is checked
//
// Both questions must be answered (None counts as an answer) - that is what
// the "None" boxes are for; a blank form must not be mistaken for "nothing".

/** Blank, normalised history. */
function medical_history_blank(): array
{
    return [
        'none' => false,
        'hypertension' => false,
        'diabetes' => false,
        'asthma' => false,
        'ptb' => false,
        'others' => false,
        'others_text' => '',
        'allergy_none' => false,
        'allergy_food' => false,
        'allergy_drug' => false,
        'food_text' => '',
        'drug_text' => '',
    ];
}

/** Builds the normalised array from $_POST (whitelisted values only). */
function medical_history_from_post(array $post): array
{
    $h = medical_history_blank();
    $past = is_array($post['past_history'] ?? null) ? $post['past_history'] : [];
    foreach (['none', 'hypertension', 'diabetes', 'asthma', 'ptb', 'others'] as $k) {
        $h[$k] = in_array($k, $past, true);
    }
    if ($h['none']) {                             // "None" excludes the conditions
        $h['hypertension'] = $h['diabetes'] = $h['asthma'] = $h['ptb'] = $h['others'] = false;
    }
    $all = is_array($post['allergies'] ?? null) ? $post['allergies'] : [];
    $h['allergy_none'] = in_array('none', $all, true);
    $h['allergy_food'] = in_array('food', $all, true);
    $h['allergy_drug'] = in_array('drug', $all, true);
    if ($h['allergy_none']) {                     // "None" excludes the others
        $h['allergy_food'] = $h['allergy_drug'] = false;
    }
    $h['others_text'] = $h['others'] ? trim((string) ($post['past_history_others'] ?? '')) : '';
    $h['food_text']   = $h['allergy_food'] ? trim((string) ($post['allergy_food_text'] ?? '')) : '';
    $h['drug_text']   = $h['allergy_drug'] ? trim((string) ($post['allergy_drug_text'] ?? '')) : '';
    return $h;
}

/** Returns an error message, or null when the history is acceptable. */
function validate_medical_history(array $h): ?string
{
    if (!$h['none'] && !$h['hypertension'] && !$h['diabetes'] && !$h['asthma'] && !$h['ptb'] && !$h['others']) {
        return "Please answer the Past Medical History question (choose \"None\" if there is nothing to report).";
    }
    if (!$h['allergy_none'] && !$h['allergy_food'] && !$h['allergy_drug']) {
        return "Please answer the Allergies question (choose \"None\" if the patient has no allergies).";
    }
    if ($h['others'] && $h['others_text'] === '') {
        return "Please describe the other past illness you checked.";
    }
    if ($h['allergy_food'] && $h['food_text'] === '') {
        return "Please write the food allergy.";
    }
    if ($h['allergy_drug'] && $h['drug_text'] === '') {
        return "Please write the drug allergy.";
    }
    foreach (['others_text', 'food_text', 'drug_text'] as $k) {
        if (mb_strlen($h[$k]) > 255) {
            return "Medical history answers can be at most 255 characters each.";
        }
    }
    return null;
}

/**
 * Which box a validate_medical_history() message belongs to, so the page
 * can mark that box red (assets/js/form-validate.js). Null = the whole
 * question (the banner says it). (2026-12-12)
 */
function medical_history_error_field(string $msg): ?string
{
    return [
        'Please describe the other past illness you checked.' => 'past_history_others',
        'Please write the food allergy.' => 'allergy_food_text',
        'Please write the drug allergy.' => 'allergy_drug_text',
    ][$msg] ?? null;
}

/** Saved history for a person, or null if never saved (or the table is missing). */
function load_medical_history(mysqli $conn, int $patient_id): ?array
{
    try {
        $stmt = $conn->prepare("SELECT * FROM patient_medical_history WHERE patient_id = ?");
        $stmt->bind_param("i", $patient_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    } catch (mysqli_sql_exception $e) {
        return null; // migration 017 not run yet - the form just starts blank
    }
    if (!$row) return null;
    return [
        'none' => (bool) ($row['history_none'] ?? 0),
        'hypertension' => (bool) $row['has_hypertension'],
        'diabetes' => (bool) $row['has_diabetes'],
        'asthma' => (bool) $row['has_asthma'],
        'ptb' => (bool) $row['has_ptb'],
        'others' => (bool) $row['has_other_condition'],
        'others_text' => (string) $row['other_condition_text'],
        'allergy_none' => (bool) $row['allergy_none'],
        'allergy_food' => (bool) $row['allergy_food'],
        'allergy_drug' => (bool) $row['allergy_drug'],
        'food_text' => (string) $row['allergy_food_text'],
        'drug_text' => (string) $row['allergy_drug_text'],
    ];
}

/** Upserts the history. Best-effort: a failure must never undo a booking. */
function save_medical_history(mysqli $conn, int $patient_id, array $h): bool
{
    try {
        $stmt = $conn->prepare("
            INSERT INTO patient_medical_history
                (patient_id, history_none, has_hypertension, has_diabetes, has_asthma, has_ptb,
                 has_other_condition, other_condition_text,
                 allergy_none, allergy_food, allergy_food_text, allergy_drug, allergy_drug_text)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                history_none = VALUES(history_none), has_hypertension = VALUES(has_hypertension), has_diabetes = VALUES(has_diabetes),
                has_asthma = VALUES(has_asthma), has_ptb = VALUES(has_ptb),
                has_other_condition = VALUES(has_other_condition), other_condition_text = VALUES(other_condition_text),
                allergy_none = VALUES(allergy_none), allergy_food = VALUES(allergy_food),
                allergy_food_text = VALUES(allergy_food_text), allergy_drug = VALUES(allergy_drug),
                allergy_drug_text = VALUES(allergy_drug_text)
        ");
        $hn = (int) $h['none'];
        $ht = (int) $h['hypertension'];
        $db = (int) $h['diabetes'];
        $as = (int) $h['asthma'];
        $pt = (int) $h['ptb'];
        $ot = (int) $h['others'];
        $otx = $h['others_text'] !== '' ? $h['others_text'] : null;
        $an = (int) $h['allergy_none'];
        $af = (int) $h['allergy_food'];
        $ad = (int) $h['allergy_drug'];
        $ftx = $h['food_text'] !== '' ? $h['food_text'] : null;
        $dtx = $h['drug_text'] !== '' ? $h['drug_text'] : null;
        $stmt->bind_param("iiiiiiisiisis", $patient_id, $hn, $ht, $db, $as, $pt, $ot, $otx, $an, $af, $ftx, $ad, $dtx);
        $stmt->execute();
        $stmt->close();
        return true;
    } catch (mysqli_sql_exception $e) {
        error_log('save_medical_history failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * @param array $h     normalised history to pre-fill (medical_history_blank() shape)
 * @param array $opts  { onchange: string  JS run on every change (booking page) }
 */
function render_medical_history(array $h, array $opts = []): void
{
    $onchange = !empty($opts['onchange']) ? ' onchange="' . htmlspecialchars($opts['onchange']) . '"' : '';
    $e = fn($v) => htmlspecialchars((string) $v);
    $check = function (string $name, string $val, bool $on, string $en, string $tl, bool $wide = false) use ($onchange): void {
        $group = rtrim($name, '[]');
?>
        <label class="history-check<?= $wide ? ' is-wide' : '' ?>">
            <input type="checkbox" name="<?= $name ?>" value="<?= $val ?>" data-group="<?= $group ?>" <?= $on ? ' checked' : '' ?><?= $onchange ?>>
            <span><?= htmlspecialchars($en) ?><span class="tl"><?= htmlspecialchars($tl) ?></span></span>
        </label>
    <?php
    };
    ?>
    <div class="history-block" id="history-block">
        <div class="history-title">Past Medical History <small>(Nakaraang sakit o kondisyon)</small></div>
        <p class="history-hint">Check all that apply to the patient <em>(Lagyan ng tsek ang lahat ng angkop)</em></p>
        <fieldset class="history-group">
            <div class="history-grid">
                <?php $check('past_history[]', 'none', $h['none'], 'None', 'Walang nakaraang sakit o kondisyon', true); ?>
                <?php $check('past_history[]', 'hypertension', $h['hypertension'], 'Hypertension', 'Mataas na presyon ng dugo / High Blood'); ?>
                <?php $check('past_history[]', 'diabetes', $h['diabetes'], 'Diabetes', 'Mataas na asukal sa dugo / May sakit sa asukal'); ?>
                <?php $check('past_history[]', 'asthma', $h['asthma'], 'Asthma', 'Hika'); ?>
                <?php $check('past_history[]', 'ptb', $h['ptb'], 'PTB (Pulmonary Tuberculosis)', 'TB sa baga'); ?>
                <?php $check('past_history[]', 'others', $h['others'], 'Others', 'Iba pang sakit/aparato gaya ng Stroke, Sakit sa Puso, atbp.', true); ?>
                <div class="history-detail<?= $h['others'] ? ' is-open' : '' ?>" id="detail-history-others">
                    <label for="history_others_text">Describe the past illness or condition <span class="symptom-required">*</span></label>
                    <textarea id="history_others_text" name="past_history_others" rows="2" maxlength="255"
                        placeholder="e.g. Na-stroke noong 2022, may sakit sa puso" <?= $onchange ? ' oninput="' . htmlspecialchars($opts['onchange']) . '"' : '' ?>><?= $e($h['others_text']) ?></textarea>
                    <small>In your own words, English or Tagalog. The doctor reads this before the visit.</small>
                </div>
            </div>
        </fieldset>

        <div class="history-title">Allergies <small>(Alerhiya)</small></div>
        <fieldset class="history-group" style="margin-top:12px">
            <div class="history-grid">
                <?php $check('allergies[]', 'none', $h['allergy_none'], 'None', 'Walang alerhiya sa pagkain o gamot', true); ?>
                <?php $check('allergies[]', 'food', $h['allergy_food'], 'Food Allergies', 'Alerhiya sa pagkain tulad ng hipon, itlog, atbp.'); ?>
                <?php $check('allergies[]', 'drug', $h['allergy_drug'], 'Drug Allergies', 'Alerhiya sa gamot tulad ng Amoxicillin, Penicillin, atbp.'); ?>
                <div class="history-detail<?= $h['allergy_food'] ? ' is-open' : '' ?>" id="detail-allergy-food">
                    <label for="allergy_food_text">Food allergies <span style="font-weight:400">(Pakisulat)</span></label>
                    <input type="text" id="allergy_food_text" name="allergy_food_text" maxlength="255"
                        placeholder="e.g. Hipon, itlog" value="<?= $e($h['food_text']) ?>" <?= $onchange ? ' oninput="' . htmlspecialchars($opts['onchange']) . '"' : '' ?>>
                </div>
                <div class="history-detail<?= $h['allergy_drug'] ? ' is-open' : '' ?>" id="detail-allergy-drug">
                    <label for="allergy_drug_text">Drug allergies <span style="font-weight:400">(Pakisulat)</span></label>
                    <input type="text" id="allergy_drug_text" name="allergy_drug_text" maxlength="255"
                        placeholder="e.g. Amoxicillin, Penicillin" value="<?= $e($h['drug_text']) ?>" <?= $onchange ? ' oninput="' . htmlspecialchars($opts['onchange']) . '"' : '' ?>>
                </div>
            </div>
        </fieldset>
    </div>
<?php
}

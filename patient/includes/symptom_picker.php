<?php
// patient/includes/symptom_picker.php
//
// The searchable symptom list + "Describe your concern" + "Anything else
// the doctor should know?" boxes (2026-10-12, panel revision "other
// symptoms"). Shared by patient/book-appointment.php and
// staff/walk-in.php so the patient and the front desk see the same list.
// Needs assets/css/symptom-picker.css and assets/js/symptom-picker.js.
//
// The checkboxes are the real symptoms[] inputs; the two boxes are
// symptom_details and patient_notes. What's typed never decides the
// department - see match_department_from_symptoms().

require_once __DIR__ . '/symptom_catalog.php';

/**
 * @param array  $opts {
 *   checked:      string[] keys to pre-check,
 *   details:      string   "Describe your concern" value,
 *   notes:        string   "Anything else" value,
 *   sex:          ?string  patient sex (women's health hidden for male),
 *   birthdate:    ?string  patient birthdate (where "not sure" goes),
 *   onchange:     string   extra JS for each checkbox's onchange (booking page),
 *   submit_btn:   string   id of a button to enable only when complete (walk-in),
 *   for_staff:    bool     wording for the front desk instead of the patient,
 *   show_notes:   bool     show "Anything else the doctor should know?" (default true;
 *                          the patient booking page turns it off, 2026-10-30),
 * }
 */
function render_symptom_picker(array $opts = []): void
{
    $catalog = get_symptom_catalog();
    $checked = $opts['checked'] ?? [];
    $sex = $opts['sex'] ?? null;
    $forStaff = !empty($opts['for_staff']);
    $notSureDept = symptom_not_sure_department($opts['birthdate'] ?? null);
    $notSureWho = $notSureDept === 'Internal Medicine' ? 'a general doctor' : "a {$notSureDept} doctor";

    $departments = [];
?>
    <div class="symptom-picker" id="symptom-picker"
        data-not-sure-dept="<?= htmlspecialchars($notSureDept) ?>"
        <?php if (!empty($opts['submit_btn'])): ?>data-submit-btn="<?= htmlspecialchars($opts['submit_btn']) ?>" <?php endif; ?>>
        <div class="symptom-picker-field" id="symptom-picker-field">
            <input type="text" id="symptom-search" class="symptom-picker-search" placeholder="Select or search symptoms..." autocomplete="off" aria-label="Search symptoms" aria-haspopup="listbox" aria-expanded="false">
            <span class="symptom-picker-caret" aria-hidden="true">&#9662;</span>
        </div>
        <div class="symptom-picker-pop" id="symptom-picker-pop" role="listbox" aria-multiselectable="true">
            <?php foreach (get_symptom_groups() as $groupLabel => $group):
                $keys = array_values(array_filter($group['keys'], fn($k) => isset($catalog[$k])
                    && symptom_allowed_for_sex($catalog[$k], $sex)
                    && symptom_allowed_for_age($catalog[$k], $opts['birthdate'] ?? null)));
                if (!$keys) continue;
                $isNotSure = $keys === ['not_sure'];
            ?>
                <div class="symptom-picker-group<?= $isNotSure ? ' is-not-sure' : '' ?>" data-group="<?= htmlspecialchars($groupLabel) ?>">
                    <div class="symptom-picker-group-title"><?= $group['icon'] ?> <?= htmlspecialchars($groupLabel) ?></div>
                    <?php foreach ($keys as $key):
                        $item = $catalog[$key];
                        $full = $item['label'];
                        $departments[$key] = $item['department'] ?? $notSureDept;
                        $main = symptom_main_label($full);
                        $tl = preg_match('/\((.*)\)$/u', $full, $mm) ? $mm[1] : '';
                        $needs = !empty($item['needs_details']);
                        if ($needs) {
                            $tl .= ($tl !== '' ? ' — ' : '') . ($key === 'not_sure'
                                ? ($forStaff ? "describe it below; {$notSureWho} will see the patient and can refer" : "describe it below; {$notSureWho} will see you and can refer you if needed")
                                : 'describe it below');
                        }
                    ?>
                        <label class="symptom-picker-option" data-search="<?= htmlspecialchars(mb_strtolower($full . ' ' . $groupLabel . ($needs ? ' other iba wala hindi sigurado' : ''))) ?>">
                            <input type="checkbox" name="symptoms[]" value="<?= htmlspecialchars($key) ?>" data-label="<?= htmlspecialchars($main) ?>"
                                <?= $needs ? 'data-needs-details="1"' : '' ?>
                                <?= !empty($opts['onchange']) ? 'onchange="' . htmlspecialchars($opts['onchange']) . '"' : '' ?>
                                <?= in_array($key, $checked, true) ? 'checked' : '' ?>>
                            <span><?= htmlspecialchars($main) ?><?php if ($tl !== ''): ?><small><?= htmlspecialchars($tl) ?></small><?php endif; ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
            <p class="symptom-picker-none" id="symptom-picker-none" hidden>No symptom matches that. Pick &ldquo;Other&rdquo; in the closest group, or &ldquo;None of these fit / I'm not sure&rdquo;, and describe it.</p>
        </div>
    </div>
    <p class="symptom-match-hint" id="symptom-match-hint" data-departments="<?= htmlspecialchars(json_encode($departments)) ?>"></p>

    <div class="symptom-details" id="symptom-details-box" hidden>
        <label for="symptom_details">Describe <?= $forStaff ? "the patient's" : 'your' ?> concern <span class="symptom-required">*</span></label>
        <textarea name="symptom_details" id="symptom_details" rows="3" maxlength="500"
            placeholder="<?= $forStaff ? "In the patient's own words, e.g. Makati ang balat sa braso, may pantal, 1 linggo na" : 'e.g. Sumasakit ang dibdib ko kapag umuubo, 3 araw na' ?>"><?= htmlspecialchars($opts['details'] ?? '') ?></textarea>
        <small>In <?= $forStaff ? "the patient's" : 'your' ?> own words, English or Tagalog. The doctor reads this before the visit. Required when &ldquo;Other&rdquo; or &ldquo;I'm not sure&rdquo; is picked.</small>
    </div>

    <?php if ($opts['show_notes'] ?? true): ?>
        <div class="symptom-notes">
            <label for="patient_notes">Anything else the doctor should know? <small>(optional)</small></label>
            <textarea name="patient_notes" id="patient_notes" rows="2" maxlength="500"
                placeholder="e.g. allergies, how long it has been, medicines being taken"><?= htmlspecialchars($opts['notes'] ?? '') ?></textarea>
        </div>
    <?php endif; ?>
<?php
}

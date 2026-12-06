<?php
// patient/includes/symptom_catalog.php
//
// Powers the PATIENT-facing checkbox symptom picker on
// patient/book-appointment.php (2026-09-16 rework: free-text symptom
// description + manual department/doctor picking replaced with a fixed
// checklist that routes straight to a department, then an
// auto-assigned doctor - see match_department_from_symptoms() below).
//
// "Other" symptoms (2026-10-12, panel revision): every group has an
// "Other ... concern" item and there's a "None of these fit / I'm not
// sure" item. Those need a short description in the patient's own words
// (appointments.symptom_details, 054_symptom_details.sql). The words only
// go to the doctor - routing still comes from the picked items alone.
// staff/walk-in.php now uses this same list (it used to take free text
// and guess the department from keywords with department_matcher.php).
//
// Surgery has no entries here (or in department_matcher.php - see that
// file's own 2026-09-16 note) since patient booking is check-ups only.

/**
 * The fixed list of symptoms a patient can check on the booking form.
 * Each key => ['department' => ..., 'label' => ...].
 *
 * Keys are what's actually submitted (symptoms[]) - never trust the
 * label text itself, only the key, exactly like every other
 * server-validated form field in this app. Labels are English with a
 * Filipino/Tagalog translation in parentheses, matching how real OMCDH
 * patients describe things (see department_matcher.php's own header
 * comment on why - same reasoning applies here).
 *
 * Rendered on the page grouped under patient-friendly category headers
 * (see patient/book-appointment.php's $symptom_groups) rather than the
 * exact department name - a patient doesn't need to know "OB-GYN" is
 * the department, just that "Pregnancy & Women's Health" is the right
 * group for what they're checking.
 */
function get_symptom_catalog(): array
{
    return [
        // ---- OB-GYN ----
        // female_only (2026-09-27, panel revision): hidden from - and
        // refused for - male patients. See symptom_allowed_for_sex().
        'ob_pregnant' => ['department' => 'OB-GYN', 'label' => 'Pregnant / prenatal check-up (Buntis / prenatal checkup)', 'female_only' => true, 'adult_only' => true],
        'ob_family_planning' => ['department' => 'OB-GYN', 'label' => 'Family planning consultation (Pagpaplano ng pamilya)', 'female_only' => true, 'adult_only' => true],
        'ob_menstrual' => ['department' => 'OB-GYN', 'label' => 'Menstrual or period problems (Problema sa regla)', 'female_only' => true, 'adult_only' => true],
        'ob_postpartum' => ['department' => 'OB-GYN', 'label' => 'Postpartum / after-delivery care (Pangangalaga pagkatapos manganak)', 'female_only' => true, 'adult_only' => true],
        'ob_other' => ['department' => 'OB-GYN', 'label' => "Other women's health concern (Iba pang alalahanin sa kalusugan ng babae)", 'female_only' => true, 'needs_details' => true, 'adult_only' => true],

        // ---- Pediatrics ----
        'ped_fever_cough' => ['department' => 'Pediatrics', 'label' => 'Child has fever, cough, or colds (Lagnat, ubo, o sipon ng bata)', 'child_only' => true],
        'ped_vaccination' => ['department' => 'Pediatrics', 'label' => 'Vaccination / immunization (Bakuna)', 'child_only' => true],
        'ped_growth_checkup' => ['department' => 'Pediatrics', 'label' => 'Child wellness / growth check-up (Regular checkup ng bata)', 'child_only' => true],
        'ped_newborn' => ['department' => 'Pediatrics', 'label' => 'Newborn or infant concern (Alalahanin sa sanggol)', 'child_only' => true],
        'ped_other' => ['department' => 'Pediatrics', 'label' => 'Other child health concern (Iba pang alalahanin sa kalusugan ng bata)', 'needs_details' => true, 'child_only' => true],

        // ---- Internal Medicine ----
        'im_fever_cough' => ['department' => 'Internal Medicine', 'label' => 'Fever, cough, or colds (Lagnat, ubo, o sipon)', 'adult_only' => true],
        'im_headache_bodypain' => ['department' => 'Internal Medicine', 'label' => 'Headache or body pain (Sakit ng ulo o katawan)', 'adult_only' => true],
        'im_stomach' => ['department' => 'Internal Medicine', 'label' => 'Stomach pain, diarrhea, or vomiting (Sakit ng tiyan, pagtatae, o pagsusuka)', 'adult_only' => true],
        'im_chronic_condition' => ['department' => 'Internal Medicine', 'label' => 'High blood pressure / diabetes follow-up (Altapresyon / diyabetis)', 'adult_only' => true],
        'im_general_checkup' => ['department' => 'Internal Medicine', 'label' => 'General check-up (Pangkalahatang checkup)', 'adult_only' => true],
        'im_other' => ['department' => 'Internal Medicine', 'label' => 'Other adult health concern (Iba pang alalahanin sa kalusugan)', 'needs_details' => true, 'adult_only' => true],

        // ---- Pulmonology ----
        'pu_breathing_difficulty' => ['department' => 'Pulmonology', 'label' => 'Difficulty breathing or asthma attack (Hirap huminga o atake ng hika)', 'adult_only' => true],
        'pu_chronic_cough' => ['department' => 'Pulmonology', 'label' => 'Long-lasting cough, 2 weeks or more (Matagal na ubo)', 'adult_only' => true],
        'pu_chest_tightness' => ['department' => 'Pulmonology', 'label' => 'Chest tightness or wheezing (Paninikip ng dibdib)', 'adult_only' => true],
        'pu_other' => ['department' => 'Pulmonology', 'label' => 'Other breathing or lung concern (Iba pang problema sa paghinga o baga)', 'needs_details' => true, 'adult_only' => true],

        // ---- None of these fit (2026-10-12) ----
        // No department of its own: routed by symptom_not_sure_department()
        // - Internal Medicine (general doctor), Pediatrics for a child.
        'not_sure' => ['department' => null, 'label' => "None of these fit / I'm not sure (Wala sa listahan / hindi sigurado)", 'needs_details' => true, 'not_sure' => true],
    ];
}

/**
 * Re-derives a department from a set of submitted symptom keys, from
 * scratch, server-side - the ONLY code path patient/book-appointment.php
 * trusts for "which department is this." The old wizard's hidden
 * confirmed_department/department_override inputs are gone entirely
 * (there's no manual override left to submit) - the department is
 * always recomputed from symptoms[] alone, both on the AJAX match call
 * and again on the real confirm_booking submit, same "never trust the
 * client" rule as everything else in this booking flow.
 *
 * Tie-break rule: if the checked symptoms point at more than one
 * department with an equal count, this is NOT resolved automatically -
 * a patient checking one OB-GYN box and one Pediatrics box, for
 * example, genuinely needs two different kinds of care, and this app's
 * schema only supports one department per appointment (appointments.
 * department_id is a single column). Returns an error asking the
 * patient to narrow it down rather than silently guessing which one
 * they meant.
 *
 * "Other ..." items count for their own group like any other item.
 * "not_sure" (2026-10-12) never counts toward a department: on its own it
 * goes to symptom_not_sure_department(); next to real picks it's ignored
 * for routing and only kept in the labels.
 *
 * @param string[] $submittedKeys
 * @param string|null $patientBirthdate  Y-m-d, used only for "not sure"
 * @return array{success:bool, error?:string, department?:string, matched_labels?:string[], needs_details?:bool, not_sure_only?:bool}
 */
function match_department_from_symptoms(array $submittedKeys, ?string $patientSex = null, ?string $patientBirthdate = null): array
{
    $catalog = get_symptom_catalog();

    // Only keys that actually exist in the catalog count - anything else
    // (tampered/unknown value) is silently dropped rather than trusted.
    $validKeys = array_values(array_unique(array_intersect(array_map('strval', $submittedKeys), array_keys($catalog))));

    if (empty($validKeys)) {
        return ['success' => false, 'error' => 'Please check at least one symptom that applies to you.'];
    }

    // Pregnancy / women's health items can't be booked for a male
    // patient (2026-09-27). The page never shows them to one, so this
    // only catches a tampered form.
    foreach ($validKeys as $key) {
        if (!symptom_allowed_for_sex($catalog[$key], $patientSex)) {
            return ['success' => false, 'error' => "Pregnancy and women's health concerns can't be booked for a male patient."];
        }
        // Age (2026-10-12, family members): a child books only Child &
        // Baby concerns, an adult never does. The page never shows the
        // other ones, so this only catches a tampered form.
        if (!symptom_allowed_for_age($catalog[$key], $patientBirthdate)) {
            return ['success' => false, 'error' => !empty($catalog[$key]['child_only'])
                ? 'Child & Baby concerns are booked for a child. Add your child in My Family and book for them.'
                : 'For a child, please pick from the Child & Baby concerns.'];
        }
    }

    $needsDetails = false;
    $notSure = false;
    $countsByDept = [];
    $labelsByDept = [];
    foreach ($validKeys as $key) {
        if (!empty($catalog[$key]['needs_details'])) {
            $needsDetails = true;
        }
        if (!empty($catalog[$key]['not_sure'])) {
            $notSure = true;
            continue;
        }
        $dept = $catalog[$key]['department'];
        $countsByDept[$dept] = ($countsByDept[$dept] ?? 0) + 1;
        $labelsByDept[$dept][] = $catalog[$key]['label'];
    }

    // Only "None of these fit / I'm not sure" was picked.
    if (empty($countsByDept)) {
        return [
            'success'        => true,
            'department'     => symptom_not_sure_department($patientBirthdate),
            'matched_labels' => [$catalog['not_sure']['label']],
            'needs_details'  => true,
            'not_sure_only'  => true,
        ];
    }

    arsort($countsByDept);
    $topCount = reset($countsByDept);
    $topDepartments = array_keys(array_filter($countsByDept, fn($c) => $c === $topCount));

    if (count($topDepartments) > 1) {
        return [
            'success' => false,
            'error' => "It looks like you selected symptoms for more than one type of care. Please check symptoms for just your main concern for this visit. You can mention the others in \"Anything else the doctor should know?\".",
        ];
    }

    $department = $topDepartments[0];
    $labels = $labelsByDept[$department];
    if ($notSure) {
        $labels[] = $catalog['not_sure']['label'];
    }

    return [
        'success'        => true,
        'department'     => $department,
        'matched_labels' => $labels,
        'needs_details'  => $needsDetails,
        'not_sure_only'  => false,
    ];
}

/**
 * Where "None of these fit / I'm not sure" goes (2026-10-12): the general
 * doctor (Internal Medicine), or Pediatrics for a patient under 18. A
 * missing birthdate counts as an adult.
 */
function symptom_not_sure_department(?string $patientBirthdate): string
{
    if ($patientBirthdate && strtotime($patientBirthdate)) {
        $age = (new DateTime($patientBirthdate))->diff(new DateTime('today'))->y;
        if ($age < 18) {
            return 'Pediatrics';
        }
    }
    return 'Internal Medicine';
}

/** "English (Tagalog)" -> "English". */
function symptom_main_label(string $label): string
{
    return preg_match('/^(.*?)\s*\((.*)\)$/u', $label, $m) ? $m[1] : $label;
}

/**
 * Checks the two typed boxes (2026-10-12) against a successful match.
 * "Describe your concern" is required when an "Other" item or "not sure"
 * was picked. Returns an error message, or null when fine.
 */
function validate_symptom_texts(array $match, string $details, string $notes): ?string
{
    if (!empty($match['needs_details']) && mb_strlen($details) < 5) {
        return 'Please describe your concern in a few words - you picked "Other" or "I\'m not sure".';
    }
    if (mb_strlen($details) > 500 || mb_strlen($notes) > 500) {
        return 'Please keep each box under 500 characters.';
    }
    return null;
}

/**
 * Whether a patient of this sex may pick this catalog item (2026-09-27,
 * panel revision "if the patient is male, pregnancy is out of the
 * options"). Only items marked female_only are restricted, and only for a
 * patient recorded as male - unknown/missing sex hides nothing.
 */
function symptom_allowed_for_sex(array $item, ?string $patientSex): bool
{
    return empty($item['female_only']) || strtolower((string) $patientSex) !== 'male';
}

/**
 * Age rule (2026-10-12, family members): Child & Baby items
 * (child_only) are for patients under 18; adult_only items are for 18
 * and over. An unknown birthdate counts as an adult.
 */
function symptom_allowed_for_age(array $item, ?string $patientBirthdate): bool
{
    $isMinor = false;
    if ($patientBirthdate && strtotime($patientBirthdate)) {
        $isMinor = (new DateTime($patientBirthdate))->diff(new DateTime('today'))->y < 18;
    }
    if (!empty($item['child_only'])) {
        return $isMinor;
    }
    if (!empty($item['adult_only'])) {
        return !$isMinor;
    }
    return true;
}

/**
 * The booking page's symptom groups without what this patient can't pick;
 * a group left empty is dropped entirely.
 *
 * @param array<string, string[]> $groups label => catalog keys
 * @return array<string, string[]>
 */
function symptom_groups_for_sex(array $groups, ?string $patientSex): array
{
    $catalog = get_symptom_catalog();
    $out = [];
    foreach ($groups as $label => $keys) {
        $kept = array_values(array_filter($keys, fn($k) => isset($catalog[$k]) && symptom_allowed_for_sex($catalog[$k], $patientSex)));
        if ($kept) {
            $out[$label] = $kept;
        }
    }
    return $out;
}

/**
 * The symptom groups in display order (group label => [icon, catalog
 * keys]). Shared by patient/book-appointment.php and staff/walk-in.php
 * (2026-10-12) so both always offer the same list. "Not on the list"
 * holds only "None of these fit / I'm not sure" and is always last.
 *
 * @return array<string, array{icon:string, keys:string[]}>
 */
function get_symptom_groups(): array
{
    return [
        "Pregnancy & Women's Health" => ['icon' => '🤰', 'keys' => ['ob_pregnant', 'ob_family_planning', 'ob_menstrual', 'ob_postpartum', 'ob_other']],
        'Child & Baby Health' => ['icon' => '👶', 'keys' => ['ped_fever_cough', 'ped_vaccination', 'ped_growth_checkup', 'ped_newborn', 'ped_other']],
        'General / Adult Health' => ['icon' => '🩺', 'keys' => ['im_fever_cough', 'im_headache_bodypain', 'im_stomach', 'im_chronic_condition', 'im_general_checkup', 'im_other']],
        'Breathing & Lungs' => ['icon' => '🫁', 'keys' => ['pu_breathing_difficulty', 'pu_chronic_cough', 'pu_chest_tightness', 'pu_other']],
        'Not on the list' => ['icon' => '❔', 'keys' => ['not_sure']],
    ];
}

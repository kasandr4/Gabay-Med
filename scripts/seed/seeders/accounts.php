<?php
// scripts/seed/seeders/accounts.php
//
// Creates staff accounts (one extra doctor per active OPD department, a
// front desk clerk, an inventory counter, a pharmacist, a lab tech for
// every lab section that has none, plus one unassigned tech) and the
// patient population. Also loads the EXISTING staff into $ctx so later
// seeders spread work across both (e.g. Camile's HEMA queue fills up too).
//
// Seeded staff get fixed, easy-to-type phone numbers 0995000xxxx so they
// can be listed on a credentials sheet; patients get random 0995 numbers.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const SEED_DOCTORS = [
    ['Internal Medicine', 'Ricardo', 'Villanueva', 'male'],
    ['Internal Medicine', 'Angela', 'Soriano', 'female'],
    ['Pediatrics', 'Kristine', 'Magbanua', 'female'],
    ['OB-GYN', 'Maricel', 'Dimaano', 'female'],
    ['Pulmonology', 'Arnel', 'Castillo', 'male'],
];

const SEED_LAB_TECHS = [
    ['HEMA', 'Ronaldo', 'Pascual', 'male'],
    ['CHEM', 'Liezel', 'Atienza', 'female'],
    ['CM', 'Janine', 'Fajardo', 'female'],
    ['MICRO', 'Paolo', 'Leynes', 'male'],
    ['IMMUNO', 'Aileen', 'Salazar', 'female'],
    ['BLOOD', 'Noel', 'Ilagan', 'male'],
    [null, 'Gemma', 'Marasigan', 'female'], // unassigned - sees every section
];

function seed_accounts(array &$ctx, int $patientCount): void
{
    $conn = $ctx['conn'];

    foreach ($conn->query("SELECT phone_number, email FROM users") as $row) {
        $ctx['used_phones'][$row['phone_number']] = true;
        if (!empty($row['email'])) {
            $ctx['used_emails'][strtolower($row['email'])] = true;
        }
    }

    // ---- reference data -------------------------------------------------
    $ctx['depts'] = [];
    foreach ($conn->query("SELECT department_id, department_name, is_active FROM departments") as $row) {
        $ctx['all_depts'][$row['department_name']] = (int) $row['department_id'];
        if ((int) $row['is_active'] === 1 && isset(SEED_OPD_CASES[$row['department_name']])) {
            $ctx['depts'][$row['department_name']] = (int) $row['department_id'];
        }
    }
    $ctx['sections'] = [];
    foreach ($conn->query("SELECT section_id, code, name FROM lab_sections WHERE is_active = 1") as $row) {
        $ctx['sections'][$row['code']] = (int) $row['section_id'];
    }

    $staffCreatedAt = fmt(add_days($ctx['start'], -rnd(20, 40)));
    $staffPhone = 1;
    $nextStaffPhone = function () use (&$ctx, &$staffPhone): string {
        do {
            $phone = '+63995000' . str_pad((string) $staffPhone++, 4, '0', STR_PAD_LEFT); // +63 format (2026-10-15)
        } while (isset($ctx['used_phones'][$phone]));
        $ctx['used_phones'][$phone] = true;
        return $phone;
    };

    $createStaff = function (string $role, string $first, string $last, string $sex, array $extra = []) use (&$ctx, $staffCreatedAt, $nextStaffPhone): int {
        $phone = $nextStaffPhone();
        $id = seed_insert($ctx, 'users', array_merge([
            'role' => $role,
            'status' => 'active',
            'account_status' => 'active',
            'phone_number' => $phone,
            'password' => $ctx['pw_hash'],
            'email' => seed_email($ctx, $first, $last),
            'first_name' => $first,
            'last_name' => $last,
            'sex' => $sex,
            'birthdate' => fmt_date(add_days(dt('1975-01-01'), rnd(0, 7000))),
            'address' => seed_address(),
            'is_active' => 1,
            'created_at' => $staffCreatedAt,
        ], $extra));
        $ctx['credentials'][] = [$role . (isset($extra['staff_type']) ? " ({$extra['staff_type']})" : ''), "{$first} {$last}", $phone];
        return $id;
    };

    // ---- doctors --------------------------------------------------------
    foreach (SEED_DOCTORS as [$deptName, $first, $last, $sex]) {
        if (!isset($ctx['depts'][$deptName])) {
            continue; // department inactive/renamed on this install
        }
        $id = $createStaff('doctor', $first, $last, $sex, ['department_id' => $ctx['depts'][$deptName]]);
        $ctx['seeded_doctor_ids'][] = $id;
        $ctx['credentials'][count($ctx['credentials']) - 1][0] = "doctor - {$deptName}";
    }

    $ctx['front_desk'][] = $createStaff('staff', 'Rowena', 'Pascual', 'female', ['staff_type' => 'front_desk']);
    $ctx['inventory_staff'][] = $createStaff('staff', 'Jerome', 'Umali', 'male', ['staff_type' => 'inventory']);
    $ctx['pharmacists'][] = $createStaff('pharmacist', 'Carlo', 'Mercado', 'male');

    foreach (SEED_LAB_TECHS as [$code, $first, $last, $sex]) {
        if ($code !== null && !isset($ctx['sections'][$code])) {
            continue;
        }
        $createStaff('laboratory', $first, $last, $sex, ['lab_section_id' => $code !== null ? $ctx['sections'][$code] : null]);
        $ctx['credentials'][count($ctx['credentials']) - 1][0] = 'laboratory - ' . ($code ?? 'all sections');
    }

    // ---- load everyone who can do work (existing + seeded) ---------------
    $ctx['doctors'] = [];
    $rows = seed_all(
        $conn,
        "SELECT u.user_id, u.first_name, u.last_name, u.department_id, d.department_name, d.is_active AS dept_active
         FROM users u JOIN departments d ON d.department_id = u.department_id
         WHERE u.role = 'doctor' AND u.is_active = 1 AND u.archived_at IS NULL"
    );
    foreach ($rows as $r) {
        $doc = [
            'id' => (int) $r['user_id'],
            'name' => 'Dr. ' . $r['first_name'] . ' ' . $r['last_name'],
            'dept_id' => (int) $r['department_id'],
            'dept' => $r['department_name'],
            'seeded' => in_array((int) $r['user_id'], $ctx['seeded_doctor_ids'] ?? [], true),
        ];
        if ($r['department_name'] === 'Surgery') {
            $ctx['surgeons'][] = $doc;
        } elseif ((int) $r['dept_active'] === 1 && isset($ctx['depts'][$r['department_name']])) {
            $ctx['doctors'][] = $doc;
        }
    }

    $load = fn(string $where) => array_map('intval', array_column(
        seed_all($conn, "SELECT user_id FROM users WHERE {$where} AND is_active = 1 AND archived_at IS NULL"),
        'user_id'
    ));
    $ctx['front_desk'] = $load("role = 'staff' AND staff_type = 'front_desk'");
    $ctx['inventory_staff'] = $load("role = 'staff' AND staff_type = 'inventory'");
    $ctx['pharmacists'] = $load("role = 'pharmacist'");
    $ctx['admins'] = $load("role = 'admin'");
    $ctx['lab_techs'] = [];
    foreach (seed_all($conn, "SELECT user_id, lab_section_id FROM users WHERE role = 'laboratory' AND is_active = 1 AND archived_at IS NULL") as $r) {
        $ctx['lab_techs'][] = ['id' => (int) $r['user_id'], 'section_id' => $r['lab_section_id'] !== null ? (int) $r['lab_section_id'] : null];
    }
    $ctx['staff_names'] = [];
    foreach ($conn->query("SELECT user_id, first_name, last_name, role FROM users WHERE role <> 'patient'") as $r) {
        $ctx['staff_names'][(int) $r['user_id']] = [$r['first_name'] . ' ' . $r['last_name'], $r['role']];
    }

    // ---- patients -------------------------------------------------------
    $bloodTypes = ['O+' => 40, 'A+' => 22, 'B+' => 24, 'AB+' => 6, 'O-' => 2, 'A-' => 1, 'B-' => 1, 'Unknown' => 4];
    $verifier = $ctx['front_desk'][0] ?? null;
    $priorityCounter = 1000;

    for ($i = 0; $i < $patientCount; $i++) {
        $sex = chance(0.55) ? 'female' : 'male';
        $band = pick_weighted(['child' => 20, 'teen' => 5, 'adult' => 55, 'senior' => 20]);
        [$minAge, $maxAge] = ['child' => [0, 12], 'teen' => [13, 17], 'adult' => [18, 59], 'senior' => [60, 86]][$band];
        $birthdate = fmt_date(add_days($ctx['today'], -rnd($minAge * 365 + 30, $maxAge * 365 + 330)));
        $age = age_on($birthdate, $ctx['today']);

        if ($age < 13) {
            $first = pick($sex === 'female' ? SEED_CHILD_FEMALE_FIRST : SEED_CHILD_MALE_FIRST);
        } else {
            $first = pick($sex === 'female' ? SEED_FEMALE_FIRST : SEED_MALE_FIRST);
        }
        $last = pick(SEED_LAST_NAMES);

        // Minors are usually registered at the counter as walk-in guests.
        $isAccount = $age >= 18 ? chance(0.70) : chance(0.15);

        $priority = 'regular';
        if ($age >= 60) {
            $priority = 'senior';
        } elseif ($age >= 5 && chance(0.06)) {
            $priority = 'pwd';
        } elseif (chance(0.03)) {
            $priority = 'ip';
        }
        $priorityStatus = 'unverified';
        $priorityNo = null;
        $verifiedAt = null;
        if ($priority !== 'regular' && chance(0.8) && $verifier) {
            $priorityStatus = 'verified';
            $priorityCounter++;
            $priorityNo = ['senior' => 'SC-PINA-', 'pwd' => 'PWD-0452-', 'ip' => 'IP-NCIP-'][$priority] . str_pad((string) $priorityCounter, 6, '0', STR_PAD_LEFT);
            $verifiedAt = fmt(add_days($ctx['start'], -rnd(1, 30)));
        }

        $createdAt = add_days($ctx['start'], -rnd(1, 90));
        $row = [
            'role' => 'patient',
            'status' => 'active',
            'account_status' => $isAccount ? 'active' : 'guest',
            'phone_number' => seed_phone($ctx),
            'password' => $isAccount ? $ctx['pw_hash'] : null,
            'email' => $isAccount ? seed_email($ctx, $first, $last) : null,
            'first_name' => $first,
            'last_name' => $last,
            'birthdate' => $birthdate,
            'philhealth_id' => chance(0.6) ? sprintf('%02d-%09d-%d', rnd(1, 19), rnd(100000000, 999999999), rnd(0, 9)) : null,
            'sex' => $sex,
            'priority_type' => $priority,
            'priority_status' => $priorityStatus,
            'priority_id_number' => $priorityNo,
            'priority_verified_by' => $priorityStatus === 'verified' ? $verifier : null,
            'priority_verified_at' => $verifiedAt,
            'address' => seed_address(),
            'blood_type' => pick_weighted($bloodTypes),
            'civil_status' => $age < 20 ? 'Single' : pick_weighted(['Single' => 35, 'Married' => 50, 'Widowed' => 10, 'Separated' => 5]),
            'emergency_contact_name' => pick(chance(0.5) ? SEED_FEMALE_FIRST : SEED_MALE_FIRST) . ' ' . $last,
            'emergency_contact_number' => '+639' . rnd(10, 99) . str_pad((string) rnd(0, 9999999), 7, '0', STR_PAD_LEFT),
            'is_active' => 1,
            'created_at' => fmt($createdAt),
        ];
        $id = seed_insert($ctx, 'users', $row);

        if ($isAccount && chance(0.6)) {
            seed_insert($ctx, 'patient_profiles', [
                'patient_id' => $id,
                'blood_type' => $row['blood_type'],
                'civil_status' => $row['civil_status'],
                'emergency_contact_name' => $row['emergency_contact_name'],
                'emergency_contact_number' => $row['emergency_contact_number'],
                'allergies' => pick_weighted(['None known' => 70, 'Penicillin' => 8, 'Seafood' => 12, 'Sulfa drugs' => 4, 'Dust mites' => 6]),
                'current_medications' => $age >= 45 && chance(0.4) ? pick(['Losartan 50mg once a day', 'Metformin 500mg twice a day', 'Amlodipine 5mg once a day']) : null,
                'created_at' => fmt($createdAt),
            ]);
        }

        $ctx['patients'][$id] = [
            'id' => $id,
            'name' => $first . ' ' . $last,
            'sex' => $sex,
            'age' => $age,
            'account' => $isAccount,
            'priority' => $priority,
            'priority_verified' => $priorityStatus === 'verified',
            'no_shows' => 0,
            'late_cancels' => 0,
            'blocked' => false,
            'deceased' => false,
            'busy_until' => null, // confined until (Y-m-d), inclusive
        ];
        if ($isAccount && count($ctx['sample_patients'] ?? []) < 3 && $age >= 18) {
            $ctx['sample_patients'][] = $id;
            $ctx['credentials'][] = ['patient', $row['first_name'] . ' ' . $row['last_name'], $row['phone_number']];
        }
    }

    seed_log(sprintf(
        '  accounts: %d doctors on file (%d new), %d patients, %d lab techs, %d front desk, %d inventory, %d pharmacists',
        count($ctx['doctors']),
        count($ctx['seeded_doctor_ids'] ?? []),
        $patientCount,
        count($ctx['lab_techs']),
        count($ctx['front_desk']),
        count($ctx['inventory_staff']),
        count($ctx['pharmacists'])
    ));
}

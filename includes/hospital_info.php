<?php
// includes/hospital_info.php
//
// The hospital's details, in ONE array (hospital_info()) - read by every page
// that shows them: the landing page, the shared public footer
// (includes/public_footer.php), the Privacy Notice and Terms of Use
// (privacy.php, terms.php via includes/legal_info.php), the patient portal,
// and the printed lab results and reports.
//
// History:
//   2026-10-17 (panel revision: "check all the false advertising"): four
//   pages showed three different phone numbers and two different emails,
//   some made up. They were moved here so they can never disagree again.
//   The address, phone numbers and email are what a public clinic directory
//   (clinicfinderph.com) lists for OMCDH - CONFIRM THEM WITH THE HOSPITAL.
//   Clinic hours match the booking system itself (includes/slot_grid.php:
//   slots from 8:00 AM to 5:00 PM; doctors' schedules are Monday to Friday).
//   The lunch break (no consultations) is 12:00 PM - 1:00 PM since
//   2026-12-07 - set ONCE as LUNCH_START / LUNCH_END in includes/slot_grid.php.
//
//   2026-12-08: lab_name / lab_address / lab_email / pathologist_name /
//   pathologist_license for the printed lab results
//   (includes/lab_result_print.php).
//
//   2026-12-06: the Privacy Notice's own facts array (LEGAL_FACTS in
//   includes/legal_info.php) was merged in here, so there is one copy.
//   Anything the hospital has not confirmed yet is HOSPITAL_TBC - pages show
//   it as "[To be confirmed by OMCDH]". Never replace it with a guess.
//
// To change a detail, change it here only - every page follows.

if (!function_exists('hospital_info')) {
    // Shown wherever a detail hasn't been confirmed by the hospital yet.
    define('HOSPITAL_TBC', '[To be confirmed by OMCDH]');

    function hospital_info(): array
    {
        return [
            'name'            => 'Oriental Mindoro Central District Hospital',
            'short'           => 'OMCDH',
            // Address, phone and email: from OMCDH's own printed Doctors Schedule
            // of Duties (Dec 2026). Mobile: still from the public clinic
            // directory - confirm with OMCDH.
            'address'         => 'Papandayan, Pinamalayan, Oriental Mindoro',
            'phone'           => '(043) 398 0350',
            'mobile'          => '0928 505 8526',
            'email'           => 'omcdh@ormindoro.gov.ph',
            // Chief of Hospital - printed under "Approved by" on the duty schedule.
            // Leave '' to print a blank line for a handwritten name and signature.
            'chief_name'      => 'DANTE A. NUESTRO, MD, MHA',
            'chief_title'     => 'Chief of Hospital',
            // Clinical Laboratory - header and pathologist line of the printed
            // results, from OMCDH's own result sheets (docs/omcdh-lab-forms,
            // Dec 2026). The medical technologist's name and license number
            // come from the user who entered the result (Admin > User
            // Management > PRC license).
            'lab_name'            => 'Clinical Laboratory Department',
            'lab_address'         => 'Strong Republic Nautical Highway, Papandayan, Pinamalayan, Oriental Mindoro',
            'lab_email'           => 'omcdh.laboratory@gmail.com',
            'pathologist_name'    => 'JONATHAN Q. LEVISTE, MD, MHA, FPSP',
            'pathologist_license' => '0079063',
            // Clinic / office hours (from the booking system's own slots).
            'hours'           => 'Monday to Friday, 8:00 AM – 5:00 PM',
            'hours_short'     => '8 AM – 5 PM',
        ];
    }

    /** One detail, or HOSPITAL_TBC when it is missing or empty. */
    function hospital_detail(string $key): string
    {
        $v = trim((string) (hospital_info()[$key] ?? ''));
        return $v === '' ? HOSPITAL_TBC : $v;
    }

    /** "tel:" link target for a number as written ("(043) 738-9362" -> "+63437389362"). */
    function hospital_tel(string $number): string
    {
        $digits = preg_replace('/\D/', '', $number);
        if (strpos($digits, '0') === 0) {
            $digits = '63' . substr($digits, 1);
        }
        return '+' . $digits;
    }

    /** One line for printed letterheads: "address · Tel. ... · email". */
    function hospital_letterhead_contact(): string
    {
        $h = hospital_info();
        return $h['address'] . ' · Tel. ' . $h['phone'] . ' · ' . $h['email'];
    }
}

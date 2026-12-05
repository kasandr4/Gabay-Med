<?php
// includes/hospital_info.php
//
// The hospital's contact details and clinic hours, in ONE place
// (2026-10-17, panel revision: "check all the false advertising").
// Before this, four different pages showed three different phone numbers
// and two different emails - some of them made up:
//   * index.php:            (043) 284-1234, hello@omcdh.gov.ph
//   * patient/dashboard.php,
//     patient/book-appointment.php,
//     patient/book-appointment-actions.php: (043) 398 0350, omcdh@ormindoro.gov.ph
//   * the printed lab results and reports had none at all.
// Every page now reads from here, so they can never disagree again.
//
// The phone numbers and email below are what a public clinic directory
// (clinicfinderph.com) lists for OMCDH. CONFIRM THEM WITH THE HOSPITAL and
// change them here only - every page follows.
//
// Clinic hours match the booking system itself (includes/slot_grid.php:
// slots from 8:00 AM to 5:00 PM with an 11:00 AM - 1:00 PM lunch break;
// doctors' schedules are Monday to Friday).

if (!function_exists('hospital_info')) {
    function hospital_info(): array
    {
        return [
            'name'        => 'Oriental Mindoro Central District Hospital',
            'short'       => 'OMCDH',
            'address'     => 'Papandayan, Pinamalayan, Oriental Mindoro',
            'phone'       => '(043) 738-9362',
            'mobile'      => '0928 505 8526',
            'email'       => 'omcdh_hospital@yahoo.com',
            'hours'       => 'Monday to Friday, 8:00 AM – 5:00 PM',
            'hours_short' => '8 AM – 5 PM',
        ];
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

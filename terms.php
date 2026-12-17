<?php
// terms.php - Terms of Use (public, no login), 2026-12-06.
//
// Hospital facts still to be confirmed are in ONE array at the top of
// includes/hospital_info.php (hospital_info()), shared with privacy.php.
//
// The booking numbers below are read LIVE from System Settings, so this page
// always says what the system really does:
//   booking_window_days               - how far ahead you can book
//   no_show_grace_minutes             - includes/no_show_policy.php: no
//                                       check-in this long after the slot
//                                       starts = marked "no-show"
//   no_show_strike_limit              - that many no-shows = account blocked
//                                       (users.status 'blocked'; the patient
//                                       sees patient/blocked.php until the
//                                       front desk reactivates it)
//   late_cancellation_window_minutes  - includes/cancellation_policy.php:
//                                       a cancellation this close to the slot
//                                       is counted, but never blocks
// If the database can't be reached, the same defaults as those files are used.

require_once __DIR__ . '/includes/error_handler.php'; // crash page + error reference (2026-12-17)
require_once __DIR__ . '/includes/legal_info.php';

$rules = ['days' => 15, 'grace' => 30, 'strikes' => 3, 'late' => 120];
try {
    require_once __DIR__ . '/config/db.php';
    require_once __DIR__ . '/includes/system_settings.php';
    $rules = [
        'days'    => get_setting_int($conn, 'booking_window_days', 15),
        'grace'   => get_setting_int($conn, 'no_show_grace_minutes', 30),
        'strikes' => get_setting_int($conn, 'no_show_strike_limit', 3),
        'late'    => get_setting_int($conn, 'late_cancellation_window_minutes', 120),
    ];
} catch (Throwable $e) {
    // keep the defaults
}

/** "15 minutes", "1 hour", "2 hours", "1 hour 30 minutes". */
function terms_minutes(int $m): string
{
    $h = intdiv($m, 60);
    $r = $m % 60;
    $parts = [];
    if ($h > 0) {
        $parts[] = $h . ' ' . ($h === 1 ? 'hour' : 'hours');
    }
    if ($r > 0 || $h === 0) {
        $parts[] = $r . ' ' . ($r === 1 ? 'minute' : 'minutes');
    }
    return implode(' ', $parts);
}

$sections = [
    'using'     => 'Using the portal',
    'account'   => 'One account per person',
    'password'  => 'Keep your password private',
    'true'      => 'Give true information',
    'booking'   => 'Booking and cancelling',
    'noshow'    => 'Missed appointments',
    'emergency' => 'Not for emergencies',
    'suspend'   => 'Suspended accounts',
    'changes'   => 'Changes to these terms',
    'contact'   => 'Contact us',
];

legal_page_start('Terms of Use', 'terms.php');
?>
  <main class="lg-main">
    <div class="wrap lg-wrap">
      <p class="lg-eyebrow">GabayMed patient portal</p>
      <h1 class="lg-title">Terms of Use</h1>
      <p class="lg-updated">Last updated: <?= legal_h(legal_last_updated()) ?></p>
      <p class="lg-lead">These are the rules for using GabayMed, the patient portal of Oriental Mindoro Central District Hospital (OMCDH). By creating an account, you agree to them.</p>

      <div class="lg-emergency" role="note">
        <b>In an emergency, do not use this portal.</b> Go to the nearest Emergency Room or call <a href="tel:911">911</a>.
      </div>

      <nav class="lg-toc" aria-label="On this page">
        <?php foreach ($sections as $id => $label): ?>
          <a href="#<?= $id ?>"><?= legal_h($label) ?></a>
        <?php endforeach; ?>
      </nav>

      <section class="lg-section" id="using">
        <h2>Using the portal</h2>
        <p>GabayMed lets you book appointments at OMCDH, see your lab results and prescriptions, follow a hospital stay, and manage your children's visits.</p>
        <p>Use it only for your own care and your family's. Do not try to see other people's records or break the system.</p>
      </section>

      <section class="lg-section" id="account">
        <h2>One account per person</h2>
        <ul>
          <li>You may have <b>only one account</b>. Each mobile number, email and username can belong to one account only.</li>
          <li>You must be <b>18 or older</b>. Add your children under 18 in <b>My Family</b> instead of making accounts for them.</li>
          <li>If you were treated at OMCDH before, your account is linked to your existing hospital record.</li>
        </ul>
      </section>

      <section class="lg-section" id="password">
        <h2>Keep your password private</h2>
        <ul>
          <li>Do not share your password or sign-in codes with anyone. Hospital staff will never ask for them.</li>
          <li>You are responsible for what is done in your account.</li>
          <li>If you think someone knows your password, change it right away, or use &ldquo;Forgot password&rdquo;.</li>
        </ul>
      </section>

      <section class="lg-section" id="true">
        <h2>Give true information</h2>
        <ul>
          <li>Use your real name, birthdate and sex, exactly as on your valid ID.</li>
          <li>Upload only your own, real ID.</li>
          <li>Describe your symptoms honestly, so you are sent to the right doctor.</li>
          <li>Keep your mobile number, email and address up to date in My Profile.</li>
        </ul>
      </section>

      <section class="lg-section" id="booking">
        <h2>Booking and cancelling</h2>
        <ul>
          <li>You can book up to <b><?= (int) $rules['days'] ?> days</b> ahead, in the open time slots of a doctor's schedule.</li>
          <li>Bring your reference number or QR code to the front desk on the day.</li>
          <li>You can cancel online before your visit. You will be asked why.</li>
          <li>Cancelling <b>within <?= legal_h(terms_minutes($rules['late'])) ?></b> of your time slot is recorded as a late cancellation. It does not block your account.</li>
          <li>The hospital may move your appointment if your doctor's schedule changes. We will tell you if it does.</li>
        </ul>
      </section>

      <section class="lg-section" id="noshow">
        <h2>Missed appointments (no-shows)</h2>
        <ul>
          <li>If you have not checked in at the front desk <b><?= legal_h(terms_minutes($rules['grace'])) ?></b> after your time slot starts, the appointment is marked a <b>no-show</b>.</li>
          <li>After <b><?= (int) $rules['strikes'] ?> no-shows</b>, your account is <b>blocked</b> and you can no longer book online.</li>
          <li>To reactivate it, visit the front desk or call the hospital.</li>
          <li>Your dashboard shows how many no-shows you have. If you can't come, cancel instead &mdash; a cancellation is never counted as a no-show.</li>
        </ul>
      </section>

      <section class="lg-section" id="emergency">
        <h2>Not for emergencies</h2>
        <p>GabayMed is for <b>planned visits only</b>. Bookings, messages and results are not watched every minute.</p>
        <p>If you have chest pain, trouble breathing, heavy bleeding, a serious injury, or any other emergency, <b>go to the nearest Emergency Room or call <a href="tel:911">911</a></b>.</p>
        <p>The symptom guide only suggests a department. It is not a diagnosis.</p>
      </section>

      <section class="lg-section" id="suspend">
        <h2>Suspended accounts</h2>
        <p>Hospital staff may suspend or close an account that breaks these rules &mdash; for example a fake identity, someone else's ID, a second account, misuse of the system, or abuse of staff.</p>
        <p>Your medical records are kept even if your account is suspended or closed, as explained in our <a href="privacy.php#keep">Privacy Notice</a>.</p>
      </section>

      <section class="lg-section" id="changes">
        <h2>Changes to these terms</h2>
        <p>We may update these terms. The &ldquo;Last updated&rdquo; date at the top will change. If you keep using GabayMed after a change, you accept the new terms.</p>
      </section>

      <section class="lg-section" id="contact">
        <h2>Contact us</h2>
        <p>For questions about these terms, contact the hospital:</p>
        <ul class="lg-facts">
          <li><span>Address</span><?= legal_fact('address') ?></li>
          <li><span>Phone</span><?= legal_fact('phone') ?></li>
          <li><span>Data Protection Officer</span><?= legal_fact('dpo_name') ?></li>
          <li><span>DPO email</span><?= legal_fact('dpo_email') ?></li>
        </ul>
        <p class="lg-see">See also our <a href="privacy.php">Privacy Notice</a>.</p>
      </section>
    </div>
  </main>
<?php legal_page_end(); ?>

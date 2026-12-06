<?php
// privacy.php - Privacy Notice (public, no login), 2026-12-06.
// Law: Data Privacy Act of 2012 (RA 10173). Health data is "sensitive
// personal information".
//
// Hospital facts still to be confirmed (DPO name and email, address, phone,
// how many years records are kept) are in ONE array at the top of
// includes/hospital_info.php (hospital_info()), shared with terms.php.
//
// Everything listed under "What we collect" and "Outside services" was
// checked against the code and database on 2026-12-06:
//   users, patient_profiles, patient_medical_history, registration_requests,
//   appointments, consultations, consultation_diagnoses, lab_orders,
//   lab_results, prescriptions, confinements (+ notes, orders, discharge
//   medicines), follow_ups, notifications, audit_log, login_device_attempts,
//   password_resets, sms_log; includes/mailer.php (Gmail SMTP),
//   includes/sms.php (iProg SMS), index.php (Google Fonts),
//   assets/js/address-picker.js (PSGC API), assets/js/location-finder.js
//   (OpenStreetMap + cdnjs). If any of these change, update this page.

require_once __DIR__ . '/includes/legal_info.php';

$sections = [
    'who'       => 'Who we are',
    'collect'   => 'What we collect',
    'why'       => 'Why we use it',
    'see'       => 'Who can see it',
    'outside'   => 'Outside services',
    'cookies'   => 'Cookies',
    'children'  => 'Children',
    'keep'      => 'How long we keep it',
    'rights'    => 'Your rights',
    'security'  => 'How we protect it',
    'contact'   => 'Contact us',
];

legal_page_start('Privacy Notice', 'privacy.php');
?>
  <main class="lg-main">
    <div class="wrap lg-wrap">
      <p class="lg-eyebrow">GabayMed patient portal</p>
      <h1 class="lg-title">Privacy Notice</h1>
      <p class="lg-updated">Last updated: <?= legal_h(legal_last_updated()) ?></p>
      <p class="lg-lead">This notice explains what information GabayMed keeps about you, why, and who can see it. Your health information is <b>sensitive personal information</b> under the Data Privacy Act of 2012 (Republic Act No. 10173). We treat it that way.</p>

      <nav class="lg-toc" aria-label="On this page">
        <?php foreach ($sections as $id => $label): ?>
          <a href="#<?= $id ?>"><?= legal_h($label) ?></a>
        <?php endforeach; ?>
      </nav>

      <section class="lg-section" id="who">
        <h2>Who we are</h2>
        <p>GabayMed is the online patient portal of <b>Oriental Mindoro Central District Hospital (OMCDH)</b>. OMCDH decides how your information is used and is responsible for it.</p>
        <ul class="lg-facts">
          <li><span>Address</span><?= legal_fact('address') ?></li>
          <li><span>Phone</span><?= legal_fact('phone') ?></li>
        </ul>
      </section>

      <section class="lg-section" id="collect">
        <h2>What we collect</h2>
        <p>We keep only what the hospital needs to care for you.</p>
        <h3>About you</h3>
        <ul>
          <li>Your name, date of birth and sex.</li>
          <li>Your mobile number and email address.</li>
          <li>Your home address (house and street, barangay, city or municipality, province, postal code).</li>
          <li>Your PhilHealth number.</li>
          <li>Your username. Your password is stored only in scrambled (hashed) form &mdash; no one can read it, not even staff.</li>
          <li>If you add them in My Profile: blood type, civil status, and an emergency contact (name and mobile number).</li>
          <li>Your past illnesses and allergies, if you fill them in.</li>
          <li>Your profile photo, so doctors and staff can recognise you.</li>
          <li>The valid ID you upload at sign-up (type, number, and photos of the front and back).</li>
          <li>Your senior citizen or PWD ID number, if the front desk records your priority lane.</li>
          <li>Your children under 18, if you add them in My Family.</li>
        </ul>
        <h3>About your care</h3>
        <ul>
          <li>Appointments: date, doctor, department, the symptoms you tick or describe, your notes, and cancellations.</li>
          <li>Consultations: the doctor's findings, notes and diagnoses.</li>
          <li>Laboratory requests and results, including attached result files.</li>
          <li>Prescriptions and the medicines given to you.</li>
          <li>Confinement records: room, progress notes, doctor's orders, discharge details and take-home medicines.</li>
          <li>Follow-up visits your doctor sets.</li>
        </ul>
        <h3>About your use of the portal</h3>
        <ul>
          <li>When you sign in, and actions in your records (who did what, and when).</li>
          <li>The internet (IP) address used to sign up, to ask for a password reset, and for failed sign-in attempts.</li>
          <li>The messages the portal sends you. For text messages we keep only the last 4 digits of the number.</li>
        </ul>
      </section>

      <section class="lg-section" id="why">
        <h2>Why we use it</h2>
        <ul>
          <li><b>Booking</b> &mdash; to set your appointment with the right doctor.</li>
          <li><b>Consultation</b> &mdash; so your doctor knows your history and can treat you.</li>
          <li><b>Laboratory</b> &mdash; to run your tests and release your results.</li>
          <li><b>Pharmacy</b> &mdash; to prepare and give out your medicines.</li>
          <li><b>Identity check</b> &mdash; to make sure each account belongs to a real person, and to the right patient record.</li>
          <li><b>Reminders and notices</b> &mdash; to send you codes, appointment reminders and changes.</li>
          <li><b>Hospital reports</b> &mdash; for reports the hospital must send to the Department of Health (DOH).</li>
        </ul>
        <p>We use your information only for these reasons.</p>
      </section>

      <section class="lg-section" id="see">
        <h2>Who can see it</h2>
        <p>Only hospital staff, and each one sees only what their job needs:</p>
        <ul>
          <li><b>Your doctor</b> &mdash; your medical records, to treat you.</li>
          <li><b>Front desk</b> &mdash; your details, valid ID and appointments, to check you in and verify your account.</li>
          <li><b>Laboratory</b> &mdash; the tests requested for you, to run them and record results.</li>
          <li><b>Pharmacy</b> &mdash; your prescriptions, to give out your medicines.</li>
          <li><b>Administrators</b> &mdash; to manage accounts and prepare hospital reports.</li>
        </ul>
        <p class="lg-callout">We <b>never sell</b> your information. We <b>never share</b> it for advertising or marketing.</p>
      </section>

      <section class="lg-section" id="outside">
        <h2>Outside services</h2>
        <p>The portal uses a few outside services. Each one receives only what it needs:</p>
        <div class="lg-table-wrap">
          <table class="lg-table">
            <thead>
              <tr>
                <th>Service</th>
                <th>What it is for</th>
                <th>What it receives</th>
              </tr>
            </thead>
            <tbody>
              <tr>
                <td data-label="Service"><b>Gmail</b> (Google)</td>
                <td data-label="For">Sending emails</td>
                <td data-label="Receives">Your email address, your first name, and the message (for example a sign-up code, an appointment reminder or a cancellation notice).</td>
              </tr>
              <tr>
                <td data-label="Service"><b>iProg SMS</b></td>
                <td data-label="For">Text messages, only when the hospital turns them on</td>
                <td data-label="Receives">Your mobile number and the message (a sign-up or password reset code).</td>
              </tr>
              <tr>
                <td data-label="Service"><b>Google Fonts</b></td>
                <td data-label="For">The lettering on the home page and on this page</td>
                <td data-label="Receives">Your device's internet address, as with any website. No personal details.</td>
              </tr>
              <tr>
                <td data-label="Service"><b>PSGC address lists</b> (psgc.gitlab.io)</td>
                <td data-label="For">The region, province, city and barangay choices in address forms</td>
                <td data-label="Receives">Which region, province or city you pick, to load the next list. Not your name or street.</td>
              </tr>
              <tr>
                <td data-label="Service"><b>OpenStreetMap</b> and <b>cdnjs</b> (Cloudflare)</td>
                <td data-label="For">The map in &ldquo;Find my address&rdquo;, only if you use it</td>
                <td data-label="Receives">The place you search for, or your location if you allow it, to find the address. GabayMed does not save your location.</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <section class="lg-section" id="cookies">
        <h2>Cookies</h2>
        <p>We use <b>one cookie</b>: a session cookie that keeps you signed in and protects our forms. It is needed for the portal to work. It stops working when you sign out, and is removed when you close your browser.</p>
        <p>We use <b>no tracking and no advertising cookies</b>.</p>
        <p>Your browser also keeps two small notes that are not cookies and hold nothing about you: a copy of the public address lists while the address form is open, so they load faster, and whether you folded the side menu inside the portal.</p>
      </section>

      <section class="lg-section" id="children">
        <h2>Children</h2>
        <p>You must be <b>18 or older</b> to make an account.</p>
        <p>A parent or guardian adds a child under 18 in <b>My Family</b>. The parent or guardian books the child's visits and manages the child's records from their own account.</p>
      </section>

      <section class="lg-section" id="keep">
        <h2>How long we keep it</h2>
        <ul>
          <li><b>Medical records</b> are kept for <?= legal_fact('retention_years') ?> years, as Department of Health rules require. They are kept <b>even if your account is closed</b>.</li>
          <li>A sign-up whose email was never verified is deleted after <b>24 hours</b>.</li>
          <li>Photos of your valid ID are deleted <b>30 days</b> after the front desk approves or rejects your sign-up.</li>
          <li>If your sign-up is rejected, the photo of your face is deleted with your ID photos.</li>
        </ul>
      </section>

      <section class="lg-section" id="rights">
        <h2>Your rights under RA 10173</h2>
        <ul>
          <li><b>To be informed</b> &mdash; to know how your information is used. This notice does that.</li>
          <li><b>To access</b> &mdash; to see your records. Most are in your account; ask us for the rest.</li>
          <li><b>To correct</b> &mdash; to fix wrong information. Edit it in My Profile, or ask us.</li>
          <li><b>To object</b> &mdash; to say no to a use of your information that the law does not require.</li>
          <li><b>To have your account closed</b> &mdash; ask us. Your medical records are still kept, as explained above.</li>
          <li><b>To file a complaint</b> with the <b>National Privacy Commission</b> at <a href="https://privacy.gov.ph" target="_blank" rel="noopener">privacy.gov.ph</a>.</li>
        </ul>
        <p>To use any of these rights, contact our Data Protection Officer below.</p>
      </section>

      <section class="lg-section" id="security">
        <h2>How we protect it</h2>
        <ul>
          <li>Passwords are hashed, so they cannot be read.</li>
          <li>Each staff member sees only what their role allows.</li>
          <li>New accounts are checked: you verify your email, and the front desk checks your valid ID.</li>
          <li>Too many wrong passwords lock sign-in for a while.</li>
          <li>Actions in patient records are logged.</li>
        </ul>
      </section>

      <section class="lg-section" id="contact">
        <h2>Contact us</h2>
        <p>For questions about your information, or to use your rights, contact our <b>Data Protection Officer</b>:</p>
        <ul class="lg-facts">
          <li><span>Name</span><?= legal_fact('dpo_name') ?></li>
          <li><span>Email</span><?= legal_fact('dpo_email') ?></li>
          <li><span>Address</span><?= legal_fact('address') ?></li>
          <li><span>Phone</span><?= legal_fact('phone') ?></li>
        </ul>
        <p class="lg-see">See also our <a href="terms.php">Terms of Use</a>.</p>
      </section>
    </div>
  </main>
<?php legal_page_end(); ?>

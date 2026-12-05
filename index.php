<?php
// index.php - public landing page.
//
// 2026-10-17 (panel revision: "all the features and offers of the system
// should be seen on the landing page"): the page now shows everything the
// system really offers -
//   * the departments that can be booked, read live from `departments`
//     (only active ones, with how many doctors each has), so the page can
//     never advertise a department the system doesn't have (the old static
//     list showed Dental, Radiology and Emergency, which aren't bookable);
//   * the laboratory sections and their tests, read live from lab_sections
//     / lab_tests;
//   * every patient feature (booking, QR check-in, family, prescriptions,
//     lab results, confinement, visit lookup ...);
//   * what each staff portal does behind the scenes (front desk, doctors,
//     laboratory, pharmacy, procurement & inspection, administration).
// If a query fails the sections fall back to a short static list, so the
// page still renders.

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/system_settings.php';

$departments = [];
$labSections = [];
$labTestCount = 0;
$bookingDays = 15;

// The hospital's contact details (2026-10-17: the old "(043) 284-1234" and
// "hello@omcdh.gov.ph" were made up). They now come from ONE place,
// includes/hospital_info.php, shared with the patient portal - edit them
// there.
require_once __DIR__ . '/includes/hospital_info.php';
$hospital = hospital_info();
try {
  $res = $conn->query(
    "SELECT d.department_name AS name, d.description,
                (SELECT COUNT(*) FROM users u
                  WHERE u.department_id = d.department_id AND u.role = 'doctor' AND u.is_active = 1) AS doctors
           FROM departments d
          WHERE d.is_active = 1
          ORDER BY d.department_name"
  );
  $departments = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];

  $res = $conn->query(
    "SELECT s.name, t.test_name
           FROM lab_sections s
           JOIN lab_tests t ON t.section_id = s.section_id AND t.is_active = 1
          WHERE s.is_active = 1
          ORDER BY s.sort_order, s.name, t.test_name"
  );
  foreach ($res ? $res->fetch_all(MYSQLI_ASSOC) : [] as $row) {
    $labSections[$row['name']][] = $row['test_name'];
    $labTestCount++;
  }
  $bookingDays = get_setting_int($conn, 'booking_window_days', 15);
} catch (Throwable $e) {
  // fall back to the static lists below
}
if (!$departments) {
  $departments = [
    ['name' => 'Internal Medicine', 'description' => 'Adult general medicine, chronic and acute conditions', 'doctors' => 0],
    ['name' => 'OB-GYN', 'description' => "Obstetrics and gynecology - pregnancy, women's health", 'doctors' => 0],
    ['name' => 'Pediatrics', 'description' => 'Medical care for infants, children, and adolescents', 'doctors' => 0],
    ['name' => 'Pulmonology', 'description' => 'Lung and respiratory conditions', 'doctors' => 0],
  ];
}

function h($v): string
{
  return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

/** Stroke icons (same style as the rest of the page). */
function icon(string $name): string
{
  $p = [
    'heart'    => '<path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.29 1.5 4.04 3 5.5l7 7Z"/>',
    'child'    => '<circle cx="12" cy="8" r="4"/><path d="M4 21v-1a8 8 0 0 1 16 0v1"/>',
    'women'    => '<circle cx="12" cy="9" r="5"/><path d="M12 14v8M9 19h6"/>',
    'lungs'    => '<path d="M12 4v8"/><path d="M12 12c-1.5 0-2.5-1-3.5-2.5C7 7 4 7 3.5 11c-.5 4 0 8 3 8 2.5 0 5.5-2 5.5-7Z"/><path d="M12 12c1.5 0 2.5-1 3.5-2.5C17 7 20 7 20.5 11c.5 4 0 8-3 8-2.5 0-5.5-2-5.5-7Z"/>',
    'steth'    => '<path d="M6 3v6a6 6 0 0 0 12 0V3"/><path d="M12 15v2a4 4 0 0 0 8 0v-2"/><circle cx="20" cy="13" r="2"/>',
    'flask'    => '<path d="M9 3h6"/><path d="M10 3v6L4.5 19a1.5 1.5 0 0 0 1.3 2.2h12.4a1.5 1.5 0 0 0 1.3-2.2L14 9V3"/><path d="M7.5 14h9"/>',
    'scan'     => '<path d="M3 7V5a2 2 0 0 1 2-2h2M17 3h2a2 2 0 0 1 2 2v2M21 17v2a2 2 0 0 1-2 2h-2M7 21H5a2 2 0 0 1-2-2v-2"/><path d="M7 12h10"/>',
    'pill'     => '<path d="M10.5 20.5 20.5 10.5a4.95 4.95 0 0 0-7-7l-10 10a4.95 4.95 0 0 0 7 7Z"/><path d="m8.5 8.5 7 7"/>',
    'bed'      => '<path d="M3 20v-8a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v8"/><path d="M3 16h18"/><path d="M6 10V7a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v3"/>',
    'calendar' => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M3 9h18M8 2v4M16 2v4"/>',
    'search'   => '<circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/>',
    'qr'       => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3h-3zM20 14v.01M14 20h.01M17 20h4v-3"/>',
    'x'        => '<circle cx="12" cy="12" r="9"/><path d="m9 9 6 6M15 9l-6 6"/>',
    'users'    => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
    'rx'       => '<path d="M14 3H6v18h12V7Z"/><path d="M14 3v4h4M9 12h6M9 16h4"/>',
    'history'  => '<path d="M3 12a9 9 0 1 0 3-6.7"/><path d="M3 3v6h6"/><path d="M12 7v5l3 2"/>',
    'bell'     => '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>',
    'shield'   => '<path d="M12 2 4 5v6c0 5 3.4 8.7 8 11 4.6-2.3 8-6 8-11V5l-8-3Z"/><path d="M9 12l2 2 4-4"/>',
    'desk'     => '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/>',
    'box'      => '<path d="M21 8 12 3 3 8v8l9 5 9-5Z"/><path d="M3 8l9 5 9-5M12 13v8"/>',
    'admin'    => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-2.82 1.17V21a2 2 0 1 1-4 0v-.09a1.65 1.65 0 0 0-2.82-1.17l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 3 15.4H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.26 8.6l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9.6 4.6V4a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 2.82 1.17l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 20.6 9.6H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1Z"/>',
    'pulse'    => '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>',
    'lock'     => '<rect x="3" y="11" width="18" height="10" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
    'check'    => '<path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>',
    'walk'     => '<circle cx="13" cy="4" r="2"/><path d="m9 20 3-6 3 3v4M7 11l3-3 4 1 3 3"/>',
    'clock'    => '<circle cx="12" cy="12" r="10"/><path d="M12 7v5l3 3"/>',
  ];
  return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($p[$name] ?? $p['heart']) . '</svg>';
}

$deptIcons = ['internal medicine' => 'steth', 'pediatrics' => 'child', 'ob-gyn' => 'women', 'pulmonology' => 'lungs'];

// Patient features - what someone with an account can do.
$patientFeatures = [
  ['search',   'Symptom-guided booking', 'Tick your symptoms and GabayMed suggests the right department, so you never have to guess where to go.'],
  ['calendar', 'Live doctor schedules', 'See each doctor\'s open time slots up to ' . (int) $bookingDays . ' days ahead and book the one that fits you.'],
  ['qr',       'Reference number & QR', 'Every booking gets a reference number and QR code. Show it at the front desk to be admitted quickly.'],
  ['x',        'Clear cancellation rules', 'Cancel online any time. The late-cancellation window is shown before you book, so there are no surprises.'],
  ['users',    'Book for your children', 'Add your children under 18 in My Family and book their visits from your own account.'],
  ['rx',       'E-prescriptions', 'Your doctor\'s prescription goes straight to the hospital pharmacy, with a pharmacy QR slip to claim your medicines.'],
  ['flask',    'Lab results online', 'See your laboratory requests and released results, and print them, once a pathologist has verified them.'],
  ['bed',      'Confinement tracker', 'While confined, follow your stay: attending doctor, room, progress notes and take-home medicines.'],
  ['history',  'History & follow-ups', 'Every past visit, diagnosis and follow-up appointment your doctor sets, kept in one place.'],
  ['bell',     'Notifications', 'Get notified in your account when a booking is confirmed or changed, a lab result is ready, or a follow-up is set.'],
];

// What the staff portals do behind each visit.
$staffPortals = [
  ['desk',  'Front desk', ['Admit patients by reference number or QR', 'Book walk-in patients', 'Verify new patients\' IDs', 'Rebook patients when a doctor\'s schedule changes']],
  ['steth', 'Doctors', ['Today\'s patients queue', 'Consultation with diagnosis & medicine suggestions', 'Recommended dosing and printable reseta', 'Lab requests, follow-ups, confinement and discharge']],
  ['flask', 'Laboratory', ['Requests sorted into lab section queues', 'Medical technologists enter results', 'Pathologist verifies before release', 'Normal ranges and printable result forms']],
  ['pill',  'Pharmacy', ['Prescription queue and dispensing', 'First-to-expire stock goes out first', 'Stock batches, stocktake and expiry tracking', 'Reorder insights and consumption reports']],
  ['box',   'Procurement & inspection', ['Purchase requests and purchase orders', 'Delivery inspection with box scanning for lot & expiry', 'Donated medicines checked before use', 'Inspection & acceptance reports (IAR)']],
  ['admin', 'Administration', ['User accounts for every role', 'Doctor schedules and booking rules', 'Hospital census, inventory and lab reports', 'Audit trail and system settings']],
];
?>
<!doctype html>
<html lang="en">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Oriental Mindoro Central District Hospital — Patient Portal</title>
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link
    href="https://fonts.googleapis.com/css2?family=Fraunces:ital,opsz,wght@0,9..144,400;0,9..144,500;0,9..144,600;1,9..144,500;1,9..144,600&family=Inter:wght@400;500;600;700;800&display=swap"
    rel="stylesheet" />
  <link rel="stylesheet" href="assets/css/style.css" />
  <link rel="stylesheet" href="assets/css/landing-features.css?v=<?= @filemtime(__DIR__ . '/assets/css/landing-features.css') ?>" />
  <noscript>
    <style>
      body {
        opacity: 1 !important;
      }
    </style>
  </noscript>
</head>

<body>
  <header>
    <nav class="nav wrap" style="padding-left: 0; padding-right: 0">
      <a href="#" class="logo-slot" aria-label="Oriental Mindoro Central District Hospital home">
        <img src="logo-icon.png" alt="" style="height: 36px; width: 36px" />
        <span class="logo-text">GabayMed</span>
      </a>

      <div class="nav-links">
        <a href="#services">Departments</a>
        <a href="#laboratory">Laboratory</a>
        <a href="#features">For patients</a>
        <a href="#system">Hospital system</a>
        <a href="#how-it-works">How it works</a>
      </div>

      <div class="nav-actions">
        <a href="login.php" class="btn btn-ghost">Log in</a>
        <a href="register.php" class="btn btn-primary">Get started</a>
      </div>

      <button class="mobile-toggle" type="button" aria-label="Open menu" aria-expanded="false" aria-controls="mobile-menu">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
          <line x1="3" y1="6" x2="21" y2="6" />
          <line x1="3" y1="12" x2="21" y2="12" />
          <line x1="3" y1="18" x2="21" y2="18" />
        </svg>
      </button>
    </nav>

    <div class="mobile-menu" id="mobile-menu">
      <a href="#services">Departments</a>
      <a href="#laboratory">Laboratory</a>
      <a href="#features">For patients</a>
      <a href="#system">Hospital system</a>
      <a href="#how-it-works">How it works</a>
      <a href="patient/lookup-visit.php">Look up a visit</a>
      <div class="mobile-menu-actions">
        <a href="login.php" class="btn btn-ghost">Log in</a>
        <a href="register.php" class="btn btn-primary">Get started</a>
      </div>
    </div>
  </header>

  <main>
    <!-- ============ HERO ============ -->
    <section class="hero">
      <div class="wrap hero-grid">
        <div>
          <span class="eyebrow">Oriental Mindoro Central District Hospital</span>
          <h1>Your healthcare,<br /><em>made simple.</em></h1>
          <p class="hero-sub">
            Register once, get matched to the right department, and book a
            doctor in minutes. Your prescription, lab results and hospital stay
            follow you in one account — right here in Papandayan, Pinamalayan.
          </p>

          <div class="hero-actions">
            <a href="register.php" class="btn btn-primary btn-large">Create your account</a>
            <a href="login.php" class="btn btn-ghost btn-large">I already have one</a>
          </div>

          <div class="trust-row">
            <div class="trust-item">
              <span class="trust-icon"><?= icon('heart') ?></span>
              <div>
                <span class="trust-num"><?= count($departments) ?></span><span class="trust-label">Departments</span>
              </div>
            </div>
            <div class="trust-item">
              <span class="trust-icon"><?= icon('flask') ?></span>
              <div>
                <span class="trust-num"><?= $labTestCount ?: '40' ?></span><span class="trust-label">Lab tests</span>
              </div>
            </div>
            <div class="trust-item">
              <span class="trust-icon"><?= icon('clock') ?></span>
              <div>
                <span class="trust-num">24/7</span><span class="trust-label">Account access</span>
              </div>
            </div>
          </div>
        </div>

        <div class="hero-visual">
          <div class="ticket-stack">
            <div class="ticket-behind"></div>
            <div class="ticket">
              <div class="ticket-top">
                <div>
                  <div class="ticket-label">Sample booking</div>
                  <div class="ticket-dept">Internal Medicine</div>
                </div>
                <div class="ticket-num ticket-qr"><?= icon('qr') ?></div>
              </div>
              <div class="ticket-divider"></div>
              <div class="ticket-rows">
                <div class="ticket-row"><span>Reference</span><span>GM-2026-000047-A3F9</span></div>
                <div class="ticket-row"><span>Doctor</span><span>Dr. Juan Dela Cruz</span></div>
                <div class="ticket-row"><span>Slot</span><span>2:00 – 2:30 PM</span></div>
                <div class="ticket-row"><span>Status</span><span class="status-chip">Confirmed</span></div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </section>

    <!-- ============ TRUST STRIP ============ -->
    <section class="wrap">
      <div class="trust-strip">
        <div class="trust-strip-item"><span class="trust-strip-icon"><?= icon('shield') ?></span><span>Licensed doctors</span></div>
        <div class="trust-strip-item"><span class="trust-strip-icon"><?= icon('lock') ?></span><span>Secure medical records</span></div>
        <div class="trust-strip-item"><span class="trust-strip-icon"><?= icon('check') ?></span><span>Privacy protected</span></div>
        <div class="trust-strip-item"><span class="trust-strip-icon"><?= icon('flask') ?></span><span>Pathologist-verified results</span></div>
        <div class="trust-strip-item"><span class="trust-strip-icon"><?= icon('walk') ?></span><span>Walk-ins welcome</span></div>
      </div>
    </section>

    <!-- ============ HOW IT WORKS ============ -->
    <section class="section wrap" id="how-it-works">
      <div class="section-head">
        <div class="section-eyebrow">The patient journey</div>
        <h2>Four steps, start to finish.</h2>
        <p class="section-sub">
          No paper forms, no guessing which department you need — the system
          walks you through each one.
        </p>
      </div>

      <div class="steps steps-4">
        <div class="step">
          <div class="step-tag">01</div>
          <h3>Create your account</h3>
          <p>Sign up, confirm your email with a 6-digit code, and upload a valid ID. The front desk checks it once and you're ready to book.</p>
        </div>
        <div class="step">
          <div class="step-tag">02</div>
          <h3>Describe &amp; book a slot</h3>
          <p>Tick your symptoms, get a department suggestion, then pick a doctor and an open time slot. You get a reference number and QR code.</p>
        </div>
        <div class="step">
          <div class="step-tag">03</div>
          <h3>Get admitted &amp; treated</h3>
          <p>Show your QR or reference number at the front desk to be admitted, then see your doctor.</p>
        </div>
        <div class="step">
          <div class="step-tag">04</div>
          <h3>Medicines &amp; results</h3>
          <p>Your prescription goes straight to the pharmacy, and your lab results appear in your account once they're released.</p>
        </div>
      </div>
    </section>

    <!-- ============ DEPARTMENTS & SERVICES ============ -->
    <section class="section wrap" id="services">
      <div class="section-head">
        <div class="section-eyebrow">Departments</div>
        <h2>Book a doctor in these departments.</h2>
        <p class="section-sub">
          Every department runs on the same booking system, so switching
          between them never means starting over.
        </p>
      </div>

      <div class="services-grid">
        <?php foreach ($departments as $d):
          $key = strtolower(trim($d['name'])); ?>
          <div class="service-card">
            <div class="service-icon"><?= icon($deptIcons[$key] ?? 'steth') ?></div>
            <h4><?= h($d['name']) ?></h4>
            <p><?= h($d['description'] ?: 'Consultations with our doctors.') ?></p>
            <?php if ((int) $d['doctors'] > 0): ?>
              <span class="lf-chip"><?= (int) $d['doctors'] ?> doctor<?= (int) $d['doctors'] === 1 ? '' : 's' ?></span>
            <?php endif; ?>
            <a href="patient/book-appointment.php" class="service-link">Book a visit →</a>
          </div>
        <?php endforeach; ?>
      </div>

      <h3 class="lf-subhead">Hospital services</h3>
      <div class="services-grid">
        <div class="service-card">
          <div class="service-icon"><?= icon('flask') ?></div>
          <h4>Laboratory</h4>
          <p><?= count($labSections) ?: 7 ?> lab sections, from blood work to cultures. Requested by your doctor.</p>
          <a href="#laboratory" class="service-link">See the tests →</a>
        </div>
        <div class="service-card">
          <div class="service-icon"><?= icon('scan') ?></div>
          <h4>Imaging &amp; ECG</h4>
          <p>X-ray, ultrasound, CT scan and ECG, with results kept in your account.</p>
          <a href="#laboratory" class="service-link">See the tests →</a>
        </div>
        <div class="service-card">
          <div class="service-icon"><?= icon('pill') ?></div>
          <h4>Pharmacy</h4>
          <p>Prescriptions sent digitally to the hospital pharmacy, ready for you to claim.</p>
          <a href="#features" class="service-link">How it works →</a>
        </div>
        <div class="service-card">
          <div class="service-icon"><?= icon('bed') ?></div>
          <h4>Confinement</h4>
          <p>In-patient care when you need to stay, with progress notes and take-home medicines.</p>
          <a href="#features" class="service-link">How it works →</a>
        </div>
      </div>
    </section>

    <!-- ============ LABORATORY ============ -->
    <section class="section wrap" id="laboratory">
      <div class="section-head">
        <div class="section-eyebrow">Laboratory &amp; imaging</div>
        <h2><?= $labTestCount ?: 40 ?> tests across <?= count($labSections) ?: 7 ?> sections.</h2>
        <p class="section-sub">
          Your doctor requests the tests you need. A medical technologist runs
          them, a pathologist verifies the result, and then it's released to
          your account to view or print.
        </p>
      </div>

      <div class="lf-lab-grid">
        <?php foreach ($labSections as $section => $tests): ?>
          <div class="lf-lab-card">
            <div class="lf-lab-top">
              <h4><?= h($section) ?></h4>
              <span class="lf-count"><?= count($tests) ?> test<?= count($tests) === 1 ? '' : 's' ?></span>
            </div>
            <ul class="lf-tests">
              <?php foreach ($tests as $t): ?>
                <li><?= h($t) ?></li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endforeach; ?>
      </div>
    </section>

    <!-- ============ FOR PATIENTS ============ -->
    <section class="section wrap" id="features">
      <div class="features-band lf-band">
        <div>
          <div class="section-eyebrow" style="color: var(--sage)">For patients</div>
          <h2>One account.<br />Every part of your care.</h2>
          <p class="section-sub">
            From the moment you register to the moment you pick up your
            medicine, everything stays connected to your file.
          </p>
          <div class="lf-lookup">
            <strong>Have a reference number but no account?</strong>
            <span>You can still see your visit's findings and prescription.</span>
            <a href="patient/lookup-visit.php" class="btn btn-ghost">Look up a visit</a>
          </div>
        </div>

        <div class="feature-list">
          <?php foreach ($patientFeatures as [$ic, $title, $text]): ?>
            <div class="feature-item">
              <div class="feature-icon"><?= icon($ic) ?></div>
              <div>
                <h4><?= h($title) ?></h4>
                <p><?= h($text) ?></p>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </section>

    <!-- ============ HOSPITAL SYSTEM ============ -->
    <section class="section wrap" id="system">
      <div class="section-head">
        <div class="section-eyebrow">Behind every visit</div>
        <h2>One system for the whole hospital.</h2>
        <p class="section-sub">
          The same records your account shows are what the hospital team works
          from, so nothing has to be written twice.
        </p>
      </div>

      <div class="lf-staff-grid">
        <?php foreach ($staffPortals as [$ic, $title, $items]): ?>
          <div class="lf-staff-card">
            <div class="service-icon"><?= icon($ic) ?></div>
            <h4><?= h($title) ?></h4>
            <ul>
              <?php foreach ($items as $it): ?>
                <li><?= h($it) ?></li>
              <?php endforeach; ?>
            </ul>
          </div>
        <?php endforeach; ?>
      </div>
    </section>

    <!-- ============ FINAL CTA ============ -->
    <section class="cta-section wrap">
      <div class="cta-card">
        <div class="section-eyebrow" style="justify-content: center; display: flex; background: rgba(255, 255, 255, 0.16); color: #fff;">
          Ready when you are
        </div>
        <h2>Your next visit starts with one account.</h2>
        <p class="section-sub">Sign up online in a few minutes. The front desk checks your ID, usually within one working day.</p>
        <div class="cta-actions">
          <a href="register.php" class="btn btn-primary btn-large">Create your account</a>
          <a href="login.php" class="btn btn-ghost btn-large">Log in</a>
        </div>
      </div>
    </section>
  </main>

  <footer>
    <div class="wrap">
      <div class="footer-grid">
        <div class="footer-brand">
          <span style="display: flex; align-items: center; gap: 10px">
            <img src="logo-icon.png" alt="" style="height: 28px; width: 28px" />
            <span class="logo-text">OMCDH</span>
          </span>
          <p>
            Oriental Mindoro Central District Hospital's patient system,
            connecting booking, laboratory, pharmacy and hospital stays in one
            secure account.
          </p>
          <a class="emergency-pill" style="margin-top: 16px" href="tel:<?= h(hospital_tel($hospital['phone'])) ?>">
            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
              <path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1.9.4 1.8.7 2.7a2 2 0 0 1-.5 2.1L8 9.8a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.5c.9.3 1.8.6 2.7.7a2 2 0 0 1 1.7 2Z" />
            </svg>
            Hospital: <?= h($hospital['phone']) ?>
          </a>
        </div>

        <div class="footer-col">
          <h5>Quick links</h5>
          <a href="#how-it-works">How it works</a>
          <a href="#laboratory">Laboratory tests</a>
          <a href="#features">For patients</a>
          <a href="patient/lookup-visit.php">Look up a visit</a>
          <a href="register.php">Create account</a>
        </div>

        <div class="footer-col">
          <h5>Departments</h5>
          <?php foreach ($departments as $d): ?>
            <a href="#services"><?= h($d['name']) ?></a>
          <?php endforeach; ?>
        </div>

        <div class="footer-col" id="contact">
          <h5>Contact</h5>
          <p><?= h($hospital['address']) ?></p>
          <p>Clinic hours: <?= h($hospital['hours']) ?></p>
          <a href="tel:<?= h(hospital_tel($hospital['phone'])) ?>"><?= h($hospital['phone']) ?></a>
          <a href="tel:<?= h(hospital_tel($hospital['mobile'])) ?>"><?= h($hospital['mobile']) ?></a>
          <a href="mailto:<?= h($hospital['email']) ?>"><?= h($hospital['email']) ?></a>
        </div>
      </div>

      <div class="footer-row">
        <span>&copy; <?= date('Y') ?> Oriental Mindoro Central District Hospital. Built for better patient care.</span>
        <div class="footer-links">
          <a href="#contact">Contact</a>
        </div>
      </div>
    </div>
  </footer>

  <script src="assets/js/page-transitions.js"></script>
  <script src="assets/js/script.js?v=<?= @filemtime(__DIR__ . '/assets/js/script.js') ?>" defer></script>
</body>

</html>
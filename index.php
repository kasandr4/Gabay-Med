<?php
// index.php - public landing page.
//
// 2026-10-17 (panel revision: "all the features and offers of the system
// should be seen on the landing page"): the page shows everything the system
// really offers -
//   * the departments that can be booked, read live from `departments`
//     (only active ones, with how many doctors each has);
//   * the laboratory sections and their tests, read live from lab_sections
//     / lab_tests;
//   * every patient feature, and what each staff portal does.
// If a query fails the sections fall back to a short static list, so the
// page still renders.
//
// 2026-12-14: new look, from the approved design (docs/landing-draft):
//   styles  assets/css/landing.css, assets/css/public-footer.css
//   motion  assets/js/landing.js (header pill, curves, reveals, counters,
//           reveal footer, contact form)
// The sample booking cards in the hero are NOT patient data: only the
// department names come from the database, and every card says "Sample
// booking". The contact form posts to contact-message.php.

require_once __DIR__ . '/includes/error_handler.php'; // crash page + error reference (2026-12-17)
require_once __DIR__ . '/includes/session.php'; // HttpOnly + SameSite cookie (2026-12-15)
gm_session_start();

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/system_settings.php';
require_once __DIR__ . '/includes/hospital_info.php';
require_once __DIR__ . '/includes/site_url.php';
require_once __DIR__ . '/includes/csrf.php';
require_once __DIR__ . '/includes/sms.php';
require_once __DIR__ . '/includes/contact_messages.php'; // the contact form's topics (CM_TOPICS)

$departments = [];
$labSections = [];
$labTestCount = 0;
$bookingDays = 15;
$codeChannel = 'sms';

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
  $codeChannel = otp_channel($conn);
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
$deptCount = count($departments);
$labSectionCount = count($labSections);

function h($v): string
{
  return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

/** Stroke icons (one style across the page). */
function icon(string $name, int $size = 20): string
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
    'admin'    => '<circle cx="12" cy="12" r="3"/><path d="M12 2v3M12 19v3M4.2 4.2l2.1 2.1M17.7 17.7l2.1 2.1M2 12h3M19 12h3M4.2 19.8l2.1-2.1M17.7 6.3l2.1-2.1"/>',
    'lock'     => '<rect x="3" y="11" width="18" height="10" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
    'check'    => '<path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>',
    'walk'     => '<circle cx="13" cy="4" r="2"/><path d="m9 20 3-6 3 3v4M7 11l3-3 4 1 3 3"/>',
    'clock'    => '<circle cx="12" cy="12" r="10"/><path d="M12 7v5l3 3"/>',
  ];
  return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . ($p[$name] ?? $p['heart']) . '</svg>';
}

/** Small icons of the contact list (stroke 2, as in the design). */
function ct_icon(string $name): string
{
  $p = [
    'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    'lock'  => '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
    'phone' => '<path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/>',
    'mail'  => '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 6-10 7L2 6"/>',
  ];
  return '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $p[$name] . '</svg>';
}

$deptIcons = ['internal medicine' => 'steth', 'pediatrics' => 'child', 'ob-gyn' => 'women', 'pulmonology' => 'lungs'];

// How it works, step 1: the sign-up code goes by SMS when SMS is on, by
// email when it's off (includes/sms.php otp_channel()).
$step1 = $codeChannel === 'sms'
  ? 'Sign up, confirm your mobile number with a 6-digit code, and upload a valid ID and your PhilHealth. The front desk checks it once and you\'re ready to book.'
  : 'Sign up, confirm your email with a 6-digit code, and upload a valid ID and your PhilHealth. The front desk checks it once and you\'re ready to book.';
$steps = [
  ['Create your account', $step1],
  ['Describe & book a slot', 'Tick your symptoms, get a department suggestion, then pick a doctor and an open time slot. You get a reference number and QR code.'],
  ['Get admitted & treated', 'Show your QR or reference number at the front desk to be admitted, then see your doctor.'],
  ['Medicines & results', 'Your prescription goes straight to the pharmacy, and your lab results appear in your account once they\'re released.'],
];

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
  ['bell',     'Notifications', 'Get notified when a booking is confirmed or changed, a lab result is ready, or a follow-up is set.'],
];

// What the staff portals do behind each visit.
$staffPortals = [
  ['desk',  'Front desk', ['Admit patients by reference number or QR', 'Book walk-in patients', 'Verify new patients\' IDs and PhilHealth', 'Rebook patients when a doctor\'s schedule changes']],
  ['steth', 'Doctors', ['Today\'s patients queue', 'Consultation with diagnosis & medicine suggestions', 'Printable reseta (prescription)', 'Lab requests, follow-ups, confinement and discharge']],
  ['flask', 'Laboratory', ['Requests sorted into lab section queues', 'Medical technologists enter results', 'Pathologist verifies before release', 'Normal ranges and printable result forms']],
  ['pill',  'Pharmacy', ['Prescription queue and dispensing', 'First-to-expire stock goes out first', 'Stock batches, stocktake and expiry tracking', 'Reorder insights and consumption reports']],
  ['box',   'Procurement & inspection', ['Purchase requests and approvals', 'Delivery inspection with box scanning for lot & expiry', 'Donated medicines checked before use', 'Inspection & acceptance reports (IAR)']],
  ['admin', 'Administration', ['User accounts for every role', 'Doctor schedules and booking rules', 'Hospital census, inventory and lab reports', 'Audit trail and system settings']],
];

// Hero sample cards: made-up bookings, labelled as samples. Only the
// department names are real (the first three bookable departments).
$sampleDepts = array_column(array_slice($departments, 0, 3), 'name');
while (count($sampleDepts) < 3) {
  $sampleDepts[] = $sampleDepts[0] ?? 'Internal Medicine';
}
$yr = date('Y');
$samples = [
  // [css class, department, reference, doctor, slot, status, chip class]
  ['back b2', $sampleDepts[2], "GM-$yr-000039-C1D4", 'Dr. Maria Santos', '9:00 – 9:30 AM', 'Completed', 'chip done'],
  ['back b1', $sampleDepts[1], "GM-$yr-000052-B7E2", 'Dr. Ana Reyes', '10:30 – 11:00 AM', 'Admitted', 'chip pend'],
  ['front',   $sampleDepts[0], "GM-$yr-000047-A3F9", 'Dr. Juan Dela Cruz', '2:00 – 2:30 PM', 'Confirmed', 'chip'],
];

$navLinks = [
  ['top', 'Home'], ['how', 'How it works'], ['depts', 'Departments'], ['laboratory', 'Laboratory'],
  ['features', 'For patients'], ['system', 'Hospital system'], ['contact', 'Contact'],
];

// The same list contact-message.php accepts (includes/contact_messages.php).
$contactTopics = CM_TOPICS;

$phone = hospital_detail('phone');
$email = hospital_detail('email');
$phoneOk = $phone !== HOSPITAL_TBC;
$emailOk = $email !== HOSPITAL_TBC;

$desc = 'Book a doctor at OMCDH in minutes. Register once, get matched to the right department, and see your prescriptions and lab results in one account.';
$ogDesc = 'Book a doctor at Oriental Mindoro Central District Hospital, Pinamalayan. Prescriptions and lab results in one account.';
$v = fn(string $rel) => @filemtime(__DIR__ . '/' . $rel);
?>
<!doctype html>
<html lang="en">

<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title>GabayMed · Oriental Mindoro Central District Hospital</title>
  <meta name="description" content="<?= h($desc) ?>">
  <meta name="theme-color" content="#0B8FAC">
  <link rel="icon" type="image/png" href="logo-icon.png">
  <link rel="canonical" href="<?= h(site_url('')) ?>">
  <meta property="og:type" content="website">
  <meta property="og:site_name" content="GabayMed">
  <meta property="og:title" content="GabayMed · Your healthcare, made simple">
  <meta property="og:description" content="<?= h($ogDesc) ?>">
  <meta property="og:url" content="<?= h(site_url('')) ?>">
  <meta property="og:image" content="<?= h(site_url('assets/img/og-image.jpg')) ?>">
  <meta property="og:image:width" content="1200">
  <meta property="og:image:height" content="630">
  <meta property="og:image:alt" content="GabayMed: Your healthcare, made simple. Oriental Mindoro Central District Hospital">
  <meta name="twitter:card" content="summary_large_image">
  <meta name="twitter:title" content="GabayMed · Your healthcare, made simple">
  <meta name="twitter:description" content="<?= h($ogDesc) ?>">
  <meta name="twitter:image" content="<?= h(site_url('assets/img/og-image.jpg')) ?>">
  <!-- Reveal animations only hide things when JavaScript runs. -->
  <script>document.documentElement.classList.add('js');</script>
  <!-- Fonts are self-hosted (assets/css/fonts.css) - no request to Google. -->
  <link rel="stylesheet" href="assets/css/fonts.css?v=<?= $v('assets/css/fonts.css') ?>">
  <link rel="stylesheet" href="assets/css/landing.css?v=<?= $v('assets/css/landing.css') ?>">
  <!-- The curved side wipe on Log in / Get started (and Back to home lands here covered). -->
  <script src="assets/js/page-transitions.js?v=<?= $v('assets/js/page-transitions.js') ?>"></script>
</head>

<body>
  <a class="skip-link" href="#main">Skip to content</a>

  <div id="page">
    <header class="site-header" id="hdr">
      <nav class="nav" aria-label="Main">
        <a class="logo" href="#top" aria-label="GabayMed home"><img src="logo-icon.png" alt="" width="36" height="36">GabayMed</a>
        <div class="nav-links" id="links"><span class="pill" id="pill" aria-hidden="true"></span><?php foreach ($navLinks as [$id, $label]): ?><a href="#<?= $id ?>" data-sec="<?= $id ?>"><?= h($label) ?></a><?php endforeach; ?></div>
        <div class="nav-actions">
          <a href="login.php" class="btn btn-ghost" data-wipe="Log in">Log in</a>
          <a href="register.php" class="btn btn-primary" data-wipe="Create account">Get started</a>
        </div>
        <button class="nav-toggle" id="navToggle" type="button" aria-label="Open menu" aria-expanded="false" aria-controls="mnav">
          <svg class="ic-open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16" /></svg>
          <svg class="ic-close" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" /></svg>
        </button>
      </nav>
      <div class="mnav" id="mnav">
        <?php foreach ($navLinks as [$id, $label]): ?>
          <a class="mlink" href="#<?= $id ?>" data-sec="<?= $id ?>"><?= h($label) ?></a>
        <?php endforeach; ?>
        <a class="mlink" href="patient/lookup-visit.php">Look up a visit</a>
        <div class="mnav-actions">
          <a href="login.php" class="btn btn-ghost" data-wipe="Log in">Log in</a>
          <a href="register.php" class="btn btn-primary" data-wipe="Create account">Get started</a>
        </div>
      </div>
    </header>

    <main id="main">
      <section class="hero" id="top">
        <div class="wrap hero-grid">
          <div>
            <span class="eyebrow"><?= h($hospital['name']) ?></span>
            <h1>Your healthcare,<br><em>made simple.</em></h1>
            <p class="hero-sub">Register once, get matched to the right department, and book a doctor in minutes. Your prescription, lab results and hospital stay follow you in one account, right here in Papandayan, Pinamalayan.</p>
            <div class="hero-actions">
              <a href="register.php" class="btn btn-primary btn-large" data-wipe="Create account">Create your account</a>
              <a href="login.php" class="btn btn-ghost btn-large" data-wipe="Log in">I already have one</a>
            </div>
            <div class="trust-row">
              <div class="ti"><span class="tic"><?= icon('heart') ?></span>
                <div><b data-count="<?= $deptCount ?>"><?= $deptCount ?></b><small><?= $deptCount === 1 ? 'Department' : 'Departments' ?></small></div>
              </div>
              <?php if ($labTestCount > 0): ?>
                <div class="ti"><span class="tic"><?= icon('flask') ?></span>
                  <div><b data-count="<?= $labTestCount ?>"><?= $labTestCount ?></b><small>Lab tests</small></div>
                </div>
              <?php endif; ?>
              <div class="ti"><span class="tic"><?= icon('clock') ?></span>
                <div><b>24/7</b><small>Account access</small></div>
              </div>
            </div>
          </div>
          <div>
            <div class="stack" tabindex="0" role="img" aria-label="Three sample bookings. These are examples, not real patients.">
              <?php foreach ($samples as [$cls, $dept, $ref, $doc, $slot, $status, $chip]): ?>
                <div class="ticket <?= $cls ?>" aria-hidden="true"><small>Sample booking</small>
                  <h4><?= h($dept) ?></h4>
                  <div class="trow"><span>Reference</span><span><?= h($ref) ?></span></div>
                  <div class="trow"><span>Doctor</span><span><?= h($doc) ?></span></div>
                  <div class="trow"><span>Slot</span><span><?= h($slot) ?></span></div>
                  <div class="trow"><span>Status</span><span class="<?= $chip ?>"><?= h($status) ?></span></div>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
        <svg class="herocurve" viewBox="0 0 100 10" preserveAspectRatio="none" aria-hidden="true">
          <path d="M0 10 L0 6 Q50 -4 100 6 L100 10Z" />
        </svg>
      </section>

      <div class="wrap">
        <ul class="trust-strip" aria-label="Why patients trust GabayMed">
          <li class="tsi rv"><span><?= icon('shield', 18) ?></span>Licensed doctors</li>
          <li class="tsi rv"><span><?= icon('lock', 18) ?></span>Secure medical records</li>
          <li class="tsi rv"><span><?= icon('check', 18) ?></span>Privacy protected</li>
          <li class="tsi rv"><span><?= icon('flask', 18) ?></span>Pathologist-verified results</li>
          <li class="tsi rv"><span><?= icon('walk', 18) ?></span>Walk-ins welcome</li>
        </ul>
      </div>

      <section class="section wrap" id="how" aria-labelledby="howTitle">
        <div class="s-eyebrow rv">The patient journey</div>
        <h2 class="rv" id="howTitle">Four steps, start to finish.</h2>
        <p class="lead rv">No paper forms, no guessing which department you need. The system walks you through each one.</p>
        <ol class="steps">
          <?php foreach ($steps as $i => [$title, $text]): ?>
            <li class="step"><b aria-hidden="true"><?= sprintf('%02d', $i + 1) ?></b>
              <h3><?= h($title) ?></h3>
              <p><?= h($text) ?></p>
            </li>
          <?php endforeach; ?>
        </ol>
      </section>

      <section class="curved" id="depts" aria-labelledby="deptsTitle">
        <svg class="curve" viewBox="0 0 100 10" preserveAspectRatio="none" aria-hidden="true"><path d="M0 10 Q50 0 100 10Z" /></svg>
        <div class="section after-curve wrap">
          <div class="s-eyebrow rv">Departments</div>
          <h2 class="rv" id="deptsTitle">Book a doctor in these departments.</h2>
          <p class="lead rv">Every department runs on the same booking system, so switching between them never means starting over.</p>
          <div class="depts">
            <?php foreach ($departments as $d):
              $key = strtolower(trim($d['name']));
              $n = (int) $d['doctors']; ?>
              <div class="dept">
                <div class="ic"><?= icon($deptIcons[$key] ?? 'steth', 22) ?></div>
                <h3><?= h($d['name']) ?></h3>
                <p><?= h($d['description'] ?: 'Consultations with our doctors.') ?></p>
                <?php if ($n > 0): ?><span class="dchip"><?= $n ?> doctor<?= $n === 1 ? '' : 's' ?></span><?php endif; ?>
                <a href="patient/book-appointment.php">Book a visit →</a>
              </div>
            <?php endforeach; ?>
          </div>

          <h3 class="subhead rv">Hospital services</h3>
          <div class="depts">
            <div class="dept">
              <div class="ic"><?= icon('flask', 22) ?></div>
              <h3>Laboratory</h3>
              <p><?= $labSectionCount ?: 'Several' ?> lab sections, from blood work to cultures. Requested by your doctor.</p>
              <a href="#laboratory">See the tests →</a>
            </div>
            <div class="dept">
              <div class="ic"><?= icon('scan', 22) ?></div>
              <h3>Imaging &amp; ECG</h3>
              <p>X-ray, ultrasound, CT scan and ECG, with results kept in your account.</p>
              <a href="#laboratory">See the tests →</a>
            </div>
            <div class="dept">
              <div class="ic"><?= icon('pill', 22) ?></div>
              <h3>Pharmacy</h3>
              <p>Prescriptions sent digitally to the hospital pharmacy, ready for you to claim.</p>
              <a href="#features">How it works →</a>
            </div>
            <div class="dept">
              <div class="ic"><?= icon('bed', 22) ?></div>
              <h3>Confinement</h3>
              <p>In-patient care when you need to stay, with progress notes and take-home medicines.</p>
              <a href="#features">How it works →</a>
            </div>
          </div>
        </div>
      </section>

      <section class="curved plain" id="laboratory" aria-labelledby="labTitle">
        <svg class="curve" viewBox="0 0 100 10" preserveAspectRatio="none" aria-hidden="true"><path d="M0 10 Q50 0 100 10Z" /></svg>
        <div class="section after-curve wrap">
          <div class="s-eyebrow rv">Laboratory &amp; imaging</div>
          <?php if ($labTestCount > 0): ?>
            <h2 class="rv" id="labTitle"><span data-count="<?= $labTestCount ?>"><?= $labTestCount ?></span> tests across <?= $labSectionCount ?> section<?= $labSectionCount === 1 ? '' : 's' ?>.</h2>
          <?php else: ?>
            <h2 class="rv" id="labTitle">Tests your doctor can request.</h2>
          <?php endif; ?>
          <p class="lead rv">Your doctor requests the tests you need. A medical technologist runs them, a pathologist verifies the result, and then it's released to your account to view or print.</p>
          <?php if ($labSections): ?>
            <div class="labs">
              <?php foreach ($labSections as $section => $tests):
                $nt = count($tests);
                $listId = 'lab' . substr(md5($section), 0, 8); ?>
                <div class="lab rv">
                  <div class="lt">
                    <h3><?= h($section) ?></h3><span><?= $nt ?> test<?= $nt === 1 ? '' : 's' ?></span>
                  </div>
                  <ul id="<?= $listId ?>">
                    <?php foreach ($tests as $i => $t): ?>
                      <li<?= $i >= 6 ? ' hidden' : '' ?>><?= h($t) ?></li>
                    <?php endforeach; ?>
                  </ul>
                  <?php if ($nt > 6): ?>
                    <button type="button" class="more" aria-controls="<?= $listId ?>" aria-expanded="false">Show all <?= $nt ?> ↓</button>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>
            </div>
          <?php else: ?>
            <p class="lead">The test list can't be shown right now. Ask the front desk or your doctor which tests are available.</p>
          <?php endif; ?>
        </div>
      </section>

      <section class="section wrap" id="features" aria-labelledby="featTitle">
        <div class="band rv">
          <div class="band-l">
            <div class="s-eyebrow">For patients</div>
            <h2 id="featTitle">One account.<br>Every part of your care.</h2>
            <p class="lead">From the moment you register to the moment you pick up your medicine, everything stays connected to your file.</p>
            <div class="lookup"><b>Have a reference number but no account?</b><span>You can still see your visit's findings and prescription.</span><a href="patient/lookup-visit.php" class="btn btn-ghost">Look up a visit</a></div>
          </div>
          <ul class="feats">
            <?php foreach ($patientFeatures as [$ic, $title, $text]): ?>
              <li class="feat rv"><span class="fi"><?= icon($ic) ?></span>
                <div>
                  <h3><?= h($title) ?></h3>
                  <p><?= h($text) ?></p>
                </div>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      </section>

      <section class="curved dark" id="system" aria-labelledby="sysTitle">
        <svg class="curve" viewBox="0 0 100 10" preserveAspectRatio="none" aria-hidden="true"><path d="M0 10 Q50 0 100 10Z" /></svg>
        <div class="section after-curve wrap">
          <div class="s-eyebrow rv">Behind every visit</div>
          <h2 class="rv" id="sysTitle">One system for the whole hospital.</h2>
          <p class="lead rv">The same records your account shows are what the hospital team works from, so nothing has to be written twice.</p>
          <div class="portals">
            <?php foreach ($staffPortals as [$ic, $title, $items]): ?>
              <div class="portal rv"><span class="pi"><?= icon($ic) ?></span>
                <h3><?= h($title) ?></h3>
                <ul>
                  <?php foreach ($items as $it): ?>
                    <li><?= h($it) ?></li>
                  <?php endforeach; ?>
                </ul>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </section>

      <section class="curved" id="contact" aria-labelledby="ctTitle">
        <svg class="curve" viewBox="0 0 100 10" preserveAspectRatio="none" aria-hidden="true"><path d="M0 10 Q50 0 100 10Z" /></svg>
        <div class="section after-curve wrap ct-grid">
          <div class="ct-left">
            <span class="ct-badge rv">No account needed</span>
            <h2 class="ct-h rv" id="ctTitle">Have a question?<br><em>Just send us a message.</em></h2>
            <p class="lead rv">Not ready to sign up yet? No problem. Ask about schedules, lab tests, medicines or PhilHealth, and the hospital staff will reply to you.</p>
            <ul class="ct-list">
              <li class="rv"><span class="ct-ic"><?= ct_icon('clock') ?></span>We usually reply within 1 working day</li>
              <li class="rv"><span class="ct-ic"><?= ct_icon('lock') ?></span>Your information is kept private (Data Privacy Act)</li>
              <?php if ($phoneOk): ?>
                <li class="rv"><span class="ct-ic"><?= ct_icon('phone') ?></span><a href="tel:<?= h(hospital_tel($phone)) ?>"><?= h($phone) ?></a></li>
              <?php endif; ?>
              <?php if ($emailOk): ?>
                <li class="rv"><span class="ct-ic"><?= ct_icon('mail') ?></span><a href="mailto:<?= h($email) ?>"><?= h($email) ?></a></li>
              <?php endif; ?>
            </ul>
            <p class="ct-note rv">For emergencies, go straight to the hospital<?= $phoneOk ? ' or call the number above' : '' ?>. Messages are not monitored 24/7.</p>
          </div>

          <div class="ct-card rv" id="ctCard">
            <form id="ctForm" action="contact-message.php" method="post" novalidate
              <?php if ($phoneOk): ?>data-phone="<?= h($phone) ?>" data-tel="<?= h(hospital_tel($phone)) ?>"<?php endif; ?>>
              <?= csrf_field() ?>
              <h3>Send a message</h3>
              <p class="ct-sub">Fill in the form below. No account required.</p>
              <p class="ct-fail" id="ctFail" role="alert" hidden></p>
              <div class="ct-g2">
                <div class="cf"><input id="cfFirst" name="first_name" placeholder=" " autocomplete="given-name" maxlength="60" data-r="req"><label for="cfFirst">First name</label></div>
                <div class="cf"><input id="cfLast" name="last_name" placeholder=" " autocomplete="family-name" maxlength="60" data-r="req"><label for="cfLast">Last name</label></div>
              </div>
              <div class="cf"><input id="cfEmail" name="email" type="email" placeholder=" " autocomplete="email" maxlength="120" data-r="email"><label for="cfEmail">Email address</label></div>
              <div class="cf"><input id="cfPhone" name="phone" inputmode="numeric" placeholder=" " autocomplete="tel" data-r="phone"><label for="cfPhone">Mobile number (optional)</label></div>
              <div class="cf sel"><select id="cfAbout" name="topic" data-r="req">
                  <option value=""></option>
                  <?php foreach ($contactTopics as $t): ?>
                    <option value="<?= h($t) ?>"><?= h($t) ?></option>
                  <?php endforeach; ?>
                </select><label for="cfAbout">I'm asking about…</label></div>
              <div class="cf"><textarea id="cfMsg" name="message" placeholder=" " rows="4" maxlength="1000" data-r="msg"></textarea><label for="cfMsg">Write your message here…</label><span class="cnt" id="cfCnt" aria-hidden="true">0 / 1000</span></div>
              <!-- Left empty by people; filled in by spam robots. -->
              <div class="ct-hp" aria-hidden="true"><label for="cfWebsite">Website</label><input id="cfWebsite" name="website" tabindex="-1" autocomplete="off"></div>
              <label class="ct-agree"><input type="checkbox" id="cfAgree" name="consent" value="1"> I agree that OMCDH may use these details only to reply to me.</label>
              <button class="ct-send" id="cfSend" type="submit"><span class="t">Send message</span><span class="dots" aria-hidden="true"><i></i><i></i><i></i></span></button>
            </form>
            <div class="ct-done" id="ctDone" hidden aria-live="polite" tabindex="-1">
              <svg class="ck" viewBox="0 0 52 52" aria-hidden="true">
                <circle cx="26" cy="26" r="24" />
                <path d="M15 27l7 7 15-16" />
              </svg>
              <h3>Message sent!</h3>
              <p>The hospital admin got your message and will reply to <b id="ctTo">your email</b> within 1 working day.</p>
              <div class="ct-ref">Reference no. <b id="ctRef"></b></div>
              <button type="button" class="btn btn-ghost" id="ctAgain">Send another message</button>
            </div>
            <div class="ct-wipe" id="ctWipe" aria-hidden="true"><div class="ct-wp-panel"><svg class="ct-wp-bulge" viewBox="0 0 100 11.25" preserveAspectRatio="none"><path d="" /></svg></div></div>
          </div>
        </div>
      </section>

      <section class="curved plain" aria-labelledby="ctaTitle">
        <svg class="curve" viewBox="0 0 100 10" preserveAspectRatio="none" aria-hidden="true"><path d="M0 10 Q50 0 100 10Z" /></svg>
        <div class="cta wrap">
          <div class="s-eyebrow">Ready when you are</div>
          <h2 id="ctaTitle">Your next visit starts with one account.</h2>
          <p class="lead">Sign up online in a few minutes. The front desk checks your ID, usually within one working day.</p>
          <div class="hero-actions">
            <a href="register.php" class="btn btn-primary btn-large" data-wipe="Create account">Create your account</a>
            <a href="login.php" class="btn btn-ghost btn-large" data-wipe="Log in">Log in</a>
          </div>
        </div>
      </section>
    </main>
    <svg class="pagecurve" viewBox="0 0 100 10" preserveAspectRatio="none" aria-hidden="true"><path id="pc" d="M0 0 L100 0 Q50 10 0 0Z" /></svg>
  </div>

  <?php
  // The shared public footer (includes/public_footer.php), revealed under
  // the page. The landing page adds its own two columns.
  ob_start();
  ?>
  <div class="pf-col">
    <h2 class="pf-h">Quick links</h2>
    <a href="#how">How it works</a>
    <a href="#laboratory">Laboratory tests</a>
    <a href="patient/lookup-visit.php">Look up a visit</a>
    <a href="#contact">Send a message</a>
    <a href="register.php" data-wipe="Create account">Create account</a>
  </div>
  <div class="pf-col">
    <h2 class="pf-h">Departments</h2>
    <?php foreach ($departments as $d): ?>
      <a href="#depts"><?= h($d['name']) ?></a>
    <?php endforeach; ?>
  </div>
  <?php
  require_once __DIR__ . '/includes/public_footer.php';
  render_public_footer(ob_get_clean(), ['reveal' => true]);
  ?>

  <script src="assets/js/landing.js?v=<?= $v('assets/js/landing.js') ?>" defer></script>
</body>

</html>

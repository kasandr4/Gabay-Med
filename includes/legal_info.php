<?php
// includes/legal_info.php
//
// Privacy Notice (privacy.php) and Terms of Use (terms.php), 2026-12-06.
// Law: Philippine Data Privacy Act of 2012 (RA 10173) - health data is
// "sensitive personal information".
//
// Hospital facts (address, phone, DPO, how long records are kept) come from
// the ONE array in includes/hospital_info.php (2026-12-06: moved there from
// here, so the footer, these pages and the rest of the site share one copy).
// Unconfirmed ones are HOSPITAL_TBC and are shown highlighted.
require_once __DIR__ . '/hospital_info.php';
require_once __DIR__ . '/public_footer.php';

// Shown as "Last updated" on both pages. Change it whenever either page changes.
const LEGAL_LAST_UPDATED = '2026-12-06';

function legal_h($v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

/** A hospital detail, escaped; unconfirmed ones are marked so they stand out. */
function legal_fact(string $key): string
{
    $v = hospital_detail($key);
    if ($v === HOSPITAL_TBC) {
        return '<span class="lg-tbc">' . legal_h($v) . '</span>';
    }
    if ($key === 'dpo_email' || $key === 'email') {
        return '<a href="mailto:' . legal_h($v) . '">' . legal_h($v) . '</a>';
    }
    if ($key === 'phone' || $key === 'mobile') {
        return '<a href="tel:' . legal_h(hospital_tel($v)) . '">' . legal_h($v) . '</a>';
    }
    return legal_h($v);
}

function legal_last_updated(): string
{
    return date('F j, Y', strtotime(LEGAL_LAST_UPDATED));
}

/** <head> + top bar, in the landing page's style (assets/css/style.css). */
/**
 * ?embed=1 (2026-12-18): the page is shown inside the sign-up form's
 * "Privacy Notice and Terms of Use" pop-up (register.php) - just the text,
 * no site header, menu or footer.
 */
function legal_embed(): bool
{
    return ($_GET['embed'] ?? '') === '1';
}

function legal_page_start(string $title, string $current): void
{
    $links = ['privacy.php' => 'Privacy Notice', 'terms.php' => 'Terms of Use'];
    if (legal_embed()) {
        ?>
<!doctype html>
<html lang="en">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <title><?= legal_h($title) ?> — GabayMed</title>
  <link rel="stylesheet" href="assets/css/fonts.css" />
  <link rel="stylesheet" href="assets/css/style.css" />
  <link rel="stylesheet" href="assets/css/legal.css?v=<?= @filemtime(__DIR__ . '/../assets/css/legal.css') ?>" />
  <style>
    body { opacity: 1 !important; }
  </style>
</head>

<body class="lg-body lg-embed">
        <?php
        return;
    }
    ?>
<!doctype html>
<html lang="en">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <title><?= legal_h($title) ?> — GabayMed, Oriental Mindoro Central District Hospital</title>
  <link rel="icon" type="image/png" href="logo-icon.png">
  <!-- Self-hosted fonts (assets/css/fonts.css) - no request to Google. -->
  <link rel="stylesheet" href="assets/css/fonts.css" />
  <link rel="stylesheet" href="assets/css/style.css" />
  <link rel="stylesheet" href="assets/css/legal.css?v=<?= @filemtime(__DIR__ . '/../assets/css/legal.css') ?>" />
  <noscript>
    <style>
      body {
        opacity: 1 !important;
      }
    </style>
  </noscript>
</head>

<body class="lg-body">
  <header>
    <nav class="nav wrap" style="padding-left: 0; padding-right: 0">
      <a href="index.php" class="logo-slot" aria-label="GabayMed home">
        <img src="logo-icon.png" alt="" style="height: 36px; width: 36px" />
        <span class="logo-text">GabayMed</span>
      </a>

      <div class="nav-links">
        <a href="index.php">Home</a>
        <?php foreach ($links as $href => $label): ?>
          <a href="<?= $href ?>" <?= $href === $current ? 'aria-current="page"' : '' ?>><?= $label ?></a>
        <?php endforeach; ?>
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
      <a href="index.php">Home</a>
      <?php foreach ($links as $href => $label): ?>
        <a href="<?= $href ?>"><?= $label ?></a>
      <?php endforeach; ?>
      <div class="mobile-menu-actions">
        <a href="login.php" class="btn btn-ghost">Log in</a>
        <a href="register.php" class="btn btn-primary">Get started</a>
      </div>
    </div>
  </header>
    <?php
}

/** The shared public footer (includes/public_footer.php) + scripts. */
function legal_page_end(): void
{
    if (legal_embed()) {
        // Links to other pages open in a new tab (not inside the pop-up);
        // the "On this page" links still scroll the text.
        ?>
  <script>
    document.querySelectorAll('a[href]').forEach(function (a) {
      if (a.getAttribute('href').charAt(0) !== '#') { a.target = '_blank'; a.rel = 'noopener'; }
    });
  </script>
</body>

</html>
        <?php
        return;
    }
    ?>
<?php render_public_footer(); ?>

  <script src="assets/js/page-transitions.js"></script>
  <script src="assets/js/script.js?v=<?= @filemtime(__DIR__ . '/../assets/js/script.js') ?>" defer></script>
</body>

</html>
    <?php
}

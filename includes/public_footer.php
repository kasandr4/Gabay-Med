<?php
// includes/public_footer.php
//
// ONE footer for the public pages (2026-12-06): index.php, login.php,
// register.php, forgot-password.php, privacy.php, terms.php.
// Every hospital detail comes from hospital_info() (includes/hospital_info.php);
// one that isn't set shows "[To be confirmed by OMCDH]".
// Styles: assets/css/public-footer.css (the landing page's colours, written
// out in that file, so it looks the same on pages that don't load style.css).
//
// The pages inside the portals (patient, doctor ...) don't use this - they
// get one small "Privacy Notice · Terms of Use" line (includes/legal_links.php).
//
// Usage: call render_public_footer() just before the page's scripts.
// The landing page passes its own extra columns (quick links, departments)
// as HTML in $extraColumns; they sit between the hospital and the links.

require_once __DIR__ . '/hospital_info.php';

if (!function_exists('render_public_footer')) {
    function render_public_footer(string $extraColumns = ''): void
    {
        $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        // A detail as text; an unconfirmed one is marked.
        $show = function (string $key) use ($e): string {
            $v = hospital_detail($key);
            return $v === HOSPITAL_TBC ? '<span class="pf-tbc">' . $e($v) . '</span>' : $e($v);
        };
        $phone = hospital_detail('phone');
        $mobile = hospital_detail('mobile');
        $email = hospital_detail('email');
        $css = __DIR__ . '/../assets/css/public-footer.css';
        ?>
<link rel="stylesheet" href="assets/css/public-footer.css?v=<?= @filemtime($css) ?>">
<script src="assets/js/a11y-dialogs.js?v=<?= @filemtime(__DIR__ . "/../assets/js/a11y-dialogs.js") ?>" defer></script>
<footer class="pf">
  <div class="pf-wrap">
    <div class="pf-grid">
      <div class="pf-col pf-hospital">
        <a href="index.php" class="pf-brand">
          <img src="logo-icon.png" alt="" width="28" height="28">
          <span>GabayMed</span>
        </a>
        <p class="pf-name"><?= $show('name') ?></p>
        <p class="pf-line"><?= $show('address') ?></p>
      </div>

      <div class="pf-col pf-contact">
        <h2 class="pf-h">Contact</h2>
        <p class="pf-line"><span class="pf-label">Phone</span>
          <?= $phone === HOSPITAL_TBC ? $show('phone') : '<a href="tel:' . $e(hospital_tel($phone)) . '">' . $e($phone) . '</a>' ?></p>
        <?php if ($mobile !== HOSPITAL_TBC): ?>
          <p class="pf-line"><span class="pf-label">Mobile</span><a href="tel:<?= $e(hospital_tel($mobile)) ?>"><?= $e($mobile) ?></a></p>
        <?php endif; ?>
        <p class="pf-line"><span class="pf-label">Email</span>
          <?= $email === HOSPITAL_TBC ? $show('email') : '<a href="mailto:' . $e($email) . '">' . $e($email) . '</a>' ?></p>
        <p class="pf-line"><span class="pf-label">Office hours</span><?= $show('hours') ?></p>
      </div>

      <?= $extraColumns ?>

      <div class="pf-col">
        <h2 class="pf-h">Your privacy</h2>
        <a class="pf-link" href="privacy.php">Privacy Notice</a>
        <a class="pf-link" href="terms.php">Terms of Use</a>
      </div>
    </div>

    <div class="pf-row">
      <span>&copy; <?= date('Y') ?> <?= $e(hospital_detail('short')) ?></span>
      <span class="pf-row-links">
        <a href="privacy.php">Privacy Notice</a>
        <span aria-hidden="true">&middot;</span>
        <a href="terms.php">Terms of Use</a>
      </span>
    </div>
  </div>
</footer>
        <?php
    }
}

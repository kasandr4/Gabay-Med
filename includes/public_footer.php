<?php
// includes/public_footer.php
//
// ONE footer for the public pages: index.php, login.php, register.php,
// forgot-password.php, privacy.php, terms.php.
// Every hospital detail comes from hospital_info() (includes/hospital_info.php);
// one that isn't set shows "[To be confirmed by OMCDH]".
//
// 2026-12-14 (approved design docs/landing-draft): the dark teal footer with
// the "Gabay sa kalusugan." line. Styles: assets/css/public-footer.css.
//   - index.php calls render_public_footer($columns, ['reveal' => true]):
//     the footer sits FIXED under the page and is revealed as the page lifts
//     off it (assets/js/landing.js sizes the spacer and falls back to a normal
//     footer on phones / short screens).
//   - every other page calls render_public_footer(): the same footer as a
//     normal block at the end of the page.
//
// The pages inside the portals (patient, doctor ...) don't use this - they
// get one small "Privacy Notice · Terms of Use" line (includes/legal_links.php).
//
// Usage: call render_public_footer() just before the page's scripts.
// $extraColumns: the landing page's own columns (quick links, departments),
// as HTML; they sit between the hospital and the Account column. Without
// them a "Help" column is shown instead.

require_once __DIR__ . '/hospital_info.php';

if (!function_exists('render_public_footer')) {
    function render_public_footer(string $extraColumns = '', array $opts = []): void
    {
        // PostHog for testing (masked; off unless POSTHOG_KEY is set) - includes/analytics.php
        require_once __DIR__ . '/analytics.php';
        render_analytics('public');

        $e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        // A detail as text; an unconfirmed one is marked.
        $show = function (string $key) use ($e): string {
            $v = hospital_detail($key);
            return $v === HOSPITAL_TBC ? '<span class="pf-tbc">' . $e($v) . '</span>' : $e($v);
        };
        $reveal = !empty($opts['reveal']);
        $phone = hospital_detail('phone');
        $mobile = hospital_detail('mobile');
        $email = hospital_detail('email');
        $root = __DIR__ . '/..';
        ?>
<?php if (!$reveal): ?>
<link rel="stylesheet" href="assets/css/fonts.css?v=<?= @filemtime($root . '/assets/css/fonts.css') ?>">
<?php endif; ?>
<link rel="stylesheet" href="assets/css/public-footer.css?v=<?= @filemtime($root . '/assets/css/public-footer.css') ?>">
<script src="assets/js/a11y-dialogs.js?v=<?= @filemtime($root . '/assets/js/a11y-dialogs.js') ?>" defer></script>
<?php if ($reveal): ?>
<div class="pf-spacer" id="pfSpacer" aria-hidden="true"></div>
<?php endif; ?>
<footer class="pf<?= $reveal ? ' pf-reveal' : '' ?>" id="pfFooter">
  <div class="pf-in" id="pfIn">
    <div class="pf-grid pf-wrap<?= $extraColumns === '' ? ' pf-grid-3' : '' ?>">
      <div class="pf-col pf-hospital">
        <p class="pf-brand">GabayMed</p>
        <p><?= $show('name') ?></p>
        <p><?= $show('address') ?></p>
        <p><?= $phone === HOSPITAL_TBC ? $show('phone') : '<a class="pf-inline" href="tel:' . $e(hospital_tel($phone)) . '">' . $e($phone) . '</a>' ?></p>
        <?php if ($mobile !== HOSPITAL_TBC): ?>
          <p><a class="pf-inline" href="tel:<?= $e(hospital_tel($mobile)) ?>"><?= $e($mobile) ?></a> <span class="pf-muted">(mobile)</span></p>
        <?php endif; ?>
        <p><?= $email === HOSPITAL_TBC ? $show('email') : '<a class="pf-inline" href="mailto:' . $e($email) . '">' . $e($email) . '</a>' ?></p>
        <p class="pf-muted"><?= $show('hours') ?></p>
      </div>

      <?php if ($extraColumns !== ''): ?>
        <?= $extraColumns ?>
      <?php else: ?>
        <div class="pf-col">
          <h2 class="pf-h">Help</h2>
          <a href="patient/lookup-visit.php">Look up a visit</a>
          <a href="index.php#contact">Send a message</a>
          <a href="index.php#how">How it works</a>
        </div>
      <?php endif; ?>

      <div class="pf-col">
        <h2 class="pf-h">Account</h2>
        <a href="login.php" data-wipe="Log in">Log in</a>
        <a href="register.php" data-wipe="Create account">Register</a>
        <a href="forgot-password.php">Forgot password</a>
      </div>
    </div>

    <p class="pf-big pf-wrap" aria-hidden="true">Gabay sa kalusugan.</p>

    <div class="pf-bottom pf-wrap">
      <span>&copy; <?= date('Y') ?> <?= $show('name') ?></span>
      <span class="pf-bottom-links"><a href="privacy.php">Privacy Notice</a><a href="terms.php">Terms of Use</a></span>
    </div>
  </div>
</footer>
        <?php
    }
}

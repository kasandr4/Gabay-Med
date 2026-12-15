<?php
// includes/legal_links.php
//
// The one small "Privacy Notice · Terms of Use" line at the bottom of every
// portal sidebar (patient, doctor, staff, laboratory, pharmacist, admin),
// 2026-12-06. The portals get only this line - the full footer is
// for the public pages (includes/public_footer.php).
// Links open in a new tab so a signed-in person doesn't lose their page.
// Every portal sidebar is dark, so the line is light grey (the sidebars' own
// --sidebar-dark-text). On a light page (patient/blocked.php) pass 'light'.
// It hides when the sidebar is folded to icons (html.sb-collapsed,
// includes/sidebar_collapse.php).

if (!function_exists('render_legal_links')) {
    function render_legal_links(string $base = '../', string $tone = 'dark'): void
    {
        $b = htmlspecialchars($base, ENT_QUOTES, 'UTF-8');
        ?>
<style>
    .sb-legal {
        margin: 12px 0 0;
        padding: 0 4px 2px;
        font-size:12px;
        line-height: 1.4;
        text-align: center;
        color: var(--gm-n-300);
        opacity: .8;
        font-weight: 500;
    }

    .sb-legal.on-light {
        color: var(--gm-n-700);
        opacity: 1;
    }

    .sb-legal a {
        color: inherit;
        text-decoration: none;
    }

    .sb-legal a:hover,
    .sb-legal a:focus-visible {
        text-decoration: underline;
    }

    html.sb-collapsed .sb-legal {
        display: none;
    }

    @media print {
        .sb-legal {
            display: none;
        }
    }
</style>
<p class="sb-legal<?= $tone === 'light' ? ' on-light' : '' ?>">
    <a href="<?= $b ?>privacy.php" target="_blank" rel="noopener">Privacy Notice</a>
    &middot;
    <a href="<?= $b ?>terms.php" target="_blank" rel="noopener">Terms of Use</a>
</p>
<?php // Keyboard support for pop-ups (Escape, focus kept inside, focus returned) - WCAG AA, 2026-12-06 ?>
<script src="<?= $b ?>assets/js/a11y-dialogs.js?v=<?= @filemtime(__DIR__ . "/../assets/js/a11y-dialogs.js") ?>" defer></script>
        <?php
    }
}

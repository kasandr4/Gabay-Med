<?php
require_once __DIR__ . '/favicon.php';
// includes/not_found.php
//
// A friendly "can't open this" page (2026-10-16, panel revisions - cleanup
// #19). Lab result pages, print pages and file links used to answer a bad
// or old link with a bare line of text ("Lab request not found.") on a blank
// white page, with no way back. gm_not_found() shows the same message as a
// proper GabayMed page - title, explanation, buttons back - and keeps the
// HTTP status (404 / 409) so nothing else changes. Pages that call it live
// one folder down (doctor/, patient/, laboratory/), so assets are ../ .

/**
 * @param string $title    Short heading, e.g. "Lab request not found"
 * @param string $message  One or two plain sentences: what happened, what to do
 * @param array  $links    [[label, href, primary?], ...] - first is the main button
 * @param int    $status   HTTP status (404 not found, 409 not ready yet)
 */
function gm_not_found(string $title, string $message, array $links = [], int $status = 404): void
{
    http_response_code($status);
    $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $icon = $status === 409
        ? '<circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline>'
        : '<circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line><line x1="8" y1="11" x2="14" y2="11"></line>';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">' . gm_favicon_tag() . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<title>' . $h($title) . ' - GabayMed</title>'
        . '<link rel="stylesheet" href="../assets/css/tokens.css"><style>'
        . 'body{margin:0;min-height:100vh; min-height:100svh;display:flex;align-items:center;justify-content:center;padding:24px;box-sizing:border-box;background:var(--gm-n-50);font-family:"Segoe UI",system-ui,-apple-system,sans-serif;color:var(--gm-n-900)}'
        . '.nf{background:var(--gm-white);border:1px solid var(--gm-n-200);border-radius:18px;box-shadow:0 12px 34px rgb(var(--gm-deep-rgb) / .08);padding:34px 30px;max-width:460px;width:100%;text-align:center}'
        . '.nf-brand{display:flex;align-items:center;justify-content:center;gap:8px;font-weight:800;color:var(--gm-primary-700);margin-bottom:22px}.nf-brand img{width:28px;height:28px}'
        . '.nf-ic{width:64px;height:64px;border-radius:50%;margin:0 auto 16px;display:flex;align-items:center;justify-content:center;background:' . ($status === 409 ? 'var(--gm-warm-50);color:var(--gm-amber-700)' : 'var(--gm-primary-50);color:var(--gm-primary-700)') . '}'
        . 'h1{font-size:21px;margin:0 0 8px}p{margin:0 0 22px;font-size:14.5px;line-height:1.55;color:var(--gm-n-700)}'
        . '.nf-btns{display:flex;flex-wrap:wrap;gap:10px;justify-content:center}'
        . '.nf-btns a{display:inline-block;padding:11px 18px;border-radius:10px;font-weight:700;font-size:14px;text-decoration:none;border:1px solid var(--gm-n-200);color:var(--gm-n-900);background:var(--gm-white)}'
        . '.nf-btns a.is-primary{background:var(--gm-primary);border-color:var(--gm-primary);color:var(--gm-white)}.nf-btns a:hover{filter:brightness(.97)}'
        . '</style></head><body><main class="nf" role="main">'
        . '<div class="nf-brand"><img src="../logo-icon.png" alt="">GabayMed</div>'
        . '<div class="nf-ic"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . $icon . '</svg></div>'
        . '<h1>' . $h($title) . '</h1><p>' . $h($message) . '</p><div class="nf-btns">';
    foreach ($links as $i => $l) {
        $primary = $l[2] ?? ($i === 0);
        echo '<a href="' . $h($l[1]) . '"' . ($primary ? ' class="is-primary"' : '') . '>' . $h($l[0]) . '</a>';
    }
    echo '</div></main></body></html>';
    exit;
}

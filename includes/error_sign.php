<?php
// includes/error_sign.php
// The hanging wayfinding sign on the error pages (2026-12-17,
// docs/error-pages-draft.html): a dark hospital signboard on two cords, one
// row per direction. gm_error_sign($code) returns the inline SVG for 404,
// 403, 500 or 503 (unknown codes get 404's sign).
//
// Colours and type sizes live in assets/css/error-pages.css (classes es-*),
// so the SVG has no raw hex. The board swings once when the page opens
// (.es-swing); prefers-reduced-motion stops it. On narrow screens the CSS
// hides the small second lines and enlarges the labels, so no text on the
// sign is drawn under 12px when the picture shrinks.

if (!function_exists('gm_error_sign')) {
    /** The sign's rows per code. dir: left | right | stop | tool | clock; tone: '' | muted | warn; hi: highlighted row (-1 = none). */
    function gm_error_sign_rows(int $code): array
    {
        $signs = [
            404 => ['head' => 'You are here: a page that doesn’t exist', 'hi' => 0, 'rows' => [
                ['dir' => 'left', 'text' => 'Home', 'sub' => 'Start again from the main page'],
                ['dir' => 'right', 'text' => 'Log in', 'sub' => 'Your appointments, results and records'],
                ['dir' => 'stop', 'text' => 'Page not found', 'tone' => 'muted'],
            ]],
            403 => ['head' => 'Authorised personnel only', 'hi' => 0, 'rows' => [
                ['dir' => 'left', 'text' => 'Your Home', 'sub' => 'Back to your own portal'],
                ['dir' => 'stop', 'text' => 'Not for this account', 'sub' => 'Another role’s page', 'tone' => 'warn'],
                ['dir' => 'right', 'text' => 'Log in', 'sub' => 'Use a different account'],
            ]],
            500 => ['head' => 'This corridor is closed for repair', 'hi' => 0, 'rows' => [
                ['dir' => 'tool', 'text' => 'Being fixed', 'sub' => 'A problem on our side, not yours', 'tone' => 'warn'],
                ['dir' => 'left', 'text' => 'Try again', 'sub' => 'Reload this page'],
                ['dir' => 'left', 'text' => 'Home', 'sub' => 'Carry on with something else'],
            ]],
            503 => ['head' => 'Back shortly', 'hi' => -1, 'rows' => [
                ['dir' => 'clock', 'text' => 'Please wait a few minutes', 'sub' => 'The system is briefly unavailable', 'tone' => 'warn'],
                ['dir' => 'right', 'text' => 'Front desk', 'sub' => 'Booked visits go ahead as planned'],
                ['dir' => 'right', 'text' => 'Emergency Room', 'sub' => 'For emergencies, go straight there'],
            ]],
        ];
        return $signs[$code] ?? $signs[404];
    }

    /** The arrow / symbol at the start of a row, centred on ($x, $y). */
    function gm_error_sign_icon(string $dir, int $x, int $y): string
    {
        switch ($dir) {
            case 'left':
                return '<path class="es-ic" d="M' . ($x + 22) . ' ' . ($y - 9) . 'l-10 9 10 9M' . ($x + 12) . ' ' . $y . 'h22"/>';
            case 'right':
                return '<path class="es-ic" d="M' . ($x + 12) . ' ' . ($y - 9) . 'l10 9-10 9M' . $x . ' ' . $y . 'h22"/>';
            case 'stop':
                return '<circle class="es-ic" cx="' . ($x + 17) . '" cy="' . $y . '" r="11"/><path class="es-ic" d="M' . ($x + 9) . ' ' . ($y + 8) . 'l16-16"/>';
            case 'tool':
                return '<path class="es-ic es-ic-thin" d="M' . ($x + 26) . ' ' . ($y - 10) . 'a7 7 0 0 0-9 9l-9 9 3 3 9-9a7 7 0 0 0 9-9l-4 4-3-3z"/>';
            case 'clock':
                return '<circle class="es-ic" cx="' . ($x + 17) . '" cy="' . $y . '" r="11"/><path class="es-ic" d="M' . ($x + 17) . ' ' . ($y - 6) . 'v6l4 3"/>';
        }
        return '';
    }

    function gm_error_sign(int $code): string
    {
        $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $sign = gm_error_sign_rows($code);
        $rowH = 58;
        $top = 86;
        $height = $top + count($sign['rows']) * $rowH - 2;

        $rows = '';
        foreach ($sign['rows'] as $i => $r) {
            $y = $top + $i * $rowH;
            $tone = $r['tone'] ?? '';
            $hasSub = ($r['sub'] ?? '') !== '';
            $cls = 'es-row' . ($i === $sign['hi'] ? ' es-hi' : '') . ($tone !== '' ? ' es-' . $tone : '');
            $rows .= '<g class="' . $cls . '">'
                . '<rect class="es-plate" x="40" y="' . $y . '" width="400" height="' . ($rowH - 8) . '" rx="10"/>'
                . gm_error_sign_icon($r['dir'], 58, (int) ($y + ($rowH - 8) / 2))
                . '<text class="es-t' . ($hasSub ? ' es-t2' : '') . '" x="104" y="' . ($y + ($hasSub ? 22 : 31)) . '">' . $h($r['text']) . '</text>'
                . ($hasSub ? '<text class="es-sub" x="104" y="' . ($y + 41) . '">' . $h($r['sub']) . '</text>' : '')
                . '</g>';
        }

        return '<svg class="es" viewBox="0 0 480 ' . ($height + 40) . '" aria-hidden="true" focusable="false">'
            . '<line class="es-cord" x1="150" y1="0" x2="150" y2="44"/>'
            . '<line class="es-cord" x1="330" y1="0" x2="330" y2="44"/>'
            . '<g class="es-swing">'
            . '<rect class="es-board" x="24" y="40" width="432" height="' . ($height - 40 + 14) . '" rx="18"/>'
            . '<text class="es-head" x="48" y="76">' . $h($sign['head']) . '</text>'
            . '<circle class="es-nail" cx="150" cy="50" r="4"/><circle class="es-nail" cx="330" cy="50" r="4"/>'
            . $rows
            . '</g>'
            . '<ellipse class="es-floor" cx="240" cy="' . ($height + 34) . '" rx="170" ry="8"/>'
            . '</svg>';
    }
}

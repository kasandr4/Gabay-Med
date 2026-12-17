<?php
// includes/favicon.php
// The GabayMed favicon (logo-icon.png) for every page's <head> (2026-12-17).
//
//   require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag();
//
// The link is relative to the page the browser asked for (SCRIPT_FILENAME),
// so it works from the root, a portal folder or an include, and doesn't
// depend on the folder the app is installed in.

if (!function_exists('gm_favicon_tag')) {
    function gm_favicon_tag(): string
    {
        $root = str_replace('\\', '/', (string) realpath(dirname(__DIR__)));
        $dir = str_replace('\\', '/', (string) realpath(dirname((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''))));
        $up = '';
        if ($root !== '' && $dir !== '' && stripos($dir, $root) === 0) {
            $rest = trim(substr($dir, strlen($root)), '/');
            $up = $rest === '' ? '' : str_repeat('../', substr_count($rest, '/') + 1);
        }
        return '<link rel="icon" type="image/png" href="' . htmlspecialchars($up . 'logo-icon.png', ENT_QUOTES, 'UTF-8') . '">' . "\n";
    }
}

<?php
// includes/site_url.php
//
// Full links to this site (2026-12-14), for the places that need an absolute
// URL rather than a relative one: Open Graph / Twitter tags (og:url,
// og:image), which Facebook, Messenger and Viber read from outside.
//
// The base comes from APP_URL in .env (e.g. https://gabaymed.example.ph or
// http://localhost/gabaymed-og). When APP_URL is empty it falls back to the
// address the current request came in on (scheme + host + this app's folder),
// which is right on a computer and on a simple single-site server.
//
// Usage: site_url('assets/img/og-image.jpg') -> "https://host/app/assets/img/og-image.jpg"

require_once __DIR__ . '/../config/env.php';

if (!function_exists('site_url')) {
    function site_base_url(): string
    {
        $base = trim((string) getenv('APP_URL'));
        if ($base !== '' && preg_match('#^https?://#i', $base)) {
            return rtrim($base, '/');
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (int) ($_SERVER['SERVER_PORT'] ?? 80) === 443;
        // Only letters, digits, dots, dashes, a colon and a port: a forged
        // Host header can't inject anything into the page.
        $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
        // The app's folder under the web root (e.g. /gabaymed-og), from this file's place.
        $docRoot = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? '')) ?: '';
        $appRoot = realpath(__DIR__ . '/..') ?: '';
        $path = '';
        if ($docRoot !== '' && $appRoot !== '' && stripos($appRoot, $docRoot) === 0) {
            $path = str_replace('\\', '/', substr($appRoot, strlen($docRoot)));
        }
        $path = '/' . trim(implode('/', array_map('rawurlencode', array_filter(explode('/', $path), 'strlen'))), '/');
        return ($https ? 'https' : 'http') . '://' . ($host !== '' ? $host : 'localhost') . rtrim($path, '/');
    }

    function site_url(string $path = ''): string
    {
        return site_base_url() . '/' . ltrim($path, '/');
    }
}

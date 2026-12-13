<?php
// includes/bento_helpers.php
//
// Small helpers for the bento dashboards (2026-12-13): admin/dashboard.php and
// pharmacist/dashboard.php. Look: assets/css/bento-dashboard.css. Charts:
// assets/js/bento-charts.js.

if (!function_exists('bn_try')) {

    /**
     * Run one dashboard query. If it fails (a missing table on an older
     * database, a bad row), log it and return $fallback, so one card shows
     * "—" instead of the whole page breaking.
     */
    function bn_try(callable $fn, $fallback = null)
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            error_log('[dashboard] ' . $e->getMessage());
            return $fallback;
        }
    }

    /** A number for display, or "—" when its query failed. */
    function bn_n($v): string
    {
        return $v === null ? '—' : number_format((int) $v);
    }

    /** data-count attribute (count-up) only when the number is known. */
    function bn_count_attr($v): string
    {
        return $v === null ? '' : ' data-count="' . (int) $v . '"';
    }

    /** JSON for a data- attribute. */
    function bn_json($v): string
    {
        return htmlspecialchars(json_encode($v, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
    }

    /** The last $n dates (Y-m-d), oldest first, ending today. */
    function bn_days(int $n): array
    {
        $out = [];
        for ($i = $n - 1; $i >= 0; $i--) {
            $out[] = date('Y-m-d', strtotime("-$i day"));
        }
        return $out;
    }

    /** Fill a date => value map onto a full list of days (missing days = 0). */
    function bn_series(array $byDate, array $days): array
    {
        return array_map(static fn($d) => (int) ($byDate[$d] ?? 0), $days);
    }

    /** "Dec 13" labels for a list of dates. */
    function bn_day_labels(array $days): array
    {
        return array_map(static fn($d) => date('M j', strtotime($d)), $days);
    }

    /** A mysqli result as date => value. */
    function bn_by_date(mysqli_result $res): array
    {
        $out = [];
        while ($r = $res->fetch_row()) {
            $out[(string) $r[0]] = (int) $r[1];
        }
        return $out;
    }

    /**
     * Change badge: ['text' => '↑ +12.4% vs last month', 'tone' => 'bn-up'].
     * null when there is nothing to compare with.
     */
    function bn_change(?int $now, ?int $before, string $vs): ?array
    {
        if ($now === null || $before === null) {
            return null;
        }
        if ($before === 0) {
            return $now > 0 ? ['text' => '↑ New ' . $vs, 'tone' => 'bn-up'] : null;
        }
        $pct = ($now - $before) / $before * 100;
        if (abs($pct) < 0.05) {
            return ['text' => '0% ' . $vs, 'tone' => 'bn-flat'];
        }
        $txt = (abs($pct) >= 10 ? (string) round($pct) : number_format($pct, 1));
        return $pct > 0
            ? ['text' => '↑ +' . $txt . '% ' . $vs, 'tone' => 'bn-up']
            : ['text' => '↓ ' . $txt . '% ' . $vs, 'tone' => 'bn-down'];
    }

    /** Short label for a long name (bars, avatars): first letters or a cut. */
    function bn_short(string $s, int $max = 10): string
    {
        $s = trim($s);
        return mb_strlen($s) <= $max ? $s : rtrim(mb_substr($s, 0, $max - 1)) . '…';
    }
}

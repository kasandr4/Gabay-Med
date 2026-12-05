<?php
// pharmacist/includes/price_update_helpers.php
//
// Shared schedule/eligibility logic for the Medicine Price Update module.
// Used by BOTH medicine-price-update.php (page, for what to show) and
// medicine-price-update-actions.php (endpoint, for what to allow) so the
// "is an update allowed right now" rule lives in exactly one place and
// can never drift between the page's display and the endpoint's
// enforcement (the endpoint re-checks this independently either way —
// see medicine-price-update-actions.php).
//
// ADMIN-CONFIGURABLE MONTHS (2026-09-24, 039_price_update_months_setting.sql):
// the months used to be hard-wired to June and October, in a strict
// alternation (after June the next update HAD to be October, and missing
// June also locked October until the next June). Now:
//   * the months come from System Settings > Medicine Pricing
//     (system_settings.price_update_months, default June + October), and
//     take effect immediately when the admin saves them;
//   * an update is allowed during ANY ticked month, ONCE per month - the
//     completed-periods check reads medicine_price_update_runs, the
//     permanent record of every update, not a single "last completed"
//     pointer;
//   * months are stored and passed around as numbers 1-12.

require_once __DIR__ . '/../../includes/system_settings.php';

const MPU_DEFAULT_MONTHS = [6, 10];
const MPU_SELLING_MARKUP = 1.30;
const MPU_MONTH_NAMES = [
    1 => 'January',
    2 => 'February',
    3 => 'March',
    4 => 'April',
    5 => 'May',
    6 => 'June',
    7 => 'July',
    8 => 'August',
    9 => 'September',
    10 => 'October',
    11 => 'November',
    12 => 'December'
];

/** The ticked months from System Settings, e.g. [6, 10]. Never empty. */
function mpu_update_months(mysqli $conn): array
{
    return get_setting_months($conn, 'price_update_months', MPU_DEFAULT_MONTHS);
}

/** Reads the singleton schedule row (id = 1), creating it if somehow missing. */
function mpu_get_schedule(mysqli $conn): array
{
    $res = $conn->query('SELECT * FROM medicine_price_update_schedule WHERE id = 1 LIMIT 1');
    $row = $res ? $res->fetch_assoc() : null;
    if (!$row) {
        $conn->query('INSERT INTO medicine_price_update_schedule (id) VALUES (1)');
        $row = [
            'id' => 1,
            'last_completed_month' => null,
            'last_completed_year' => null,
            'last_completed_at' => null,
            'last_completed_by' => null,
        ];
    }
    return $row;
}

/** Whether an update has already been completed for this month/year. */
function mpu_period_completed(mysqli $conn, int $month, int $year): bool
{
    $stmt = $conn->prepare('SELECT 1 FROM medicine_price_update_runs WHERE update_month = ? AND update_year = ? LIMIT 1');
    $stmt->bind_param('ii', $month, $year);
    $stmt->execute();
    $done = (bool) $stmt->get_result()->fetch_row();
    $stmt->close();
    return $done;
}

/**
 * The next ticked month strictly AFTER $month/$year - later this year, or
 * the first ticked month of next year.
 *
 * @return array{month:int, year:int}
 */
function mpu_next_open_month(array $months, int $month, int $year): array
{
    foreach ($months as $m) {
        if ($m > $month) {
            return ['month' => $m, 'year' => $year];
        }
    }
    return ['month' => $months[0], 'year' => $year + 1];
}

/**
 * Whether a price update can run RIGHT NOW: the current calendar month is
 * one of the ticked months, AND no update has been completed for this
 * month/year yet.
 *
 * @return array{eligible:bool, status:string, schedule:array, months:int[],
 *               current_month:int, year:int, next_month:int, next_year:int}
 *   status: active | locked_wrong_month | locked_completed
 *   next_month/next_year: the next ticked month after this one (what to
 *   show as "next update").
 */
function mpu_eligibility(mysqli $conn): array
{
    $months = mpu_update_months($conn);
    $currentMonth = (int) date('n');
    $currentYear = (int) date('Y');
    $next = mpu_next_open_month($months, $currentMonth, $currentYear);

    $base = [
        'schedule' => mpu_get_schedule($conn),
        'months' => $months,
        'current_month' => $currentMonth,
        'year' => $currentYear,
        'next_month' => $next['month'],
        'next_year' => $next['year'],
    ];

    if (!in_array($currentMonth, $months, true)) {
        return $base + ['eligible' => false, 'status' => 'locked_wrong_month'];
    }
    if (mpu_period_completed($conn, $currentMonth, $currentYear)) {
        return $base + ['eligible' => false, 'status' => 'locked_completed'];
    }
    return $base + ['eligible' => true, 'status' => 'active'];
}

/** 9 -> "September". */
function mpu_month_label(?int $month): string
{
    return $month !== null ? (MPU_MONTH_NAMES[$month] ?? '') : '';
}

/** [6, 9, 10] -> "June, September and October". */
function mpu_months_label(array $months): string
{
    $names = array_map('mpu_month_label', $months);
    if (count($names) <= 1) {
        return implode('', $names);
    }
    $last = array_pop($names);
    return implode(', ', $names) . ' and ' . $last;
}

/** Unit price -> selling price, always computed server-side — never trust a client-supplied selling price. */
function mpu_selling_price(float $unitPrice): float
{
    return round($unitPrice * MPU_SELLING_MARKUP, 2);
}

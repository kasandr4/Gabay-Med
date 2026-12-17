<?php
// includes/critical_stock.php
//
// Critical-stock pop-up (2026-09-29, panel revision "pop-up message when a
// medicine reaches its critical level"), for PHARMACISTS and INVENTORY
// STAFF. Rendered by their sidebars (pharmacist/includes/sidebar.php,
// staff/includes/sidebar.php), so it can appear on any of their pages.
//
// CRITICAL = exactly what Reorder Insights calls "Reorder Now": current
// stock at or below the reorder point. Reorder point = average daily usage
// over the last 30 days x lead time (System Settings) + safety buffer
// (System Settings); a medicine with no dispensing in 30 days falls back
// to its minimum level - same formula as pharmacist/reorder-insights.php
// and includes/reorder_point.php, so the pop-up and the report always
// list the same medicines. Out-of-stock medicines are always critical.
//
// WHEN IT SHOWS (changed 2026-10-15, panel feedback "it keeps popping
// up"): ONCE per sign-in - on the first page after signing in that has a
// critical medicine. It used to show again on the next page whenever another
// medicine turned critical (e.g. right after dispensing). Now a medicine that
// turns critical later in the shift comes as a bell notification instead
// (staff/dispense-actions.php: admins, pharmacists and inventory staff), and
// the full list is always on Reorder Insights / Restock Management. Signing
// out and in again shows the pop-up once more. "Later" just closes it
// (renamed from "Close", 2026-12-06).
//
// BLIND (2026-12-06): Pharmacy Staff count stock blind, so with $blind = true
// (staff/includes/sidebar.php) the pop-up shows a status pill (Out of stock /
// Running low) instead of the quantity, and no Reorder Point or Runs Out
// column (days left is stock divided by usage).

require_once __DIR__ . '/system_settings.php';
require_once __DIR__ . '/pack_units.php';

/**
 * Every critical medicine, soonest to run out first:
 * medicine_id, name, unit, current_stock, reorder_point, days_left (null
 * when there's no recent usage to estimate from).
 */
function get_critical_medicines(mysqli $conn): array
{
    $usage = [];
    $res = $conn->query(
        "SELECT medicine_id, SUM(units_deducted) AS total_units,
                LEAST(DATEDIFF(CURDATE(), MIN(scanned_at)) + 1, 30) AS days_span
         FROM medicine_exit_log
         WHERE scanned_at >= (CURDATE() - INTERVAL 29 DAY)
         GROUP BY medicine_id"
    );
    while ($res && ($r = $res->fetch_assoc())) {
        $usage[(int) $r['medicine_id']] = $r['total_units'] / max((int) $r['days_span'], 1);
    }

    $leadTime = get_setting_int($conn, 'reorder_default_lead_time_days', 5);
    $safety = get_setting_int($conn, 'reorder_safety_stock_percent', 20);

    $critical = [];
    $res = $conn->query("SELECT medicine_id, name, unit, current_stock, minimum_stock, units_per_box, box_label FROM inventory_medicines");
    while ($res && ($m = $res->fetch_assoc())) {
        $id = (int) $m['medicine_id'];
        $avg = $usage[$id] ?? 0;
        $reorderPoint = isset($usage[$id])
            ? (int) ceil($avg * $leadTime * (1 + $safety / 100))
            : (int) $m['minimum_stock'];
        $stock = (int) $m['current_stock'];
        if ($stock <= $reorderPoint) {
            $critical[] = [
                'medicine_id' => $id,
                'name' => $m['name'],
                'unit' => $m['unit'],
                'current_stock' => $stock,
                'reorder_point' => $reorderPoint,
                'days_left' => $avg > 0 ? (int) floor($stock / $avg) : null,
                'pack' => pack_of($m),
            ];
        }
    }

    // Out of stock first, then fewest days left, then lowest stock.
    usort($critical, fn($a, $b) => [$a['current_stock'] > 0, $a['days_left'] ?? PHP_INT_MAX, $a['current_stock']]
        <=> [$b['current_stock'] > 0, $b['days_left'] ?? PHP_INT_MAX, $b['current_stock']]);
    return $critical;
}

/**
 * Prints the pop-up if there's a critical medicine this user hasn't been
 * shown yet in this sign-in. $actionHref / $actionLabel: where the main
 * button goes (Reorder Insights for pharmacists, Restock Management for
 * inventory staff). $blind: no stock quantity, reorder point or days left (Pharmacy Staff).
 */
function render_critical_stock_popup(mysqli $conn, string $actionHref, string $actionLabel, bool $blind = false): void
{
    try {
        $critical = get_critical_medicines($conn);
    } catch (Throwable $e) {
        return; // never break a page over the pop-up
    }
    if (!$critical) {
        return;
    }

    // Once per sign-in (login.php starts a fresh session).
    if (!empty($_SESSION['critical_stock_shown'])) {
        return;
    }
    $_SESSION['critical_stock_shown'] = true;

    $new = [];
    $outCount = count(array_filter($critical, fn($c) => $c['current_stock'] <= 0));
    $isNewOnly = false;
    $shown = array_slice($critical, 0, 8);
    $more = count($critical) - count($shown);
    require_once __DIR__ . '/unit_label.php'; // 'PCS' shown as 'pcs' (2026-12-06)
    $unitLabel = fn(array $c, int $n) => htmlspecialchars(unit_label($c['unit'])) . ((strcasecmp((string) $c['unit'], 'PCS') === 0 || $n === 1) ? '' : '(s)');
?>
    <div class="crit-backdrop" id="critStockPopup" role="dialog" aria-modal="true" aria-labelledby="critStockTitle">
        <div class="crit-box">
            <div class="crit-head">
                <span class="crit-icon" aria-hidden="true">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path>
                        <line x1="12" y1="9" x2="12" y2="13"></line>
                        <line x1="12" y1="17" x2="12.01" y2="17"></line>
                    </svg>
                </span>
                <div>
                    <h3 id="critStockTitle">
                        <?php echo $isNewOnly ? 'Another medicine reached its critical level' : 'Medicines at critical level'; ?>
                    </h3>
                    <p>
                        <?php echo count($critical); ?> medicine<?php echo count($critical) === 1 ? ' is' : 's are'; ?> at or below the reorder point<?php echo $outCount ? ' &mdash; <strong>' . $outCount . ' out of stock</strong>' : ''; ?>.
                    </p>
                </div>
            </div>
            <table class="crit-table">
                <thead>
                    <tr>
                        <th>Medicine</th>
                        <th><?php echo $blind ? 'Status' : 'In Stock'; ?></th>
                        <?php if (!$blind): ?><th>Reorder Point</th><th>Runs Out</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($shown as $c): ?>
                        <tr class="<?php echo in_array($c['medicine_id'], $new, true) && $isNewOnly ? 'crit-new' : ''; ?>">
                            <td><?php echo htmlspecialchars($c['name']); ?></td>
                            <?php if ($blind): ?>
                            <td><span class="crit-pill <?php echo $c['current_stock'] <= 0 ? 'crit-pill-out' : 'crit-pill-low'; ?>"><?php echo $c['current_stock'] <= 0 ? 'Out of stock' : 'Running low'; ?></span></td>
                            <?php else: ?>
                            <td class="<?php echo $c['current_stock'] <= 0 ? 'crit-zero' : ''; ?>">
                                <?php echo $c['current_stock'] <= 0 ? 'Out of stock' : number_format($c['current_stock']) . ' ' . $unitLabel($c, $c['current_stock']); ?><?php if ($c['current_stock'] > 0 && $c['pack']['box']): ?><span style="display:block;font-size:12px;color:var(--gm-n-600);font-weight:400;"><span class="num"><?php echo htmlspecialchars(pack_breakdown($c['current_stock'], $c['pack'])); ?></span></span><?php endif; ?>
                            </td>
                            <td><?php echo number_format($c['reorder_point']); ?></td>
                            <td>
                                <?php
                                if ($c['current_stock'] <= 0) {
                                    echo '&mdash;';
                                } elseif ($c['days_left'] === null) {
                                    echo 'No recent use';
                                } elseif ($c['days_left'] <= 0) {
                                    echo 'Today';
                                } else {
                                    echo 'in ~' . $c['days_left'] . ' day' . ($c['days_left'] === 1 ? '' : 's');
                                }
                                ?>
                            </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php if ($more > 0): ?>
                <p class="crit-more">and <?php echo $more; ?> more.</p>
            <?php endif; ?>
            <p class="crit-more">This shows once each time you sign in. A medicine that becomes critical later today comes to your notifications (the bell).</p>
            <div class="crit-actions">
                <button type="button" class="crit-btn crit-btn-secondary" id="critStockLater">Later</button>
                <a class="crit-btn crit-btn-primary" href="<?php echo htmlspecialchars($actionHref); ?>"><?php echo htmlspecialchars($actionLabel); ?></a>
            </div>
        </div>
    </div>
    <style>
        .crit-backdrop {
            position: fixed;
            inset: 0;
            z-index: 2000;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            background: rgba(15, 30, 35, 0.45);
        }

        .crit-box {
            width: min(640px, 100%);
            max-height: calc(100vh - 40px);
            max-height: calc(100svh - 40px);
            overflow: auto;
            background: var(--gm-white);
            border-radius: 16px;
            box-shadow: 0 24px 60px rgb(var(--gm-deep-rgb) / 0.25);
            padding: 24px 26px 20px;
        }

        .crit-head {
            display: flex;
            gap: 14px;
            align-items: flex-start;
            margin-bottom: 16px;
        }

        .crit-icon {
            flex: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 42px;
            height: 42px;
            border-radius: 12px;
            background: var(--gm-red-50);
            color: var(--gm-red-700);
        }

        .crit-head h3 {
            margin: 0 0 4px;
            font-size: 18px;
        }

        .crit-head p {
            margin: 0;
            font-size: 14px; /* was 13.5px - body text min 14px (WCAG, 2026-12-06) */
            color: var(--gm-n-700);
        }

        .crit-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13.5px;
        }

        .crit-table th {
            text-align: left;
            font-size:12px;
            text-transform: uppercase;
            letter-spacing: .04em;
            color: var(--gm-n-600);
            padding: 8px 10px;
            border-bottom: 1px solid var(--gm-n-200);
        }

        .crit-table td {
            padding: 9px 10px;
            border-bottom: 1px solid var(--gm-n-75);
        }

        .crit-table td:first-child {
            font-weight: 600;
        }

        .crit-zero {
            color: var(--gm-red-700);
            font-weight: 700;
        }

        .crit-pill {
            display: inline-block;
            padding: 2px 10px;
            border-radius: 999px;
            font-size: 12.5px;
            font-weight: 700;
            white-space: nowrap;
        }

        .crit-pill-out {
            background: var(--gm-red-50);
            color: var(--gm-red-700);
        }

        .crit-pill-low {
            background: var(--gm-amber-50);
            color: var(--gm-amber-700);
        }

        .crit-new td {
            background: var(--gm-amber-50);
        }

        .crit-more {
            margin: 10px 2px 0;
            font-size: 13px;
            color: var(--gm-n-700);
        }

        .crit-actions {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            margin-top: 18px;
        }

        .crit-btn {
            display: inline-flex;
            align-items: center;
            height: 40px;
            padding: 0 16px;
            border-radius: 10px;
            font: inherit;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
        }

        .crit-btn-secondary {
            background: var(--gm-white);
            border: 1px solid var(--gm-n-200);
            color: var(--gm-deep);
        }

        .crit-btn-primary {
            background: var(--gm-primary);
            border: 1px solid var(--gm-primary);
            color: var(--gm-white);
        }
    </style>
    <script>
        (function() {
            var box = document.getElementById('critStockPopup');
            if (!box) return;

            function close() {
                box.remove();
            }
            document.getElementById('critStockLater').addEventListener('click', close);
            box.addEventListener('click', function(e) {
                if (e.target === box) close();
            });
            document.addEventListener('keydown', function(e) {
                if (e.key === 'Escape') close();
            });
        })();
    </script>
<?php
}

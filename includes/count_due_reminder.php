<?php
// includes/count_due_reminder.php
//
// Inventory-count due-date reminder for INVENTORY STAFF (2026-10-17, panel
// revision: "pop-up message reminder for staff whenever the due date will
// come"). Rendered by staff/includes/sidebar.php, so it can appear on any of
// their pages.
//
// Which counts: the staff member's own counts that are still being counted
// (status 'pending') and are due within IC_REMIND_DAYS days - today,
// tomorrow, in 2 days - or are already overdue (rule 2 of
// includes/inventory_count_rules.php: an overdue count can't be submitted
// until the pharmacist gives it a new due date).
//
// WHEN IT SHOWS - same idea as the critical-stock pop-up
// (includes/critical_stock.php), so the two never pile up:
//   * once per sign-in, on the first page that has a count due soon;
//   * if the critical-stock pop-up is showing on that page, this one waits
//     for the next page.
// It also leaves ONE bell notification per count per day ("IC-... is due
// tomorrow"), so the reminder is still there after the pop-up is closed.

require_once __DIR__ . '/inventory_count_rules.php';
require_once __DIR__ . '/notifications.php';

const IC_REMIND_DAYS = 2; // remind when due today, tomorrow or in 2 days (and when overdue)

/** The staff member's counts due within IC_REMIND_DAYS days or overdue, soonest first. */
function count_due_soon(mysqli $conn, int $staffId): array
{
    $limit = date('Y-m-d', strtotime('+' . IC_REMIND_DAYS . ' days'));
    $st = $conn->prepare(
        "SELECT icb.batch_id, icb.batch_number, icb.due_date, icb.status,
                COUNT(ici.item_id) AS total_items,
                SUM(CASE WHEN ici.staff_count IS NOT NULL THEN 1 ELSE 0 END) AS counted_items
           FROM inventory_count_batches icb
           LEFT JOIN inventory_count_items ici ON ici.batch_id = icb.batch_id
          WHERE icb.assigned_to = ? AND icb.status = 'pending'
            AND icb.due_date IS NOT NULL AND icb.due_date <= ?
          GROUP BY icb.batch_id
          ORDER BY icb.due_date ASC, icb.batch_id ASC"
    );
    $st->bind_param('is', $staffId, $limit);
    $st->execute();
    $rows = $st->get_result()->fetch_all(MYSQLI_ASSOC);
    $st->close();
    foreach ($rows as &$r) {
        $r['days'] = (int) floor((strtotime($r['due_date']) - strtotime(date('Y-m-d'))) / 86400);
    }
    unset($r);
    return $rows;
}

/** "Overdue since Oct 16" / "Due today" / "Due tomorrow" / "Due in 2 days". */
function count_due_label(array $r): string
{
    if ($r['days'] < 0) {
        return 'Overdue since ' . date('M j', strtotime($r['due_date']));
    }
    if ($r['days'] === 0) {
        return 'Due today';
    }
    if ($r['days'] === 1) {
        return 'Due tomorrow';
    }
    return 'Due in ' . $r['days'] . ' days';
}

/** One bell notification per count per day (skipped if today's is already there). */
function count_due_notify(mysqli $conn, int $staffId, array $due): void
{
    foreach ($due as $r) {
        $msg = $r['days'] < 0
            ? "{$r['batch_number']} is overdue (it was due " . date('M j', strtotime($r['due_date'])) . "). Ask the pharmacist for a new due date."
            : "Reminder: {$r['batch_number']} is " . lcfirst(count_due_label($r)) . ' (' . date('M j', strtotime($r['due_date'])) . "). Count and submit it before then.";
        $chk = $conn->prepare(
            "SELECT 1 FROM notifications WHERE recipient_id = ? AND message LIKE CONCAT(?, '%') AND DATE(created_at) = CURDATE() LIMIT 1"
        );
        $prefix = ($r['days'] < 0 ? $r['batch_number'] . ' is overdue' : 'Reminder: ' . $r['batch_number']);
        $chk->bind_param('is', $staffId, $prefix);
        $chk->execute();
        $already = (bool) $chk->get_result()->fetch_row();
        $chk->close();
        if (!$already) {
            create_notification($conn, $staffId, $msg, 'inventory-count.php', $r['days'] <= 0 ? 'warning' : 'info');
        }
    }
}

/**
 * The pop-up. $otherPopupShowing = the critical-stock pop-up is on this
 * page (then this one waits for the next page).
 */
function render_count_due_popup(mysqli $conn, int $staffId, bool $otherPopupShowing = false): void
{
    try {
        $due = count_due_soon($conn, $staffId);
        if (!$due) {
            return;
        }
        count_due_notify($conn, $staffId, $due);
    } catch (Throwable $e) {
        return; // never break a page over a reminder
    }
    if ($otherPopupShowing || !empty($_SESSION['count_due_shown'])) {
        return;
    }
    $_SESSION['count_due_shown'] = true;

    $overdue = count(array_filter($due, fn($r) => $r['days'] < 0));
    $today = count(array_filter($due, fn($r) => $r['days'] === 0));
    $title = $overdue ? 'An inventory count is overdue' : ($today ? 'An inventory count is due today' : 'An inventory count is due soon');
    if (count($due) > 1) {
        $title = $overdue ? 'Inventory counts are overdue' : 'Inventory counts are due soon';
    }
?>
    <div class="cdr-backdrop" id="countDuePopup" role="dialog" aria-modal="true" aria-labelledby="countDueTitle">
        <div class="cdr-box">
            <div class="cdr-head">
                <span class="cdr-icon<?php echo $overdue ? ' is-late' : ''; ?>" aria-hidden="true">
                    <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <rect x="3" y="4" width="18" height="18" rx="2"></rect>
                        <line x1="16" y1="2" x2="16" y2="6"></line>
                        <line x1="8" y1="2" x2="8" y2="6"></line>
                        <line x1="3" y1="10" x2="21" y2="10"></line>
                        <polyline points="12 14 12 16.5 14 17.5"></polyline>
                    </svg>
                </span>
                <div>
                    <h3 id="countDueTitle"><?php echo htmlspecialchars($title); ?></h3>
                    <p>
                        <?php if ($overdue): ?>
                            An overdue count can't be submitted any more. Ask the pharmacist to give it a new due date.<?php echo $overdue < count($due) ? ' Count and submit the others before their due date.' : ''; ?>
                        <?php else: ?>
                            Count every item and press <strong>Submit</strong> before the due date. After it, the count is locked until the pharmacist gives it a new date.
                        <?php endif; ?>
                    </p>
                </div>
            </div>
            <table class="cdr-table">
                <thead>
                    <tr>
                        <th>Count</th>
                        <th>Progress</th>
                        <th>Due</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (array_slice($due, 0, 6) as $r):
                        $tone = $r['days'] < 0 ? 'late' : ($r['days'] === 0 ? 'today' : 'soon'); ?>
                        <tr>
                            <td><?php echo htmlspecialchars($r['batch_number']); ?></td>
                            <td><?php echo (int) $r['counted_items']; ?> / <?php echo (int) $r['total_items']; ?> counted</td>
                            <td><span class="cdr-pill cdr-<?php echo $tone; ?>"><?php echo htmlspecialchars(count_due_label($r)); ?></span>
                                <small><?php echo date('M j, Y', strtotime($r['due_date'])); ?></small>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php if (count($due) > 6): ?><p class="cdr-more">and <?php echo count($due) - 6; ?> more.</p><?php endif; ?>
            <p class="cdr-more">This shows once each time you sign in. The reminder also stays in your notifications (the bell).</p>
            <div class="cdr-actions">
                <button type="button" class="cdr-btn cdr-btn-secondary" id="countDueClose">Close</button>
                <a class="cdr-btn cdr-btn-primary" href="inventory-count.php">Open Inventory Count</a>
            </div>
        </div>
    </div>
    <style>
        .cdr-backdrop {
            position: fixed;
            inset: 0;
            z-index: 2000;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            background: rgba(15, 30, 35, 0.45);
        }

        .cdr-box {
            width: min(560px, 100%);
            max-height: calc(100vh - 40px);
            max-height: calc(100svh - 40px);
            overflow: auto;
            background: var(--gm-white);
            border-radius: 16px;
            box-shadow: 0 24px 60px rgb(var(--gm-deep-rgb) / 0.25);
            padding: 24px 26px 20px;
        }

        .cdr-head {
            display: flex;
            gap: 14px;
            align-items: flex-start;
            margin-bottom: 16px;
        }

        .cdr-icon {
            flex: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 42px;
            height: 42px;
            border-radius: 12px;
            background: var(--gm-amber-50);
            color: var(--gm-amber-700);
        }

        .cdr-icon.is-late {
            background: var(--gm-red-50);
            color: var(--gm-red-700);
        }

        .cdr-head h3 {
            margin: 0 0 4px;
            font-size: 18px;
        }

        .cdr-head p {
            margin: 0;
            font-size: 14px; /* was 13.5px - body text min 14px (WCAG, 2026-12-06) */
            color: var(--gm-n-700);
            line-height: 1.5;
        }

        .cdr-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13.5px;
        }

        .cdr-table th {
            text-align: left;
            font-size:12px;
            text-transform: uppercase;
            letter-spacing: .04em;
            color: var(--gm-n-600);
            padding: 8px 10px;
            border-bottom: 1px solid var(--gm-n-200);
        }

        .cdr-table td {
            padding: 9px 10px;
            border-bottom: 1px solid var(--gm-n-75);
            vertical-align: middle;
        }

        .cdr-table td:first-child {
            font-weight: 700;
        }

        .cdr-table small {
            display: block;
            margin-top: 3px;
            font-size:12px;
            color: var(--gm-n-600);
            font-weight: 500;
        }

        .cdr-pill {
            display: inline-block;
            padding: 2px 9px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
        }

        .cdr-late {
            background: var(--gm-red-50);
            color: var(--gm-red-700);
        }

        .cdr-today {
            background: var(--gm-warm-50);
            color: var(--gm-red-700);
        }

        .cdr-soon {
            background: var(--gm-amber-50);
            color: var(--gm-amber-700);
        }

        .cdr-more {
            margin: 10px 2px 0;
            font-size: 13px;
            color: var(--gm-n-700);
        }

        .cdr-actions {
            display: flex;
            justify-content: flex-end;
            gap: 10px;
            margin-top: 18px;
            flex-wrap: wrap;
        }

        .cdr-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            height: 40px;
            padding: 0 16px;
            border-radius: 10px;
            font: inherit;
            font-size: 14px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
        }

        .cdr-btn-secondary {
            background: var(--gm-white);
            border: 1px solid var(--gm-n-200);
            color: var(--gm-deep);
        }

        .cdr-btn-primary {
            background: var(--gm-primary);
            border: 1px solid var(--gm-primary);
            color: var(--gm-white);
        }

        @media (max-width: 480px) {
            .cdr-box {
                padding: 20px 16px 16px;
            }

            .cdr-btn {
                flex: 1 1 100%;
            }
        }
    </style>
    <script>
        (function() {
            var box = document.getElementById('countDuePopup');
            if (!box) return;

            function close() {
                box.remove();
            }
            document.getElementById('countDueClose').addEventListener('click', close);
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

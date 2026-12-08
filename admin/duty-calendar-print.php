<?php
// admin/duty-calendar-print.php
// Print of the month's duty calendar, like the hospital's printed sheet
// (2026-12-08): the report letterhead (includes/report_sheet.php),
// "DOCTORS SCHEDULE OF DUTIES – MEDICAL SPECIALIST", the month, the
// calendar with every doctor's "<CODE>-<DEPT>" (e.g. JB-IM), the doctor list
// with full names grouped by department, and "Approved by: ____ Chief of
// Hospital".
// A4 landscape. Opened from the Monthly Calendar tab's Print button
// (admin/doctor-schedule.php). GET month=YYYY-MM. Admin only.
// Same data as the screen: dc_month_payload(), includes/duty_calendar.php.

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once '../includes/duty_calendar.php';
require_once '../includes/report_sheet.php';

$monthStart = dc_month_start((string) ($_GET['month'] ?? date('Y-m')));
if ($monthStart === null) {
    http_response_code(400);
    exit('That month is not valid.');
}
$d = dc_month_payload($conn, $monthStart);
$h = fn($v) => rs_h($v);

$me = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
$title = 'DOCTORS SCHEDULE OF DUTIES – MEDICAL SPECIALIST';
$monthCaps = strtoupper($d['label']);

// Who is listed on each date: on duty, or on leave (struck through).
$cells = [];
$dutyCount = [];
foreach ($d['doctors'] as $doc) {
    $dutyCount[$doc['id']] = 0;
    foreach ((array) $doc['days'] as $date => $info) {
        $info = (array) $info;
        if ($info['k'] === 'leave') {
            $cells[$date][] = ['doc' => $doc, 'leave' => true];
        } else {
            $cells[$date][] = ['doc' => $doc, 'leave' => false];
            $dutyCount[$doc['id']]++;
        }
    }
}
// Doctor list grouped by department, like the hospital sheet (2026-12-08):
// every active doctor, code + full name + duty days this month.
$groups = [];
foreach ($d['departments'] as $dp) {
    $docs = array_values(array_filter($d['doctors'], fn($doc) => $doc['dept_id'] === $dp['id']));
    if ($docs) {
        $groups[] = ['dept' => $dp, 'doctors' => $docs];
    }
}

rs_open($title, '', '<strong style="font-size:16px;color:#c2255c">' . $h($monthCaps) . '</strong>', $me !== '' ? $me . ', Administrator' : 'Administrator');
?>
<style>
    table.dcp-cal { table-layout: fixed; }
    table.dcp-cal th { background: #2f5d3a; text-align: center; letter-spacing: .08em; font-size: 11px; padding: 6px 4px; }
    table.dcp-cal td { height: 78px; padding: 4px 6px; background: #fff !important; }
    table.dcp-cal td.out { background: #f6f8f5 !important; }
    .dcp-n { display: block; font-weight: 800; color: #c2255c; font-size: 12px; margin-bottom: 2px; }
    /* "<CODE>-<DEPT>" on one line, like the screen (2026-12-08). */
    .dcp-dr { display: block; font-weight: 800; font-size: 10px; line-height: 1.3; letter-spacing: .01em; white-space: nowrap; overflow: hidden; }
    .dcp-dr.lv { text-decoration: line-through; opacity: .6; }
    .dcp-legend { margin: 6px 0 0; font-size: 11px; color: #5b6470; }
    /* Doctor list grouped by department, like the hospital sheet. */
    h2.dcp-h { margin: 16px 0 6px; }
    .dcp-groups { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 6px 28px; align-items: start; }
    .dcp-group { break-inside: avoid; }
    .dcp-gh { font-size: 11px; font-weight: 800; letter-spacing: .05em; margin: 4px 0 3px; }
    .dcp-doc { display: flex; align-items: center; gap: 8px; font-size: 12px; padding: 2px 0; }
    .dcp-code { flex: none; color: #fff; font-size: 10px; font-weight: 800; border-radius: 4px; padding: 1px 5px; min-width: 26px; text-align: center; }
    .dcp-nm { flex: 1; min-width: 0; }
    .dcp-days { color: #5b6470; font-size: 11px; white-space: nowrap; }
    .dcp-sign { margin-left: auto; width: 260px; padding-top: 22px; font-size: 12.5px; }
    .dcp-sign .line { display: block; border-bottom: 1px solid #1a1f24; height: 34px; margin: 0 0 4px; }
    .dcp-sign b { display: block; }
    @media print {
        table.dcp-cal { page-break-inside: avoid; break-inside: avoid; }
        table.dcp-cal td { height: 40px; padding: 1px 4px; }
        table.dcp-cal th { padding: 4px; }
        .dcp-n { font-size: 10px; margin-bottom: 0; }
        .dcp-dr { font-size: 8.5px; line-height: 1.1; }
        .dcp-legend { margin-top: 3px; font-size: 9.5px; }
        h2.dcp-h { margin: 6px 0 2px; }
        .dcp-groups { grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 2px 14px; }
        .dcp-doc { align-items: flex-start; }
        .dcp-doc .dcp-nm { line-height: 1.2; }
        .dcp-gh { font-size: 9px; margin: 1px 0 1px; }
        .dcp-doc { font-size: 9.5px; padding: 0; gap: 5px; }
        .dcp-code { font-size: 9px; padding: 0 4px; }
        .dcp-sign { flex: 0 0 150px; padding-top: 0; font-size: 11px; }
        .dcp-bottom { display: flex; align-items: flex-end; gap: 18px; }
        .dcp-bottom .dcp-groups { flex: 1 1 auto; min-width: 0; }
        .dcp-sign .line { height: 20px; }
        .dcp-n, .dcp-dr, .dcp-gh, .dcp-code, table.dcp-cal th { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    }
</style>

<table class="dcp-cal">
    <thead>
        <tr><?php foreach (['SUN', 'MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT'] as $dw): ?><th><?php echo $dw; ?></th><?php endforeach; ?></tr>
    </thead>
    <tbody>
        <?php
        $cell = 0;
        echo '<tr>';
        for ($i = 0; $i < $d['first_dow']; $i++, $cell++) {
            echo '<td class="out"></td>';
        }
        for ($day = 1; $day <= $d['days_in_month']; $day++, $cell++) {
            if ($cell > 0 && $cell % 7 === 0) {
                echo "</tr>\n<tr>";
            }
            $date = $d['month'] . '-' . sprintf('%02d', $day);
            echo '<td><span class="dcp-n">' . $day . '</span>';
            foreach ($cells[$date] ?? [] as $c) {
                echo '<span class="dcp-dr' . ($c['leave'] ? ' lv' : '') . '" style="color:' . $h($c['doc']['color']) . '">' . $h($c['doc']['tag']) . '</span>';
            }
            echo '</td>';
        }
        while ($cell % 7 !== 0) {
            echo '<td class="out"></td>';
            $cell++;
        }
        echo '</tr>';
        ?>
    </tbody>
</table>
<p class="dcp-legend">Every duty day is 8:00 AM – 5:00 PM unless the doctor set otherwise. A name struck through is on leave that day.</p>

<h2 class="dcp-h">Doctors</h2>
<div class="dcp-bottom">
<?php if (!$groups): ?>
    <div class="empty">No doctors to list.</div>
<?php else: ?>
    <div class="dcp-groups">
        <?php foreach ($groups as $g): ?>
            <div class="dcp-group">
                <div class="dcp-gh" style="color:<?php echo $h($g['dept']['color']); ?>"><?php echo $h(strtoupper($g['dept']['name'])); ?></div>
                <?php foreach ($g['doctors'] as $doc): ?>
                    <div class="dcp-doc">
                        <span class="dcp-code" style="background:<?php echo $h($doc['color']); ?>"><?php echo $h($doc['code']); ?></span>
                        <span class="dcp-nm"><?php echo $h($doc['full']); ?></span>
                        <span class="dcp-days"><?php echo (int) $dutyCount[$doc['id']]; ?>d</span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
<div class="dcp-sign">
    Approved by:
    <span class="line"></span>
    <b>Chief of Hospital</b>
</div>
</div>
<?php
rs_close($title, '', ($_GET['autoprint'] ?? '') === '1');

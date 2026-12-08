<?php
// admin/duty-calendar-print.php
// Print of the month's duty calendar, like the hospital's printed sheet
// (2026-12-08): the report letterhead (includes/report_sheet.php),
// "DOCTORS SCHEDULE OF DUTIES – MEDICAL SPECIALIST", the month, the
// calendar with every doctor's "DR. <SURNAME>-<DEPT>", the doctor list with
// full names and departments, and "Approved by: ____ Chief of Hospital".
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
$listed = array_values(array_filter($d['doctors'], fn($doc) => $dutyCount[$doc['id']] > 0));

rs_open($title, '', '<strong style="font-size:16px;color:#c2255c">' . $h($monthCaps) . '</strong>', $me !== '' ? $me . ', Administrator' : 'Administrator');
?>
<style>
    table.dcp-cal { table-layout: fixed; }
    table.dcp-cal th { background: #2f5d3a; text-align: center; letter-spacing: .08em; font-size: 11px; padding: 6px 4px; }
    table.dcp-cal td { height: 78px; padding: 4px 6px; background: #fff !important; }
    table.dcp-cal td.out { background: #f6f8f5 !important; }
    .dcp-n { display: block; font-weight: 800; color: #c2255c; font-size: 12px; margin-bottom: 2px; }
    .dcp-dr { display: block; font-weight: 800; font-size: 10px; line-height: 1.3; letter-spacing: .01em; word-break: break-word; }
    .dcp-dr.lv { text-decoration: line-through; opacity: .6; }
    .dcp-cols { display: grid; grid-template-columns: minmax(0, 1fr) 300px; gap: 28px; margin-top: 16px; align-items: start; }
    table.dcp-list td, table.dcp-list th { padding: 5px 8px; }
    .dcp-sw { display: inline-block; width: 9px; height: 9px; border-radius: 50%; margin-right: 6px; vertical-align: 0; }
    .dcp-sign { padding-top: 26px; font-size: 12.5px; }
    .dcp-sign .line { display: block; border-bottom: 1px solid #1a1f24; height: 34px; margin: 0 0 4px; }
    .dcp-sign b { display: block; }
    .dcp-legend { margin: 6px 0 0; font-size: 11px; color: #5b6470; }
    @media print {
        .dcp-cols { grid-template-columns: minmax(0, 1fr) 240px; }
        table.dcp-cal { page-break-inside: avoid; break-inside: avoid; }
        table.dcp-cal td { height: 50px; padding: 3px 5px; }
        table.dcp-cal th { padding: 4px; }
        .dcp-n { font-size: 11px; margin-bottom: 1px; }
        .dcp-dr { font-size: 9px; line-height: 1.25; }
        .dcp-cols { margin-top: 8px; gap: 20px; }
        table.dcp-list td, table.dcp-list th { padding: 2px 8px; font-size: 10px; }
        .dcp-sign { padding-top: 14px; }
        .dcp-legend { margin-top: 3px; font-size: 9.5px; }
        .dcp-n, .dcp-dr, table.dcp-cal th { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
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

<div class="dcp-cols">
    <div>
        <h2>Doctors</h2>
        <?php if (!$listed): ?>
            <div class="empty">No doctor is on duty in <?php echo $h($d['label']); ?>.</div>
        <?php else: ?>
            <table class="dcp-list">
                <thead>
                    <tr><th>On the calendar</th><th>Name</th><th>Department</th><th class="num">Duty days</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($listed as $doc): ?>
                        <tr>
                            <td><span class="dcp-sw" style="background:<?php echo $h($doc['color']); ?>"></span><b style="color:<?php echo $h($doc['color']); ?>"><?php echo $h($doc['tag']); ?></b></td>
                            <td><?php echo $h($doc['name']); ?></td>
                            <td><?php echo $h($doc['dept']); ?></td>
                            <td class="num"><?php echo (int) $dutyCount[$doc['id']]; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
    <div class="dcp-sign">
        Approved by:
        <span class="line"></span>
        <b>Chief of Hospital</b>
    </div>
</div>
<?php
rs_close($title, '', ($_GET['autoprint'] ?? '') === '1');

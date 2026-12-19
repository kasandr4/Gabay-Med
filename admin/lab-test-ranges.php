<?php
// admin/lab-test-ranges.php?parameter_id=ID
// Normal (and critical) ranges of one numeric lab parameter, by sex and
// age (2026-10-14, 056_lab_results.sql). The result form picks the row
// that matches the patient: right age band, the patient's sex before
// "Any". Ages are "from" (inclusive) up to "to" (not included); blank "to"
// = no upper limit. Changing a range never changes a result that was
// already saved - each result keeps the range it was checked against.

require_once '../includes/auth_guard.php';
require_role('admin');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/lab_results.php';

$current_page = 'lab-tests';
$paramId = (int) ($_GET['parameter_id'] ?? 0);
$stmt = $conn->prepare("SELECT p.*, t.test_name, t.lab_test_id FROM lab_test_parameters p JOIN lab_tests t ON t.lab_test_id = p.lab_test_id WHERE p.parameter_id = ?");
$stmt->bind_param('i', $paramId);
$stmt->execute();
$param = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$param) {
    $_SESSION['lab_admin_flash'] = ['type' => 'error', 'message' => 'That field was not found.'];
    header('Location: lab-tests.php');
    exit;
}
$stmt = $conn->prepare("SELECT * FROM lab_reference_ranges WHERE parameter_id = ? ORDER BY FIELD(sex,'any','male','female'), age_from_unit = 'year', age_from, range_id");
$stmt->bind_param('i', $paramId);
$stmt->execute();
$ranges = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$flash = $_SESSION['lab_admin_flash'] ?? null;
unset($_SESSION['lab_admin_flash']);
$units = ['day' => 'days', 'month' => 'months', 'year' => 'years'];

function lab_range_row(array $r, int $i, array $units): string
{
    $n = 'ranges[' . $i . ']';
    $sel = function ($name, $val, $opts, $blank = false) {
        $h = '<select name="' . $name . '">' . ($blank ? '<option value="">—</option>' : '');
        foreach ($opts as $k => $l) {
            $h .= '<option value="' . $k . '"' . ((string) $val === (string) $k ? ' selected' : '') . '>' . $l . '</option>';
        }
        return $h . '</select>';
    };
    $num = fn($k) => '<input type="text" inputmode="decimal" class="lab-val" style="width:84px" name="' . $n . '[' . $k . ']" value="' . htmlspecialchars(lab_num($r[$k === 'clow' ? 'critical_low' : ($k === 'chigh' ? 'critical_high' : $k)] ?? null)) . '">';
    $new = empty($r['range_id']);
    $h = '<tr' . ($new ? ' style="background:var(--gm-n-25)"' : '') . '>';
    $h .= '<td><input type="hidden" name="' . $n . '[id]" value="' . (int) ($r['range_id'] ?? 0) . '">' . $sel($n . '[sex]', $r['sex'] ?? 'any', ['any' => 'Any', 'male' => 'Male', 'female' => 'Female']) . '</td>';
    $h .= '<td><input type="number" min="0" max="9999" step="1" name="' . $n . '[age_from]" value="' . htmlspecialchars((string) ($r['age_from'] ?? ($new ? '' : 0))) . '" style="width:64px"> ' . $sel($n . '[age_from_unit]', $r['age_from_unit'] ?? 'year', $units) . '</td>';
    $h .= '<td><input type="number" min="0" max="9999" step="1" name="' . $n . '[age_to]" value="' . htmlspecialchars((string) ($r['age_to'] ?? '')) . '" style="width:64px" placeholder="no limit"> ' . $sel($n . '[age_to_unit]', $r['age_to_unit'] ?? 'year', $units) . '</td>';
    $h .= '<td>' . $num('low') . '</td><td>' . $num('high') . '</td><td>' . $num('clow') . '</td><td>' . $num('chigh') . '</td>';
    $h .= '<td style="text-align:center">' . ($new ? '<span class="lab-muted" style="font-size:12px;font-weight:500">new</span>' : '<label class="lab-toggle" style="font-size:12px;font-weight:500"><input type="checkbox" name="' . $n . '[remove]" value="1"> remove</label>') . '</td>';
    return $h . '</tr>';
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Normal ranges - <?php echo htmlspecialchars($param['name']); ?> - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
    <link rel="stylesheet" href="../assets/css/lab-results.css?v=<?= @filemtime(__DIR__ . '/../assets/css/lab-results.css') ?>">
</head>

<body>
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content lab-wrap">
            <header class="page-header">
                <div>
                    <h1>Normal ranges — <?php echo htmlspecialchars($param['name']); ?></h1>
                    <p class="page-subtitle">Admin › Lab Tests › <?php echo htmlspecialchars($param['test_name']); ?><?php echo $param['unit'] ? ' · unit ' . htmlspecialchars($param['unit']) : ''; ?></p>
                </div>
                <div class="header-actions"><a class="lab-btn" href="lab-test-edit.php?id=<?php echo (int) $param['lab_test_id']; ?>">Back to <?php echo htmlspecialchars($param['test_name']); ?></a></div>
            </header>

            <?php if ($flash): ?>
                <div class="lab-flash <?php echo $flash['type'] === 'success' ? 'ok' : 'err'; ?>"><?php echo nl2br(htmlspecialchars($flash['message'])); ?></div>
            <?php endif; ?>

            <form method="POST" action="lab-tests-actions.php" class="lab-card">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="save_ranges">
                <input type="hidden" name="parameter_id" value="<?php echo $paramId; ?>">
                <p class="lab-hint">The form picks the row that matches the patient's sex and age (the patient's sex before "Any"). Age "to" is not included — e.g. 6 years to 12 years covers a child from their 6th birthday until the day before their 12th. Leave Low or High blank for "&lt; High" or "&gt; Low". A value below <b>critical low</b> / above <b>critical high</b> alerts the doctor at once. Ranges should come from the hospital's own laboratory (they depend on the machine and reagents).</p>
                <div class="lab-table-scroll">
                    <table>
                        <thead>
                            <tr>
                                <th>Sex</th>
                                <th>Age from</th>
                                <th>Age to</th>
                                <th>Low</th>
                                <th>High</th>
                                <th>Critical low</th>
                                <th>Critical high</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($ranges as $i => $r) echo lab_range_row($r, $i, $units); ?>
                            <?php echo lab_range_row([], count($ranges), $units); ?>
                        </tbody>
                    </table>
                </div>
                <div class="lab-row end" style="margin-top:12px;"><button type="submit" class="lab-btn primary">Save ranges</button></div>
                <p class="lab-legend">Changing a range never changes results that were already saved — each result keeps the range it was checked against.</p>
            </form>
        </main>
    </div>
</body>

</html>
<?php
// pharmacist/medicine-catalog.php
// 2026-10-14 (057_expiry_from_box.sql): "Shelf life" tab - each medicine's
// shelf life (months, from its label / package insert) and product code
// (GTIN, the number under the box's barcode). The Storage Inspector's
// scanner finds the medicine by its product code, and an expiry further away
// than the shelf life can't be sent to you (usually a wrong scan or pick).
// Pre-filled by dosage form (tablets / capsules 36, the rest 24).


require_once '../includes/auth_guard.php';
require_role('pharmacist');
require_once '../config/db.php';
require_once '../includes/csrf.php';
require_once '../includes/unit_label.php'; // 'PCS' shown as 'pcs' (2026-12-06)

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$sourceLabels = [
    'maip' => 'MAIP',
    'philhealth' => 'PhilHealth',
    'pho' => 'PHO',
    'purchase_order' => 'Purchase Order',
    'donated' => 'Donated',
];

// One row per batch (medicine + brand + expiry + remaining count), matching
// the layout of the physical INVENTORY STOCKS sheet: rows are grouped by
// medicine and tinted by funding source instead of showing a single
// aggregated stock figure per medicine.
//
// CATEGORY RETIRED: the pharmacy only manages medicine stock (no
// equipment/supplies in the real inventory), and clinical category
// (Antibiotic/Analgesic/etc.) was never functionally used beyond that
// equipment/supplies exclusion — see the migration removing
// medicine_categories / medicine_names.category. Unit is still tracked
// (medicine_units untouched), so the unit Legacy flag below still applies.
$batches = [];
$result = $conn->query(
    "SELECT im.medicine_id, im.name, im.strength, im.unit, im.barcode,
            mn.name AS generic_name, mu.unit_id,
            mb.batch_id, mb.source, mb.brand, mb.expiry_date, mb.units_remaining,
            mb.unit_price, mb.selling_price
     FROM medicine_batches mb
     JOIN inventory_medicines im ON im.medicine_id = mb.medicine_id
     JOIN medicine_names mn ON mn.generic_id = im.generic_id
     LEFT JOIN medicine_units mu ON LOWER(mu.name) = LOWER(im.unit)
     ORDER BY mn.name ASC, im.strength ASC, mb.expiry_date ASC"
);
if ($result) {
    $batches = $result->fetch_all(MYSQLI_ASSOC);
}

// Prescription classification (2026-10-01, 047_prescription_reseta.sql):
// which medicines legally need a prescription (Rx) - only those get the Rx
// symbol on the reseta. Pre-filled from the FDA Rx / OTC classes; the
// pharmacist confirms or changes each one here.
$rxMedicines = $conn->query(
    "SELECT medicine_id, name, unit, requires_rx, rx_note FROM inventory_medicines ORDER BY (rx_note IS NULL OR rx_note NOT LIKE 'To confirm%'), name ASC"
)->fetch_all(MYSQLI_ASSOC);
$rxCounts = ['rx' => 0, 'otc' => 0, 'confirm' => 0];
foreach ($rxMedicines as $m) {
    $rxCounts[(int) $m['requires_rx'] === 1 ? 'rx' : 'otc']++;
    if ($m['rx_note'] !== null && strpos($m['rx_note'], 'To confirm') === 0) {
        $rxCounts['confirm']++;
    }
}


// Packaging moved to the Storage Inspector (2026-10-10): staff/packaging.php.

// Shelf life + product code (2026-10-14).
$shelfMedicines = $conn->query(
    "SELECT medicine_id, name, unit, shelf_life_months, barcode FROM inventory_medicines ORDER BY name ASC"
)->fetch_all(MYSQLI_ASSOC);
$noCode = count(array_filter($shelfMedicines, fn($m) => (string) $m['barcode'] === ''));

// Link barcodes / Import barcodes (2026-12-09, assets/js/barcode-link.js):
// every medicine for the picker, and the "No barcode yet" filter on the
// Medicines list (counted per medicine, not per batch row).
$bcMedicines = array_map(fn($m) => [
    'id' => (int) $m['medicine_id'],
    'name' => $m['name'],
    'unit' => unit_label($m['unit']),
    'code' => (string) $m['barcode'],
], $shelfMedicines);
$listNoCode = count(array_unique(array_map(
    fn($b) => (int) $b['medicine_id'],
    array_filter($batches, fn($b) => (string) $b['barcode'] === '')
)));

$units = [];
$unitResult = $conn->query("SELECT unit_id, name FROM medicine_units ORDER BY name ASC");
if ($unitResult) {
    $units = $unitResult->fetch_all(MYSQLI_ASSOC);
}

$current_page = 'medicine-catalog';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo gm_favicon_tag(); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Medicine Catalog - GabayMed</title>
    <link rel="stylesheet" href="../assets/css/doctor-dashboard.css">
    <link rel="stylesheet" href="../assets/css/admin-dashboard.css">
    <link rel="stylesheet" href="../assets/css/medicine-catalog.css">
    <link rel="stylesheet" href="../assets/css/admin-list.css"><!-- page buttons (.al-pagination), 2026-10-16 -->
    <!-- The Storage Inspector's scanner styles (Scan box, Read / Couldn't read line, camera), 2026-12-09 -->
    <link rel="stylesheet" href="../assets/css/inspector.css?v=<?= @filemtime(__DIR__ . '/../assets/css/inspector.css') ?>">
    <style>
        /* Link barcodes / Import barcodes (2026-12-09) */
        .mc-head-acts {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            align-items: center;
        }

        .mc-head-acts .btn[aria-pressed='true'] {
            box-shadow: inset 0 0 0 2px var(--teal);
        }

        .bc-card {
            margin-bottom: 18px;
        }

        .bc-card[hidden] {
            display: none !important;
        }

        .bc-body {
            padding: 0 20px 18px;
        }

        .bc-card .exp-scanbar {
            margin-bottom: 10px;
        }

        .exp-toast.info {
            background: var(--gm-n-75);
            color: var(--gm-n-800);
        }

        .bc-unlink {
            margin-left: 6px;
            vertical-align: middle;
        }

        .bc-hint {
            font-size: 13px;
            color: var(--text-muted);
        }

        .bc-pick {
            border: 2px solid var(--gm-amber-400);
            background: var(--gm-n-25);
            border-radius: 12px;
            padding: 12px 14px;
            margin: 0 0 14px;
        }

        .bc-pick[hidden] {
            display: none;
        }

        .bc-pick p {
            margin: 0 0 8px;
            font-size: 14px;
        }

        .bc-pick-row {
            display: flex;
            gap: 8px;
        }

        .bc-pick-row input {
            flex: 1;
            min-width: 0;
            height: 40px;
            border: 1px solid var(--gm-amber-400);
            border-radius: 9px;
            padding: 0 12px;
            font: inherit;
            font-size: 14.5px;
        }

        .bc-pick-list {
            list-style: none;
            margin: 6px 0 0;
            padding: 0;
            max-height: 300px;
            overflow: auto;
        }

        .bc-pick-list li {
            padding: 8px 10px;
            border-radius: 8px;
            cursor: pointer;
            font-size: 14px;
            display: flex;
            flex-wrap: wrap;
            gap: 2px 8px;
            align-items: baseline;
        }

        .bc-pick-list li.bc-active {
            background: var(--gm-green-50);
            outline: 2px solid var(--gm-sage);
        }

        .bc-pick-list li.bc-blocked {
            cursor: not-allowed;
            color: var(--gm-n-600);
        }

        .bc-pick-list li.bc-none {
            cursor: default;
            color: var(--text-muted);
        }

        .bc-opt-name {
            font-weight: 600;
        }

        .bc-opt-meta {
            font-size: 12.5px;
            color: var(--text-muted);
            font-weight: 500;
        }

        .bc-opt-has {
            font-size: 12.5px;
            font-weight: 600;
            color: var(--gm-amber-700);
            background: var(--gm-amber-50);
            border-radius: 999px;
            padding: 0 8px;
        }

        .bc-err {
            color: var(--gm-red-700);
            font-size: 14px;
            font-weight: 600;
            margin: 8px 0 0;
        }

        .bc-err[hidden] {
            display: none;
        }

        .bc-session h3 {
            font-size: 15px;
            margin: 4px 0 8px;
        }

        .bc-session table td,
        .bc-session table th {
            padding: 7px 10px;
        }

        .bc-session tr.bc-undone td {
            color: var(--text-muted);
            text-decoration: line-through;
        }

        .bc-session tr.bc-undone td:last-child {
            text-decoration: none;
        }

        .bc-undone-tag {
            font-size: 12.5px;
            font-weight: 600;
            color: var(--text-muted);
        }

        .bc-left {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            align-items: center;
            font-size: 14px;
            margin: 12px 0 0;
        }

        .bc-import-form {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            align-items: center;
            margin-bottom: 12px;
        }

        .bc-sum {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            margin: 6px 0 10px;
        }

        .bc-sum .insp-pill {
            font-size: 12.5px;
            padding: 3px 10px;
            font-weight: 500;
        }

        .bc-prev-wrap {
            max-height: 420px;
            overflow: auto;
            border: 1px solid var(--border);
            border-radius: 10px;
        }

        .bc-prev td,
        .bc-prev th {
            padding: 7px 10px;
            font-size: 13.5px;
            vertical-align: top;
        }

        .bc-why {
            display: block;
            font-size: 12.5px;
            color: var(--text-muted);
            margin-top: 2px;
            font-weight: 500;
        }

        .bc-apply-row {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            align-items: center;
            margin-top: 12px;
        }

        .bc-done {
            background: var(--gm-green-50);
            color: var(--gm-green-900);
            border-radius: 10px;
            padding: 10px 12px;
            font-size: 14px;
        }

        .bc-wait {
            font-size: 14px;
            color: var(--gm-primary-800);
        }

        .bc-prev td,
        .bc-prev th,
        .bc-session td,
        .bc-session th {
            text-align: left !important;
        }

        /* Phones: the Scan / search boxes get a line of their own. */
        @media (max-width: 640px) {
            .bc-card .exp-scanbar .exp-ico {
                display: none;
            }

            .bc-card .exp-scan-row,
            .bc-pick-row {
                flex-wrap: wrap;
            }

            .bc-card .exp-scan-row input,
            .bc-pick-row input {
                flex: 1 1 100%;
            }

            .bc-card .card-header {
                flex-wrap: wrap;
                gap: 10px;
            }
        }

        .mc-legend-item.mc-nocode[aria-pressed='true'] {
            background: var(--gm-amber-50);
            border-color: var(--gm-amber-400);
            color: var(--gm-amber-700);
        }
    </style>
    <style>
        /* Prescription classification (2026-10-01) */
        .rx-class-bar {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            align-items: center;
            padding: 14px 20px;
        }

        .rx-class-bar input[type=search],
        .rx-class-bar input[data-search-box] {
            flex: 1 1 240px;
            max-width: 360px;
            height: 38px;
            padding: 0 12px;
            border: 1px solid var(--border);
            border-radius: 10px;
            font: inherit;
        }

        .rx-class-filter {
            display: inline-flex;
            border: 1px solid var(--border);
            border-radius: 10px;
            overflow: hidden;
        }

        .rx-class-filter button {
            padding: 8px 12px;
            border: 0;
            background: var(--gm-white);
            font: inherit;
            font-size: 13px;
            font-weight: 600;
            color: var(--text-secondary);
            cursor: pointer;
        }

        .rx-class-filter button+button {
            border-left: 1px solid var(--border);
        }

        .rx-class-filter button.active {
            background: var(--teal);
            color: var(--gm-white);
        }

        .rx-class-wrap {
            max-height: 520px;
            overflow: auto;
            padding: 0 20px 16px;
        }

        .rx-toggle {
            display: inline-flex;
            border: 1px solid var(--border);
            border-radius: 999px;
            overflow: hidden;
        }

        .rx-toggle button {
            padding: 5px 12px;
            border: 0;
            background: var(--gm-white);
            font: inherit;
            font-size: 12.5px;
            font-weight: 700;
            color: var(--text-muted);
            cursor: pointer;
        }

        .rx-toggle button.on[data-set='1'] {
            background: var(--gm-red-50);
            color: var(--gm-red-700);
        }

        .rx-toggle button.on[data-set='0'] {
            background: var(--gm-green-50);
            color: var(--gm-green-900);
        }

        #rxClassTable td.rx-note {
            font-size: 14px; /* was 12px - body text min 14px (WCAG, 2026-12-06) */
            color: var(--text-muted);
        }

        #rxClassTable tr[data-confirm='1'] td.rx-note {
            color: var(--gm-amber-700);
            font-weight: 600;
        }
    </style>
    <style>
        /* Tabs (2026-10-06) */
        .mc-tabs {
            display: flex;
            flex-wrap: wrap;
            gap: 4px;
            margin: 0 0 18px;
            border-bottom: 1px solid var(--border);
        }

        .mc-tabs button {
            position: relative;
            padding: 10px 16px;
            border: 0;
            background: none;
            font: inherit;
            font-size: 14px;
            font-weight: 600;
            color: var(--text-secondary);
            cursor: pointer;
            border-bottom: 2px solid transparent;
            margin-bottom: -1px;
        }

        .mc-tabs button:hover {
            color: var(--text-primary);
        }

        .mc-tabs button.active {
            color: var(--teal-text, var(--gm-primary-600));
            border-bottom-color: var(--teal);
        }

        .mc-tab-count {
            display: inline-block;
            min-width: 20px;
            padding: 0 6px;
            margin-left: 4px;
            border-radius: 999px;
            background: var(--gm-amber-50);
            color: var(--gm-amber-700);
            font-size:12px;
            line-height: 18px;
            text-align: center;
            font-weight: 500;
        }

        .mc-tab-panel[hidden] {
            display: none !important;
        }

        .mc-units-panel {
            margin-top: 20px;
            max-width: 520px;
        }

        /* Shelf life (2026-10-14) */
        #shelfTable input {
            height: 34px;
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 0 9px;
            font: inherit;
            font-size: 14px; /* was 13px - body text min 14px (WCAG, 2026-12-06) */
        }

        #shelfTable .shelf-months {
            width: 74px;
        }

        #shelfTable .shelf-code {
            width: 170px;
            font-variant-numeric: tabular-nums;
        }

        #shelfTable .shelf-cell {
            white-space: nowrap;
            color: var(--text-muted);
            font-size: 13px;
        }

        #shelfTable .shelf-state {
            font-size: 12px;
            font-weight: 600;
            min-width: 70px;
        }

        #shelfTable .shelf-state.ok {
            color: var(--gm-green-700);
        }

        #shelfTable .shelf-state.bad {
            color: var(--gm-red-700);
        }

        .shelf-note {
            font-size: 12.5px;
            color: var(--text-muted);
            margin: 0;
            padding: 0 20px 16px;
            font-weight: 500;
        }
    </style>
</head>

<body>
    <input type="hidden" id="mcCsrfToken" value="<?php echo htmlspecialchars($csrfToken); ?>">
    <div class="app-shell">
        <?php include 'includes/sidebar.php'; ?>
        <main class="main-content">
            <header class="page-header">
                <div>
                    <h1>Medicine Catalog</h1>
                    <p class="page-subtitle">Browse current stock.</p>
                </div>
                <!-- Barcodes (2026-12-09, assets/js/barcode-link.js) -->
                <div class="mc-head-acts">
                    <button type="button" class="btn btn-primary" id="bcLinkBtn" aria-pressed="false" aria-controls="bcLinkCard">Link barcodes</button>
                    <button type="button" class="btn btn-secondary" id="bcImportBtn" aria-pressed="false" aria-controls="bcImportCard">Import barcodes (Excel/CSV)</button>
                </div>
            </header>

            <!-- Link barcodes (2026-12-09): scan each box, pick its medicine once.
                 The Storage Inspector's scanner then finds it by itself. -->
            <section class="card bc-card" id="bcLinkCard" hidden aria-labelledby="bcLinkTitle">
                <div class="card-header">
                    <div>
                        <h2 id="bcLinkTitle">Link barcodes</h2>
                        <span class="card-subtitle">Scan each box with the USB scanner (or <b>Use camera</b>, or type the number under the barcode). A barcode the catalog doesn't know yet opens the medicine search: type 2 or more letters, pick the medicine, press Enter. Boxes the Storage Inspector scans are then found by themselves.</span>
                    </div>
                    <button type="button" class="btn btn-secondary btn-sm" data-bc-done>Done</button>
                </div>
                <div class="bc-body">
                    <div class="exp-scanbar">
                        <span class="exp-ico" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                                <path d="M3 7V5a2 2 0 0 1 2-2h2M17 3h2a2 2 0 0 1 2 2v2M21 17v2a2 2 0 0 1-2 2h-2M7 21H5a2 2 0 0 1-2-2v-2" />
                                <path d="M7 8v8M10 8v8M13 8v8M16 8v8" />
                            </svg></span>
                        <div class="exp-scan-main">
                            <b>Scan a box</b><small>One box per medicine is enough. A 2D code works too (its product code is used).</small>
                            <form class="exp-scan-row" id="bcScanForm" method="post" action="#" novalidate data-no-validate autocomplete="off" role="search" aria-label="Scan or type a barcode"><input type="text" id="bcScan" name="scan" inputmode="numeric" enterkeyhint="go" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false" placeholder="Scan here… or type the number under the barcode" aria-label="Scan a box, or type the number under the barcode"><button type="submit" class="btn btn-primary" id="bcAdd">Add</button><button type="button" class="btn btn-secondary" id="bcCam">Use camera</button></form>
                        </div>
                    </div>
                    <div id="bcMsg" class="exp-toast" hidden aria-live="polite"></div>
                    <div class="bc-pick" id="bcPick" hidden>
                        <p id="bcPickHead"></p>
                        <div class="bc-pick-row">
                            <input type="search" id="bcPickSearch" role="combobox" aria-expanded="true" aria-controls="bcPickList" aria-autocomplete="list" autocomplete="off" placeholder="Medicine name or catalog ID…" aria-label="Find the medicine for this barcode">
                            <button type="button" class="btn btn-secondary" data-bc-cancel>Cancel</button>
                        </div>
                        <ul class="bc-pick-list" id="bcPickList" role="listbox" aria-label="Medicines"></ul>
                        <p class="bc-err" id="bcPickErr" role="alert" hidden></p>
                    </div>
                    <div class="bc-session">
                        <h3>Linked this session: <span id="bcSessionCount">0</span></h3>
                        <table class="data-table" id="bcSession">
                            <thead>
                                <tr>
                                    <th>Medicine</th>
                                    <th>Barcode</th>
                                    <th>Time</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody></tbody>
                        </table>
                        <p class="bc-hint" id="bcSessionEmpty">Nothing linked yet.</p>
                    </div>
                    <p class="bc-left"><span><b id="bcLeft"><?php echo $noCode; ?></b> of <?php echo count($shelfMedicines); ?> catalog medicines have no barcode yet.</span>
                        <button type="button" class="btn btn-secondary btn-sm" id="bcShowLeft">Show them in the list</button>
                    </p>
                </div>
            </section>

            <!-- Import barcodes (2026-12-09): preview first, then only the valid rows are linked. -->
            <section class="card bc-card" id="bcImportCard" hidden aria-labelledby="bcImportTitle">
                <div class="card-header">
                    <div>
                        <h2 id="bcImportTitle">Import barcodes (Excel/CSV)</h2>
                        <span class="card-subtitle">Columns: <b>Catalog ID</b> or <b>Medicine name</b>, and <b>Barcode</b>. Nothing changes until you check the preview and press <b>Link</b>. In Excel, keep the Barcode column as <b>Text</b> (the template already is), or long numbers turn into 4.80652E+12.</span>
                    </div>
                    <button type="button" class="btn btn-secondary btn-sm" data-bc-done>Done</button>
                </div>
                <div class="bc-body">
                    <form class="bc-import-form" id="bcImportForm" novalidate data-no-validate>
                        <input type="file" id="bcFile" name="import_file" accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv" aria-label="Excel or CSV file">
                        <button type="submit" class="btn btn-primary">Preview</button>
                        <a class="btn btn-secondary" href="medicine-catalog-action.php?action=barcode_template" download>Download template (.xlsx)</a>
                    </form>
                    <div id="bcImportOut" aria-live="polite"></div>
                </div>
            </section>

            <!-- Tabs (2026-10-06): one part of the catalog at a time; the page
                 remembers the tab in the address (#rx), so a refresh or
                 a save keeps you where you were. Packaging moved to the
                 Storage Inspector portal (2026-10-10, staff/packaging.php);
                 Units has its own tab. -->
            <nav class="mc-tabs" role="tablist" aria-label="Medicine Catalog">
                <button type="button" role="tab" data-tab="medicines" class="active">Medicines</button>
                <button type="button" role="tab" data-tab="rx">Rx / OTC</button>
                <button type="button" role="tab" data-tab="shelf">Shelf life</button>
                <button type="button" role="tab" data-tab="units">Units</button>
            </nav>

            <section class="card mc-tab-panel" data-panel="medicines">
                <div class="mc-toolbar">
                    <div>
                        <h2>All Medicines</h2>
                        <!-- Paged 25 at a time (2026-10-16, assets/js/table-pager.js) - this
                             used to print all <?php echo count($batches); ?> batches on one page. -->
                        <span class="card-subtitle" id="mcInfo"><?php echo count($batches); ?> batch<?php echo count($batches) === 1 ? '' : 'es'; ?></span>
                    </div>
                    <input aria-label="Search medicine, brand, or ID" class="mc-search" id="medicineCatalogSearch" type="text" data-search-box placeholder="Search medicine, brand, or ID">
                </div>
                <div class="mc-legend" id="medicineCatalogSourceFilter">
                    <button type="button" class="mc-legend-item mc-legend-item-all active" data-source="all">All Sources</button>
                    <?php foreach ($sourceLabels as $sourceKey => $sourceLabel): ?>
                        <button type="button" class="mc-legend-item" data-source="<?php echo htmlspecialchars($sourceKey); ?>"><span class="mc-legend-swatch mc-source-<?php echo htmlspecialchars($sourceKey); ?>"></span><?php echo htmlspecialchars($sourceLabel); ?></button>
                    <?php endforeach; ?>
                    <!-- 2026-12-09: what's left to link (Link barcodes); combines with the source filter. -->
                    <button type="button" class="mc-legend-item mc-nocode" id="mcNoCodeBtn" aria-pressed="false" title="Medicines in this list with no barcode linked yet"><span>No barcode yet (<b id="mcNoCodeCount"><?php echo $listNoCode; ?></b>)</span></button>
                </div>
                <?php if (empty($batches)): ?>
                    <div class="empty-state">
                        <p>No medicines in the catalog yet.</p>
                    </div>
                <?php else: ?>
                    <div class="table-wrap">
                        <table class="data-table" id="medicineCatalogTable">
                            <thead>
                                <tr>
                                    <th>Medicine ID</th>
                                    <th>Medicine Name</th>
                                    <th>Brand</th>
                                    <th>Unit</th>
                                    <th>Expiration Date</th>
                                    <th>Unit Price</th>
                                    <th>Selling Price</th>
                                    <th>Final Count</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($batches as $batch): ?>
                                    <tr class="mc-row-<?php echo htmlspecialchars($batch['source']); ?>" data-mid="<?php echo (int) $batch['medicine_id']; ?>" data-code="<?php echo (string) $batch['barcode'] === '' ? '0' : '1'; ?>">
                                        <td><span class="mc-medicine-id"><?php echo 'MED-' . str_pad((string) $batch['medicine_id'], 4, '0', STR_PAD_LEFT); ?></span></td>
                                        <td><strong><?php echo htmlspecialchars($batch['name']); ?></strong><?php if ($batch['generic_name'] !== $batch['name']): ?><span class="mc-muted"><?php echo htmlspecialchars($batch['generic_name']); ?></span><?php endif; ?></td>
                                        <td><?php echo htmlspecialchars($batch['brand'] ?: '—'); ?></td>
                                        <td><?php echo htmlspecialchars(unit_label($batch['unit'])); ?><?php if (!$batch['unit_id']): ?><span class="mc-legacy-flag">Legacy</span><?php endif; ?></td>
                                        <td><?php echo $batch['expiry_date'] ? htmlspecialchars(date('M j, Y', strtotime($batch['expiry_date']))) : '—'; ?></td>
                                        <td><?php echo $batch['unit_price'] !== null ? '₱' . number_format((float) $batch['unit_price'], 2) : '—'; ?></td>
                                        <td><?php echo $batch['selling_price'] !== null ? '₱' . number_format((float) $batch['selling_price'], 2) : '—'; ?></td>
                                        <td><?php echo number_format((int) $batch['units_remaining']); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <nav class="al-pagination" id="mcPages" aria-label="Pages"></nav>
                <?php endif; ?>
            </section>
            <!-- Prescription classification (2026-10-01). -->
            <section class="card mc-tab-panel" id="rxClassCard" data-panel="rx" hidden>
                <div class="card-header">
                    <div>
                        <h2>Prescription Classification</h2>
                        <span class="card-subtitle">&#8478; = needs a doctor's prescription &mdash; only these get the &#8478; symbol on the reseta. Pre-filled from the FDA's Rx / OTC classes; please confirm the ones marked "To confirm".</span>
                    </div>
                </div>
                <div class="rx-class-bar">
                    <input type="text" data-search-box id="rxClassSearch" placeholder="Search medicine..." aria-label="Search medicine">
                    <div class="rx-class-filter" role="group" aria-label="Show">
                        <button type="button" class="active" data-show="all">All (<?php echo count($rxMedicines); ?>)</button>
                        <button type="button" data-show="confirm">To confirm (<span id="rxConfirmCount"><?php echo $rxCounts['confirm']; ?></span>)</button>
                        <button type="button" data-show="rx">&#8478; Rx (<span id="rxRxCount"><?php echo $rxCounts['rx']; ?></span>)</button>
                        <button type="button" data-show="otc">OTC (<span id="rxOtcCount"><?php echo $rxCounts['otc']; ?></span>)</button>
                    </div>
                </div>
                <div class="rx-class-wrap">
                    <table class="data-table" id="rxClassTable">
                        <thead>
                            <tr>
                                <th>Medicine</th>
                                <th>Unit</th>
                                <th>Classification</th>
                                <th>Note</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rxMedicines as $m):
                                $isRx = (int) $m['requires_rx'] === 1;
                                $toConfirm = $m['rx_note'] !== null && strpos($m['rx_note'], 'To confirm') === 0;
                            ?>
                                <tr data-id="<?php echo (int) $m['medicine_id']; ?>" data-rx="<?php echo $isRx ? '1' : '0'; ?>" data-confirm="<?php echo $toConfirm ? '1' : '0'; ?>">
                                    <td><?php echo htmlspecialchars($m['name']); ?></td>
                                    <td><?php echo htmlspecialchars(unit_label($m['unit'])); ?></td>
                                    <td>
                                        <div class="rx-toggle" role="group" aria-label="Classification">
                                            <button type="button" data-set="1" class="<?php echo $isRx ? 'on' : ''; ?>">&#8478; Rx</button>
                                            <button type="button" data-set="0" class="<?php echo $isRx ? '' : 'on'; ?>">OTC</button>
                                        </div>
                                    </td>
                                    <td class="rx-note"><?php echo $m['rx_note'] !== null ? htmlspecialchars($m['rx_note']) : ''; ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Shelf life + product code (2026-10-14, 057_expiry_from_box.sql). -->
            <section class="card mc-tab-panel" id="shelfCard" data-panel="shelf" hidden>
                <div class="card-header">
                    <div>
                        <h2>Shelf life &amp; product code</h2>
                        <span class="card-subtitle">Used when the Storage Inspector scans boxes. <b>Shelf life</b> (from the label or package insert) checks each expiry: one further away than the shelf life can't be sent to you, as it is usually a wrong scan or pick. <b>Product code</b> (GTIN, the number under the barcode) lets a scan find the medicine &mdash; it is filled in the first time a box is scanned. Changes save by themselves.</span>
                    </div>
                </div>
                <div class="rx-class-bar">
                    <input type="text" data-search-box id="shelfSearch" placeholder="Search medicine or product code..." aria-label="Search medicine">
                    <div class="rx-class-filter" role="group" aria-label="Show">
                        <button type="button" class="active" data-show="all">All (<?php echo count($shelfMedicines); ?>)</button>
                        <button type="button" data-show="nocode">No product code (<span id="shelfNoCode"><?php echo $noCode; ?></span>)</button>
                    </div>
                </div>
                <div class="rx-class-wrap">
                    <table class="data-table" id="shelfTable">
                        <thead>
                            <tr>
                                <th>Medicine</th>
                                <th>Unit</th>
                                <th>Shelf life</th>
                                <th>Product code (GTIN)</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($shelfMedicines as $m): ?>
                                <tr data-id="<?php echo (int) $m['medicine_id']; ?>" data-code="<?php echo (string) $m['barcode'] === '' ? '0' : '1'; ?>">
                                    <td><?php echo htmlspecialchars($m['name']); ?></td>
                                    <td><?php echo htmlspecialchars(unit_label($m['unit'])); ?></td>
                                    <td class="shelf-cell"><input type="number" class="shelf-months" min="1" max="120" step="1" value="<?php echo $m['shelf_life_months'] !== null ? (int) $m['shelf_life_months'] : ''; ?>" aria-label="Shelf life in months"> months</td>
                                    <td><input type="text" class="shelf-code" inputmode="numeric" maxlength="14" placeholder="scanned on first box" value="<?php echo htmlspecialchars((string) $m['barcode']); ?>" aria-label="Product code"></td>
                                    <td class="shelf-state"></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="shelf-note">Pre-filled by dosage form until set from the label: tablets / capsules 36 months; syrups, suspensions, injections, drops, creams and ointments 24 months. A 2D scanner can type the product code here too: click the box and scan.</p>
            </section>

            <!-- Units (moved from the Manage Units pop-up, 2026-10-06): the list
                 the Unit of new medicines is chosen from. -->
            <section class="mc-tab-panel mc-units-panel" data-panel="units" hidden>
                <div class="card mc-reference-card" id="unitsCard">
                    <div class="card-header">
                        <div>
                            <h2>Units</h2><span class="card-subtitle">Controlled list for new medicines</span>
                        </div>
                    </div>
                    <form class="mc-reference-form" data-reference-form>
                        <input type="hidden" name="action" value="add_unit">
                        <input aria-label="New unit name" name="name" maxlength="30" placeholder="Add unit" required>
                        <button class="btn btn-secondary btn-sm" type="submit">Add</button>
                    </form>
                    <ul class="mc-reference-list">
                        <?php foreach ($units as $unit): ?>
                            <li><span><?php echo htmlspecialchars(unit_label($unit['name'])); ?></span><button class="mc-remove-reference" type="button" data-action="remove_unit" data-id="<?php echo (int) $unit['unit_id']; ?>" aria-label="Remove unit">&times;</button></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </section>


        </main>
    </div>

    <script src="../assets/js/table-pager.js"></script>
    <!-- Link barcodes / Import barcodes (2026-12-09): the Storage Inspector's scanner, local files only. -->
    <script type="application/json" id="bcData"><?php echo json_encode(['csrf' => $csrfToken, 'medicines' => $bcMedicines], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?></script>
    <script src="../assets/js/html5-qrcode.min.js"></script>
    <script src="../assets/js/expiry-scan.js?v=<?= @filemtime(__DIR__ . '/../assets/js/expiry-scan.js') ?>"></script>
    <script src="../assets/js/barcode-link.js?v=<?= @filemtime(__DIR__ . '/../assets/js/barcode-link.js') ?>"></script>
    <script>
        (function() {
            'use strict';
            const csrfToken = document.getElementById('mcCsrfToken').value;

            // ---- Tabs (2026-10-06) ----
            const tabButtons = document.querySelectorAll('.mc-tabs [data-tab]');
            const tabPanels = document.querySelectorAll('.mc-tab-panel');

            function showTab(name) {
                if (!document.querySelector('.mc-tabs [data-tab="' + name + '"]')) name = 'medicines';
                tabButtons.forEach(function(b) {
                    const on = b.dataset.tab === name;
                    b.classList.toggle('active', on);
                    b.setAttribute('aria-selected', on ? 'true' : 'false');
                });
                tabPanels.forEach(function(p) {
                    p.hidden = p.dataset.panel !== name;
                });
                if (location.hash.slice(1) !== name) history.replaceState(null, '', '#' + name);
            }
            tabButtons.forEach(function(b) {
                b.addEventListener('click', function() {
                    showTab(b.dataset.tab);
                });
            });
            showTab(location.hash.slice(1) || 'medicines');

            async function postCatalogAction(data) {
                data.append('csrf_token', csrfToken);
                const response = await fetch('medicine-catalog-action.php', {
                    method: 'POST',
                    body: data
                });
                const result = await response.json();
                if (!response.ok || !result.success) {
                    const err = new Error(result.error || 'Could not update the catalog.');
                    err.field = result.field || null;
                    throw err;
                }
                window.location.reload();
            }

            document.querySelectorAll('[data-reference-form]').forEach(function(referenceForm) {
                referenceForm.addEventListener('submit', function(event) {
                    event.preventDefault();
                    postCatalogAction(new FormData(referenceForm)).catch(function(requestError) {
                        // The server named the box: red + message under it (form-validate.js, 2026-12-12).
                        const box = requestError.field && referenceForm.querySelector('[name="' + requestError.field + '"]');
                        if (box && box.name && window.FormValidate && FormValidate.showErrors) {
                            const f = {};
                            f[box.name] = requestError.message;
                            if (FormValidate.showErrors(f)) return;
                        }
                        alert(requestError.message || 'Could not update the catalog.');
                    });
                });
            });

            document.querySelectorAll('.mc-remove-reference').forEach(function(button) {
                button.addEventListener('click', function() {
                    if (!window.confirm('Remove this entry from the controlled list?')) return;
                    const data = new FormData();
                    data.append('action', button.dataset.action);
                    data.append('id', button.dataset.id);
                    postCatalogAction(data).catch(function(requestError) {
                        alert(requestError.message || 'Could not remove that entry.');
                    });
                });
            });

            // ---- Prescription classification (2026-10-01) ----
            (function() {
                const table = document.getElementById('rxClassTable');
                if (!table) return;
                const search = document.getElementById('rxClassSearch');
                const filterButtons = document.querySelectorAll('.rx-class-filter button');
                let show = 'all';

                function apply() {
                    const q = search.value.trim().toLowerCase();
                    table.querySelectorAll('tbody tr').forEach(function(tr) {
                        const okShow = show === 'all' || (show === 'confirm' && tr.dataset.confirm === '1') ||
                            (show === 'rx' && tr.dataset.rx === '1') || (show === 'otc' && tr.dataset.rx === '0');
                        tr.hidden = !(okShow && tr.textContent.toLowerCase().includes(q));
                    });
                }

                function recount() {
                    const rows = Array.from(table.querySelectorAll('tbody tr'));
                    document.getElementById('rxRxCount').textContent = rows.filter(r => r.dataset.rx === '1').length;
                    document.getElementById('rxOtcCount').textContent = rows.filter(r => r.dataset.rx === '0').length;
                    document.getElementById('rxConfirmCount').textContent = rows.filter(r => r.dataset.confirm === '1').length;
                }
                search.addEventListener('input', apply);
                filterButtons.forEach(function(b) {
                    b.addEventListener('click', function() {
                        show = b.dataset.show;
                        filterButtons.forEach(x => x.classList.toggle('active', x === b));
                        apply();
                    });
                });
                table.addEventListener('click', async function(e) {
                    const btn = e.target.closest('.rx-toggle button');
                    if (!btn) return;
                    const tr = btn.closest('tr');
                    const body = new FormData();
                    body.append('action', 'set_rx');
                    body.append('csrf_token', <?php echo json_encode($csrfToken); ?>);
                    body.append('medicine_id', tr.dataset.id);
                    body.append('requires_rx', btn.dataset.set);
                    btn.disabled = true;
                    try {
                        const res = await fetch('medicine-catalog-action.php', {
                            method: 'POST',
                            body: body
                        });
                        const data = await res.json();
                        if (!data.success) throw new Error(data.error || 'Could not save.');
                        tr.dataset.rx = btn.dataset.set;
                        tr.dataset.confirm = '0';
                        tr.querySelectorAll('.rx-toggle button').forEach(b => b.classList.toggle('on', b === btn));
                        tr.querySelector('.rx-note').textContent = data.note || '';
                        recount();
                    } catch (err) {
                        alert(err.message);
                    } finally {
                        btn.disabled = false;
                    }
                });
            })();

            // ---- Shelf life + product code (2026-10-14) ----
            (function() {
                const table = document.getElementById('shelfTable');
                if (!table) return;
                const search = document.getElementById('shelfSearch');
                const filterButtons = document.querySelectorAll('#shelfCard .rx-class-filter button');
                let show = 'all';

                function apply() {
                    const q = search.value.trim().toLowerCase();
                    table.querySelectorAll('tbody tr').forEach(function(tr) {
                        const code = tr.querySelector('.shelf-code').value;
                        const okShow = show === 'all' || (show === 'nocode' && tr.dataset.code === '0');
                        tr.hidden = !(okShow && (tr.cells[0].textContent.toLowerCase().includes(q) || code.includes(q)));
                    });
                }
                search.addEventListener('input', apply);
                filterButtons.forEach(function(b) {
                    b.addEventListener('click', function() {
                        show = b.dataset.show;
                        filterButtons.forEach(x => x.classList.toggle('active', x === b));
                        apply();
                    });
                });
                async function save(tr) {
                    const state = tr.querySelector('.shelf-state');
                    const body = new FormData();
                    body.append('action', 'set_shelf');
                    body.append('csrf_token', csrfToken);
                    body.append('medicine_id', tr.dataset.id);
                    body.append('shelf_life_months', tr.querySelector('.shelf-months').value);
                    body.append('barcode', tr.querySelector('.shelf-code').value);
                    state.className = 'shelf-state';
                    state.textContent = 'Saving…';
                    // Red box + shake on the one the server named (2026-12-12).
                    const boxes = { months: tr.querySelector('.shelf-months'), code: tr.querySelector('.shelf-code') };
                    Object.keys(boxes).forEach(function(k) {
                        boxes[k].classList.remove('is-invalid');
                        boxes[k].removeAttribute('aria-invalid');
                    });
                    try {
                        const res = await fetch('medicine-catalog-action.php', {
                            method: 'POST',
                            body: body
                        });
                        const data = await res.json();
                        if (!data.success) throw Object.assign(new Error(data.error || 'Could not save.'), { field: data.field || null });
                        tr.querySelector('.shelf-code').value = data.barcode || '';
                        tr.dataset.code = data.barcode ? '1' : '0';
                        document.getElementById('shelfNoCode').textContent = table.querySelectorAll('tbody tr[data-code="0"]').length;
                        state.className = 'shelf-state ok';
                        state.textContent = '✓ Saved';
                    } catch (err) {
                        state.className = 'shelf-state bad';
                        state.textContent = err.message;
                        const bad = boxes[err.field];
                        if (bad) {
                            bad.classList.add('is-invalid');
                            bad.setAttribute('aria-invalid', 'true');
                            if (window.FormFeedback) FormFeedback.shake(bad);
                        }
                    }
                }
                table.addEventListener('change', function(e) {
                    if (e.target.matches('.shelf-months, .shelf-code')) save(e.target.closest('tr'));
                });
                // A USB 2D scanner "types" a whole GS1 code + Enter: keep only the product code.
                table.addEventListener('keydown', function(e) {
                    if (e.key !== 'Enter' || !e.target.matches('.shelf-code')) return;
                    e.preventDefault();
                    const v = e.target.value.trim();
                    const m = v.match(/^\(01\)(\d{14})/) || v.match(/^(?:\][A-Za-z]\d)?01(\d{14})/);
                    if (m) e.target.value = m[1].charAt(0) === '0' ? m[1].slice(1) : m[1];
                    e.target.blur();
                });
            })();

            const search = document.getElementById('medicineCatalogSearch');
            const rows = document.querySelectorAll('#medicineCatalogTable tbody tr');
            const sourceButtons = document.querySelectorAll('#medicineCatalogSourceFilter .mc-legend-item[data-source]');
            let activeSource = 'all';
            // "No barcode yet" (2026-12-09): on top of the source filter.
            const noCodeBtn = document.getElementById('mcNoCodeBtn');
            let onlyNoCode = false;
            const pager = tablePager('#medicineCatalogTable tbody', {
                perPage: 25,
                info: '#mcInfo',
                nav: '#mcPages',
                noun: ['batch', 'batches'],
                scrollTo: '#medicineCatalogTable'
            });

            function applyMedicineCatalogFilters() {
                const query = search.value.trim().toLowerCase();
                rows.forEach(function(row) {
                    const matchesSearch = row.textContent.toLowerCase().includes(query);
                    const matchesSource = activeSource === 'all' || row.classList.contains('mc-row-' + activeSource);
                    const matchesCode = !onlyNoCode || row.dataset.code === '0';
                    row.dataset.off = (matchesSearch && matchesSource && matchesCode) ? '' : '1';
                });
                pager.refresh();
            }

            search.addEventListener('input', applyMedicineCatalogFilters);

            function setNoCodeFilter(on) {
                onlyNoCode = on;
                if (noCodeBtn) noCodeBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
                applyMedicineCatalogFilters();
            }
            if (noCodeBtn) noCodeBtn.addEventListener('click', function() {
                setNoCodeFilter(!onlyNoCode);
            });

            // A barcode linked / unlinked / imported (assets/js/barcode-link.js):
            // the Medicines list, its "No barcode yet" count and the Shelf life tab follow.
            document.addEventListener('bc:changed', function(e) {
                const id = String(e.detail.id), code = e.detail.code || '';
                rows.forEach(function(row) {
                    if (row.dataset.mid === id) row.dataset.code = code ? '1' : '0';
                });
                const left = new Set();
                rows.forEach(function(row) {
                    if (row.dataset.code === '0') left.add(row.dataset.mid);
                });
                const count = document.getElementById('mcNoCodeCount');
                if (count) count.textContent = left.size;
                const shelfRow = document.querySelector('#shelfTable tbody tr[data-id="' + id + '"]');
                if (shelfRow) {
                    shelfRow.querySelector('.shelf-code').value = code;
                    shelfRow.dataset.code = code ? '1' : '0';
                    const shelfCount = document.getElementById('shelfNoCode');
                    if (shelfCount) shelfCount.textContent = document.querySelectorAll('#shelfTable tbody tr[data-code="0"]').length;
                }
                if (onlyNoCode) applyMedicineCatalogFilters();
            });
            // "Show them in the list" in Link barcodes.
            document.addEventListener('bc:show-left', function() {
                showTab('medicines');
                setNoCodeFilter(true);
                document.getElementById('medicineCatalogTable').scrollIntoView({
                    behavior: 'smooth',
                    block: 'start'
                });
            });

            sourceButtons.forEach(function(button) {
                button.addEventListener('click', function() {
                    activeSource = button.dataset.source;
                    sourceButtons.forEach(function(b) {
                        b.classList.toggle('active', b === button);
                    });
                    applyMedicineCatalogFilters();
                });
            });
        })();
    </script>
</body>

</html>
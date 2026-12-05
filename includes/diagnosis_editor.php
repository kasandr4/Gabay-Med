<?php
// includes/diagnosis_editor.php
//
// Diagnosis Suggestions editor (2026-10-05) - DOCTORS ONLY (decision
// 2026-10-05): doctor/diagnosis-suggestions.php and its -actions.php, both
// require_role('doctor'). Tables: 049_diagnosis_suggestions.sql.
//
// A doctor who edits changes the suggestions for EVERY doctor, so each save
// records who and when (diagnoses.updated_by / updated_at) and goes to the
// audit trail. "Reviewed" (reviewed_by / reviewed_at) is set only by
// "Save & mark reviewed"; a plain save of a changed diagnosis clears it, so
// an edited list never looks checked when it isn't.
// Diagnoses are switched off (is_active) rather than deleted - past
// consultations keep pointing at them.

require_once __DIR__ . '/audit_log.php';

const DX_ROLES = ['first', 'if_needed', 'alternative', 'avoid'];
const DX_FOR = ['all', 'adult', 'child'];

function dx_person_name(?string $first, ?string $last, ?string $role): string
{
    $name = trim(($first ?? '') . ' ' . ($last ?? ''));
    if ($name === '') {
        return '';
    }
    return ($role === 'doctor' ? 'Dr. ' : '') . $name;
}

/** Everything the editor page needs: diagnoses (with medicines) + catalog. */
function dx_editor_data(mysqli $conn): array
{
    $dx = [];
    $res = $conn->query(
        "SELECT d.*, ub.first_name AS ub_first, ub.last_name AS ub_last, ub.role AS ub_role,
                rb.first_name AS rb_first, rb.last_name AS rb_last, rb.role AS rb_role,
                (SELECT COUNT(*) FROM consultation_diagnoses cd WHERE cd.diagnosis_id = d.diagnosis_id) AS times_used
         FROM diagnoses d
         LEFT JOIN users ub ON ub.user_id = d.updated_by
         LEFT JOIN users rb ON rb.user_id = d.reviewed_by
         ORDER BY d.name ASC"
    );
    while ($res && ($r = $res->fetch_assoc())) {
        $dx[(int) $r['diagnosis_id']] = dx_editor_row($r);
    }
    $res = $conn->query("SELECT diagnosis_id, medicine_id, role, for_whom, note FROM diagnosis_medicines ORDER BY diagnosis_id, sort_order, id");
    while ($res && ($r = $res->fetch_assoc())) {
        $id = (int) $r['diagnosis_id'];
        if (isset($dx[$id])) {
            $dx[$id]['meds'][] = ['id' => (int) $r['medicine_id'], 'role' => $r['role'], 'for' => $r['for_whom'], 'note' => $r['note']];
        }
    }
    // Suggested laboratory tests per diagnosis (050_lab_with_every_outcome.sql).
    $res = $conn->query("SELECT diagnosis_id, lab_test_id, note FROM diagnosis_lab_tests ORDER BY diagnosis_id, sort_order, id");
    while ($res && ($r = $res->fetch_assoc())) {
        $id = (int) $r['diagnosis_id'];
        if (isset($dx[$id])) {
            $dx[$id]['labs'][] = ['id' => (int) $r['lab_test_id'], 'note' => $r['note']];
        }
    }
    $tests = $conn->query("SELECT lab_test_id AS id, test_name AS name FROM lab_tests WHERE is_active = 1 ORDER BY test_name ASC")->fetch_all(MYSQLI_ASSOC);
    foreach ($tests as &$t) {
        $t['id'] = (int) $t['id'];
    }
    unset($t);
    $medicines = $conn->query("SELECT medicine_id AS id, name FROM inventory_medicines ORDER BY name ASC")->fetch_all(MYSQLI_ASSOC);
    foreach ($medicines as &$m) {
        $m['id'] = (int) $m['id'];
    }
    unset($m);
    return ['diagnoses' => array_values($dx), 'medicines' => $medicines, 'tests' => $tests];
}

function dx_editor_row(array $r): array
{
    return [
        'id' => (int) $r['diagnosis_id'],
        'code' => $r['icd10'],
        'name' => $r['name'],
        'terms' => $r['search_terms'],
        'note' => $r['guideline_note'],
        'active' => (int) $r['is_active'] === 1,
        'updated' => $r['updated_at'] ? dx_person_name($r['ub_first'], $r['ub_last'], $r['ub_role']) . ', ' . date('M j, Y g:i A', strtotime($r['updated_at'])) : '',
        'reviewed' => $r['reviewed_at'] ? dx_person_name($r['rb_first'], $r['rb_last'], $r['rb_role']) . ', ' . date('M j, Y', strtotime($r['reviewed_at'])) : '',
        'used' => (int) ($r['times_used'] ?? 0),
        'meds' => [],
        'labs' => [],
    ];
}

/**
 * Create or update one diagnosis with its medicines.
 * $p: {id?, name, code, terms, note, active, meds:[{id, role, for, note}], review}
 * Returns ['ok' => bool, 'error' => string, 'diagnosis' => row].
 */
function dx_editor_save(mysqli $conn, int $userId, string $userRole, array $p): array
{
    $id = (int) ($p['id'] ?? 0);
    $name = trim(preg_replace('/\s+/', ' ', (string) ($p['name'] ?? '')));
    $code = strtoupper(trim((string) ($p['code'] ?? '')));
    $terms = trim(preg_replace('/\s+/', ' ', (string) ($p['terms'] ?? '')));
    $note = trim(preg_replace('/\s+/', ' ', (string) ($p['note'] ?? '')));
    $active = !empty($p['active']) ? 1 : 0;
    $review = !empty($p['review']);

    if ($name === '' || mb_strlen($name) > 150) {
        return ['ok' => false, 'error' => 'Name is required (up to 150 characters).'];
    }
    if ($code !== '' && !preg_match('/^[A-Z][0-9]{2}(\.[0-9A-Z]{1,4})?$/', $code)) {
        return ['ok' => false, 'error' => 'ICD-10 code should look like J20.9 or I10.'];
    }
    if (mb_strlen($terms) > 255 || mb_strlen($note) > 300) {
        return ['ok' => false, 'error' => 'Search terms (255) or guideline note (300 characters) is too long.'];
    }

    $meds = [];
    foreach ((array) ($p['meds'] ?? []) as $m) {
        $medId = (int) ($m['id'] ?? 0);
        $role = (string) ($m['role'] ?? '');
        $for = (string) ($m['for'] ?? 'all');
        if ($medId <= 0 || !in_array($role, DX_ROLES, true) || !in_array($for, DX_FOR, true) || isset($meds[$medId])) {
            continue;
        }
        $meds[$medId] = ['role' => $role, 'for' => $for, 'note' => mb_substr(trim((string) ($m['note'] ?? '')), 0, 150)];
    }
    $labs = [];
    foreach ((array) ($p['labs'] ?? []) as $l) {
        $testId = (int) ($l['id'] ?? 0);
        if ($testId <= 0 || isset($labs[$testId])) {
            continue;
        }
        $labs[$testId] = mb_substr(trim((string) ($l['note'] ?? '')), 0, 150);
    }
    if ($labs) {
        $ids = implode(',', array_map('intval', array_keys($labs)));
        $found = (int) $conn->query("SELECT COUNT(*) FROM lab_tests WHERE lab_test_id IN ($ids)")->fetch_row()[0];
        if ($found !== count($labs)) {
            return ['ok' => false, 'error' => 'One of the laboratory tests is no longer in the list. Please reload the page.'];
        }
    }
    if (count($meds) > 40) {
        return ['ok' => false, 'error' => 'Up to 40 medicines per diagnosis.'];
    }
    if ($meds) {
        $ids = implode(',', array_map('intval', array_keys($meds)));
        $found = (int) $conn->query("SELECT COUNT(*) FROM inventory_medicines WHERE medicine_id IN ($ids)")->fetch_row()[0];
        if ($found !== count($meds)) {
            return ['ok' => false, 'error' => 'One of the medicines is no longer in the catalog. Please reload the page.'];
        }
    }

    $dup = $conn->prepare("SELECT diagnosis_id FROM diagnoses WHERE name = ? AND diagnosis_id <> ?");
    $dup->bind_param('si', $name, $id);
    $dup->execute();
    $taken = $dup->get_result()->fetch_row();
    $dup->close();
    if ($taken) {
        return ['ok' => false, 'error' => 'Another diagnosis already has that name.'];
    }

    $codeValue = $code !== '' ? $code : null;
    $conn->begin_transaction();
    try {
        if ($id > 0) {
            $exists = $conn->prepare("SELECT diagnosis_id FROM diagnoses WHERE diagnosis_id = ? FOR UPDATE");
            $exists->bind_param('i', $id);
            $exists->execute();
            if (!$exists->get_result()->fetch_row()) {
                throw new RuntimeException('That diagnosis no longer exists. Please reload the page.');
            }
            $exists->close();
            $st = $conn->prepare(
                "UPDATE diagnoses SET icd10 = ?, name = ?, search_terms = ?, guideline_note = ?, is_active = ?,
                        updated_by = ?, updated_at = NOW(),
                        reviewed_by = " . ($review ? '?' : 'NULL') . ", reviewed_at = " . ($review ? 'NOW()' : 'NULL') . "
                 WHERE diagnosis_id = ?"
            );
            if ($review) {
                $st->bind_param('ssssiiii', $codeValue, $name, $terms, $note, $active, $userId, $userId, $id);
            } else {
                $st->bind_param('ssssiii', $codeValue, $name, $terms, $note, $active, $userId, $id);
            }
            $st->execute();
            $st->close();
            $del = $conn->prepare("DELETE FROM diagnosis_medicines WHERE diagnosis_id = ?");
            $del->bind_param('i', $id);
            $del->execute();
            $del->close();
            $del = $conn->prepare("DELETE FROM diagnosis_lab_tests WHERE diagnosis_id = ?");
            $del->bind_param('i', $id);
            $del->execute();
            $del->close();
        } else {
            $reviewedBy = $review ? $userId : null;
            $st = $conn->prepare(
                "INSERT INTO diagnoses (icd10, name, search_terms, guideline_note, is_active, updated_by, updated_at, reviewed_by, reviewed_at)
                 VALUES (?, ?, ?, ?, ?, ?, NOW(), ?, " . ($review ? 'NOW()' : 'NULL') . ")"
            );
            $st->bind_param('ssssiii', $codeValue, $name, $terms, $note, $active, $userId, $reviewedBy);
            $st->execute();
            $id = (int) $st->insert_id;
            $st->close();
        }

        $ins = $conn->prepare(
            "INSERT INTO diagnosis_medicines (diagnosis_id, medicine_id, role, for_whom, note, sort_order) VALUES (?, ?, ?, ?, ?, ?)"
        );
        $order = 0;
        foreach ($meds as $medId => $m) {
            $ins->bind_param('iisssi', $id, $medId, $m['role'], $m['for'], $m['note'], $order);
            $ins->execute();
            $order++;
        }
        $ins->close();
        $insLab = $conn->prepare("INSERT INTO diagnosis_lab_tests (diagnosis_id, lab_test_id, note, sort_order) VALUES (?, ?, ?, ?)");
        $order = 0;
        foreach ($labs as $testId => $labNote) {
            $insLab->bind_param('iisi', $id, $testId, $labNote, $order);
            $insLab->execute();
            $order++;
        }
        $insLab->close();
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        return ['ok' => false, 'error' => $e instanceof RuntimeException ? $e->getMessage() : 'Could not save. Please try again.'];
    }

    write_audit_log(
        $conn,
        $userId,
        $userRole,
        $review ? 'diagnosis_reviewed' : 'diagnosis_updated',
        'diagnosis_suggestions',
        ($review ? 'Reviewed' : 'Updated') . ' diagnosis suggestions for ' . $name . ($code !== '' ? ' (' . $code . ')' : '') .
            ': ' . count($meds) . ' medicine(s), ' . count($labs) . ' lab test(s)' . ($active ? '' : ', switched off') . '.'
    );

    // Fresh copy for the page.
    $data = dx_editor_data($conn);
    foreach ($data['diagnoses'] as $d) {
        if ($d['id'] === $id) {
            return ['ok' => true, 'error' => '', 'diagnosis' => $d];
        }
    }
    return ['ok' => true, 'error' => '', 'diagnosis' => null];
}

/**
 * Switch a diagnosis off (hidden from the consultation page's diagnosis
 * search) or back on (2026-10-16). Only is_active changes: the medicines,
 * the "Last changed" line and the reviewed sign-off are left as they are,
 * since nothing in the suggestions themselves changed. Who did it goes to
 * the audit trail.
 */
function dx_editor_set_active(mysqli $conn, int $userId, string $userRole, int $id, bool $active): array
{
    $st = $conn->prepare("SELECT name, icd10, is_active FROM diagnoses WHERE diagnosis_id = ?");
    $st->bind_param('i', $id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$row) {
        return ['ok' => false, 'error' => 'That diagnosis no longer exists. Please reload the page.'];
    }

    if ((int) $row['is_active'] !== ($active ? 1 : 0)) {
        $flag = $active ? 1 : 0;
        $up = $conn->prepare("UPDATE diagnoses SET is_active = ? WHERE diagnosis_id = ?");
        $up->bind_param('ii', $flag, $id);
        $up->execute();
        $up->close();
        write_audit_log(
            $conn,
            $userId,
            $userRole,
            $active ? 'diagnosis_switched_on' : 'diagnosis_switched_off',
            'diagnosis_suggestions',
            ($active ? 'Switched on' : 'Switched off') . ' the diagnosis ' . $row['name'] .
                ($row['icd10'] ? ' (' . $row['icd10'] . ')' : '') .
                ($active ? ' - doctors can choose it again.' : ' - hidden from new consultations.')
        );
    }

    foreach (dx_editor_data($conn)['diagnoses'] as $d) {
        if ($d['id'] === $id) {
            return ['ok' => true, 'error' => '', 'diagnosis' => $d];
        }
    }
    return ['ok' => false, 'error' => 'That diagnosis no longer exists. Please reload the page.'];
}

/** The page body (list + editor); doctor/diagnosis-suggestions.php prints the shell. */
function dx_editor_render(mysqli $conn, string $actionsUrl): void
{
    $data = dx_editor_data($conn);
    $reviewed = count(array_filter($data['diagnoses'], fn($d) => $d['reviewed'] !== ''));
    $switchedOff = count(array_filter($data['diagnoses'], fn($d) => !$d['active']));
?>
    <header class="page-header">
        <div>
            <h1>Diagnosis Suggestions</h1>
            <p class="page-subtitle">The medicines suggested to doctors when they pick a diagnosis. Changes apply to every doctor right away.</p>
        </div>
    </header>
    <section class="card dxe-card">
        <div class="dxe-layout">
            <aside class="dxe-list">
                <div class="dxe-list-tools">
                    <input type="search" id="dxeSearch" placeholder="Search diagnosis or ICD-10..." aria-label="Search diagnoses">
                    <button type="button" class="btn btn-primary" id="dxeNew">+ New</button>
                </div>
                <div class="dxe-filter" role="group" aria-label="Show">
                    <button type="button" class="on" data-f="all">All (<?php echo count($data['diagnoses']); ?>)</button>
                    <button type="button" data-f="unreviewed">Not reviewed (<span id="dxeUnrevCount"><?php echo count($data['diagnoses']) - $reviewed; ?></span>)</button>
                    <button type="button" data-f="off">Switched off (<span id="dxeOffCount"><?php echo $switchedOff; ?></span>)</button>
                </div>
                <ul id="dxeItems" class="dxe-items"></ul>
            </aside>
            <div class="dxe-editor" id="dxeEditor">
                <p class="dxe-empty">Choose a diagnosis on the left, or press <strong>+ New</strong>.</p>
            </div>
        </div>
    </section>
    <script>
        window.dxEditor = {
            data: <?php echo json_encode($data); ?>,
            actionsUrl: <?php echo json_encode($actionsUrl); ?>,
            csrf: <?php echo json_encode(function_exists('csrf_token') ? csrf_token() : ''); ?>
        };
    </script>
<?php
}

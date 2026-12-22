<?php
/**
 * One-Time Migration: Complete Cordset 2pc & 3pc Setup
 * Executed automatically by migrate.php / System Update Manager ONCE and tracked in `system_migrations`.
 * Safely & idempotently sets up:
 *   1. Departments & Workers (Umair, Ali Raza, Asad, Bilal, Latif, Humza, LALA, Osama)
 *   2. Operations & Tailor Sub-Operations (Palay Press, QC, Cutting, Tailor sub-ops, Safty, Tankay, Kaj, Button, Mall Press, Checking, Packing)
 *   3. Worker <-> Operation skill mappings (`worker_operations`)
 *   4. Workflow Templates (`Cordset 2pc Workflow` & `Cordset 3pc Workflow`)
 *   5. Element Catalog + `2pc Cordset` & `3pc Cordset` products & `product_elements` (Trouser x2, Belt/Golgala/Upper Gala/Upper Moday press_divisor=0)
 */

if (!isset($db) || !($db instanceof PDO)) {
    throw new RuntimeException('Database handle ($db) is required to run migration.');
}

$helpersPath = __DIR__ . '/../../modules/production/excel_helpers.php';
if (file_exists($helpersPath)) {
    require_once $helpersPath;
}
if (function_exists('ensure_production_excel_schema')) {
    ensure_production_excel_schema($db);
}
if (function_exists('ensure_garment_element_catalog')) {
    ensure_garment_element_catalog($db);
}

$summaryParts = [];
$startedTx = !$db->inTransaction();
if ($startedTx) {
    $db->beginTransaction();
}

try {
    // =========================================================================
    // 1. DEPARTMENTS
    // =========================================================================
    $deptMap = [];
    foreach ($db->query("SELECT id, code, name FROM departments")->fetchAll(PDO::FETCH_ASSOC) as $d) {
        $deptMap[strtolower(trim((string)$d['name']))] = (int)$d['id'];
        if (!empty($d['code'])) {
            $deptMap[strtolower(trim((string)$d['code']))] = (int)$d['id'];
        }
    }
    $ensureDept = static function (string $code, string $name) use ($db, &$deptMap): int {
        $kName = strtolower(trim($name));
        $kCode = strtolower(trim($code));
        if (isset($deptMap[$kName])) return $deptMap[$kName];
        if (isset($deptMap[$kCode])) return $deptMap[$kCode];
        $db->prepare("INSERT INTO departments (code, name, is_active) VALUES (?, ?, 1)")->execute([$code, $name]);
        $id = (int)$db->lastInsertId();
        $deptMap[$kName] = $id;
        $deptMap[$kCode] = $id;
        return $id;
    };

    $depKnit   = $ensureDept('DEP-KNIT', 'Machine Knitting');
    $depPress  = $ensureDept('DEP-PRESS', 'Pressing & Ironing');
    $depCut    = $ensureDept('DEP-CUT', 'Cutting Department');
    $depTail   = $ensureDept('DEP-TAIL', 'Tailoring / Assembly');
    $depSafe   = $ensureDept('DEP-SAFE', 'Safety & Overlock');
    $depFinish = $ensureDept('DEP-FINISH', 'Finishing & Buttoning');
    $depPack   = $ensureDept('DEP-PACK', 'Packing & Quality Warehouse');

    // =========================================================================
    // 2. OPERATIONS & TAILOR SUB-OPERATIONS
    // =========================================================================
    $ensureOp = static function (array $spec) use ($db): int {
        $code   = strtoupper(trim((string)$spec['code']));
        $name   = trim((string)$spec['name']);
        $parent = $spec['parent_id'] ?? null;
        $dept   = $spec['department_id'] ?? null;
        $seq    = (int)($spec['sequence'] ?? 10);
        $rate   = (float)($spec['default_rate'] ?? 0.0);
        $unit   = trim((string)($spec['rate_unit'] ?? 'Per piece'));
        $desc   = trim((string)($spec['description'] ?? ''));

        $find = $db->prepare("SELECT id, parent_id, department_id FROM operations WHERE UPPER(TRIM(code)) = ? OR LOWER(TRIM(name)) = LOWER(?) LIMIT 1");
        $find->execute([$code, $name]);
        $row = $find->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $id = (int)$row['id'];
            if ($parent !== null && empty($row['parent_id'])) {
                $db->prepare("UPDATE operations SET parent_id = ? WHERE id = ?")->execute([$parent, $id]);
            }
            if ($dept !== null && empty($row['department_id'])) {
                $db->prepare("UPDATE operations SET department_id = ? WHERE id = ?")->execute([$dept, $id]);
            }
            return $id;
        }

        $ins = $db->prepare("INSERT INTO operations (parent_id, code, name, description, department_id, sequence, estimated_minutes, is_mandatory, default_rate, rate_unit, quantity_tracking, is_active)
                             VALUES (?, ?, ?, ?, ?, ?, 0.00, 1, ?, ?, 1, 1)");
        $ins->execute([$parent, $code, $name, ($desc !== '' ? $desc : null), $dept, $seq, $rate, $unit]);
        return (int)$db->lastInsertId();
    };

    $opOperator = $ensureOp(['code' => 'OP-OPERATOR', 'name' => 'Operator Entry (مشین آپریٹر / نٹنگ)', 'department_id' => $depKnit, 'sequence' => 1]);
    $opPalay    = $ensureOp(['code' => 'OP-PPRESS',   'name' => 'Palay Press (LALA Panel Press)', 'department_id' => $depPress, 'sequence' => 2, 'default_rate' => 72.00, 'rate_unit' => 'Per dozen', 'description' => 'Weighted Panel Press before cutting']);
    $opQC       = $ensureOp(['code' => 'OP-QC',       'name' => 'Quality Check (QC)', 'department_id' => $depPack, 'sequence' => 3, 'default_rate' => 0.00, 'rate_unit' => 'Per piece', 'description' => 'Quality Check after Palay Press']);
    $opCut      = $ensureOp(['code' => 'OP-CUT',      'name' => 'Cutting Entry (کٹنگ)', 'department_id' => $depCut, 'sequence' => 4]);
    $opTailor   = $ensureOp(['code' => 'OP-TAIL',     'name' => 'Stitching / Tailoring (سلائی)', 'department_id' => $depTail, 'sequence' => 5]);

    $opTailGolgala   = $ensureOp(['parent_id' => $opTailor, 'code' => 'TAIL-GOLGALA',  'name' => 'Tailor: Golgala',     'department_id' => $depTail, 'sequence' => 6,  'rate_unit' => 'Per piece']);
    $opTailBelt      = $ensureOp(['parent_id' => $opTailor, 'code' => 'TAIL-BELT',     'name' => 'Tailor: Belt',        'department_id' => $depTail, 'sequence' => 7,  'rate_unit' => 'Per piece']);
    $opTailChak      = $ensureOp(['parent_id' => $opTailor, 'code' => 'TAIL-CHAK',     'name' => 'Tailor: Chak',        'department_id' => $depTail, 'sequence' => 8,  'rate_unit' => 'Per piece']);
    $opTailUpperGala = $ensureOp(['parent_id' => $opTailor, 'code' => 'TAIL-UPPGALA',  'name' => 'Tailor: Upper Gala',  'department_id' => $depTail, 'sequence' => 9,  'rate_unit' => 'Per piece']);
    $opTailUpperMod  = $ensureOp(['parent_id' => $opTailor, 'code' => 'TAIL-UPPMODAY', 'name' => 'Tailor: Upper Moday', 'department_id' => $depTail, 'sequence' => 10, 'rate_unit' => 'Per piece']);

    $opSafty   = $ensureOp(['code' => 'OP-SAFE',   'name' => 'Safety (اوورلاک)', 'department_id' => $depSafe, 'sequence' => 11]);
    $opTankay  = $ensureOp(['code' => 'TANKAY',    'name' => 'Tankay', 'department_id' => $depFinish, 'sequence' => 12]);
    $opKaj     = $ensureOp(['code' => 'OP-KAJ',    'name' => 'Kaj (Buttonhole)', 'department_id' => $depFinish, 'sequence' => 13, 'description' => 'Only Trouser on Cordset']);
    $opButton  = $ensureOp(['code' => 'OP-BTN',    'name' => 'Button Attachment (بٹن لگانا)', 'department_id' => $depFinish, 'sequence' => 14]);
    $opMall    = $ensureOp(['code' => 'OP-MPRESS', 'name' => 'Mall Press', 'department_id' => $depPress, 'sequence' => 15, 'default_rate' => 0.00, 'rate_unit' => 'Per piece', 'description' => 'Final garment press (x2 for 2pc, x3 for 3pc)']);
    $opCheck   = $ensureOp(['code' => 'OP-CHK',    'name' => 'Checking', 'department_id' => $depPack, 'sequence' => 16, 'default_rate' => 0.00, 'rate_unit' => 'Per piece']);
    $opPacking = $ensureOp(['code' => 'OP-PACK',   'name' => 'Packing (پیکنگ)', 'department_id' => $depPack, 'sequence' => 17]);

    // =========================================================================
    // 3. WORKERS & OPERATION ASSIGNMENTS
    // =========================================================================
    $ensureWorker = static function (string $name, int $deptId, string $workerType = 'Piece Rate', array $opIds = []) use ($db): int {
        $find = $db->prepare("SELECT id, department_id FROM workers WHERE LOWER(TRIM(name)) = LOWER(?) LIMIT 1");
        $find->execute([trim($name)]);
        $row = $find->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $wId = (int)$row['id'];
            if (empty($row['department_id']) && $deptId > 0) {
                $db->prepare("UPDATE workers SET department_id = ? WHERE id = ?")->execute([$deptId, $wId]);
            }
        } else {
            if (function_exists('ensure_unique_doc_number') && function_exists('generate_doc_number')) {
                $code = ensure_unique_doc_number($db, 'workers', 'code', generate_doc_number('WRK-', 'workers', 'code'));
            } else {
                $code = 'WRK-' . strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $name), 0, 8));
            }
            $rateBasis = ($deptId === 8 || $deptId === 1) ? 'element_wise' : 'whole_sweater';
            $db->prepare("INSERT INTO workers (code, name, worker_type, rate_basis, department_id, default_rate, rate_per_minute, is_active)
                          VALUES (?, ?, ?, ?, ?, 0.00, 2.50, 1)")
               ->execute([$code, trim($name), $workerType, $rateBasis, $deptId]);
            $wId = (int)$db->lastInsertId();
        }
        $insWo = $db->prepare("INSERT IGNORE INTO worker_operations (worker_id, operation_id) VALUES (?, ?)");
        foreach ($opIds as $oid) {
            if ($oid > 0) {
                $insWo->execute([$wId, (int)$oid]);
            }
        }
        return $wId;
    };

    $ensureWorker('Umair',    $depPack,   'Piece Rate', [$opQC]);
    $ensureWorker('Ali Raza', $depCut,    'Piece Rate', [$opCut]);
    $ensureWorker('Asad',     $depTail,   'Piece Rate', [$opTailor, $opTailGolgala, $opTailBelt, $opTailChak, $opTailUpperGala, $opTailUpperMod]);
    $ensureWorker('Bilal',    $depSafe,   'Piece Rate', [$opSafty]);
    $ensureWorker('Latif',    $depFinish, 'Piece Rate', [$opTankay, $opKaj]);
    $ensureWorker('Humza',    $depFinish, 'Piece Rate', [$opButton]);
    $ensureWorker('LALA',     $depPress,  'Piece Rate', [$opPalay, $opMall]);
    $ensureWorker('Osama',    $depPack,   'Piece Rate', [$opCheck, $opPacking]);
    $summaryParts[] = '8 Cordset workers';

    // =========================================================================
    // 4. WORKFLOW TEMPLATES (Cordset 2pc Workflow & Cordset 3pc Workflow)
    // =========================================================================
    $syncWorkflow = static function (string $name, string $productType, string $desc, array $opSequence) use ($db): int {
        $find = $db->prepare("SELECT id FROM workflow_templates WHERE LOWER(TRIM(name)) = LOWER(?) OR LOWER(TRIM(product_type)) = LOWER(?) LIMIT 1");
        $find->execute([$name, $productType]);
        $wtId = (int)$find->fetchColumn();
        if ($wtId <= 0) {
            $db->prepare("INSERT INTO workflow_templates (name, product_type, description, is_active) VALUES (?, ?, ?, 1)")
               ->execute([$name, $productType, $desc]);
            $wtId = (int)$db->lastInsertId();
        } else {
            $db->prepare("UPDATE workflow_templates SET name = ?, product_type = ?, description = ?, is_active = 1 WHERE id = ?")
               ->execute([$name, $productType, $desc, $wtId]);
        }

        $db->prepare("DELETE FROM workflow_template_steps WHERE template_id = ?")->execute([$wtId]);
        $insStep = $db->prepare("INSERT INTO workflow_template_steps (template_id, operation_id, sequence, is_mandatory) VALUES (?, ?, ?, 1)");
        $seq = 1;
        foreach ($opSequence as $opId) {
            $insStep->execute([$wtId, (int)$opId, $seq++]);
        }
        return $wtId;
    };

    $wt2pcId = $syncWorkflow(
        'Cordset 2pc Workflow',
        'Cordset 2pc',
        'Operator -> Palay Press -> QC -> Cutting -> Tailor (Golgala, Belt, Chak) -> Safty -> Tankay -> Kaj -> Button -> Mall Press -> Checking -> Packing',
        [$opOperator, $opPalay, $opQC, $opCut, $opTailor, $opTailGolgala, $opTailBelt, $opTailChak, $opSafty, $opTankay, $opKaj, $opButton, $opMall, $opCheck, $opPacking]
    );

    $wt3pcId = $syncWorkflow(
        'Cordset 3pc Workflow',
        'Cordset 3pc',
        'Operator -> Palay Press -> QC -> Cutting -> Tailor (Golgala, Belt, Chak, Upper Gala, Upper Moday) -> Safty -> Tankay -> Kaj -> Button -> Mall Press -> Checking -> Packing',
        [$opOperator, $opPalay, $opQC, $opCut, $opTailor, $opTailGolgala, $opTailBelt, $opTailChak, $opTailUpperGala, $opTailUpperMod, $opSafty, $opTankay, $opKaj, $opButton, $opMall, $opCheck, $opPacking]
    );
    $summaryParts[] = '2 Cordset workflows';

    // =========================================================================
    // 5. GARMENT ELEMENT CATALOG + 2pc CORDSET & 3pc CORDSET PRODUCTS
    // =========================================================================
    $catalogSync = [
        ['name' => 'Front',       'qty' => 1, 'ppp' => 1, 'rpp' => 0, 'sam' => 0, 'press_divisor' => 2.5, 'notes' => 'Operator Copy (Front x 1)'],
        ['name' => 'Back',        'qty' => 1, 'ppp' => 1, 'rpp' => 0, 'sam' => 0, 'press_divisor' => 2.5, 'notes' => 'Factory Copy (Back x 1)'],
        ['name' => 'Bazo',        'qty' => 2, 'ppp' => 2, 'rpp' => 0, 'sam' => 0, 'press_divisor' => 2.5, 'notes' => 'Factory Copy (Bazo x 2)'],
        ['name' => 'Trouser',     'qty' => 2, 'ppp' => 2, 'rpp' => 0, 'sam' => 0, 'press_divisor' => 2.5, 'notes' => 'Factory Copy (Trouser x 2)'],
        ['name' => 'Belt',        'qty' => 1, 'ppp' => 1, 'rpp' => 0, 'sam' => 0, 'press_divisor' => 0,   'notes' => 'Band Plate Expenses (Belt x 1)'],
        ['name' => 'Golgala',     'qty' => 1, 'ppp' => 1, 'rpp' => 0, 'sam' => 0, 'press_divisor' => 0,   'notes' => 'Band Plate Expenses (Golgala x 1)'],
        ['name' => 'Upper Front', 'qty' => 1, 'ppp' => 1, 'rpp' => 0, 'sam' => 0, 'press_divisor' => 2.5, 'notes' => 'Operator Copy (Upper Front x 1)'],
        ['name' => 'Upper Back',  'qty' => 1, 'ppp' => 1, 'rpp' => 0, 'sam' => 0, 'press_divisor' => 2.5, 'notes' => 'Operator Copy (Upper Back x 1)'],
        ['name' => 'Upper Gala',  'qty' => 1, 'ppp' => 1, 'rpp' => 0, 'sam' => 0, 'press_divisor' => 0,   'notes' => 'Band Plate Expenses (Upper Gala x 1)'],
        ['name' => 'Upper Moday', 'qty' => 1, 'ppp' => 1, 'rpp' => 0, 'sam' => 0, 'press_divisor' => 0,   'notes' => 'Band Plate Expenses (Upper Moday x 1)'],
    ];
    if (function_exists('sync_garment_element_catalog_items')) {
        sync_garment_element_catalog_items($db, $catalogSync);
    }
    $updCat = $db->prepare("UPDATE garment_element_catalog SET default_qty = ?, default_pieces_per_palla = ?, default_press_divisor = ?, default_notes = ? WHERE LOWER(TRIM(name)) = LOWER(?)");
    foreach ($catalogSync as $cs) {
        $updCat->execute([$cs['qty'], $cs['ppp'], $cs['press_divisor'], $cs['notes'], $cs['name']]);
    }

    $productsSpec = [
        [
            'code'         => 'PRD-CORD-2PC',
            'name'         => '2pc Cordset',
            'product_type' => 'Cordset 2pc',
            'workflow_id'  => $wt2pcId,
            'description'  => '2pc Cordset: Front(x1), Back(x1), Bazo(x2), Trouser(x2), Belt(x1), Golgala(x1)',
            'elements'     => [
                ['Front',   1, 1, 1.0, 2.5, 'Operator Copy: Front x 1'],
                ['Back',    1, 1, 1.0, 2.5, 'Factory Copy: Back x 1'],
                ['Bazo',    2, 2, 1.0, 2.5, 'Factory Copy: Bazo x 2'],
                ['Trouser', 2, 2, 1.0, 2.5, 'Factory Copy: Trouser x 2'],
                ['Belt',    1, 1, 1.0, 0.0, 'Band Plate Expenses: Belt x 1 (Skip Palay Press /0)'],
                ['Golgala', 1, 1, 1.0, 0.0, 'Band Plate Expenses: Golgala x 1 (Skip Palay Press /0)'],
            ],
        ],
        [
            'code'         => 'PRD-CORD-3PC',
            'name'         => '3pc Cordset',
            'product_type' => 'Cordset 3pc',
            'workflow_id'  => $wt3pcId,
            'description'  => '3pc Cordset: Front, Back, Bazo, Trouser, Belt, Golgala + Upper Front, Upper Back, Upper Gala, Upper Moday',
            'elements'     => [
                ['Front',       1, 1, 1.0, 2.5, 'Operator Copy: Front x 1'],
                ['Back',        1, 1, 1.0, 2.5, 'Factory Copy: Back x 1'],
                ['Bazo',        2, 2, 1.0, 2.5, 'Factory Copy: Bazo x 2'],
                ['Trouser',     2, 2, 1.0, 2.5, 'Factory Copy: Trouser x 2'],
                ['Belt',        1, 1, 1.0, 0.0, 'Band Plate Expenses: Belt x 1 (Skip Palay Press /0)'],
                ['Golgala',     1, 1, 1.0, 0.0, 'Band Plate Expenses: Golgala x 1 (Skip Palay Press /0)'],
                ['Upper Front', 1, 1, 1.0, 2.5, 'Operator Copy: Upper Front x 1'],
                ['Upper Back',  1, 1, 1.0, 2.5, 'Operator Copy: Upper Back x 1'],
                ['Upper Gala',  1, 1, 1.0, 0.0, 'Band Plate Expenses: Upper Gala x 1 (Skip Palay Press /0)'],
                ['Upper Moday', 1, 1, 1.0, 0.0, 'Band Plate Expenses: Upper Moday x 1 (Skip Palay Press /0)'],
            ],
        ],
    ];

    $findProd = $db->prepare("SELECT id FROM products WHERE LOWER(TRIM(code)) = LOWER(?) OR LOWER(TRIM(name)) = LOWER(?) LIMIT 1");
    $insProd  = $db->prepare("INSERT INTO products (code, name, product_type, description, default_workflow_template_id, is_active) VALUES (?, ?, ?, ?, ?, 1)");
    $updProd  = $db->prepare("UPDATE products SET product_type = ?, description = ?, default_workflow_template_id = ?, is_active = 1 WHERE id = ?");

    foreach ($productsSpec as $ps) {
        $findProd->execute([$ps['code'], $ps['name']]);
        $pId = (int)$findProd->fetchColumn();
        if ($pId <= 0) {
            $insProd->execute([$ps['code'], $ps['name'], $ps['product_type'], $ps['description'], $ps['workflow_id']]);
            $pId = (int)$db->lastInsertId();
        } else {
            $updProd->execute([$ps['product_type'], $ps['description'], $ps['workflow_id'], $pId]);
        }

        $curElStmt = $db->prepare("SELECT id, element_name FROM product_elements WHERE product_id = ?");
        $curElStmt->execute([$pId]);
        $existingByKey = [];
        foreach ($curElStmt->fetchAll(PDO::FETCH_ASSOC) as $er) {
            $k = strtolower(preg_replace('/\s+/', '', trim((string)$er['element_name'])));
            $existingByKey[$k] = (int)$er['id'];
        }

        $updEl = $db->prepare("UPDATE product_elements SET element_name = ?, quantity = ?, multiplier = ?, pieces_per_palla = ?, pallas_per_garment = ?, press_divisor = ?, notes = ?, sort_order = ? WHERE id = ?");
        $insEl = $db->prepare("INSERT INTO product_elements (product_id, element_name, quantity, multiplier, pieces_per_palla, pallas_per_garment, rate_per_palla, default_sam_minutes, press_divisor, notes, sort_order) VALUES (?, ?, ?, ?, ?, ?, 0.00, 0.00, ?, ?, ?)");

        $keepIds = [];
        $sort = 1;
        foreach ($ps['elements'] as $el) {
            [$eName, $qty, $ppp, $ppg, $div, $notes] = $el;
            $k = strtolower(preg_replace('/\s+/', '', trim($eName)));
            if (isset($existingByKey[$k])) {
                $elId = $existingByKey[$k];
                $updEl->execute([$eName, $qty, $qty, $ppp, $ppg, $div, $notes, $sort++, $elId]);
                $keepIds[] = $elId;
            } else {
                $insEl->execute([$pId, $eName, $qty, $qty, $ppp, $ppg, $div, $notes, $sort++]);
                $keepIds[] = (int)$db->lastInsertId();
            }
        }

        if (!empty($keepIds)) {
            $ph = implode(',', array_fill(0, count($keepIds), '?'));
            $staleStmt = $db->prepare("SELECT id FROM product_elements WHERE product_id = ? AND id NOT IN ($ph)");
            $staleStmt->execute(array_merge([$pId], $keepIds));
            foreach ($staleStmt->fetchAll(PDO::FETCH_COLUMN) as $sId) {
                $usedCnt = (int)$db->query("SELECT (SELECT COUNT(*) FROM lot_operator_element_entries WHERE element_id = " . (int)$sId . ") + (SELECT COUNT(*) FROM production_entries WHERE element_id = " . (int)$sId . ")")->fetchColumn();
                if ($usedCnt === 0) {
                    $db->prepare("DELETE FROM product_elements WHERE id = ?")->execute([$sId]);
                }
            }
        }
    }
    $summaryParts[] = '2pc & 3pc Cordset products + sub-ops synced';

    if ($startedTx && $db->inTransaction()) {
        $db->commit();
    }

    return 'Cordset complete setup applied (' . implode(', ', $summaryParts) . ').';
} catch (Throwable $e) {
    if ($startedTx && $db->inTransaction()) {
        $db->rollBack();
    }
    throw $e;
}

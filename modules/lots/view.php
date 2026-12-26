<?php
/**
 * Garment Manufacturing ERP - Complete Lot Details & Tracking Page
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/auth.php';

require_login();

$lotId = (int)($_GET['id'] ?? 0);
$db = get_db();

// Fetch Lot Master
$stmt = $db->prepare("SELECT l.*, p.name AS product_name, p.code AS product_code, p.product_type,
                             COALESCE(l.design_number, d.design_number) AS design_number, 
                             d.name AS design_name, u.full_name AS creator_name,
                             w_day.name AS operator_name, w_day.code AS operator_code,
                             w_night.name AS night_operator_name, w_night.code AS night_operator_code,
                             sz.name AS single_size_name, sz.code AS single_size_code
                      FROM lots l
                      JOIN products p ON l.product_id = p.id
                      LEFT JOIN designs d ON l.design_id = d.id
                      LEFT JOIN users u ON l.created_by = u.id
                      LEFT JOIN workers w_day ON l.operator_id = w_day.id
                      LEFT JOIN workers w_night ON l.night_operator_id = w_night.id
                      LEFT JOIN sizes sz ON l.single_size_id = sz.id
                      WHERE l.id = ? AND COALESCE(l.is_deleted, 0) = 0");
$stmt->execute([$lotId]);
$lot = $stmt->fetch();

if (!$lot) {
    redirect('modules/lots/index.php', 'Lot not found or has been deleted.', 'danger');
}

// Product Pattern Elements
$productElements = [];
$peStmt = $db->prepare("SELECT * FROM product_elements WHERE product_id = ? ORDER BY sort_order ASC, id ASC");
$peStmt->execute([$lot['product_id']]);
$productElements = $peStmt->fetchAll();

// Product BOM Recipe (variant-aware)
$bomReq = calculate_lot_bom_requirements($db, $lotId);
$productBom = $bomReq['recipe'];
$bomItems = $bomReq['bom_summary'];
$bomExpandedItems = $bomReq['items'];

$pageTitle = "Lot #" . $lot['lot_number'] . " Details";
$activeNav = 'lots';

// Status change handler
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_status'])) {
    $newStatus = trim($_POST['status'] ?? '');
    $remarks = trim($_POST['remarks'] ?? '');
    $validStatuses = ['Draft', 'In Production', 'Production Completed', 'Partially Packed', 'Ready Stock', 'Partially Dispatched', 'Dispatched', 'Closed'];

    if (in_array($newStatus, $validStatuses, true) && $newStatus !== $lot['status']) {
        $db->beginTransaction();
        try {
            $oldStatus = $lot['status'];
            $up = $db->prepare("UPDATE lots SET status = ? WHERE id = ?");
            $up->execute([$newStatus, $lotId]);

            $hStmt = $db->prepare("INSERT INTO lot_status_history (lot_id, old_status, new_status, remarks, changed_by) VALUES (?, ?, ?, ?, ?)");
            $hStmt->execute([$lotId, $oldStatus, $newStatus, $remarks ?: "Status manually changed to $newStatus", $_SESSION['user_id'] ?? null]);

            log_audit('UPDATE_STATUS', 'lots', $lotId, ['status' => $oldStatus], ['status' => $newStatus]);
            $db->commit();
            redirect("modules/lots/view.php?id=$lotId", "Lot status updated to '$newStatus'!");
        } catch (Exception $e) {
            $db->rollBack();
            set_flash('danger', 'Failed to update status: ' . $e->getMessage());
        }
    }
}

// Issue Remaining Materials handler
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['issue_remaining_materials'])) {
    check_csrf();
    $issueRes = auto_issue_lot_materials($lotId);
    $issuedCount = count($issueRes['issued_items'] ?? []);
    $shortageCount = count($issueRes['shortages'] ?? []);

    if ($issuedCount > 0) {
        set_flash('success', "Success! $issuedCount raw materials issued from warehouse to lot.");
    }
    if ($shortageCount > 0) {
        $shortNames = array_map(function($s) {
            return clean($s['material_name']) . " (" . number_format($s['shortage'], 2) . " " . clean($s['unit_code']) . " short)";
        }, $issueRes['shortages']);
        set_flash('danger', "Notice: Insufficient warehouse stock for: " . implode(', ', $shortNames));
    } elseif ($issuedCount === 0) {
        set_flash('info', "No remaining materials pending for issuance or warehouse is out of stock.");
    }
    redirect("modules/lots/view.php?id=$lotId#tab-materials");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_lot') {
    check_csrf();
    $confirmChecked = !empty($_POST['confirm_double_check']);
    $confirmPhrase = strtoupper(trim((string)($_POST['confirm_phrase'] ?? '')));
    $reason = trim((string)($_POST['delete_reason'] ?? ''));

    if (!$confirmChecked || ($confirmPhrase !== 'DELETE' && $confirmPhrase !== strtoupper(trim((string)$lot['lot_number'])))) {
        set_flash('danger', 'Double confirmation failed: checkbox tick karein aur DELETE likh kar confirm karein.');
        redirect("modules/lots/view.php?id=$lotId");
    }

    $res = delete_lot_safely($db, $lotId, $reason);
    set_flash($res['ok'] ? 'success' : 'danger', $res['message']);
    if ($res['ok']) {
        redirect('modules/lots/index.php');
    }
    redirect("modules/lots/view.php?id=$lotId");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'sync_workflow_from_product') {
    check_csrf();
    $templateId = 0;
    if (!empty($lot['design_id'])) {
        $dSt = $db->prepare("SELECT workflow_template_id FROM designs WHERE id = ?");
        $dSt->execute([$lot['design_id']]);
        $templateId = (int)$dSt->fetchColumn();
    }
    if ($templateId <= 0) {
        $pSt = $db->prepare("SELECT default_workflow_template_id FROM products WHERE id = ?");
        $pSt->execute([$lot['product_id']]);
        $templateId = (int)$pSt->fetchColumn();
    }
    if ($templateId <= 0) {
        $templateId = 1;
    }

    $stepQuery = $db->prepare("SELECT wts.*, o.code AS op_code, o.name AS op_name FROM workflow_template_steps wts JOIN operations o ON wts.operation_id = o.id WHERE wts.template_id = ? ORDER BY wts.sequence ASC");
    $stepQuery->execute([$templateId]);
    $templateSteps = $stepQuery->fetchAll();

    if (empty($templateSteps)) {
        set_flash('warning', 'Selected workflow template has no steps configured.');
        redirect("modules/lots/view.php?id=$lotId#tab-production");
    }

    $abSync = (!empty($lot['has_anatomy_variants']) && !empty($lot['anatomy_breakdown']))
        ? (json_decode($lot['anatomy_breakdown'], true) ?: [])
        : [];
    $hasAbSync = !empty($abSync);
    $sleevedSync = (int)($abSync['with_sleeves'] ?? $abSync['sleeved'] ?? 0);
    $sleevelessSync = (int)($abSync['sleeveless'] ?? 0);

    $db->beginTransaction();
    try {
        $db->prepare("DELETE FROM lot_workflow_steps WHERE lot_id = ?")->execute([$lotId]);
        $insSt = $db->prepare("INSERT INTO lot_workflow_steps (lot_id, operation_id, sequence, is_mandatory, status) VALUES (?, ?, ?, ?, ?)");
        $doneSt = $db->prepare("SELECT COALESCE(SUM(good_qty), 0) FROM production_entries WHERE lot_id = ? AND operation_id = ?");
        $seen = [];
        foreach ($templateSteps as $st) {
            $opId = (int)$st['operation_id'];
            if (isset($seen[$opId])) continue;
            $seen[$opId] = true;

            $doneSt->execute([$lotId, $opId]);
            $doneQty = (int)$doneSt->fetchColumn();

            $tInfo = get_lot_operation_target($lot, $st);
            $targetQty = (int)$tInfo['target'];

            if ($st['op_code'] === 'OP-OPERATOR') {
                $remOp = (int)$db->query("SELECT COUNT(*) FROM lot_operator_element_entries WHERE lot_id = $lotId AND required_pieces > 0 AND total_pieces < required_pieces")->fetchColumn();
                $totOp = (int)$db->query("SELECT COALESCE(SUM(total_pieces), 0) FROM lot_operator_element_entries WHERE lot_id = $lotId")->fetchColumn();
                $statusVal = ($totOp > 0 && $remOp === 0) ? 'Completed' : ($totOp > 0 ? 'In Progress' : 'Pending');
            } else {
                $statusVal = ($targetQty > 0 && $doneQty >= $targetQty) ? 'Completed' : ($doneQty > 0 ? 'In Progress' : 'Pending');
            }
            $insSt->execute([$lotId, $opId, (int)$st['sequence'], (int)$st['is_mandatory'], $statusVal]);
        }
        $db->commit();
        set_flash('success', 'Lot workflow stages synced from Product Workflow Template!');
    } catch (Exception $e) {
        $db->rollBack();
        set_flash('danger', 'Failed to sync workflow: ' . $e->getMessage());
    }
    redirect("modules/lots/view.php?id=$lotId#tab-production");
}

// Measurements update handler (Enterable & Editable from Lot Dashboard)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_measurements'])) {
    check_csrf();
    $plaLen = trim($_POST['pla_length'] ?? '');
    $plaWid = trim($_POST['pla_width'] ?? '');
    $plaBor = trim($_POST['pla_border'] ?? '');
    $plaMins = trim($_POST['pla_mins'] ?? '');

    $bazoLen = trim($_POST['bazo_length'] ?? '');
    $bazoWid = trim($_POST['bazo_width'] ?? '');
    $bazoBor = trim($_POST['bazo_border'] ?? '');
    $bazoMins = trim($_POST['bazo_mins'] ?? '');

    $scheme = [];
    for ($i = 1; $i <= 4; $i++) {
        $scheme[$i] = [
            'length' => trim($_POST["scheme_{$i}_length"] ?? ''),
            'width' => trim($_POST["scheme_{$i}_width"] ?? ''),
            'border' => trim($_POST["scheme_{$i}_border"] ?? ''),
            'mins' => trim($_POST["scheme_{$i}_mins"] ?? '')
        ];
    }

    $measurementsArray = [
        'pla' => [
            'length' => $plaLen,
            'width' => $plaWid,
            'border' => $plaBor,
            'mins' => $plaMins
        ],
        'bazo' => [
            'length' => $bazoLen,
            'width' => $bazoWid,
            'border' => $bazoBor,
            'mins' => $bazoMins
        ],
        'scheme' => $scheme
    ];

    $mJson = json_encode($measurementsArray, JSON_UNESCAPED_UNICODE);

    try {
        $upStmt = $db->prepare("UPDATE lots SET measurements_json = ? WHERE id = ?");
        $upStmt->execute([$mJson, $lotId]);
        log_audit('UPDATE_MEASUREMENTS', 'lots', $lotId, null, $measurementsArray);
        redirect("modules/lots/view.php?id=$lotId", "Lot pattern & size measurements updated successfully!");
    } catch (Exception $e) {
        set_flash('danger', 'Failed to save measurements: ' . $e->getMessage());
    }
}

// Retrieve lot measurements with fallback to size master or standard defaults
$lotMeasurements = !empty($lot['measurements_json']) ? json_decode($lot['measurements_json'], true) : [];
if (empty($lotMeasurements)) {
    $fallbackSizeId = $lot['single_size_id'] ?? null;
    if (!$fallbackSizeId && isset($lotId)) {
        $fallbackSizeId = $db->query("SELECT size_id FROM lot_variants WHERE lot_id = " . (int)$lotId . " LIMIT 1")->fetchColumn();
    }
    if ($fallbackSizeId) {
        $sizeRow = $db->query("SELECT measurements_json FROM sizes WHERE id = " . (int)$fallbackSizeId)->fetch(PDO::FETCH_ASSOC);
        if (!empty($sizeRow['measurements_json'])) {
            $lotMeasurements = json_decode($sizeRow['measurements_json'], true) ?: [];
        }
    }
}
$curPlaLen = $lotMeasurements['pla']['length'] ?? '41';
$curPlaWid = $lotMeasurements['pla']['width'] ?? '15';
$curPlaBor = $lotMeasurements['pla']['border'] ?? '46';
$curPlaMins = $lotMeasurements['pla']['mins'] ?? ($lot['estimated_minutes'] ?? '7');

$curBazoLen = $lotMeasurements['bazo']['length'] ?? '48';
$curBazoWid = $lotMeasurements['bazo']['width'] ?? '14';
$curBazoBor = $lotMeasurements['bazo']['border'] ?? '42';
$curBazoMins = $lotMeasurements['bazo']['mins'] ?? ($lot['estimated_minutes'] ?? '7');

$curScheme = $lotMeasurements['scheme'] ?? [
    '1' => ['length' => '41', 'width' => '45', 'border' => '46', 'mins' => '43'],
    '2' => ['length' => '', 'width' => '', 'border' => '', 'mins' => ''],
    '3' => ['length' => '', 'width' => '', 'border' => '', 'mins' => ''],
    '4' => ['length' => '', 'width' => '', 'border' => '', 'mins' => ''],
];

// Automatic Material Issuance / Shortage Audit on View
$autoIssueResult = auto_issue_lot_materials($lotId);
$shortages = $autoIssueResult['shortages'] ?? [];

// 1. Color & Size Variants Matrix
$vStmt = $db->prepare("SELECT lv.*, c.name AS color_name, COALESCE(lv.color_code, c.color_code, c.name) AS color_code, c.hex_code, s.name AS size_name, s.code AS size_code 
                       FROM lot_variants lv 
                       JOIN colors c ON lv.color_id = c.id 
                       JOIN sizes s ON lv.size_id = s.id 
                       WHERE lv.lot_id = ? 
                       ORDER BY c.name ASC, s.sort_order ASC");
$vStmt->execute([$lotId]);
$variants = $vStmt->fetchAll();

// 2. Production Tracking by Workflow Steps
$wStmt = $db->prepare("SELECT lws.*, o.name AS op_name, o.code AS op_code, o.default_rate, dep.name AS dept_name,
                       (SELECT COALESCE(SUM(good_qty), 0) FROM production_entries WHERE lot_id = lws.lot_id AND operation_id = lws.operation_id) AS good_done,
                       (SELECT COALESCE(SUM(rejected_qty), 0) FROM production_entries WHERE lot_id = lws.lot_id AND operation_id = lws.operation_id) AS rejected_done,
                       (SELECT COALESCE(SUM(rework_qty), 0) FROM production_entries WHERE lot_id = lws.lot_id AND operation_id = lws.operation_id) AS rework_done,
                       (SELECT COALESCE(SUM(labour_amount), 0) FROM production_entries WHERE lot_id = lws.lot_id AND operation_id = lws.operation_id) AS labour_total
                       FROM lot_workflow_steps lws
                       JOIN operations o ON lws.operation_id = o.id
                       LEFT JOIN departments dep ON o.department_id = dep.id
                       WHERE lws.lot_id = ?
                       ORDER BY lws.sequence ASC");
$wStmt->execute([$lotId]);
$workflowSteps = $wStmt->fetchAll();

$lotPackOpId = 0;
$prodPackMax = 0;
foreach ($workflowSteps as $ws) {
    if (is_packing_operation($ws)) {
        if ($lotPackOpId <= 0) {
            $lotPackOpId = (int)$ws['operation_id'];
        }
        $prodPackMax = max($prodPackMax, (int)$ws['good_done']);
    }
}
if ($lotPackOpId <= 0) {
    $lotPackOpId = (int)($db->query("SELECT o.id FROM operations o LEFT JOIN departments dep ON o.department_id = dep.id WHERE o.code IN ('OP-PACK', 'OP-P', 'OP-PC') OR o.name LIKE '%Pack%' OR dep.name LIKE '%Pack%' ORDER BY o.id ASC LIMIT 1")->fetchColumn() ?: 11);
}

// 3. Worker Entries on this Lot
$weStmt = $db->prepare("SELECT pe.*, w.name AS worker_name, w.code AS worker_code, o.name AS op_name, c.name AS color_name, s.name AS size_name 
                        FROM production_entries pe 
                        JOIN workers w ON pe.worker_id = w.id 
                        JOIN operations o ON pe.operation_id = o.id 
                        LEFT JOIN colors c ON pe.color_id = c.id 
                        LEFT JOIN sizes s ON pe.size_id = s.id 
                        WHERE pe.lot_id = ? 
                        ORDER BY pe.id DESC");
$weStmt->execute([$lotId]);
$workerEntries = $weStmt->fetchAll();

// 4. Material Issues & Returns
$miStmt = $db->prepare("SELECT mii.*, mi.issue_number, mi.issue_date, m.name AS material_name, m.code AS material_code, u.code AS unit_code 
                        FROM material_issue_items mii 
                        JOIN material_issues mi ON mii.issue_id = mi.id 
                        JOIN materials m ON mii.material_id = m.id 
                        JOIN units u ON m.unit_id = u.id 
                        WHERE mi.lot_id = ? 
                        ORDER BY mi.issue_date DESC");
$miStmt->execute([$lotId]);
$materialIssues = $miStmt->fetchAll();

$mrStmt = $db->prepare("SELECT mri.*, mr.return_number, mr.return_date, m.name AS material_name, u.code AS unit_code 
                        FROM material_return_items mri 
                        JOIN material_returns mr ON mri.return_id = mr.id 
                        JOIN materials m ON mri.material_id = m.id 
                        JOIN units u ON m.unit_id = u.id 
                        WHERE mr.lot_id = ? 
                        ORDER BY mr.return_date DESC");
$mrStmt->execute([$lotId]);
$materialReturns = $mrStmt->fetchAll();

// Material Cost calculations
$totalMaterialIssuedCost = 0;
foreach ($materialIssues as $mi) { $totalMaterialIssuedCost += (float)$mi['total_cost']; }
$totalMaterialReturnedCost = 0;
foreach ($materialReturns as $mr) { $totalMaterialReturnedCost += (float)$mr['total_cost']; }
$netMaterialCost = max(0, $totalMaterialIssuedCost - $totalMaterialReturnedCost);

// 5. Packing Entries (kept in sync with Packing workflow operation)
$pkStmt = $db->prepare("SELECT pe.*, c.name AS color_name, s.name AS size_name, w.name AS worker_name, wh.name AS warehouse_name 
                        FROM packing_entries pe 
                        LEFT JOIN colors c ON pe.color_id = c.id 
                        LEFT JOIN sizes s ON pe.size_id = s.id 
                        LEFT JOIN workers w ON pe.packing_worker_id = w.id 
                        LEFT JOIN warehouses wh ON pe.warehouse_id = wh.id 
                        WHERE pe.lot_id = ? 
                        ORDER BY pe.id DESC");
$pkStmt->execute([$lotId]);
$packingEntries = $pkStmt->fetchAll();
$totalPackedPcs = 0;
$totalPackingLabour = 0;
foreach ($packingEntries as $pk) {
    $totalPackedPcs += (int)$pk['packed_qty'];
    $totalPackingLabour += (float)$pk['labour_amount'];
}
if ($prodPackMax > $totalPackedPcs) {
    $totalPackedPcs = min((int)$lot['total_pieces'], $prodPackMax);
}

// 6. Finished Goods Warehouse Stock
$fgStmt = $db->prepare("SELECT fg.*, COALESCE(c.name, 'All Colors') AS color_name, COALESCE(s.name, 'Standard') AS size_name, COALESCE(wh.name, 'Default Warehouse') AS warehouse_name 
                        FROM finished_goods_stock fg 
                        LEFT JOIN colors c ON fg.color_id = c.id 
                        LEFT JOIN sizes s ON fg.size_id = s.id 
                        LEFT JOIN warehouses wh ON fg.warehouse_id = wh.id 
                        WHERE fg.lot_id = ?");
$fgStmt->execute([$lotId]);
$fgStocks = $fgStmt->fetchAll();

// 7. Costing & Total Labour
$variantCosts = calculate_lot_variant_unit_costs($db, $lotId);
$totalProductionLabour = $variantCosts['prod_labour_cost'];
$totalPackingLabour = $variantCosts['pack_labour_cost'];
$grandTotalCost = $variantCosts['total_cost'];
$costPerPiece = $variantCosts['avg_cost_per_pc'];

// 8. History & Auto-Reconciliation Adjustments
$histStmt = $db->prepare("SELECT lsh.*, u.full_name AS changer_name 
                          FROM lot_status_history lsh 
                          LEFT JOIN users u ON lsh.changed_by = u.id 
                          WHERE lsh.lot_id = ? 
                          ORDER BY lsh.id DESC");
$histStmt->execute([$lotId]);
$statusHistory = $histStmt->fetchAll();

ensure_production_adjustments_schema($db);
$adjStmt = $db->prepare("SELECT pa.*,
                                w.name AS worker_name, w.code AS worker_code,
                                so.name AS source_op_name,
                                to_op.name AS target_op_name,
                                spe.entry_number AS source_entry_number,
                                tpe.entry_number AS target_entry_number
                         FROM production_adjustments pa
                         JOIN workers w ON pa.worker_id = w.id
                         LEFT JOIN operations so ON pa.source_operation_id = so.id
                         JOIN operations to_op ON pa.target_operation_id = to_op.id
                         LEFT JOIN production_entries spe ON pa.source_entry_id = spe.id
                         LEFT JOIN production_entries tpe ON pa.target_entry_id = tpe.id
                         WHERE pa.lot_id = ?
                         ORDER BY pa.id DESC");
$adjStmt->execute([$lotId]);
$lotAdjustments = $adjStmt->fetchAll(PDO::FETCH_ASSOC);
$adjByOpId = [];
foreach ($lotAdjustments as $la) {
    $adjByOpId[(int)$la['target_operation_id']][] = $la;
}

// Overall progress calculation based on last operation
$lastOpGood = 0;
if (!empty($workflowSteps)) {
    $lastOp = end($workflowSteps);
    $lastOpGood = (int)$lastOp['good_done'];
}
$progressPercent = $lot['total_pieces'] > 0 ? min(100, round(($lastOpGood / $lot['total_pieces']) * 100)) : 0;

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="app-main">
    <?php require_once __DIR__ . '/../../includes/topbar.php'; ?>
    
    <div class="app-content">
        <!-- Raw Material Shortage Alert Banner -->
        <?php if (!empty($shortages)): ?>
            <div class="alert alert-danger border-2 border-danger shadow-sm d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3 p-3 mb-4 rounded-3" role="alert">
                <div class="d-flex align-items-center gap-3">
                    <div class="p-2 bg-danger text-white rounded-circle fs-4 lh-1 blink-shortage">
                        <i class="bi bi-exclamation-triangle-fill"></i>
                    </div>
                    <div>
                        <div class="fw-bold fs-6 text-danger d-flex align-items-center gap-2">
                            <span>Notice: Raw Material Shortage Detected</span>
                            <span class="badge bg-danger"><?= count($shortages) ?> items short</span>
                        </div>
                        <div class="text-dark small mt-1">
                            Required recipe materials are low in warehouse stock. Review the Materials tab below for shortage details.
                        </div>
                    </div>
                </div>
                <div class="d-flex flex-wrap gap-2 align-self-stretch align-self-md-auto">
                    <a href="<?= BASE_URL ?>modules/raw_materials/purchases.php?lot_id=<?= $lot['id'] ?>" class="btn btn-danger btn-sm d-inline-flex align-items-center gap-1 shadow-sm">
                        <i class="bi bi-plus-circle-fill"></i>
                        <span>Stock In</span>
                    </a>
                    <button type="button" class="btn btn-outline-danger btn-sm d-inline-flex align-items-center gap-1" onclick="const t = document.querySelector('[data-bs-target=\'#tab-materials\']'); if (t) { bootstrap.Tab.getOrCreateInstance(t).show(); t.scrollIntoView({behavior:'smooth'}); }">
                        <i class="bi bi-boxes"></i>
                        <span>View Shortage Details</span>
                    </button>
                </div>
            </div>
        <?php endif; ?>

        <!-- Lot Header Card -->
        <div class="card-modern mb-4 border-primary-subtle shadow-sm">
            <div class="card-modern-body p-4">
                <div class="d-flex flex-column flex-lg-row justify-content-between align-items-lg-center gap-3 pb-3 border-bottom mb-3">
                    <div>
                        <div class="d-flex align-items-center gap-2 mb-1">
                            <span class="fs-4 fw-bold text-dark">LOT #<?= clean($lot['lot_number']) ?></span>
                            <?php
                            $st = $lot['status'];
                            $badgeClass = match($st) {
                                'Draft' => 'badge-draft',
                                'In Production' => 'badge-progress',
                                'Production Completed' => 'badge-completed',
                                'Partially Packed' => 'badge-pending',
                                'Ready Stock' => 'badge-ready',
                                'Partially Dispatched' => 'badge-pending',
                                'Dispatched' => 'badge-dispatched',
                                'Closed' => 'badge-draft',
                                default => 'badge-draft'
                            };
                            ?>
                            <span class="badge-status <?= $badgeClass ?> fs-6"><?= clean($st) ?></span>
                        </div>
                        <div class="text-muted small d-flex flex-wrap align-items-center gap-1 mt-1">
                            <span class="fw-semibold text-dark"><?= clean($lot['product_name']) ?></span> (<?= clean($lot['product_type']) ?>)
                            <span class="text-muted">•</span>
                            <?= $lot['design_number'] ? '<span class="fw-semibold text-primary">Design #' . clean($lot['design_number']) . '</span>' : '<span class="text-warning fw-semibold"><i class="bi bi-exclamation-circle me-1"></i>No Design</span>' ?>
                            <span class="text-muted">•</span>
                            <span>Started: <?= format_date($lot['lot_date']) ?></span>
                            <span class="text-muted">•</span>
                            <span class="badge <?= $lot['shift_type'] === 'Double Shift' ? 'bg-primary-subtle text-primary border border-primary' : 'bg-warning-subtle text-warning-emphasis border border-warning' ?>">
                                <?= $lot['shift_type'] === 'Double Shift' ? '🌙 Double Shift' : '☀️ Single Shift' ?>
                            </span>
                            <?php if (!empty($lot['operator_name'])): ?>
                                <span class="badge bg-light text-dark border">
                                    <i class="bi bi-person-fill text-primary me-1"></i>Operator: <?= clean($lot['operator_name']) ?>
                                </span>
                            <?php endif; ?>
                            <?php if (!empty($lot['night_operator_name'])): ?>
                                <span class="badge bg-light text-dark border">
                                    <i class="bi bi-moon-stars-fill text-info me-1"></i>Night: <?= clean($lot['night_operator_name']) ?>
                                </span>
                            <?php endif; ?>
                            <?php if (!empty($lot['single_size_name'])): ?>
                                <span class="badge bg-secondary-subtle text-secondary border">
                                    Size: <?= clean($lot['single_size_name']) ?> (<?= clean($lot['single_size_code']) ?>)
                                </span>
                            <?php endif; ?>
                            <?php if (!empty($lot['has_anatomy_variants']) && !empty($lot['anatomy_breakdown'])): 
                                $ab = json_decode($lot['anatomy_breakdown'], true);
                            ?>
                                <span class="badge bg-info-subtle text-info-emphasis border">
                                    <i class="bi bi-diagram-3-fill me-1"></i>Sleeves: <?= (int)($ab['with_sleeves'] ?? 0) ?> | Sleeveless: <?= (int)($ab['sleeveless'] ?? 0) ?>
                                </span>
                            <?php endif; ?>
                            <?php if ($lot['supervisor_name']): ?>
                                <span class="badge bg-light text-muted border">Sup: <?= clean($lot['supervisor_name']) ?></span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Quick Action Buttons -->
                    <div class="d-flex flex-wrap gap-2">
                        <a href="<?= BASE_URL ?>modules/production/index.php?lot_id=<?= $lot['id'] ?>" class="btn btn-primary btn-sm d-inline-flex align-items-center gap-1 shadow-sm">
                            <i class="bi bi-lightning-charge-fill"></i>
                            <span>Production Entry</span>
                        </a>
                        <a href="<?= BASE_URL ?>modules/production/index.php?lot_id=<?= $lot['id'] ?>&operation_id=<?= $lotPackOpId ?>" class="btn btn-outline-info btn-sm d-inline-flex align-items-center gap-1">
                            <i class="bi bi-box-seam-fill"></i>
                            <span>Pack in Workflow</span>
                        </a>
                        <a href="<?= BASE_URL ?>modules/lots/print_design_sheet.php?id=<?= $lot['id'] ?>" target="_blank" class="btn btn-warning btn-sm d-inline-flex align-items-center gap-1 shadow-sm fw-bold">
                            <i class="bi bi-file-earmark-text-fill"></i>
                            <span>Lot Design Sheet</span>
                        </a>
                        <button type="button" class="btn btn-primary btn-sm d-inline-flex align-items-center gap-1 shadow-sm fw-bold" data-bs-toggle="modal" data-bs-target="#editMeasurementsModal">
                            <i class="bi bi-rulers"></i>
                            <span>Size Measurements</span>
                        </button>
                        <a href="<?= BASE_URL ?>modules/lots/print_jobcard.php?id=<?= $lot['id'] ?>" target="_blank" class="btn btn-success btn-sm d-inline-flex align-items-center gap-1 shadow-sm fw-bold">
                            <i class="bi bi-printer-fill"></i>
                            <span>Print Job Card</span>
                        </a>
                        <a href="<?= BASE_URL ?>modules/lots/jobcard.php?id=<?= $lot['id'] ?>" class="btn btn-info btn-sm d-inline-flex align-items-center gap-1 shadow-sm fw-bold text-dark">
                            <i class="bi bi-clipboard2-data-fill"></i>
                            <span>Digital Job Card</span>
                        </a>
                        <a href="<?= BASE_URL ?>modules/lots/print_job_sheet.php?id=<?= $lot['id'] ?>" target="_blank" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center gap-1">
                            <i class="bi bi-printer"></i>
                            <span>Job Sheet</span>
                        </a>
                        <a href="<?= BASE_URL ?>modules/lots/edit.php?id=<?= $lot['id'] ?>" class="btn btn-outline-primary btn-sm d-inline-flex align-items-center gap-1" title="Edit Lot Details, Variants & Operators">
                            <i class="bi bi-pencil"></i>
                            <span>Edit Lot</span>
                        </a>
                        <button type="button" class="btn btn-outline-danger btn-sm d-inline-flex align-items-center gap-1" data-bs-toggle="modal" data-bs-target="#deleteLotViewModal" title="Delete Lot (Soft Delete with Double Confirmation)">
                            <i class="bi bi-trash"></i>
                            <span>Delete</span>
                        </button>
                        <!-- Status Changer Dropdown -->
                        <div class="dropdown">
                            <button class="btn btn-sm btn-outline-dark dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                Status: <?= clean($lot['status']) ?>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                                <?php foreach (['Draft', 'In Production', 'Production Completed', 'Partially Packed', 'Ready Stock', 'Closed'] as $sOpt): ?>
                                    <li>
                                        <form method="POST" action="">
                                            <input type="hidden" name="update_status" value="1">
                                            <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                                            <input type="hidden" name="status" value="<?= $sOpt ?>">
                                            <button type="submit" class="dropdown-item small <?= $sOpt === $lot['status'] ? 'active' : '' ?>">
                                                <?= $sOpt ?>
                                            </button>
                                        </form>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                </div>

                <!-- KPI Metric Pills -->
                <div class="row g-3 text-center text-sm-start">
                    <div class="col-6 col-md-3">
                        <div class="p-2 rounded bg-light border">
                            <div class="text-muted small">Total Lot Pieces</div>
                            <div class="fs-4 fw-bold text-dark"><?= number_format($lot['total_pieces']) ?></div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="p-2 rounded bg-light border">
                            <div class="text-muted small">Fully Packed</div>
                            <div class="fs-4 fw-bold text-success"><?= number_format($totalPackedPcs) ?></div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="p-2 rounded bg-light border">
                            <div class="text-muted small">Pending Packing</div>
                            <div class="fs-4 fw-bold text-warning"><?= max(0, $lot['total_pieces'] - $totalPackedPcs) ?></div>
                        </div>
                    </div>
                    <div class="col-6 col-md-3">
                        <div class="p-2 rounded bg-light border">
                            <div class="text-muted small">Variants Distribution</div>
                            <div class="fs-5 fw-bold text-dark"><?= $lot['total_colors'] ?> Colors · <?= $lot['total_sizes'] ?> Sizes</div>
                        </div>
                    </div>
                </div>

                <!-- Overall Progress Bar -->
                <div class="mt-3">
                    <div class="d-flex justify-content-between small text-muted mb-1">
                        <span>Production Stage Completion:</span>
                        <span class="fw-bold text-dark"><?= $progressPercent ?>%</span>
                    </div>
                    <div class="progress" style="height: 8px;">
                        <div class="progress-bar bg-success" role="progressbar" style="width: <?= $progressPercent ?>%;"></div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Lot Tabs Navigation -->
        <ul class="nav nav-tabs nav-fill mb-4" id="lotTab" role="tablist">
            <li class="nav-item">
                <button class="nav-link active fw-semibold" data-bs-toggle="tab" data-bs-target="#tab-overview">
                    <i class="bi bi-grid-3x3 me-1"></i> Overview & Variants
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link fw-semibold" data-bs-toggle="tab" data-bs-target="#tab-production">
                    <i class="bi bi-gear-wide-connected me-1"></i> Production Stages
                    <?php if (!empty($lotAdjustments)): ?>
                        <span class="badge bg-warning text-dark ms-1"><?= count($lotAdjustments) ?> Adjusted</span>
                    <?php endif; ?>
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link fw-semibold" data-bs-toggle="tab" data-bs-target="#tab-workers">
                    <i class="bi bi-people me-1"></i> Worker Records (<?= count($workerEntries) ?>)
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link fw-semibold <?= !empty($shortages) ? 'blink-shortage tab-shortage-alert fw-bold' : '' ?>" data-bs-toggle="tab" data-bs-target="#tab-materials" id="lot-tab-materials">
                    <i class="bi bi-boxes me-1"></i> Materials (<?= count($materialIssues) ?>)
                    <?php if (!empty($shortages)): ?>
                        <span class="badge bg-danger ms-1 text-white"><i class="bi bi-exclamation-triangle-fill"></i> Shortage</span>
                    <?php endif; ?>
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link fw-semibold" data-bs-toggle="tab" data-bs-target="#tab-inventory">
                    <i class="bi bi-tags me-1"></i> Finished Goods &amp; Ready Stock
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link fw-semibold" data-bs-toggle="tab" data-bs-target="#tab-costing">
                    <i class="bi bi-calculator me-1"></i> Lot Costing
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link fw-semibold" data-bs-toggle="tab" data-bs-target="#tab-history">
                    <i class="bi bi-clock-history me-1"></i> History
                </button>
            </li>
        </ul>

        <div class="tab-content">
            <!-- TAB 1: OVERVIEW & VARIANTS -->
            <div class="tab-pane fade show active" id="tab-overview">
                <?php if (!empty($productElements)): 
                    $anatomyData = !empty($lot['anatomy_breakdown']) ? json_decode($lot['anatomy_breakdown'], true) : [];
                    $hasAnatomy = !empty($lot['has_anatomy_variants']) && !empty($anatomyData);
                    $includedProductElements = filter_lot_included_elements($productElements, $lot);
                    $calcBreakdown = calculate_lot_element_requirements(
                        $includedProductElements,
                        (int)$lot['total_pieces'],
                        $hasAnatomy,
                        $anatomyData
                    );
                    $totalElemPcs = array_sum(array_column($includedProductElements, 'quantity'));
                    $batchTotalPcs = $calcBreakdown['total_cut_pieces'];
                ?>
                    <div class="card-modern mb-4">
                        <div class="card-modern-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <div class="d-flex align-items-center gap-2">
                                <span class="badge bg-primary p-2 rounded-2"><i class="bi bi-puzzle-fill text-white fs-6"></i></span>
                                <div>
                                    <h6 class="fw-bold mb-0 text-dark">Product Pattern Elements & Structure</h6>
                                    <span class="text-muted small">
                                        Pattern anatomy for <?= clean($lot['product_name']) ?> (<?= clean($lot['product_type']) ?>)
                                        <?php if ($hasAnatomy): ?>
                                            &bull; <span class="text-primary fw-semibold"><i class="bi bi-diagram-3-fill me-1"></i>With Sleeves: <?= (int)($anatomyData['with_sleeves'] ?? 0) ?> pcs | Sleeveless: <?= (int)($anatomyData['sleeveless'] ?? 0) ?> pcs</span>
                                        <?php endif; ?>
                                    </span>
                                </div>
                            </div>
                            <div class="d-flex align-items-center gap-3">
                                <span class="small text-muted">Per Garment: <strong class="text-dark"><?= (float)$totalElemPcs ?> pieces</strong></span>
                                <span class="vr"></span>
                                <span class="small text-muted">Total Batch Cutting Pieces: <strong class="text-primary fw-bold"><?= number_format($batchTotalPcs) ?> pieces</strong></span>
                                <a href="<?= BASE_URL ?>modules/settings/product_edit.php?id=<?= $lot['product_id'] ?>" class="btn btn-sm btn-outline-primary py-0 px-2 small">
                                    <i class="bi bi-pencil me-1"></i>Configure Product Elements
                                </a>
                            </div>
                        </div>
                        <div class="card-modern-body p-0">
                            <div class="table-responsive">
                                <table class="table table-modern align-middle mb-0" style="font-size: 0.84rem;">
                                    <thead class="table-light">
                                        <tr>
                                            <th style="width: 50px;" class="text-center">#</th>
                                            <th>Component / Element Name</th>
                                            <th class="text-center" style="width: 130px;">Qty Per Unit</th>
                                            <th class="text-center" style="width: 140px;">Target Garments</th>
                                            <th class="text-center" style="width: 180px;">Batch Required to Cut</th>
                                            <th>Allocation Basis & Notes</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($calcBreakdown['elements'] as $eIdx => $el): ?>
                                            <tr>
                                                <td class="text-center text-muted fw-bold"><?= $eIdx + 1 ?></td>
                                                <td class="fw-bold text-dark">
                                                    <i class="bi bi-scissors text-primary me-1"></i>
                                                    <?= clean($el['element_name']) ?>
                                                </td>
                                                <td class="text-center fw-bold text-muted">
                                                    <?= (float)$el['quantity_per_unit'] ?> pcs
                                                </td>
                                                <td class="text-center fw-semibold <?= $el['is_sleeve'] && $hasAnatomy ? 'text-primary' : 'text-dark' ?>">
                                                    <?= number_format($el['target_pieces']) ?> pcs
                                                </td>
                                                <td class="text-center fw-bold text-success fs-6">
                                                    <?= number_format($el['batch_required']) ?> pcs
                                                </td>
                                                <td>
                                                    <span class="badge <?= $el['is_sleeve'] && $hasAnatomy ? 'bg-primary-subtle text-primary border border-primary-subtle' : 'bg-light text-secondary border' ?> me-1">
                                                        <?= clean($el['calc_note']) ?>
                                                    </span>
                                                    <?php if (!empty($el['original_notes'])): ?>
                                                        <span class="text-muted small ms-1">&bull; <?= clean($el['original_notes']) ?></span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Pattern Size & Measurements Card -->
                <div class="card-modern mb-4">
                    <div class="card-modern-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <div class="d-flex align-items-center gap-2">
                            <span class="badge bg-warning p-2 rounded-2 text-dark"><i class="bi bi-rulers fs-6"></i></span>
                            <div>
                                <h6 class="fw-bold mb-0 text-dark">Garment Pattern Size & Cutting Measurements: Length, Width, Border</h6>
                                <span class="text-muted small">Panel, Sleeve, and Size/Color Scheme measurements for machine floor & design sheet</span>
                            </div>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <a href="<?= BASE_URL ?>modules/lots/print_design_sheet.php?id=<?= $lot['id'] ?>" target="_blank" class="btn btn-sm btn-outline-warning text-dark fw-bold">
                                <i class="bi bi-printer me-1"></i>Print Design Sheet
                            </a>
                            <button type="button" class="btn btn-sm btn-primary fw-semibold" data-bs-toggle="modal" data-bs-target="#editMeasurementsModal">
                                <i class="bi bi-pencil-square me-1"></i>Edit Measurements
                            </button>
                        </div>
                    </div>
                    <div class="card-modern-body p-3">
                        <div class="row g-3">
                            <!-- Palla -->
                            <div class="col-12 col-md-3">
                                <div class="border rounded-3 p-3 bg-light h-100">
                                    <div class="d-flex justify-content-between align-items-center mb-2 pb-1 border-bottom">
                                        <h6 class="fw-bold text-dark mb-0"><i class="bi bi-square me-1 text-primary"></i>Panel Specs</h6>
                                        <span class="badge bg-primary-subtle text-primary">Body</span>
                                    </div>
                                    <div class="d-flex justify-content-between py-1 small">
                                        <span class="text-muted">Length:</span>
                                        <strong class="text-dark font-monospace fs-6"><?= clean($curPlaLen) ?></strong>
                                    </div>
                                    <div class="d-flex justify-content-between py-1 small">
                                        <span class="text-muted">Width:</span>
                                        <strong class="text-dark font-monospace fs-6"><?= clean($curPlaWid) ?></strong>
                                    </div>
                                    <div class="d-flex justify-content-between py-1 small">
                                        <span class="text-muted">Border:</span>
                                        <strong class="text-dark font-monospace fs-6"><?= clean($curPlaBor) ?></strong>
                                    </div>
                                    <div class="d-flex justify-content-between py-1 small">
                                        <span class="text-muted">mins:</span>
                                        <strong class="text-success font-monospace fs-6"><?= clean($curPlaMins) ?>m</strong>
                                    </div>
                                </div>
                            </div>

                            <!-- Bazo -->
                            <div class="col-12 col-md-3">
                                <div class="border rounded-3 p-3 bg-light h-100">
                                    <div class="d-flex justify-content-between align-items-center mb-2 pb-1 border-bottom">
                                        <h6 class="fw-bold text-dark mb-0"><i class="bi bi-diagram-2 me-1 text-info"></i>Sleeves Specs</h6>
                                        <span class="badge bg-info-subtle text-info">Sleeves</span>
                                    </div>
                                    <div class="d-flex justify-content-between py-1 small">
                                        <span class="text-muted">Length:</span>
                                        <strong class="text-dark font-monospace fs-6"><?= clean($curBazoLen) ?></strong>
                                    </div>
                                    <div class="d-flex justify-content-between py-1 small">
                                        <span class="text-muted">Width:</span>
                                        <strong class="text-dark font-monospace fs-6"><?= clean($curBazoWid) ?></strong>
                                    </div>
                                    <div class="d-flex justify-content-between py-1 small">
                                        <span class="text-muted">Border:</span>
                                        <strong class="text-dark font-monospace fs-6"><?= clean($curBazoBor) ?></strong>
                                    </div>
                                    <div class="d-flex justify-content-between py-1 small">
                                        <span class="text-muted">mins:</span>
                                        <strong class="text-success font-monospace fs-6"><?= clean($curBazoMins) ?>m</strong>
                                    </div>
                                </div>
                            </div>

                            <!-- Size / Color Scheme Columns 1, 2, 3, 4 -->
                            <div class="col-12 col-md-6">
                                <div class="border rounded-3 p-3 bg-light h-100">
                                    <div class="d-flex justify-content-between align-items-center mb-2 pb-1 border-bottom">
                                        <h6 class="fw-bold text-dark mb-0"><i class="bi bi-palette me-1 text-warning"></i>Size & Scheme Columns 1-4</h6>
                                        <span class="badge bg-warning-subtle text-warning-emphasis">Sheet Cols 1-4</span>
                                    </div>
                                    <div class="table-responsive">
                                        <table class="table table-sm table-bordered align-middle text-center mb-0 bg-white" style="font-size: 0.8rem;">
                                            <thead class="table-light">
                                                <tr>
                                                    <th>Measurements</th>
                                                    <th>Col 1</th>
                                                    <th>Col 2</th>
                                                    <th>Col 3</th>
                                                    <th>Col 4</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <tr>
                                                    <td class="fw-bold text-start ps-2">Length</td>
                                                    <td class="fw-bold text-primary font-monospace"><?= clean($curScheme['1']['length'] ?? '—') ?></td>
                                                    <td class="fw-bold text-primary font-monospace"><?= clean($curScheme['2']['length'] ?? '—') ?></td>
                                                    <td class="fw-bold text-primary font-monospace"><?= clean($curScheme['3']['length'] ?? '—') ?></td>
                                                    <td class="fw-bold text-primary font-monospace"><?= clean($curScheme['4']['length'] ?? '—') ?></td>
                                                </tr>
                                                <tr>
                                                    <td class="fw-bold text-start ps-2">Width</td>
                                                    <td class="fw-bold text-primary font-monospace"><?= clean($curScheme['1']['width'] ?? '—') ?></td>
                                                    <td class="fw-bold text-primary font-monospace"><?= clean($curScheme['2']['width'] ?? '—') ?></td>
                                                    <td class="fw-bold text-primary font-monospace"><?= clean($curScheme['3']['width'] ?? '—') ?></td>
                                                    <td class="fw-bold text-primary font-monospace"><?= clean($curScheme['4']['width'] ?? '—') ?></td>
                                                </tr>
                                                <tr>
                                                    <td class="fw-bold text-start ps-2">Border</td>
                                                    <td class="fw-bold text-primary font-monospace"><?= clean($curScheme['1']['border'] ?? '—') ?></td>
                                                    <td class="fw-bold text-primary font-monospace"><?= clean($curScheme['2']['border'] ?? '—') ?></td>
                                                    <td class="fw-bold text-primary font-monospace"><?= clean($curScheme['3']['border'] ?? '—') ?></td>
                                                    <td class="fw-bold text-primary font-monospace"><?= clean($curScheme['4']['border'] ?? '—') ?></td>
                                                </tr>
                                                <tr>
                                                    <td class="fw-bold text-start ps-2">mins</td>
                                                    <td class="fw-bold text-success font-monospace"><?= clean($curScheme['1']['mins'] ?? '—') ?></td>
                                                    <td class="fw-bold text-success font-monospace"><?= clean($curScheme['2']['mins'] ?? '—') ?></td>
                                                    <td class="fw-bold text-success font-monospace"><?= clean($curScheme['3']['mins'] ?? '—') ?></td>
                                                    <td class="fw-bold text-success font-monospace"><?= clean($curScheme['4']['mins'] ?? '—') ?></td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card-modern">
                    <div class="card-modern-header">
                        <h6 class="fw-bold mb-0 text-dark">Color & Size Planned Quantities</h6>
                    </div>
                    <div class="card-modern-body p-0">
                        <div class="table-responsive">
                            <table class="table table-modern align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Color Code & Name</th>
                                        <th>Size</th>
                                        <th>Size Code</th>
                                        <th class="text-end">Planned Quantity</th>
                                        <th class="text-end">Good Output (Stitching)</th>
                                        <th class="text-end">Packed Quantity</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($variants as $v): 
                                        // Good output for this variant
                                        $goodStmt = $db->prepare("SELECT COALESCE(SUM(good_qty), 0) FROM production_entries WHERE lot_id = ? AND color_id = ? AND size_id = ?");
                                        $goodStmt->execute([$lotId, $v['color_id'], $v['size_id']]);
                                        $vGood = (int)$goodStmt->fetchColumn();

                                        // Packed for this variant
                                        $pStmt = $db->prepare("SELECT COALESCE(SUM(packed_qty), 0) FROM packing_entries WHERE lot_id = ? AND color_id = ? AND size_id = ?");
                                        $pStmt->execute([$lotId, $v['color_id'], $v['size_id']]);
                                        $vPacked = (int)$pStmt->fetchColumn();
                                    ?>
                                        <tr>
                                            <td class="fw-semibold text-dark">
                                                <span class="d-inline-block rounded-circle border me-1 align-middle" style="width: 14px; height: 14px; background-color: <?= clean($v['hex_code']) ?>;"></span>
                                                <span class="badge bg-dark font-monospace me-1"><?= clean($v['color_code'] ?: $v['color_name']) ?></span>
                                                <span class="text-secondary small"><?= clean($v['color_name']) ?></span>
                                            </td>
                                            <td><?= clean($v['size_name']) ?></td>
                                            <td><span class="badge bg-light text-dark border"><?= clean($v['size_code']) ?></span></td>
                                            <td class="text-end fw-bold text-dark"><?= number_format($v['quantity']) ?> pcs</td>
                                            <td class="text-end fw-semibold text-primary"><?= number_format($vGood) ?> pcs</td>
                                            <td class="text-end fw-semibold text-success"><?= number_format($vPacked) ?> pcs</td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- TAB 2: PRODUCTION STAGES & RECONCILIATION -->
            <div class="tab-pane fade" id="tab-production">
                <?php
                $abStage = (!empty($lot['has_anatomy_variants']) && !empty($lot['anatomy_breakdown']))
                    ? (json_decode($lot['anatomy_breakdown'], true) ?: [])
                    : [];
                $hasAbStage = !empty($abStage);
                $sleevedStage = (int)($abStage['with_sleeves'] ?? $abStage['sleeved'] ?? 0);
                $sleevelessStage = (int)($abStage['sleeveless'] ?? 0);
                $knitRemStage = (int)$db->query("SELECT COUNT(*) FROM lot_operator_element_entries WHERE lot_id = $lotId AND required_pieces > 0 AND total_pieces < required_pieces")->fetchColumn();
                $knitDoneStage = (int)$db->query("SELECT COALESCE(SUM(total_pieces), 0) FROM lot_operator_element_entries WHERE lot_id = $lotId")->fetchColumn();
                ?>
                <div class="card-modern">
                    <div class="card-modern-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <h6 class="fw-bold mb-0 text-dark">Stage-wise Quantity Reconciliation & Pending Discrepancies</h6>
                        <div class="d-flex align-items-center gap-2">
                            <form method="POST" action="" class="d-inline" onsubmit="return confirm('Sync this lot\'s workflow stages from its Product default workflow template?');">
                                <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                                <input type="hidden" name="action" value="sync_workflow_from_product">
                                <button type="submit" class="btn btn-sm btn-outline-secondary" title="Update stages from Product Workflow Template">
                                    <i class="bi bi-arrow-repeat me-1"></i> Sync Product Workflow
                                </button>
                            </form>
                            <a href="<?= BASE_URL ?>modules/production/index.php?lot_id=<?= $lotId ?>" class="btn btn-sm btn-primary">
                                <i class="bi bi-plus-lg me-1"></i> Add Work Entry
                            </a>
                        </div>
                    </div>
                    <div class="card-modern-body p-0">
                        <div class="table-responsive">
                            <table class="table table-modern align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Seq</th>
                                        <th>Operation</th>
                                        <th>Department</th>
                                        <th class="text-center">Required (Lot)</th>
                                        <th class="text-center">Good Completed</th>
                                        <th class="text-center">Rejected</th>
                                        <th class="text-center">Rework</th>
                                        <th class="text-center">Pending / Short</th>
                                        <th class="text-end">Labour Cost</th>
                                        <th>Status</th>
                                        <th class="text-end">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($workflowSteps as $ws): 
                                        $tInfo = get_lot_operation_target($lot, $ws);
                                        $stepTarget = (int)$tInfo['target'];
                                        $stepUnitNote = $tInfo['unit_note'];
                                        $goodDisp = (int)$ws['good_done'];
                                        if ($ws['op_code'] === 'OP-OPERATOR' && $knitDoneStage > 0) {
                                            $knitReqTotal = (int)$db->query("SELECT COALESCE(SUM(required_pieces), 0) FROM lot_operator_element_entries WHERE lot_id = $lotId")->fetchColumn();
                                            if ($knitReqTotal > 0) {
                                                $stepTarget = $knitReqTotal;
                                                $goodDisp = $knitDoneStage;
                                                $stepUnitNote = 'Parts';
                                            }
                                            $pending = $knitRemStage === 0 ? 0 : max(0, $stepTarget - $goodDisp);
                                            $isDoneStep = ($knitRemStage === 0);
                                        } elseif ($ws['op_code'] === 'OP-PPRESS' && $goodDisp > 0 && ($ws['status'] ?? '') === 'Completed') {
                                            $stepTarget = $goodDisp;
                                            $stepUnitNote = 'Weighted Pcs';
                                            $pending = 0;
                                            $isDoneStep = true;
                                        } else {
                                            $pending = max(0, $stepTarget - $goodDisp);
                                            $isDoneStep = ($goodDisp >= $stepTarget);
                                        }
                                        $isShortage = (!$isDoneStep && $goodDisp > 0 && $goodDisp < $stepTarget);
                                    ?>
                                        <tr>
                                            <td><span class="badge bg-light text-dark border"><?= $ws['sequence'] ?></span></td>
                                            <td>
                                                <div class="fw-bold text-dark">
                                                    <?= clean($ws['op_name']) ?>
                                                    <?php if ($stepUnitNote !== ''): ?>
                                                        <span class="badge bg-info-subtle text-info-emphasis border fw-normal ms-1" style="font-size: 0.68rem;"><?= clean($stepUnitNote) ?></span>
                                                    <?php endif; ?>
                                                </div>
                                                <div class="text-muted small">Standard Rate: Rs. <?= number_format($ws['default_rate'], 2) ?></div>
                                                <?php if (!empty($adjByOpId[(int)$ws['operation_id']])):
                                                    $opAdjs = $adjByOpId[(int)$ws['operation_id']];
                                                    $totAdjDiff = array_sum(array_column($opAdjs, 'qty_diff'));
                                                ?>
                                                    <div class="mt-1">
                                                        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle" style="font-size: 0.7rem;">
                                                            <i class="bi bi-arrow-down-circle me-1"></i>Auto-Adjusted <?= (int)$totAdjDiff ?> pcs
                                                        </span>
                                                    </div>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= clean($ws['dept_name']) ?></td>
                                            <td class="text-center fw-bold"><?= number_format($stepTarget) ?></td>
                                            <td class="text-center fw-bold text-success"><?= number_format($goodDisp) ?></td>
                                            <td class="text-center <?= (int)$ws['rejected_done'] > 0 ? 'text-danger fw-bold' : 'text-muted' ?>">
                                                <?= number_format($ws['rejected_done']) ?>
                                            </td>
                                            <td class="text-center <?= (int)$ws['rework_done'] > 0 ? 'text-warning fw-bold' : 'text-muted' ?>">
                                                <?= number_format($ws['rework_done']) ?>
                                            </td>
                                            <td class="text-center">
                                                <?php if (!$isDoneStep): ?>
                                                    <span class="badge bg-warning-subtle text-warning-emphasis fw-bold">
                                                        <?php if ($isShortage): ?><span class="pulse-indicator me-1"></span><?php endif; ?>
                                                        <?= number_format($pending) ?> Pending
                                                    </span>
                                                <?php else: ?>
                                                    <span class="badge bg-success-subtle text-success fw-bold">Complete</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end fw-bold text-dark"><?= format_currency($ws['labour_total']) ?></td>
                                            <td>
                                                <?php if ($isDoneStep): ?>
                                                    <span class="badge-status badge-completed"><i class="bi bi-check-circle-fill"></i> Completed</span>
                                                <?php elseif ($goodDisp > 0): ?>
                                                    <span class="badge-status badge-progress"><i class="bi bi-arrow-repeat"></i> In Progress</span>
                                                <?php else: ?>
                                                    <span class="badge-status badge-draft"><i class="bi bi-hourglass"></i> Not Started</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-end">
                                                <?php if ($pending > 0): 
                                                    $opNameLower = strtolower($ws['op_name']);
                                                    if (strpos($opNameLower, 'operat') !== false || strpos($opNameLower, 'knitt') !== false) {
                                                        $btnMode = 'operator_initial';
                                                    } elseif (strpos($opNameLower, 'cut') !== false) {
                                                        $btnMode = 'cutting';
                                                    } else {
                                                        $btnMode = 'matrix';
                                                    }
                                                ?>
                                                    <a href="<?= BASE_URL ?>modules/production/index.php?lot_id=<?= $lot['id'] ?>&operation_id=<?= $ws['operation_id'] ?>&mode=<?= $btnMode ?>" class="btn btn-sm btn-outline-warning py-0 px-2 fw-semibold" style="font-size: 0.78rem;">
                                                        <i class="bi bi-plus-lg me-1"></i> Record
                                                    </a>
                                                <?php else: ?>
                                                    <i class="bi bi-check-circle-fill text-success"></i>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <?php if (!empty($lotAdjustments)): ?>
                <div class="card-modern mt-4 border-warning-subtle shadow-sm">
                    <div class="card-modern-header bg-warning bg-opacity-10 d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="fw-bold mb-0 text-dark">
                                <i class="bi bi-sliders text-warning-emphasis me-2"></i>Auto-Reconciled Quantity & Wage Adjustments
                            </h6>
                            <span class="text-muted small">Automatically adjusted when a preceding stage reported defective or fewer good pieces after a downstream entry</span>
                        </div>
                        <span class="badge bg-warning text-dark"><?= count($lotAdjustments) ?> Adjustment(s)</span>
                    </div>
                    <div class="card-modern-body p-0">
                        <div class="table-responsive">
                            <table class="table table-modern align-middle mb-0" style="font-size: 0.86rem;">
                                <thead>
                                    <tr>
                                        <th>Date</th>
                                        <th>Affected Stage</th>
                                        <th>Worker</th>
                                        <th class="text-center">Claimed → Final</th>
                                        <th class="text-end">Wage Adjustment</th>
                                        <th>Reason & Source Stage</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($lotAdjustments as $la): ?>
                                        <tr>
                                            <td class="small text-muted text-nowrap"><?= date('d M Y, H:i', strtotime($la['created_at'])) ?></td>
                                            <td>
                                                <span class="fw-bold text-dark"><?= clean($la['target_op_name']) ?></span>
                                                <?php if (!empty($la['target_entry_number'])): ?>
                                                    <div class="small text-muted font-monospace"><?= clean($la['target_entry_number']) ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <span class="fw-semibold"><?= clean($la['worker_name']) ?></span>
                                                <div class="small text-muted"><?= clean($la['worker_code']) ?></div>
                                            </td>
                                            <td class="text-center">
                                                <span class="text-muted text-decoration-line-through"><?= (int)$la['original_qty'] ?></span>
                                                <i class="bi bi-arrow-right mx-1 text-muted"></i>
                                                <span class="fw-bold text-primary"><?= (int)$la['adjusted_qty'] ?> pcs</span>
                                                <div><span class="badge bg-danger-subtle text-danger border border-danger-subtle"><?= (int)$la['qty_diff'] ?> pcs</span></div>
                                            </td>
                                            <td class="text-end">
                                                <div class="small text-muted"><?= format_currency($la['original_labour']) ?> → <strong class="text-dark"><?= format_currency($la['adjusted_labour']) ?></strong></div>
                                                <span class="badge bg-danger-subtle text-danger"><?= format_currency($la['labour_diff']) ?></span>
                                            </td>
                                            <td class="small text-dark"><?= clean($la['reason']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <!-- TAB 3: WORKER ENTRIES -->
            <div class="tab-pane fade" id="tab-workers">
                <div class="card-modern">
                    <div class="card-modern-header">
                        <h6 class="fw-bold mb-0 text-dark">Artisan Work Submissions on this Lot</h6>
                    </div>
                    <div class="card-modern-body p-0">
                        <div class="table-responsive">
                            <table class="table table-modern align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Date</th>
                                        <th>Worker</th>
                                        <th>Operation</th>
                                        <th>Variant</th>
                                        <th class="text-center">Good Qty</th>
                                        <th class="text-center">Rejected</th>
                                        <th class="text-center">Rework</th>
                                        <th class="text-end">Applied Rate</th>
                                        <th class="text-end">Labour Earned</th>
                                        <th class="text-end">Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($workerEntries)): ?>
                                        <tr>
                                            <td colspan="10" class="text-center py-4 text-muted">
                                                No worker entries recorded yet. <a href="<?= BASE_URL ?>modules/production/index.php?lot_id=<?= $lotId ?>">Record work now</a>.
                                            </td>
                                        </tr>
                                    <?php else: ?>
                                        <?php 
                                        $isLotLocked = in_array($lot['status'], ['Closed', 'Dispatched', 'Completed', 'Archived']);
                                        foreach ($workerEntries as $we): ?>
                                            <tr>
                                                <td><?= format_date($we['entry_date']) ?></td>
                                                <td>
                                                    <a href="<?= BASE_URL ?>modules/workers/view.php?id=<?= $we['worker_id'] ?>" class="fw-bold text-primary text-decoration-none">
                                                        <?= clean($we['worker_name']) ?>
                                                    </a>
                                                    <div class="text-muted small"><?= clean($we['worker_code']) ?></div>
                                                </td>
                                                <td class="fw-semibold text-dark"><?= clean($we['op_name']) ?></td>
                                                <td>
                                                    <?php if (!empty($we['color_name'])): ?>
                                                        <?= clean($we['color_name']) ?> / <span class="badge bg-light text-dark border"><?= clean($we['size_name']) ?></span>
                                                    <?php else: ?>
                                                        <span class="badge bg-light text-secondary border">Batch / All</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-center fw-bold text-success"><?= number_format($we['good_qty']) ?></td>
                                                <td class="text-center text-danger"><?= number_format($we['rejected_qty']) ?></td>
                                                <td class="text-center text-warning"><?= number_format($we['rework_qty']) ?></td>
                                                <td class="text-end">Rs. <?= number_format($we['rate'], 2) ?></td>
                                                <td class="text-end fw-bold text-dark"><?= format_currency($we['labour_amount']) ?></td>
                                                <td class="text-end">
                                                    <?php if (!$isLotLocked): ?>
                                                        <a href="<?= BASE_URL ?>modules/production/edit.php?id=<?= $we['id'] ?>" class="btn btn-sm btn-outline-primary py-0 px-2 fw-semibold" title="Edit Entry">
                                                            <i class="bi bi-pencil-square"></i> Edit
                                                        </a>
                                                    <?php else: ?>
                                                        <span class="badge bg-light text-muted border" title="Locked: Lot is Closed/Dispatched">
                                                            <i class="bi bi-lock-fill"></i>
                                                        </span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- TAB 4: MATERIALS -->
            <div class="tab-pane fade" id="tab-materials">
                <?php if (!empty($shortages)): ?>
                    <div class="card-modern mb-4 border-danger shadow-sm">
                        <div class="card-modern-body p-3 bg-danger-subtle d-flex flex-column flex-md-row justify-content-between align-items-start align-items-md-center gap-3">
                            <div>
                                <div class="fw-bold text-danger d-flex align-items-center gap-2">
                                    <i class="bi bi-exclamation-octagon-fill fs-5"></i>
                                    <span>Raw Material Shortage Status</span>
                                </div>
                                <div class="text-danger small mt-1">
                                    The following raw materials are short in warehouse stock. After purchasing new stock, click "Issue Remaining" to allocate.
                                </div>
                                <div class="d-flex flex-wrap gap-2 mt-2">
                                    <?php foreach ($shortages as $s): ?>
                                        <span class="badge bg-danger text-white py-1 px-2">
                                            <?= clean($s['material_name']) ?>: Required: <?= number_format($s['pending'], 2) ?> | In Stock: <?= number_format($s['current_stock'], 2) ?> | <strong>Short: <?= number_format($s['shortage'], 2) ?> <?= clean($s['unit_code']) ?></strong>
                                        </span>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <div class="d-flex flex-wrap gap-2 align-self-stretch align-self-md-auto">
                                <a href="<?= BASE_URL ?>modules/raw_materials/purchases.php?lot_id=<?= $lot['id'] ?>" class="btn btn-outline-danger btn-sm text-nowrap">
                                    <i class="bi bi-box-arrow-in-down me-1"></i> Purchase Stock / Stock In
                                </a>
                                <form method="POST" action="" class="d-inline">
                                    <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                                    <input type="hidden" name="issue_remaining_materials" value="1">
                                    <button type="submit" class="btn btn-danger btn-sm text-nowrap shadow-sm">
                                        <i class="bi bi-arrow-repeat me-1"></i> Issue Remaining Materials
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($productBom && !empty($bomItems)): 
                    $estTotalRecipeCost = 0;
                ?>
                    <div class="card-modern mb-4">
                        <div class="card-modern-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <div class="d-flex align-items-center gap-2">
                                <span class="badge bg-success p-2 rounded-2"><i class="bi bi-card-checklist text-white fs-6"></i></span>
                                <div>
                                    <h6 class="fw-bold mb-0 text-dark">Production Recipe / BOM Allocation</h6>
                                    <span class="text-muted small">Standard recipe configured for <?= clean($lot['product_name']) ?> &bull; Wastage allowance: <?= (float)$productBom['wastage_percent'] ?>%</span>
                                </div>
                            </div>
                            <div class="d-flex align-items-center gap-2">
                                <form method="POST" action="" class="d-inline">
                                    <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                                    <input type="hidden" name="issue_remaining_materials" value="1">
                                    <button type="submit" class="btn btn-sm btn-outline-success py-1 px-2">
                                        <i class="bi bi-arrow-repeat me-1"></i>Re-check & Issue Materials
                                    </button>
                                </form>
                                <a href="<?= BASE_URL ?>modules/settings/products.php?tab=recipes&product_id=<?= $lot['product_id'] ?>" class="btn btn-sm btn-outline-secondary py-1 px-2">
                                    <i class="bi bi-pencil me-1"></i>Configure Product Recipe
                                </a>
                            </div>
                        </div>
                        <div class="card-modern-body p-0">
                            <div class="table-responsive">
                                <table class="table table-modern align-middle mb-0" style="font-size: 0.85rem;">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Raw Material</th>
                                            <th class="text-center">Per Piece Qty</th>
                                            <th class="text-center">Batch Required (w/ Wastage)</th>
                                            <th class="text-center">In Warehouse Stock</th>
                                            <th class="text-center">Actual Issued</th>
                                            <th class="text-center">Shortage / Pending</th>
                                            <th class="text-center">Status</th>
                                            <th class="text-end">Est. Batch Cost</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php
                                        // Build issued qty lookup per material_id
                                        $issuedByMat = [];
                                        foreach ($materialIssues as $mi) {
                                            $mIdK = (int)$mi['material_id'];
                                            $issuedByMat[$mIdK] = ($issuedByMat[$mIdK] ?? 0.0) + (float)$mi['quantity'];
                                        }
                                        $displayRows = !empty($bomExpandedItems) ? $bomExpandedItems : $bomItems;
                                        $firstSummary = $bomItems[0] ?? null;
                                        foreach ($displayRows as $bi):
                                            $batchRequired = round((float)($bi['batch_required'] ?? 0), 2);
                                            $unitCost = (float)($bi['cost_price'] ?? ($bi['cost_per_unit'] ?? 0));
                                            $estCost = round($batchRequired * $unitCost, 2);
                                            $estTotalRecipeCost += $estCost;

                                            $issuedQty = round((float)($issuedByMat[(int)$bi['material_id']] ?? 0), 2);
                                            $pendingQty = round(max(0, $batchRequired - $issuedQty), 2);
                                            $currentStock = (float)($bi['current_stock'] ?? 0);
                                            $itemShortage = round(max(0, $pendingQty - $currentStock), 2);
                                        ?>
                                            <tr>
                                                <td class="fw-bold text-dark">
                                                    <?= clean($bi['material_name']) ?>
                                                    <span class="badge bg-light text-secondary border ms-1"><?= clean($bi['material_code']) ?></span>
                                                </td>
                                                <td class="text-center fw-semibold text-muted">
                                                    <?php if ($firstSummary && ($firstSummary['q_bazo'] != $firstSummary['q_sando']) && !empty($bomReq['sando_pcs'])): ?>
                                                        <span class="badge bg-primary-subtle text-primary border">Bazo: <?= (float)$firstSummary['q_bazo'] ?></span>
                                                        <span class="badge bg-warning-subtle text-warning-emphasis border">Sendo: <?= (float)$firstSummary['q_sando'] ?></span>
                                                        <?= clean($bi['unit_code']) ?>
                                                    <?php else: ?>
                                                        <?= (float)($firstSummary['q_default'] ?? ($bi['quantity_per_piece'] ?? 0)) ?> <?= clean($bi['unit_code']) ?>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-center fw-bold text-primary">
                                                    <?= number_format($batchRequired, 2) ?> <?= clean($bi['unit_code']) ?>
                                                </td>
                                                <td class="text-center <?= $currentStock < $pendingQty ? 'text-danger fw-bold' : 'text-dark' ?>">
                                                    <?= number_format($currentStock, 2) ?> <?= clean($bi['unit_code']) ?>
                                                </td>
                                                <td class="text-center">
                                                    <?php if ($issuedQty >= $batchRequired): ?>
                                                        <span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-1">
                                                            <i class="bi bi-check-circle me-1"></i><?= number_format($issuedQty, 2) ?> <?= clean($bi['unit_code']) ?>
                                                        </span>
                                                    <?php elseif ($issuedQty > 0): ?>
                                                        <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle px-2 py-1">
                                                            <?= number_format($issuedQty, 2) ?> / <?= number_format($batchRequired, 2) ?> <?= clean($bi['unit_code']) ?>
                                                        </span>
                                                    <?php else: ?>
                                                        <span class="badge bg-light text-muted border px-2 py-1">
                                                            0.00 <?= clean($bi['unit_code']) ?>
                                                        </span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-center">
                                                    <?php if ($pendingQty <= 0): ?>
                                                        <span class="text-success small fw-semibold"><i class="bi bi-check2"></i> 0.00 (None)</span>
                                                    <?php elseif ($itemShortage > 0): ?>
                                                        <span class="text-danger fw-bold"><i class="bi bi-dash-circle me-1"></i><?= number_format($itemShortage, 2) ?> <?= clean($bi['unit_code']) ?> Short</span>
                                                    <?php else: ?>
                                                        <span class="text-warning-emphasis small fw-semibold"><?= number_format($pendingQty, 2) ?> <?= clean($bi['unit_code']) ?> Pending</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-center">
                                                    <?php if ($issuedQty >= $batchRequired): ?>
                                                        <span class="badge bg-success-subtle text-success border border-success-subtle px-2 py-1">
                                                            <i class="bi bi-check-circle me-1"></i>Fully Issued
                                                        </span>
                                                    <?php elseif ($itemShortage > 0): ?>
                                                        <span class="badge bg-danger text-white px-2 py-1 blink-shortage">
                                                            <i class="bi bi-exclamation-triangle-fill me-1"></i>Shortage
                                                        </span>
                                                    <?php else: ?>
                                                        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle px-2 py-1">
                                                            <i class="bi bi-clock me-1"></i>Ready to Issue
                                                        </span>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="text-end fw-bold text-dark">
                                                    Rs. <?= number_format($estCost, 2) ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                    <tfoot class="table-light">
                                        <tr>
                                            <td colspan="7" class="text-end fw-bold">Estimated Raw Material Budget:</td>
                                            <td class="text-end fw-bold text-success fs-6">Rs. <?= number_format($estTotalRecipeCost, 2) ?></td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
                <div class="row g-4">
                    <div class="col-12 col-lg-7">
                        <div class="card-modern">
                            <div class="card-modern-header d-flex justify-content-between align-items-center">
                                <h6 class="fw-bold mb-0 text-dark">Raw Materials Issued to Lot</h6>
                                <a href="<?= BASE_URL ?>modules/raw_materials/issues.php?lot_id=<?= $lotId ?>" class="btn btn-sm btn-outline-primary">
                                    <i class="bi bi-box-arrow-right me-1"></i> Issue Material
                                </a>
                            </div>
                            <div class="card-modern-body p-0">
                                <div class="table-responsive">
                                    <table class="table table-modern align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th>Issue #</th>
                                                <th>Material</th>
                                                <th class="text-end">Issued Qty</th>
                                                <th class="text-end">Unit Price</th>
                                                <th class="text-end">Cost</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if (empty($materialIssues)): ?>
                                                <tr><td colspan="5" class="text-center py-3 text-muted">No materials issued yet.</td></tr>
                                            <?php else: ?>
                                                <?php foreach ($materialIssues as $mi): ?>
                                                    <tr>
                                                        <td><?= clean($mi['issue_number']) ?><div class="text-muted small"><?= format_date($mi['issue_date']) ?></div></td>
                                                        <td class="fw-semibold text-dark"><?= clean($mi['material_name']) ?></td>
                                                        <td class="text-end fw-bold"><?= number_format($mi['quantity'], 2) ?> <?= clean($mi['unit_code']) ?></td>
                                                        <td class="text-end">Rs. <?= number_format($mi['unit_price'], 2) ?></td>
                                                        <td class="text-end fw-bold"><?= format_currency($mi['total_cost']) ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="col-12 col-lg-5">
                        <div class="card-modern">
                            <div class="card-modern-header d-flex justify-content-between align-items-center">
                                <h6 class="fw-bold mb-0 text-dark">Returned Raw Materials</h6>
                                <a href="<?= BASE_URL ?>modules/raw_materials/returns.php?lot_id=<?= $lotId ?>" class="btn btn-sm btn-outline-secondary">
                                    <i class="bi bi-box-arrow-in-left me-1"></i> Return Material
                                </a>
                            </div>
                            <div class="card-modern-body p-0">
                                <div class="table-responsive">
                                    <table class="table table-modern align-middle mb-0">
                                        <thead>
                                            <tr>
                                                <th>Return #</th>
                                                <th>Material</th>
                                                <th class="text-end">Qty</th>
                                                <th class="text-end">Cost Credit</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php if (empty($materialReturns)): ?>
                                                <tr><td colspan="4" class="text-center py-3 text-muted">No returns recorded.</td></tr>
                                            <?php else: ?>
                                                <?php foreach ($materialReturns as $mr): ?>
                                                    <tr>
                                                        <td><?= clean($mr['return_number']) ?><div class="text-muted small"><?= format_date($mr['return_date']) ?></div></td>
                                                        <td class="fw-semibold text-dark"><?= clean($mr['material_name']) ?></td>
                                                        <td class="text-end fw-bold"><?= number_format($mr['quantity'], 2) ?> <?= clean($mr['unit_code']) ?></td>
                                                        <td class="text-end fw-bold text-success">- <?= format_currency($mr['total_cost']) ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- TAB 5: FINISHED GOODS INVENTORY & WAREHOUSE STOCK -->
            <div class="tab-pane fade" id="tab-inventory">
                <div class="card-modern">
                    <div class="card-modern-header d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="fw-bold mb-0 text-dark">Finished Warehouse Stock Traceable to Lot #<?= clean($lot['lot_number']) ?></h6>
                            <span class="text-muted small">Automatically updated when the Packing workflow operation is saved</span>
                        </div>
                        <div class="d-flex gap-2">
                            <a href="<?= BASE_URL ?>modules/inventory/transfer.php" class="btn btn-sm btn-outline-primary">
                                <i class="bi bi-arrow-left-right me-1"></i> Shift Warehouse
                            </a>
                            <a href="<?= BASE_URL ?>modules/production/index.php?lot_id=<?= $lotId ?>&operation_id=<?= $lotPackOpId ?>" class="btn btn-sm btn-primary">
                                <i class="bi bi-box-seam-fill me-1"></i> Open Packing Operation
                            </a>
                        </div>
                    </div>
                    <div class="card-modern-body p-0">
                        <div class="table-responsive">
                            <table class="table table-modern align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Warehouse</th>
                                        <th>Color</th>
                                        <th>Size</th>
                                        <th class="text-end">Current Stock</th>
                                        <th class="text-end">Dispatched Stock</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($fgStocks)): ?>
                                        <tr><td colspan="5" class="text-center py-4 text-muted">No finished goods in stock yet.</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($fgStocks as $fg): ?>
                                            <tr>
                                                <td class="fw-semibold text-dark"><?= clean($fg['warehouse_name']) ?></td>
                                                <td><?= clean($fg['color_name']) ?></td>
                                                <td><span class="badge bg-light text-dark border"><?= clean($fg['size_name']) ?></span></td>
                                                <td class="text-end fw-bold text-success fs-6"><?= number_format($fg['current_stock']) ?> pcs</td>
                                                <td class="text-end fw-bold text-secondary"><?= number_format($fg['dispatched_stock']) ?> pcs</td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <!-- TAB 7: COSTING & PROFITABILITY -->
            <div class="tab-pane fade" id="tab-costing">
                <div class="row g-4">
                    <div class="col-12 col-md-6">
                        <div class="card-modern">
                            <div class="card-modern-header">
                                <h6 class="fw-bold mb-0 text-dark">Lot Cost Breakdown</h6>
                            </div>
                            <div class="card-modern-body p-0">
                                <ul class="list-group list-group-flush">
                                    <li class="list-group-item d-flex justify-content-between align-items-center py-3">
                                        <span class="fw-semibold text-dark"><i class="bi bi-boxes me-2 text-primary"></i> Net Raw Material Cost</span>
                                        <span class="fw-bold text-dark fs-6"><?= format_currency($netMaterialCost) ?></span>
                                    </li>
                                    <li class="list-group-item d-flex justify-content-between align-items-center py-3">
                                        <span class="fw-semibold text-dark"><i class="bi bi-people me-2 text-warning"></i> Production Stages Labour</span>
                                        <span class="fw-bold text-dark fs-6"><?= format_currency($totalProductionLabour) ?></span>
                                    </li>
                                    <li class="list-group-item d-flex justify-content-between align-items-center py-3">
                                        <span class="fw-semibold text-dark"><i class="bi bi-box-seam me-2 text-info"></i> Packing Labour Cost</span>
                                        <span class="fw-bold text-dark fs-6"><?= format_currency($totalPackingLabour) ?></span>
                                    </li>
                                    <li class="list-group-item d-flex justify-content-between align-items-center py-3 bg-light table-active">
                                        <span class="fw-bold fs-6 text-dark">Total Batch Production Cost</span>
                                        <span class="fw-bold fs-5 text-primary"><?= format_currency($grandTotalCost) ?></span>
                                    </li>
                                </ul>
                            </div>
                        </div>
                    </div>

                    <div class="col-12 col-md-6">
                        <div class="card-modern text-center p-4">
                            <div class="text-muted small text-uppercase fw-bold mb-2">Unit Cost Calculation</div>
                            <div class="display-5 fw-bold text-dark mb-2"><?= format_currency($costPerPiece) ?></div>
                            <p class="text-muted small mb-0">Total Cost (<?= format_currency($grandTotalCost) ?>) ÷ <?= number_format($lot['total_pieces']) ?> Accepted Pieces</p>
                            <?php if (!empty($variantCosts['has_anatomy'])): ?>
                                <hr class="my-3">
                                <div class="row g-2 text-start">
                                    <div class="col-6">
                                        <div class="p-2 rounded border bg-primary-subtle border-primary-subtle">
                                            <div class="small fw-bold text-primary">With Sleeves (Bazo) · <?= (int)$variantCosts['slv_pcs'] ?> pcs</div>
                                            <div class="fs-5 fw-bold text-dark"><?= format_currency($variantCosts['bazo_cost_per_pc']) ?> / pc</div>
                                            <div class="text-muted" style="font-size: 11px;">
                                                Mat: <?= format_currency($variantCosts['bazo_mat_per_pc']) ?> + Lab: <?= format_currency($variantCosts['bazo_labour_per_pc']) ?>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-6">
                                        <div class="p-2 rounded border bg-warning-subtle border-warning-subtle">
                                            <div class="small fw-bold text-warning-emphasis">Sleeveless (Sendo) · <?= (int)$variantCosts['sando_pcs'] ?> pcs</div>
                                            <div class="fs-5 fw-bold text-dark"><?= format_currency($variantCosts['sando_cost_per_pc']) ?> / pc</div>
                                            <div class="text-muted" style="font-size: 11px;">
                                                Mat: <?= format_currency($variantCosts['sando_mat_per_pc']) ?> + Lab: <?= format_currency($variantCosts['sando_labour_per_pc']) ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- TAB 8: AUDIT & HISTORY -->
            <div class="tab-pane fade" id="tab-history">
                <div class="card-modern">
                    <div class="card-modern-header">
                        <h6 class="fw-bold mb-0 text-dark">Lot Lifecycle & Status History</h6>
                    </div>
                    <div class="card-modern-body p-0">
                        <div class="table-responsive">
                            <table class="table table-modern align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>Date & Time</th>
                                        <th>Old Status</th>
                                        <th>New Status</th>
                                        <th>Remarks</th>
                                        <th>User</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($statusHistory as $sh): ?>
                                        <tr>
                                            <td><?= date('d M Y, h:i A', strtotime($sh['created_at'])) ?></td>
                                            <td><span class="badge bg-light text-dark border"><?= clean($sh['old_status'] ?: 'Start') ?></span></td>
                                            <td><span class="badge-status badge-progress"><?= clean($sh['new_status']) ?></span></td>
                                            <td class="text-muted small"><?= clean($sh['remarks']) ?></td>
                                            <td><?= clean($sh['changer_name'] ?: 'System') ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>

    </div>

    <!-- Edit Measurements Modal -->
    <div class="modal fade" id="editMeasurementsModal" tabindex="-1" aria-labelledby="editMeasurementsModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content border-0 shadow-lg">
                <form method="POST" action="">
                    <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                    <input type="hidden" name="update_measurements" value="1">
                    <div class="modal-header bg-dark text-white">
                        <h5 class="modal-title fw-bold" id="editMeasurementsModalLabel">
                            <i class="bi bi-rulers me-2 text-warning"></i> Pattern Size & Cutting Measurements
                        </h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body p-4 bg-light">
                        <p class="text-muted small mb-3">
                            Enter or edit the length, width, border, and SAM minutes for Body Panel, Sleeves, and the 4 Size/Color Scheme columns. These will dynamically update the Lot Dashboard and the physical printout design sheets.
                        </p>

                        <!-- Palla & Bazo Row -->
                        <div class="row g-3 mb-4">
                            <!-- Palla -->
                            <div class="col-12 col-md-6">
                                <div class="card border h-100 shadow-sm">
                                    <div class="card-header bg-primary text-white py-2">
                                        <h6 class="mb-0 fw-bold"><i class="bi bi-square me-1"></i> Palla Measurements</h6>
                                    </div>
                                    <div class="card-body p-3 bg-white">
                                        <div class="row g-2">
                                            <div class="col-6">
                                                <label class="form-label small fw-bold mb-1">Length</label>
                                                <input type="text" name="pla_length" class="form-control form-control-sm text-center font-monospace fw-bold" value="<?= clean($curPlaLen) ?>" placeholder="e.g. 41">
                                            </div>
                                            <div class="col-6">
                                                <label class="form-label small fw-bold mb-1">Width</label>
                                                <input type="text" name="pla_width" class="form-control form-control-sm text-center font-monospace fw-bold" value="<?= clean($curPlaWid) ?>" placeholder="e.g. 15">
                                            </div>
                                            <div class="col-6">
                                                <label class="form-label small fw-bold mb-1">Border</label>
                                                <input type="text" name="pla_border" class="form-control form-control-sm text-center font-monospace fw-bold" value="<?= clean($curPlaBor) ?>" placeholder="e.g. 46">
                                            </div>
                                            <div class="col-6">
                                                <label class="form-label small fw-bold mb-1">mins</label>
                                                <input type="text" name="pla_mins" class="form-control form-control-sm text-center font-monospace fw-bold text-success" value="<?= clean($curPlaMins) ?>" placeholder="e.g. 7">
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Bazo -->
                            <div class="col-12 col-md-6">
                                <div class="card border h-100 shadow-sm">
                                    <div class="card-header bg-info text-white py-2">
                                        <h6 class="mb-0 fw-bold"><i class="bi bi-diagram-2 me-1"></i> Sleeves Specs</h6>
                                    </div>
                                    <div class="card-body p-3 bg-white">
                                        <div class="row g-2">
                                            <div class="col-6">
                                                <label class="form-label small fw-bold mb-1">Length</label>
                                                <input type="text" name="bazo_length" class="form-control form-control-sm text-center font-monospace fw-bold" value="<?= clean($curBazoLen) ?>" placeholder="e.g. 48">
                                            </div>
                                            <div class="col-6">
                                                <label class="form-label small fw-bold mb-1">Width</label>
                                                <input type="text" name="bazo_width" class="form-control form-control-sm text-center font-monospace fw-bold" value="<?= clean($curBazoWid) ?>" placeholder="e.g. 14">
                                            </div>
                                            <div class="col-6">
                                                <label class="form-label small fw-bold mb-1">Border</label>
                                                <input type="text" name="bazo_border" class="form-control form-control-sm text-center font-monospace fw-bold" value="<?= clean($curBazoBor) ?>" placeholder="e.g. 42">
                                            </div>
                                            <div class="col-6">
                                                <label class="form-label small fw-bold mb-1">mins</label>
                                                <input type="text" name="bazo_mins" class="form-control form-control-sm text-center font-monospace fw-bold text-success" value="<?= clean($curBazoMins) ?>" placeholder="e.g. 7">
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Size / Color Scheme Columns 1, 2, 3, 4 -->
                        <div class="card border shadow-sm">
                            <div class="card-header bg-warning text-dark py-2 d-flex justify-content-between align-items-center">
                                <h6 class="mb-0 fw-bold"><i class="bi bi-palette me-1"></i> Size & Scheme Columns 1-4</h6>
                                <span class="badge bg-dark text-white">4 Columns</span>
                            </div>
                            <div class="card-body p-3 bg-white">
                                <div class="table-responsive">
                                    <table class="table table-bordered align-middle text-center mb-0">
                                        <thead class="table-light">
                                            <tr>
                                                <th style="width: 20%;">Measurement Type</th>
                                                <th style="width: 20%;">Col 1</th>
                                                <th style="width: 20%;">Col 2</th>
                                                <th style="width: 20%;">Col 3</th>
                                                <th style="width: 20%;">Col 4</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <tr>
                                                <td class="fw-bold text-start ps-2">Length</td>
                                                <?php for ($i = 1; $i <= 4; $i++): ?>
                                                    <td>
                                                        <input type="text" name="scheme_<?= $i ?>_length" class="form-control form-control-sm text-center font-monospace fw-bold" value="<?= clean($curScheme[$i]['length'] ?? '') ?>" placeholder="-">
                                                    </td>
                                                <?php endfor; ?>
                                            </tr>
                                            <tr>
                                                <td class="fw-bold text-start ps-2">Width</td>
                                                <?php for ($i = 1; $i <= 4; $i++): ?>
                                                    <td>
                                                        <input type="text" name="scheme_<?= $i ?>_width" class="form-control form-control-sm text-center font-monospace fw-bold" value="<?= clean($curScheme[$i]['width'] ?? '') ?>" placeholder="-">
                                                    </td>
                                                <?php endfor; ?>
                                            </tr>
                                            <tr>
                                                <td class="fw-bold text-start ps-2">Border</td>
                                                <?php for ($i = 1; $i <= 4; $i++): ?>
                                                    <td>
                                                        <input type="text" name="scheme_<?= $i ?>_border" class="form-control form-control-sm text-center font-monospace fw-bold" value="<?= clean($curScheme[$i]['border'] ?? '') ?>" placeholder="-">
                                                    </td>
                                                <?php endfor; ?>
                                            </tr>
                                            <tr>
                                                <td class="fw-bold text-start ps-2">mins</td>
                                                <?php for ($i = 1; $i <= 4; $i++): ?>
                                                    <td>
                                                        <input type="text" name="scheme_<?= $i ?>_mins" class="form-control form-control-sm text-center font-monospace fw-bold text-success" value="<?= clean($curScheme[$i]['mins'] ?? '') ?>" placeholder="-">
                                                    </td>
                                                <?php endfor; ?>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>

                    </div>
                    <div class="modal-footer bg-light">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" name="update_measurements" class="btn btn-primary fw-bold px-4">
                            <i class="bi bi-save me-1"></i> Save Measurements
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

<?php if (!empty($shortages)): ?>
<script>
    $(document).ready(function() {
        showToast("Notice: Low stock detected for required recipe raw materials. Please review the Materials tab.", "danger");
    });
</script>
<?php endif; ?>

<!-- Double Confirmation Soft-Delete Lot Modal -->
<div class="modal fade" id="deleteLotViewModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-danger">
            <form method="POST" action="">
                <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                <input type="hidden" name="action" value="delete_lot">
                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title fw-bold"><i class="bi bi-exclamation-triangle-fill me-2"></i>Double Confirmation — Delete Lot</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-warning py-2 px-3 small mb-3">
                        <div class="fw-bold mb-1">Lot #<?= clean($lot['lot_number']) ?> (<?= clean($lot['product_name']) ?>)</div>
                        <div>Yeh lot active production, ready stock aur new dispatch lists se <strong>completely hide (soft-delete)</strong> ho jayegi. Iske sath jude hue worker wages, ledgers aur dispatched history safe rahenge.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Reason (Optional)</label>
                        <input type="text" name="delete_reason" class="form-control form-control-sm" placeholder="e.g. Old test lot / duplicate entry">
                    </div>
                    <div class="form-check p-2 border rounded bg-light mb-3">
                        <input class="form-check-input ms-1 me-2" type="checkbox" name="confirm_double_check" id="delViewConfirmCheck" value="1" required>
                        <label class="form-check-label small fw-bold text-dark" for="delViewConfirmCheck">
                            Step 1: Haan, main Lot #<?= clean($lot['lot_number']) ?> delete karne ki tasdeeq karta hoon
                        </label>
                    </div>
                    <div>
                        <label class="form-label small fw-bold text-danger">Step 2: Confirm karne ke liye neeche <code>DELETE</code> likhein *</label>
                        <input type="text" name="confirm_phrase" id="delViewConfirmPhrase" class="form-control form-control-sm fw-bold text-uppercase" placeholder="Type DELETE here" autocomplete="off" required>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" id="btnViewConfirmDeleteLot" class="btn btn-danger fw-bold" disabled>
                        <i class="bi bi-trash-fill me-1"></i> Confirm Delete Lot
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const chk = document.getElementById('delViewConfirmCheck');
    const ph = document.getElementById('delViewConfirmPhrase');
    const btn = document.getElementById('btnViewConfirmDeleteLot');
    const lotNum = <?= json_encode(strtoupper(trim((string)$lot['lot_number']))) ?>;
    function syncDelViewBtn() {
        const val = (ph && ph.value ? ph.value : '').trim().toUpperCase();
        if (btn) btn.disabled = !(chk && chk.checked && (val === 'DELETE' || val === lotNum));
    }
    if (chk) chk.addEventListener('change', syncDelViewBtn);
    if (ph) ph.addEventListener('input', syncDelViewBtn);
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>

<?php
/**
 * Garment Manufacturing ERP - Edit Lot Details & Design Number
 */
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/auth.php';

require_login();

$db = get_db();
$lotId = (int)($_GET['id'] ?? 0);

if ($lotId <= 0) {
    redirect('modules/lots/index.php', 'Invalid Lot ID.', 'danger');
}

$stmt = $db->prepare("SELECT l.*, p.name AS product_name, p.code AS product_code, p.product_type 
                      FROM lots l
                      JOIN products p ON l.product_id = p.id
                      WHERE l.id = ? AND COALESCE(l.is_deleted, 0) = 0");
$stmt->execute([$lotId]);
$lot = $stmt->fetch();

if (!$lot) {
    redirect('modules/lots/index.php', 'Lot not found or has been deleted.', 'danger');
}

$pageTitle = "Edit Lot #" . $lot['lot_number'];
$activeNav = 'lots';

// Fetch product pattern elements
$eStmt = $db->prepare("SELECT * FROM product_elements WHERE product_id = ? ORDER BY sort_order ASC, id ASC");
$eStmt->execute([$lot['product_id']]);
$productElements = $eStmt->fetchAll();

// Fetch product recipe
$bStmt = $db->prepare("SELECT b.* FROM bom_headers b WHERE b.product_id = ? AND b.is_active = 1 LIMIT 1");
$bStmt->execute([$lot['product_id']]);
$recipe = $bStmt->fetch();

$recipeItems = [];
if ($recipe) {
    $biStmt = $db->prepare("SELECT bi.*, m.name AS material_name, u.code AS unit_of_measure, u.code AS unit_code 
                            FROM bom_items bi 
                            JOIN materials m ON bi.material_id = m.id 
                            JOIN units u ON m.unit_id = u.id 
                            WHERE bi.bom_id = ?");
    $biStmt->execute([$recipe['id']]);
    $recipeItems = $biStmt->fetchAll();
}

// Fetch active machine operators
$operatorSql = "SELECT DISTINCT w.id, w.code, w.name, w.worker_type 
                FROM workers w 
                LEFT JOIN departments d ON w.department_id = d.id 
                WHERE w.is_active = 1 
                  AND (
                      d.name LIKE '%Operator%' 
                      OR d.name LIKE '%Knitt%' 
                      OR d.code = 'DEP-KNIT'
                      OR w.id IN (
                          SELECT wo.worker_id 
                          FROM worker_operations wo 
                          JOIN operations o ON wo.operation_id = o.id 
                          WHERE o.code = 'OP-OPERATOR' OR o.name LIKE '%Operator%'
                      )
                      OR w.name LIKE '%Operator%'
                      OR w.worker_type LIKE '%Operator%'
                  )
                ORDER BY w.name ASC";
$operators = $db->query($operatorSql)->fetchAll();

// Include currently assigned operator(s) if not already in list
$assignedOpIds = array_filter([(int)($lot['operator_id'] ?? 0), (int)($lot['night_operator_id'] ?? 0)]);
if (!empty($assignedOpIds)) {
    $existingOpIds = array_column($operators, 'id');
    foreach ($assignedOpIds as $aoId) {
        if (!in_array($aoId, $existingOpIds)) {
            $eOp = $db->prepare("SELECT id, code, name, worker_type FROM workers WHERE id = ?");
            $eOp->execute([$aoId]);
            $oRow = $eOp->fetch();
            if ($oRow) {
                $operators[] = $oRow;
            }
        }
    }
}

if (empty($operators)) {
    $operators = $db->query("SELECT id, code, name, worker_type FROM workers WHERE is_active = 1 ORDER BY name ASC")->fetchAll();
}

// Products, Colors, Sizes & Existing Variants for Full Lot Editing
$products = $db->query("SELECT id, code, name FROM products WHERE is_active = 1 OR id = " . (int)$lot['product_id'] . " ORDER BY name ASC")->fetchAll();
$colors = $db->query("SELECT id, color_code, name, hex_code FROM colors ORDER BY color_code ASC, name ASC")->fetchAll();
$sizes = $db->query("SELECT id, code, name, sort_order FROM sizes ORDER BY sort_order ASC, id ASC")->fetchAll();

$currentVariantsStmt = $db->prepare("SELECT lv.*, c.color_code AS c_code, c.name AS c_name, s.code AS s_code, s.name AS s_name FROM lot_variants lv LEFT JOIN colors c ON lv.color_id = c.id LEFT JOIN sizes s ON lv.size_id = s.id WHERE lv.lot_id = ? ORDER BY lv.id ASC");
$currentVariantsStmt->execute([$lotId]);
$currentVariants = $currentVariantsStmt->fetchAll();

// Check if downstream production, packing, or dispatch work already exists
$prodDoneStmt = $db->prepare("SELECT COALESCE(SUM(good_qty), 0) FROM production_entries WHERE lot_id = ?");
$prodDoneStmt->execute([$lotId]);
$prodDoneQty = (int)$prodDoneStmt->fetchColumn();
$packDoneStmt = $db->prepare("SELECT COALESCE(SUM(packed_qty), 0) FROM packing_entries WHERE lot_id = ?");
$packDoneStmt->execute([$lotId]);
$packDoneQty = (int)$packDoneStmt->fetchColumn();
$dispDoneStmt = $db->prepare("SELECT COALESCE(SUM(quantity), 0) FROM dispatch_items WHERE lot_id = ?");
$dispDoneStmt->execute([$lotId]);
$dispDoneQty = (int)$dispDoneStmt->fetchColumn();
$hasWorkStarted = ($prodDoneQty > 0 || $packDoneQty > 0 || $dispDoneQty > 0);

$maxOpDoneStmt = $db->prepare("SELECT COALESCE(MAX(op_total), 0)
                              FROM (
                                  SELECT SUM(pe.good_qty) AS op_total
                                  FROM production_entries pe
                                  JOIN operations o ON pe.operation_id = o.id
                                  WHERE pe.lot_id = ?
                                    AND o.code NOT IN ('OP-OPERATOR', 'OP-PPRESS')
                                    AND (pe.press_details_json IS NULL OR pe.press_details_json = '')
                                  GROUP BY pe.operation_id
                              ) t");
$maxOpDoneStmt->execute([$lotId]);
$maxDoneQty = max((int)$maxOpDoneStmt->fetchColumn(), $packDoneQty, $dispDoneQty);

// Existing anatomy breakdown
$anatomyData = !empty($lot['anatomy_breakdown']) ? json_decode($lot['anatomy_breakdown'], true) : [];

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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $lotNumber = trim($_POST['lot_number'] ?? $lot['lot_number']);
    $lotDate = !empty($_POST['lot_date']) ? trim($_POST['lot_date']) : $lot['lot_date'];
    $productId = $hasWorkStarted ? (int)$lot['product_id'] : (int)($_POST['product_id'] ?? $lot['product_id']);
    if ($lotNumber === '') {
        set_flash('danger', 'Lot Number is required.');
        redirect("modules/lots/edit.php?id=$lotId");
    }
    $dupStmt = $db->prepare("SELECT id FROM lots WHERE lot_number = ? AND id != ? LIMIT 1");
    $dupStmt->execute([$lotNumber, $lotId]);
    if ($dupStmt->fetch()) {
        set_flash('danger', "Lot Number '{$lotNumber}' already exists on another lot.");
        redirect("modules/lots/edit.php?id=$lotId");
    }
    if ($productId <= 0) {
        $productId = (int)$lot['product_id'];
    }

    $variantItems = $_POST['variant_items'] ?? [];
    $aggregatedVariants = [];
    $uniqueColors = [];
    $uniqueSizes = [];
    $newTotalPieces = 0;

    if (is_array($variantItems)) {
        foreach ($variantItems as $row) {
            $cid = (int)($row['color_id'] ?? 0);
            $sid = (int)($row['size_id'] ?? 0);
            $qty = (int)($row['quantity'] ?? 0);
            if ($cid <= 0 || $sid <= 0 || $qty <= 0) {
                continue;
            }
            $key = $cid . '_' . $sid;
            if (!isset($aggregatedVariants[$key])) {
                $cCode = trim((string)($row['color_code'] ?? ''));
                if ($cCode === '') {
                    foreach ($colors as $c) {
                        if ((int)$c['id'] === $cid) {
                            $cCode = $c['color_code'];
                            break;
                        }
                    }
                }
                $aggregatedVariants[$key] = [
                    'color_id'   => $cid,
                    'color_code' => $cCode,
                    'size_id'    => $sid,
                    'quantity'   => 0,
                ];
            }
            $aggregatedVariants[$key]['quantity'] += $qty;
            $uniqueColors[$cid] = true;
            $uniqueSizes[$sid] = true;
            $newTotalPieces += $qty;
        }
    }

    if ($newTotalPieces <= 0) {
        set_flash('danger', 'Lot must have at least one Color & Size row with quantity greater than 0.');
        redirect("modules/lots/edit.php?id=$lotId");
    }
    if ($newTotalPieces < $maxDoneQty) {
        set_flash('danger', "Total pieces ({$newTotalPieces}) cannot be less than already produced, packed, or dispatched quantity ({$maxDoneQty}).");
        redirect("modules/lots/edit.php?id=$lotId");
    }

    $newTotalColors = count($uniqueColors);
    $newTotalSizes = count($uniqueSizes);
    $newSizeMode = $newTotalSizes > 1 ? 'multi' : 'single';
    $newSingleSizeId = $newTotalSizes === 1 ? (int)array_key_first($uniqueSizes) : null;

    $designNumber = trim($_POST['design_number'] ?? '');
    $supervisor = trim($_POST['supervisor_name'] ?? '');
    $machineName = trim($_POST['machine_name'] ?? 'CMS 430');
    $expectedDate = !empty($_POST['expected_date']) ? trim($_POST['expected_date']) : null;
    $instructions = trim($_POST['instructions'] ?? '');
    $shiftType = in_array($_POST['shift_type'] ?? '', ['Single Shift', 'Double Shift']) ? $_POST['shift_type'] : 'Single Shift';
    $operatorId = !empty($_POST['operator_id']) ? (int)$_POST['operator_id'] : null;
    $nightOperatorId = ($shiftType === 'Double Shift' && !empty($_POST['night_operator_id'])) ? (int)$_POST['night_operator_id'] : null;

    $hasAnatomy = !empty($_POST['has_anatomy_variants']) ? 1 : 0;
    $sleevedQty = (int)($_POST['with_sleeves_qty'] ?? 0);
    $sleevelessQty = (int)($_POST['sleeveless_qty'] ?? 0);
    $anatomyBreakdown = null;
    if ($hasAnatomy) {
        $anatomyBreakdown = json_encode([
            'with_sleeves' => $sleevedQty,
            'sleeveless' => $sleevelessQty,
            'notes' => trim($_POST['anatomy_notes'] ?? '')
        ]);
    }

    // Pattern Measurements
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
        'pla' => ['length' => $plaLen, 'width' => $plaWid, 'border' => $plaBor, 'mins' => $plaMins],
        'bazo' => ['length' => $bazoLen, 'width' => $bazoWid, 'border' => $bazoBor, 'mins' => $bazoMins],
        'scheme' => $scheme
    ];
    $measurementsJson = json_encode($measurementsArray, JSON_UNESCAPED_UNICODE);

    // Garment Photo / Sketch Upload Handling
    $sketchImagePath = $lot['sketch_image'] ?? null;
    if (!empty($_POST['remove_sketch'])) {
        if (!empty($sketchImagePath) && file_exists(__DIR__ . '/../../' . $sketchImagePath)) {
            @unlink(__DIR__ . '/../../' . $sketchImagePath);
        }
        $sketchImagePath = null;
    }
    if (isset($_FILES['sketch_image']) && $_FILES['sketch_image']['error'] === UPLOAD_ERR_OK) {
        $file = $_FILES['sketch_image'];
        $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (in_array($ext, $allowedExts)) {
            $uploadDir = __DIR__ . '/../../uploads/lots';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0777, true);
            }
            $fileName = 'sketch_' . $lotId . '_' . time() . '.' . $ext;
            $dest = $uploadDir . '/' . $fileName;
            if (move_uploaded_file($file['tmp_name'], $dest)) {
                $sketchImagePath = 'uploads/lots/' . $fileName;
            }
        }
    }

    $db->beginTransaction();
    try {
        $up = $db->prepare("UPDATE lots SET lot_number = ?, lot_date = ?, product_id = ?, total_pieces = ?, total_colors = ?, total_sizes = ?, size_mode = ?, single_size_id = ?,
                            design_number = ?, supervisor_name = ?, expected_date = ?, instructions = ?, 
                            shift_type = ?, machine_name = ?, operator_id = ?, night_operator_id = ?, sketch_image = ?, has_anatomy_variants = ?, anatomy_breakdown = ?, measurements_json = ? 
                            WHERE id = ?");
        $up->execute([
            $lotNumber, $lotDate, $productId, $newTotalPieces, $newTotalColors, $newTotalSizes, $newSizeMode, $newSingleSizeId,
            $designNumber ?: null, $supervisor, $expectedDate, $instructions, $shiftType, $machineName, $operatorId, $nightOperatorId, $sketchImagePath, $hasAnatomy, $anatomyBreakdown, $measurementsJson, $lotId
        ]);

        $db->prepare("DELETE FROM lot_variants WHERE lot_id = ?")->execute([$lotId]);
        $insVar = $db->prepare("INSERT INTO lot_variants (lot_id, color_id, color_code, size_id, quantity) VALUES (?, ?, ?, ?, ?)");
        foreach ($aggregatedVariants as $v) {
            $insVar->execute([$lotId, $v['color_id'], $v['color_code'], $v['size_id'], $v['quantity']]);
        }

        $db->prepare("UPDATE lot_operator_element_entries SET required_pieces = ? WHERE lot_id = ?")->execute([$newTotalPieces, $lotId]);

        log_audit('EDIT_LOT', 'lots', $lotId, [
            'design_number' => $lot['design_number'],
            'supervisor' => $lot['supervisor_name'],
            'shift_type' => $lot['shift_type'],
            'machine_name' => $lot['machine_name'] ?? null
        ], [
            'design_number' => $designNumber,
            'supervisor' => $supervisor,
            'shift_type' => $shiftType,
            'machine_name' => $machineName,
            'operator_id' => $operatorId,
            'night_operator_id' => $nightOperatorId,
            'sketch_image' => $sketchImagePath,
            'measurements' => $measurementsArray
        ]);

        $db->commit();
        redirect("modules/lots/view.php?id=$lotId", "Lot #{$lot['lot_number']} updated successfully!");
    } catch (Exception $e) {
        $db->rollBack();
        set_flash('danger', 'Failed to update lot: ' . $e->getMessage());
    }
}

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<div class="app-main">
    <?php require_once __DIR__ . '/../../includes/topbar.php'; ?>
    
    <div class="app-content">
        <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-3 mb-4">
            <div>
                <h4 class="fw-bold mb-1 text-dark">Edit Lot #<?= clean($lot['lot_number']) ?></h4>
                <p class="text-muted small mb-0">Update design number, supervisor & production instructions</p>
            </div>
            <a href="<?= BASE_URL ?>modules/lots/view.php?id=<?= $lot['id'] ?>" class="btn btn-outline-secondary btn-sm">
                <i class="bi bi-arrow-left me-1"></i> Back to Lot View
            </a>
        </div>

        <div class="card-modern shadow-sm" style="max-width: 980px;">
            <div class="card-modern-header d-flex justify-content-between align-items-center">
                <h6 class="fw-bold mb-0 text-dark">Lot Specifications (<?= clean($lot['product_name']) ?>)</h6>
                <span class="badge bg-light text-primary border fw-bold" id="headerTotalPcsBadge"><?= number_format($lot['total_pieces']) ?> Total Pcs</span>
            </div>
            <div class="card-modern-body">
                <form method="POST" action="" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">

                    <div class="row g-3">
                        <div class="col-12 col-md-4">
                            <label class="form-label fw-semibold">Lot Number <span class="text-danger">*</span></label>
                            <input type="text" name="lot_number" class="form-control fw-bold" value="<?= clean($lot['lot_number']) ?>" required>
                        </div>
                        <div class="col-12 col-md-4">
                            <label class="form-label fw-semibold">Lot Date <span class="text-danger">*</span></label>
                            <input type="date" name="lot_date" class="form-control" value="<?= clean($lot['lot_date']) ?>" required>
                        </div>
                        <div class="col-12 col-md-4">
                            <label class="form-label fw-semibold">Product <span class="text-danger">*</span></label>
                            <?php if ($hasWorkStarted): ?>
                            <select class="form-select bg-light" disabled title="Cannot change product after production/packing/dispatch has started">
                                <?php foreach ($products as $p): ?>
                                <option value="<?= $p['id'] ?>" <?= (int)$p['id'] === (int)$lot['product_id'] ? 'selected' : '' ?>><?= clean($p['name']) ?> (<?= clean($p['code']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                            <input type="hidden" name="product_id" value="<?= (int)$lot['product_id'] ?>">
                            <?php else: ?>
                            <select name="product_id" class="form-select" required>
                                <?php foreach ($products as $p): ?>
                                <option value="<?= $p['id'] ?>" <?= (int)$p['id'] === (int)$lot['product_id'] ? 'selected' : '' ?>><?= clean($p['name']) ?> (<?= clean($p['code']) ?>)</option>
                                <?php endforeach; ?>
                            </select>
                            <?php endif; ?>
                        </div>

                        <div class="col-12">
                            <div class="border rounded p-3 bg-light">
                                <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
                                    <div>
                                        <h6 class="fw-bold mb-0 text-dark"><i class="bi bi-palette text-primary me-1"></i> Color & Size Quantities</h6>
                                        <small class="text-muted">Edit colors, sizes, or piece counts.<?php if ($hasWorkStarted): ?> Minimum allowed total: <strong><?= number_format($maxDoneQty) ?> pcs</strong> (work already started).<?php endif; ?></small>
                                    </div>
                                    <div class="d-flex align-items-center gap-2">
                                        <span class="badge bg-primary fs-6" id="editVariantTotalBadge"><?= number_format($lot['total_pieces']) ?> pcs</span>
                                        <button type="button" class="btn btn-sm btn-outline-primary" id="btnAddEditVariantRow">
                                            <i class="bi bi-plus-lg"></i> Add Color / Size
                                        </button>
                                    </div>
                                </div>
                                <div class="table-responsive bg-white rounded border">
                                    <table class="table table-sm align-middle mb-0" id="editVariantsTable">
                                        <thead class="table-light">
                                            <tr>
                                                <th style="width: 38%;">Color / Shade</th>
                                                <th style="width: 18%;">Code</th>
                                                <th style="width: 24%;">Size</th>
                                                <th style="width: 14%;">Pieces</th>
                                                <th style="width: 6%;" class="text-end"></th>
                                            </tr>
                                        </thead>
                                        <tbody id="editVariantsBody">
                                            <?php foreach ($currentVariants as $vIdx => $vRow): ?>
                                            <tr class="edit-variant-row">
                                                <td>
                                                    <select name="variant_items[<?= $vIdx ?>][color_id]" class="form-select form-select-sm var-color-select" required>
                                                        <option value="">-- Color --</option>
                                                        <?php foreach ($colors as $c): ?>
                                                        <option value="<?= $c['id'] ?>" data-code="<?= clean($c['color_code']) ?>" <?= (int)$c['id'] === (int)$vRow['color_id'] ? 'selected' : '' ?>>
                                                            <?= clean($c['color_code']) ?> - <?= clean($c['name']) ?>
                                                        </option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </td>
                                                <td>
                                                    <input type="text" name="variant_items[<?= $vIdx ?>][color_code]" class="form-control form-control-sm var-color-code bg-light" value="<?= clean($vRow['color_code'] ?: ($vRow['c_code'] ?? '')) ?>" readonly>
                                                </td>
                                                <td>
                                                    <select name="variant_items[<?= $vIdx ?>][size_id]" class="form-select form-select-sm var-size-select" required>
                                                        <option value="">-- Size --</option>
                                                        <?php foreach ($sizes as $sz): ?>
                                                        <option value="<?= $sz['id'] ?>" <?= (int)$sz['id'] === (int)$vRow['size_id'] ? 'selected' : '' ?>>
                                                            <?= clean($sz['name']) ?> (<?= clean($sz['code']) ?>)
                                                        </option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </td>
                                                <td>
                                                    <input type="number" name="variant_items[<?= $vIdx ?>][quantity]" class="form-control form-control-sm fw-bold var-qty-input" min="1" value="<?= (int)$vRow['quantity'] ?>" required>
                                                </td>
                                                <td class="text-end">
                                                    <button type="button" class="btn btn-sm btn-outline-danger py-0 px-1 btn-remove-variant" title="Remove row">
                                                        <i class="bi bi-x-lg"></i>
                                                    </button>
                                                </td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                        <script>
                        document.addEventListener('DOMContentLoaded', function() {
                            const tbody = document.getElementById('editVariantsBody');
                            const addBtn = document.getElementById('btnAddEditVariantRow');
                            const totalBadge = document.getElementById('editVariantTotalBadge');
                            const headerBadge = document.getElementById('headerTotalPcsBadge');
                            const colorOptionsHtml = `<?php echo str_replace(["\n", "\r", "`"], ['', '', ''], implode('', array_map(function($c) {
                                return '<option value="' . (int)$c['id'] . '" data-code="' . clean($c['color_code']) . '">' . clean($c['color_code']) . ' - ' . clean($c['name']) . '</option>';
                            }, $colors))); ?>`;
                            const sizeOptionsHtml = `<?php echo str_replace(["\n", "\r", "`"], ['', '', ''], implode('', array_map(function($s) {
                                return '<option value="' . (int)$s['id'] . '">' . clean($s['name']) . ' (' . clean($s['code']) . ')</option>';
                            }, $sizes))); ?>`;

                            let nextIdx = <?= count($currentVariants) ?>;

                            function recalcEditVariantTotals() {
                                let sum = 0;
                                tbody.querySelectorAll('.var-qty-input').forEach(inp => {
                                    sum += Math.max(0, parseInt(inp.value, 10) || 0);
                                });
                                totalBadge.textContent = sum.toLocaleString() + ' pcs';
                                if (headerBadge) headerBadge.textContent = sum.toLocaleString() + ' Total Pcs';
                            }

                            tbody.addEventListener('change', function(e) {
                                if (e.target.classList.contains('var-color-select')) {
                                    const opt = e.target.options[e.target.selectedIndex];
                                    const codeInp = e.target.closest('tr').querySelector('.var-color-code');
                                    if (codeInp) codeInp.value = opt ? (opt.getAttribute('data-code') || '') : '';
                                }
                                if (e.target.classList.contains('var-qty-input')) {
                                    recalcEditVariantTotals();
                                }
                            });

                            tbody.addEventListener('input', function(e) {
                                if (e.target.classList.contains('var-qty-input')) {
                                    recalcEditVariantTotals();
                                }
                            });

                            tbody.addEventListener('click', function(e) {
                                const rmBtn = e.target.closest('.btn-remove-variant');
                                if (!rmBtn) return;
                                if (tbody.querySelectorAll('.edit-variant-row').length <= 1) {
                                    alert('At least one Color & Size row is required.');
                                    return;
                                }
                                rmBtn.closest('tr').remove();
                                recalcEditVariantTotals();
                            });

                            addBtn.addEventListener('click', function() {
                                const idx = nextIdx++;
                                const tr = document.createElement('tr');
                                tr.className = 'edit-variant-row';
                                tr.innerHTML = `
                                    <td>
                                        <select name="variant_items[${idx}][color_id]" class="form-select form-select-sm var-color-select" required>
                                            <option value="">-- Color --</option>${colorOptionsHtml}
                                        </select>
                                    </td>
                                    <td>
                                        <input type="text" name="variant_items[${idx}][color_code]" class="form-control form-control-sm var-color-code bg-light" readonly>
                                    </td>
                                    <td>
                                        <select name="variant_items[${idx}][size_id]" class="form-select form-select-sm var-size-select" required>
                                            <option value="">-- Size --</option>${sizeOptionsHtml}
                                        </select>
                                    </td>
                                    <td>
                                        <input type="number" name="variant_items[${idx}][quantity]" class="form-control form-control-sm fw-bold var-qty-input" min="1" value="12" required>
                                    </td>
                                    <td class="text-end">
                                        <button type="button" class="btn btn-sm btn-outline-danger py-0 px-1 btn-remove-variant" title="Remove row">
                                            <i class="bi bi-x-lg"></i>
                                        </button>
                                    </td>`;
                                tbody.appendChild(tr);
                                recalcEditVariantTotals();
                            });

                            const shiftSel = document.getElementById('edit_shift_type');
                            const nightWrap = document.getElementById('editNightOpContainer');
                            if (shiftSel && nightWrap) {
                                const syncNight = () => {
                                    nightWrap.style.display = (shiftSel.value === 'Double Shift') ? '' : 'none';
                                };
                                shiftSel.addEventListener('change', syncNight);
                                syncNight();
                            }
                        });
                        </script>

                        <div class="col-12 col-md-6">
                            <label class="form-label fw-semibold">Design Number / Article Code</label>
                            <input type="text" name="design_number" class="form-control fw-bold text-primary" value="<?= clean($lot['design_number'] ?? '') ?>" placeholder="e.g. 904 or D-101 (Optional)">
                            <div class="form-text small">Enter freeform design number. Leave blank if not yet assigned.</div>
                        </div>

                        <div class="col-12 col-md-6">
                            <label class="form-label fw-semibold">Machine(s)</label>
                            <input type="text" name="machine_name" class="form-control font-monospace fw-bold" value="<?= clean($lot['machine_name'] ?? 'CMS 430') ?>" placeholder="e.g. CMS 430 or CMS 430 / CMS 530">
                            <div class="form-text small">Knitting machine number(s). Prints dynamically on Design Sheet.</div>
                        </div>

                        <div class="col-12 col-md-6">
                            <label class="form-label fw-semibold">Assigned Supervisor</label>
                            <input type="text" name="supervisor_name" class="form-control" value="<?= clean($lot['supervisor_name']) ?>" placeholder="e.g. Master Shabbir">
                        </div>

                        <!-- Garment Diagram / Sketch Photo (Sketch / Photo) -->
                        <div class="col-12 col-md-6">
                            <label class="form-label fw-semibold">Garment Diagram / Sketch Photo (Sketch / Photo)</label>
                            <input type="file" name="sketch_image" class="form-control" accept="image/*">
                            <div class="form-text small">Upload actual completed garment photo or sketch diagram.</div>
                            <?php if (!empty($lot['sketch_image']) && file_exists(__DIR__ . '/../../' . $lot['sketch_image'])): ?>
                                <div class="mt-2 d-flex align-items-center gap-3 p-2 border rounded bg-white">
                                    <img src="<?= BASE_URL . clean($lot['sketch_image']) ?>" alt="Sketch" style="height: 55px; max-width: 85px; object-fit: contain;" class="rounded border">
                                    <div>
                                        <div class="fw-bold small text-success"><i class="bi bi-image me-1"></i> Current Photo Uploaded</div>
                                        <div class="form-check mt-1">
                                            <input class="form-check-input" type="checkbox" name="remove_sketch" id="remove_sketch" value="1">
                                            <label class="form-check-label text-danger small fw-semibold" for="remove_sketch">Remove / Revert to SVG Wireframe</label>
                                        </div>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>

                        <!-- Shift Handling -->
                        <div class="col-12 col-md-4">
                            <label class="form-label fw-semibold">Shift Handling</label>
                            <select name="shift_type" id="edit_shift_type" class="form-select fw-semibold">
                                <option value="Single Shift" <?= ($lot['shift_type'] ?? '') === 'Single Shift' ? 'selected' : '' ?>>☀️ Single Shift (Day)</option>
                                <option value="Double Shift" <?= ($lot['shift_type'] ?? '') === 'Double Shift' ? 'selected' : '' ?>>🌙 Double Shift (Day & Night)</option>
                            </select>
                        </div>

                        <!-- Day Operator -->
                        <div class="col-12 col-md-4">
                            <label class="form-label fw-semibold">Day Shift Operator</label>
                            <select name="operator_id" class="form-select fw-semibold">
                                <option value="">-- Unassigned --</option>
                                <?php foreach ($operators as $op): ?>
                                    <option value="<?= $op['id'] ?>" <?= ($lot['operator_id'] == $op['id']) ? 'selected' : '' ?>>
                                        <?= clean($op['name']) ?> (<?= clean($op['code']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <!-- Night Operator -->
                        <div class="col-12 col-md-4" id="editNightOpContainer">
                            <label class="form-label fw-semibold">Night Shift Operator</label>
                            <select name="night_operator_id" class="form-select fw-semibold">
                                <option value="">-- Unassigned --</option>
                                <?php foreach ($operators as $op): ?>
                                    <option value="<?= $op['id'] ?>" <?= ($lot['night_operator_id'] == $op['id']) ? 'selected' : '' ?>>
                                        <?= clean($op['name']) ?> (<?= clean($op['code']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="col-12 col-md-6">
                            <label class="form-label fw-semibold">Expected Completion Date</label>
                            <input type="date" name="expected_date" class="form-control" value="<?= clean($lot['expected_date']) ?>">
                        </div>

                        <div class="col-12 col-md-6">
                            <label class="form-label fw-semibold">Product Type</label>
                            <input type="text" class="form-control bg-light" value="<?= clean($lot['product_type']) ?>" readonly>
                        </div>

                        <!-- Style Anatomy Breakdown -->
                        <div class="col-12">
                            <div class="p-3 bg-light border rounded-3">
                                <div class="form-check form-switch mb-2">
                                    <input class="form-check-input" type="checkbox" role="switch" name="has_anatomy_variants" id="edit_has_anatomy" value="1" <?= !empty($lot['has_anatomy_variants']) ? 'checked' : '' ?>>
                                    <label class="form-check-label fw-bold text-dark" for="edit_has_anatomy">
                                        <i class="bi bi-diagram-3-fill text-primary me-1"></i> Style Anatomy Breakdown (Sleeved vs Sleeveless)
                                    </label>
                                </div>
                                <div class="row g-2 mt-2">
                                    <div class="col-6 col-sm-4">
                                        <label class="form-label small text-muted">With Sleeves Qty</label>
                                        <input type="number" name="with_sleeves_qty" class="form-control form-control-sm fw-bold" value="<?= (int)($anatomyData['with_sleeves'] ?? 0) ?>">
                                    </div>
                                    <div class="col-6 col-sm-4">
                                        <label class="form-label small text-muted">Sleeveless Qty</label>
                                        <input type="number" name="sleeveless_qty" class="form-control form-control-sm fw-bold" value="<?= (int)($anatomyData['sleeveless'] ?? 0) ?>">
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Product Pattern Elements Info -->
                        <?php if (!empty($productElements)): ?>
                            <div class="col-12">
                                <div class="p-3 bg-light border border-primary-subtle rounded-3">
                                    <div class="d-flex align-items-center justify-content-between mb-2">
                                        <span class="small fw-bold text-dark"><i class="bi bi-puzzle-fill text-primary me-1"></i> Product Cutting Elements:</span>
                                        <span class="small text-muted"><?= count($productElements) ?> components</span>
                                    </div>
                                    <div class="d-flex flex-wrap gap-1 align-items-center">
                                        <?php foreach ($productElements as $pe): ?>
                                            <span class="badge bg-white text-dark border p-2">
                                                <?= clean($pe['element_name']) ?>: <strong class="text-primary">×<?= (float)$pe['quantity'] ?></strong>
                                                <?php if ($pe['notes']): ?>
                                                    <small class="text-muted ms-1">(<?= clean($pe['notes']) ?>)</small>
                                                <?php endif; ?>
                                            </span>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>

                        <!-- Product Recipe Requirements -->
                        <?php if (!empty($recipeItems)): ?>
                            <div class="col-12">
                                <div class="p-3 bg-light border border-warning-subtle rounded-3">
                                    <div class="d-flex align-items-center justify-content-between mb-2">
                                        <span class="small fw-bold text-dark"><i class="bi bi-file-earmark-spreadsheet-fill text-warning me-1"></i> Recipe Material Requirements for this Batch (<?= number_format($lot['total_pieces']) ?> pcs):</span>
                                        <span class="badge bg-success-subtle text-success border">Recipe Active</span>
                                    </div>
                                    <div class="d-flex flex-wrap gap-1">
                                        <?php foreach ($recipeItems as $ri): 
                                            $batchReq = $ri['quantity_per_piece'] * $lot['total_pieces'];
                                        ?>
                                            <div class="badge bg-white text-dark border p-2">
                                                <span class="text-secondary"><?= clean($ri['material_name']) ?>:</span>
                                                <strong class="text-primary"><?= (float)$ri['quantity_per_piece'] ?> <?= clean($ri['unit_of_measure']) ?>/pc</strong>
                                                <span class="text-success ms-1">[<?= number_format($batchReq, 2) ?> <?= clean($ri['unit_of_measure']) ?> for batch]</span>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>

                        <!-- Garment Size & Pattern Measurements -->
                        <div class="col-12">
                            <div class="card border border-warning shadow-sm">
                                <div class="card-header bg-warning-subtle py-2 d-flex justify-content-between align-items-center">
                                    <h6 class="mb-0 fw-bold text-dark">
                                        <i class="bi bi-rulers me-1 text-warning-emphasis"></i> Garment Pattern Size & Cutting Measurements: Length, Width, Border
                                    </h6>
                                    <span class="badge bg-warning text-dark fw-bold">Lot Design Sheet Dimensions</span>
                                </div>
                                <div class="card-body p-3 bg-light">
                                    <p class="text-muted small mb-3">Enter or adjust the pattern measurements for Body Panel, Sleeves, and the 4 Size/Color Scheme columns. These reflect directly on the Lot Design Sheet.</p>
                                    
                                    <!-- Palla & Bazo Row -->
                                    <div class="row g-3 mb-3">
                                        <!-- Palla -->
                                        <div class="col-12 col-md-6">
                                            <div class="card border h-100 shadow-sm">
                                                <div class="card-header bg-primary text-white py-1">
                                                    <strong class="small"><i class="bi bi-square me-1"></i> Palla Measurements</strong>
                                                </div>
                                                <div class="card-body p-2 bg-white">
                                                    <div class="row g-2">
                                                        <div class="col-6">
                                                            <label class="form-label small fw-bold mb-1">Length</label>
                                                            <input type="text" name="pla_length" class="form-control form-control-sm text-center font-monospace fw-bold" value="<?= clean($curPlaLen) ?>" placeholder="41">
                                                        </div>
                                                        <div class="col-6">
                                                            <label class="form-label small fw-bold mb-1">Width</label>
                                                            <input type="text" name="pla_width" class="form-control form-control-sm text-center font-monospace fw-bold" value="<?= clean($curPlaWid) ?>" placeholder="15">
                                                        </div>
                                                        <div class="col-6">
                                                            <label class="form-label small fw-bold mb-1">Border</label>
                                                            <input type="text" name="pla_border" class="form-control form-control-sm text-center font-monospace fw-bold" value="<?= clean($curPlaBor) ?>" placeholder="46">
                                                        </div>
                                                        <div class="col-6">
                                                            <label class="form-label small fw-bold mb-1">mins</label>
                                                            <input type="text" name="pla_mins" class="form-control form-control-sm text-center font-monospace fw-bold text-success" value="<?= clean($curPlaMins) ?>" placeholder="7">
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- Bazo -->
                                        <div class="col-12 col-md-6">
                                            <div class="card border h-100 shadow-sm">
                                                <div class="card-header bg-info text-white py-1">
                                                    <strong class="small"><i class="bi bi-diagram-2 me-1"></i> Sleeves Specs</strong>
                                                </div>
                                                <div class="card-body p-2 bg-white">
                                                    <div class="row g-2">
                                                        <div class="col-6">
                                                            <label class="form-label small fw-bold mb-1">Length</label>
                                                            <input type="text" name="bazo_length" class="form-control form-control-sm text-center font-monospace fw-bold" value="<?= clean($curBazoLen) ?>" placeholder="48">
                                                        </div>
                                                        <div class="col-6">
                                                            <label class="form-label small fw-bold mb-1">Width</label>
                                                            <input type="text" name="bazo_width" class="form-control form-control-sm text-center font-monospace fw-bold" value="<?= clean($curBazoWid) ?>" placeholder="14">
                                                        </div>
                                                        <div class="col-6">
                                                            <label class="form-label small fw-bold mb-1">Border</label>
                                                            <input type="text" name="bazo_border" class="form-control form-control-sm text-center font-monospace fw-bold" value="<?= clean($curBazoBor) ?>" placeholder="42">
                                                        </div>
                                                        <div class="col-6">
                                                            <label class="form-label small fw-bold mb-1">mins</label>
                                                            <input type="text" name="bazo_mins" class="form-control form-control-sm text-center font-monospace fw-bold text-success" value="<?= clean($curBazoMins) ?>" placeholder="7">
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Size / Color Scheme Columns 1, 2, 3, 4 -->
                                    <div class="card border shadow-sm">
                                        <div class="card-header bg-white py-1 d-flex justify-content-between align-items-center">
                                            <strong class="small text-dark"><i class="bi bi-palette me-1 text-warning"></i> Size & Scheme Columns 1-4</strong>
                                            <span class="badge bg-secondary-subtle text-secondary small">Columns 1 to 4</span>
                                        </div>
                                        <div class="card-body p-2 bg-white">
                                            <div class="table-responsive">
                                                <table class="table table-bordered align-middle text-center mb-0" style="font-size: 0.85rem;">
                                                    <thead class="table-light">
                                                        <tr>
                                                            <th style="width: 20%;">Measurements</th>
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
                            </div>
                        </div>

                        <div class="col-12">
                            <label class="form-label fw-semibold">Production Instructions</label>
                            <textarea name="instructions" class="form-control" rows="3" placeholder="Styling notes, color matching, stitching specs"><?= clean($lot['instructions']) ?></textarea>
                        </div>

                        <div class="col-12 d-flex justify-content-end gap-2 pt-3 border-top">
                            <a href="<?= BASE_URL ?>modules/lots/view.php?id=<?= $lot['id'] ?>" class="btn btn-outline-secondary px-4">Cancel</a>
                            <button type="submit" class="btn btn-primary px-4 fw-bold">Save Changes</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>

    </div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
